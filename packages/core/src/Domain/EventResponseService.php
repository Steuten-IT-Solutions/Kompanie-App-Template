<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\EventPlaceRepository;
use KompanieApp\Core\Storage\EventResponseRepository;

/**
 * Zu- und Absagen bei Terminen des internen Kalenders, bei jeder Quelle (App, Google, iCal).
 *
 * - Erst nach dem Einschalten (Einstellungen → Kalender, ENABLED_SETTING, Vorgabe aus). Ausgeschaltet gibt es keine
 *   Rückmeldungen am Termin, keine Erinnerung, keinen Vorschlag „entschuldigt“ in der Anwesenheit; schon gespeicherte
 *   Rückmeldungen bleiben für ein erneutes Einschalten erhalten.
 * - Zusagen oder absagen darf, wer respond_calendar hat (setzt den internen Kalender voraus), mit einem kurzen Hinweis.
 *   Ändern und zurücknehmen bis zum Beginn des Termins; bei Terminen der App bis zum Ende des Anmeldeschlusses
 *   (respond_until), wenn der früher ist. Ganztägige Termine beginnen um 0 Uhr (Zeitzone der Kompanie).
 * - Jeder mit dem internen Kalender sieht bei jedem Termin die eigene Rückmeldung und wie viele zu- und abgesagt haben.
 *   Namen und Hinweise sieht nur, wer Zu- und Absagen sehen darf (view_responses; Admins haben alle Rechte).
 * - Gezählt werden alle, die zusagen dürfen; die Rückmeldungen anderer (z. B. von Personen, denen das Recht inzwischen
 *   fehlt) bleiben gespeichert, zählen aber nicht.
 * - Offline vorgemerkt (die App sendet später, decided_at = wann getippt): Wurde vor dem Ende der Frist getippt, gilt die
 *   Antwort auch, wenn sie erst danach ankommt, ohne zeitliche Grenze (Entscheidung 18.11.2026). Die Zeit kommt vom
 *   Gerät; liegt sie mehr als CLOCK_SKEW Sekunden in der Zukunft, gilt sie nicht. Solche Antworten sind als
 *   „nachträglich übertragen“ gekennzeichnet (Spalte decided_at, sonst leer).
 * - Gespeichert wird je Person und stabiler Kennung des Termins (response_key, sonst id), mit Titel und Datum als
 *   Momentaufnahme. Rückmeldungen zu Terminen, die länger als CalendarService::PAST_DAYS vorbei sind, löscht cleanup().
 *
 * Begleitung und Plätze (Issue #573), je Termin einstellbar von allen, die Termine pflegen (setPlaces):
 * - Begleitung erlauben: Wer zusagt, gibt die Zahl der Begleitpersonen an (nur als Zahl, ohne Obergrenze je Zusage;
 *   GUESTS_MAX fängt nur Tippfehler ab). Namen schreibt man bei Bedarf in den Hinweis.
 * - Plätze begrenzen: Jede Zusage belegt einen Platz und einen je Begleitperson. Passt eine neue Zusage nicht mehr ganz
 *   hinein (oder warten schon andere), kommt sie auf die Warteliste (status WAIT, waiting_since). Wird etwas frei
 *   (Absage, zurückgenommen, weniger Begleitung, mehr Plätze), rücken die Wartenden der Reihe nach auf; wer mit seiner
 *   Begleitung nicht ganz passt, bleibt vorn stehen und die nächste Person, die passt, rückt nach (fill()). Nachgerückt
 *   wird nur, solange man noch zu- und absagen kann; wer nachrückt, bekommt eine Benachrichtigung (PushService::
 *   TYPE_WAITLIST, auch per Mail).
 * - Wer schon zugesagt hat und mehr Begleitpersonen angibt, als frei sind, behält seine Zusage wie bisher (Fehler 409).
 *   Werden die Plätze verkleinert, bleiben alle Zusagen; neue kommen auf die Warteliste.
 * - Wartende zählen nicht als Zusage (Anwesenheit, Bericht, Zähler), sie sehen ihren Platz auf der Warteliste und
 *   verlassen sie mit einer Absage oder durch Zurücknehmen.
 */
final class EventResponseService
{
    public const YES = 'yes';
    public const NO = 'no';
    public const STATUSES = [self::YES, self::NO];
    /** Zugesagt, aber auf der Warteliste (Plätze begrenzt, Issue #573); zählt nicht als Zusage */
    public const WAIT = 'wait';
    /** Höchstzahl an Begleitpersonen je Zusage: keine Vorgabe der Kompanie, fängt nur Tippfehler ab */
    public const GUESTS_MAX = 999;
    public const CAPACITY_MAX = 100000;
    /** Ohne Einstellung: keine Begleitung, Plätze unbegrenzt */
    private const NO_PLACES = ['guests' => false, 'capacity' => null];
    public const NOTE_MAX = 191;
    /** So weit darf die Uhr des Geräts vorgehen (Sekunden), damit eine Zeit „wann getippt“ noch gilt */
    public const CLOCK_SKEW = 300;
    /** Zu- und Absagen eingeschaltet (Einstellungen → Kalender); fehlt der Wert, sind sie aus */
    public const ENABLED_SETTING = 'event_responses_enabled';
    /** Erinnerung an alle ohne Rückmeldung (Einstellungen → Kalender): an/aus und Vorlauf in Tagen vor Beginn */
    public const REMINDER_SETTING = 'event_response_reminder';
    public const REMINDER_DAYS_SETTING = 'event_response_reminder_days';
    public const REMINDER_DAYS_DEFAULT = 3;
    public const REMINDER_DAYS_MAX = 30;

    private ?EventResponseRepository $repo = null;
    private ?EventPlaceRepository $placeRepo = null;

    public function __construct(private readonly App $app)
    {
    }

    public function repository(): EventResponseRepository
    {
        return $this->repo ??= new EventResponseRepository($this->app->db);
    }

    public function placeRepository(): EventPlaceRepository
    {
        return $this->placeRepo ??= new EventPlaceRepository($this->app->db);
    }

    /** Sind Zu- und Absagen eingeschaltet (Einstellungen → Kalender)? Vorgabe: aus. */
    public function enabled(): bool
    {
        return (bool) $this->app->settings->get(self::ENABLED_SETTING, false);
    }

    /**
     * Einstellung prüfen (für SettingsService::update, nur wenn mitgeschickt).
     *
     * @return array<string, bool> Einstellung => Wert
     */
    public static function validEnabled(mixed $enabled): array
    {
        if ($enabled === null) {
            return [];
        }
        if (!in_array($enabled, ['0', '1'], true)) {
            throw ApiError::invalid(I18n::t('Ungültiger Wert für Zu- und Absagen (0 oder 1).'));
        }
        return [self::ENABLED_SETTING => $enabled === '1'];
    }

    private function assertEnabled(): void
    {
        if (!$this->enabled()) {
            throw ApiError::forbidden(I18n::t('Zu- und Absagen bei Terminen sind ausgeschaltet.'));
        }
    }

    /**
     * Termine des Kalenders mit dem Feld responses für $viewer: eigene Rückmeldung, Zähler, Frist, ob noch änderbar. Ohne
     * Anmeldung (Gast mit dem internen Kalender) nur die Zähler. Ausgeschaltet ohne das Feld responses.
     *
     * @param array<int, array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public function annotate(?User $viewer, array $events): array
    {
        if (!$this->enabled()) {
            return array_values(array_map(static function (array $e): array {
                unset($e['response_key']);
                return $e;
            }, $events));
        }
        $keys = array_map(self::key(...), array_values($events));
        $byEvent = $this->repository()->forEvents($keys);
        $placesByEvent = $this->placeRepository()->forKeys($keys);
        $audience = $this->audience();
        $mayRespond = $viewer !== null && $viewer->id > 0 && $viewer->can(Capability::RespondCalendar);
        $mayList = $viewer !== null && $viewer->can(Capability::ViewResponses);
        $now = $this->app->time()->timestamp();
        $out = [];
        foreach ($events as $e) {
            $rows = $byEvent[self::key($e)] ?? [];
            $mine = null;
            $counts = [self::YES => 0, self::NO => 0];
            $guests = 0;
            foreach ($rows as $r) {
                if ($viewer !== null && $r['user_id'] === $viewer->id) {
                    $mine = $r;
                }
                if (isset($audience[$r['user_id']]) && isset($counts[$r['status']])) {
                    $counts[$r['status']]++;
                    $guests += $r['status'] === self::YES ? $r['guests'] : 0;
                }
            }
            $places = $placesByEvent[self::key($e)] ?? self::NO_PLACES;
            $waiting = self::waiting($rows, $audience);
            $position = null;
            foreach ($waiting as $i => $r) {
                if ($mine !== null && $r['user_id'] === $mine['user_id']) {
                    $position = $i + 1;
                }
            }
            $deadline = $this->deadline($e);
            $key = self::key($e);
            unset($e['response_key']);
            $e['responses'] = [
                // Stabile Kennung: Die App merkt Antworten darunter vor und sendet sie damit (gilt auch nach dem Verschieben)
                'key' => $key,
                'mine' => $mine['status'] ?? null,
                'note' => $mine['note'] ?? '',
                'yes' => $counts[self::YES],
                'no' => $counts[self::NO],
                'until' => $this->iso($deadline),
                'open' => $now < $deadline,
                'can_respond' => $mayRespond,
                'can_list' => $mayList,
                // Begleitung und Plätze (Issue #573): eigene Begleitung, Begleitung aller Zusagen, belegte Plätze
                // (Zusagen plus Begleitung), Wartende und der eigene Platz auf der Warteliste (mine = 'wait')
                'guests' => $mine !== null && in_array($mine['status'], [self::YES, self::WAIT], true) ? $mine['guests'] : 0,
                'yes_guests' => $guests,
                'guests_allowed' => $places['guests'],
                'capacity' => $places['capacity'],
                'taken' => $counts[self::YES] + $guests,
                'waiting' => count($waiting),
                'position' => $position,
            ];
            $out[] = $e;
        }
        return $out;
    }

    /**
     * Eigene Zu- oder Absage setzen; Antwort: der Termin mit responses wie in annotate().
     *
     * @return array<string, mixed>
     */
    public function respond(User $user, string $id, mixed $status, mixed $note, mixed $decidedAt = null, mixed $guests = null): array
    {
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            throw ApiError::invalid(I18n::t('Bitte zusagen oder absagen.'));
        }
        $this->assertEnabled();
        $note = is_string($note) ? Text::line($note) : '';
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw ApiError::invalid(I18n::t('Der Hinweis ist zu lang (höchstens {max} Zeichen).', ['max' => self::NOTE_MAX]));
        }
        [$event, $late] = $this->openOrDecidedInTime($id, $decidedAt);
        $promoted = $this->exclusive($event, function () use ($event, $user, $status, $note, $guests, $late): array {
            $existing = $this->repository()->find(self::key($event), $user->id);
            $count = $this->validGuests($guests, $status, $existing, $this->placesOf(self::key($event)));
            return $this->apply($event, $user->id, $status, $note, $count, $user->id, $late, $existing);
        });
        $this->notifyPromoted($event, $promoted, $user->id);
        return $this->annotate($user, [$event])[0];
    }

    /**
     * Eigene Rückmeldung zurücknehmen (wieder „keine Rückmeldung“).
     *
     * @return array<string, mixed>
     */
    public function withdraw(User $user, string $id, mixed $decidedAt = null): array
    {
        $this->assertEnabled();
        [$event, $late] = $this->openOrDecidedInTime($id, $decidedAt);
        $promoted = $this->exclusive($event, function () use ($event, $user, $late): array {
            $this->repository()->delete(self::key($event), $user->id);
            return $this->fill($event, $late !== null);
        });
        $this->notifyPromoted($event, $promoted, $user->id);
        return $this->annotate($user, [$event])[0];
    }

    /**
     * Wer zu- oder abgesagt hat und wer sich noch nicht gemeldet hat (für alle, die Termine pflegen dürfen).
     *
     * Wartende (Plätze begrenzt) stehen in waiting, in der Reihenfolge der Warteliste.
     *
     * @return array{event: array<string, mixed>, yes: list<array{id: int, name: string, note: string, late: bool, guests: int}>, no: list<array{id: int, name: string, note: string, late: bool, guests: int}>, waiting: list<array{id: int, name: string, note: string, late: bool, guests: int}>, none: list<array{id: int, name: string}>}
     */
    public function overview(User $viewer, string $id): array
    {
        $this->assertEnabled();
        $event = $this->event($id);
        $rows = [];
        foreach ($this->repository()->forEvents([self::key($event)])[self::key($event)] ?? [] as $r) {
            $rows[$r['user_id']] = $r;
        }
        $audience = $this->audience();
        $out = ['event' => $this->annotate($viewer, [$event])[0], 'yes' => [], 'no' => [], 'waiting' => [], 'none' => []];
        $person = static fn (User $u, array $r): array => ['id' => $u->id, 'name' => $u->name, 'note' => $r['note'], 'late' => $r['decided_at'] !== null, 'guests' => $r['status'] === self::NO ? 0 : $r['guests']];
        foreach ($audience as $u) {
            $r = $rows[$u->id] ?? null;
            if ($r !== null && $r['status'] === self::WAIT) {
                continue;
            }
            if ($r === null || !in_array($r['status'], self::STATUSES, true)) {
                $out['none'][] = ['id' => $u->id, 'name' => $u->name];
            } else {
                $out[$r['status']][] = $person($u, $r);
            }
        }
        foreach (self::waiting(array_values($rows), $audience) as $r) {
            $out['waiting'][] = $person($audience[$r['user_id']], $r);
        }
        return $out;
    }

    /**
     * Für eine andere Person zu- oder absagen bzw. ihre Rückmeldung entfernen ($status null), z. B. nach einem Anruf (wer
     * die Anwesenheit erfasst). Es gilt dieselbe Frist; ein vorhandener Hinweis und die Begleitung bleiben. Sind die Plätze
     * begrenzt und voll, kommt eine Zusage auf die Warteliste (status dann 'wait').
     *
     * @return array{user_id: int, status: string|null, note: string}
     */
    public function respondFor(User $actor, string $id, int $userId, mixed $status): array
    {
        if ($status !== null && (!is_string($status) || !in_array($status, self::STATUSES, true))) {
            throw ApiError::invalid(I18n::t('Bitte zusagen, absagen oder die Rückmeldung entfernen.'));
        }
        $this->assertEnabled();
        if (!isset($this->audience()[$userId])) {
            throw ApiError::invalid(I18n::t('Diese Person kann bei Terminen nicht zu- oder absagen.'));
        }
        $event = $this->openEvent($id);
        $key = self::key($event);
        if ($status === null) {
            $promoted = $this->exclusive($event, function () use ($event, $key, $userId): array {
                $this->repository()->delete($key, $userId);
                return $this->fill($event);
            });
            $this->notifyPromoted($event, $promoted, $actor->id);
            return ['user_id' => $userId, 'status' => null, 'note' => ''];
        }
        [$promoted, $note] = $this->exclusive($event, function () use ($event, $key, $userId, $status, $actor): array {
            $existing = $this->repository()->find($key, $userId);
            $note = $existing['note'] ?? '';
            $guests = $status === self::NO || $existing === null || $existing['status'] === self::NO ? 0 : $existing['guests'];
            return [$this->apply($event, $userId, $status, $note, $guests, $actor->id, null, $existing), $note];
        });
        $this->notifyPromoted($event, $promoted, $actor->id);
        $now = $this->repository()->find($key, $userId);
        return ['user_id' => $userId, 'status' => $now['status'] ?? $status, 'note' => $note];
    }

    /**
     * Rückmeldungen zu einem Termin für seine Anwesenheitsliste: ob es den Termin noch gibt, ob die Frist läuft, wer
     * zu- und absagen darf und wer wie geantwortet hat. Ohne den Termin (gelöscht, Kalender gestört) oder ausgeschaltet null.
     *
     * @return array{open: bool, audience: array<int, true>, rows: array<int, array{status: string, note: string, late: bool}>}|null
     */
    public function forAttendance(string $id): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        try {
            $event = $this->event($id);
        } catch (ApiError) {
            return null;
        }
        $rows = [];
        foreach ($this->repository()->forEvents([self::key($event)])[self::key($event)] ?? [] as $r) {
            if (in_array($r['status'], self::STATUSES, true)) {
                $rows[$r['user_id']] = ['status' => $r['status'], 'note' => $r['note'], 'late' => $r['decided_at'] !== null];
            }
        }
        return [
            'open' => $this->app->time()->timestamp() < $this->deadline($event),
            'audience' => array_map(static fn (): bool => true, $this->audience()),
            'rows' => $rows,
        ];
    }

    /** Stabile Kennung, unter der die Rückmeldungen zu diesem Termin gespeichert sind (für das Änderungsprotokoll). */
    public function keyOf(string $id): ?string
    {
        try {
            return self::key($this->event($id));
        } catch (ApiError) {
            return null;
        }
    }

    /** @return array{enabled: bool, days: int} Erinnerung an alle ohne Rückmeldung (Standard: an, 3 Tage vorher) */
    public function reminderSettings(): array
    {
        $s = $this->app->settings;
        $days = $s->get(self::REMINDER_DAYS_SETTING, self::REMINDER_DAYS_DEFAULT);
        return [
            'enabled' => (bool) $s->get(self::REMINDER_SETTING, true),
            'days' => is_numeric($days) && (int) $days >= 1 && (int) $days <= self::REMINDER_DAYS_MAX ? (int) $days : self::REMINDER_DAYS_DEFAULT,
        ];
    }

    /**
     * Einstellungen der Erinnerung ändern; nur die mitgeschickten Felder (für SettingsService::update, schon geprüft).
     *
     * @return array<string, bool|int> Einstellung => Wert
     */
    public static function validReminder(mixed $enabled, mixed $days): array
    {
        $out = [];
        if ($enabled !== null) {
            if (!in_array($enabled, ['0', '1', true, false], true)) {
                throw ApiError::invalid(I18n::t('Ungültiger Wert für die Erinnerung (0 oder 1).'));
            }
            $out[self::REMINDER_SETTING] = $enabled === '1' || $enabled === true;
        }
        if ($days !== null) {
            $n = Input::integer($days);
            if ($n === null || $n < 1 || $n > self::REMINDER_DAYS_MAX) {
                throw ApiError::invalid(I18n::t('Die Erinnerung geht 1 bis {max} Tage vor dem Termin.', ['max' => self::REMINDER_DAYS_MAX]));
            }
            $out[self::REMINDER_DAYS_SETTING] = $n;
        }
        return $out;
    }

    /**
     * Termine, an die heute ($today, Zeitzone der Kompanie) erinnert wird: mit Anmeldeschluss am Tag davor (rund 24
     * Stunden vor seinem Ende), sonst die Tage des Vorlaufs vor Beginn. Nur solange man noch zu- und absagen kann.
     *
     * @param array<int, array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public function dueForReminder(array $events, string $today): array
    {
        $days = $this->reminderSettings()['days'];
        $tz = $this->app->time()->timezone();
        $tomorrow = (new \DateTimeImmutable($today, $tz))->modify('+1 day')->format('Y-m-d');
        $target = (new \DateTimeImmutable($today, $tz))->modify('+' . $days . ' days')->format('Y-m-d');
        $now = $this->app->time()->timestamp();
        $out = [];
        foreach ($events as $e) {
            if ($now >= $this->deadline($e)) {
                continue;
            }
            $until = $e['respond_until'] ?? null;
            $due = is_string($until) && Input::isDate($until) ? $until === $tomorrow : $this->localDate((string) $e['start']) === $target;
            if ($due) {
                $out[] = $e;
            }
        }
        return $out;
    }

    /**
     * Je Person (alle, die zu- und absagen dürfen) die Termine ohne ihre Rückmeldung; ausgeschaltet niemand.
     *
     * @param list<array<string, mixed>> $events
     * @return array<int, list<array<string, mixed>>> Benutzer-ID => Termine
     */
    public function withoutResponse(array $events): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $rows = $this->repository()->forEvents(array_map(self::key(...), $events));
        $out = [];
        foreach ($this->audience() as $uid => $u) {
            foreach ($events as $e) {
                $answered = false;
                foreach ($rows[self::key($e)] ?? [] as $r) {
                    $answered = $answered || $r['user_id'] === $uid;
                }
                if (!$answered) {
                    $out[$uid][] = $e;
                }
            }
        }
        return $out;
    }

    /**
     * Wer bei welchen dieser Termine abgesagt hat (für die Erinnerung am Vortag); ausgeschaltet niemand.
     *
     * @param list<array<string, mixed>> $events
     * @return array<int, array<string, true>> Benutzer-ID => Kennungen der Termine (id)
     */
    public function declined(array $events): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $byKey = [];
        foreach ($events as $e) {
            $byKey[self::key($e)][] = (string) $e['id'];
        }
        $out = [];
        foreach ($this->repository()->forEvents(array_map(strval(...), array_keys($byKey))) as $key => $rows) {
            foreach ($rows as $r) {
                if ($r['status'] === self::NO) {
                    foreach ($byKey[$key] ?? [] as $id) {
                        $out[$r['user_id']][$id] = true;
                    }
                }
            }
        }
        return $out;
    }

    /** Rückmeldungen zu Terminen löschen, die länger als CalendarService::PAST_DAYS vorbei sind. */
    public function cleanup(): int
    {
        $before = $this->app->time()->today()->modify('-' . CalendarService::PAST_DAYS . ' days')->format('Y-m-d');
        $this->placeRepository()->deleteBefore($before);
        return $this->repository()->deleteBefore($before);
    }

    /**
     * Begleitung erlauben und Plätze begrenzen (null: unbegrenzt) für einen Termin (wer Termine pflegt). Beides aus
     * entfernt die Einstellung. Mehr oder unbegrenzte Plätze lassen Wartende gleich nachrücken. Antwort: der Termin mit
     * responses wie in annotate().
     *
     * @return array<string, mixed>
     */
    public function setPlaces(User $actor, string $id, mixed $guests, mixed $capacity): array
    {
        if (!in_array($guests, ['0', '1', 0, 1, true, false], true)) {
            throw ApiError::invalid(I18n::t('Ungültiger Wert für die Begleitung (0 oder 1).'));
        }
        $limit = null;
        if ($capacity !== null && $capacity !== '') {
            $limit = Input::integer($capacity);
            if ($limit === null || $limit < 1 || $limit > self::CAPACITY_MAX) {
                throw ApiError::invalid(I18n::t('Die Zahl der Plätze muss zwischen 1 und {max} liegen.', ['max' => self::CAPACITY_MAX]));
            }
        }
        $this->assertEnabled();
        $event = $this->event($id);
        $key = self::key($event);
        $allow = $guests === '1' || $guests === 1 || $guests === true;
        if (!$allow && $limit === null) {
            $this->placeRepository()->delete($key);
        } else {
            $this->placeRepository()->save(
                $key,
                $allow,
                $limit,
                mb_substr(Text::line((string) $event['title']), 0, 191),
                $this->localDate((string) $event['start']),
                $actor->id,
                $this->app->time()->nowUtc(),
            );
        }
        if ($limit !== null) {
            // Bestehende Abos bekommen die Art „von der Warteliste nachgerückt“ einmalig dazu.
            $this->app->push()->offerTypeToExisting(PushService::TYPE_WAITLIST);
        }
        $this->notifyPromoted($event, $this->exclusive($event, fn (): array => $this->fill($event)), $actor->id);
        return $this->annotate($actor, [$event])[0];
    }

    /** Kennung der Zeile mit Begleitung und Plätzen eines Termins (Änderungsprotokoll), null ohne Einstellung. */
    public function placesRowIdOf(string $id): ?int
    {
        $key = $this->keyOf($id);
        return $key === null ? null : $this->placeRepository()->idOf($key);
    }

    /** @return array{guests: bool, capacity: int|null} */
    private function placesOf(string $key): array
    {
        return $this->placeRepository()->forKeys([$key])[$key] ?? self::NO_PLACES;
    }

    /**
     * Zahl der Begleitpersonen prüfen. Nicht mitgeschickt: die bisherige (bei einer Zusage oder auf der Warteliste),
     * sonst keine. Bei einer Absage immer 0. Eine schon gespeicherte Zahl bleibt gültig, auch wenn die Begleitung
     * inzwischen ausgeschaltet ist.
     *
     * @param array<string, mixed>|null $existing
     * @param array{guests: bool, capacity: int|null} $places
     */
    private function validGuests(mixed $guests, string $status, ?array $existing, array $places): int
    {
        $before = $existing !== null && in_array($existing['status'], [self::YES, self::WAIT], true) ? (int) $existing['guests'] : 0;
        if ($status === self::NO) {
            return 0;
        }
        if ($guests === null) {
            return $before;
        }
        $n = Input::integer($guests);
        if ($n === null || $n < 0 || $n > self::GUESTS_MAX) {
            throw ApiError::invalid(I18n::t('Bitte eine Zahl an Begleitpersonen von 0 bis {max} angeben.', ['max' => self::GUESTS_MAX]));
        }
        if ($n > 0 && !$places['guests'] && $n !== $before) {
            throw ApiError::invalid(I18n::t('Bei diesem Termin ist keine Begleitung vorgesehen.'));
        }
        return $n;
    }

    /**
     * Bei begrenzten Plätzen immer nur eine Antwort je Termin zugleich bearbeiten: Freie Plätze lesen und vergeben gehört
     * zusammen, sonst bekämen zwei gleichzeitige Zusagen denselben Platz. Ohne Grenze ist keine Sperre nötig.
     * Benachrichtigungen gehören nicht in $fn, damit die Sperre kurz bleibt.
     *
     * @template T
     * @param array<string, mixed> $event
     * @param callable(): T $fn
     * @return T
     */
    private function exclusive(array $event, callable $fn): mixed
    {
        $key = self::key($event);
        return $this->placesOf($key)['capacity'] === null ? $fn() : $this->placeRepository()->locked($key, $fn);
    }

    /**
     * Zu- oder Absage speichern und die Warteliste nachziehen. Eine Zusage bei begrenzten Plätzen: Wer schon zugesagt
     * hat, behält den Platz, wenn die neue Zahl an Begleitpersonen hineinpasst (sonst 409); alle anderen kommen auf die
     * Warteliste (bleiben dort an ihrer Stelle) und rücken gleich nach, wenn sie passen. Zurück: wer nachgerückt ist.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed>|null $existing
     * @return list<int>
     */
    private function apply(array $event, int $userId, string $status, string $note, int $guests, int $by, ?string $late, ?array $existing): array
    {
        $key = self::key($event);
        $title = mb_substr(Text::line((string) $event['title']), 0, 191);
        $date = $this->localDate((string) $event['start']);
        $now = $this->app->time()->nowUtc();
        $capacity = $this->placesOf($key)['capacity'];
        if ($status === self::NO || $capacity === null) {
            $this->repository()->save($key, $userId, $status, $note, $title, $date, $by, $now, $late, $guests);
            return $this->fill($event, $late !== null);
        }
        $audience = $this->audience();
        if ($existing !== null && $existing['status'] === self::YES) {
            $rows = $this->repository()->forEvents([$key])[$key] ?? [];
            $free = $capacity - self::taken($rows, $audience) + (isset($audience[$userId]) ? 1 + (int) $existing['guests'] : 0);
            if (1 + $guests > $free) {
                throw new ApiError(409, 'no_places', I18n::t('Dafür sind nicht genug Plätze frei (frei: {free}).', ['free' => max(0, $free - 1)]));
            }
            $this->repository()->save($key, $userId, self::YES, $note, $title, $date, $by, $now, $late, $guests);
            return $this->fill($event, $late !== null);
        }
        $since = $existing !== null && $existing['status'] === self::WAIT ? ($existing['waiting_since'] ?? $now) : $this->nextWaitingSince($key, $now);
        $this->repository()->save($key, $userId, self::WAIT, $note, $title, $date, $by, $now, $late, $guests, $since);
        return $this->fill($event, $late !== null);
    }

    /**
     * Zeit für eine neue Person auf der Warteliste: jetzt, mindestens aber eine Sekunde nach der zuletzt dazugekommenen.
     * So bleibt die Reihenfolge eindeutig, auch wenn zwei in derselben Sekunde zusagen oder jemand nach einer Absage
     * (alte Zeile, kleinere ID) wieder zusagt.
     */
    private function nextWaitingSince(string $key, string $now): string
    {
        $last = null;
        foreach ($this->repository()->forEvents([$key])[$key] ?? [] as $r) {
            if ($r['status'] === self::WAIT && $r['waiting_since'] !== null && ($last === null || strcmp($r['waiting_since'], $last) > 0)) {
                $last = $r['waiting_since'];
            }
        }
        if ($last === null || strcmp($now, $last) > 0) {
            return $now;
        }
        return gmdate('Y-m-d H:i:s', (int) strtotime($last . ' UTC') + 1);
    }

    /**
     * Wartende nachrücken lassen, so weit Plätze frei sind: der Reihe nach; wer mit Begleitung nicht ganz passt, bleibt
     * stehen, die nächste Person, die passt, rückt nach. Nur solange man zu- und absagen kann (außer $anyTime: eine
     * offline vor der Frist getippte Antwort kommt erst danach an). Zurück: wer nachgerückt ist.
     *
     * @param array<string, mixed> $event
     * @return list<int>
     */
    private function fill(array $event, bool $anyTime = false): array
    {
        if (!$anyTime && $this->app->time()->timestamp() >= $this->deadline($event)) {
            return [];
        }
        $key = self::key($event);
        $rows = $this->repository()->forEvents([$key])[$key] ?? [];
        $audience = $this->audience();
        $waiting = self::waiting($rows, $audience);
        if ($waiting === []) {
            return [];
        }
        $capacity = $this->placesOf($key)['capacity'];
        $free = $capacity === null ? PHP_INT_MAX : $capacity - self::taken($rows, $audience);
        $now = $this->app->time()->nowUtc();
        $out = [];
        foreach ($waiting as $r) {
            $need = 1 + $r['guests'];
            if ($need <= $free && $this->repository()->promote($key, $r['user_id'], $now)) {
                $free -= $need;
                $out[] = $r['user_id'];
            }
        }
        return $out;
    }

    /**
     * Benachrichtigung an alle, die nachgerückt sind, außer an wen gerade selbst geantwortet hat.
     *
     * @param array<string, mixed> $event
     * @param list<int> $userIds
     */
    private function notifyPromoted(array $event, array $userIds, int $actorId): void
    {
        $userIds = array_values(array_filter($userIds, static fn (int $id): bool => $id !== $actorId));
        if ($userIds !== []) {
            $this->app->pushTriggers()->waitlistPromoted($event, $userIds);
        }
    }

    /**
     * Belegte Plätze: Zusagen plus Begleitung (nur, wer zusagen darf).
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, User> $audience
     */
    private static function taken(array $rows, array $audience): int
    {
        $n = 0;
        foreach ($rows as $r) {
            if ($r['status'] === self::YES && isset($audience[$r['user_id']])) {
                $n += 1 + (int) $r['guests'];
            }
        }
        return $n;
    }

    /**
     * Die Warteliste in ihrer Reihenfolge (wer zuerst kam), nur wer zusagen darf.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, User> $audience
     * @return list<array<string, mixed>>
     */
    private static function waiting(array $rows, array $audience): array
    {
        $out = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === self::WAIT && isset($audience[$r['user_id']])));
        // Die Zeiten sind eindeutig (nextWaitingSince)
        usort($out, static fn (array $a, array $b): int => strcmp((string) $a['waiting_since'], (string) $b['waiting_since']));
        return $out;
    }

    /**
     * Ende der Frist als Unix-Zeit: der Beginn des Termins, bei einem früheren Anmeldeschluss das Ende dieses Tages.
     *
     * @param array<string, mixed> $e
     */
    public function deadline(array $e): int
    {
        $tz = $this->app->time()->timezone();
        $start = (string) $e['start'];
        $begin = strlen($start) === 10
            ? (new \DateTimeImmutable($start, $tz))->getTimestamp()
            : (int) strtotime($start);
        $until = $e['respond_until'] ?? null;
        if (is_string($until) && Input::isDate($until)) {
            $end = (new \DateTimeImmutable($until, $tz))->modify('+1 day')->getTimestamp();
            return min($begin, $end);
        }
        return $begin;
    }

    /**
     * Alle, die zusagen dürfen, nach ID.
     *
     * @return array<int, User>
     */
    private function audience(): array
    {
        $out = [];
        // Mit Gästen: Gibt der Admin Gästen das Recht, zählen ihre Rückmeldungen mit.
        foreach ($this->app->users->list(true) as $u) {
            if ($u->can(Capability::RespondCalendar)) {
                $out[$u->id] = $u;
            }
        }
        return $out;
    }

    /**
     * Ein Termin des internen Kalenders nach seiner Kennung (wie in GET /calendar) oder seiner stabilen Kennung (responses.key).
     *
     * @return array<string, mixed>
     */
    private function event(string $id): array
    {
        $events = $this->app->calendar()->events();
        foreach ($events as $e) {
            if ((string) $e['id'] === $id) {
                return $e;
            }
        }
        // Auch unter der stabilen Kennung (responses.key): Bei iCal ändert sich die id beim Verschieben des Termins,
        // eine offline vorgemerkte Antwort soll trotzdem ankommen.
        foreach ($events as $e) {
            if (isset($e['response_key']) && (string) $e['response_key'] === $id) {
                return $e;
            }
        }
        throw ApiError::notFound(I18n::t('Diesen Termin gibt es im Kalender nicht (mehr).'));
    }

    /**
     * Ein Termin, bei dem man noch zu- oder absagen kann.
     *
     * @return array<string, mixed>
     */
    private function openEvent(string $id): array
    {
        $event = $this->event($id);
        if ($this->app->time()->timestamp() >= $this->deadline($event)) {
            throw new ApiError(409, 'responses_closed', I18n::t('Für diesen Termin kannst du nicht mehr zu- oder absagen.'));
        }
        return $event;
    }

    /**
     * Ein Termin, bei dem man noch zu- oder absagen kann, oder bei dem die Antwort vor dem Ende der Frist getippt wurde
     * ($decidedAt, ISO 8601 vom Gerät; offline vorgemerkt). Zurück: der Termin und, wenn die Frist schon vorbei ist, die
     * Zeit des Tippens (UTC, Y-m-d H:i:s) zum Kennzeichnen „nachträglich übertragen“, sonst null.
     *
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function openOrDecidedInTime(string $id, mixed $decidedAt): array
    {
        $event = $this->event($id);
        $now = $this->app->time()->timestamp();
        $deadline = $this->deadline($event);
        if ($now < $deadline) {
            return [$event, null];
        }
        $decided = self::decidedAt($decidedAt);
        if ($decided === null || $decided >= $deadline || $decided > $now + self::CLOCK_SKEW) {
            throw new ApiError(409, 'responses_closed', 'Für diesen Termin kannst du nicht mehr zu- oder absagen.');
        }
        return [$event, gmdate('Y-m-d H:i:s', $decided)];
    }

    /** Zeit „wann getippt“ als Unix-Zeit; null, wenn nicht angegeben oder ungültig. */
    private static function decidedAt(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $value)) {
            return null;
        }
        $t = strtotime($value);
        return $t === false ? null : $t;
    }

    /** @param array<string, mixed> $e */
    private static function key(array $e): string
    {
        return (string) ($e['response_key'] ?? $e['id']);
    }

    private function localDate(string $start): string
    {
        if (strlen($start) === 10) {
            return $start;
        }
        return (new \DateTimeImmutable($start))->setTimezone($this->app->time()->timezone())->format('Y-m-d');
    }

    private function iso(int $ts): string
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone($this->app->time()->timezone())->format('c');
    }
}
