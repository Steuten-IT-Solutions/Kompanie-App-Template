<?php

declare(strict_types=1);

namespace KompanieApp\Core\Push;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\ChangeLog\Item;
use KompanieApp\Core\Domain\BoardService;
use KompanieApp\Core\Domain\ChangeLogService;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\ExtendedHttpClient;
use KompanieApp\Core\Storage\PushRepository;

/**
 * Web Push für Mitglieder und Gäste (Issue #19).
 *
 * - Ereignistypen je Bereich (#7): Typen eines ausgeschalteten Bereichs werden weder angeboten noch verschickt.
 * - Abos je Gerät; Gäste (Konto 0) für öffentliche Termine, Erinnerungen und Neuigkeiten. Ein Gast ändert oder
 *   löscht sein Abo nur mit dem auth-Geheimnis des Geräts; neue Gast-Abos sind begrenzt.
 * - Versand im Hintergrund über die Warteschlange (Aufgabe push_send, nach dem Einreihen vorgezogen), parallel,
 *   wenn der HTTP-Client das kann; 404/410 löscht das Abo, 429/5xx wird begrenzt wiederholt.
 * - Abgleich alle 15 Minuten (push_watch): interner Kalender (jedes Mal frisch abgerufen) und Neuigkeiten gegen den
 *   letzten Stand (beim ersten Lauf nur merken), Erinnerung an die Termine von morgen ab der eingestellten Uhrzeit,
 *   einmal am Tag. Was er einreiht, geht im selben Lauf raus (App::runTask).
 *
 * - Alle Nachrichten mit Urgency high (URGENCY).
 * - Schwarzes Brett (Issue #5): an alle Empfänger samt Verfasser, mit einer TTL höchstens bis zum
 *   Ablauf der Nachricht.
 * - Umfragen (Issue #4): neue Umfrage an alle Mitglieder außer dem, der sie angelegt hat; Erinnerung 24 Stunden vor dem
 *   Ende an alle Mitglieder ohne Antwort; TTL höchstens bis zum Ende.
 * - Geburtstage (Issue #1): am Tag selbst an alle Mitglieder außer dem Geburtstagskind; TTL höchstens bis Mitternacht.
 * - Standardmäßig an: Neue Abos bekommen alle angebotenen Arten. Jedes Abo merkt sich, welche Arten es schon angeboten
 *   bekam (offered); kommt später eine Art dazu (neue Rolle, Bereich eingeschaltet), schaltet addNewTypes sie ein.
 *   Arten, die jemand selbst abgeschaltet hat, bleiben aus.
 *
 * Zusätzlich per E-Mail (NotificationMailService): notifyUsers, notifyAll und notifyAudience reihen für alle Konten, die
 * die Art per Mail bekommen, auch eine Mail ein, unabhängig von Geräten und davon, ob der Server Push kann; das
 * Schwarze Brett nicht (dafür BoardMailService).
 *
 * Die Nachricht enthält Titel, Text, Ziel in der App (route) und tag; das Symbol setzt der Service Worker. Optional
 * image: vollständige Adresse eines Bildes (Abzeichen bei Beförderungen, Issue #17), das der Service Worker als Bild
 * und Symbol der Benachrichtigung zeigt.
 *
 * @phpstan-import-type Subscription from PushRepository
 * @phpstan-import-type QueueItem from PushRepository
 * @phpstan-type Message array{title: string, body: string, route: string, tag: string, image?: string}
 */
final class PushService
{
    public const TASK_SEND = 'push_send';
    /**
     * Dringlichkeit (Web Push „Urgency“) für alle Benachrichtigungen: high. Jede Nachricht der App zeigt eine
     * Benachrichtigung an; Google empfiehlt dafür hohe Priorität, weil Android Nachrichten mit normaler Priorität im
     * Ruhezustand (Doze) zurückhalten kann. Anlass: Geburtstagsnachrichten mit „normal“ nahm der Push-Dienst an, auf
     * einem Android-Gerät erschienen sie aber nicht, während die Testnachricht (high) ankam.
     */
    public const URGENCY = 'high';
    public const TASK_WATCH = 'push_watch';
    public const WATCH_INTERVAL = 900;

    /** Schlüssel für Web Push; mit den Abos in der Sicherung, damit Benachrichtigungen nach einem Umzug weiter ankommen. */
    public const VAPID_SETTING = 'push_vapid';
    /** Diese Einstellungen gehören zur Installation (Backup::LOCAL_SETTINGS). */
    public const CALENDAR_SETTING = 'push_calendar_seen';
    public const NEWS_SETTING = 'push_news_seen';
    /** Neue Art „Schwarzes Brett“ den bestehenden Abos schon einmal hinzugefügt (beim ersten Einschalten des Bereichs). */
    public const BOARD_OFFERED_SETTING = 'push_board_offered';
    /** Ebenso für die Art „Umfragen“ (Issue #4). */
    public const POLLS_OFFERED_SETTING = 'push_polls_offered';
    /** Ebenso für die Art „Geburtstage“ (Issue #1). */
    public const BIRTHDAYS_OFFERED_SETTING = 'push_birthdays_offered';
    public const REMINDER_DATE_SETTING = 'push_reminder_date';
    /** Tag der letzten Erinnerung an Zu- und Absagen (PushTriggers::sendResponseReminders) */
    public const RESPONSES_DATE_SETTING = 'push_responses_date';
    /** Wie POLLS_OFFERED_SETTING für die Art „Zu- und Absagen“ */
    public const RESPONSES_OFFERED_SETTING = 'push_responses_offered';
    /**
     * Protokoll für die Einstellungen (Admins): je Art der letzte Versand (Unix-Zeit, Zahl der Geräte, auch 0), dazu die
     * letzte vom Push-Dienst angenommene und die letzte abgelehnte Nachricht (mit Grund). Gehört zur Installation.
     */
    public const LOG_SETTING = 'push_log';
    /** Uhrzeit der Erinnerung (Stunde 0–23, Zeitzone der Kompanie); Einstellung der Admins. */
    public const REMINDER_HOUR_SETTING = 'push_reminder_hour';
    public const REMINDER_HOUR_DEFAULT = 18;

    public const TYPE_PENALTIES = 'penalties';
    public const TYPE_POINTS = 'points';
    public const TYPE_RANKS = 'ranks';
    public const TYPE_TITLES = 'titles';
    public const TYPE_EVENTS = 'events';
    public const TYPE_REMINDER = 'reminder';
    /** Erinnerung an die eigene Zu- oder Absage (EventResponseService), nur an alle ohne Rückmeldung */
    public const TYPE_RESPONSES = 'responses';
    /** Von der Warteliste eines Termins nachgerückt (Issue #573, EventResponseService), an die Person selbst */
    public const TYPE_WAITLIST = 'waitlist';
    /** Listen zum Ausfüllen (Issue #572, ListService): beim ersten Freigeben und 24 Stunden vor dem Ausfüllschluss */
    public const TYPE_LISTS = 'lists';
    /**
     * Arbeitsdienste (WorkDutyService): eingeteilt, ausgetragen, Datum/Uhrzeit/Ort geändert, Erinnerung am Vortag; an die
     * Verwaltung (manage_work_duties) die Absagen mit Grund
     */
    public const TYPE_WORK_DUTIES = 'work_duties';
    /** Tag (JJJJ-MM-TT), an dem die Erinnerung an die Arbeitsdienste von morgen zuletzt verschickt wurde */
    public const WORK_DUTIES_DATE_SETTING = 'push_work_duties_date';
    public const TYPE_NEWS = 'news';
    public const TYPE_BOARD = 'board';
    /** Öffentliche Nachrichten am Brett für alle, die das Brett sonst nicht lesen (Gäste, Konten ohne view_board). */
    public const TYPE_BOARD_PUBLIC = 'board_public';
    /** Erinnerung an eine noch nicht gelesene Nachricht am Brett (Issue #576, BoardService::sendReminders). */
    public const TYPE_BOARD_REMINDER = 'board_reminder';
    public const TYPE_POLLS = 'polls';
    public const TYPE_BIRTHDAYS = 'birthdays';
    /** Geburtstage der Passiven (PassiveMemberService::remindBirthdays): an die Verwalter mit view_personal. */
    public const TYPE_PASSIVE_BIRTHDAYS = 'passive_birthdays';
    /** Jubiläen (Issue #574): Übersicht zum Jahresbeginn an alle mit view_jubilees (JubileeService::sendOverview). */
    public const TYPE_JUBILEES = 'jubilees';
    /** Galerie (Issue #286): neue Einreichungen an alle mit review_gallery, das Ergebnis an die einreichende Person. */
    public const TYPE_GALLERY_REVIEW = 'gallery_review';
    public const TYPE_GALLERY_SUBMISSIONS = 'gallery_submissions';
    /** Selbstregistrierung (Issue #314): neue Anfrage auf einen Zugang an alle, die freigeben (create_users). */
    public const TYPE_REGISTRATIONS = 'registrations';
    /** Fehlermeldungen: neue Meldungen an alle mit review_reports, Antwort (geschlossen, weitergeleitet) an die meldende Person. */
    public const TYPE_REPORTS_REVIEW = 'reports_review';
    public const TYPE_REPORTS = 'reports';
    /** Neue Version zum Einspielen (UpdateService::takeNotice nach der täglichen Prüfung) oder von der App selbst eingespielt (takeInstalledNotice), an alle mit manage_settings. */
    public const TYPE_UPDATES = 'updates';
    /** Datensicherung veraltet oder fehlgeschlagen (BackupReminderService), an alle mit manage_settings. */
    public const TYPE_BACKUP = 'backup';

    /** Push-Dienste der Browser (wie im Projekt-Cockpit). */
    private const PUSH_HOSTS = ['/^fcm\.googleapis\.com$/', '/(^|\.)push\.services\.mozilla\.com$/', '/(^|\.)push\.apple\.com$/', '/(^|\.)notify\.windows\.com$/'];
    public const MAX_PER_USER = 10;
    /** Grund im Änderungsprotokoll, wenn ein Abo an ein anderes Konto auf demselben Gerät geht */
    private const REASON_OTHER_ACCOUNT = 'Auf dem Gerät hat sich ein anderes Konto angemeldet';
    private const GUEST_EXPIRY_DAYS = 180;
    /**
     * So lange bleibt das Abo eines Kontos vorgemerkt, nachdem die App auf dem Gerät ohne Anmeldung geöffnet oder das
     * Konto dort abgemeldet wurde (park). Meldet sich in der Zeit dasselbe Konto auf demselben Gerät wieder an, ist es
     * mit seinen Einstellungen zurück (restoreParked); bis dahin geht nichts an das Gerät.
     */
    public const PARK_DAYS = 30;
    private const PARK_KEY = 'push_parked_';
    private const PARKED_NOTE = '; vorgemerkt: meldet sich das Konto auf dem Gerät wieder an, sind sie wieder an';
    public const MAX_GUESTS = 2000;
    /** Neue Gast-Abos je Gerät/Adresse und Stunde */
    public const GUEST_RATE = 20;
    private const BATCH = 50;
    private const BATCH_SEQUENTIAL = 20;
    /** Sekunden, die beanspruchte Nachrichten einem Lauf gehören */
    private const LEASE = 600;
    private const MAX_ATTEMPTS = 3;
    public const TTL = 86400;
    /**
     * Obergrenze der Zustelldauer bei den Push-Diensten (Issue #172): Firebase Cloud Messaging (Chrome, Android) nimmt
     * 0 bis 2 419 200 Sekunden (28 Tage) an; das ist die kleinste dokumentierte Grenze der verbreiteten Dienste.
     * Gilt für das Schwarze Brett, dessen Nachrichten beliebig lange sichtbar sein können.
     */
    public const MAX_TTL = 2419200;

    private ?PushRepository $repo = null;

    /** @var array<string, true>|null Arten, die der laufende Sammelversand (batch) schon protokolliert hat; null außerhalb */
    private ?array $batchLogged = null;

    public function __construct(private readonly App $app)
    {
    }

    public function repository(): PushRepository
    {
        return $this->repo ??= new PushRepository($this->app->db);
    }

    /** @return string[] fehlende Voraussetzungen des Servers */
    public function requirements(): array
    {
        if ($this->app->testCopy) {
            return [I18n::t('Diese App ist ein Testsystem und verschickt keine Benachrichtigungen.')];
        }
        return WebPushCrypto::requirements();
    }

    public function supported(): bool
    {
        return $this->requirements() === [];
    }

    /**
     * VAPID-Schlüsselpaar, erzeugt beim Einplanen der Aufgaben (App::scheduleTasks, nach Einrichtung und Update),
     * sonst beim ersten Bedarf; der private Schlüssel wird nie ausgegeben.
     *
     * @return array{public: string, private: string}|null
     */
    private function vapid(): ?array
    {
        $stored = static fn (mixed $k): ?array => is_array($k) && is_string($k['public'] ?? null) && is_string($k['private'] ?? null)
            ? ['public' => $k['public'], 'private' => $k['private']] : null;
        $keys = $stored($this->app->settings->get(self::VAPID_SETTING));
        if ($keys !== null || !$this->supported()) {
            return $keys;
        }
        // Hat eine gleichzeitige Anfrage gerade eins erzeugt, dieses nehmen (sonst passten Abos nicht zum Schlüssel).
        $keys = $stored($this->app->settings->fresh(self::VAPID_SETTING)) ?? WebPushCrypto::newKeyPair();
        $this->app->settings->set(self::VAPID_SETTING, $keys);
        return $keys;
    }

    public function publicKey(): ?string
    {
        return $this->vapid()['public'] ?? null;
    }

    /* ---------------------------------------------------------------- */
    /* Ereignistypen                                                    */
    /* ---------------------------------------------------------------- */

    /**
     * Typen mit Bezeichnung, Bereichen (einer davon muss eingeschaltet sein) und wer sie bekommt: Konten mit diesem
     * Recht (Wert einer Capability, z. B. view_board wie BoardService::isRecipient), all = alle einschließlich Gästen,
     * account = alle Angemeldeten, not_guest = alle Angemeldeten außer der Grundrolle Gast.
     * Ohne Bereiche (features leer) gilt stattdessen active, z. B. „Zugang beantragen“ eingeschaltet.
     *
     * @return array<string, array{label: string, features: list<string>, audience: string, active?: bool}>
     */
    public function types(): array
    {
        $c = $this->app->config;
        return [
            self::TYPE_BOARD => ['label' => I18n::t('{section}: dringende Nachrichten', ['section' => $c->sectionLabel('board', I18n::t('Schwarzes Brett'))]), 'features' => ['board'], 'audience' => 'view_board'],
            self::TYPE_BOARD_PUBLIC => ['label' => I18n::t('{section}: öffentliche Nachrichten', ['section' => $c->sectionLabel('board', I18n::t('Schwarzes Brett'))]), 'features' => ['board'], 'audience' => 'all'],
            self::TYPE_BOARD_REMINDER => ['label' => I18n::t('{section}: Erinnerung an ungelesene Nachrichten', ['section' => $c->sectionLabel('board', I18n::t('Schwarzes Brett'))]), 'features' => ['board'], 'audience' => 'view_board'],
            self::TYPE_POLLS => ['label' => I18n::t('{section}: neue Umfrage und Erinnerung', ['section' => $c->sectionLabel('polls', I18n::t('Umfragen'))]), 'features' => ['polls'], 'audience' => 'vote_polls'],
            self::TYPE_BIRTHDAYS => ['label' => I18n::t('{section}: am Tag selbst', ['section' => $c->sectionLabel('birthdays', I18n::t('Geburtstage'))]), 'features' => ['birthdays'], 'audience' => 'view_birthdays'],
            self::TYPE_PASSIVE_BIRTHDAYS => ['label' => I18n::t('Passive: Geburtstage der eingestellten Alter'), 'features' => [], 'audience' => 'manage_passive',
                'active' => $this->app->features()->enabled('passive') && $this->app->passives()->birthdayAges() !== []],
            self::TYPE_JUBILEES => ['label' => I18n::t('Jubiläen: Übersicht zum Jahresbeginn'), 'features' => [], 'audience' => 'view_jubilees',
                'active' => $this->app->jubilees()->levels() !== []],
            self::TYPE_GALLERY_REVIEW => ['label' => I18n::t('{section}: neue Bilder und Videos zum Prüfen', ['section' => $c->sectionLabel('gallery', I18n::t('Galerie'))]), 'features' => ['gallery'], 'audience' => 'review_gallery'],
            self::TYPE_GALLERY_SUBMISSIONS => ['label' => I18n::t('{section}: deine Bilder und Videos freigegeben oder abgelehnt', ['section' => $c->sectionLabel('gallery', I18n::t('Galerie'))]), 'features' => ['gallery'], 'audience' => 'submit_gallery'],
            self::TYPE_REGISTRATIONS => ['label' => I18n::t('Zugang beantragt: neue Anfragen'), 'features' => [], 'audience' => 'create_users', 'active' => $this->app->registrations()->enabled()],
            self::TYPE_REPORTS_REVIEW => ['label' => I18n::t('Fehlermeldungen: neue Meldungen'), 'features' => [], 'audience' => 'review_reports', 'active' => true],
            self::TYPE_REPORTS => ['label' => I18n::t('Fehlermeldungen: Antwort auf deine Meldung'), 'features' => [], 'audience' => 'account', 'active' => true],
            self::TYPE_UPDATES => ['label' => I18n::t('Updates: neue Version verfügbar oder installiert'), 'features' => [], 'audience' => 'manage_settings', 'active' => $this->app->updates()->configured()],
            self::TYPE_BACKUP => ['label' => I18n::t('Datensicherung: veraltet oder fehlgeschlagen'), 'features' => [], 'audience' => 'manage_settings', 'active' => $this->app->backup !== null],
            self::TYPE_PENALTIES => ['label' => I18n::t('{section}: neue Einträge', ['section' => $c->sectionLabel('penalties', I18n::t('Strafen'))]), 'features' => ['penalties'], 'audience' => 'view_own_penalties'],
            self::TYPE_POINTS => ['label' => I18n::t('{section}: neue Einträge', ['section' => $c->sectionLabel('points', I18n::t('Punkte'))]), 'features' => ['points'], 'audience' => 'view_own_points'],
            self::TYPE_RANKS => ['label' => I18n::t('{section}: Beförderung oder Änderung', ['section' => $c->rankLabel()]), 'features' => ['ranks'], 'audience' => 'view_own_rank'],
            self::TYPE_TITLES => ['label' => I18n::t('{section}: neu verliehen', ['section' => $c->sectionLabel('titles', I18n::tc('Bereich', 'Titel'))]), 'features' => ['titles'], 'audience' => 'view_own_rank'],
            self::TYPE_EVENTS => ['label' => I18n::t('{section}: neue und geänderte', ['section' => $c->sectionLabel('events', I18n::t('Termine'))]), 'features' => ['events', 'calendar'], 'audience' => 'all'],
            self::TYPE_REMINDER => ['label' => I18n::t('Erinnerung am Vortag'), 'features' => ['events', 'calendar'], 'audience' => 'all'],
            self::TYPE_RESPONSES => ['label' => I18n::t('{section}: Erinnerung an deine Zu- oder Absage', ['section' => $c->sectionLabel('events', I18n::t('Termine'))]), 'features' => [], 'audience' => 'respond_calendar',
                'active' => $this->app->features()->enabled('calendar') && $this->app->eventResponses()->enabled()],
            self::TYPE_WAITLIST => ['label' => I18n::t('{section}: von der Warteliste nachgerückt', ['section' => $c->sectionLabel('events', I18n::t('Termine'))]), 'features' => [], 'audience' => 'respond_calendar',
                'active' => $this->app->features()->enabled('calendar') && $this->app->eventResponses()->enabled()],
            self::TYPE_LISTS => ['label' => I18n::t('{section}: zum Ausfüllen freigegeben und Erinnerung', ['section' => $c->sectionLabel('lists', I18n::t('Listen'))]), 'features' => ['lists'], 'audience' => 'not_guest'],
            self::TYPE_WORK_DUTIES => ['label' => I18n::t('Arbeitsdienste: Einteilung, Änderung und Erinnerung'), 'features' => ['work_duties'], 'audience' => 'member'],
            self::TYPE_NEWS => ['label' => I18n::t('{section}: neue Beiträge', ['section' => $c->sectionLabel('news', I18n::t('News'))]), 'features' => ['news'], 'audience' => 'all'],
        ];
    }

    /** @return list<string> Typen, die dieses Konto (null = Gast) abonnieren kann */
    public function availableTypes(?User $user): array
    {
        $out = [];
        foreach ($this->types() as $key => $type) {
            if (!$this->offered($key, $type['audience'], $user) || !$this->active($type)) {
                continue;
            }
            // Termine und Erinnerungen: Mitglieder mit Kalender bekommen sie aus dem Kalender, alle anderen aus
            // den öffentlichen Terminen; ohne passenden Bereich gibt es sie für dieses Konto nicht.
            if (in_array($key, [self::TYPE_EVENTS, self::TYPE_REMINDER], true)
                && !($this->usesCalendar($user) || $this->app->features()->enabled('events'))) {
                continue;
            }
            $out[] = $key;
        }
        return $out;
    }

    /**
     * Bekommt dieses Konto (null bzw. ID 0 = Gast) die Art angeboten? Empfängerkreis der Art; öffentliche Nachrichten am
     * Brett nur, wer das Brett nicht ohnehin liest (sonst kämen sie über board, doppelt wäre zu viel).
     */
    private function offered(string $type, string $audience, ?User $user): bool
    {
        return $this->inAudience($audience, $user) && !($type === self::TYPE_BOARD_PUBLIC && BoardService::isRecipient($user));
    }

    /** Termine aus dem internen Kalender (Mitglieder, wenn der Bereich Kalender an ist) oder aus der öffentlichen Liste. */
    public function usesCalendar(?User $user): bool
    {
        // Wie die App (Bereich an und eingerichtet): Sonst sehen Mitglieder die öffentliche Terminliste.
        return $user !== null && $user->can(Capability::Calendar) && $this->app->features()->enabled('calendar') && $this->app->calendar()->isConfigured();
    }

    /** @param array{features: list<string>, active?: bool} $type */
    private function active(array $type): bool
    {
        return $type['features'] === [] ? ($type['active'] ?? false) : $this->anyEnabled($type['features']);
    }

    /** @param list<string> $features */
    private function anyEnabled(array $features): bool
    {
        foreach ($features as $f) {
            if ($this->app->features()->enabled($f)) {
                return true;
            }
        }
        return false;
    }

    /* ---------------------------------------------------------------- */
    /* Abos                                                             */
    /* ---------------------------------------------------------------- */

    /**
     * Legt ein Abo an oder übernimmt es (z. B. wenn sich auf dem Gerät jemand anderes angemeldet hat). Übernehmen
     * darf nur dasselbe Gerät (gleiches auth-Geheimnis). Ohne neue Angaben behält ein Abo desselben Kontos seine
     * Einstellungen.
     *
     * @param mixed $types Liste von Typen oder null
     * @param string $client Kennung des Anfragenden (für die Begrenzung neuer Gast-Abos)
     * @return Subscription
     */
    public function subscribe(?User $user, mixed $endpoint, mixed $keys, mixed $types, mixed $details, string $client): array
    {
        if (!$this->supported()) {
            throw new ApiError(501, 'push_unsupported', I18n::t('Push-Benachrichtigungen werden auf diesem Server nicht unterstützt.'));
        }
        $endpoint = self::validEndpoint($endpoint);
        $keys = is_array($keys) ? $keys : [];
        $p256dh = WebPushCrypto::b64uDecode(is_string($keys['p256dh'] ?? null) ? $keys['p256dh'] : '');
        $auth = WebPushCrypto::b64uDecode(is_string($keys['auth'] ?? null) ? $keys['auth'] : '');
        if ($p256dh === null || WebPushCrypto::publicKeyFromRaw($p256dh) === null || $auth === null || strlen($auth) !== 16) {
            throw ApiError::invalid(I18n::t('Ungültige Schlüssel des Geräts.'));
        }
        $userId = $user?->id ?? 0;
        $repo = $this->repository();
        $existing = $repo->byEndpoint($endpoint);
        $p256dhText = WebPushCrypto::b64uEncode($p256dh);
        $authText = WebPushCrypto::b64uEncode($auth);
        if ($existing !== null && !hash_equals($existing['auth'], $authText)) {
            throw ApiError::forbidden(I18n::t('Dieses Gerät ist bereits anders angemeldet.'));
        }
        $allowed = $this->availableTypes($user);
        $same = $existing !== null && $existing['user_id'] === $userId;
        $types = $types !== null ? self::cleanTypes($types, $allowed) : ($same ? self::cleanTypes($existing['types'], $allowed) : $allowed);
        self::requireTypes($types);
        // Alles Angebotene hat die Person gesehen (und ggf. abgewählt); ein bisher anderes Konto fängt neu an.
        $offered = $same ? self::union($existing['offered'] ?? [], $allowed) : $allowed;
        $details = $details !== null ? (bool) $details : ($same && $existing['details']);
        $now = $this->app->time()->nowUtc();
        if ($existing !== null) {
            $repo->update($existing['id'], ['user_id' => $userId, 'p256dh' => $p256dhText, 'auth' => $authText, 'types' => $types, 'offered' => $offered, 'details' => $details], $now);
            if (!$same) {
                $repo->clearQueueFor($existing['id']); // Nachrichten für das vorige Konto nicht mehr zustellen
                $this->noteRemoved([[$existing, self::REASON_OTHER_ACCOUNT]], $user ?? ChangeLogService::SYSTEM);
            }
            $after = $repo->byEndpoint($endpoint);
            if ($user !== null && $after !== null) {
                $this->noteChanged([[$same ? $existing : null, $after]], $user);
            }
        } else {
            if ($userId === 0) {
                $this->guestLimit($client);
            }
            $repo->insert($userId, $endpoint, $p256dhText, $authText, $types, $details, $now, $offered);
            $after = $repo->byEndpoint($endpoint);
            if ($user !== null && $after !== null) {
                $this->noteChanged([[null, $after]], $user);
            }
            if ($userId > 0) {
                $this->trimDevices($userId, $user ?? ChangeLogService::SYSTEM);
            }
        }
        $this->forgetParked($endpoint);
        return $repo->byEndpoint($endpoint) ?? throw ApiError::invalid(I18n::t('Das Abo konnte nicht gespeichert werden.'));
    }

    /**
     * Abo zum Endpoint, das dem Anfragenden gehört; Konten über die Anmeldung, Gäste über das auth-Geheimnis.
     *
     * @return Subscription
     */
    public function own(?User $user, mixed $endpoint, mixed $auth): array
    {
        $sub = $this->repository()->byEndpoint(self::validEndpoint($endpoint));
        $ok = $sub !== null && $sub['user_id'] === ($user?->id ?? 0);
        if ($ok && $user === null) {
            $raw = WebPushCrypto::b64uDecode(is_string($auth) ? $auth : '');
            $ok = $raw !== null && hash_equals((string) $sub['auth'], WebPushCrypto::b64uEncode($raw));
        }
        if (!$ok || $sub === null) {
            throw ApiError::notFound(I18n::t('Für dieses Gerät sind keine Benachrichtigungen aktiviert.'));
        }
        return $sub;
    }

    /** Höchstens MAX_PER_USER Geräte je Konto: die ältesten fallen weg. */
    private function trimDevices(int $userId, User|string $actor): void
    {
        $repo = $this->repository();
        $subs = $repo->forUser($userId);
        $removed = [];
        foreach (array_slice($subs, 0, max(0, count($subs) - self::MAX_PER_USER)) as $old) {
            $repo->delete($old['id']);
            $removed[] = [$old, 'Mehr als ' . self::MAX_PER_USER . ' Geräte mit Benachrichtigungen: das älteste wurde entfernt'];
        }
        $this->noteRemoved($removed, $actor);
    }

    /** @return Subscription */
    public function update(?User $user, mixed $endpoint, mixed $auth, mixed $types, mixed $details): array
    {
        $sub = $this->own($user, $endpoint, $auth);
        $values = [];
        if ($types !== null) {
            $allowed = $this->availableTypes($user);
            $values['types'] = self::requireTypes(self::cleanTypes($types, $allowed));
            $values['offered'] = self::union($sub['offered'] ?? [], $allowed);
        }
        if ($details !== null) {
            $values['details'] = (bool) $details;
        }
        $this->repository()->update($sub['id'], $values, $this->app->time()->nowUtc());
        $after = $this->repository()->byEndpoint($sub['endpoint']) ?? $sub;
        if ($user !== null) {
            $this->noteChanged([[$sub, $after]], $user);
        }
        return $after;
    }

    /** @param bool $logout beim Abmelden vom Konto (nur für den Grund im Änderungsprotokoll) */
    public function unsubscribe(?User $user, mixed $endpoint, mixed $auth, bool $logout = false): bool
    {
        try {
            $sub = $this->own($user, $endpoint, $auth);
        } catch (ApiError $e) {
            if ($e->status === 404) {
                return false;
            }
            throw $e;
        }
        $this->repository()->delete($sub['id']);
        if ($user !== null && $logout) {
            $this->park($sub);
        } else {
            $this->forgetParked($sub['endpoint']);
        }
        if ($user !== null) {
            $this->noteRemoved([[$sub, $logout ? 'Vom Konto abgemeldet' . self::PARKED_NOTE : 'Auf dem Gerät ausgeschaltet']], $user);
        }
        return true;
    }

    /** @param Subscription|null $sub */
    public static function formatSubscription(?array $sub): ?array
    {
        return $sub === null ? null : ['types' => $sub['types'], 'details' => $sub['details']];
    }

    /**
     * Nur https-Adressen der Push-Dienste der Browser (Chrome/Edge/Android, Firefox, Safari, Windows), ohne
     * Zugangsdaten und eigenen Port: sonst könnte jeder den Server Anfragen an beliebige Adressen schicken lassen.
     */
    private static function validEndpoint(mixed $endpoint): string
    {
        $parts = is_string($endpoint) && strlen($endpoint) <= 2048 ? parse_url($endpoint) : false;
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        // Nur einfache Hostnamen und keine Sonderzeichen in der Adresse (Unterschiede zwischen parse_url und cURL).
        $known = false;
        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1 || !is_string($endpoint) || preg_match('{^https://[A-Za-z0-9.-]+/[A-Za-z0-9._~:/?#\[\]@!$&\'()*+,;=%-]*$}', $endpoint) !== 1) {
            $host = '';
        }
        foreach (self::PUSH_HOSTS as $pattern) {
            $known = $known || preg_match($pattern, $host) === 1;
        }
        if (!is_string($endpoint) || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !$known
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw ApiError::invalid(I18n::t('Ungültige Push-Adresse.'));
        }
        return $endpoint;
    }

    /**
     * @param list<string> $allowed
     * @return list<string>
     */
    private static function cleanTypes(mixed $raw, array $allowed): array
    {
        if (!is_array($raw)) {
            return $allowed;
        }
        $given = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $raw);
        return array_values(array_intersect($allowed, $given));
    }

    /**
     * Ein Abo ohne Arten bekäme nie eine Nachricht, würde also auch nie als abgemeldet erkannt und belegte nur
     * einen der begrenzten Plätze für Gäste.
     *
     * @param list<string> $types
     * @return list<string>
     */
    private static function requireTypes(array $types): array
    {
        if ($types === []) {
            throw ApiError::invalid(I18n::t('Bitte mindestens eine Art von Benachrichtigungen auswählen.'));
        }
        return $types;
    }

    private function guestLimit(string $client): void
    {
        if ($this->repository()->countGuests() >= self::MAX_GUESTS) {
            throw new ApiError(503, 'push_full', I18n::t('Zurzeit sind keine weiteren Abos möglich.'));
        }
        if ($this->app->cache->increment('push_guest_' . hash('sha256', self::clientKey($client)), 3600) > self::GUEST_RATE) {
            throw new ApiError(429, 'too_many_attempts', I18n::t('Zu viele Anfragen. Bitte später erneut versuchen.'));
        }
    }

    /**
     * IPv6: das ganze /64-Netz zählt als ein Anfragender (so viele Adressen hat jeder Anschluss). IPv4 in IPv6-Form
     * (::ffff:a.b.c.d, manche Server melden IPv4 so) zählt als die IPv4-Adresse.
     */
    public static function clientKey(string $client): string
    {
        $bin = filter_var($client, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($client) : false;
        if ($bin === false) {
            return $client;
        }
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($bin, 12));
        }
        return bin2hex(substr($bin, 0, 8)) . '::/64';
    }

    /**
     * Vermerkt, dass die App auf dem Gerät noch genutzt wird (höchstens einmal am Tag ein Schreibzugriff).
     *
     * @param Subscription $sub
     */
    public function seen(array $sub): void
    {
        $now = $this->app->time()->timestamp();
        if ($sub['updated_at'] === '' || (int) strtotime($sub['updated_at'] . ' UTC') < $now - 86400) {
            $this->repository()->update($sub['id'], [], gmdate('Y-m-d H:i:s', $now));
        }
    }

    /**
     * Gast-Abos, die seit GUEST_EXPIRY_DAYS weder geändert noch in der App aufgerufen wurden und keine Nachricht
     * bekommen haben, entfernen
     * (z. B. Geräte, die es nicht mehr gibt, oder Abos, deren Push-Dienst Fehler statt „abgemeldet“ meldet).
     */
    public function expireGuests(): int
    {
        $limit = gmdate('Y-m-d H:i:s', $this->app->time()->timestamp() - self::GUEST_EXPIRY_DAYS * 86400);
        return $this->repository()->deleteStaleGuests($limit);
    }

    /**
     * Gehört das Abo dieses Geräts (nachgewiesen durch sein auth-Geheimnis) einem Konto, das hier nicht mehr
     * angemeldet ist (abgemeldet ohne die App, Sitzung abgelaufen, jemand anderes angemeldet), wird es entfernt:
     * Sonst bekäme der nächste Mensch am Gerät die Nachrichten des Kontos.
     */
    public function releaseForeign(?User $user, mixed $endpoint, mixed $auth): bool
    {
        $raw = WebPushCrypto::b64uDecode(is_string($auth) ? $auth : '');
        try {
            $sub = $raw === null ? null : $this->repository()->byEndpoint(self::validEndpoint($endpoint));
        } catch (ApiError) {
            return false;
        }
        if ($sub === null || $sub['user_id'] === 0 || $sub['user_id'] === ($user?->id ?? 0) || !hash_equals($sub['auth'], WebPushCrypto::b64uEncode((string) $raw))) {
            return false;
        }
        $this->repository()->delete($sub['id']);
        if ($user === null) {
            $this->park($sub);
        } else {
            $this->forgetParked($sub['endpoint']);
        }
        $this->noteRemoved([[$sub, $user === null
            ? 'App auf dem Gerät ohne Anmeldung geöffnet (Sitzung abgelaufen oder anderswo abgemeldet)' . self::PARKED_NOTE
            : self::REASON_OTHER_ACCOUNT]]);
        return true;
    }

    /**
     * Abo eines Kontos vormerken, statt es ganz zu vergessen (Wunsch 21.12.2026: nach einer neuen Anmeldung sollen die
     * Benachrichtigungen wieder da sein). Es liegt nicht mehr bei den Abos, also bekommt das Gerät nichts, auch nicht als
     * Gast; im Zwischenspeicher steht es PARK_DAYS lang unter seinem Endpoint (nur dessen Hash im Namen).
     *
     * @param Subscription $sub
     */
    private function park(array $sub): void
    {
        $keep = ['user_id', 'endpoint', 'p256dh', 'auth', 'types', 'offered', 'details', 'created_at', 'last_sent_at'];
        try {
            $this->app->cache->set(self::PARK_KEY . hash('sha256', $sub['endpoint']), array_intersect_key($sub, array_flip($keep)), self::PARK_DAYS * 86400);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Abo nicht vorgemerkt: ' . $e->getMessage());
        }
    }

    /** Vormerkung eines Geräts verwerfen: Es hat wieder ein Abo, oder die Person hat es selbst ausgeschaltet. */
    private function forgetParked(string $endpoint): void
    {
        try {
            $this->app->cache->delete(self::PARK_KEY . hash('sha256', $endpoint));
        } catch (\Throwable) {
            // Zwischenspeicher nicht erreichbar: restoreParked prüft ohnehin, ob das Gerät schon ein Abo hat.
        }
    }

    /**
     * Nach der Anmeldung (die App fragt dann den Stand des Geräts ab): Ist für dieses Gerät ein Abo desselben Kontos
     * vorgemerkt und hat das Gerät kein anderes, ist es mit den bisherigen Arten zurück. Das Gerät muss sich mit
     * demselben auth-Geheimnis ausweisen. Ein anderes Konto auf dem Gerät verwirft die Vormerkung.
     */
    public function restoreParked(User $user, mixed $endpoint, mixed $auth): bool
    {
        $raw = WebPushCrypto::b64uDecode(is_string($auth) ? $auth : '');
        try {
            $endpoint = self::validEndpoint($endpoint);
        } catch (ApiError) {
            return false;
        }
        $key = self::PARK_KEY . hash('sha256', $endpoint);
        $parked = $this->app->cache->get($key);
        if (!is_array($parked) || ($parked['endpoint'] ?? null) !== $endpoint || $raw === null || !is_string($parked['auth'] ?? null)
            || !hash_equals($parked['auth'], WebPushCrypto::b64uEncode($raw))) {
            return false;
        }
        $repo = $this->repository();
        $this->app->cache->delete($key); // einmalig: zurückgeholt oder verworfen
        if (($parked['user_id'] ?? 0) !== $user->id || $repo->byEndpoint($endpoint) !== null) {
            return false;
        }
        $allowed = $this->availableTypes($user);
        $types = self::cleanTypes($parked['types'] ?? [], $allowed);
        if ($types === []) {
            return false;
        }
        $offered = is_array($parked['offered'] ?? null) ? array_values(array_filter($parked['offered'], 'is_string')) : null;
        $repo->insert($user->id, $endpoint, (string) $parked['p256dh'], $parked['auth'], $types, (bool) ($parked['details'] ?? false), $this->app->time()->nowUtc(), $offered);
        $after = $repo->byEndpoint($endpoint);
        if ($after !== null) {
            $this->noteChanged([[null, $after]]);
        }
        $this->trimDevices($user->id, ChangeLogService::SYSTEM);
        return true;
    }

    /* ---------------------------------------------------------------- */
    /* Nachrichten                                                      */
    /* ---------------------------------------------------------------- */

    /** @return Message */
    public static function message(string $title, string $body, string $route, string $tag = '', ?string $image = null): array
    {
        return ['title' => mb_substr($title, 0, 100), 'body' => mb_substr($body, 0, 300), 'route' => $route, 'tag' => $tag]
            + ($image !== null && $image !== '' ? ['image' => $image] : []);
    }

    /**
     * An alle Geräte eines Kontos, die den Typ abonniert haben.
     *
     * @param Message $message
     * @param Message|null $detail Variante mit Einzelheiten für Abos mit „Details anzeigen“
     */
    public function notifyUser(int $userId, string $type, array $message, ?array $detail = null): int
    {
        return $this->notifyUsers($type, [[$userId, $message, $detail]]);
    }

    /**
     * Je Konto eine eigene Nachricht (z. B. Punkte für viele Personen auf einmal): die Abos aller Konten mit einer
     * Abfrage, die Warteschlange mit einem gesammelten INSERT (Issue #18).
     *
     * @param list<array{0: int, 1: Message, 2?: Message|null}> $messages [Benutzer-ID, Nachricht, Variante mit Einzelheiten]
     */
    public function notifyUsers(string $type, array $messages): int
    {
        if ($messages !== [] && $this->typeActive($type)) {
            $this->app->notificationMails()->toUsers($type, $messages);
        }
        if ($messages === [] || !$this->typeEnabled($type)) {
            return 0;
        }
        $subs = $this->repository()->forUsers(array_map(static fn (array $m): int => $m[0], $messages));
        $items = [];
        foreach ($messages as $m) {
            [$userId, $message] = $m;
            $detail = $m[2] ?? null;
            foreach ($subs[$userId] ?? [] as $sub) {
                if (in_array($type, $sub['types'], true)) {
                    $items[] = ['subscription_id' => $sub['id'], 'payload' => $this->json($detail !== null && $sub['details'] ? $detail : $message)];
                }
            }
        }
        return $this->enqueue($type, $items);
    }

    /**
     * Konten der Abos vorab mit einer Abfrage laden (für die Prüfung des Empfängerkreises).
     *
     * @param list<Subscription> $subs
     * @return array<int, User> Benutzer-ID => Konto
     */
    private function accountsOf(array $subs): array
    {
        return $this->app->users->findMany(array_values(array_unique(array_filter(array_column($subs, 'user_id'), static fn (int $id): bool => $id > 0))));
    }

    /**
     * An alle Abos mit dem Typ.
     *
     * @param Message $message
     * @param bool|null $calendar true = nur Mitglieder mit Kalender, false = alle anderen (Gäste, Konten ohne Kalender)
     * @param (\Closure(int): bool)|null $include Benutzer-ID → bekommt die Nachricht (z. B. nicht, wer abgesagt hat)
     */
    public function notifyAll(string $type, array $message, ?bool $calendar = null, ?\Closure $include = null): int
    {
        if ($this->typeActive($type)) {
            $this->app->notificationMails()->toAudience($type, $message, fn (User $u): bool => ($include === null || $include($u->id))
                && ($calendar === null || $this->usesCalendar($u) === $calendar));
        }
        if (!$this->typeEnabled($type)) {
            return 0;
        }
        $json = $this->json($message);
        $items = [];
        $calendarUsers = [];
        $subs = array_values(array_filter($this->repository()->all(), static fn (array $sub): bool => in_array($type, $sub['types'], true)));
        $accounts = $calendar !== null ? $this->accountsOf($subs) : [];
        foreach ($subs as $sub) {
            if ($include !== null && !$include($sub['user_id'])) {
                continue;
            }
            if ($calendar !== null) {
                $uid = $sub['user_id'];
                $calendarUsers[$uid] ??= $uid > 0 && $this->usesCalendar($accounts[$uid] ?? null);
                if ($calendarUsers[$uid] !== $calendar) {
                    continue;
                }
            }
            $items[] = ['subscription_id' => $sub['id'], 'payload' => $json];
        }
        return $this->enqueue($type, $items);
    }

    /**
     * Schwarzes Brett (Issue #5): an alle Geräte der Empfänger mit dem Typ, auch an die des Verfassers (so sieht er,
     * dass die Nachricht raus ist und wie sie ankommt). Dringend (Urgency high) und nur so lange zustellbar, wie die
     * Nachricht gilt, höchstens MAX_TTL (Issue #172). Öffentliche Nachrichten ($public) zusätzlich an alle Geräte mit
     * der Art board_public (Gäste und Konten ohne view_board); jedes Gerät bekommt die Nachricht höchstens einmal. Mit
     * $only (Nachricht für Kompanien oder Personen) nur an die Geräte dieser Konten und des Verfassers, sofern sie das
     * Brett lesen.
     *
     * @param Message $message
     * @param int $ttl Sekunden bis zum Ablauf der Nachricht (höchstens MAX_TTL)
     * @param list<int>|null $only Konto-IDs (BoardService::readerIds) oder null ohne Einschränkung
     * @param (\Closure(int): bool)|null $lang nur diese Konten (Sprache der Empfänger, PushTriggers::perLanguage; Geräte
     *                                     ohne Konto haben die ID 0)
     */
    public function notifyBoard(array $message, int $authorId, int $ttl, bool $public = false, ?array $only = null, ?\Closure $lang = null): int
    {
        $lang ??= static fn (int $uid): bool => true;
        if ($only !== null) {
            $allowed = array_flip([...$only, $authorId]);
            return $this->notifyAudience(self::TYPE_BOARD, $message, static fn (int $uid): bool => isset($allowed[$uid]) && $lang($uid), 'high', $ttl, self::MAX_TTL);
        }
        if (!$public) {
            return $this->notifyAudience(self::TYPE_BOARD, $message, $lang, 'high', $ttl, self::MAX_TTL);
        }
        if (!$this->typeEnabled(self::TYPE_BOARD) || $ttl <= 0) {
            return 0;
        }
        $json = $this->json($message);
        $items = [];
        $members = [];
        $subs = array_values(array_filter($this->repository()->all(), static fn (array $sub): bool => in_array(self::TYPE_BOARD, $sub['types'], true) || in_array(self::TYPE_BOARD_PUBLIC, $sub['types'], true)));
        $accounts = $this->accountsOf($subs);
        foreach ($subs as $sub) {
            $uid = $sub['user_id'];
            if (!$lang($uid)) {
                continue;
            }
            $members[$uid] ??= BoardService::isRecipient($accounts[$uid] ?? null);
            // Wer das Brett liest, über board; alle anderen (auch Gäste) über board_public.
            if (in_array($members[$uid] ? self::TYPE_BOARD : self::TYPE_BOARD_PUBLIC, $sub['types'], true)) {
                $items[] = ['subscription_id' => $sub['id'], 'payload' => $json];
            }
        }
        return $this->enqueue(self::TYPE_BOARD, $items, 'high', min(self::MAX_TTL, $ttl));
    }

    /**
     * An alle Geräte von Konten aus dem Empfängerkreis des Typs (types(): audience), die den Typ abonniert haben und
     * die $include zulässt (z. B. nicht der Verfasser, nur wer noch nicht abgestimmt hat).
     *
     * @param Message $message
     * @param \Closure(int): bool $include Benutzer-ID → bekommt die Nachricht
     * @param int $ttl Sekunden, höchstens $maxTtl; 0 oder weniger: nichts
     * @param int $maxTtl Obergrenze (Standard TTL, höchstens MAX_TTL)
     */
    public function notifyAudience(string $type, array $message, \Closure $include, string $urgency = self::URGENCY, int $ttl = self::TTL, int $maxTtl = self::TTL): int
    {
        // Mails nur, wenn die Nachricht noch gilt; der Empfängerkreis steckt in den angebotenen Arten des Kontos.
        if ($ttl > 0 && $this->typeActive($type)) {
            $this->app->notificationMails()->toAudience($type, $message, static fn (User $u): bool => $include($u->id));
        }
        if (!$this->typeEnabled($type) || $ttl <= 0) {
            return 0;
        }
        $audience = $this->types()[$type]['audience'];
        $json = $this->json($message);
        $items = [];
        $recipients = [];
        $subs = array_values(array_filter($this->repository()->all(), static fn (array $sub): bool => $sub['user_id'] > 0 && in_array($type, $sub['types'], true)));
        $accounts = $this->accountsOf($subs);
        foreach ($subs as $sub) {
            $uid = $sub['user_id'];
            $recipients[$uid] ??= $include($uid) && $this->inAudience($audience, $accounts[$uid] ?? null);
            if ($recipients[$uid]) {
                $items[] = ['subscription_id' => $sub['id'], 'payload' => $json];
            }
        }
        return $this->enqueue($type, $items, $urgency, min($maxTtl, self::MAX_TTL, $ttl));
    }

    /** @param string $audience all, account oder der Wert des Rechts, das die Empfänger brauchen (types()) */
    private function inAudience(string $audience, ?User $user): bool
    {
        if ($audience === 'all') {
            return true;
        }
        if ($audience === 'not_guest') {
            // Alle Angemeldeten außer der Grundrolle Gast (Listen zum Ausfüllen: Gäste gehören nie zu den Personen einer Liste)
            return $user !== null && $user->id > 0 && $user->role !== Roles::GUEST;
        }
        return $user !== null && $user->id > 0 && ($audience === 'account' || $user->can(Capability::from($audience)));
    }

    /**
     * Beim ersten Einschalten eines Bereichs mit eigener Art (Schwarzes Brett, Umfragen): die neue Art bei allen
     * bestehenden Abos der Konten aus ihrem Empfängerkreis einschalten (wie bei neuen Abos, die alle angebotenen Arten
     * bekommen). Einmalig je Art (Einstellung push_<art>_offered); danach entscheidet jedes Gerät selbst, erneutes
     * Ein- und Ausschalten des Bereichs ändert die Abos nicht mehr. Öffentliche Nachrichten am Brett (board_public)
     * bekommen bestehende Abos bei der ersten öffentlichen Nachricht (PushTriggers::boardPosted), auch die der Gäste.
     */
    public function offerTypeToExisting(string $type): int
    {
        $definition = $this->types()[$type] ?? null;
        $setting = 'push_' . $type . '_offered';
        if ($definition === null || $this->app->settings->get($setting, false)) {
            return 0;
        }
        $this->app->settings->set($setting, true);
        $now = $this->app->time()->nowUtc();
        $recipients = [];
        $count = 0;
        // Gäste (ID 0) nur bei Arten für alle (z. B. öffentliche Nachrichten am Brett).
        $guests = $definition['audience'] === 'all';
        $subs = array_values(array_filter($this->repository()->all(), static fn (array $sub): bool => ($sub['user_id'] > 0 || $guests) && !in_array($type, $sub['types'], true)));
        $accounts = $this->accountsOf($subs);
        foreach ($subs as $sub) {
            $uid = $sub['user_id'];
            $recipients[$uid] ??= $this->offered($type, $definition['audience'], $accounts[$uid] ?? null);
            if ($recipients[$uid]) {
                $values = ['types' => $this->sorted([...$sub['types'], $type])];
                if ($sub['offered'] !== null) {
                    $values['offered'] = self::union($sub['offered'], [$type]);
                }
                $this->repository()->update($sub['id'], $values, $now);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Arten, die ein Abo jetzt neu angeboten bekäme (z. B. nach einer neuen Rolle oder einem eingeschalteten Bereich),
     * einschalten: alles, was es angeboten bekommt und noch nicht kannte (offered). Abgeschaltete Arten kennt es schon,
     * sie bleiben aus. Abos ohne offered (vor dieser Regel angelegt) übernehmen beim ersten Abgleich das gerade
     * Angebotene als bekannt, ohne etwas einzuschalten: Ob dort eine Art fehlt, weil jemand sie abgeschaltet hat, ist
     * nicht mehr zu erkennen. Schreibt nur bei einer Änderung und lässt updated_at (Verfall der Gast-Abos) unberührt.
     * Läuft mit dem Abgleich alle 15 Minuten (PushTriggers::watch) und beim Öffnen der Benachrichtigungen.
     *
     * @return int Zahl der Abos, die eine Art dazubekommen haben
     */
    public function addNewTypes(): int
    {
        $subs = $this->repository()->all();
        $accounts = $this->accountsOf($subs);
        $available = [];
        $count = 0;
        $changed = [];
        foreach ($subs as $sub) {
            $uid = $sub['user_id'];
            if ($uid > 0 && !isset($accounts[$uid])) {
                continue; // Konto gibt es nicht mehr; das Abo räumt das Löschen des Kontos auf.
            }
            $available[$uid] ??= $this->availableTypes($uid > 0 ? $accounts[$uid] : null);
            $after = $this->applyNewTypes($sub, $available[$uid]);
            if ($after['types'] !== $sub['types']) {
                $count++;
                $changed[] = [$sub, $after];
            }
        }
        $this->noteChanged($changed);
        return $count;
    }

    /**
     * Wie addNewTypes für das Abo dieses Geräts (beim Öffnen der Benachrichtigungen, damit es gleich stimmt).
     *
     * @param Subscription $sub
     * @return Subscription
     */
    public function addNewTypesTo(array $sub, ?User $user): array
    {
        $after = $this->applyNewTypes($sub, $this->availableTypes($user));
        if ($after['types'] !== $sub['types']) {
            $this->noteChanged([[$sub, $after]]);
        }
        return $after;
    }

    /**
     * @param Subscription $sub
     * @param list<string> $available angebotene Arten des Kontos
     * @return Subscription
     */
    private function applyNewTypes(array $sub, array $available): array
    {
        $known = $sub['offered'];
        $new = $known === null ? [] : array_values(array_diff($available, $known, $sub['types']));
        $offered = self::union($known ?? $sub['types'], $available);
        if ($new === [] && $known !== null && array_diff($offered, $known) === []) {
            return $sub;
        }
        $types = $new === [] ? $sub['types'] : $this->sorted([...$sub['types'], ...$new]);
        $this->repository()->setTypes($sub['id'], $types, $offered);
        return ['types' => $types, 'offered' => $offered] + $sub;
    }

    /**
     * @param list<string> $types
     * @return list<string> in der üblichen Reihenfolge der Arten (wie bei neuen Abos)
     */
    private function sorted(array $types): array
    {
        $order = array_flip(array_keys($this->types()));
        $types = array_values(array_unique($types));
        usort($types, static fn (string $a, string $b): int => ($order[$a] ?? 999) <=> ($order[$b] ?? 999));
        return $types;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<string>
     */
    private static function union(array $a, array $b): array
    {
        return array_values(array_unique([...$a, ...$b]));
    }

    private function typeEnabled(string $type): bool
    {
        return $this->supported() && $this->typeActive($type);
    }

    /** Art bekannt und ihr Bereich an (auch ohne Push auf diesem Server: für die Benachrichtigungen per Mail). */
    private function typeActive(string $type): bool
    {
        $t = $this->types()[$type] ?? null;
        return $t !== null && $this->active($t);
    }

    /**
     * Mehrere Teile als einen Versand protokollieren: Ist mehr als eine Sprache an, schickt PushTriggers::perLanguage
     * je Sprache eine eigene Nachricht. Ohne diese Klammer überschrieb jeder Teil den vorigen im Protokoll, und
     * „Zuletzt verschickt“ zeigte nur die Geräte der letzten Sprache (oft „an kein Gerät“, obwohl die deutschen
     * Geräte die Nachricht bekommen hatten). Innerhalb der Klammer zählen die Geräte je Art zusammen.
     *
     * @param \Closure(): int $send
     */
    public function batch(\Closure $send): int
    {
        if ($this->batchLogged !== null) {
            return $send();
        }
        $this->batchLogged = [];
        try {
            return $send();
        } finally {
            $this->batchLogged = null;
        }
    }

    /** @param list<array{subscription_id: int, payload: string}> $items */
    private function enqueue(string $type, array $items, string $urgency = self::URGENCY, int $ttl = self::TTL): int
    {
        $now = $this->app->time()->timestamp();
        // Im Sammelversand (batch) zählen spätere Teile derselben Art zum ersten dazu, statt ihn zu ersetzen.
        $add = $this->batchLogged !== null && isset($this->batchLogged[$type]);
        if ($this->batchLogged !== null) {
            $this->batchLogged[$type] = true;
        }
        $this->log(static function (array $log) use ($type, $items, $now, $add): array {
            $before = $add && is_array($log['types'][$type] ?? null) ? (int) ($log['types'][$type]['devices'] ?? 0) : 0;
            $log['types'][$type] = ['at' => $now, 'devices' => $before + count($items)];
            return $log;
        });
        if ($items === []) {
            return 0;
        }
        $this->repository()->enqueue($items, $urgency, $ttl, $this->app->time()->nowUtc());
        $this->app->scheduler->runSoon(self::TASK_SEND);
        return count($items);
    }

    /**
     * Nutzlast als JSON. „url“ (vollständige Adresse) zusätzlich zu „route“: für Service Worker, die noch von einer
     * früheren App stammen und bis zu ihrem Austausch Nachrichten anzeigen (etwa nach einer Übernahme).
     *
     * @param Message $message
     */
    private function json(array $message): string
    {
        $message['url'] = $this->app->env->appUrl() . '#/' . ltrim($message['route'], '#/');
        // Eigenes Logo der Installation: der Service Worker kennt sonst nur das Symbol aus dem Paket
        $icon = $this->app->branding()->imageUrl(($this->app->testCopy ? 'test-' : '') . 'icon-192');
        if ($icon !== null) {
            $message['icon'] = $icon;
        }
        return (string) json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /* ---------------------------------------------------------------- */
    /* Versand                                                          */
    /* ---------------------------------------------------------------- */

    /**
     * Verschickt fällige Nachrichten aus der Warteschlange (Aufgabe push_send).
     *
     * @return int erfolgreich zugestellt
     */
    public function processQueue(int $limit = self::BATCH): int
    {
        $repo = $this->repository();
        $ts = $this->app->time()->timestamp();
        $now = gmdate('Y-m-d H:i:s', $ts);
        // Nacheinander (ohne cURL, z. B. WordPress) dauert jede Anfrage bis zu ihrem Zeitlimit: kleinere Durchgänge.
        $parallel = $this->app->http instanceof ExtendedHttpClient;
        $rows = $repo->claim($now, gmdate('Y-m-d H:i:s', $ts + self::LEASE), $parallel ? $limit : min($limit, self::BATCH_SEQUENTIAL));
        $keys = $this->vapid();
        $sent = 0;
        $tokens = []; // VAPID-Token je Push-Dienst, einmal je Lauf signiert
        $rejected = 0;
        $reason = '';
        $gone = []; // abgemeldete Abos von Konten fürs Änderungsprotokoll, je Abo einmal
        // In Teilen senden und jeden Teil gleich abschließen: Bricht der Lauf ab, kommt höchstens ein Teil doppelt.
        foreach (array_chunk($rows, $parallel ? 25 : 5) as $chunk) {
            $done = [];
            $requests = [];
            foreach ($chunk as $row) {
                $age = max(0, $ts - (int) strtotime($row['created_at'] . ' UTC'));
                if ($row['endpoint'] === null || $row['p256dh'] === null || $row['auth'] === null || $keys === null || $age >= $row['ttl']) {
                    $done[] = $row['id']; // Abo weg, kein Push möglich oder zu alt
                    continue;
                }
                try {
                    $requests[$row['id']] = $this->request(['ttl' => $row['ttl'] - $age] + $row, $keys, $tokens);
                } catch (\RuntimeException $e) {
                    error_log('Kompanie-App: Push nicht vorbereitet: ' . $e->getMessage());
                    $done[] = $row['id'];
                }
            }
            $responses = $this->sendAll($requests);
            // FCM-403 heißt nur dann „Abo gehört zu einem anderen Schlüssel“, wenn FCM andere Nachrichten dieses Teils
            // angenommen hat; sonst liegt es eher an uns (z. B. falsche Uhrzeit des Servers) und alle Abos blieben weg.
            $fcmAccepts = false;
            foreach ($responses as $id => $res) {
                $fcmAccepts = $fcmAccepts || (is_array($res) && $res['status'] >= 200 && $res['status'] < 300
                    && parse_url($requests[$id]['url'], PHP_URL_HOST) === 'fcm.googleapis.com');
            }
            $delivered = [];
            foreach ($chunk as $row) {
                if (!isset($requests[$row['id']])) {
                    continue;
                }
                $status = self::classify($responses[$row['id']] ?? new \RuntimeException('keine Antwort'), (string) $row['endpoint'], $fcmAccepts);
                if ($status === 'ok') {
                    $sent++;
                    $done[] = $row['id'];
                    $delivered[] = $row['subscription_id'];
                } elseif ($status === 'gone') {
                    $repo->delete($row['subscription_id']);
                    $rejected++;
                    $reason = self::reason($responses[$row['id']] ?? null, true);
                    if (($row['user_id'] ?? 0) > 0) {
                        $gone[$row['subscription_id']] = [['user_id' => (int) $row['user_id'], 'endpoint' => (string) $row['endpoint'],
                            'created_at' => (string) $row['subscribed_at'], 'last_sent_at' => $row['last_sent_at'], 'types' => $row['types']], self::goneReason($responses[$row['id']] ?? null)];
                    }
                } elseif ($status === 'retry' && $row['attempts'] < self::MAX_ATTEMPTS) {
                    $repo->retry($row['id'], gmdate('Y-m-d H:i:s', $ts + 300 * $row['attempts']));
                } else {
                    $done[] = $row['id'];
                    $rejected++;
                    $reason = self::reason($responses[$row['id']] ?? null, false);
                }
            }
            $repo->markSentMany($delivered, $now);
            $repo->dequeue($done);
        }
        $this->noteRemoved(array_values($gone));
        if ($sent > 0 || $rejected > 0) {
            $this->log(static function (array $log) use ($sent, $rejected, $reason, $ts): array {
                if ($sent > 0) {
                    $log['accepted'] = ['at' => $ts, 'count' => $sent];
                }
                if ($rejected > 0) {
                    $log['rejected'] = ['at' => $ts, 'count' => $rejected, 'reason' => $reason];
                }
                return $log;
            });
        }
        // Noch mehr fällig (größer als ein Durchgang): gleich weitermachen.
        $next = $repo->nextDue();
        if ($next !== null && $next <= $now) {
            $this->app->scheduler->runSoon(self::TASK_SEND);
        }
        return $sent;
    }

    /**
     * Testbenachrichtigung sofort an ein Abo.
     *
     * @param Subscription $sub
     */
    public function sendTest(array $sub): void
    {
        $keys = $this->vapid() ?? throw new ApiError(501, 'push_unsupported', I18n::t('Push-Benachrichtigungen werden auf diesem Server nicht unterstützt.'));
        $row = ['id' => 0, 'subscription_id' => $sub['id'], 'payload' => self::json(self::message($this->app->config->name(), I18n::t('Benachrichtigungen funktionieren.'), 'benachrichtigungen', 'test')),
            'urgency' => self::URGENCY, 'ttl' => 300, 'attempts' => 0, 'created_at' => '', 'endpoint' => $sub['endpoint'], 'p256dh' => $sub['p256dh'], 'auth' => $sub['auth']];
        $tokens = [];
        $res = $this->sendAll([0 => $this->request($row, $keys, $tokens)])[0] ?? new \RuntimeException('keine Antwort');
        $status = self::classify($res, $sub['endpoint']);
        if ($status === 'gone') {
            $this->repository()->delete($sub['id']);
            $this->noteRemoved([[$sub, self::goneReason($res)]]);
            throw new ApiError(410, 'push_gone', I18n::t('Der Push-Dienst kennt dieses Gerät nicht mehr. Bitte Benachrichtigungen neu aktivieren.'));
        }
        if (is_array($res) && $res['status'] === 403 && parse_url($sub['endpoint'], PHP_URL_HOST) === 'fcm.googleapis.com') {
            // Meist gehört das Abo zu einem früheren Schlüssel des Servers; das Gerät muss sich neu anmelden.
            throw new ApiError(409, 'push_key_mismatch', I18n::t('Der Push-Dienst lehnt die Nachricht ab. Bitte Benachrichtigungen aus- und wieder einschalten.'));
        }
        if ($status !== 'ok') {
            $code = $res instanceof \RuntimeException ? I18n::t('keine Verbindung') : 'HTTP ' . $res['status'];
            throw ApiError::upstream(I18n::t('Der Push-Dienst hat die Nachricht nicht angenommen ({code}).', ['code' => $code]));
        }
    }

    /**
     * @param array{payload: string, urgency: string, ttl: int, endpoint: ?string, p256dh: ?string, auth: ?string, ...} $row
     * @param array{public: string, private: string} $keys
     * @param array<string, string> $tokens VAPID-Token je Push-Dienst (Ursprung des Endpoints), für den ganzen Lauf: Das
     *        Token gilt 12 Stunden und hängt nur vom Dienst ab; eine Signatur je Dienst statt je Nachricht.
     * @return array{method: string, url: string, headers: array<string, string>, body: string}
     */
    private function request(array $row, array $keys, array &$tokens): array
    {
        $endpoint = (string) $row['endpoint'];
        $body = WebPushCrypto::encrypt($row['payload'], (string) WebPushCrypto::b64uDecode((string) $row['p256dh']), (string) WebPushCrypto::b64uDecode((string) $row['auth']));
        $audience = WebPushCrypto::audience($endpoint);
        $jwt = $tokens[$audience] ??= WebPushCrypto::vapidToken($endpoint, $keys['private'], $this->subject(), $this->app->time()->timestamp());
        return ['method' => 'POST', 'url' => $endpoint, 'body' => $body, 'headers' => [
            'Content-Type' => 'application/octet-stream',
            'Content-Encoding' => 'aes128gcm',
            'TTL' => (string) $row['ttl'],
            'Urgency' => $row['urgency'],
            'Authorization' => 'vapid t=' . $jwt . ', k=' . $keys['public'],
        ]];
    }

    /**
     * Parallel, wenn der HTTP-Client das kann (cURL), sonst nacheinander.
     *
     * @param array<int, array{method: string, url: string, headers: array<string, string>, body: string}> $requests
     * @return array<int, array{status: int, headers: array<string, string>, body: string}|\RuntimeException>
     */
    private function sendAll(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $http = $this->app->http;
        if ($http instanceof ExtendedHttpClient) {
            return $http->requestAll($requests, 10);
        }
        $out = [];
        foreach ($requests as $key => $r) {
            try {
                $out[$key] = $http->request($r['method'], $r['url'], $r['headers'], $r['body'], 10);
            } catch (\RuntimeException $e) {
                $out[$key] = $e;
            }
        }
        return $out;
    }

    /**
     * ok | gone | retry | error. FCM antwortet mit 403, wenn das Abo zu einem anderen Serverschlüssel gehört (z. B.
     * nach einer Neuinstallation): Das Abo taugt dann nie mehr und wird wie ein abgemeldetes entfernt – aber nur,
     * wenn FCM gleichzeitig andere Nachrichten angenommen hat ($fcmAccepts), unsere Anmeldung also stimmt.
     *
     * @param array{status: int, headers?: array<string, string>, body?: string}|\RuntimeException $res
     */
    private static function classify(array|\RuntimeException $res, string $endpoint, bool $fcmAccepts = false): string
    {
        if ($res instanceof \RuntimeException) {
            return 'retry';
        }
        $code = (int) $res['status'];
        $fcm = parse_url($endpoint, PHP_URL_HOST) === 'fcm.googleapis.com';
        return match (true) {
            $code >= 200 && $code < 300 => 'ok',
            $code === 404 || $code === 410 || ($code === 403 && $fcm && $fcmAccepts) => 'gone',
            $code === 429 || $code >= 500 => 'retry',
            default => 'error',
        };
    }

    /** Grund einer Ablehnung für die Einstellungen, z. B. „HTTP 403“ oder „Gerät abgemeldet (HTTP 410)“. */
    private static function reason(array|\RuntimeException|null $res, bool $gone): string
    {
        $code = is_array($res) ? 'HTTP ' . (int) $res['status'] : 'keine Verbindung';
        return $gone ? 'Gerät beim Push-Dienst abgemeldet (' . $code . ')' : $code;
    }

    /** Grund fürs Änderungsprotokoll, wenn der Push-Dienst ein Gerät nicht mehr kennt. */
    private static function goneReason(array|\RuntimeException|null $res): string
    {
        $code = is_array($res) ? 'HTTP ' . (int) $res['status'] : '';
        return 'Der Push-Dienst kennt das Gerät nicht mehr (' . $code . '), z. B. nach dem Löschen der Browserdaten, '
            . 'einer Neuinstallation der App oder wenn die Erlaubnis für Benachrichtigungen entzogen wurde';
    }

    /** Push-Dienst zur Adresse, damit man im Änderungsprotokoll erkennt, welches Gerät gemeint ist. */
    private static function serviceLabel(string $endpoint): string
    {
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        return match (true) {
            $host === 'fcm.googleapis.com' => 'Google (Chrome, Edge oder Android)',
            preg_match('/(^|\.)push\.services\.mozilla\.com$/', $host) === 1 => 'Mozilla (Firefox)',
            preg_match('/(^|\.)push\.apple\.com$/', $host) === 1 => 'Apple (iPhone, iPad oder Mac)',
            preg_match('/(^|\.)notify\.windows\.com$/', $host) === 1 => 'Windows (Edge)',
            default => $host,
        };
    }

    /**
     * Hält im Änderungsprotokoll fest, dass die Benachrichtigungen eines Kontos auf einem Gerät entfernt wurden: mit
     * Grund, Push-Dienst, seit wann sie an waren und wann zuletzt etwas ankam. Gäste nicht (keine Person dazu). So lässt
     * sich nachvollziehen, warum jemand plötzlich keine Benachrichtigungen mehr bekommt.
     *
     * @param list<array{0: array{user_id: int, endpoint: string, created_at: string, last_sent_at: string|null, types?: list<string>}, 1: string}> $removed Abo und Grund
     * @param User|string $actor wer es ausgelöst hat; ohne Anfrage einer Person ChangeLogService::SYSTEM
     */
    private function noteRemoved(array $removed, User|string $actor = ChangeLogService::SYSTEM): void
    {
        $removed = array_values(array_filter($removed, static fn (array $x): bool => $x[0]['user_id'] > 0));
        if ($removed === []) {
            return;
        }
        try {
            $users = $this->app->users->findMany(array_values(array_unique(array_map(static fn (array $x): int => $x[0]['user_id'], $removed))));
        } catch (\Throwable) {
            $users = [];
        }
        $changes = [];
        foreach ($removed as [$sub, $reason]) {
            $name = isset($users[$sub['user_id']]) ? $users[$sub['user_id']]->name : '';
            $label = $name === '' ? 'Benachrichtigungen auf einem Gerät entfernt' : 'Benachrichtigungen von ' . $name . ' auf einem Gerät entfernt';
            $changes[] = ['event', null, new Item('Benachrichtigungen', '', mb_substr($label, 0, 191), [
                'Grund' => $reason,
                'Arten' => $this->typeLabels($sub['types'] ?? []),
                'Push-Dienst' => self::serviceLabel($sub['endpoint']),
                'Eingeschaltet am' => $this->localTime($sub['created_at']),
                'Zuletzt zugestellt' => $sub['last_sent_at'] === null ? 'noch nie' : $this->localTime($sub['last_sent_at']),
            ], [], [], $sub['user_id']), true];
        }
        $this->app->changeLog()->recordMany($actor, 'app', $changes);
    }

    /**
     * Hält Einschalten (ohne Stand davor) und Ändern der Benachrichtigungen eines Kontos auf einem Gerät mit altem und
     * neuem Wert im Änderungsprotokoll fest: je Art „an“ oder „aus“ und ob Betrag und Grund in der Nachricht stehen.
     * Gäste nicht. Ohne Unterschied entsteht kein Eintrag (ChangeLogService::recordMany).
     *
     * @param list<array{0: Subscription|null, 1: Subscription}> $changes Stand davor (null = neu eingeschaltet) und danach
     * @param User|string $actor die Person selbst; neu angebotene Arten, die die App von selbst einschaltet: SYSTEM
     */
    private function noteChanged(array $changes, User|string $actor = ChangeLogService::SYSTEM): void
    {
        $changes = array_values(array_filter($changes, static fn (array $x): bool => $x[1]['user_id'] > 0));
        if ($changes === []) {
            return;
        }
        $ids = array_values(array_unique(array_map(static fn (array $x): int => $x[1]['user_id'], $changes)));
        try {
            $users = $actor instanceof User && $ids === [$actor->id] ? [$actor->id => $actor] : $this->app->users->findMany($ids);
        } catch (\Throwable) {
            $users = [];
        }
        $rows = [];
        foreach ($changes as [$before, $after]) {
            $name = isset($users[$after['user_id']]) ? $users[$after['user_id']]->name : '';
            $label = mb_substr(($name === '' ? '' : $name . ', ') . self::serviceLabel($after['endpoint']), 0, 191);
            // Je Art ein eigenes Feld „an“/„aus“ (über dieselben Arten vorher und nachher): Die Ansicht zeigt so nur die Arten,
            // die sich geändert haben, statt zweier langer Listen.
            $keys = $this->sorted([...$after['types'], ...($after['offered'] ?? []), ...($before['types'] ?? []), ...($before['offered'] ?? [])]);
            $labels = $this->types();
            $item = static function (array $sub) use ($label, $keys, $labels): Item {
                $fields = [];
                foreach ($keys as $k) {
                    $fields[$labels[$k]['label'] ?? $k] = in_array($k, $sub['types'], true) ? 'an' : 'aus';
                }
                $fields['Betrag und Grund zeigen'] = $sub['details'] ? 'an' : 'aus';
                return new Item('Benachrichtigungen', (string) $sub['id'], $label, $fields, [], [], $sub['user_id']);
            };
            $rows[] = [$before === null ? 'create' : 'update', $before === null ? null : $item($before), $item($after), false];
        }
        $this->app->changeLog()->recordMany($actor, 'app', $rows);
    }

    /**
     * @param list<string> $types
     * @return list<string> Bezeichnungen der Arten in der üblichen Reihenfolge (unbekannte mit ihrem Schlüssel)
     */
    private function typeLabels(array $types): array
    {
        $labels = $this->types();
        return array_map(static fn (string $t): string => $labels[$t]['label'] ?? $t, $this->sorted($types));
    }

    /** UTC-Zeit aus der Datenbank (JJJJ-MM-TT HH:MM:SS) als Ortszeit für das Protokoll; leer bleibt leer. */
    private function localTime(string $utc): ?string
    {
        $ts = $utc === '' ? false : strtotime($utc . ' UTC');
        return $ts === false ? null : $this->app->time()->format($ts, 'd.m.Y H:i');
    }

    /**
     * Protokoll ändern (LOG_SETTING). Fehler beim Speichern dürfen den Versand nicht stören.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private function log(\Closure $change): void
    {
        try {
            $log = $this->app->settings->get(self::LOG_SETTING);
            $log = is_array($log) ? $log : [];
            $log['types'] = is_array($log['types'] ?? null) ? $log['types'] : [];
            $this->app->settings->set(self::LOG_SETTING, $change($log));
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Protokoll der Benachrichtigungen nicht gespeichert: ' . $e->getMessage());
        }
    }

    /**
     * Protokoll für die Einstellungen: je angebotener Art der letzte Versand, neueste zuerst, dazu die
     * letzte angenommene und die letzte abgelehnte Nachricht; Zeitpunkte als ISO 8601 in der Zeitzone der Kompanie.
     *
     * @return array{types: list<array{type: string, label: string, at: string, devices: int}>, accepted: array{at: string, count: int}|null, rejected: array{at: string, count: int, reason: string}|null}
     */
    public function logStatus(): array
    {
        $log = $this->app->settings->get(self::LOG_SETTING);
        $log = is_array($log) ? $log : [];
        $time = $this->app->time();
        $iso = static fn (mixed $at): string => $time->format((int) $at, 'c');
        $sent = [];
        foreach ($this->types() as $key => $type) {
            $entry = $log['types'][$key] ?? null;
            if (is_array($entry) && is_numeric($entry['at'] ?? null) && $this->active($type)) {
                $sent[] = ['at' => (int) $entry['at'], 'item' => ['type' => $key, 'label' => $type['label'], 'at' => $iso($entry['at']), 'devices' => (int) ($entry['devices'] ?? 0)]];
            }
        }
        // Neueste zuerst; nach der Unix-Zeit, nicht nach dem Text (Sommer- und Winterzeit). usort ist stabil: bei
        // gleicher Zeit bleibt die Reihenfolge von types().
        usort($sent, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        $types = array_column($sent, 'item');
        $accepted = $log['accepted'] ?? null;
        $rejected = $log['rejected'] ?? null;
        return [
            'types' => $types,
            'accepted' => is_array($accepted) && is_numeric($accepted['at'] ?? null) ? ['at' => $iso($accepted['at']), 'count' => (int) ($accepted['count'] ?? 0)] : null,
            'rejected' => is_array($rejected) && is_numeric($rejected['at'] ?? null)
                ? ['at' => $iso($rejected['at']), 'count' => (int) ($rejected['count'] ?? 0), 'reason' => (string) ($rejected['reason'] ?? '')]
                : null,
        ];
    }

    /** Kontakt für die Push-Dienste: die Support-Adresse, sonst die Adresse der App. */
    private function subject(): string
    {
        $support = trim((string) ($this->app->packageConfig['support'] ?? ''));
        if (filter_var($support, FILTER_VALIDATE_EMAIL)) {
            return 'mailto:' . $support;
        }
        return str_starts_with($support, 'https://') ? $support : $this->app->env->appUrl();
    }

    /**
     * birthdays: Benachrichtigung am Geburtstag (an/aus, ab welcher Stunde); null ohne den Bereich Geburtstage.
     *
     * log: zuletzt verschickt je Art und zuletzt angenommen bzw. abgelehnt (logStatus).
     *
     * @return array{supported: bool, missing: string[], devices: int, accounts: int, guests: int, queued: int, reminderHour: int, birthdays: array{enabled: bool, hour: int}|null, log: array{types: list<array{type: string, label: string, at: string, devices: int}>, accepted: array{at: string, count: int}|null, rejected: array{at: string, count: int, reason: string}|null}}
     */
    public function adminStatus(): array
    {
        return ['supported' => $this->supported(), 'missing' => $this->requirements()] + $this->repository()->counts() + [
            'reminderHour' => $this->reminderHour(),
            'birthdays' => $this->app->features()->enabled('birthdays') ? $this->app->birthdays()->notifySettings() : null,
            'log' => $this->logStatus(),
        ];
    }

    public function reminderHour(): int
    {
        $h = $this->app->settings->get(self::REMINDER_HOUR_SETTING, self::REMINDER_HOUR_DEFAULT);
        return is_numeric($h) && (int) $h >= 0 && (int) $h <= 23 ? (int) $h : self::REMINDER_HOUR_DEFAULT;
    }

    public function setReminderHour(mixed $hour): void
    {
        if (!is_numeric($hour) || (int) $hour < 0 || (int) $hour > 23 || (string) (int) $hour !== (string) $hour) {
            throw ApiError::invalid(I18n::t('Bitte eine volle Stunde von 0 bis 23 angeben.'));
        }
        $this->app->settings->set(self::REMINDER_HOUR_SETTING, (int) $hour);
    }
}
