<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\ListRepository;

/**
 * Listen (Issue #121): gespeicherte Listen zum Drucken und als CSV, z. B. Unterschriften- oder Teilnehmerlisten.
 *
 * - Eine Liste hat einen Titel, optional Untertitel und Datum, eine Ausrichtung für den Druck, Spalten und Zeilen.
 *   Alle mit manage_lists sehen und bearbeiten dieselben Listen.
 * - Spalten: Datenspalten (field) mit Werten aus der App oder leere Spalten (blank) zum Ausfüllen auf Papier, auch als
 *   Kästchen. Die Werte werden beim Lesen ermittelt, nie gespeichert, und nur, soweit die ansehende Person sie in der
 *   App ohnehin sehen darf (available). Adresse, Handynummer und E-Mail nur mit view_personal (wie in der Verwaltung).
 *   Geburtstage als Tag, Monat und (nur mit view_personal) Jahr; die App schreibt sie aus („12. März 1990“).
 * - Zeilen: Mitgliedszeilen (Konto) oder freie Zeilen (freier Name oder leer). Mitgliedszeilen legt nur syncMembers()
 *   an („Mitglieder aktualisieren“); es löscht auch die Zeilen von Konten, die es nicht mehr gibt oder die nicht mehr
 *   zu den Personen der Liste gehören. Wer dazugehört, wählt die Liste (groups): members (Recht member, wie
 *   MemberService::list(false)) und Rollen ohne Mitgliederbereich (außer Gast), z. B. Anwärter. Vorgabe: nur members.
 * - Wird ein Konto gelöscht, bleibt seine Zeile ohne Verknüpfung stehen (UserData::purge), bis die Liste aktualisiert wird.
 *
 * Listen zum Ausfüllen (Issue #572):
 * - Leere Spalten können Eingabespalten sein (input): Text (eine Zeile), Haken, Zahl oder Auswahl aus eigenen Möglichkeiten
 *   (choices). Ohne input bleiben sie wie bisher zum Ausfüllen auf Papier. Die Werte stehen je Zelle in list_values, mit
 *   den festen Kennungen (uid) von Zeile und Spalte; sie bleiben, wenn die Liste umsortiert oder anders gespeichert wird,
 *   und verschwinden mit ihrer Zeile oder Spalte (oder wenn sie nicht mehr zur Art der Spalte passen, prune()).
 * - Freigegeben (shared) können die Personen der Liste (groups) sie unter Intern → Listen ausfüllen: jede Person ihre
 *   eigene Mitgliedszeile, oder, ohne eigene Zeile, eine leere freie Zeile, die sie damit übernimmt (owner_id). Wer eine
 *   übernommene Zeile wieder ganz leert, gibt sie frei. Je Person höchstens eine Zeile. „Leer“: keine Eingabespalte
 *   ausgefüllt. Die Zeilen anderer ändert nur, wer edit_list_rows hat.
 * - Sichtbarkeit (visibility): all = alle sehen die ganze Liste; own = nur die eigene Zeile und die freien Zeilen, die
 *   man übernehmen kann (wer Listen sieht, view_lists, sieht immer alles). Datenspalten wie oben nur nach den Rechten.
 * - Ausfüllschluss (fill_until, optional): danach ändern nur noch die mit manage_lists. 24 Stunden vorher geht einmal
 *   eine Erinnerung an alle, bei denen die Liste noch offen ist (Aufgabe list_reminders, Art lists). Beim ersten
 *   Freigeben (shared_at) bekommen dieselben Personen eine Nachricht.
 *
 * @phpstan-import-type ListRow from ListRepository
 * @phpstan-import-type Column from ListRepository
 * @phpstan-import-type Row from ListRepository
 */
final class ListService
{
    public const TITLE_MAX = 120;
    public const SUBTITLE_MAX = 200;
    public const LABEL_MAX = 60;
    public const NAME_MAX = 100;
    public const COLUMNS_MAX = 20;
    public const ROWS_MAX = 500;
    public const KIND_FIELD = 'field';
    public const KIND_BLANK = 'blank';
    public const ROW_MEMBER = 'member';
    public const ROW_FREE = 'free';
    /** Datenspalten in der Reihenfolge der Auswahl. nr zählt die Zeilen (macht die App). */
    public const FIELDS = ['nr', 'name', 'first_name', 'last_name', 'role', 'rank', 'titles', 'birthday', 'address', 'street', 'postal_code', 'city', 'country', 'phone', 'email', 'points', 'penalties'];
    /** Persönliche Angaben (Recht view_personal): die ganze Adresse, ihre Teile einzeln (für Serienbriefe aus der CSV), Handynummer, E-Mail */
    public const PERSONAL_FIELDS = ['address', 'street', 'postal_code', 'city', 'country', 'phone', 'email'];
    /** auto: so breit wie der längste Inhalt (misst die App) */
    public const WIDTHS = ['narrow', 'normal', 'wide', 'auto'];
    /** Personen der Liste: alle mit Mitgliederbereich; die anderen Gruppen sind Schlüssel von Rollen (groupOptions). */
    public const GROUP_MEMBERS = 'members';
    public const GROUPS_MAX = 20;
    public const ORIENTATIONS = ['portrait', 'landscape'];
    /** Arten der Eingabespalten (Issue #572); leer = auf Papier ausfüllen */
    public const INPUTS = ['text', 'check', 'number', 'choice'];
    public const CHOICES_MAX = 20;
    public const CHOICE_MAX = 60;
    public const TEXT_MAX = 200;
    /** all: alle sehen die ganze Liste; own: nur die eigene Zeile (und freie zum Übernehmen) */
    public const VISIBILITIES = ['all', 'own'];
    public const REMIND_TASK = 'list_reminders';
    public const REMIND_INTERVAL = 900;
    /** Erinnerung so viele Sekunden vor dem Ausfüllschluss */
    public const REMIND_BEFORE = 86400;

    private ?ListRepository $repo = null;

    public function __construct(private readonly App $app)
    {
    }

    public function repository(): ListRepository
    {
        return $this->repo ??= new ListRepository($this->app->db);
    }

    /** @return list<array<string, mixed>> zuletzt geänderte zuerst */
    public function overview(): array
    {
        $lists = $this->repository()->all();
        $counts = $this->repository()->rowCounts();
        $names = (new UserNames($this->app->users))->prime(array_column($lists, 'updated_by'));
        return array_map(static fn (array $l): array => [
            'id' => $l['id'],
            'title' => $l['title'],
            'subtitle' => $l['subtitle'] === '' ? null : $l['subtitle'],
            'date' => $l['list_date'],
            'rows' => $counts[$l['id']] ?? 0,
            'shared' => $l['shared'],
            'updated_by_name' => $names->name($l['updated_by']),
            'updated_at' => Time::utcToIso($l['updated_at']),
        ], $lists);
    }

    /**
     * Liste mit Spalten, Zeilen, den Werten der Datenspalten (soweit $viewer sie sehen darf) und den eingetragenen Werten
     * (cells, Issue #572).
     *
     * @return array<string, mixed>
     */
    public function detail(User $viewer, int $id): array
    {
        $list = $this->find($id);
        $repo = $this->repository();
        $columns = $repo->columns($id);
        $rows = $repo->rows($id);
        $cells = $repo->values($id);
        $available = $this->availableFields($viewer);
        $users = $this->rowUsers($rows);
        $values = $this->values($this->wantedFields($columns, $available), $users, $viewer->can(Capability::ViewPersonal));
        $names = (new UserNames($this->app->users))->prime([$list['created_by'], $list['updated_by'], ...array_filter(array_column($rows, 'owner_id'))]);
        $options = $this->groupOptions();

        return [
            'id' => $list['id'],
            'title' => $list['title'],
            'subtitle' => $list['subtitle'] === '' ? null : $list['subtitle'],
            'date' => $list['list_date'],
            'orientation' => $list['orientation'],
            'groups' => self::groups($list['people'], $options),
            'group_options' => array_map(static fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys($options), $options),
            'shared' => $list['shared'],
            'visibility' => $list['visibility'],
            'fill_until' => Time::utcToIso($list['fill_until']),
            'closed' => $this->closed($list),
            'created_by_name' => $names->name($list['created_by']),
            'created_at' => Time::utcToIso($list['created_at']),
            'updated_by_name' => $names->name($list['updated_by']),
            'updated_at' => Time::utcToIso($list['updated_at']),
            'columns' => array_map(static fn (array $c): array => self::columnOut($c, $available), $columns),
            'rows' => array_map(static fn (array $r): array => self::rowOut($r, $users, $values, $cells, $names), $rows),
            'fields' => array_map(static fn (string $f): array => ['key' => $f, 'available' => $available[$f]], self::FIELDS),
        ];
    }

    /**
     * @param Column $c
     * @param array<string, bool> $available
     * @return array<string, mixed>
     */
    private static function columnOut(array $c, array $available): array
    {
        return [
            'key' => $c['uid'], 'kind' => $c['kind'], 'field' => $c['field'], 'label' => $c['label'], 'width' => $c['width'],
            'checkbox' => $c['checkbox'], 'input' => $c['input'], 'choices' => $c['choices'],
            'available' => $c['kind'] === self::KIND_BLANK || ($available[(string) $c['field']] ?? false),
        ];
    }

    /**
     * @param Row $r
     * @param array<int, User> $users
     * @param array<int, array<string, mixed>> $values
     * @param array<string, array<string, string>> $cells
     * @return array<string, mixed>
     */
    private static function rowOut(array $r, array $users, array $values, array $cells, UserNames $names): array
    {
        $common = ['key' => $r['uid'], 'cells' => (object) ($cells[$r['uid']] ?? [])];
        if ($r['kind'] === self::ROW_FREE) {
            return ['kind' => self::ROW_FREE, 'name' => $r['name'], 'owner_id' => $r['owner_id'], 'owner_name' => $r['owner_id'] !== null ? $names->name($r['owner_id']) : null] + $common;
        }
        $user = $r['user_id'] !== null ? ($users[$r['user_id']] ?? null) : null;
        // Konto gelöscht: Die Zeile bleibt bis „Mitglieder aktualisieren“ ohne Namen stehen.
        return ($user === null
            ? ['kind' => self::ROW_MEMBER, 'user_id' => null, 'name' => '', 'deleted' => true, 'values' => (object) []]
            : [
                'kind' => self::ROW_MEMBER, 'user_id' => $user->id, 'name' => $user->name,
                // zum Sortieren nach Namen in der App
                'first_name' => $user->firstName, 'last_name' => $user->lastName,
                'deleted' => false, 'values' => (object) ($values[$user->id] ?? []),
            ]) + $common;
    }

    /**
     * @param list<Column> $columns
     * @param array<string, bool> $available
     * @return list<string>
     */
    private function wantedFields(array $columns, array $available): array
    {
        $wanted = [];
        foreach ($columns as $c) {
            if ($c['kind'] === self::KIND_FIELD && $c['field'] !== null && ($available[$c['field']] ?? false)) {
                $wanted[$c['field']] = true;
            }
        }
        return array_keys($wanted);
    }

    /**
     * @param list<Row> $rows
     * @return array<int, User>
     */
    private function rowUsers(array $rows): array
    {
        $userIds = array_values(array_unique(array_filter(array_column($rows, 'user_id'), static fn (?int $id): bool => $id !== null)));
        return $userIds === [] ? [] : $this->app->users->findMany($userIds);
    }

    /**
     * Neue Liste. Ohne Spalten wie die Tabellen der Kompanie: Name (Nachname), Vorname und eine breite leere Spalte
     * „Unterschrift“ (Überschriften in der Sprache der Person, die die Liste anlegt); ohne Zeilen leer.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public function create(User $actor, array $in): array
    {
        $in += [
            'columns' => [
                ['kind' => self::KIND_FIELD, 'field' => 'last_name', 'label' => I18n::t('Name')],
                ['kind' => self::KIND_FIELD, 'field' => 'first_name'],
                ['kind' => self::KIND_BLANK, 'label' => I18n::t('Unterschrift'), 'width' => 'wide'],
            ],
            'rows' => [],
            'groups' => [self::GROUP_MEMBERS],
        ];
        $data = $this->validate($in, null, [], []);
        $now = $this->app->time()->nowUtc();
        $list = $data['list'] + self::shareFields($data['list'], null, $now);
        $id = $this->app->db->transaction(function () use ($list, $data, $actor, $now): int {
            $repo = $this->repository();
            $id = $repo->insert(self::dbList($list) + ['created_by' => $actor->id, 'created_at' => $now, 'updated_by' => $actor->id, 'updated_at' => $now]);
            $repo->replaceColumns($id, $data['columns']);
            $repo->replaceRows($id, $data['rows']);
            return $id;
        });
        if (isset($list['shared_at'])) {
            $this->notifyShared($id, $actor->id);
        }
        return $this->detail($actor, $id);
    }

    /**
     * Liste ganz ersetzen: Titel, Untertitel, Datum, Ausrichtung, Spalten, Zeilen und das Ausfüllen (shared, visibility,
     * fill_until; fehlt eines, bleibt es). Mit updated_at (Stand, den die App geladen hat) nur, wenn niemand die Liste
     * inzwischen geändert hat; sonst 409 conflict, statt dessen Änderungen zu überschreiben. updated_at hat Sekunden: Zwei
     * Änderungen in derselben Sekunde unterscheidet das nicht. Eingetragene Werte ändern updated_at nicht.
     *
     * Spalten und Zeilen behalten ihre Kennung (key); ohne key bleiben Mitgliedszeilen über ihr Konto erhalten und, wenn
     * gar kein key kommt (ältere App), Spalten und freie Zeilen über ihre Reihenfolge. Werte entfernter Zeilen und Spalten
     * und solche, die nicht mehr zur Art der Spalte passen, werden gelöscht.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public function save(User $actor, int $id, array $in): array
    {
        $list = $this->find($id);
        $loaded = $in['updated_at'] ?? null;
        if (is_string($loaded) && $loaded !== Time::utcToIso($list['updated_at'])) {
            $by = (new UserNames($this->app->users))->name($list['updated_by']) ?? I18n::t('Jemand');
            throw new ApiError(409, 'conflict', I18n::t('{name} hat die Liste inzwischen geändert. Bitte die Liste neu laden und deine Änderungen noch einmal eintragen.', ['name' => $by]));
        }
        $repo = $this->repository();
        $data = $this->validate($in, $list, $repo->columns($id), $repo->rows($id));
        $now = $this->app->time()->nowUtc();
        $fields = $data['list'] + self::shareFields($data['list'], $list, $now);
        $this->app->db->transaction(function () use ($repo, $id, $data, $fields, $actor, $now): void {
            $repo->update($id, self::dbList($fields) + ['updated_by' => $actor->id, 'updated_at' => $now]);
            $repo->replaceColumns($id, $data['columns']);
            $repo->replaceRows($id, $data['rows']);
            $this->prune($id, $data['columns'], $data['rows']);
        });
        if (isset($fields['shared_at'])) {
            $this->notifyShared($id, $actor->id);
        }
        return $this->detail($actor, $id);
    }

    /**
     * Felder, die sich aus dem Freigeben ergeben: shared_at beim ersten Freigeben (dann gehen die Nachrichten raus),
     * reminded_at zurück, wenn sich der Ausfüllschluss ändert. Liegt er beim ersten Freigeben schon weniger als 24 Stunden
     * entfernt, gilt die Erinnerung als verschickt (die Nachricht zum Freigeben nennt ihn).
     *
     * @param array{shared: bool, fill_until: string|null} $new
     * @param ListRow|null $old
     * @return array<string, string|null>
     */
    private static function shareFields(array $new, ?array $old, string $now): array
    {
        $out = [];
        $firstShare = $new['shared'] && ($old === null || $old['shared_at'] === null);
        if ($firstShare) {
            $out['shared_at'] = $now;
        }
        if ($old !== null && $new['fill_until'] !== $old['fill_until']) {
            $out['reminded_at'] = null;
        }
        if ($firstShare && $new['fill_until'] !== null && strtotime($new['fill_until'] . ' UTC') - strtotime($now . ' UTC') <= self::REMIND_BEFORE) {
            $out['reminded_at'] = $now;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed> für die Datenbank (shared als 0/1)
     */
    private static function dbList(array $fields): array
    {
        if (array_key_exists('shared', $fields)) {
            $fields['shared'] = $fields['shared'] ? 1 : 0;
        }
        return $fields;
    }

    /** Kopie mit allen Spalten und Zeilen, Titel mit „(Kopie)“ in der Sprache der Person. @return array<string, mixed> */
    public function copy(User $actor, int $id): array
    {
        $list = $this->find($id);
        $repo = $this->repository();
        $now = $this->app->time()->nowUtc();
        $suffix = ' ' . I18n::t('(Kopie)');
        $title = mb_substr($list['title'], 0, self::TITLE_MAX - mb_strlen($suffix)) . $suffix;
        $newId = $this->app->db->transaction(function () use ($repo, $list, $id, $title, $actor, $now): int {
            $newId = $repo->insert([
                'title' => $title,
                'subtitle' => $list['subtitle'],
                'list_date' => $list['list_date'],
                'orientation' => $list['orientation'],
                'people' => $list['people'],
                'created_by' => $actor->id, 'created_at' => $now, 'updated_by' => $actor->id, 'updated_at' => $now,
            ]);
            // Ohne eingetragene Werte, Übernahmen und Freigabe: Die Kopie ist eine neue, leere Liste.
            $repo->replaceColumns($newId, $repo->columns($id));
            $repo->replaceRows($newId, array_map(static fn (array $r): array => ['owner_id' => null] + $r, $repo->rows($id)));
            return $newId;
        });
        return $this->detail($actor, $newId);
    }

    public function delete(int $id): void
    {
        $this->find($id);
        $this->repository()->delete($id);
    }

    /**
     * „Mitglieder aktualisieren“: Zeilen für alle Personen der Liste (groups) ohne Zeile anlegen und die Zeilen von Konten
     * löschen, die es nicht mehr gibt oder die nicht mehr dazugehören. Freie Zeilen bleiben. Neue Zeilen werden nach Nachname zwischen
     * die vorhandenen Mitgliedszeilen eingeordnet; gibt es keine, kommen sie an den Anfang. Ohne $apply nur die Übersicht.
     *
     * @return array{added: list<array{user_id: int, name: string}>, removed: list<array{user_id: int|null, name: string|null}>, applied: bool, list: array<string, mixed>|null}
     */
    public function syncMembers(User $actor, int $id, bool $apply): array
    {
        $list = $this->find($id);
        $repo = $this->repository();
        $rows = $repo->rows($id);
        $groups = self::groups($list['people'], $this->groupOptions());
        $members = [];
        foreach ($this->app->users->list(false) as $u) {
            if (self::inGroups($u, $groups)) {
                $members[$u->id] = $u;
            }
        }
        $inList = [];
        foreach ($rows as $r) {
            if ($r['kind'] === self::ROW_MEMBER && $r['user_id'] !== null) {
                $inList[$r['user_id']] = true;
            }
        }
        $others = array_diff_key($inList, $members);
        $known = $members + ($others === [] ? [] : $this->app->users->findMany(array_keys($others)));

        $removed = [];
        $kept = [];
        foreach ($rows as $r) {
            if ($r['kind'] === self::ROW_MEMBER && ($r['user_id'] === null || !isset($members[$r['user_id']]))) {
                $removed[] = ['user_id' => $r['user_id'], 'name' => $r['user_id'] !== null ? ($known[$r['user_id']] ?? null)?->name : null];
                continue;
            }
            $kept[] = $r;
        }
        $new = array_values(array_diff_key($members, $inList));
        usort($new, self::compareNames(...));
        $added = array_map(static fn (User $u): array => ['user_id' => $u->id, 'name' => $u->name], $new);

        if (!$apply || ($added === [] && $removed === [])) {
            return ['added' => $added, 'removed' => $removed, 'applied' => false, 'list' => null];
        }
        if (count($kept) + count($new) > self::ROWS_MAX) {
            throw ApiError::invalid(I18n::t('Die Liste hätte dann mehr als {max} Zeilen.', ['max' => self::ROWS_MAX]));
        }
        $kept = self::mergeSorted($kept, $new, $members);
        $now = $this->app->time()->nowUtc();
        $this->app->db->transaction(function () use ($repo, $id, $kept, $actor, $now): void {
            $repo->replaceRows($id, $kept);
            $repo->update($id, ['updated_by' => $actor->id, 'updated_at' => $now]);
            $this->prune($id, $repo->columns($id), $kept);
        });
        return ['added' => $added, 'removed' => $removed, 'applied' => true, 'list' => $this->detail($actor, $id)];
    }

    /**
     * Welche Datenspalten $viewer sehen darf: nur, was die App ihm ohnehin zeigt.
     *
     * @return array<string, bool>
     */
    public function availableFields(User $viewer): array
    {
        $f = $this->app->features();
        $directory = $f->enabled('directory');
        return [
            'nr' => true,
            'name' => true,
            'first_name' => true,
            'last_name' => true,
            // Rollen stehen nur in der Mitgliederliste der Verwaltung.
            'role' => (bool) array_filter(Capability::memberList(), static fn (Capability $c): bool => $viewer->can($c)),
            // Dienstgrad und Titel: in der Mitgliederliste für alle oder für die, die sie pflegen.
            'rank' => $f->enabled('ranks') && ($directory || $viewer->can(Capability::ViewPromotions)),
            'titles' => $f->enabled('titles') && ($directory || $viewer->can(Capability::ViewTitles)),
            // Geburtstage sehen nur Mitglieder, und nur die, die die Person freigegeben hat (Issue #1).
            'birthday' => $f->enabled('birthdays') && BirthdayService::canSee($viewer),
            // Persönliche Angaben anderer nur mit view_personal (wie auf der Seite der Person in der Verwaltung).
            ...array_fill_keys(self::PERSONAL_FIELDS, $viewer->can(Capability::ViewPersonal)),
            'points' => $f->enabled('points') && $viewer->can(Capability::ViewPoints),
            'penalties' => $f->enabled('penalties') && $viewer->can(Capability::ViewPenalties),
        ];
    }

    /**
     * Werte der Datenspalten je Konto, mit einer festen Zahl von Abfragen.
     *
     * @param list<string> $fields
     * @param array<int, User> $users
     * @param bool $withYear Geburtsjahr dazu (ganzes Geburtsdatum nur mit view_personal)
     * @return array<int, array<string, mixed>>
     */
    private function values(array $fields, array $users, bool $withYear): array
    {
        if ($users === []) {
            return [];
        }
        $want = array_fill_keys($fields, true);
        $ranks = isset($want['rank']) ? $this->app->ranks()->titles() : [];
        $titles = isset($want['titles']) ? $this->app->titles()->byUser() : [];
        $totals = isset($want['points']) || isset($want['penalties']) ? $this->app->scores()->totalsByUser() : [];
        $contacts = array_intersect_key($want, array_flip(['address', 'street', 'postal_code', 'city', 'country', 'phone'])) !== []
            ? $this->app->memberContacts()->all() : [];
        $emails = isset($want['email']) ? $this->app->users->emails(array_keys($users)) : [];
        $birthdays = [];
        if (isset($want['birthday'])) {
            foreach ($this->app->birthdays()->repository()->visible() as $b) {
                $birthdays[$b['user_id']] = ['day' => $b['day'], 'month' => $b['month'], 'year' => $withYear ? $b['year'] : null];
            }
        }
        $out = [];
        foreach ($users as $id => $u) {
            $address = $contacts[$id]['address'] ?? null;
            $v = [];
            foreach ($fields as $field) {
                $v[$field] = match ($field) {
                    'name' => $u->name,
                    'first_name' => $u->firstName,
                    'last_name' => $u->lastName,
                    // Grundrolle, dahinter die Zusatzrollen (Issue #66), wie roleLabels in der App
                    'role' => implode(', ', array_map($this->app->roles()->label(...), [$u->role, ...$this->app->roles()->extraRolesOf($u)])),
                    'rank' => $ranks[$id] ?? null,
                    'titles' => array_map(static fn (array $t): string => $t['title'], $titles[$id] ?? []),
                    // Geburtstage nur von Mitgliedern (BirthdayService::list)
                    'birthday' => BirthdayService::isMember($u) ? ($birthdays[$id] ?? null) : null,
                    'address' => $address !== null ? Address::oneLine($address) : null,
                    'street' => $address !== null ? Address::streetLine($address) : null,
                    'postal_code' => $address['postal_code'] ?? null,
                    'city' => $address['city'] ?? null,
                    'country' => $address !== null ? Address::countryName($address) : null,
                    'phone' => ($contacts[$id]['phone'] ?? '') !== '' ? $contacts[$id]['phone'] : null,
                    'email' => ($emails[$id] ?? '') !== '' ? $emails[$id] : null,
                    'points' => $totals[$id]['points'] ?? 0,
                    'penalties' => $totals[$id]['open_cents'] ?? 0,
                    default => null,
                };
            }
            unset($v['nr']);
            $out[$id] = $v;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $in
     * @param ListRow|null $list die Liste vor dem Speichern (null beim Anlegen)
     * @param list<Column> $currentColumns
     * @param list<Row> $currentRows
     * @return array{list: array{title: string, subtitle: string, list_date: string|null, orientation: string, people: string, shared: bool, visibility: string, fill_until: string|null}, columns: list<Column>, rows: list<Row>}
     */
    private function validate(array $in, ?array $list, array $currentColumns, array $currentRows): array
    {
        $groups = $this->validGroups($in['groups'] ?? [self::GROUP_MEMBERS]);
        $title = Text::line($in['title'] ?? '', self::TITLE_MAX);
        if ($title === '') {
            throw ApiError::invalid(I18n::t('Bitte einen Titel angeben.'));
        }
        $date = $in['date'] ?? null;
        if ($date === '') {
            $date = null;
        }
        if ($date !== null && !Input::isDate($date)) {
            throw ApiError::invalid(I18n::t('Ungültiges Datum.'));
        }
        $orientation = $in['orientation'] ?? 'portrait';
        if (!in_array($orientation, self::ORIENTATIONS, true)) {
            throw ApiError::invalid(I18n::t('Ausrichtung: Hochformat (portrait) oder Querformat (landscape).'));
        }
        $shared = array_key_exists('shared', $in) ? Input::bool($in['shared']) : ($list['shared'] ?? false);
        $visibility = $in['visibility'] ?? ($list['visibility'] ?? 'all');
        if (!is_string($visibility) || !in_array($visibility, self::VISIBILITIES, true)) {
            throw ApiError::invalid(I18n::t('Sichtbarkeit: all (alle sehen die ganze Liste) oder own (nur die eigene Zeile).'));
        }
        $until = $list['fill_until'] ?? null;
        if (array_key_exists('fill_until', $in)) {
            $until = $in['fill_until'] === null || $in['fill_until'] === '' ? null : $this->app->time()->parseToUtc($in['fill_until']);
            if ($until === null && $in['fill_until'] !== null && $in['fill_until'] !== '') {
                throw ApiError::invalid(I18n::t('Ungültiger Ausfüllschluss.'));
            }
        }
        $columns = self::validColumns($in['columns'] ?? null, $currentColumns);
        if ($shared && !array_filter($columns, static fn (array $c): bool => $c['input'] !== '')) {
            throw ApiError::invalid(I18n::t('Zum Ausfüllen braucht die Liste mindestens eine Spalte zum Eintragen in der App.'));
        }
        return [
            'list' => [
                'title' => $title, 'subtitle' => Text::line($in['subtitle'] ?? '', self::SUBTITLE_MAX), 'list_date' => $date, 'orientation' => $orientation,
                'people' => implode(',', $groups), 'shared' => $shared, 'visibility' => $visibility, 'fill_until' => $until,
            ],
            'columns' => $columns,
            'rows' => $this->validRows($in['rows'] ?? null, $currentRows, $groups),
        ];
    }

    /**
     * @param list<Column> $current Spalten vor dem Speichern (ihre Kennung und Art bleiben, s. save())
     * @return list<Column>
     */
    private static function validColumns(mixed $raw, array $current): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw ApiError::invalid(I18n::t('Bitte mindestens eine Spalte angeben.'));
        }
        if (count($raw) > self::COLUMNS_MAX) {
            throw ApiError::invalid(I18n::t('Höchstens {max} Spalten.', ['max' => self::COLUMNS_MAX]));
        }
        $byKey = array_column($current, null, 'uid');
        $keyed = (bool) array_filter($raw, static fn (mixed $c): bool => is_array($c) && is_string($c['key'] ?? null) && $c['key'] !== '');
        $used = [];
        $out = [];
        foreach ($raw as $i => $c) {
            if (!is_array($c)) {
                throw ApiError::invalid(I18n::t('Ungültige Spalte.'));
            }
            $kind = $c['kind'] ?? null;
            if ($kind !== self::KIND_FIELD && $kind !== self::KIND_BLANK) {
                throw ApiError::invalid(I18n::t('Spalte: Art field (Wert aus der App) oder blank (leer).'));
            }
            $field = null;
            if ($kind === self::KIND_FIELD) {
                $field = $c['field'] ?? null;
                if (!is_string($field) || !in_array($field, self::FIELDS, true)) {
                    throw ApiError::invalid(I18n::t('Unbekannte Datenspalte: {field}.', ['field' => is_scalar($field) ? (string) $field : '?']));
                }
            }
            $width = $c['width'] ?? 'normal';
            if (!in_array($width, self::WIDTHS, true)) {
                throw ApiError::invalid(I18n::t('Breite einer Spalte: narrow, normal, wide oder auto.'));
            }
            // Dieselbe Spalte wie vorher: über ihre Kennung, ohne Kennungen (ältere App) über die Reihenfolge
            $key = $c['key'] ?? null;
            $prev = $keyed ? (is_string($key) ? ($byKey[$key] ?? null) : null) : ($current[$i] ?? null);
            if ($prev !== null && isset($used[$prev['uid']])) {
                $prev = null;
            }
            $uid = $prev['uid'] ?? self::newUid('c');
            $used[$uid] = true;
            $input = '';
            $choices = [];
            if ($kind === self::KIND_BLANK) {
                $input = array_key_exists('input', $c) ? $c['input'] : ($prev['input'] ?? '');
                if ($input === null) {
                    $input = '';
                }
                if (!is_string($input) || ($input !== '' && !in_array($input, self::INPUTS, true))) {
                    throw ApiError::invalid(I18n::t('Art einer Spalte zum Eintragen: text, check, number oder choice.'));
                }
                if ($input === 'choice') {
                    $choices = self::validChoices(array_key_exists('choices', $c) ? $c['choices'] : ($prev['choices'] ?? []));
                }
            }
            $out[] = [
                'uid' => $uid,
                'kind' => $kind,
                'field' => $field,
                'label' => Text::line($c['label'] ?? '', self::LABEL_MAX),
                'width' => $width,
                // Kästchen zum Abhaken auf Papier nur in leeren Spalten ohne Eingabe in der App
                'checkbox' => $kind === self::KIND_BLANK && $input === '' && Input::bool($c['checkbox'] ?? false),
                'input' => $input,
                'choices' => $choices,
            ];
        }
        return $out;
    }

    /** @return list<string> Möglichkeiten einer Auswahlspalte: ohne leere und doppelte, mindestens eine */
    private static function validChoices(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw ApiError::invalid(I18n::t('Bitte die Möglichkeiten der Auswahl angeben.'));
        }
        $out = [];
        foreach ($raw as $choice) {
            $choice = Text::line(is_scalar($choice) ? (string) $choice : '', self::CHOICE_MAX);
            if ($choice !== '' && !in_array($choice, $out, true)) {
                $out[] = $choice;
            }
        }
        if ($out === []) {
            throw ApiError::invalid(I18n::t('Eine Auswahl braucht mindestens eine Möglichkeit.'));
        }
        if (count($out) > self::CHOICES_MAX) {
            throw ApiError::invalid(I18n::t('Höchstens {max} Möglichkeiten in einer Auswahl.', ['max' => self::CHOICES_MAX]));
        }
        return $out;
    }

    /**
     * Mitgliedszeilen: nur Konten, die schon in der Liste stehen (z. B. beim Umsortieren), oder Personen der Liste
     * ($groups); jedes Konto höchstens einmal. user_id null steht für ein gelöschtes Konto. Jede Zeile behält ihre Kennung
     * und, wenn frei, wem sie gehört (s. save()); neue Zeilen bekommen eine neue Kennung.
     *
     * @param list<Row> $current
     * @param list<string> $groups
     * @return list<Row>
     */
    private function validRows(mixed $raw, array $current, array $groups): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw ApiError::invalid(I18n::t('Ungültige Zeilen.'));
        }
        if (count($raw) > self::ROWS_MAX) {
            throw ApiError::invalid(I18n::t('Höchstens {max} Zeilen.', ['max' => self::ROWS_MAX]));
        }
        $existing = array_fill_keys(array_filter(array_column($current, 'user_id'), static fn (?int $id): bool => $id !== null), true);
        $ids = [];
        foreach ($raw as $r) {
            if (is_array($r) && ($r['kind'] ?? null) === self::ROW_MEMBER && ($r['user_id'] ?? null) !== null) {
                $id = Input::integer($r['user_id']);
                if ($id === null || $id <= 0) {
                    throw ApiError::invalid(I18n::t('Ungültiges Konto in einer Zeile.'));
                }
                if (isset($ids[$id])) {
                    throw ApiError::invalid(I18n::t('Ein Mitglied steht doppelt in der Liste.'));
                }
                $ids[$id] = $id;
            }
        }
        $new = array_values(array_diff_key($ids, $existing));
        if ($new !== []) {
            $found = $this->app->users->findMany($new);
            foreach ($new as $id) {
                if (!isset($found[$id]) || !self::inGroups($found[$id], $groups)) {
                    throw ApiError::invalid(I18n::t('Mitglieder kommen über „Mitglieder aktualisieren“ in die Liste.'));
                }
            }
        }
        $byKey = array_column($current, null, 'uid');
        $byUser = [];
        $free = [];
        foreach ($current as $r) {
            if ($r['kind'] === self::ROW_MEMBER && $r['user_id'] !== null) {
                $byUser[$r['user_id']] = $r;
            } elseif ($r['kind'] === self::ROW_FREE) {
                $free[] = $r;
            }
        }
        $keyed = (bool) array_filter($raw, static fn (mixed $r): bool => is_array($r) && is_string($r['key'] ?? null) && $r['key'] !== '');
        $used = [];
        $out = [];
        foreach ($raw as $r) {
            $kind = is_array($r) ? ($r['kind'] ?? null) : null;
            $key = is_array($r) && is_string($r['key'] ?? null) ? $r['key'] : null;
            $prev = $key !== null ? ($byKey[$key] ?? null) : null;
            if ($kind === self::ROW_MEMBER) {
                $id = ($r['user_id'] ?? null) === null ? null : Input::integer($r['user_id']);
                if ($prev === null || $prev['kind'] !== self::ROW_MEMBER || $prev['user_id'] !== $id) {
                    $prev = $id !== null ? ($byUser[$id] ?? null) : null;
                }
                $row = ['kind' => self::ROW_MEMBER, 'user_id' => $id, 'name' => ''];
            } elseif ($kind === self::ROW_FREE) {
                if ($prev !== null && $prev['kind'] !== self::ROW_FREE) {
                    $prev = null;
                }
                if (!$keyed) {
                    // Ältere App ohne Kennungen: freie Zeilen in ihrer Reihenfolge
                    $prev = array_shift($free);
                }
                $row = ['kind' => self::ROW_FREE, 'user_id' => null, 'name' => Text::line($r['name'] ?? '', self::NAME_MAX)];
            } else {
                throw ApiError::invalid(I18n::t('Zeile: Art member (Mitglied) oder free (frei).'));
            }
            if ($prev !== null && isset($used[$prev['uid']])) {
                $prev = null;
            }
            $uid = $prev['uid'] ?? self::newUid('r');
            $used[$uid] = true;
            $out[] = ['uid' => $uid] + $row + ['owner_id' => $kind === self::ROW_FREE ? ($prev['owner_id'] ?? null) : null];
        }
        return $out;
    }

    /** Neue Kennung einer Spalte (c) oder Zeile (r), zufällig, damit sie auch nach dem Löschen anderer eindeutig bleibt. */
    private static function newUid(string $prefix): string
    {
        return $prefix . bin2hex(random_bytes(6));
    }

    /**
     * Neue Mitgliedszeilen (nach Namen sortiert) einordnen, in einem Durchgang: jede vor die erste vorhandene
     * Mitgliedszeile, die nach Namen später kommt, sonst hinter die letzte; ohne Mitgliedszeilen an den Anfang.
     *
     * @param list<Row> $rows
     * @param list<User> $new
     * @param array<int, User> $members
     * @return list<Row>
     */
    private static function mergeSorted(array $rows, array $new, array $members): array
    {
        $row = static fn (User $u): array => ['uid' => self::newUid('r'), 'kind' => self::ROW_MEMBER, 'user_id' => $u->id, 'name' => '', 'owner_id' => null];
        $lastMember = -1;
        foreach ($rows as $i => $r) {
            if ($r['kind'] === self::ROW_MEMBER && $r['user_id'] !== null && isset($members[$r['user_id']])) {
                $lastMember = $i;
            }
        }
        $out = [];
        foreach ($rows as $i => $r) {
            if ($r['kind'] === self::ROW_MEMBER && $r['user_id'] !== null && isset($members[$r['user_id']])) {
                while ($new !== [] && self::compareNames($new[0], $members[$r['user_id']]) < 0) {
                    $out[] = $row(array_shift($new));
                }
            }
            if ($i === 0 && $lastMember === -1) {
                array_push($out, ...array_map($row, $new));
                $new = [];
            }
            $out[] = $r;
            if ($i === $lastMember) {
                array_push($out, ...array_map($row, $new));
                $new = [];
            }
        }
        // Leere Liste
        array_push($out, ...array_map($row, $new));
        return $out;
    }

    /**
     * Nach Nachname, dann Vorname, wie die App (memberSort.ts: localeCompare 'de', Grundbuchstaben, Zahlen nach Wert):
     * ohne Nachnamen (z. B. Funktionskonto) zählt der Vorname.
     */
    private static function compareNames(User $a, User $b): int
    {
        $last = static fn (User $u): string => trim($u->lastName) !== '' ? $u->lastName : $u->firstName;
        return self::compareText($last($a), $last($b)) ?: self::compareText($a->firstName, $b->firstName) ?: $a->id <=> $b->id;
    }

    private static function compareText(string $a, string $b): int
    {
        static $collator = null;
        // Mit der Erweiterung intl wie die App; sonst Akzente und Umlaute als Grundbuchstabe, Zahlen nach Wert.
        if ($collator === null && class_exists(\Collator::class)) {
            $collator = new \Collator('de_DE');
            $collator->setStrength(\Collator::PRIMARY);
            $collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
        }
        if ($collator instanceof \Collator) {
            return (int) $collator->compare(trim($a), trim($b));
        }
        return strnatcasecmp(self::fold($a), self::fold($b));
    }

    /** Kleinbuchstaben, Akzente und Umlaute als Grundbuchstabe (DIN 5007-1), ß als ss. */
    private static function fold(string $s): string
    {
        return strtr(mb_strtolower(trim($s)), [
            'ä' => 'a', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
        ]);
    }

    /**
     * Gruppen, aus denen eine Liste ihre Personen wählt: members, dann die Rollen ohne Mitgliederbereich in der
     * Reihenfolge der Rollen, ohne Gast (z. B. Anwärter oder eine Jugendgruppe).
     *
     * @return array<string, string> Schlüssel => Bezeichnung
     */
    public function groupOptions(): array
    {
        $out = [self::GROUP_MEMBERS => I18n::t('Mitglieder')];
        $roles = $this->app->roles();
        foreach ($roles->all() as $key => $role) {
            if ($key !== Roles::GUEST && $key !== self::GROUP_MEMBERS && !in_array(Capability::Member, $roles->capabilities($key), true)) {
                $out[$key] = $role['label'];
            }
        }
        return $out;
    }

    /**
     * Gespeicherte Gruppen, soweit es sie noch gibt (eine Rolle kann inzwischen gelöscht sein oder den
     * Mitgliederbereich bekommen haben); leer wie früher: nur members.
     *
     * @param array<string, string> $options
     * @return list<string>
     */
    private static function groups(string $people, array $options): array
    {
        $groups = array_values(array_filter(explode(',', $people), static fn (string $g): bool => isset($options[$g])));
        return $groups === [] ? [self::GROUP_MEMBERS] : $groups;
    }

    /** @return list<string> in der Reihenfolge der Auswahl */
    private function validGroups(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::GROUPS_MAX) {
            throw ApiError::invalid(I18n::t('Bitte mindestens eine Gruppe für die Personen der Liste wählen.'));
        }
        $options = $this->groupOptions();
        foreach ($raw as $g) {
            if (!is_string($g) || !isset($options[$g])) {
                throw ApiError::invalid(I18n::t('Unbekannte Gruppe: {group}.', ['group' => is_scalar($g) ? (string) $g : '?']));
            }
        }
        return array_values(array_filter(array_keys($options), static fn (string $key): bool => in_array($key, $raw, true)));
    }

    /**
     * Gehört zu den Personen der Liste: mit Mitgliederbereich (members) oder mit einer gewählten Rolle ohne ihn.
     *
     * @param list<string> $groups
     */
    private static function inGroups(User $u, array $groups): bool
    {
        return $u->isMember() ? in_array(self::GROUP_MEMBERS, $groups, true) : $u->role !== Roles::GUEST && in_array($u->role, $groups, true);
    }

    /* ---------------------------------------------------------------- */
    /* Ausfüllen (Issue #572)                                           */
    /* ---------------------------------------------------------------- */

    /**
     * Freigegebene Listen, die $viewer sieht (Personen der Liste; wer Listen sieht, alle), neueste zuerst, mit „offen“:
     * eigene Zeile noch leer oder keine eigene Zeile und eine freie zum Übernehmen, vor dem Ausfüllschluss.
     *
     * @return list<array<string, mixed>>
     */
    public function fillOverview(User $viewer): array
    {
        $out = [];
        foreach ($this->repository()->shared() as $list) {
            if (!$this->canSeeShared($viewer, $list)) {
                continue;
            }
            $state = $this->state($list);
            $own = self::ownRows($state['rows'], $viewer->id);
            $out[] = [
                'id' => $list['id'],
                'title' => $list['title'],
                'subtitle' => $list['subtitle'] === '' ? null : $list['subtitle'],
                'date' => $list['list_date'],
                'fill_until' => Time::utcToIso($list['fill_until']),
                'closed' => $this->closed($list),
                'open' => !$this->closed($list) && $this->isOpenFor($viewer, $list, $state),
                'filled' => $own !== [] && array_filter($own, static fn (array $r): bool => self::filled($r, $state)) !== [],
            ];
        }
        return $out;
    }

    /**
     * Für die Kachel Listen unter Intern: wie viele freigegebene Listen $viewer sieht und bei wie vielen noch etwas für ihn
     * offen ist.
     *
     * @return array{lists: int, open: int}
     */
    public function counts(User $viewer): array
    {
        $lists = 0;
        $open = 0;
        foreach ($this->repository()->shared() as $list) {
            if (!$this->canSeeShared($viewer, $list)) {
                continue;
            }
            $lists++;
            if (!$this->closed($list) && self::inGroups($viewer, self::groups($list['people'], $this->groupOptions()))
                && $this->isOpenFor($viewer, $list, $this->state($list))) {
                $open++;
            }
        }
        return ['lists' => $lists, 'open' => $open];
    }

    /**
     * Eine Liste zum Ausfüllen: freigegeben für die Personen der Liste (wer Listen sieht: auch ohne dazuzugehören), nicht
     * freigegeben nur mit edit_list_rows (aus der Verwaltung). Zeilen nach Sichtbarkeit, je Zeile, ob $viewer sie ändern
     * darf (editable) und ob es seine ist (own).
     *
     * @return array<string, mixed>
     */
    public function fillDetail(User $viewer, int $id): array
    {
        $list = $this->find($id);
        $this->assertFillAccess($viewer, $list);
        $state = $this->state($list);
        $closed = $this->closed($list);
        $available = $this->availableFields($viewer);
        $own = self::ownRows($state['rows'], $viewer->id);
        $canClaim = $own === [] && $this->mayFillOwn($viewer, $list, $closed);
        $seeAll = $list['visibility'] === 'all' || $viewer->can(Capability::ViewLists);
        $visible = array_values(array_filter($state['rows'], static fn (array $r): bool => $seeAll || isset($own[$r['uid']])
            || ($canClaim && $r['kind'] === self::ROW_FREE && $r['owner_id'] === null && !self::filled($r, $state))));
        $users = $this->rowUsers($visible);
        $values = $this->values($this->wantedFields($state['columns'], $available), $users, $viewer->can(Capability::ViewPersonal));
        $names = (new UserNames($this->app->users))->prime(array_filter(array_column($visible, 'owner_id')));
        return [
            'id' => $list['id'],
            'title' => $list['title'],
            'subtitle' => $list['subtitle'] === '' ? null : $list['subtitle'],
            'date' => $list['list_date'],
            'shared' => $list['shared'],
            'visibility' => $list['visibility'],
            'fill_until' => Time::utcToIso($list['fill_until']),
            'closed' => $closed,
            'can_claim' => $canClaim,
            'edit_all' => $viewer->can(Capability::EditListRows),
            'columns' => array_map(static fn (array $c): array => self::columnOut($c, $available), $state['columns']),
            'rows' => array_map(fn (array $r): array => self::rowOut($r, $users, $values, $state['values'], $names) + [
                'own' => isset($own[$r['uid']]),
                'editable' => $this->canEditRow($viewer, $list, $r, $state, $closed),
            ], $visible),
        ];
    }

    /**
     * Eine Zelle eintragen (leer löscht sie). Wer keine eigene Zeile hat, übernimmt damit eine leere freie Zeile ($claim;
     * ohne edit_list_rows immer); wird eine übernommene Zeile ganz leer, ist sie wieder frei.
     *
     * @return array<string, mixed> die Liste wie fillDetail()
     */
    public function setCell(User $actor, int $id, mixed $rowKey, mixed $colKey, mixed $value, bool $claim): array
    {
        $list = $this->find($id);
        $this->assertFillAccess($actor, $list);
        $state = $this->state($list);
        $row = is_string($rowKey) ? ($state['rowsByUid'][$rowKey] ?? null) : null;
        $column = is_string($colKey) ? ($state['columnsByUid'][$colKey] ?? null) : null;
        if ($row === null || $column === null || $column['input'] === '') {
            throw ApiError::notFound(I18n::t('Diese Zeile oder Spalte gibt es in der Liste nicht mehr. Bitte die Liste neu laden.'));
        }
        $closed = $this->closed($list);
        if (!$this->canEditRow($actor, $list, $row, $state, $closed)) {
            throw ApiError::forbidden($closed && !$actor->can(Capability::ManageLists)
                ? I18n::t('Die Liste ist seit dem Ausfüllschluss geschlossen.')
                : I18n::t('Diese Zeile kannst du nicht ändern.'));
        }
        $clean = self::validValue($column, $value);
        $now = $this->app->time()->nowUtc();
        $take = $clean !== '' && $row['kind'] === self::ROW_FREE && $row['owner_id'] === null
            && self::ownRows($state['rows'], $actor->id) === [] && $this->mayFillOwn($actor, $list, $closed)
            && ($claim || !$actor->can(Capability::EditListRows));
        $this->app->db->transaction(function () use ($id, $row, $column, $clean, $actor, $now, $take): void {
            $repo = $this->repository();
            $repo->setValue($id, $row['uid'], $column['uid'], $clean, $actor->id, $now);
            if ($take) {
                $repo->setOwner($id, $row['uid'], $actor->id);
            }
        });
        if ($row['kind'] === self::ROW_FREE && $clean === '') {
            $this->releaseEmpty($id);
        }
        return $this->fillDetail($actor, $id);
    }

    /**
     * Aufgabe list_reminders: 24 Stunden vor dem Ausfüllschluss einmal an alle, bei denen die Liste noch offen ist (Art
     * lists, Push und Mail). Gibt die Zahl der Listen zurück.
     */
    public function sendReminders(): int
    {
        $now = $this->app->time()->nowUtc();
        $ts = $this->app->time()->timestamp();
        $count = 0;
        foreach ($this->repository()->shared() as $list) {
            if ($list['fill_until'] === null || $list['reminded_at'] !== null) {
                continue;
            }
            $until = (int) strtotime($list['fill_until'] . ' UTC');
            if ($ts >= $until || $ts < $until - self::REMIND_BEFORE || !$this->repository()->claimReminder($list['id'], $now)) {
                continue;
            }
            $open = $this->openUsers($list);
            if ($open !== []) {
                $this->app->pushTriggers()->listReminder($list, $open);
            }
            $count++;
        }
        return $count;
    }

    /** Beim ersten Freigeben: Nachricht an alle, bei denen die Liste offen ist, außer an die Person, die freigibt. */
    private function notifyShared(int $id, int $actorId): void
    {
        try {
            $this->app->push()->offerTypeToExisting(PushService::TYPE_LISTS);
            $list = $this->find($id);
            $open = array_values(array_filter($this->openUsers($list), static fn (int $uid): bool => $uid !== $actorId));
            if ($open !== []) {
                $this->app->pushTriggers()->listShared($list, $open);
            }
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Benachrichtigung zur Liste ' . $id . ' nicht verschickt: ' . $e->getMessage());
        }
    }

    /**
     * Konten, bei denen die Liste offen ist (Personen der Liste mit leerer eigener Zeile oder ohne eigene Zeile, wenn es
     * eine freie zum Übernehmen gibt).
     *
     * @param ListRow $list
     * @return list<int>
     */
    private function openUsers(array $list): array
    {
        $state = $this->state($list);
        $groups = self::groups($list['people'], $this->groupOptions());
        $out = [];
        foreach ($this->app->users->list(false) as $u) {
            if (self::inGroups($u, $groups) && $this->isOpenFor($u, $list, $state)) {
                $out[] = $u->id;
            }
        }
        return $out;
    }

    /**
     * @param ListRow $list
     * @param array{columns: list<Column>, rows: list<Row>, values: array<string, array<string, string>>, inputs: list<string>, rowsByUid: array<string, Row>, columnsByUid: array<string, Column>} $state
     */
    private function isOpenFor(User $user, array $list, array $state): bool
    {
        if ($state['inputs'] === [] || !self::inGroups($user, self::groups($list['people'], $this->groupOptions()))) {
            return false;
        }
        $own = self::ownRows($state['rows'], $user->id);
        if ($own !== []) {
            return array_filter($own, static fn (array $r): bool => self::filled($r, $state)) === [];
        }
        foreach ($state['rows'] as $r) {
            if ($r['kind'] === self::ROW_FREE && $r['owner_id'] === null && !self::filled($r, $state)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Darf $actor diese Zeile ändern? Mit edit_list_rows jede, immer. Sonst nur in freigegebenen Listen, als Person der
     * Liste, vor dem Ausfüllschluss (danach nur mit manage_lists): die eigene Zeile oder, ohne eigene, eine leere freie.
     *
     * @param ListRow $list
     * @param Row $row
     * @param array{columns: list<Column>, rows: list<Row>, values: array<string, array<string, string>>, inputs: list<string>, rowsByUid: array<string, Row>, columnsByUid: array<string, Column>} $state
     */
    private function canEditRow(User $actor, array $list, array $row, array $state, bool $closed): bool
    {
        if ($state['inputs'] === []) {
            return false;
        }
        if ($actor->can(Capability::EditListRows)) {
            return true;
        }
        if (!$this->mayFillOwn($actor, $list, $closed)) {
            return false;
        }
        if ($row['kind'] === self::ROW_MEMBER) {
            return $row['user_id'] === $actor->id;
        }
        if ($row['owner_id'] !== null) {
            return $row['owner_id'] === $actor->id;
        }
        return !self::filled($row, $state) && self::ownRows($state['rows'], $actor->id) === [];
    }

    /** @param ListRow $list */
    private function mayFillOwn(User $actor, array $list, bool $closed): bool
    {
        return $list['shared'] && (!$closed || $actor->can(Capability::ManageLists))
            && self::inGroups($actor, self::groups($list['people'], $this->groupOptions()));
    }

    /** @param ListRow $list */
    private function canSeeShared(User $viewer, array $list): bool
    {
        return $list['shared'] && ($viewer->can(Capability::ViewLists) || self::inGroups($viewer, self::groups($list['people'], $this->groupOptions())));
    }

    /** @param ListRow $list */
    private function assertFillAccess(User $viewer, array $list): void
    {
        if (!$this->canSeeShared($viewer, $list) && !$viewer->can(Capability::EditListRows)) {
            throw ApiError::notFound(I18n::t('Liste nicht gefunden.'));
        }
    }

    /** @param ListRow $list */
    private function closed(array $list): bool
    {
        return $list['fill_until'] !== null && $this->app->time()->nowUtc() >= $list['fill_until'];
    }

    /**
     * Spalten, Zeilen und Werte einer Liste, mit den Kennungen der Eingabespalten.
     *
     * @param ListRow $list
     * @return array{columns: list<Column>, rows: list<Row>, values: array<string, array<string, string>>, inputs: list<string>, rowsByUid: array<string, Row>, columnsByUid: array<string, Column>}
     */
    private function state(array $list): array
    {
        $repo = $this->repository();
        $columns = $repo->columns($list['id']);
        $rows = $repo->rows($list['id']);
        return [
            'columns' => $columns,
            'rows' => $rows,
            'values' => $repo->values($list['id']),
            'inputs' => array_values(array_map(static fn (array $c): string => $c['uid'], array_filter($columns, static fn (array $c): bool => $c['input'] !== ''))),
            'rowsByUid' => array_column($rows, null, 'uid'),
            'columnsByUid' => array_column($columns, null, 'uid'),
        ];
    }

    /**
     * Die Zeilen von $userId: die eigene Mitgliedszeile und übernommene freie Zeilen.
     *
     * @param list<Row> $rows
     * @return array<string, Row> nach Kennung
     */
    private static function ownRows(array $rows, int $userId): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (($r['kind'] === self::ROW_MEMBER && $r['user_id'] === $userId) || ($r['kind'] === self::ROW_FREE && $r['owner_id'] === $userId)) {
                $out[$r['uid']] = $r;
            }
        }
        return $out;
    }

    /**
     * Mindestens eine Eingabespalte ausgefüllt?
     *
     * @param Row $row
     * @param array{values: array<string, array<string, string>>, inputs: list<string>} $state
     */
    private static function filled(array $row, array $state): bool
    {
        foreach ($state['inputs'] as $col) {
            if (($state['values'][$row['uid']][$col] ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Wert für eine Eingabespalte prüfen und vereinheitlichen; '' = leer.
     *
     * @param Column $column
     */
    public static function validValue(array $column, mixed $value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        if ($column['input'] === 'check') {
            if ($value === true || $value === '1' || $value === 1) {
                return '1';
            }
            if ($value === '' || $value === '0' || $value === 0) {
                return '';
            }
            throw ApiError::invalid(I18n::t('Ein Haken ist gesetzt (1) oder nicht (leer).'));
        }
        if (!is_scalar($value)) {
            throw ApiError::invalid(I18n::t('Ungültiger Wert.'));
        }
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }
        if ($column['input'] === 'number') {
            if (preg_match('/^-?\d{1,9}([.,]\d{1,3})?$/', $text) !== 1) {
                throw ApiError::invalid(I18n::t('Bitte eine Zahl eintragen (höchstens drei Stellen nach dem Komma).'));
            }
            return str_replace('.', ',', $text);
        }
        if ($column['input'] === 'choice') {
            if (!in_array($text, $column['choices'], true)) {
                throw ApiError::invalid(I18n::t('Bitte eine der Möglichkeiten wählen.'));
            }
            return $text;
        }
        if (preg_match('/[\r\n]/', $text) === 1) {
            throw ApiError::invalid(I18n::t('Bitte nur eine Zeile eintragen.'));
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            throw ApiError::invalid(I18n::t('Höchstens {max} Zeichen.', ['max' => self::TEXT_MAX]));
        }
        return Text::line($text, self::TEXT_MAX);
    }

    /**
     * Nach dem Speichern: Werte entfernen, die zu keiner Zeile oder Eingabespalte mehr gehören oder nicht mehr zur Art der
     * Spalte passen; übernommene freie Zeilen, die dadurch leer sind, wieder freigeben.
     *
     * @param list<Column> $columns
     * @param list<Row> $rows
     */
    private function prune(int $id, array $columns, array $rows): void
    {
        $keep = [];
        foreach ($columns as $c) {
            if ($c['input'] !== '') {
                $keep[$c['uid']] = static function (string $v) use ($c): bool {
                    try {
                        return self::validValue($c, $v) === $v;
                    } catch (ApiError) {
                        return false;
                    }
                };
            }
        }
        $this->repository()->pruneValues($id, array_column($rows, 'uid'), $keep);
        $this->releaseEmpty($id);
    }

    /** Übernommene freie Zeilen ohne Eintrag wieder freigeben. */
    private function releaseEmpty(int $id): void
    {
        $list = $this->find($id);
        $state = $this->state($list);
        foreach ($state['rows'] as $r) {
            if ($r['kind'] === self::ROW_FREE && $r['owner_id'] !== null && !self::filled($r, $state)) {
                $this->repository()->setOwner($id, $r['uid'], null);
            }
        }
    }

    /** @return ListRow */
    private function find(int $id): array
    {
        return $this->repository()->find($id) ?? throw ApiError::notFound(I18n::t('Liste nicht gefunden.'));
    }
}
