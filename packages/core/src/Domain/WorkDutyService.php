<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\WorkDutyRepository;

/**
 * Arbeitsdienste (Bereich work_duties): Dienste mit Datum, Uhrzeit und Ort, auf die die Verwaltung Personen einteilt oder
 * für die sich Mitglieder selbst melden. Geplant mit Christian am 02.12.2026:
 *
 * - Eigener Bereich: Pflegen in der Verwaltung (view_work_duties sehen, manage_work_duties pflegen), ansehen und melden
 *   unter Intern (alle mit dem Recht member).
 * - Einteilen (source assigned) und selbst melden (source signup); Melden ist je Dienst abschaltbar (self_signup) und nur
 *   möglich, solange Plätze frei sind (needed, leer = beliebig viele) und der Dienst nicht begonnen hat.
 * - Ein Dienst hat eigenes Datum, Uhrzeit und Ort, optional mit einem Termin des internen Kalenders verknüpft (event_key;
 *   der Titel des Termins bleibt als Momentaufnahme stehen, auch wenn der Termin verschwindet).
 * - Austragen: Wer sich selbst gemeldet hat, trägt sich bis WITHDRAW_BEFORE vor Beginn selbst aus. Eingeteilte sagen nur
 *   mit Grund ab (cancel_note); die Verwaltung entscheidet danach, ob „entschuldigt“ oder „fehlt“ gilt.
 * - Alle Mitglieder sehen die Namen auf einem Dienst (Abgesagte nicht); Absagen mit Grund und den Stand nach dem Dienst
 *   (erschienen, entschuldigt, fehlt) sieht nur, wer view_work_duties hat.
 * - Eingeteilt werden und melden können nur Personen mit dem Recht member (Punkte und Strafen gibt es nur für Mitglieder).
 *
 * - Punkte und Strafen: Am Dienst stehen Punkte fürs Erscheinen (points) und ein Strafbetrag fürs Fehlen (penalty_cents).
 *   Ein Knopf bucht sie für alle mit dem Stand „erschienen“ bzw. „fehlt“, die aus diesem Dienst noch keine haben
 *   (points.work_duty_id, penalties.work_duty_id; stornierte zählen nicht). Punkte buchen braucht manage_points und den
 *   Bereich Punkte, Strafen manage_penalties und den Bereich Strafen. Beträge und Buchungen sieht nur view_work_duties.
 * - Benachrichtigungen (Art work_duties, Push und Mail): eingeteilt, ausgetragen, Datum/Uhrzeit/Ort geändert, Dienst
 *   gelöscht und Erinnerung am Vortag an die Personen des Dienstes (ohne Abgesagte, nie an die Person, die es auslöst);
 *   Absagen mit Grund an alle mit manage_work_duties. Nur für Dienste ab heute.
 *
 * Beginn eines Dienstes: Datum mit Uhrzeit (ohne Uhrzeit 0:00) in der Zeitzone der Kompanie.
 *
 * @phpstan-import-type Duty from WorkDutyRepository
 * @phpstan-import-type Person from WorkDutyRepository
 */
final class WorkDutyService
{
    public const FEATURE = 'work_duties';
    public const ASSIGNED = 'assigned';
    public const SIGNUP = 'signup';
    public const PRESENT = 'present';
    public const EXCUSED = 'excused';
    public const ABSENT = 'absent';
    public const STATUSES = [self::PRESENT, self::EXCUSED, self::ABSENT];
    public const TITLE_MAX = 120;
    public const DESCRIPTION_MAX = 2000;
    public const LOCATION_MAX = 191;
    public const NOTE_MAX = 500;
    public const NEEDED_MAX = 999;
    /** Selbst Gemeldete tragen sich bis so viele Sekunden vor Beginn selbst aus (Entscheidung: 24 Stunden). */
    public const WITHDRAW_BEFORE = 86400;
    /** So viele vergangene Dienste zeigt die Verwaltung. */
    public const RECENT = 50;

    private ?WorkDutyRepository $repo = null;

    public function __construct(private readonly App $app)
    {
    }

    public function repository(): WorkDutyRepository
    {
        return $this->repo ??= new WorkDutyRepository($this->app->db);
    }

    /* ---------------------------------------------------------------- */
    /* Ansehen                                                           */
    /* ---------------------------------------------------------------- */

    /**
     * Intern → Arbeitsdienste: alle kommenden Dienste (ab heute) aus Sicht der Person.
     *
     * @return list<array<string, mixed>>
     */
    public function upcoming(User $viewer): array
    {
        return $this->format($viewer, $this->repository()->from($this->today()));
    }

    /**
     * Verwaltung → Arbeitsdienste: kommende Dienste (früheste zuerst) und die letzten vergangenen (späteste zuerst).
     *
     * @return array{upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>}
     */
    public function overview(User $viewer): array
    {
        $today = $this->today();
        return [
            'upcoming' => $this->format($viewer, $this->repository()->from($today)),
            'past' => $this->format($viewer, $this->repository()->before($today, self::RECENT)),
        ];
    }

    /**
     * Ein Dienst; Mitglieder sehen jeden Dienst (auch vergangene, z. B. über eine Benachrichtigung). Wer Dienste pflegt,
     * bekommt dazu die Personen zur Auswahl (candidates).
     *
     * @return array<string, mixed>
     */
    public function detail(User $viewer, int $id): array
    {
        $duty = $this->find($id);
        $out = $this->format($viewer, [$duty])[0];
        if ($viewer->can(Capability::ManageWorkDuties)) {
            $out['candidates'] = array_map(static fn (User $u): array => ['id' => $u->id, 'name' => $u->name], $this->members());
        }
        return $out;
    }

    /**
     * Für die Kachel unter Intern (/config workDuties): wie viele kommende Dienste die Person hat (ohne abgesagte).
     *
     * @return array{mine: int}
     */
    public function counts(User $user): array
    {
        return ['mine' => $user->isMember() ? $this->repository()->countFor($user->id, $this->today()) : 0];
    }

    /**
     * Termine des internen Kalenders zum Verknüpfen: ab heute, mit Datum, Uhrzeit und Ort zum Übernehmen. Ohne Bereich
     * Kalender leer.
     *
     * @return list<array{key: string, title: string, date: string, start_time: string|null, end_time: string|null, location: string}>
     */
    public function events(): array
    {
        if (!$this->app->features()->enabled('calendar') || !$this->app->calendar()->isConfigured()) {
            return [];
        }
        $today = $this->today();
        $out = [];
        foreach ($this->app->calendar()->events() as $e) {
            [$date, $start] = $this->localDateTime((string) ($e['start'] ?? ''));
            if ($date === '' || $date < $today) {
                continue;
            }
            [$endDate, $end] = $this->localDateTime((string) ($e['end'] ?? ''));
            $out[] = [
                'key' => (string) $e['id'],
                'title' => (string) $e['title'],
                'date' => $date,
                'start_time' => (bool) ($e['all_day'] ?? false) ? null : $start,
                // Ende nur am selben Tag übernehmen (ein Dienst hat ein Datum)
                'end_time' => (bool) ($e['all_day'] ?? false) || $endDate !== $date ? null : $end,
                'location' => (string) ($e['location'] ?? ''),
            ];
        }
        return $out;
    }

    /* ---------------------------------------------------------------- */
    /* Pflegen (manage_work_duties)                                      */
    /* ---------------------------------------------------------------- */

    /**
     * @param array<string, mixed> $in title, description, date, start_time, end_time, location, needed, self_signup, event_key
     * @return array<string, mixed>
     */
    public function create(User $actor, array $in): array
    {
        $values = $this->validate($in, null);
        $now = $this->app->time()->nowUtc();
        $id = $this->repository()->create($values + ['created_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now]);
        // Beim ersten Dienst bekommen bestehende Abos der Mitglieder die neue Art (wie bei den Listen).
        $this->notify(fn () => $this->app->push()->offerTypeToExisting(PushService::TYPE_WORK_DUTIES));
        return $this->detail($actor, $id);
    }

    /**
     * Ändern: nur die mitgeschickten Felder.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public function update(User $actor, int $id, array $in): array
    {
        $duty = $this->find($id);
        $values = $this->validate($in, $duty);
        $this->repository()->update($id, $values + ['updated_at' => $this->app->time()->nowUtc()]);
        $after = $this->find($id);
        $moved = false;
        foreach (['duty_date', 'start_time', 'end_time', 'location'] as $field) {
            $moved = $moved || $duty[$field] !== $after[$field];
        }
        if ($moved) {
            $this->notifyPeople($after, $actor->id, 'changed');
        }
        return $this->detail($actor, $id);
    }

    public function delete(User $actor, int $id): void
    {
        $duty = $this->find($id);
        $people = $this->repository()->people([$id])[$id] ?? [];
        $this->repository()->delete($id);
        $this->notifyPeople($duty, $actor->id, 'deleted', $people);
    }

    /**
     * Wer auf dem Dienst steht (die ganze Auswahl): Neue kommen als eingeteilt dazu, wer fehlt, wird ausgetragen (auch
     * selbst Gemeldete); wer bleibt, behält Herkunft, Absage und Stand.
     *
     * @return array<string, mixed>
     */
    public function setPeople(User $actor, int $id, mixed $userIds): array
    {
        $this->find($id);
        if (!is_array($userIds)) {
            throw ApiError::invalid(I18n::t('Bitte die Personen als Liste angeben.'));
        }
        $wanted = [];
        foreach ($userIds as $v) {
            $uid = Input::integer($v);
            if ($uid === null || $uid <= 0) {
                throw ApiError::invalid(I18n::t('Unbekanntes Mitglied.'));
            }
            $wanted[$uid] = $uid;
        }
        $current = array_column($this->repository()->people([$id])[$id] ?? [], null, 'user_id');
        $new = array_values(array_diff_key($wanted, $current));
        if ($new !== []) {
            $found = $this->app->users->findMany($new);
            foreach ($new as $uid) {
                $user = $found[$uid] ?? null;
                if ($user === null) {
                    throw ApiError::invalid(I18n::t('Unbekanntes Mitglied.'));
                }
                if (!$user->isMember()) {
                    throw ApiError::invalid(I18n::t('Auf einen Arbeitsdienst können nur Mitglieder.'));
                }
            }
        }
        $now = $this->app->time()->nowUtc();
        $this->app->db->transaction(function () use ($id, $wanted, $current, $new, $actor, $now): void {
            foreach (array_diff_key($current, $wanted) as $uid => $_) {
                $this->repository()->removePerson($id, (int) $uid);
            }
            foreach ($new as $uid) {
                $this->repository()->addPerson($id, $uid, self::ASSIGNED, $actor->id, $now);
            }
        });
        $duty = $this->find($id);
        if ($duty['duty_date'] >= $this->today()) {
            $removed = array_keys(array_filter(array_diff_key($current, $wanted), static fn (array $p): bool => $p['cancelled_at'] === null));
            $others = static fn (array $ids): array => array_values(array_filter(array_map('intval', $ids), static fn (int $uid): bool => $uid !== $actor->id));
            $this->notify(fn () => $this->app->pushTriggers()->workDuty($duty, $others($new), 'assigned'));
            $this->notify(fn () => $this->app->pushTriggers()->workDuty($duty, $others($removed), 'removed'));
        }
        return $this->detail($actor, $id);
    }

    /**
     * Stand einer Person nach dem Dienst (oder bei einer Absage): erschienen, entschuldigt, fehlt oder null (offen).
     * „Erschienen“ und „fehlt“ gehen erst ab dem Tag des Dienstes, „entschuldigt“ jederzeit.
     *
     * @return array<string, mixed>
     */
    public function setStatus(User $actor, int $id, mixed $userId, mixed $status): array
    {
        $duty = $this->find($id);
        $uid = Input::integer($userId) ?? 0;
        if ($this->repository()->person($id, $uid) === null) {
            throw ApiError::invalid(I18n::t('Diese Person steht nicht auf dem Dienst.'));
        }
        if ($status !== null && (!is_string($status) || !in_array($status, self::STATUSES, true))) {
            throw ApiError::invalid(I18n::t('Ungültiger Stand.'));
        }
        if (in_array($status, [self::PRESENT, self::ABSENT], true) && $duty['duty_date'] > $this->today()) {
            throw ApiError::invalid(I18n::t('„Erschienen“ und „fehlt“ lassen sich erst ab dem Tag des Dienstes eintragen.'));
        }
        $this->repository()->updatePerson($id, $uid, ['status' => $status]);
        return $this->detail($actor, $id);
    }

    /**
     * Punkte (points) bzw. Strafen (penalties) aus dem Dienst buchen: für alle mit dem Stand „erschienen“ bzw. „fehlt“, die
     * aus diesem Dienst noch keine haben. Grund „Arbeitsdienst: <Titel>“, Datum des Dienstes; Punkte mit dem Punktefaktor
     * wie sonst auch. Die Route prüft manage_points bzw. manage_penalties und den Bereich.
     *
     * @return array<string, mixed> der Dienst danach
     */
    public function book(User $actor, int $id, string $kind): array
    {
        if (!$this->app->features()->enabled(self::FEATURE)) {
            throw new ApiError(403, 'feature_disabled', I18n::t('Dieser Bereich ist ausgeschaltet.'));
        }
        $duty = $this->find($id);
        if (!$actor->can(Capability::ViewWorkDuties)) {
            throw ApiError::forbidden(I18n::t('Dafür fehlt dir die Berechtigung.'));
        }
        $points = $kind === 'points';
        $amount = $points ? $duty['points'] : $duty['penalty_cents'];
        if ($amount === null) {
            throw ApiError::invalid($points ? I18n::t('Am Dienst sind keine Punkte eingetragen.') : I18n::t('Am Dienst ist kein Strafbetrag eingetragen.'));
        }
        $userIds = $this->toBook($duty, $kind);
        if ($userIds === []) {
            throw ApiError::invalid(I18n::t('Hier ist nichts mehr zu buchen.'));
        }
        $reason = I18n::in(I18n::base(), static fn (): string => I18n::t('Arbeitsdienst: {title}', ['title' => $duty['title']]));
        $in = ['user_ids' => $userIds, 'reason' => mb_substr($reason, 0, 255), 'date' => $duty['duty_date']];
        if ($points) {
            $rows = $this->app->scores()->givePoints($in + ['points' => $amount], $actor->id, $id);
            $this->notify(fn () => $this->app->pushTriggers()->pointsAdded($rows));
        } else {
            $rows = $this->app->scores()->givePenalty($in + ['amount_cents' => $amount], $actor->id, $id);
            $this->notify(fn () => $this->app->pushTriggers()->penaltiesAdded($rows));
        }
        return $this->detail($actor, $id);
    }

    /**
     * Wer aus dem Dienst noch Punkte (Stand „erschienen“) bzw. eine Strafe (Stand „fehlt“) bekäme.
     *
     * @param Duty $duty
     * @param array<int, array<int, true>>|null $booked Dienst-ID => Benutzer-ID => schon gebucht (null = aus der Datenbank)
     * @param list<Person>|null $people
     * @return list<int>
     */
    private function toBook(array $duty, string $kind, ?array $booked = null, ?array $people = null): array
    {
        $status = $kind === 'points' ? self::PRESENT : self::ABSENT;
        $booked ??= $this->repository()->booked($kind, [$duty['id']]);
        $people ??= $this->repository()->people([$duty['id']])[$duty['id']] ?? [];
        $out = [];
        foreach ($people as $p) {
            if ($p['status'] === $status && !isset($booked[$duty['id']][$p['user_id']])) {
                $out[] = $p['user_id'];
            }
        }
        return $out;
    }

    /* ---------------------------------------------------------------- */
    /* Mitglieder: melden, austragen, absagen                            */
    /* ---------------------------------------------------------------- */

    /** @return array<string, mixed> */
    public function signup(User $user, int $id): array
    {
        $duty = $this->find($id);
        $this->requireMember($user);
        $this->app->db->transaction(function () use ($duty, $user): void {
            $people = $this->repository()->people([$duty['id']])[$duty['id']] ?? [];
            if (in_array($user->id, array_column($people, 'user_id'), true)) {
                throw ApiError::invalid(I18n::t('Du stehst schon auf diesem Dienst.'));
            }
            if (!$duty['self_signup']) {
                throw ApiError::invalid(I18n::t('Für diesen Dienst kann man sich nicht selbst melden.'));
            }
            if ($this->started($duty)) {
                throw ApiError::invalid(I18n::t('Der Dienst hat schon begonnen.'));
            }
            if ($duty['needed'] !== null && self::active($people) >= $duty['needed']) {
                throw ApiError::invalid(I18n::t('Für diesen Dienst sind keine Plätze mehr frei.'));
            }
            $this->repository()->addPerson($duty['id'], $user->id, self::SIGNUP, $user->id, $this->app->time()->nowUtc());
        });
        return $this->detail($user, $id);
    }

    /** Selbst Gemeldete tragen sich bis WITHDRAW_BEFORE vor Beginn wieder aus. @return array<string, mixed> */
    public function withdraw(User $user, int $id): array
    {
        $duty = $this->find($id);
        $me = $this->repository()->person($id, $user->id) ?? throw ApiError::invalid(I18n::t('Du stehst nicht auf diesem Dienst.'));
        if ($me['source'] !== self::SIGNUP) {
            throw ApiError::invalid(I18n::t('Du bist eingeteilt. Bitte sag mit Grund ab.'));
        }
        if (!$this->canWithdraw($duty)) {
            throw ApiError::invalid(I18n::t('Austragen geht nur bis 24 Stunden vor Beginn. Bitte sag mit Grund ab.'));
        }
        $this->repository()->removePerson($id, $user->id);
        return $this->detail($user, $id);
    }

    /**
     * Absagen mit Grund (vor Beginn): Eingeteilte, und selbst Gemeldete, für die das Austragen schon zu spät ist. Die
     * Person bleibt auf dem Dienst; die Verwaltung entscheidet über „entschuldigt“ oder „fehlt“. Ein neuer Grund ersetzt den alten.
     *
     * @return array<string, mixed>
     */
    public function cancel(User $user, int $id, mixed $note): array
    {
        $duty = $this->find($id);
        $me = $this->repository()->person($id, $user->id) ?? throw ApiError::invalid(I18n::t('Du stehst nicht auf diesem Dienst.'));
        if ($me['source'] === self::SIGNUP && $this->canWithdraw($duty)) {
            throw ApiError::invalid(I18n::t('Du hast dich selbst gemeldet und kannst dich noch austragen.'));
        }
        if ($this->started($duty)) {
            throw ApiError::invalid(I18n::t('Der Dienst hat schon begonnen.'));
        }
        $text = Text::multiline($note ?? '', self::NOTE_MAX + 1);
        if ($text === '') {
            throw ApiError::invalid(I18n::t('Bitte einen Grund angeben.'));
        }
        if (mb_strlen($text) > self::NOTE_MAX) {
            throw ApiError::invalid(I18n::t('Der Grund darf höchstens {max} Zeichen lang sein.', ['max' => self::NOTE_MAX]));
        }
        $this->repository()->updatePerson($id, $user->id, ['cancel_note' => $text, 'cancelled_at' => $this->app->time()->nowUtc()]);
        $managers = array_values(array_map(
            static fn (User $u): int => $u->id,
            array_filter($this->app->users->list(false), static fn (User $u): bool => $u->id !== $user->id && $u->can(Capability::ManageWorkDuties)),
        ));
        $this->notify(fn () => $this->app->pushTriggers()->workDutyCancelled($duty, $user->name, $text, $managers));
        return $this->detail($user, $id);
    }

    /** Absage zurücknehmen (vor Beginn). @return array<string, mixed> */
    public function uncancel(User $user, int $id): array
    {
        $duty = $this->find($id);
        $me = $this->repository()->person($id, $user->id) ?? throw ApiError::invalid(I18n::t('Du stehst nicht auf diesem Dienst.'));
        if ($me['cancelled_at'] === null) {
            return $this->detail($user, $id);
        }
        if ($this->started($duty)) {
            throw ApiError::invalid(I18n::t('Der Dienst hat schon begonnen.'));
        }
        $this->repository()->updatePerson($id, $user->id, ['cancel_note' => null, 'cancelled_at' => null]);
        return $this->detail($user, $id);
    }

    /* ---------------------------------------------------------------- */

    /**
     * Dienste aus Sicht der Person: Namen aller (ohne Abgesagte); mit view_work_duties alle mit Herkunft, Absage und Stand.
     *
     * @param list<Duty> $duties
     * @return list<array<string, mixed>>
     */
    private function format(User $viewer, array $duties): array
    {
        $people = $this->repository()->people(array_column($duties, 'id'));
        $ids = [];
        foreach ($people as $list) {
            array_push($ids, ...array_column($list, 'user_id'));
        }
        $names = (new UserNames($this->app->users))->prime($ids);
        $full = $viewer->can(Capability::ViewWorkDuties);
        $bookedPoints = $full ? $this->repository()->booked('points', array_column($duties, 'id')) : [];
        $bookedPenalties = $full ? $this->repository()->booked('penalties', array_column($duties, 'id')) : [];
        $today = $this->today();
        $out = [];
        foreach ($duties as $d) {
            $list = $people[$d['id']] ?? [];
            $mine = null;
            foreach ($list as $p) {
                if ($p['user_id'] === $viewer->id) {
                    $mine = $p;
                }
            }
            $active = self::active($list);
            $started = $this->started($d);
            $startTs = $this->startTimestamp($d);
            $shown = [];
            foreach ($list as $p) {
                if (!$full && $p['cancelled_at'] !== null && $p['user_id'] !== $viewer->id) {
                    continue;
                }
                $row = [
                    'user_id' => $p['user_id'],
                    'name' => $names->name($p['user_id']) ?? I18n::t('(Konto gelöscht)'),
                    'source' => $p['source'],
                    'mine' => $p['user_id'] === $viewer->id,
                ];
                if ($full) {
                    $row += ['status' => $p['status'], 'cancelled' => $p['cancelled_at'] !== null, 'cancel_note' => $p['cancel_note'], 'cancelled_at' => Time::utcToIso($p['cancelled_at']),
                        'points_booked' => isset($bookedPoints[$d['id']][$p['user_id']]), 'penalty_booked' => isset($bookedPenalties[$d['id']][$p['user_id']])];
                }
                $shown[] = $row;
            }
            usort($shown, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
            $free = $d['needed'] === null ? null : max(0, $d['needed'] - $active);
            $isMember = $viewer->isMember();
            $out[] = [
                'id' => $d['id'],
                'title' => $d['title'],
                'description' => $d['description'],
                'date' => $d['duty_date'],
                'start_time' => $d['start_time'],
                'end_time' => $d['end_time'],
                'location' => $d['location'],
                'needed' => $d['needed'],
                'self_signup' => $d['self_signup'],
                'event_key' => $d['event_key'],
                'event_title' => $d['event_title'],
                'past' => $d['duty_date'] < $today,
                'started' => $started,
                'count' => $active,
                'free' => $free,
                'people' => $shown,
                'mine' => $mine === null ? null : [
                    'source' => $mine['source'],
                    'cancelled' => $mine['cancelled_at'] !== null,
                    'cancel_note' => $mine['cancel_note'],
                ],
                'can_signup' => $isMember && $mine === null && $d['self_signup'] && !$started && ($free === null || $free > 0),
                'can_withdraw' => $mine !== null && $mine['source'] === self::SIGNUP && $this->canWithdraw($d),
                // Absagen mit Grund: wer sich nicht (mehr) selbst austragen kann, solange der Dienst nicht begonnen hat
                'can_cancel' => $mine !== null && !$started && !($mine['source'] === self::SIGNUP && $this->canWithdraw($d)),
                'withdraw_until' => $startTs === null ? null : $this->app->time()->format($startTs - self::WITHDRAW_BEFORE, 'c'),
            ] + ($full ? [
                'cancelled' => count(array_filter($list, static fn (array $p): bool => $p['cancelled_at'] !== null)),
                'open' => count(array_filter($list, static fn (array $p): bool => $p['status'] === null)),
                'points' => $d['points'],
                'penalty_cents' => $d['penalty_cents'],
                // Noch zu buchen (Knöpfe „Punkte buchen“ und „Strafen buchen“); ohne Betrag am Dienst 0
                'to_book' => [
                    'points' => $d['points'] === null ? 0 : count($this->toBook($d, 'points', $bookedPoints, $list)),
                    'penalties' => $d['penalty_cents'] === null ? 0 : count($this->toBook($d, 'penalties', $bookedPenalties, $list)),
                ],
            ] : []);
        }
        return $out;
    }

    /**
     * Felder prüfen; ohne $duty (Anlegen) sind Titel und Datum Pflicht.
     *
     * @param array<string, mixed> $in
     * @param Duty|null $duty
     * @return array<string, mixed>
     */
    private function validate(array $in, ?array $duty): array
    {
        $out = [];
        $has = static fn (string $k): bool => $duty === null || array_key_exists($k, $in);
        if ($has('title')) {
            $title = Text::line($in['title'] ?? '', self::TITLE_MAX + 1);
            if ($title === '') {
                throw ApiError::invalid(I18n::t('Bitte einen Titel angeben.'));
            }
            if (mb_strlen($title) > self::TITLE_MAX) {
                throw ApiError::invalid(I18n::t('Der Titel darf höchstens {max} Zeichen lang sein.', ['max' => self::TITLE_MAX]));
            }
            $out['title'] = $title;
        }
        if ($has('description')) {
            $text = Text::multiline($in['description'] ?? '', self::DESCRIPTION_MAX + 1);
            if (mb_strlen($text) > self::DESCRIPTION_MAX) {
                throw ApiError::invalid(I18n::t('Die Beschreibung darf höchstens {max} Zeichen lang sein.', ['max' => self::DESCRIPTION_MAX]));
            }
            $out['description'] = $text;
        }
        if ($has('date')) {
            if (!Input::isDate($in['date'] ?? null)) {
                throw ApiError::invalid(I18n::t('Bitte ein gültiges Datum angeben.'));
            }
            $out['duty_date'] = (string) $in['date'];
        }
        foreach (['start_time', 'end_time'] as $k) {
            if ($has($k)) {
                $out[$k] = self::validTime($in[$k] ?? null);
            }
        }
        $start = array_key_exists('start_time', $out) ? $out['start_time'] : $duty['start_time'] ?? null;
        $end = array_key_exists('end_time', $out) ? $out['end_time'] : $duty['end_time'] ?? null;
        if ($end !== null && $start === null) {
            throw ApiError::invalid(I18n::t('Bitte zum Ende auch den Beginn angeben.'));
        }
        if ($has('location')) {
            $location = Text::line($in['location'] ?? '', self::LOCATION_MAX + 1);
            if (mb_strlen($location) > self::LOCATION_MAX) {
                throw ApiError::invalid(I18n::t('Der Ort darf höchstens {max} Zeichen lang sein.', ['max' => self::LOCATION_MAX]));
            }
            $out['location'] = $location;
        }
        if ($has('needed')) {
            $raw = $in['needed'] ?? null;
            if ($raw === null || $raw === '') {
                $out['needed'] = null;
            } else {
                $n = Input::integer($raw);
                if ($n === null || $n < 1 || $n > self::NEEDED_MAX) {
                    throw ApiError::invalid(I18n::t('Bitte als benötigte Personen eine Zahl von 1 bis {max} angeben oder das Feld leer lassen.', ['max' => self::NEEDED_MAX]));
                }
                $out['needed'] = $n;
            }
        }
        if ($has('self_signup')) {
            $out['self_signup'] = !array_key_exists('self_signup', $in) || Input::bool($in['self_signup']) ? 1 : 0;
        }
        if ($has('event_key')) {
            $key = is_string($in['event_key'] ?? null) ? trim($in['event_key']) : '';
            if ($key === '') {
                $out['event_key'] = null;
                $out['event_title'] = null;
            } elseif ($duty === null || $key !== $duty['event_key']) {
                $event = $this->calendarEvent($key);
                $out['event_key'] = $key;
                $out['event_title'] = mb_substr((string) $event['title'], 0, 191);
            }
        }
        if ($has('points')) {
            $raw = $in['points'] ?? null;
            if ($raw === null || $raw === '') {
                $out['points'] = null;
            } else {
                $n = Input::integer($raw);
                if ($n === null || $n < 1 || $n > ScoreService::MAX_POINTS) {
                    throw ApiError::invalid(I18n::t('Bitte als Punkte eine ganze Zahl von 1 bis {max} angeben oder das Feld leer lassen.', ['max' => ScoreService::MAX_POINTS]));
                }
                $out['points'] = $n;
            }
        }
        if ($has('penalty_cents')) {
            $raw = $in['penalty_cents'] ?? null;
            if ($raw === null || $raw === '') {
                $out['penalty_cents'] = null;
            } else {
                $n = Input::integer($raw);
                if ($n === null || $n < 1 || $n > ScoreService::MAX_CENTS) {
                    throw ApiError::invalid(I18n::t('Bitte einen Betrag zwischen 0,01 € und 1.000 € angeben.'));
                }
                $out['penalty_cents'] = $n;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function calendarEvent(string $key): array
    {
        if ($this->app->features()->enabled('calendar') && $this->app->calendar()->isConfigured()) {
            foreach ($this->app->calendar()->events() as $e) {
                if ((string) $e['id'] === $key) {
                    return $e;
                }
            }
        }
        throw ApiError::invalid(I18n::t('Diesen Termin gibt es im Kalender nicht (mehr).'));
    }

    private static function validTime(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw) !== 1) {
            throw ApiError::invalid(I18n::t('Bitte eine gültige Uhrzeit angeben (z. B. 09:30).'));
        }
        return $raw;
    }

    /** @return Duty */
    private function find(int $id): array
    {
        return $this->repository()->find($id) ?? throw ApiError::notFound(I18n::t('Diesen Arbeitsdienst gibt es nicht (mehr).'));
    }

    private function requireMember(User $user): void
    {
        if (!$user->isMember()) {
            throw ApiError::invalid(I18n::t('Auf einen Arbeitsdienst können nur Mitglieder.'));
        }
    }

    /** @return list<User> alle mit dem Recht member, nach Namen */
    private function members(): array
    {
        $members = array_values(array_filter($this->app->users->list(false), static fn (User $u): bool => $u->isMember()));
        usort($members, static fn (User $a, User $b): int => strcasecmp($a->name, $b->name));
        return $members;
    }

    /**
     * Für die Erinnerung am Vortag (PushTriggers::sendWorkDutyReminders): die Dienste des Tages mit den Personen, die
     * darauf stehen und nicht abgesagt haben.
     *
     * @return list<array{0: Duty, 1: list<int>}>
     */
    public function dueTomorrow(string $date): array
    {
        $duties = array_values(array_filter($this->repository()->from($date), static fn (array $d): bool => $d['duty_date'] === $date));
        $people = $this->repository()->people(array_column($duties, 'id'));
        $out = [];
        foreach ($duties as $d) {
            $ids = array_column(array_filter($people[$d['id']] ?? [], static fn (array $p): bool => $p['cancelled_at'] === null), 'user_id');
            if ($ids !== []) {
                $out[] = [$d, array_values($ids)];
            }
        }
        return $out;
    }

    /**
     * Nachricht an die Personen eines Dienstes ab heute (ohne Abgesagte und ohne die Person, die es auslöst).
     *
     * @param Duty $duty
     * @param list<Person>|null $people null = aus der Datenbank
     */
    private function notifyPeople(array $duty, int $actorId, string $kind, ?array $people = null): void
    {
        if ($duty['duty_date'] < $this->today()) {
            return;
        }
        $people ??= $this->repository()->people([$duty['id']])[$duty['id']] ?? [];
        $ids = array_values(array_filter(
            array_column(array_filter($people, static fn (array $p): bool => $p['cancelled_at'] === null), 'user_id'),
            static fn (int $uid): bool => $uid !== $actorId,
        ));
        if ($ids !== []) {
            $this->notify(fn () => $this->app->pushTriggers()->workDuty($duty, $ids, $kind));
        }
    }

    /** Benachrichtigen darf nie die Änderung selbst scheitern lassen (wie bei den Listen). */
    private function notify(\Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Benachrichtigung zum Arbeitsdienst nicht verschickt: ' . $e->getMessage());
        }
    }

    /** @param list<Person> $people Wie viele auf dem Dienst stehen, ohne Abgesagte */
    private static function active(array $people): int
    {
        return count(array_filter($people, static fn (array $p): bool => $p['cancelled_at'] === null));
    }

    /** @param Duty $duty */
    private function startTimestamp(array $duty): ?int
    {
        try {
            return (new \DateTimeImmutable($duty['duty_date'] . ' ' . ($duty['start_time'] ?? '00:00'), $this->app->time()->timezone()))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    /** @param Duty $duty */
    private function started(array $duty): bool
    {
        $start = $this->startTimestamp($duty);
        return $start !== null && $this->app->time()->timestamp() >= $start;
    }

    /** @param Duty $duty */
    private function canWithdraw(array $duty): bool
    {
        $start = $this->startTimestamp($duty);
        return $start !== null && $this->app->time()->timestamp() <= $start - self::WITHDRAW_BEFORE;
    }

    private function today(): string
    {
        return $this->app->time()->today()->format('Y-m-d');
    }

    /** @return array{0: string, 1: string|null} Datum und Uhrzeit (HH:MM) in der Zeitzone der Kompanie */
    private function localDateTime(string $value): array
    {
        if ($value === '') {
            return ['', null];
        }
        if (Input::isDate($value)) {
            return [$value, null];
        }
        $ts = strtotime($value);
        return $ts === false ? [substr($value, 0, 10), null] : [$this->app->time()->format($ts, 'Y-m-d'), $this->app->time()->format($ts, 'H:i')];
    }
}
