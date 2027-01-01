<?php

declare(strict_types=1);

namespace KompanieApp\Core;

use KompanieApp\Core\Auth\AccessTokenContext;
use KompanieApp\Core\Auth\Preview;
use KompanieApp\Core\Auth\PreviewEnvironment;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Config\KompanieConfig;
use KompanieApp\Core\Domain\AccessTokenService;
use KompanieApp\Core\Domain\ActivityService;
use KompanieApp\Core\Domain\LanguageService;
use KompanieApp\Core\Domain\ChangeLogService;
use KompanieApp\Core\Domain\AttendanceService;
use KompanieApp\Core\Domain\BackupEncryptionService;
use KompanieApp\Core\Domain\BackupReminderService;
use KompanieApp\Core\Domain\BackupRestoreUpload;
use KompanieApp\Core\Domain\BackupUploadService;
use KompanieApp\Core\Domain\PersonalDataExport;
use KompanieApp\Core\Domain\ReportService;
use KompanieApp\Core\Domain\BirthdayService;
use KompanieApp\Core\Domain\BoardMailService;
use KompanieApp\Core\Domain\BrandingPresetService;
use KompanieApp\Core\Domain\BrandingService;
use KompanieApp\Core\Domain\NotificationMailService;
use KompanieApp\Core\Domain\BoardService;
use KompanieApp\Core\Domain\BugReportService;
use KompanieApp\Core\Domain\CalendarFeedService;
use KompanieApp\Core\Domain\JubileeService;
use KompanieApp\Core\Domain\WorkDutyService;
use KompanieApp\Core\Domain\CalendarService;
use KompanieApp\Core\Domain\DocumentService;
use KompanieApp\Core\Domain\EmailChangeNotice;
use KompanieApp\Core\Domain\DriveClient;
use KompanieApp\Core\Domain\AdmissionService;
use KompanieApp\Core\Domain\EventAttachmentService;
use KompanieApp\Core\Domain\EventDocumentService;
use KompanieApp\Core\Domain\EventKindService;
use KompanieApp\Core\Domain\EventResponseService;
use KompanieApp\Core\Domain\EventService;
use KompanieApp\Core\Domain\Features;
use KompanieApp\Core\Domain\FileMediaStore;
use KompanieApp\Core\Domain\FormerMemberService;
use KompanieApp\Core\Domain\GalleryDriveService;
use KompanieApp\Core\Domain\GalleryService;
use KompanieApp\Core\Domain\GallerySubmissionService;
use KompanieApp\Core\Domain\NewsService;
use KompanieApp\Core\Domain\PageService;
use KompanieApp\Core\Domain\Blocks\Blocks;
use KompanieApp\Core\Domain\GalleryUploadService;
use KompanieApp\Core\Domain\VideoUploadService;
use KompanieApp\Core\Domain\GoogleConnect;
use KompanieApp\Core\Domain\JoinYearService;
use KompanieApp\Core\Domain\MemberImportService;
use KompanieApp\Core\Domain\MemberService;
use KompanieApp\Core\Domain\PollService;
use KompanieApp\Core\Domain\RankService;
use KompanieApp\Core\Domain\PasswordResetService;
use KompanieApp\Core\Domain\RegistrationService;
use KompanieApp\Core\Domain\SecondFactorService;
use KompanieApp\Core\Domain\RequestLogService;
use KompanieApp\Core\Domain\RoleService;
use KompanieApp\Core\Domain\ScoreService;
use KompanieApp\Core\Domain\SettingsService;
use KompanieApp\Core\Domain\ServerBackupService;
use KompanieApp\Core\Domain\TileLayoutService;
use KompanieApp\Core\Domain\TestSystemService;
use KompanieApp\Core\Domain\TitleService;
use KompanieApp\Core\Domain\StatusService;
use KompanieApp\Core\Domain\SoftwareVersions;
use KompanieApp\Core\Domain\Time;
use KompanieApp\Core\Domain\TranslationService;
use KompanieApp\Core\Domain\MaintenanceService;
use KompanieApp\Core\Domain\NavigationService;
use KompanieApp\Core\Domain\MemberPhotoService;
use KompanieApp\Core\Domain\InventoryReservationService;
use KompanieApp\Core\Domain\GuestHiddenService;
use KompanieApp\Core\Domain\InventoryService;
use KompanieApp\Core\Domain\OfficeService;
use KompanieApp\Core\Domain\CompanyService;
use KompanieApp\Core\Domain\ContentTranslations;
use KompanieApp\Core\Domain\SponsorService;
use KompanieApp\Core\Domain\PassiveImportService;
use KompanieApp\Core\Domain\PassiveMemberService;
use KompanieApp\Core\Domain\ListService;
use KompanieApp\Core\Domain\MailGroupService;
use KompanieApp\Core\Domain\MailingService;
use KompanieApp\Core\Domain\AttachmentService;
use KompanieApp\Core\Domain\BackupDownload;
use KompanieApp\Core\Domain\MailService;
use KompanieApp\Core\Domain\RichImageService;
use KompanieApp\Core\Domain\SignatureService;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Mail\BlockedMailer;
use KompanieApp\Core\Mail\PhpMailerMailer;
use KompanieApp\Core\Domain\UserNames;
use KompanieApp\Core\Http\Api;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Port\AuthContext;
use KompanieApp\Core\Port\BackupProvider;
use KompanieApp\Core\Port\HealthChecks;
use KompanieApp\Core\Port\PlatformVersions;
use KompanieApp\Core\Port\UpdateTarget;
use KompanieApp\Core\Port\Authenticator;
use KompanieApp\Core\Port\Cache;
use KompanieApp\Core\Port\Clock;
use KompanieApp\Core\Port\Environment;
use KompanieApp\Core\Port\FileStorage;
use KompanieApp\Core\Port\HttpClient;
use KompanieApp\Core\Port\ImageResizer;
use KompanieApp\Core\Port\Mailer;
use KompanieApp\Core\Port\MediaStore;
use KompanieApp\Core\Port\NewsSource;
use KompanieApp\Core\Port\Scheduler;
use KompanieApp\Core\Port\Settings;
use KompanieApp\Core\Port\UserDirectory;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Push\PushTriggers;
use KompanieApp\Core\Storage\CatalogRepository;
use KompanieApp\Core\Storage\EventRepository;
use KompanieApp\Core\Storage\GalleryRepository;
use KompanieApp\Core\Storage\MemberContactRepository;
use KompanieApp\Core\Storage\UserSettings;
use KompanieApp\Core\Storage\MemberRoleRepository;
use KompanieApp\Core\Storage\PenaltyRepository;
use KompanieApp\Core\Storage\PointRepository;
use KompanieApp\Core\Storage\Sql\Connection;
use KompanieApp\Core\Storage\Sql\Migrator;
use KompanieApp\Core\Storage\UserData;
use KompanieApp\Core\Telemetry\Code;
use KompanieApp\Core\Telemetry\Detail;
use KompanieApp\Core\Telemetry\Telemetry;
use KompanieApp\Core\Update\StatusReporter;
use KompanieApp\Core\Update\UpdateKey;
use KompanieApp\Core\Update\UpdateService;
use KompanieApp\Core\Update\UpdateUpload;

/**
 * Setzt den Kern aus den Umsetzungen der Ports zusammen, die ein Adapter liefert.
 * Dienste werden erst bei Bedarf erzeugt.
 */
final class App
{
    /** Wiederkehrende Aufgaben: Name => Abstand in Sekunden */
    public const TASKS = [
        GalleryService::TASK => 3600,
        GalleryService::PROCESS_TASK => 3600,
        GalleryDriveService::TASK => 3600,
        CalendarService::TASK => 3600,
        UpdateService::TASK => UpdateService::INTERVAL,
        StatusReporter::TASK => StatusReporter::INTERVAL,
        PushService::TASK_SEND => 3600,
        PushService::TASK_WATCH => PushService::WATCH_INTERVAL,
        BoardService::TASK => 3600,
        BoardService::REMIND_TASK => BoardService::REMIND_INTERVAL,
        ListService::REMIND_TASK => ListService::REMIND_INTERVAL,
        BoardMailService::TASK => BoardMailService::INTERVAL,
        MailingService::CLEANUP_TASK => 86400,
        PollService::TASK => 3600,
        BirthdayService::TASK => 3600,
        PassiveMemberService::TASK => 3600,
        JubileeService::TASK => 3600,
        BugReportService::TASK => BugReportService::INTERVAL,
        BackupUploadService::TASK => BackupUploadService::INTERVAL,
        ServerBackupService::TASK => ServerBackupService::INTERVAL,
        BackupReminderService::TASK => BackupReminderService::INTERVAL,
        ActivityService::TASK => ActivityService::INTERVAL,
        ChangeLogService::TASK => ChangeLogService::INTERVAL,
        FormerMemberService::RETENTION_TASK => FormerMemberService::RETENTION_INTERVAL,
        RegistrationService::TASK => RegistrationService::INTERVAL,
        PasswordResetService::TASK => PasswordResetService::INTERVAL,
    ];

    /**
     * Einstellung: Version, für die die Aufgaben zuletzt eingeplant wurden. Eingeplant wird nicht bei
     * jeder Anfrage, sondern beim Speichern von Einstellungen (Features, SettingsService, Updates),
     * im Cron und nach einem Update bzw. einer Migration (dann passt diese Einstellung nicht mehr).
     */
    public const PLAN_SETTING = 'tasks_planned';

    /** Einstellung: letzter Lauf einer Hintergrundaufgabe (Unix-Zeit, für die Statusmeldungen) */
    public const TASK_RUN_SETTING = 'tasks_last_run';

    /** @var array<string, object> */
    private array $services = [];

    /** Adressen und Eckdaten; Adressen geschützter Dateien tragen in der Vorschau deren Parameter (PreviewEnvironment). */
    public readonly Environment $env;

    /** Wer die Anfrage stellt – in der Vorschau die gewählte Rolle (Auth\Preview); ohne Vorschau der Adapter selbst. */
    public readonly AuthContext $authContext;

    private readonly Preview $preview;

    /** Zugriffstoken für KI-Assistenten der laufenden Anfrage (Auth\AccessTokenContext); liegt unter der Vorschau. */
    private readonly AccessTokenContext $tokenContext;

    public function __construct(
        public readonly Connection $db,
        public readonly Settings $settings,
        public readonly Cache $cache,
        public readonly HttpClient $http,
        public readonly FileStorage $files,
        public readonly ImageResizer $images,
        public readonly Scheduler $scheduler,
        public readonly NewsSource $news,
        public readonly Clock $clock,
        Environment $env,
        AuthContext $authContext,
        public readonly Authenticator $authenticator,
        public readonly UserDirectory $users,
        public readonly KompanieConfig $config,
        public readonly ?UpdateTarget $updateTarget = null,
        public readonly ?BackupProvider $backup = null,
        public readonly ?HealthChecks $healthChecks = null,
        /** @var array<string, mixed> update.json des Pakets: updatesUrl, trustedKeys, statusUrl, kompanie, support */
        public readonly array $packageConfig = [],
        /** Mailversand; ohne Angabe PHPMailer über SMTP mit den Einstellungen (MailService). Tests setzen einen Test-Mailer. */
        private readonly ?Mailer $customMailer = null,
        /** Where the website is served (Issue #273); null where there is none (WordPress manages its own pages). */
        public readonly ?\KompanieApp\Core\Port\WebsiteHost $websiteHost = null,
        /** Versionen der Plattform (WordPress, Theme, Plugins) für Admins; null ohne Plattform (eigenständige Version). */
        public readonly ?PlatformVersions $platformVersions = null,
        /**
         * Testsystem (Testkopie): eine zweite Installation, oft mit den Daten der echten App. Sie verschickt
         * weder Mails noch Push-Nachrichten und legt nichts in Google Drive ab. Der Adapter gibt dazu $http nur lesend.
         */
        public readonly bool $testCopy = false,
        /** Verbindung mit einer WordPress-Webseite; null, wo es keine gibt (die App ist selbst ein Plugin). */
        public readonly ?\KompanieApp\Core\Port\SiteLink $siteLink = null,
        /** Schalter „Testsystem“ in den Einstellungen; null, wo es keinen gibt (WordPress-Plugin). */
        public readonly ?\KompanieApp\Core\Port\TestSystem $testSystem = null,
        /** Name, Farben und Logo in der App einstellbar (Einstellungen → Aussehen); nur in der eigenständigen Version. */
        public readonly bool $ownBranding = false,
    ) {
        // Vorschau „App als Rolle ansehen“ (Issue #63): Wer die Anfrage stellt und die Adressen geschützter Dateien gehen
        // über die Vorschau – so gilt sie überall gleich, ohne dass Dienste oder Adapter sie kennen müssen.
        // Basissprache der Kompanie: Sprache der Inhalte und Vorgabe, bis die Anfrage ihre Sprache setzt (Http\Api). Beim
        // neutralen Paket steht sie in der Installation (Ersteinrichtung, ADR 0012), sonst in kompanie.json.
        if ($ownBranding && $config->neutral()) {
            $config->overrideLanguage($settings->get(LanguageService::BASE_SETTING));
        }
        I18n::setBase($config->language());
        // Zugang für KI-Assistenten: Trägt die Anfrage ein Token, stellt sie die Person des Zugangs (AccessTokenService).
        $this->tokenContext = new AccessTokenContext($authContext, fn (): AccessTokenService => $this->accessTokens());
        $this->preview = new Preview($this->tokenContext, fn (): RoleService => $this->roles(), fn (): UserDirectory => $this->users);
        $this->authContext = $this->preview;
        $this->env = new PreviewEnvironment($env, $this->preview);
        // Eigene Bereichsnamen der Installation (Issue #362) gehen überall vor kompanie.json.
        // In einer weiteren Sprache die Namen, die der Admin für sie eingetragen hat (TranslationService).
        $config->overrideSections(fn (): array => $this->navigation()->sectionOverrides(
            $this->features()->enabled('directory'),
            $this->features()->enabled('offices'),
            I18n::locale(),
        ));
        // Eigener Name und eigene Farben (Einstellungen → Aussehen) ebenso
        if ($ownBranding) {
            $config->overrideBranding(fn (): array => $this->branding()->own());
        }
    }

    /**
     * Wer die Anfrage stellt; ohne Anmeldung ein Gast ohne Konto (ID 0) mit den Rechten der Rolle Gast, die auch ohne
     * Anmeldung gilt. Nur zum Lesen von Bereichen, die Gast sehen kann, nie für Eigenes oder Änderungen.
     */
    public function viewer(): User
    {
        return $this->authContext->currentUser() ?? $this->anonymous();
    }

    /** Besucher ohne Anmeldung: Gast ohne Konto (ID 0) mit den Rechten der Rolle Gast. */
    public function anonymous(): User
    {
        return new User(0, '', '', \KompanieApp\Core\Auth\Roles::GUEST, $this->roles()->guestCapabilities());
    }

    /** Hat, wer die Anfrage stellt, dieses Recht? Ohne Anmeldung zählen die Rechte von Gast (viewer). */
    public function can(\KompanieApp\Core\Auth\Capability $capability): bool
    {
        return $this->viewer()->can($capability);
    }

    /** Vorschau „App als Rolle ansehen“ der laufenden Anfrage (Issue #63). */
    public function preview(): Preview
    {
        return $this->preview;
    }

    /** Läuft die Ersteinrichtung eines neutralen Pakets noch? Dann fragt sie auch Sprache, Name, Logo und Farben ab (ADR 0012). */
    public function setupBranding(): bool
    {
        return $this->ownBranding && $this->config->neutral() && !(bool) $this->settings->get(\KompanieApp\Core\Http\Api::SETUP_SETTING, false);
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->db, $this->settings);
    }

    /** Einstellung mit der tatsächlich laufenden Version (liest der Installer im Reparaturmodus). */
    public const VERSION_SETTING = 'running_version';

    /** Ausstehende Migrationen ausführen und die laufende Version festhalten. */
    public function upgrade(): void
    {
        $migrator = $this->migrator();
        // Vor den Migrationen merken, ob die Installation schon bestand (für die Bereiche, s. u.).
        $existing = $migrator->current() > 0;
        $migrated = false;
        if ($migrator->pending()) {
            $migrator->migrate();
            $migrated = true;
        }
        $this->features()->initialize($existing);
        $this->roles()->initialize($existing);
        // Einreichungen der Galerie (Issue #286): Standardrolle und Benachrichtigungen bei eingeschalteter Galerie
        try {
            $this->gallerySubmissions()->initialize($existing);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Einreichungen der Galerie nicht eingerichtet: ' . $e->getMessage());
        }
        // Galerie verwalten: die Standardrolle bekommt einmalig manage_gallery
        try {
            $this->galleryUploads()->initialize();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Recht „Galerie verwalten“ nicht ergänzt: ' . $e->getMessage());
        }
        // News im Editor der WordPress-Seite schreiben: Standardrolle „News verwalten“ einmalig auch für die Quelle site
        try {
            $this->newsService()->initialize();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Rolle „News verwalten“ nicht angelegt: ' . $e->getMessage());
        }
        // Fehlermeldungen zuerst an die Admins: Benachrichtigungen dazu einmalig auf bestehenden Geräten einschalten
        try {
            $this->bugReports()->initialize();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Eingang der Fehlermeldungen nicht eingerichtet: ' . $e->getMessage());
        }
        // Die laufende Version festhalten: Fehlt später die Datei VERSION, weiß der Installer trotzdem,
        // welche Hauptversion installiert ist (auch nach einem abgebrochenen oder händischen Wechsel).
        // Reine Hilfsinformation: Ein Fehler beim Schreiben darf keinen Aufruf scheitern lassen.
        $version = $this->env->version();
        try {
            if (\KompanieApp\Core\Update\Version::valid($version) && $this->settings->get(self::VERSION_SETTING) !== $version) {
                $this->settings->set(self::VERSION_SETTING, $version);
            }
        } catch (\Throwable $e) {
            error_log('Kompanie-App: laufende Version nicht gespeichert: ' . $e->getMessage());
        }
        // Nach einem Update oder einer Migration neu einplanen (neue Aufgaben, geänderte Abstände).
        // Sonst nicht: Eine normale Anfrage soll die Aufgaben weder lesen noch schreiben.
        if ($migrated || $this->settings->get(self::PLAN_SETTING) !== $version) {
            try {
                $this->scheduleTasks();
            } catch (\Throwable $e) {
                error_log('Kompanie-App: Aufgaben nicht eingeplant: ' . $e->getMessage());
            }
        }
        $this->notifyInstalledUpdate();
    }

    /** Die laufende Version hat die App selbst eingespielt: einmal an alle, die Updates einspielen dürfen. */
    private function notifyInstalledUpdate(): void
    {
        try {
            $notice = $this->updates()->takeInstalledNotice();
            if ($notice !== null) {
                // Nach dem Umstieg auf das gemeinsame Paket (ADR 0014) fehlt der Update-Schlüssel noch.
                $keyMissing = ($this->updates()->status()['key']['set'] ?? true) === false;
                $this->pushTriggers()->updateInstalled($notice['version'], $notice['from'], $notice['withdrawn'], $keyMissing);
            }
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Benachrichtigung zum eingespielten Update nicht eingereiht: ' . $e->getMessage());
        }
    }

    /**
     * Plant die wiederkehrenden Aufgaben ein bzw. aus, je nach Einrichtung. Aufrufen, wenn sich
     * die Einrichtung geändert hat (nicht bei jeder Anfrage, siehe PLAN_SETTING).
     */
    public function scheduleTasks(): void
    {
        $gallery = $this->features()->enabled('gallery') && $this->gallery()->isConfigured();
        $wanted = [
            GalleryService::TASK => $gallery,
            GalleryService::PROCESS_TASK => $gallery,
            // Einreichungen und hochgeladene Bilder nach Google Drive: stündlich als Rückfall, nach dem Hochladen vorgezogen.
            GalleryDriveService::TASK => !$this->testCopy && $gallery && $this->gallery()->driveConfigured(),
            // Termine der App liest der Kalender direkt aus der Datenbank: nichts zu erneuern.
            CalendarService::TASK => $this->features()->enabled('calendar') && $this->calendar()->isConfigured() && !$this->calendar()->inApp(),
            UpdateService::TASK => $this->updates()->configured(),
            StatusReporter::TASK => $this->statusReporter()->enabled(),
            // Versand: stündlich als Rückfall, sonst nach dem Einreihen vorgezogen (Scheduler::runSoon).
            PushService::TASK_SEND => $this->push()->supported(),
            // Abgleich auch ohne Push, wenn Benachrichtigungen per Mail möglich sind.
            PushService::TASK_WATCH => ($this->push()->supported() || $this->mail()->configured())
                && ($this->features()->enabled('calendar') || $this->features()->enabled('news') || $this->features()->enabled('events')),
            // Schwarzes Brett: abgelaufene Nachrichten stündlich löschen (die API liefert sie ohnehin nicht mehr).
            BoardService::TASK => $this->features()->enabled('board'),
            // Erinnerungen an ungelesene Nachrichten (Issue #576): alle 15 Minuten prüfen.
            BoardService::REMIND_TASK => $this->features()->enabled('board'),
            // Listen zum Ausfüllen (Issue #572): alle 15 Minuten prüfen, ob eine Erinnerung vor dem Ausfüllschluss fällig ist.
            ListService::REMIND_TASK => $this->features()->enabled('lists'),
            // Mails vom Brett (Issue #172): alle 15 Minuten als Rückfall, nach dem Einreihen vorgezogen; nur eingerichtet.
            // Dieselbe Aufgabe versendet die E-Mails aus der Verwaltung und die Benachrichtigungen per Mail (MailService::runQueue).
            BoardMailService::TASK => $this->mail()->configured(),
            // E-Mails aus der Verwaltung: täglich die nach einem Jahr löschen (auch bei ausgeschaltetem Bereich).
            MailingService::CLEANUP_TASK => true,
            // Umfragen: stündlich prüfen, ob eine in höchstens 24 Stunden endet (Erinnerung, einmal je Umfrage).
            PollService::TASK => $this->features()->enabled('polls'),
            // Geburtstage: stündlich, benachrichtigt aber erst ab der eingestellten Stunde (Standard 7 Uhr) Ortszeit und je Geburtstag einmal am Tag.
            BirthdayService::TASK => $this->features()->enabled('birthdays'),
            // Geburtstage der Passiven: stündlich, erinnert ab derselben Stunde, nur mit eingestellten Altern.
            PassiveMemberService::TASK => $this->features()->enabled(PassiveMemberService::FEATURE) && $this->passives()->birthdayAges() !== [],
            // Jubiläen: stündlich, schickt die Übersicht in der ersten Januarwoche einmal ab der Stunde der Geburtstage.
            JubileeService::TASK => $this->jubilees()->levels() !== [],
            // Fehlermeldungen (Issue #64): stündlich als Rückfall, nach dem Weiterleiten vorgezogen; räumt auch ohne
            // Empfänger den Eingang auf (erledigte Meldungen nach 30 Tagen).
            BugReportService::TASK => true,
            // Sicherung in Google Drive: täglich prüfen, wöchentlich hochladen.
            BackupUploadService::TASK => $this->backupUpload()->active(),
            // Sicherung auf dem eigenen Server: täglich prüfen, wöchentlich sichern.
            ServerBackupService::TASK => $this->serverBackup()->active(),
            // Hinweis an die Admins, wenn die Sicherung veraltet oder fehlgeschlagen ist: täglich prüfen.
            BackupReminderService::TASK => $this->backup !== null,
            // Nutzungsauswertung (Issue #175): täglich Einträge je Person nach 90 Tagen und Pseudonyme nach 31 Tagen löschen.
            ActivityService::TASK => true,
            // Änderungsprotokoll: täglich Einträge nach der eingestellten Frist löschen.
            ChangeLogService::TASK => true,
            // Ehemalige nach Ablauf der Aufbewahrungsfrist löschen: täglich, nur mit eingestellter Frist.
            FormerMemberService::RETENTION_TASK => $this->formerMembers()->retention()['years'] > 0,
            // Selbstregistrierung (Issue #314): stündlich abgelaufene Anfragen löschen, auch nach dem Ausschalten.
            RegistrationService::TASK => true,
            // „Passwort vergessen“: Mails gleich nach der Anfrage (runSoon), sonst stündlich Abgelaufenes löschen.
            PasswordResetService::TASK => $this->authenticator->mode() === 'form',
        ];
        foreach ($wanted as $task => $on) {
            $on ? $this->scheduler->schedule($task, self::TASKS[$task]) : $this->scheduler->unschedule($task);
        }
        $version = $this->env->version();
        if ($this->settings->get(self::PLAN_SETTING) !== $version) {
            $this->settings->set(self::PLAN_SETTING, $version);
        }
        // Schlüssel für Web Push gleich anlegen, nicht erst bei der ersten (womöglich gleichzeitigen) Anfrage. Scheitert
        // das (z. B. OpenSSL ohne nutzbare Konfiguration), darf das Einplanen der übrigen Aufgaben nicht scheitern.
        try {
            $this->push()->publicKey();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Schlüssel für Benachrichtigungen nicht erzeugt: ' . $e->getMessage());
        }
    }

    /**
     * Führt eine geplante Aufgabe aus. Fehler werden protokolliert und als Fehlercode gezählt
     * (Statusmeldungen, nur mit Zustimmung), nicht weitergeworfen.
     */
    /**
     * Änderungsprotokoll: Hat die tägliche Aufgabe ein Update eingespielt oder eine zurückgezogene Version ersetzt
     * (UpdateService, Eintrag „last“ neu und erfolgreich), kommt das mit „System“ als Urheber hinein.
     */
    private function logAutoUpdate(mixed $before): void
    {
        $last = $this->updates()->status()['last'] ?? null;
        if (!is_array($last) || $last === $before || empty($last['ok']) || !in_array($last['kind'] ?? '', ['auto', 'withdrawn'], true)) {
            return;
        }
        $to = is_string($last['to'] ?? null) ? $last['to'] : '';
        $from = is_string($last['from'] ?? null) ? $last['from'] : '';
        $this->changeLog()->event(ChangeLogService::SYSTEM, $last['kind'] === 'auto'
            ? 'Update auf Version ' . $to . ' automatisch eingespielt'
            : 'Zurückgezogene Version ' . $from . ' automatisch durch Version ' . $to . ' ersetzt');
    }

    /**
     * Neue Version, die nicht automatisch eingespielt wurde (automatische Updates aus oder gesperrt, neue Hauptversion,
     * zurückgestellt, Voraussetzungen fehlen): einmal je Version an alle, die Updates einspielen dürfen.
     */
    private function notifyUpdate(): void
    {
        try {
            $notice = $this->updates()->takeNotice();
            if ($notice !== null) {
                $this->pushTriggers()->updateAvailable($notice['version'], $notice['major']);
            }
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Benachrichtigung zu neuer Version nicht eingereiht: ' . $e->getMessage());
        }
    }

    public function runTask(string $task): void
    {
        $this->noteTaskRun();
        try {
            // Wartungsmodus (Issue #42): alles außer Updates und Statusmeldungen wartet; die Push-Warteschlange
            // bleibt liegen und wird nach dem Ende verschickt.
            if (!MaintenanceService::runsDuringMaintenance($task) && $this->maintenance()->active()) {
                return;
            }
            if ($task === GalleryService::TASK && $this->features()->enabled('gallery')) {
                $this->gallery()->runTask(25);
                $error = (string) ($this->gallery()->status()['error'] ?? '');
                if ($error !== '') {
                    $this->telemetry()->record(Code::GallerySync, Detail::fromMessage($error), $error);
                }
            } elseif ($task === GalleryService::PROCESS_TASK && $this->features()->enabled('gallery')) {
                $this->gallery()->runProcessTask(25);
                $this->gallerySubmissions()->pruneOrphans();
                $this->videoUploads()->prune();
                // Fertig aufbereitete Uploads in Alben aus Drive dorthin bringen (eigene Aufgabe mit eigenem Zeitbudget)
                if ($this->galleryDrive()->hasWaiting()) {
                    $this->scheduler->runSoon(GalleryDriveService::TASK);
                }
            } elseif ($task === GalleryDriveService::TASK && $this->features()->enabled('gallery')) {
                $this->galleryDrive()->runTask();
                if ($this->galleryDrive()->hasWaiting()) {
                    $this->scheduler->runSoon(GalleryDriveService::TASK);
                }
            } elseif ($task === CalendarService::TASK && $this->features()->enabled('calendar')) {
                $error = $this->calendar()->refreshIfStale();
                if ($error !== null) {
                    $this->telemetry()->record(Code::CalendarFetch, Detail::of($this->calendar()->source(), Detail::fromMessage($error)), $error);
                }
                $this->eventResponses()->cleanup();
                $this->calendarFeed()->archive();
            } elseif ($task === UpdateService::TASK) {
                $this->updateUploads()->prune();
                $this->backupRestoreUploads()->prune();
                $last = $this->updates()->status()['last'] ?? null;
                try {
                    $this->updates()->runTask();
                } finally {
                    $this->logAutoUpdate($last);
                    $this->notifyUpdate();
                }
            } elseif ($task === StatusReporter::TASK) {
                $this->statusReporter()->runTask();
            } elseif ($task === PushService::TASK_SEND) {
                $this->push()->processQueue();
            } elseif ($task === PushService::TASK_WATCH) {
                // Eingereihtes gleich verschicken, nicht erst im nächsten Lauf von push_send: Mit WP-Cron oder dem
                // Pseudo-Cron käme das sonst erst mit dem nächsten Cron-Aufruf bzw. Seitenaufruf.
                if ($this->pushTriggers()->watch() > 0) {
                    $this->push()->processQueue();
                }
            } elseif ($task === BoardService::TASK) {
                $this->board()->cleanup();
            } elseif ($task === BoardService::REMIND_TASK && $this->features()->enabled('board')) {
                if ($this->board()->sendReminders() > 0) {
                    $this->push()->processQueue();
                }
            } elseif ($task === ListService::REMIND_TASK && $this->features()->enabled('lists')) {
                if ($this->lists()->sendReminders() > 0) {
                    $this->push()->processQueue();
                }
            } elseif ($task === BoardMailService::TASK) {
                $this->mail()->runQueue();
            } elseif ($task === MailingService::CLEANUP_TASK) {
                $this->mailings()->cleanup();
                $this->notificationMails()->cleanup();
            } elseif ($task === PollService::TASK && $this->features()->enabled('polls')) {
                $this->polls()->remind();
            } elseif ($task === BirthdayService::TASK && $this->features()->enabled('birthdays')) {
                $this->birthdays()->notifyToday();
            } elseif ($task === PassiveMemberService::TASK) {
                $this->passives()->remindBirthdays();
            } elseif ($task === JubileeService::TASK) {
                $this->jubilees()->sendOverview();
            } elseif ($task === BugReportService::TASK) {
                $this->bugReports()->runTask();
            } elseif ($task === BackupUploadService::TASK) {
                $before = $this->backupUpload()->status()['last_ok'] ?? null;
                $this->backupUpload()->runTask();
                if (($this->backupUpload()->status()['last_ok'] ?? null) !== $before) {
                    $this->changeLog()->event(ChangeLogService::SYSTEM, 'Sicherung automatisch in Google Drive hochgeladen');
                }
            } elseif ($task === ServerBackupService::TASK) {
                $before = $this->serverBackup()->status()['last_ok'] ?? null;
                $this->serverBackup()->runTask();
                if (($this->serverBackup()->status()['last_ok'] ?? null) !== $before) {
                    $this->changeLog()->event(ChangeLogService::SYSTEM, 'Sicherung auf dem Server automatisch erstellt');
                }
            } elseif ($task === BackupReminderService::TASK) {
                $this->backupReminder()->runTask();
            } elseif ($task === ActivityService::TASK) {
                $this->activity()->prune();
                // Anfragen-Protokoll: Dateien nach der Frist löschen
                $this->requestLog()->prune();
            } elseif ($task === ChangeLogService::TASK) {
                $this->changeLog()->prune();
            } elseif ($task === FormerMemberService::RETENTION_TASK) {
                $this->formerMembers()->purgeExpired();
            } elseif ($task === RegistrationService::TASK) {
                $this->registrations()->runTask();
            } elseif ($task === PasswordResetService::TASK) {
                $this->passwordResets()->runTask();
            }
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Aufgabe ' . $task . ' fehlgeschlagen: ' . $e->getMessage());
            // Die Statusmeldung selbst nicht zählen (sonst meldete sie beim nächsten Mal ihr eigenes Scheitern),
            // Fehler der Update-Liste zählt UpdateService schon.
            // Ebenso nicht zugestellte Fehlermeldungen (das Cockpit war nicht erreichbar, kein Fehler der App).
            if (!in_array($task, [StatusReporter::TASK, BugReportService::TASK], true) && !($task === UpdateService::TASK && $e instanceof ApiError)) {
                $this->telemetry()->record(Code::TaskFailed, Detail::of($task, Detail::className($e)), Detail::describe($e));
            }
        }
    }

    /** Letzten Lauf merken, höchstens alle fünf Minuten geschrieben (mehrere Aufgaben laufen oft zusammen). */
    private function noteTaskRun(): void
    {
        try {
            $now = $this->time()->timestamp();
            $last = $this->settings->get(self::TASK_RUN_SETTING);
            if (!is_numeric($last) || $now - (int) $last >= 300) {
                $this->settings->set(self::TASK_RUN_SETTING, $now);
            }
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Lauf der Aufgaben nicht vermerkt: ' . $e->getMessage());
        }
    }

    /**
     * Schwere PHP-Fehler in der App als Fehlercode zählen (in der Statusmeldung nur Code und Ursache, der Text
     * nur im Fehlerprotokoll). Ruft der Adapter
     * einmal je Anfrage auf; Fehler anderer Plugins oder Programme zählen nicht. Bei WordPress läuft vorher
     * dessen eigener Fehler-Handler (Fehlerseite ohne exit), danach diese Funktion.
     */
    public function watchFatals(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        register_shutdown_function(function (): void {
            $e = error_get_last();
            if ($e !== null) {
                $this->recordFatal($e);
            }
        });
    }

    /**
     * Zählt einen schweren PHP-Fehler, wenn er in der App passiert ist (höchstens einmal je Anfrage).
     *
     * @param array{type?: int, file?: string, line?: int, message?: string} $error wie error_get_last()
     */
    public function recordFatal(array $error): void
    {
        static $recorded = false;
        // Im Paket liegt der Kern unter <Plugin bzw. App>/core: dann zählt der ganze Ordner der App,
        // in der Entwicklung (packages/core/src) nur der Kern.
        $root = (basename(__DIR__) === 'core' ? dirname(__DIR__) : __DIR__) . DIRECTORY_SEPARATOR;
        if ($recorded || !in_array($error['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)
            || !str_starts_with((string) ($error['file'] ?? ''), $root)) {
            return;
        }
        $recorded = true;
        // Bei zu wenig Speicher scheitert auch das Zählen; dann eben nicht.
        try {
            $message = (string) ($error['message'] ?? '');
            $kind = match (true) {
                str_contains($message, 'Allowed memory size') => 'memory',
                str_contains($message, 'Maximum execution time') => 'time_limit',
                default => pathinfo((string) $error['file'], PATHINFO_FILENAME),
            };
            $type = match ($error['type']) {
                E_PARSE => 'parse',
                E_COMPILE_ERROR => 'compile',
                default => 'error',
            };
            $this->telemetry()->record(Code::PhpFatal, Detail::of($type, $kind), $message . ' (' . basename((string) $error['file']) . ':' . (int) ($error['line'] ?? 0) . ')');
        } catch (\Throwable) {
        }
    }

    public function push(): PushService
    {
        return $this->service(PushService::class, fn () => new PushService($this));
    }

    /**
     * Ein Konto wurde gelöscht (in der App oder bei WordPress im Backend): alle eigenen Daten entfernen (Issue #24,
     * Löschung nach DSGVO): Punkte, Strafen, Anwesenheit, Dienstgrad mit Verlauf, Titel, Zusatzrollen, Push-Abos, Signatur
     * samt Bildern, Einstellungen des Kontos und Mails vom Brett an sie (Warteschlange und Protokoll). Was die Person für
     * andere eingetragen hat, bleibt („eingetragen von: gelöschtes Konto“), ebenso ihre Nachrichten am Schwarzen Brett mit
     * darin eingefügter Signatur und ihre Einträge im Verlauf des Bretts (Verfasser bzw. Bearbeiter dann „gelöschtes
     * Konto“). Bei Umfragen verschwinden Teilnahme und Antworten, auch
     * anonyme (über das Pseudonym); die Umfragen, die sie angelegt hat, bleiben. Ihr Geburtstag und ihre Ausnahmen bei
     * den Rechten werden gelöscht, ebenso noch nicht versandte Fehlermeldungen mit ihrem Namen. Inventar und sein Verlauf
     * bleiben (dort steht nur, wer etwas geändert hat; angezeigt dann als „gelöschtes Konto“). Aus der Nutzungsauswertung
     * (Issue #175) verschwinden ihre Einträge, „zuletzt aktiv“ und ihr Pseudonym; die Tageszahlen ohne Personenbezug bleiben.
     */
    public function userDeleted(int $userId, bool $keepChronicle = false, bool $keepAccount = false): bool
    {
        // $keepChronicle: nur die persönlichen Angaben (UserData::CHRONICLE bleibt); $keepAccount: auch das Konto bleibt
        // (Aufbewahrungsfrist für Ehemalige).
        // Dateien offener Einreichungen der Galerie (Issue #286); die Zeilen löscht UserData::purge.
        try {
            $this->gallerySubmissions()->userDeleted($userId);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Einreichungen der Galerie nicht gelöscht: ' . $e->getMessage());
        }
        $ok = UserData::purge($this->db, $userId, PollService::existingSecret($this->settings), $keepChronicle, $keepAccount);
        // Noch nicht gespeicherte Dateianhänge samt Dateien (Anhänge gespeicherter Nachrichten und Mails bleiben bei ihnen).
        try {
            $this->attachments()->deleteDraftsOf($userId);
        } catch (\Throwable $e) {
            $ok = false;
            error_log('Kompanie-App: Entwürfe von Anhängen nicht gelöscht: ' . $e->getMessage());
        }
        $this->roles()->forget($userId); // Fehler gehen nach oben (wie bisher: Löschen meldet 500)
        try {
            $this->activity()->forget($userId);
        } catch (\Throwable $e) {
            $ok = false;
            error_log('Kompanie-App: Pseudonym der Nutzungsauswertung nicht gelöscht: ' . $e->getMessage());
        }
        // Änderungsprotokoll: Einträge über die Person verlieren ihre Werte (nach der Aufbewahrungsfrist für Ehemalige nur
        // die persönlicher Angaben); was sie selbst geändert hat, bleibt mit ihrem Namen bis zur Frist.
        try {
            $this->changeLog()->forgetSubject($userId, $keepChronicle);
        } catch (\Throwable $e) {
            $ok = false;
            error_log('Kompanie-App: Werte im Änderungsprotokoll nicht gelöscht: ' . $e->getMessage());
        }
        return $ok;
    }

    /** Aufbewahrungsfrist schon abgelaufen: wieder eingetragene Angaben zur Mitgliedschaft löschen (FormerMemberService). */
    public function purgeMembershipAgain(int $userId): bool
    {
        $ok = UserData::purgeMembership($this->db, $userId);
        $this->changeLog()->forgetSubject($userId, true);
        return $ok;
    }

    public function pushTriggers(): PushTriggers
    {
        return $this->service(PushTriggers::class, fn () => new PushTriggers($this, $this->push()));
    }

    public function telemetry(): Telemetry
    {
        return $this->service(Telemetry::class, fn () => new Telemetry(
            $this->settings,
            $this->scheduler,
            $this->time(),
            fn (): bool => $this->statusReporter()->enabled(),
            StatusReporter::TASK,
        ));
    }

    public function features(): Features
    {
        return $this->service(Features::class, fn () => new Features($this));
    }

    public function api(): Api
    {
        return $this->service(Api::class, fn () => new Api($this));
    }

    public function time(): Time
    {
        return $this->service(Time::class, fn () => new Time($this->clock));
    }

    public function events(): EventService
    {
        return $this->service(EventService::class, fn () => new EventService(new EventRepository($this->db), $this->time(), false, fn (): ContentTranslations => $this->contentTranslations()));
    }

    /** Termine des internen Kalenders in der App (Quelle „app“), getrennt von den öffentlichen. */
    public function internalEvents(): EventService
    {
        return $this->service('internal_events', fn () => new EventService(new EventRepository($this->db, EventRepository::INTERNAL), $this->time(), true, fn (): ContentTranslations => $this->contentTranslations()));
    }

    public function scores(): ScoreService
    {
        return $this->service(ScoreService::class, fn () => new ScoreService(
            new PointRepository($this->db),
            new PenaltyRepository($this->db),
            new CatalogRepository($this->db),
            $this->users,
            new UserNames($this->users),
            $this->time(),
            $this->roles(),
        ));
    }

    public function ranks(): RankService
    {
        return $this->service(RankService::class, fn () => new RankService($this));
    }

    public function documents(): DocumentService
    {
        return $this->service(DocumentService::class, fn () => new DocumentService($this));
    }

    public function attendance(): AttendanceService
    {
        return $this->service(AttendanceService::class, fn () => new AttendanceService($this));
    }

    /** Zu- und Absagen bei Terminen des internen Kalenders. */
    public function eventResponses(): EventResponseService
    {
        return $this->service(EventResponseService::class, fn () => new EventResponseService($this));
    }

    /** Kalender-Abo: persönliche Adresse für Google/Apple/Outlook (Issue #571). */
    public function calendarFeed(): CalendarFeedService
    {
        return $this->service(CalendarFeedService::class, fn () => new CalendarFeedService($this));
    }

    public function eventKinds(): EventKindService
    {
        return $this->service(EventKindService::class, fn () => new EventKindService($this));
    }

    /** Aufnahmen: Anwärter, die die Voraussetzung für die Aufnahme als Mitglied erfüllen */
    public function admissions(): AdmissionService
    {
        return $this->service(AdmissionService::class, fn () => new AdmissionService($this));
    }

    public function board(): BoardService
    {
        return $this->service(BoardService::class, fn () => new BoardService($this));
    }

    /** Bilder in formatierten Inhalten (Issue #172) */
    public function richImages(): RichImageService
    {
        return $this->service(RichImageService::class, fn () => new RichImageService($this));
    }

    /** Signaturen der Konten (Issue #172) */
    public function signatures(): SignatureService
    {
        return $this->service(SignatureService::class, fn () => new SignatureService($this));
    }

    /** Kompanieadresse und SMTP (Issue #172) */
    public function mail(): MailService
    {
        return $this->service(MailService::class, fn () => new MailService($this));
    }

    /** Mails vom Schwarzen Brett (Issue #172) */
    public function boardMail(): BoardMailService
    {
        return $this->service(BoardMailService::class, fn () => new BoardMailService($this));
    }

    /** Benachrichtigungen zusätzlich per E-Mail */
    public function notificationMails(): NotificationMailService
    {
        return $this->service(NotificationMailService::class, fn () => new NotificationMailService($this));
    }

    /** Datensicherung als Datei herunterladen (<App>/sicherung) */
    public function backupDownload(): BackupDownload
    {
        return $this->service(BackupDownload::class, fn () => new BackupDownload($this));
    }

    /** Dateianhänge (Schwarzes Brett, E-Mails aus der Verwaltung) */
    public function attachments(): AttachmentService
    {
        return $this->service(AttachmentService::class, fn () => new AttachmentService($this));
    }

    /** Anhänge an Terminen aus Google Kalender (Dateien aus Drive) */
    public function eventAttachments(): EventAttachmentService
    {
        return $this->service(EventAttachmentService::class, fn () => new EventAttachmentService($this));
    }

    /** Dokumente aus „Dokumente“ an Terminen der App */
    public function eventDocuments(): EventDocumentService
    {
        return $this->service(EventDocumentService::class, fn () => new EventDocumentService($this));
    }

    /** E-Mails aus der Verwaltung (Bereich mail) */
    public function mailings(): MailingService
    {
        return $this->service(MailingService::class, fn () => new MailingService($this));
    }

    /** Mailgruppen für die E-Mails aus der Verwaltung (Standardgruppen und eigene) */
    public function mailGroups(): MailGroupService
    {
        return $this->service(MailGroupService::class, fn () => new MailGroupService($this));
    }

    /** Mailer mit den aktuellen Einstellungen (jedes Mal neu: Einstellungen können sich geändert haben). */
    public function mailer(): Mailer
    {
        if ($this->testCopy) {
            return new BlockedMailer();
        }
        return $this->customMailer ?? new PhpMailerMailer($this->mail()->config());
    }

    public function hasCustomMailer(): bool
    {
        return $this->customMailer !== null;
    }

    public function polls(): PollService
    {
        return $this->service(PollService::class, fn () => new PollService($this));
    }

    public function birthdays(): BirthdayService
    {
        return $this->service(BirthdayService::class, fn () => new BirthdayService($this));
    }

    /** Jubiläen der Mitgliedschaft (Kachel „Jubiläen“, Issue #574). */
    public function jubilees(): JubileeService
    {
        return $this->service(JubileeService::class, fn () => new JubileeService($this));
    }

    public function joinYears(): JoinYearService
    {
        return $this->service(JoinYearService::class, fn () => new JoinYearService($this));
    }

    /** „Für Gäste ausblenden“ je Person */
    public function guestHidden(): GuestHiddenService
    {
        return $this->service(GuestHiddenService::class, fn () => new GuestHiddenService($this));
    }

    /** Eigene Namen je weiterer Sprache (Plan „Mehrsprachigkeit“) */
    public function translations(): TranslationService
    {
        return $this->service(TranslationService::class, fn () => new TranslationService($this));
    }

    /** Inhalte je weiterer Sprache (Plan „Mehrsprachigkeit“, PR 9b) */
    public function contentTranslations(): ContentTranslations
    {
        return $this->service(ContentTranslations::class, fn () => new ContentTranslations($this));
    }

    /** Sprachen der App: eingeschaltete und die Wahl je Konto (Plan „Mehrsprachigkeit“) */
    public function languages(): LanguageService
    {
        return $this->service(LanguageService::class, fn () => new LanguageService($this->settings, new UserSettings($this->db)));
    }

    /** Anordnung der Kacheln: persönlich je Konto und Vorgabe für alle */
    public function tileLayouts(): TileLayoutService
    {
        return $this->service(TileLayoutService::class, fn () => new TileLayoutService(new UserSettings($this->db), $this->settings));
    }

    public function memberPhotos(): MemberPhotoService
    {
        return $this->service(MemberPhotoService::class, fn () => new MemberPhotoService($this));
    }

    public function inventory(): InventoryService
    {
        return $this->service(InventoryService::class, fn () => new InventoryService($this));
    }

    /** Inventar vormerken (Material für ein Mitglied an Tagen in der Zukunft) */
    public function inventoryReservations(): InventoryReservationService
    {
        return $this->service(InventoryReservationService::class, fn () => new InventoryReservationService($this));
    }

    /** Nutzungsauswertung (Issue #175) */
    /** Zugriffstoken der laufenden Anfrage (Zugang für KI-Assistenten) */
    public function tokenContext(): AccessTokenContext
    {
        return $this->tokenContext;
    }

    /** Zugänge für KI-Assistenten (Plan „MCP-Server“) */
    public function accessTokens(): AccessTokenService
    {
        return $this->service(AccessTokenService::class, fn () => new AccessTokenService($this));
    }

    /** Anmeldung per OAuth für KI-Assistenten (Plan „MCP-Server“, Schritt 3) */
    public function oauth(): \KompanieApp\Core\Domain\OAuthService
    {
        return $this->service(\KompanieApp\Core\Domain\OAuthService::class, fn () => new \KompanieApp\Core\Domain\OAuthService($this));
    }

    /** MCP-Endpunkt für KI-Assistenten (Plan „MCP-Server“, Schritt 2) */
    public function mcp(): \KompanieApp\Core\Mcp\McpServer
    {
        return $this->service(\KompanieApp\Core\Mcp\McpServer::class, fn () => new \KompanieApp\Core\Mcp\McpServer($this));
    }

    public function activity(): ActivityService
    {
        return $this->service(ActivityService::class, fn () => new ActivityService($this));
    }

    public function requestLog(): RequestLogService
    {
        return $this->service(RequestLogService::class, fn () => new RequestLogService($this));
    }

    /** Änderungsprotokoll: wer wann was angelegt, geändert oder gelöscht hat */
    public function changeLog(): ChangeLogService
    {
        return $this->service(ChangeLogService::class, fn () => new ChangeLogService($this));
    }

    public function titles(): TitleService
    {
        return $this->service(TitleService::class, fn () => new TitleService($this));
    }

    public function offices(): OfficeService
    {
        return $this->service(OfficeService::class, fn () => new OfficeService($this));
    }

    /** Sponsoren (Issue #279, Bereich sponsors) */
    public function sponsors(): SponsorService
    {
        return $this->service(SponsorService::class, fn () => new SponsorService($this));
    }

    /** Passive (Bereich passive): eigene Einträge ohne Konto, mit Betreuer */
    public function passives(): PassiveMemberService
    {
        return $this->service(PassiveMemberService::class, fn () => new PassiveMemberService($this));
    }

    public function passiveImport(): PassiveImportService
    {
        return $this->service(PassiveImportService::class, fn () => new PassiveImportService($this));
    }

    /** Kompanieliste (Issue #280, Bereich companies) */
    public function companies(): CompanyService
    {
        return $this->service(CompanyService::class, fn () => new CompanyService($this));
    }

    public function lists(): ListService
    {
        return $this->service(ListService::class, fn () => new ListService($this));
    }

    /** Arbeitsdienste: einteilen, selbst melden, absagen, Stand nach dem Dienst. */
    public function workDuties(): WorkDutyService
    {
        return $this->service(WorkDutyService::class, fn () => new WorkDutyService($this));
    }

    public function members(): MemberService
    {
        return $this->service(MemberService::class, fn () => new MemberService(
            $this->users,
            $this->scores(),
            $this->authenticator,
            $this->cache,
            $this->roles(),
            fn (User $user): ?string => $this->formerMembers()->previousRole($user),
            $this->memberContacts(),
            $this->time(),
            new UserSettings($this->db),
            fn (int $id, string $old, string $new) => $this->admissions()->baseRoleSet($id, $old, $new),
            fn (int $id, string $oldEmail) => (new EmailChangeNotice($this))->send($id, $oldEmail),
        ));
    }

    /** Handynummer und Adresse der Konten (MemberService, Listen) */
    public function memberContacts(): MemberContactRepository
    {
        return $this->service(MemberContactRepository::class, fn () => new MemberContactRepository($this->db));
    }

    /** Selbstregistrierung: Zugang beantragen, freigeben, ablehnen (Issue #314) */
    public function registrations(): RegistrationService
    {
        return $this->service(RegistrationService::class, fn () => new RegistrationService($this));
    }

    /**
     * Das Passwort eines Kontos ist neu, gleich auf welchem Weg (App, Link aus der Mail, Kommandozeile, WordPress): Wie die
     * Sitzungen enden die Zugänge für KI-Assistenten, die Adresse des Kalender-Abos und ältere Links zum Zurücksetzen.
     */
    public function passwordChanged(int $userId): void
    {
        $this->accessTokens()->revokeAllFor($userId);
        $this->calendarFeed()->revokeAll($userId);
        $this->passwordResets()->forget($userId);
    }

    /** „Passwort vergessen“ per E-Mail (nur mit dem Anmeldeformular der App) */
    public function passwordResets(): PasswordResetService
    {
        return $this->service(PasswordResetService::class, fn () => new PasswordResetService($this));
    }

    /** Zweiter Faktor (nur mit dem Anmeldeformular der App) */
    public function secondFactor(): SecondFactorService
    {
        return $this->service(SecondFactorService::class, fn () => new SecondFactorService($this));
    }

    public function formerMembers(): FormerMemberService
    {
        return $this->service(FormerMemberService::class, fn () => new FormerMemberService($this));
    }

    public function memberImport(): MemberImportService
    {
        return $this->service(MemberImportService::class, fn () => new MemberImportService($this));
    }

    public function roles(): RoleService
    {
        return $this->service(RoleService::class, fn () => new RoleService($this->settings, $this->config, $this->users, new MemberRoleRepository($this->db), $this->time()));
    }

    public function calendar(): CalendarService
    {
        return $this->service(CalendarService::class, fn () => new CalendarService($this->settings, $this->http, $this->cache, $this->time(), $this->drive(), $this->internalEvents()));
    }

    public function drive(): DriveClient
    {
        return $this->service(DriveClient::class, fn () => new DriveClient($this->settings, $this->http, $this->cache, $this->files, $this->time()));
    }

    /** „Mit Google verbinden“ (Beginn, Rückkehr von Google, Trennen) */
    public function googleConnect(): GoogleConnect
    {
        return $this->service(GoogleConnect::class, fn () => new GoogleConnect($this));
    }

    public function maintenance(): MaintenanceService
    {
        return $this->service(MaintenanceService::class, fn () => new MaintenanceService($this));
    }

    /** Schalter „Testsystem“ (Einstellungen → Testsystem) */
    public function testSystemSwitch(): TestSystemService
    {
        return $this->service(TestSystemService::class, fn () => new TestSystemService($this));
    }

    /** Name, Texte, Farben und Logo der Installation (Einstellungen → Aussehen) */
    public function branding(): BrandingService
    {
        return $this->service(BrandingService::class, fn () => new BrandingService($this));
    }

    /** Gespeicherte Varianten des Aussehens */
    public function brandingPresets(): BrandingPresetService
    {
        return $this->service(BrandingPresetService::class, fn () => new BrandingPresetService($this));
    }

    public function navigation(): NavigationService
    {
        return $this->service(NavigationService::class, fn () => new NavigationService($this->settings, $this->translations()));
    }

    public function settingsService(): SettingsService
    {
        return $this->service(SettingsService::class, fn () => new SettingsService($this));
    }

    public function updates(): UpdateService
    {
        return $this->service(UpdateService::class, fn () => new UpdateService(
            $this->settings,
            $this->http,
            $this->files,
            $this->time(),
            $this->env->version(),
            $this->updateTarget,
            $this->backup,
            $this->packageConfig,
            $this->telemetry(),
            $this->backupUpload(),
            UpdateKey::needed($this->packageConfig) ? new UpdateKey($this->settings, $this->http, $this->packageConfig, $this->env->version(), $this->testCopy, fn (): string => $this->statusReporter()->installationId()) : null,
        ));
    }

    /** Passwort für Sicherungen, verschlüsselte Sicherungen */
    public function backupEncryption(): BackupEncryptionService
    {
        return $this->service(BackupEncryptionService::class, fn () => new BackupEncryptionService($this));
    }

    /** Auskunft nach Art. 15 DSGVO: alle Daten einer Person */
    public function personalData(): PersonalDataExport
    {
        return $this->service(PersonalDataExport::class, fn () => new PersonalDataExport($this));
    }

    /** Bericht als PDF: Daten mehrerer Bereiche für einen Zeitraum */
    public function reports(): ReportService
    {
        return $this->service(ReportService::class, fn () => new ReportService($this));
    }

    /** Sicherungen automatisch in Google Drive */
    public function backupUpload(): BackupUploadService
    {
        return $this->service(BackupUploadService::class, fn () => new BackupUploadService($this));
    }

    /** Sicherungen automatisch auf dem eigenen Server, Liste der Sicherungen dort */
    public function serverBackup(): ServerBackupService
    {
        return $this->service(ServerBackupService::class, fn () => new ServerBackupService($this));
    }

    /** Benachrichtigung der Admins bei Problemen mit der Datensicherung */
    public function backupReminder(): BackupReminderService
    {
        return $this->service(BackupReminderService::class, fn () => new BackupReminderService($this));
    }

    public function status(): StatusService
    {
        return $this->service(StatusService::class, fn () => new StatusService($this));
    }

    /** Genaue Versionen von PHP, Datenbank und Plattform, nur für Admins (GET /admin/status) */
    public function softwareVersions(): SoftwareVersions
    {
        return $this->service(SoftwareVersions::class, fn () => new SoftwareVersions($this));
    }

    /** Fehlermeldungen an die Betreuer der App (Issue #64) */
    public function bugReports(): BugReportService
    {
        return $this->service(BugReportService::class, fn () => new BugReportService($this));
    }

    public function statusReporter(): StatusReporter
    {
        return $this->service(StatusReporter::class, fn () => new StatusReporter($this));
    }

    public function gallery(): GalleryService
    {
        return $this->service(GalleryService::class, fn () => new GalleryService(
            new GalleryRepository($this->db),
            $this->drive(),
            $this->files,
            $this->images,
            $this->settings,
            $this->env,
            $this->time(),
            $this->scheduler,
            $this->cache,
            $this->mediaStore(),
            fn (): ContentTranslations => $this->contentTranslations(),
            fn (): bool => $this->features()->enabled('gallery') && $this->anonymous()->can(\KompanieApp\Core\Auth\Capability::ViewGallery),
        ));
    }

    /**
     * Darf, wer anfragt, ein Bild oder Video der Galerie sehen (GalleryService::deliverPhoto, deliverVideo)? Dieselben
     * Rechte wie GET /gallery; bei ausgeschaltetem Bereich niemand.
     *
     * @return \Closure(bool): array{0: bool, 1: bool} intern → [darf sehen, angemeldet]
     */
    public function galleryAccess(): \Closure
    {
        return function (bool $intern): array {
            $may = $this->features()->enabled('gallery')
                && ($this->can(\KompanieApp\Core\Auth\Capability::ViewGalleryInternal)
                    || (!$intern && $this->can(\KompanieApp\Core\Auth\Capability::ViewGallery)));
            return [$may, $this->authContext->currentUser() !== null];
        };
    }

    /** Alben der App und hochgeladene Bilder (Issue #285) */
    public function galleryUploads(): GalleryUploadService
    {
        return $this->service(GalleryUploadService::class, fn () => new GalleryUploadService($this));
    }

    /** Quelle der News und News in der App (Einstellung news_source). */
    public function newsService(): NewsService
    {
        return $this->service(NewsService::class, fn () => new NewsService($this));
    }

    public function pages(): PageService
    {
        return $this->service(PageService::class, fn () => new PageService($this));
    }

    /** Website for visitors (Issue #273, area website) */
    public function website(): \KompanieApp\Core\Domain\WebsiteService
    {
        return $this->service(\KompanieApp\Core\Domain\WebsiteService::class, fn () => new \KompanieApp\Core\Domain\WebsiteService($this));
    }

    /** Vorgefertigte Blöcke (eigene Seiten): Typen, Prüfung, Ausgabe. */
    public function blocks(): Blocks
    {
        return $this->service(Blocks::class, fn () => new Blocks($this));
    }

    /** Update-Paket in Stücken hochladen (statt es herunterzuladen) */
    public function updateUploads(): UpdateUpload
    {
        return $this->service(UpdateUpload::class, fn () => new UpdateUpload($this->files, $this->time()));
    }

    /** Sicherung zum Wiederherstellen in Stücken hochladen */
    public function backupRestoreUploads(): BackupRestoreUpload
    {
        return $this->service(BackupRestoreUpload::class, fn () => new BackupRestoreUpload($this->files, $this->time()));
    }

    /** Videos in Stücken hochladen (Issue #350) */
    public function videoUploads(): VideoUploadService
    {
        return $this->service(VideoUploadService::class, fn () => new VideoUploadService($this));
    }

    /** Einreichungen und hochgeladene Bilder in Google Drive ablegen (mit vollem Drive-Zugriff) */
    public function galleryDrive(): GalleryDriveService
    {
        return $this->service(GalleryDriveService::class, fn () => new GalleryDriveService($this));
    }

    public function gallerySubmissions(): GallerySubmissionService
    {
        return $this->service(GallerySubmissionService::class, fn () => new GallerySubmissionService($this));
    }

    /** Eigene Originale der Galerie auf dem Server (Issue #284) */
    public function mediaStore(): MediaStore
    {
        return $this->service(MediaStore::class, fn () => new FileMediaStore($this->files));
    }

    /**
     * @template T of object
     * @param string $id Klasse, oder ein eigener Name bei mehreren Diensten derselben Klasse
     * @param callable(): T $factory
     * @return T
     */
    private function service(string $id, callable $factory): object
    {
        return $this->services[$id] ??= $factory();
    }
}
