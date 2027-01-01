<?php

declare(strict_types=1);

namespace KompanieApp\Core\Push;

use KompanieApp\Core\App;
use KompanieApp\Core\Domain\BoardService;
use KompanieApp\Core\Domain\GuestHiddenService;
use KompanieApp\Core\Domain\PassiveMemberService;
use KompanieApp\Core\Domain\RankService;
use KompanieApp\Core\Domain\StatusService;
use KompanieApp\Core\I18n\I18n;

/**
 * Wann eine Benachrichtigung entsteht (Issue #19):
 *
 * - neue Punkte bzw. Strafen: nur an das betroffene Mitglied (bei Strafen Betrag und Grund nur, wenn das Mitglied
 *   „Details anzeigen“ eingeschaltet hat);
 * - öffentlicher Termin neu oder Datum, Uhrzeit oder Ort geändert: an Gäste und Konten ohne Kalender;
 * - interner Kalender neu oder geändert (Abgleich mit dem letzten Stand; beim ersten Lauf nur merken): an
 *   Mitglieder mit Kalender, damit nichts doppelt kommt;
 * - bei geänderten Terminen steht in der Nachricht nur, was sich geändert hat (vorher → jetzt), nicht der ganze Termin;
 * - neue Neuigkeiten (Abgleich mit dem letzten Stand): an alle Abonnenten;
 * - Erinnerung an die Termine von morgen, einmal am Tag ab der eingestellten Uhrzeit;
 * - Dienstgrad geändert bzw. Titel neu verliehen: nur an das betroffene Mitglied;
 * - neue Nachricht am Schwarzen Brett (Issue #5): an alle Mitglieder und Anwärter samt Verfasser, bei öffentlichen
 *   Nachrichten auch an Gäste und Konten ohne Brett (Art board_public), dringend und höchstens bis zum Ablauf der
 *   Nachricht zustellbar; Ändern löst nichts aus (auch nicht, wenn eine Nachricht öffentlich wird);
 * - Erinnerung an eine Nachricht am Brett (Issue #576): einmal zum eingestellten Zeitpunkt an alle, die sie noch nicht
 *   gelesen haben (Aufgabe board_reminders);
 * - neue Umfrage (Issue #4): an alle Mitglieder außer dem, der sie angelegt hat; Erinnerung 24 Stunden vor dem Ende an
 *   alle Mitglieder ohne Antwort (einmal je Umfrage, Aufgabe poll_reminders);
 * - Geburtstag (Issue #1): am Tag selbst ab der eingestellten Stunde (Standard 7 Uhr) an alle Mitglieder außer dem Geburtstagskind, nur für Geburtstage,
 *   die die Person anderen zeigt (einmal je Geburtstag und Tag, Aufgabe birthday_notifications).
 */
final class PushTriggers
{
    /** @var array<int, string> Sprache je Konto (LanguageService::forRecipient), je Lauf gemerkt */
    private array $locales = [];

    public function __construct(private readonly App $app, private readonly PushService $push)
    {
    }

    /** Sprache, in der ein Konto Push bekommt; Gäste (0) in der Ausgangssprache. */
    private function localeOf(int $userId): string
    {
        return $this->locales[$userId] ??= $userId > 0 ? $this->app->languages()->forRecipient($userId) : I18n::base();
    }

    /**
     * Nachricht für eine Person in ihrer Sprache.
     *
     * @param \Closure(): array{title: string, body: string, route: string, tag: string, image?: string} $build
     * @return array{title: string, body: string, route: string, tag: string, image?: string}
     */
    private function forUser(int $userId, \Closure $build): array
    {
        return I18n::in($this->localeOf($userId), $build);
    }

    /**
     * Nachricht an viele: je eingeschalteter Sprache eine eigene, an die Konten mit dieser Sprache (Gäste: Deutsch). Ist
     * nur Deutsch an, ein einziger Versand wie bisher. $send baut die Nachricht in der aktuellen Sprache und schickt sie
     * an die, die $only zulässt (null: alle).
     *
     * @param \Closure((\Closure(int): bool)|null): int $send
     */
    private function perLanguage(\Closure $send): int
    {
        $languages = $this->app->languages()->enabled();
        if (count($languages) === 1) {
            return I18n::in($languages[0], static fn (): int => $send(null));
        }
        // Alle Sprachen zusammen sind ein Versand: im Protokoll („Zuletzt verschickt“) die Geräte aller Sprachen.
        return $this->push->batch(function () use ($languages, $send): int {
            $count = 0;
            foreach ($languages as $lang) {
                $count += I18n::in($lang, fn (): int => $send(fn (int $uid): bool => $this->localeOf($uid) === $lang));
            }
            return $count;
        });
    }

    /**
     * Beide Bedingungen (null zählt als „alle“).
     *
     * @param (\Closure(int): bool)|null $a
     * @param (\Closure(int): bool)|null $b
     * @return (\Closure(int): bool)|null
     */
    private static function both(?\Closure $a, ?\Closure $b): ?\Closure
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }
        return static fn (int $uid): bool => $a($uid) && $b($uid);
    }

    /** @param array<int, array<string, mixed>> $rows gebuchte Punkte (ScoreService::givePoints) */
    public function pointsAdded(array $rows): void
    {
        $label = $this->app->config->sectionLabel('points', 'Punkte');
        $messages = [];
        foreach ($rows as $r) {
            $value = (float) $r['points'];
            $body = ($value > 0 ? '+' : '−') . self::number(abs($value)) . ' – ' . (string) $r['reason'];
            $messages[] = [(int) $r['user_id'], $this->forUser((int) $r['user_id'], static fn (): array => PushService::message(
                $value < 0 ? I18n::t('{points} abgezogen', ['points' => $label]) : I18n::t('{points} erhalten', ['points' => $label]),
                $body,
                'meins/punkte/' . $r['id'],
                'punkte-' . $r['id'],
            ))];
        }
        // Alle Personen einer Buchung gemeinsam (Abos mit einer Abfrage, ein INSERT in die Warteschlange)
        $this->push->notifyUsers(PushService::TYPE_POINTS, $messages);
    }

    /**
     * Mit Abzeichen des neuen Dienstgrads als Bild (PNG, 256 Pixel), wenn es eins gibt (Issue #17).
     *
     * @param array{to_title: string, kind: string, to_rank_id?: int|null} $entry Verlaufseintrag (RankService::change)
     */
    public function rankChanged(int $userId, array $entry): void
    {
        $label = $this->app->config->rankLabel();
        $rankId = ($entry['to_rank_id'] ?? null) !== null ? (int) $entry['to_rank_id'] : null;
        $image = $rankId !== null ? $this->app->ranks()->badgePushImage($rankId) : null;
        $ranks = $this->app->ranks();
        // Bezeichnung in der Sprache der Person (eigener Name je Sprache, sonst die deutsche)
        $this->push->notifyUser($userId, PushService::TYPE_RANKS, $this->forUser($userId, static fn (): array => PushService::message(
            $entry['kind'] === RankService::KIND_PROMOTION ? I18n::t('Beförderung') : I18n::t('{rank} geändert', ['rank' => $label]),
            $entry['to_title'] !== ''
                ? I18n::t('Dein {rank}: {title}', ['rank' => $label, 'title' => $rankId !== null ? $ranks->displayTitle($rankId, $entry['to_title']) : $entry['to_title']])
                : I18n::t('Du hast keinen {rank} mehr.', ['rank' => $label]),
            'meins/dienstgrad',
            'dienstgrad',
            $image,
        )));
    }

    /** @param list<string> $titles neu verliehene Titel (TitleService::assign) */
    public function titlesAdded(int $userId, array $titles): void
    {
        if ($titles === []) {
            return;
        }
        $this->push->notifyUser($userId, PushService::TYPE_TITLES, $this->forUser($userId, static fn (): array => PushService::message(
            I18n::t('Neuer Titel'),
            count($titles) === 1
                ? I18n::t('Dir wurde der Titel „{title}“ verliehen.', ['title' => $titles[0]])
                : I18n::t('Dir wurden die Titel {titles} verliehen.', ['titles' => implode(', ', array_map(static fn (string $t): string => I18n::t('„{title}“', ['title' => $t]), $titles))]),
            'meins',
            'titel',
        )));
    }

    /**
     * Neue Nachricht am Brett (Issue #172): Überschrift „<Brett>: <Verfasser>“, Text = Titel der Nachricht. Zustellbar
     * bis zum Enddatum, höchstens PushService::MAX_TTL (Obergrenze der Push-Dienste): Das begrenzt nur, wie lange ein
     * ausgeschaltetes Gerät die Benachrichtigung nachgeliefert bekommt, nicht, wie lange die Nachricht sichtbar ist.
     *
     * Öffentliche Nachrichten (audience public) gehen zusätzlich an Gäste und Konten ohne Brett; bei der ersten bekommen
     * bestehende Abos dieser Geräte die Art board_public einmalig dazu (PushService::offerTypeToExisting).
     *
     * Nachrichten für Kompanien oder Personen gehen nur an deren Geräte (BoardService::readerIds) und die des Verfassers.
     *
     * @param array{id: int, title: string, author_name: string|null, expires_at: string|null, audience?: string, audience_ids?: list<int>} $item neue Nachricht (BoardService::create)
     */
    public function boardPosted(array $item, int $authorId): int
    {
        $expires = $item['expires_at'] !== null ? (int) strtotime($item['expires_at']) : 0;
        $ttl = min($expires - $this->app->time()->timestamp(), PushService::MAX_TTL);
        $public = ($item['audience'] ?? null) === BoardService::AUDIENCE_PUBLIC;
        // Öffentliche Nachrichten gehen auch an Gäste: ohne Namen, wenn der Verfasser für sie ausgeblendet ist
        $author = $public && $this->app->guestHidden()->isHidden($authorId) ? null : $item['author_name'];
        $label = fn (): string => $this->app->config->sectionLabel('board', 'Schwarzes Brett') . ($author !== null ? ': ' . $author : '');
        if ($public) {
            $this->push->offerTypeToExisting(PushService::TYPE_BOARD_PUBLIC);
        }
        $only = $this->app->board()->readerIds(['audience' => (string) ($item['audience'] ?? BoardService::AUDIENCE_MEMBERS), 'audience_ids' => $item['audience_ids'] ?? []]);
        $board = $this->app->board();
        $german = $board->repository()->find((int) $item['id'])['title'] ?? $item['title'];
        // Je Sprache der Empfänger: Bezeichnung des Bereichs und Titel aus der Fassung dieser Sprache (sonst deutsch).
        return $this->perLanguage(fn (?\Closure $lang): int => $this->push->notifyBoard(
            PushService::message($label(), $board->titleIn((int) $item['id'], $german, I18n::locale()), 'brett/' . $item['id'], 'brett-' . $item['id']),
            $authorId,
            $ttl,
            $public,
            $only,
            $lang,
        ));
    }

    /**
     * Erinnerung an eine Nachricht am Brett (Issue #576, BoardService::sendReminders): an alle, die sie noch nicht gelesen
     * haben; zustellbar höchstens bis zum Ende der Nachricht.
     *
     * @param array{id: int, title: string, expires_at: string} $message gespeicherte Nachricht (UTC)
     * @param list<int> $userIds
     */
    public function boardReminder(array $message, array $userIds): int
    {
        $ttl = min((int) strtotime($message['expires_at'] . ' UTC') - $this->app->time()->timestamp(), PushService::MAX_TTL);
        $unread = array_flip($userIds);
        $board = $this->app->board();
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_BOARD_REMINDER,
            PushService::message(
                I18n::t('{board}: noch nicht gelesen', ['board' => $this->app->config->sectionLabel('board', I18n::t('Schwarzes Brett'))]),
                $board->titleIn($message['id'], $message['title'], I18n::locale()),
                'brett/' . $message['id'],
                'brett-' . $message['id'],
            ),
            self::both(static fn (int $uid): bool => isset($unread[$uid]), $only) ?? static fn (int $uid): bool => true,
            'high',
            $ttl,
            PushService::MAX_TTL,
        ));
    }

    /**
     * Neue Umfrage (Issue #4): an alle Mitglieder außer dem, der sie angelegt hat; zustellbar höchstens bis zum Ende.
     *
     * @param array{id: int, title: string, ends_at: string|null} $poll
     */
    public function pollCreated(array $poll, int $creatorId): int
    {
        $label = $this->app->config->sectionLabel('polls', 'Umfragen');
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_POLLS,
            PushService::message(
                I18n::t('{polls}: neue Umfrage', ['polls' => $label]),
                $poll['ends_at'] !== null ? I18n::t('{title} (bis {end})', ['title' => $this->app->polls()->titleIn($poll['id'], $poll['title'], I18n::locale()), 'end' => $this->pollEnd($poll['ends_at'])]) : $this->app->polls()->titleIn($poll['id'], $poll['title'], I18n::locale()),
                'umfragen/' . $poll['id'],
                'umfrage-' . $poll['id'],
            ),
            self::both(static fn (int $uid): bool => $uid !== $creatorId, $only) ?? static fn (int $uid): bool => true,
            'high',
            $this->ttlUntil($poll['ends_at']),
        ));
    }

    /**
     * Erinnerung 24 Stunden vor dem Ende (PollService::remind): an alle Mitglieder, die noch nicht teilgenommen haben.
     *
     * @param array{id: int, title: string, ends_at: string|null} $poll
     * @param list<int> $voters
     */
    public function pollReminder(array $poll, array $voters): int
    {
        $voted = array_flip($voters);
        $label = $this->app->config->sectionLabel('polls', 'Umfragen');
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_POLLS,
            PushService::message(
                I18n::t('{polls}: endet bald', ['polls' => $label]),
                $poll['ends_at'] !== null
                    ? I18n::t('{title} – noch bis {end}. Du hast noch nicht teilgenommen.', ['title' => $this->app->polls()->titleIn($poll['id'], $poll['title'], I18n::locale()), 'end' => $this->pollEnd($poll['ends_at'])])
                    : I18n::t('{title}. Du hast noch nicht teilgenommen.', ['title' => $this->app->polls()->titleIn($poll['id'], $poll['title'], I18n::locale())]),
                'umfragen/' . $poll['id'],
                'umfrage-' . $poll['id'],
            ),
            self::both(static fn (int $uid): bool => !isset($voted[$uid]), $only) ?? static fn (int $uid): bool => true,
            'high',
            $this->ttlUntil($poll['ends_at']),
        ));
    }

    /**
     * Geburtstag heute (Issue #1, BirthdayService::notifyToday): an alle Mitglieder außer dem Geburtstagskind, das Alter
     * nur, wenn die Person es freigegeben hat; zustellbar höchstens bis Mitternacht (Zeitzone der Kompanie).
     */
    public function birthday(int $userId, string $name, ?int $age): int
    {
        $title = $this->app->config->sectionLabel('birthdays', 'Geburtstage');
        $midnight = $this->app->time()->today()->modify('+1 day')->getTimestamp();
        // Für Gäste ausgeblendet: nicht an Gäste, auch wenn die Rolle Gast Geburtstage sehen darf
        $hidden = $this->app->guestHidden()->isHidden($userId);
        $include = fn (int $uid): bool => $uid !== $userId && (!$hidden || GuestHiddenService::seesAll($this->app->users->find($uid)));
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_BIRTHDAYS,
            PushService::message(
                $title,
                $age !== null ? I18n::t('Heute hat {name} Geburtstag (wird {age})', ['name' => $name, 'age' => $age]) : I18n::t('Heute hat {name} Geburtstag', ['name' => $name]),
                'termine',
                'geburtstag-' . $userId,
            ),
            self::both($include, $only) ?? static fn (int $uid): bool => true,
            'high',
            $midnight - $this->app->time()->timestamp(),
        ));
    }

    /**
     * Geburtstag eines Passiven (PassiveMemberService::remindBirthdays): an alle, die Passive verwalten und Geburtsdaten
     * sehen dürfen; zustellbar bis zum Ende des Geburtstags (Zeitzone der Kompanie).
     */
    public function passiveBirthday(int $passiveId, string $name, string $date, int $age, int $days): int
    {
        $body = static fn (): string => match ($days) {
            0 => I18n::t('{name} wird heute {age} Jahre alt.', ['name' => $name, 'age' => $age]),
            1 => I18n::t('{name} wird morgen {age} Jahre alt.', ['name' => $name, 'age' => $age]),
            default => I18n::t('{name} wird am {date} {age} Jahre alt.', ['name' => $name, 'date' => substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.', 'age' => $age]),
        };
        $end = (new \DateTimeImmutable($date, $this->app->time()->timezone()))->modify('+1 day')->getTimestamp();
        $reminds = fn (int $uid): bool => PassiveMemberService::remindsBirthdays($this->app->users->find($uid));
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_PASSIVE_BIRTHDAYS,
            PushService::message(I18n::t('Geburtstag eines Passiven'), $body(), 'verwaltung/passive', 'passiv-geburtstag-' . $passiveId),
            self::both($reminds, $only) ?? $reminds,
            PushService::URGENCY,
            $end - $this->app->time()->timestamp(),
            PushService::MAX_TTL,
        ));
    }

    /**
     * Jubiläen (JubileeService::sendOverview): zum Jahresbeginn an alle, die Jubiläen sehen, wie viele es dieses Jahr
     * gibt; zustellbar bis zum Ende der ersten Januarwoche.
     */
    public function jubileeOverview(int $year, int $count, int $ttl): int
    {
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_JUBILEES,
            PushService::message(
                I18n::t('Jubiläen {year}', ['year' => $year]),
                I18n::tn('Dieses Jahr gibt es {count} Jubiläum.', 'Dieses Jahr gibt es {count} Jubiläen.', $count),
                'verwaltung/jubilaeen',
                'jubilaeen-' . $year,
            ),
            $only ?? static fn (int $uid): bool => true,
            PushService::URGENCY,
            $ttl,
            PushService::MAX_TTL,
        ));
    }

    /**
     * Neue Version zum Einspielen (App::runTask nach der täglichen Update-Prüfung, UpdateService::takeNotice): an alle,
     * die Updates einspielen dürfen (manage_settings). Öffnet „Zustand und Updates“.
     */
    public function updateAvailable(string $version, bool $major): int
    {
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_UPDATES,
            PushService::message(
                I18n::t('Neue Version der App'),
                $major
                    ? I18n::t('Die neue Hauptversion {version} steht bereit. Sie wird nur von Hand eingespielt.', ['version' => $version])
                    : I18n::t('Version {version} steht zum Update bereit.', ['version' => $version]),
                'einstellungen/zustand',
                'update-' . $version,
            ),
            $only ?? static fn (int $uid): bool => true,
        ));
    }

    /**
     * Die App hat selbst ein Update eingespielt (App::upgrade, UpdateService::takeInstalledNotice): an alle, die
     * Updates einspielen dürfen. Öffnet „Was ist neu“, beim Ersatz einer zurückgezogenen Version „Zustand und Updates“.
     */
    public function updateInstalled(string $version, string $from, bool $withdrawn, bool $keyMissing = false): int
    {
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_UPDATES,
            PushService::message(
                I18n::t('App aktualisiert'),
                match (true) {
                    $keyMissing => I18n::t('Version {version} wurde automatisch installiert. Für weitere Updates bitte den Update-Schlüssel eintragen.', ['version' => $version]),
                    $withdrawn => I18n::t('Version {from} wurde zurückgezogen. Die App hat sie automatisch durch Version {version} ersetzt.', ['from' => $from, 'version' => $version]),
                    default => I18n::t('Version {version} wurde automatisch installiert.', ['version' => $version]),
                },
                $withdrawn || $keyMissing ? 'einstellungen/zustand' : 'einstellungen/neuerungen',
                'update-' . $version,
            ),
            $only ?? static fn (int $uid): bool => true,
        ));
    }

    /**
     * Die Datensicherung braucht Aufmerksamkeit (BackupReminderService): an alle mit manage_settings. Öffnet die Seite
     * Datensicherung. $problem ist einer der Gründe von StatusService::backupProblem.
     */
    public function backupProblem(string $problem): int
    {
        // Bestehende Abos bekommen die Art einmalig dazu, sonst erführe es von selbst niemand.
        $this->push->offerTypeToExisting(PushService::TYPE_BACKUP);
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAudience(
            PushService::TYPE_BACKUP,
            PushService::message(
                I18n::t('Datensicherung prüfen'),
                match ($problem) {
                    StatusService::BACKUP_ACCESS => I18n::t('Die App kann keine Sicherungen mehr in Google Drive ablegen. Bitte neu mit Google verbinden.'),
                    StatusService::BACKUP_DRIVE => I18n::t('Die Sicherung in Google Drive ist fehlgeschlagen.'),
                    StatusService::BACKUP_SERVER => I18n::t('Die Sicherung auf dem Server ist fehlgeschlagen.'),
                    StatusService::BACKUP_NONE => I18n::t('Es gibt noch keine Sicherung außerhalb des Servers. Bitte eine herunterladen oder Google Drive einschalten.'),
                    default => I18n::t('Die letzte Sicherung außerhalb des Servers ist über {days} Tage alt. Bitte eine neue herunterladen oder Google Drive einschalten.', ['days' => StatusService::BACKUP_REMIND_DAYS]),
                },
                'einstellungen/datensicherung',
                'datensicherung',
            ),
            $only ?? static fn (int $uid): bool => true,
        ));
    }

    private function ttlUntil(?string $iso): int
    {
        return $iso === null ? PushService::TTL : (int) strtotime($iso) - $this->app->time()->timestamp();
    }

    private function pollEnd(string $iso): string
    {
        return I18n::t('{time} Uhr', ['time' => $this->app->time()->format((int) strtotime($iso), 'd.m.Y, H:i')]);
    }

    /** @param array<int, array<string, mixed>> $rows Strafen (ScoreService::givePenalty) */
    public function penaltiesAdded(array $rows): void
    {
        $label = $this->app->config->sectionLabel('penalties', 'Strafen');
        $messages = [];
        foreach ($rows as $r) {
            $tag = 'strafe-' . $r['id'];
            $title = I18n::in($this->localeOf((int) $r['user_id']), static fn (): string => I18n::t('{penalties}: neuer Eintrag', ['penalties' => $label]));
            $messages[] = [
                (int) $r['user_id'],
                $this->forUser((int) $r['user_id'], static fn (): array => PushService::message($title, I18n::t('Tippen zum Ansehen.'), 'meins/strafen/' . $r['id'], $tag)),
                PushService::message($title, self::euro((int) $r['amount_cents']) . ' – ' . (string) $r['reason'], 'meins/strafen/' . $r['id'], $tag),
            ];
        }
        $this->push->notifyUsers(PushService::TYPE_PENALTIES, $messages);
    }

    /**
     * Öffentlicher Termin angelegt oder geändert (EventService::format). Änderungen nur an Titel oder Beschreibung
     * lösen nichts aus.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed>|null $before
     */
    public function publicEventSaved(array $event, ?array $before = null): int
    {
        if (!$this->isUpcoming($event) || ($before !== null && self::signature($before) === self::signature($event))) {
            return 0;
        }
        return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(PushService::TYPE_EVENTS, $before !== null
            ? PushService::message($this->eventsTitle(true), $this->changeBody($this->inLanguage($before, true), $this->inLanguage($event, true)), self::eventRoute('p' . $event['id']), 'termin-p' . $event['id'])
            : PushService::message($this->eventsTitle(false), $this->eventBody($this->inLanguage($event, true)), self::eventRoute('p' . $event['id']), 'termin-p' . $event['id']), false, $only));
    }

    /**
     * Alle 15 Minuten (Aufgabe push_watch).
     *
     * @return int Zahl der eingereihten Nachrichten (App::runTask verschickt sie dann gleich im selben Lauf)
     */
    public function watch(?\DateTimeImmutable $now = null): int
    {
        if (!$this->push->supported()) {
            return 0;
        }
        // Vor dem Versand: Arten, die Geräte neu angeboten bekommen (neue Rolle, Bereich), einschalten.
        $this->push->addNewTypes();
        $count = 0;
        if ($this->app->features()->enabled('calendar') && $this->app->calendar()->isConfigured()) {
            $count += $this->checkCalendar();
        }
        if ($this->app->features()->enabled('news')) {
            $count += $this->checkNews();
        }
        $count += $this->sendReminders($now);
        $count += $this->sendResponseReminders($now);
        $count += $this->sendWorkDutyReminders($now);
        $this->push->expireGuests();
        return $count;
    }

    /**
     * Vergleicht die Termine mit dem letzten Stand.
     *
     * @param array<string, mixed> $seen id → Signatur
     * @param array<int, array<string, mixed>> $events
     * @return array{new: list<array<string, mixed>>, changed: list<array{event: array<string, mixed>, before: mixed}>, seen: array<string, mixed>}
     */
    public function calendarChanges(array $seen, array $events, int $now): array
    {
        $new = [];
        $changed = [];
        $next = [];
        foreach ($events as $ev) {
            $id = (string) $ev['id'];
            $sig = self::signature($ev);
            $next[$id] = $sig;
            if (!$this->isUpcoming($ev)) {
                continue;
            }
            if (!isset($seen[$id])) {
                if ($this->start($ev)->getTimestamp() <= $now + 300 * 86400) {
                    $new[] = $ev;
                }
            } elseif ($seen[$id] !== $sig) {
                $changed[] = ['event' => $ev, 'before' => $seen[$id]];
            }
        }
        return ['new' => $new, 'changed' => $changed, 'seen' => $next];
    }

    /**
     * Neue und geänderte Kalendertermine; beim ersten Lauf nur merken, bei einem Abruffehler unverändert lassen.
     * Der Kalender wird dafür jedes Mal frisch abgerufen (CalendarService::latest), nicht erst nach Ablauf des
     * Zwischenspeichers.
     */
    public function checkCalendar(): int
    {
        try {
            // Deutsch (auch nach einer Änderung in der englischen App): Die gemerkten Signaturen sind deutsch.
            $events = I18n::in(I18n::base(), fn (): array => $this->app->calendar()->latest());
        } catch (\RuntimeException) {
            return 0;
        }
        $seen = $this->app->settings->get(PushService::CALENDAR_SETTING);
        $diff = $this->calendarChanges(is_array($seen) ? $seen : [], $events, $this->app->time()->timestamp());
        if ($diff['seen'] !== $seen) {
            $this->app->settings->set(PushService::CALENDAR_SETTING, $diff['seen']);
        }
        if (!is_array($seen)) {
            return 0;
        }
        $count = 0;
        if (count($diff['new']) >= 4) {
            $titles = fn (): string => implode(', ', array_map(fn (array $e): string => (string) $this->inLanguage($e, false)['title'], array_slice($diff['new'], 0, 3)));
            $count += $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(PushService::TYPE_EVENTS, PushService::message(
                $this->eventsTitle(false),
                I18n::tn('{count} neuer Eintrag, z. B. {titles}', '{count} neue Einträge, z. B. {titles}', count($diff['new']), ['titles' => $titles()]),
                'termine',
                'termine-neu',
            ), true, $only));
        } else {
            foreach ($diff['new'] as $ev) {
                $count += $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(PushService::TYPE_EVENTS, PushService::message($this->eventsTitle(false), $this->eventBody($this->inLanguage($ev, false)), self::eventRoute((string) $ev['id']), 'termin-' . $ev['id']), true, $only));
            }
        }
        foreach ($diff['changed'] as ['event' => $ev, 'before' => $sig]) {
            // Gemerkt ist nur die Signatur (Beginn, Ende, Ort); ganztägig ist ein Beginn ohne Uhrzeit.
            $before = is_array($sig) && count($sig) === 3 && is_string($sig[0] ?? null)
                ? ['start' => $sig[0], 'end' => (string) $sig[1], 'location' => (string) $sig[2], 'all_day' => strlen($sig[0]) === 10]
                : null;
            $count += $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(PushService::TYPE_EVENTS, PushService::message(
                $this->eventsTitle(true),
                $before !== null ? $this->changeBody($before, $this->inLanguage($ev, false)) : $this->eventBody($this->inLanguage($ev, false)),
                self::eventRoute((string) $ev['id']),
                'termin-' . $ev['id'],
            ), true, $only));
        }
        return $count;
    }

    /**
     * Neue Neuigkeiten seit dem letzten Abgleich; beim ersten Lauf nur merken. Neu ist ein Beitrag, dessen Kennung
     * noch nicht vorkam und der nicht älter ist als der neueste bisher gesehene: Wird einer gelöscht, rutschen
     * ältere in die ersten zehn, ohne neu zu sein.
     */
    public function checkNews(): int
    {
        $source = $this->app->newsService()->source();
        if (!$source->available()) {
            return 0;
        }
        try {
            $items = $source->page(1, 10)['items'];
        } catch (\RuntimeException) {
            return 0;
        }
        $stored = $this->app->settings->get(PushService::NEWS_SETTING);
        $seen = is_array($stored) && is_array($stored['ids'] ?? null) ? array_map('strval', $stored['ids']) : null;
        $newest = is_array($stored) && is_string($stored['newest'] ?? null) ? $stored['newest'] : '';
        $time = static fn (array $i): int => (int) strtotime((string) ($i['date'] ?? ''));
        $fresh = [];
        foreach (array_reverse($items) as $item) {
            $id = (string) $item['id'];
            if ($seen !== null && !in_array($id, $seen, true) && ($newest === '' || $time($item) === 0 || $time($item) >= (int) strtotime($newest))) {
                $fresh[] = $item;
            }
        }
        $ids = array_values(array_map(static fn (array $i): string => (string) $i['id'], $items));
        foreach ($items as $item) {
            if ($time($item) > (int) strtotime($newest !== '' ? $newest : '@0')) {
                $newest = (string) $item['date'];
            }
        }
        // Die letzten 50 merken: Eine Neuigkeit, die aus den ersten 10 rutscht und wieder auftaucht, kommt nicht doppelt.
        $next = ['ids' => array_values(array_slice(array_unique(array_merge($ids, $seen ?? [])), 0, 50)), 'newest' => $newest];
        if ($next !== $stored) {
            $this->app->settings->set(PushService::NEWS_SETTING, $next);
        }
        // Bezeichnung in der Sprache der Nachricht, der Titel auch, wenn der Beitrag aus der App eine Fassung darin hat
        $label = fn (): string => $this->app->config->sectionLabel('news', 'News');
        $app = $this->app->newsService()->inApp() ? $this->app->newsService()->appSource() : null;
        $plain = static fn (array $i): string => html_entity_decode(strip_tags(
            ($app !== null && I18n::locale() !== I18n::base() ? $app->titleIn((string) $i['id'], I18n::locale()) : null) ?? (string) $i['title'],
        ), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (count($fresh) > 3) {
            $titles = implode(', ', array_map($plain, array_slice(array_reverse($fresh), 0, 3)));
            return $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(PushService::TYPE_NEWS, PushService::message(
                $label(),
                I18n::tn('{count} neuer Beitrag, z. B. {titles}', '{count} neue Beiträge, z. B. {titles}', count($fresh), ['titles' => $titles]),
                'news',
                'news-neu',
            ), null, $only));
        }
        $count = 0;
        foreach ($fresh as $item) {
            $count += $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(
                PushService::TYPE_NEWS,
                PushService::message($label(), $plain($item), 'news/' . rawurlencode((string) $item['id']), 'news-' . $item['id']),
                null,
                $only,
            ));
        }
        return $count;
    }

    /** Erinnerung an die Termine von morgen, einmal am Tag ab der eingestellten Uhrzeit (Zeitzone der Kompanie). */
    public function sendReminders(?\DateTimeImmutable $now = null): int
    {
        $now ??= $this->app->time()->today()->setTimestamp($this->app->time()->timestamp());
        $now = $now->setTimezone($this->app->time()->timezone());
        $hour = (int) $now->format('G');
        $from = $this->push->reminderHour();
        if ($hour < $from || $hour >= $from + 4 || $this->app->settings->get(PushService::REMINDER_DATE_SETTING) === $now->format('Y-m-d')) {
            return 0;
        }
        $this->app->settings->set(PushService::REMINDER_DATE_SETTING, $now->format('Y-m-d'));
        $tomorrow = $now->modify('+1 day')->format('Y-m-d');
        $count = 0;
        if ($this->app->features()->enabled('calendar') && $this->app->calendar()->isConfigured()) {
            try {
                $list = $this->eventsOn(I18n::in(I18n::base(), fn (): array => $this->app->calendar()->events()), $tomorrow);
                if ($list !== []) {
                    // Wer abgesagt hat, wird an diesen Termin nicht erinnert: eigene Nachricht ohne ihn bzw. keine.
                    $declined = $this->app->eventResponses()->declined($list);
                    $count += $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(
                        PushService::TYPE_REMINDER,
                        $this->reminderMessage($this->listInLanguage($list, false), ''),
                        true,
                        self::both(static fn (int $uid): bool => !isset($declined[$uid]), $only),
                    ));
                    $own = [];
                    foreach ($declined as $uid => $ids) {
                        $rest = array_values(array_filter($list, static fn (array $ev): bool => !isset($ids[(string) $ev['id']])));
                        if ($rest !== [] && $this->push->usesCalendar($this->app->users->find($uid))) {
                            $own[] = [$uid, $this->forUser($uid, fn (): array => $this->reminderMessage($this->listInLanguage($rest, false), ''))];
                        }
                    }
                    $count += $this->push->notifyUsers(PushService::TYPE_REMINDER, $own);
                }
            } catch (\RuntimeException) {
                // Kalender nicht erreichbar: dann eben keine Erinnerung aus dem Kalender.
            }
        }
        if ($this->app->features()->enabled('events')) {
            $list = $this->eventsOn(I18n::in(I18n::base(), fn (): array => $this->app->events()->upcoming()), $tomorrow);
            if ($list !== []) {
                $count += $this->perLanguage(fn (?\Closure $only): int => $this->push->notifyAll(PushService::TYPE_REMINDER, $this->reminderMessage($this->listInLanguage($list, true), 'p'), false, $only));
            }
        }
        return $count;
    }

    /**
     * Erinnerung an die eigene Zu- oder Absage (Einstellungen → Kalender, nur wenn Zu- und Absagen an sind; Erinnerung
     * dann standardmäßig an): einmal am Tag zur Uhrzeit der
     * Erinnerung, an alle ohne Rückmeldung zu den Terminen, deren Anmeldeschluss morgen ist bzw. die in den Tagen des
     * Vorlaufs beginnen (EventResponseService::dueForReminder). Je Person eine Nachricht.
     */
    public function sendResponseReminders(?\DateTimeImmutable $now = null): int
    {
        if (!$this->app->features()->enabled('calendar') || !$this->app->calendar()->isConfigured()
            || !$this->app->eventResponses()->enabled() || !$this->app->eventResponses()->reminderSettings()['enabled']) {
            return 0;
        }
        $now ??= $this->app->time()->today()->setTimestamp($this->app->time()->timestamp());
        $now = $now->setTimezone($this->app->time()->timezone());
        $hour = (int) $now->format('G');
        $from = $this->push->reminderHour();
        $today = $now->format('Y-m-d');
        if ($hour < $from || $hour >= $from + 4 || $this->app->settings->get(PushService::RESPONSES_DATE_SETTING) === $today) {
            return 0;
        }
        $this->app->settings->set(PushService::RESPONSES_DATE_SETTING, $today);
        // Bestehende Abos bekommen die neue Art einmalig dazu (wie bei einem neu eingeschalteten Bereich).
        $this->push->offerTypeToExisting(PushService::TYPE_RESPONSES);
        try {
            $due = $this->app->eventResponses()->dueForReminder($this->app->calendar()->events(), $today);
        } catch (\RuntimeException) {
            return 0; // Kalender nicht erreichbar: dann eben keine Erinnerung.
        }
        if ($due === []) {
            return 0;
        }
        $messages = [];
        foreach ($this->app->eventResponses()->withoutResponse($due) as $uid => $events) {
            $messages[] = [$uid, $this->forUser($uid, fn (): array => $this->responseMessage($events))];
        }
        return $this->push->notifyUsers(PushService::TYPE_RESPONSES, $messages);
    }

    /**
     * Von der Warteliste nachgerückt (Issue #573): an jede nachgerückte Person in ihrer Sprache, zum Termin.
     *
     * @param array<string, mixed> $event
     * @param list<int> $userIds
     */
    public function waitlistPromoted(array $event, array $userIds): int
    {
        $messages = [];
        foreach ($userIds as $uid) {
            $messages[] = [$uid, $this->forUser($uid, fn (): array => PushService::message(
                I18n::t('Nachgerückt: {title}', ['title' => (string) $event['title']]),
                I18n::t('{when}. Ein Platz ist frei geworden, deine Zusage gilt jetzt.', ['when' => $this->when($event)]),
                self::eventRoute((string) $event['id']),
                'warteliste-' . substr(md5((string) $event['id']), 0, 12),
            ))];
        }
        return $this->push->notifyUsers(PushService::TYPE_WAITLIST, $messages);
    }

    /**
     * Liste zum Ausfüllen freigegeben (Issue #572): an jede Person, bei der sie offen ist, in ihrer Sprache.
     *
     * @param array{id: int, title: string, fill_until: string|null} $list
     * @param list<int> $userIds
     */
    public function listShared(array $list, array $userIds): int
    {
        return $this->listMessage($list, $userIds, false);
    }

    /**
     * Erinnerung 24 Stunden vor dem Ausfüllschluss einer Liste (ListService::sendReminders).
     *
     * @param array{id: int, title: string, fill_until: string|null} $list
     * @param list<int> $userIds
     */
    public function listReminder(array $list, array $userIds): int
    {
        return $this->listMessage($list, $userIds, true);
    }

    /**
     * @param array{id: int, title: string, fill_until: string|null} $list
     * @param list<int> $userIds
     */
    private function listMessage(array $list, array $userIds, bool $reminder): int
    {
        $until = $list['fill_until'] !== null ? $list['fill_until'] . ' UTC' : null;
        $messages = [];
        foreach ($userIds as $uid) {
            $messages[] = [$uid, $this->forUser($uid, fn (): array => PushService::message(
                $reminder ? I18n::t('Bitte noch ausfüllen: {title}', ['title' => $list['title']]) : I18n::t('Zum Ausfüllen: {title}', ['title' => $list['title']]),
                $until !== null
                    ? I18n::t('Bitte trag dich bis {end} ein.', ['end' => $this->pollEnd($until)])
                    : I18n::t('Bitte trag dich in die Liste ein.'),
                'listen/' . $list['id'],
                'liste-' . $list['id'],
            ))];
        }
        return $this->push->notifyUsers(PushService::TYPE_LISTS, $messages);
    }

    /**
     * Arbeitsdienste (WorkDutyService), an jede Person in ihrer Sprache: eingeteilt (assigned), ausgetragen (removed),
     * Datum, Uhrzeit oder Ort geändert (changed), Dienst gelöscht (deleted) oder Erinnerung am Vortag (reminder).
     *
     * @param array{id: int, title: string, duty_date: string, start_time: string|null, end_time: string|null, location: string} $duty
     * @param list<int> $userIds
     */
    public function workDuty(array $duty, array $userIds, string $kind): int
    {
        $messages = [];
        foreach (array_values(array_unique($userIds)) as $uid) {
            $messages[] = [$uid, $this->forUser($uid, fn (): array => PushService::message(
                match ($kind) {
                    'assigned' => I18n::t('Eingeteilt: {title}', ['title' => $duty['title']]),
                    'removed' => I18n::t('Ausgetragen: {title}', ['title' => $duty['title']]),
                    'changed' => I18n::t('Geändert: {title}', ['title' => $duty['title']]),
                    'deleted' => I18n::t('Fällt aus: {title}', ['title' => $duty['title']]),
                    default => I18n::t('Morgen Arbeitsdienst: {title}', ['title' => $duty['title']]),
                },
                $this->dutyBody($duty),
                in_array($kind, ['removed', 'deleted'], true) ? 'arbeitsdienste' : 'arbeitsdienste/' . $duty['id'],
                'arbeitsdienst-' . $duty['id'],
            ))];
        }
        return $this->push->notifyUsers(PushService::TYPE_WORK_DUTIES, $messages);
    }

    /**
     * Absage mit Grund auf einem Arbeitsdienst: an die Verwaltung (manage_work_duties), die über „entschuldigt“ entscheidet.
     *
     * @param array{id: int, title: string, duty_date: string, start_time: string|null, end_time: string|null, location: string} $duty
     * @param list<int> $managerIds
     */
    public function workDutyCancelled(array $duty, string $name, string $note, array $managerIds): int
    {
        $messages = [];
        foreach (array_values(array_unique($managerIds)) as $uid) {
            $messages[] = [$uid, $this->forUser($uid, fn (): array => PushService::message(
                I18n::t('Absage: {name}', ['name' => $name]),
                I18n::t('{title} am {when}. Grund: {note}', ['title' => $duty['title'], 'when' => $this->dutyWhen($duty), 'note' => $note]),
                'verwaltung/arbeitsdienste/' . $duty['id'],
                'arbeitsdienst-absage-' . $duty['id'],
            ))];
        }
        return $this->push->notifyUsers(PushService::TYPE_WORK_DUTIES, $messages);
    }

    /**
     * Erinnerung an die Arbeitsdienste von morgen: einmal am Tag im selben Zeitfenster wie die Erinnerung an die Termine,
     * an alle, die auf dem Dienst stehen und nicht abgesagt haben.
     */
    public function sendWorkDutyReminders(?\DateTimeImmutable $now = null): int
    {
        if (!$this->app->features()->enabled('work_duties')) {
            return 0;
        }
        $now ??= $this->app->time()->today()->setTimestamp($this->app->time()->timestamp());
        $now = $now->setTimezone($this->app->time()->timezone());
        $hour = (int) $now->format('G');
        $from = $this->push->reminderHour();
        $today = $now->format('Y-m-d');
        if ($hour < $from || $hour >= $from + 4 || $this->app->settings->get(PushService::WORK_DUTIES_DATE_SETTING) === $today) {
            return 0;
        }
        $this->app->settings->set(PushService::WORK_DUTIES_DATE_SETTING, $today);
        $count = 0;
        foreach ($this->app->workDuties()->dueTomorrow($now->modify('+1 day')->format('Y-m-d')) as [$duty, $userIds]) {
            $count += $this->workDuty($duty, $userIds, 'reminder');
        }
        return $count;
    }

    /** @param array{duty_date: string, start_time: string|null, end_time: string|null, location: string} $duty */
    private function dutyBody(array $duty): string
    {
        $location = trim($duty['location']);
        return $this->dutyWhen($duty) . ($location !== '' ? ' – ' . $location : '');
    }

    /** „Sa 07.03.2027, 09:00–13:00 Uhr“ (ohne Uhrzeit nur der Tag) @param array{duty_date: string, start_time: string|null, end_time: string|null} $duty */
    private function dutyWhen(array $duty): string
    {
        $d = new \DateTimeImmutable($duty['duty_date'], $this->app->time()->timezone());
        $day = self::weekday($d) . ' ' . $d->format('d.m.Y');
        if ($duty['start_time'] === null) {
            return $day;
        }
        $time = $duty['end_time'] !== null ? $duty['start_time'] . '–' . $duty['end_time'] : $duty['start_time'];
        return $day . ', ' . I18n::t('{time} Uhr', ['time' => $time]);
    }

    /**
     * „Zu- oder absagen: Probe“ mit Datum und Frist; bei mehreren Terminen die Liste.
     *
     * @param list<array<string, mixed>> $events
     * @return array{title: string, body: string, route: string, tag: string}
     */
    private function responseMessage(array $events): array
    {
        if (count($events) === 1) {
            $ev = $events[0];
            $until = $ev['respond_until'] ?? null;
            $body = is_string($until) && $until !== ''
                ? I18n::t('{when} – Anmeldeschluss morgen. Du hast noch nicht zu- oder abgesagt.', ['when' => $this->when($ev)])
                : I18n::t('{when}. Du hast noch nicht zu- oder abgesagt.', ['when' => $this->when($ev)]);
            return PushService::message(I18n::t('Zu- oder absagen: {title}', ['title' => (string) $ev['title']]), $body, self::eventRoute((string) $ev['id']), 'rueckmeldung');
        }
        $titles = implode(' · ', array_map(static fn (array $ev): string => (string) $ev['title'], $events));
        return PushService::message(
            I18n::tn('Zu- oder absagen: {count} Termin', 'Zu- oder absagen: {count} Termine', count($events)),
            I18n::t('{titles}. Du hast noch nicht zu- oder abgesagt.', ['titles' => $titles]),
            'termine',
            'rueckmeldung',
        );
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function eventsOn(array $events, string $date): array
    {
        return array_values(array_filter($events, fn (array $ev): bool => $this->start($ev)->format('Y-m-d') === $date));
    }

    /**
     * Ziel einer Termin-Benachrichtigung: die Terminliste, die zu diesem Termin scrollt (Issue #190). Die Kennung ist die
     * der Liste, die die Empfänger sehen: Kalendertermine wie im Kalender, öffentliche Termine mit „p“ davor.
     */
    public static function eventRoute(string $id): string
    {
        return 'termine/termin/' . rawurlencode($id);
    }

    /**
     * Bei genau einem Termin führt die Erinnerung zu diesem, sonst zur Liste.
     *
     * @param list<array<string, mixed>> $events
     * @param string $prefix vor der Kennung: „p“ für öffentliche Termine
     * @return array{title: string, body: string, route: string, tag: string}
     */
    private function reminderMessage(array $events, string $prefix): array
    {
        $parts = [];
        foreach ($events as $ev) {
            $extra = array_filter([empty($ev['all_day']) ? I18n::t('{time} Uhr', ['time' => $this->start($ev)->format('H:i')]) : '', trim((string) ($ev['location'] ?? ''))]);
            $parts[] = (string) $ev['title'] . ($extra !== [] ? ' (' . implode(', ', $extra) . ')' : '');
        }
        $title = count($events) === 1
            ? I18n::t('Morgen: {title}', ['title' => (string) $events[0]['title']])
            : I18n::tn('Morgen: {count} Termin', 'Morgen: {count} Termine', count($events));
        $route = count($events) === 1 ? self::eventRoute($prefix . $events[0]['id']) : 'termine';
        return PushService::message($title, implode(' · ', $parts), $route, 'erinnerung');
    }

    /**
     * Termin in der Sprache der laufenden Benachrichtigung (perLanguage): die Fassung aus der App (öffentliche Termine,
     * interner Kalender mit der Quelle „app“), sonst wie er ist.
     *
     * @param array<string, mixed> $ev
     * @return array<string, mixed>
     */
    private function inLanguage(array $ev, bool $public): array
    {
        $locale = I18n::locale();
        if ($locale === I18n::base()) {
            return $ev;
        }
        if ($public) {
            return $this->app->events()->inLocale($ev, $locale);
        }
        return $this->app->calendar()->inApp() ? $this->app->internalEvents()->inLocale($ev, $locale) : $ev;
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function listInLanguage(array $events, bool $public): array
    {
        return array_map(fn (array $ev): array => $this->inLanguage($ev, $public), $events);
    }

    /** @param array<string, mixed> $ev */
    private function start(array $ev): \DateTimeImmutable
    {
        $tz = $this->app->time()->timezone();
        return (new \DateTimeImmutable((string) $ev['start'], $tz))->setTimezone($tz);
    }

    /** Liegt der Termin (oder sein Ende) heute oder später? Ganztägig: Ende exklusiv. */
    private function isUpcoming(array $ev): bool
    {
        $tz = $this->app->time()->timezone();
        $end = (new \DateTimeImmutable((string) $ev['end'], $tz))->setTimezone($tz);
        if (!empty($ev['all_day'])) {
            $end = $end->modify('-1 day');
        }
        return $end->format('Y-m-d') >= $this->app->time()->today()->format('Y-m-d');
    }

    /** „Sa 05.09.2026, 14:00 Uhr“ bzw. „Fr 04.09.2026 – Mo 07.09.2026“ */
    private function when(array $ev): string
    {
        $day = static fn (\DateTimeImmutable $d): string => self::weekday($d) . ' ' . $d->format('d.m.Y');
        $start = $this->start($ev);
        if (!empty($ev['all_day'])) {
            $last = (new \DateTimeImmutable((string) $ev['end'], $this->app->time()->timezone()))->modify('-1 day');
            return $last > $start ? $day($start) . ' – ' . $day($last) : $day($start);
        }
        return $day($start) . ', ' . I18n::t('{time} Uhr', ['time' => $start->format('H:i')]);
    }

    /** Kurzer Wochentag (So, Mo, …) in der aktuellen Sprache */
    private static function weekday(\DateTimeImmutable $d): string
    {
        return match ((int) $d->format('w')) {
            0 => I18n::t('So'),
            1 => I18n::t('Mo'),
            2 => I18n::t('Di'),
            3 => I18n::t('Mi'),
            4 => I18n::t('Do'),
            5 => I18n::t('Fr'),
            default => I18n::t('Sa'),
        };
    }

    /** @param array<string, mixed> $ev */
    private function eventBody(array $ev): string
    {
        $location = trim((string) ($ev['location'] ?? ''));
        return (string) $ev['title'] . ' – ' . $this->when($ev) . ($location !== '' ? ' – ' . $location : '');
    }

    /**
     * Nur die Änderung, z. B. „Probe – Uhrzeit: 19:00 Uhr → 20:00 Uhr · Ort: Halle → Sporthalle“. Datum und Beginn
     * zusammen; das Ende nur, wenn sich die Dauer geändert hat (nicht, wenn der Termin nur verschoben wurde). Bleibt
     * nichts übrig (etwa nur anders geschriebene Zeitangaben), der ganze Termin wie bei neuen Terminen.
     *
     * @param array<string, mixed> $before start, end, location, all_day des alten Stands
     * @param array<string, mixed> $ev
     */
    private function changeBody(array $before, array $ev): string
    {
        $parts = [];
        $timed = empty($before['all_day']) && empty($ev['all_day']);
        if ($this->when($before) !== $this->when($ev)) {
            if ($timed && $this->start($before)->format('Y-m-d') === $this->start($ev)->format('Y-m-d')) {
                $parts[] = self::change(I18n::t('Uhrzeit'), I18n::t('{time} Uhr', ['time' => $this->start($before)->format('H:i')]), I18n::t('{time} Uhr', ['time' => $this->start($ev)->format('H:i')]));
            } else {
                $parts[] = self::change(I18n::t('Datum'), $this->when($before), $this->when($ev));
            }
        }
        if ($timed && $this->duration($before) !== $this->duration($ev)) {
            $parts[] = self::change(I18n::t('Ende'), $this->endTime($before), $this->endTime($ev));
        }
        $old = trim((string) ($before['location'] ?? ''));
        $new = trim((string) ($ev['location'] ?? ''));
        if ($old !== $new) {
            $parts[] = self::change(I18n::t('Ort'), $old, $new);
        }
        return $parts !== [] ? (string) $ev['title'] . ' – ' . implode(' · ', $parts) : $this->eventBody($ev);
    }

    /** „Ort: Halle → Sporthalle“, „Ort: Halle“ (vorher keiner) bzw. „Ort: entfällt (vorher Halle)“ */
    private static function change(string $label, string $old, string $new): string
    {
        if ($old === '') {
            return $label . ': ' . $new;
        }
        return $new === '' ? I18n::t('{label}: entfällt (vorher {old})', ['label' => $label, 'old' => $old]) : $label . ': ' . $old . ' → ' . $new;
    }

    /** @param array<string, mixed> $ev */
    private function duration(array $ev): int
    {
        return (new \DateTimeImmutable((string) $ev['end'], $this->app->time()->timezone()))->getTimestamp() - $this->start($ev)->getTimestamp();
    }

    /** „21:00 Uhr“, an einem anderen Tag als dem Beginn mit Datum; leer ohne Ende (Ende gleich Beginn). */
    private function endTime(array $ev): string
    {
        if ($this->duration($ev) <= 0) {
            return '';
        }
        $tz = $this->app->time()->timezone();
        $end = (new \DateTimeImmutable((string) $ev['end'], $tz))->setTimezone($tz);
        $date = $end->format('Y-m-d') !== $this->start($ev)->format('Y-m-d') ? self::weekday($end) . ' ' . $end->format('d.m.Y') . ', ' : '';
        return $date . I18n::t('{time} Uhr', ['time' => $end->format('H:i')]);
    }

    /**
     * Für Nachrichten wichtige Angaben: Beginn, Ende, Ort.
     *
     * @param array<string, mixed> $ev
     * @return list<string>
     */
    private static function signature(array $ev): array
    {
        return [(string) $ev['start'], (string) $ev['end'], trim((string) ($ev['location'] ?? ''))];
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
        return $text;
    }

    private static function euro(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.') . ' €';
    }

    /** Titel einer Benachrichtigung zu Terminen, neutral mit dem Namen des Bereichs (Issue #362), z. B. „Termine: neu“. */
    private function eventsTitle(bool $changed): string
    {
        $events = $this->app->config->sectionLabel('events', 'Termine');
        return $changed ? I18n::t('{events}: geändert', ['events' => $events]) : I18n::t('{events}: neu', ['events' => $events]);
    }
}
