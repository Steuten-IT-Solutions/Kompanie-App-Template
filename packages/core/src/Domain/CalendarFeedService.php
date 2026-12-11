<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\CalendarArchiveRepository;
use KompanieApp\Core\Storage\UserSettings;

/**
 * Kalender-Abo (Issue #571): Jede Person abonniert die Termine der App in ihrem Kalender (Google, Apple, Outlook) über
 * eine persönliche, geheime Adresse <App>/kalender/<Token>.ics. Die Kalender-App holt sie regelmäßig neu.
 *
 * - Schalter SETTING unter Einstellungen → Kalender, Vorgabe an. Aus: Keine Adresse liefert etwas (404); die Adressen
 *   bleiben gültig, wenn er wieder angeht.
 * - Token = Kennung der Person, Fassung und HMAC mit dem Geheimnis der Installation (SECRET_SETTING). Gespeichert wird je
 *   Person nur die Fassung (user_settings GENERATION). So lässt sich die Adresse jederzeit wieder anzeigen (z. B. für ein
 *   zweites Gerät), ohne sie zu speichern. Neue Adresse (renew) und neues Passwort (revokeAll) erhöhen die Fassung; die
 *   alte Adresse gilt dann nicht mehr.
 * - Kein Abo für Konten ohne Zugang und für Ehemalige (wie bei den KI-Zugängen).
 * - Inhalt wie die Terminliste der App (viewData.ts loadEvents): mit dem internen Kalender dessen Termine, sonst die
 *   öffentlichen Termine. Rechte und Bereiche werden bei jedem Abruf neu geprüft.
 * - Entscheidungen vom 30.11.2026: Termine, bei denen die Person abgesagt hat, fehlen; vergangene Termine bleiben
 *   dauerhaft drin; die eigene Rückmeldung steht in der Beschreibung, dazu ein Link zum Termin in der App.
 * - Vergangene Termine: Termine der App kommen ohne Grenze aus der Datenbank (CalendarService::feedEvents). Google und
 *   iCal liefern nur CalendarService::PAST_DAYS zurück; deshalb kopiert archive() (stündlich mit calendar_refresh) jeden
 *   Termin, der vorbei ist, nach calendar_archive. Abgesagte künftige Termine kommen so nie in die Kopie.
 * - Rückmeldungen löscht EventResponseService::cleanup nach PAST_DAYS. Ältere Termine, bei denen die Person abgesagt
 *   hatte, stehen danach wieder im Abo, ohne Angabe zur Rückmeldung.
 * - Die Termine stehen in der Sprache der Person (LanguageService::forRecipient).
 * - Arbeitsdienste (Bereich work_duties, Entscheidung vom 02.12.2026): eigene Dienste, bei denen die Person nicht abgesagt
 *   hat, stehen mit im Abo. Ist ein Dienst mit einem Termin verknüpft, der im Abo steht, steht er nur als Hinweis in der
 *   Beschreibung dieses Termins, nicht doppelt.
 */
final class CalendarFeedService
{
    /** Einstellung: Kalender-Abo an ('on') oder aus ('off'); fehlt sie, ist es an */
    public const SETTING = 'calendar_feed';
    /** Geheimnis der Installation für die Tokens (64 Hex-Zeichen, in Sicherungen enthalten, damit Abos nach einem Umzug gelten) */
    public const SECRET_SETTING = 'calendar_feed_secret';
    /** Fassung der Adresse je Person (user_settings); fehlt sie, gilt 0 */
    public const GENERATION = 'calendar_feed_gen';
    /** Präfix, damit ein Token in einem Protokoll oder einer Suche nach Geheimnissen erkennbar ist */
    public const PREFIX = 'kcf_';
    /** So weit reicht das Abo in die Zukunft (Tage); wie der interne Kalender */
    public const FUTURE_DAYS = 365;
    /** Vorschlag an die Kalender-Apps, wie oft sie neu holen (Apple und Outlook beachten das, Google nicht) */
    public const REFRESH = 'PT1H';
    private const PATTERN = '/^kcf_(\d{1,18})-(\d{1,9})-([A-Za-z0-9_-]{32})$/';

    private ?CalendarArchiveRepository $archive = null;

    public function __construct(private readonly App $app)
    {
    }

    public function enabled(): bool
    {
        return $this->app->settings->get(self::SETTING, 'on') !== 'off';
    }

    /**
     * Einstellung prüfen (für SettingsService::update, nur wenn mitgeschickt).
     *
     * @return array<string, string> Einstellung => Wert
     */
    public static function validEnabled(mixed $enabled): array
    {
        if ($enabled === null) {
            return [];
        }
        if (!in_array($enabled, ['0', '1'], true)) {
            throw ApiError::invalid(I18n::t('Ungültiger Wert für das Kalender-Abo (0 oder 1).'));
        }
        return [self::SETTING => $enabled === '1' ? 'on' : 'off'];
    }

    /** Darf diese Person ein Abo haben: eingeschaltet, Konto mit Zugang und kein(e) Ehemalige(r), und es gibt Termine für sie. */
    public function available(?User $user): bool
    {
        return $user !== null && $user->id > 0 && $this->enabled() && $this->app->accessTokens()->mayUse($user)
            && ($this->source($user) !== null || $this->withDuties($user));
    }

    /**
     * Adressen des eigenen Abos (Meins → Konto, Knopf am Kalender): url (https), webcal (Apple, Outlook) und google
     * (öffnet Google Kalender mit der Frage, ob es das Abo hinzufügen soll).
     *
     * @return array{url: string, webcal: string, google: string}
     */
    public function mine(User $user): array
    {
        if (!$this->available($user)) {
            throw ApiError::forbidden(I18n::t('Das Kalender-Abo gibt es für dein Konto nicht.'));
        }
        return $this->links($this->token($user->id, $this->generation($user->id)));
    }

    /**
     * Neue Adresse: Die bisherige gilt danach nicht mehr (z. B. wenn sie in falsche Hände geraten ist).
     *
     * @return array{url: string, webcal: string, google: string}
     */
    public function renew(User $user): array
    {
        if (!$this->available($user)) {
            throw ApiError::forbidden(I18n::t('Das Kalender-Abo gibt es für dein Konto nicht.'));
        }
        $this->revokeAll($user->id);
        return $this->mine($user);
    }

    /** Bisherige Adresse ungültig machen (neues Passwort, neue Adresse). */
    public function revokeAll(int $userId): void
    {
        (new UserSettings($this->app->db))->set($userId, self::GENERATION, (string) ($this->generation($userId) + 1));
    }

    /**
     * Abruf durch die Kalender-App: Antwort für die Adapter (status, headers, body), wie die anderen Auslieferungen.
     * Unbekannt, ungültig oder ausgeschaltet: 404, damit niemand erfährt, ob es ein Token gibt.
     *
     * @return array{status: int, headers: array<string, string>, body?: string}
     */
    public function forDelivery(string $token): array
    {
        $user = $this->userOf($token);
        if ($user === null || !$this->available($user)) {
            return ['status' => 404, 'headers' => ['Cache-Control' => 'no-store']];
        }
        try {
            $ics = I18n::in($this->app->languages()->forRecipient($user->id), fn (): string => $this->ics($user));
        } catch (ApiError $e) {
            // Kalender gerade nicht erreichbar und noch keine Kopie: Die Kalender-App behält ihren Stand und fragt später.
            return ['status' => 503, 'headers' => ['Cache-Control' => 'no-store', 'Retry-After' => '3600']];
        }
        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => 'text/calendar; charset=utf-8',
                'Content-Disposition' => 'inline; filename="kalender.ics"',
                // Nur für diese Person; ein Zwischenspeicher unterwegs soll es nicht für andere aufheben.
                'Cache-Control' => 'private, max-age=900',
                // Ohne DTSTAMP (Zeit des Abrufs): Sonst wäre jede Antwort neu und „nicht geändert“ (304) käme nie vor.
                'ETag' => '"' . md5((string) preg_replace('/^DTSTAMP:.*$/m', '', $ics)) . '"',
                'X-Robots-Tag' => 'noindex',
            ],
            'body' => $ics,
        ];
    }

    /**
     * Vergangene Termine aus Google oder iCal in die Kopie übernehmen (stündlich mit calendar_refresh). Nur, was noch nicht
     * gespeichert ist; die letzte gespeicherte Fassung des Kalenders genügt (kein eigener Abruf).
     */
    public function archive(): int
    {
        $calendar = $this->app->calendar();
        if (!$calendar->isConfigured() || $calendar->inApp()) {
            return 0;
        }
        $now = $this->app->clock->now()->getTimestamp();
        $past = [];
        foreach ($calendar->cached() ?? [] as $e) {
            if (self::endOf($e, $this->app->time()->timezone()) <= $now) {
                $past[self::key($e)] = $e;
            }
        }
        if ($past === []) {
            return 0;
        }
        $known = $this->archiveRepo()->existing(array_map(strval(...), array_keys($past)));
        $added = 0;
        foreach ($past as $key => $e) {
            $key = (string) $key;
            if (isset($known[$key])) {
                continue;
            }
            $this->archiveRepo()->insert($key, [
                'title' => Text::line((string) ($e['title'] ?? ''), 255),
                'start' => (string) $e['start'],
                'end' => (string) ($e['end'] ?? $e['start']),
                'all_day' => (bool) ($e['all_day'] ?? false),
                'location' => Text::line((string) ($e['location'] ?? ''), 255),
                'description' => (string) ($e['description'] ?? ''),
            ], $now);
            $added++;
        }
        return $added;
    }

    /** Die iCalendar-Datei (RFC 5545) für diese Person. */
    public function ics(User $user): string
    {
        $events = $this->events($user);
        $host = (string) (parse_url($this->app->env->appUrl(), PHP_URL_HOST) ?: 'kompanie-app');
        $stamp = gmdate('Ymd\THis\Z', $this->app->clock->now()->getTimestamp());
        $name = $this->app->config->name();
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//' . self::text($name) . '//Kompanie-App//' . strtoupper(I18n::locale()),
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::text($name),
            'X-WR-TIMEZONE:' . $this->app->time()->timezone()->getName(),
            'REFRESH-INTERVAL;VALUE=DURATION:' . self::REFRESH,
            'X-PUBLISHED-TTL:' . self::REFRESH,
        ];
        foreach ($events as $e) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . self::text(self::key($e)) . '@' . $host;
            $lines[] = 'DTSTAMP:' . $stamp;
            $lines = array_merge($lines, $this->times($e));
            $lines[] = 'SUMMARY:' . self::text((string) $e['title']);
            if (($e['location'] ?? '') !== '') {
                $lines[] = 'LOCATION:' . self::text((string) $e['location']);
            }
            $description = $this->description($e);
            if ($description !== '') {
                $lines[] = 'DESCRIPTION:' . self::text($description);
            }
            $lines[] = 'URL:' . $this->eventLink($e);
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", array_map(self::fold(...), $lines)) . "\r\n";
    }

    /**
     * Termine des Abos, nach Beginn sortiert: ohne abgesagte, mit responses wie in der Terminliste (falls eingeschaltet).
     *
     * @return list<array<string, mixed>>
     */
    public function events(User $user): array
    {
        $source = $this->source($user);
        $until = $this->app->time()->today()->modify('+' . self::FUTURE_DAYS . ' days')->format('Y-m-d');
        if ($source === 'calendar') {
            $calendar = $this->app->calendar();
            $events = $calendar->feedEvents();
            if (!$calendar->inApp()) {
                // Vergangene Termine, die der Kalender nicht mehr liefert, aus der Kopie
                $live = [];
                foreach ($events as $e) {
                    $live[self::key($e)] = true;
                }
                foreach ($this->archiveRepo()->all() as $a) {
                    if (!isset($live[$a['id']])) {
                        $events[] = $a + ['response_key' => $a['id']];
                    }
                }
            }
            $events = $this->app->eventResponses()->annotate($user, $events);
        } elseif ($source === 'events') {
            $events = array_map(static fn (array $e): array => ['id' => 'p' . $e['id']] + $e, $this->app->events()->between('1000-01-01', $until));
        } else {
            $events = [];
        }
        $limit = (new \DateTimeImmutable($until . ' 23:59:59', $this->app->time()->timezone()))->getTimestamp();
        $tz = $this->app->time()->timezone();
        $events = $this->addDuties($user, $events);
        $out = [];
        foreach ($events as $e) {
            if (($e['responses']['mine'] ?? null) === EventResponseService::NO && !isset($e['work_duties'])) {
                continue;
            }
            if (self::startOf($e, $tz) > $limit) {
                continue;
            }
            $out[] = $e;
        }
        usort($out, static fn (array $a, array $b): int => self::startOf($a, $tz) <=> self::startOf($b, $tz) ?: strcmp((string) $a['id'], (string) $b['id']));
        return $out;
    }

    /** Stehen die eigenen Arbeitsdienste im Abo: Bereich an und die Person darf Dienste haben (member). */
    private function withDuties(User $user): bool
    {
        return $this->app->features()->enabled(WorkDutyService::FEATURE) && $user->isMember();
    }

    /**
     * Eigene Arbeitsdienste (ohne abgesagte) dazu: als Hinweis am verknüpften Termin, wenn er im Abo steht, sonst als
     * eigener Eintrag (id arbeitsdienst-<Dienst>, Link auf den Dienst in der App).
     *
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function addDuties(User $user, array $events): array
    {
        if (!$this->withDuties($user)) {
            return $events;
        }
        $byKey = [];
        foreach ($events as $i => $e) {
            $byKey[(string) $e['id']] = $i;
        }
        foreach ($this->app->workDuties()->repository()->ofUser($user->id) as $d) {
            $when = $d['start_time'] === null ? '' : ' (' . ($d['end_time'] !== null ? $d['start_time'] . '–' . $d['end_time'] : $d['start_time']) . ')';
            if ($d['event_key'] !== null && isset($byKey[$d['event_key']])) {
                $events[$byKey[$d['event_key']]]['work_duties'][] = $d['title'] . $when;
                continue;
            }
            $start = $d['duty_date'] . ($d['start_time'] !== null ? ' ' . $d['start_time'] : '');
            $events[] = [
                'id' => 'arbeitsdienst-' . $d['id'],
                'title' => I18n::t('Arbeitsdienst: {title}', ['title' => $d['title']]),
                'start' => $start,
                'end' => $d['start_time'] !== null && $d['end_time'] !== null ? $d['duty_date'] . ' ' . $d['end_time'] : ($d['start_time'] !== null ? $start : ''),
                'all_day' => $d['start_time'] === null,
                'location' => $d['location'],
                'description' => $d['description'],
                'work_duty' => $d['id'],
            ];
        }
        return $events;
    }

    /** Welche Termine die Person sieht, wie die Terminliste der App: 'calendar' (interner Kalender), 'events' (öffentliche) oder null. */
    private function source(User $user): ?string
    {
        $features = $this->app->features();
        if ($features->enabled('calendar') && $user->can(Capability::Calendar) && $this->app->calendar()->isConfigured()) {
            return 'calendar';
        }
        if ($features->enabled('events') && $user->can(Capability::ViewEvents)) {
            return 'events';
        }
        return null;
    }

    /**
     * Beschreibung im Kalender: eigene Rückmeldung (solange man noch antworten kann oder zugesagt hat), Beschreibung des
     * Termins und der Link in die App.
     *
     * @param array<string, mixed> $e
     */
    private function description(array $e): string
    {
        $parts = [];
        $r = is_array($e['responses'] ?? null) ? $e['responses'] : null;
        if ($r !== null && ($r['can_respond'] ?? false)) {
            if (($r['mine'] ?? null) === EventResponseService::YES) {
                $parts[] = I18n::t('Du hast zugesagt.');
            } elseif (($r['mine'] ?? null) === EventResponseService::WAIT) {
                $parts[] = I18n::t('Du stehst auf der Warteliste (Platz {position}).', ['position' => (int) ($r['position'] ?? 0)]);
            } elseif (($r['mine'] ?? null) === null && ($r['open'] ?? false)) {
                $parts[] = I18n::t('Noch keine Rückmeldung. Zu- oder absagen in der App.');
            }
        }
        foreach ((array) ($e['work_duties'] ?? []) as $duty) {
            $parts[] = I18n::t('Du hast dabei Arbeitsdienst: {duty}', ['duty' => (string) $duty]);
        }
        $text = trim((string) ($e['description'] ?? ''));
        if ($text !== '') {
            $parts[] = $text;
        }
        $parts[] = I18n::t('In der App: {url}', ['url' => $this->eventLink($e)]);
        return implode("\n\n", $parts);
    }

    /** @param array<string, mixed> $e */
    private function eventLink(array $e): string
    {
        if (isset($e['work_duty'])) {
            return $this->app->env->appUrl() . '#/arbeitsdienste/' . (int) $e['work_duty'];
        }
        return $this->app->env->appUrl() . '#/' . \KompanieApp\Core\Push\PushTriggers::eventRoute((string) $e['id']);
    }

    /**
     * DTSTART und DTEND: ganztägig als Datum (Ende ausschließlich, wie in der App), sonst in UTC.
     *
     * @param array<string, mixed> $e
     * @return list<string>
     */
    private function times(array $e): array
    {
        $start = (string) $e['start'];
        $end = (string) (($e['end'] ?? '') !== '' ? $e['end'] : $start);
        if (($e['all_day'] ?? false) || strlen($start) === 10) {
            $s = substr($start, 0, 10);
            $last = substr($end, 0, 10);
            if ($last <= $s) {
                $last = (new \DateTimeImmutable($s))->modify('+1 day')->format('Y-m-d');
            }
            return ['DTSTART;VALUE=DATE:' . str_replace('-', '', $s), 'DTEND;VALUE=DATE:' . str_replace('-', '', $last)];
        }
        $tz = $this->app->time()->timezone();
        $utc = new \DateTimeZone('UTC');
        $s = (new \DateTimeImmutable($start, $tz))->setTimezone($utc);
        $en = (new \DateTimeImmutable($end, $tz))->setTimezone($utc);
        if ($en < $s) {
            $en = $s;
        }
        return ['DTSTART:' . $s->format('Ymd\THis\Z'), 'DTEND:' . $en->format('Ymd\THis\Z')];
    }

    private function generation(int $userId): int
    {
        $v = (new UserSettings($this->app->db))->get($userId, self::GENERATION);
        return $v !== null && ctype_digit($v) ? (int) $v : 0;
    }

    private function token(int $userId, int $generation): string
    {
        $mac = substr(hash_hmac('sha256', 'calendar-feed|' . $userId . '|' . $generation, $this->secret(), true), 0, 24);
        return self::PREFIX . $userId . '-' . $generation . '-' . rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    /** Die Person zu einem Token, wenn es zur aktuellen Fassung ihrer Adresse passt; sonst null. */
    private function userOf(string $token): ?User
    {
        if (preg_match(self::PATTERN, $token, $m) !== 1) {
            return null;
        }
        $userId = (int) $m[1];
        if ($userId <= 0 || (int) $m[2] !== $this->generation($userId) || !hash_equals($this->token($userId, (int) $m[2]), $token)) {
            return null;
        }
        return $this->app->users->find($userId);
    }

    private function secret(): string
    {
        $valid = static fn (mixed $v): ?string => is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) === 1 ? $v : null;
        $secret = $valid($this->app->settings->get(self::SECRET_SETTING));
        if ($secret !== null) {
            return $secret;
        }
        // Hat eine gleichzeitige Anfrage gerade eins erzeugt, dieses nehmen (sonst passten ihre Adressen nicht).
        $secret = $valid($this->app->settings->fresh(self::SECRET_SETTING)) ?? bin2hex(random_bytes(32));
        $this->app->settings->set(self::SECRET_SETTING, $secret);
        return $secret;
    }

    /** @return array{url: string, webcal: string, google: string} */
    private function links(string $token): array
    {
        $url = $this->app->env->calendarFeedUrl($token);
        $webcal = (string) preg_replace('#^https?://#i', 'webcal://', $url);
        return [
            'url' => $url,
            'webcal' => $webcal,
            // Google Kalender: „Kalender per URL hinzufügen“ mit der Adresse vorausgefüllt
            'google' => 'https://calendar.google.com/calendar/render?cid=' . rawurlencode($webcal),
        ];
    }

    /** @param array<string, mixed> $e */
    private static function key(array $e): string
    {
        return (string) ($e['response_key'] ?? $e['responses']['key'] ?? $e['id']);
    }

    /** @param array<string, mixed> $e */
    private static function startOf(array $e, \DateTimeZone $tz): int
    {
        try {
            return (new \DateTimeImmutable((string) $e['start'], $tz))->getTimestamp();
        } catch (\Exception) {
            return 0;
        }
    }

    /** @param array<string, mixed> $e */
    private static function endOf(array $e, \DateTimeZone $tz): int
    {
        $end = (string) (($e['end'] ?? '') !== '' ? $e['end'] : $e['start']);
        try {
            return (new \DateTimeImmutable($end, $tz))->getTimestamp();
        } catch (\Exception) {
            return PHP_INT_MAX;
        }
    }

    /** Text für einen Wert in iCalendar: Backslash, Semikolon, Komma und Zeilenumbrüche maskiert. */
    private static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $s);
    }

    /** Zeilen über 75 Bytes falten (RFC 5545, 3.1), ohne ein UTF-8-Zeichen zu teilen. */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $len = 0;
        $limit = 75;
        foreach (mb_str_split($line, 1, 'UTF-8') as $ch) {
            $b = strlen($ch);
            if ($len + $b > $limit) {
                $out .= "\r\n ";
                $len = 1;
                $limit = 75;
            }
            $out .= $ch;
            $len += $b;
        }
        return $out;
    }

    private function archiveRepo(): CalendarArchiveRepository
    {
        return $this->archive ??= new CalendarArchiveRepository($this->app->db);
    }
}
