<?php

declare(strict_types=1);

namespace KompanieApp\Contract;

/**
 * Das gemeinsame API-Szenario: Rechte, Validierung, Summen, Rollen, Passwörter,
 * Termine. Läuft gegen jeden Adapter über einen ApiDriver.
 * Legt eigene Testbenutzer an und löscht sie am Ende wieder.
 */
final class ApiScenario
{
    /** @var int[] */
    private array $users = [];

    public function __construct(private readonly ApiDriver $d, private readonly Checks $c)
    {
    }

    /**
     * Rechte einer Rolle, wie sie früher gemeint waren (member schloss das Sehen ein), mit den später dazugekommenen
     * Rechten zum Sehen (Roles::ADDED_VIEW), in der gespeicherten Reihenfolge.
     *
     * @param string[] $caps
     * @return string[]
     */
    private static function caps(array $caps): array
    {
        $all = [...\KompanieApp\Core\Auth\Roles::expandLegacy($caps), ...\KompanieApp\Core\Auth\Roles::ADDED_VIEW];
        return array_values(array_filter(array_map(static fn (\KompanieApp\Core\Auth\Capability $c): string => $c->value, \KompanieApp\Core\Auth\Roles::GRANTABLE), static fn (string $v): bool => in_array($v, $all, true)));
    }

    public function run(): void
    {
        try {
            $this->features();
            $this->scores();
            $this->createUsers();
            $this->password();
            $this->roles();
            $this->customRoles();
            $this->extraRoles();
            $this->preview();
            $this->rightOverrides();
            $this->candidates();
            $this->ranks();
            $this->titles();
            $this->attendance();
            $this->documents();
            $this->board();
            $this->polls();
            $this->birthdays();
            $this->inventory();
            $this->directory();
            $this->offices();
            $this->lists();
            $this->mails();
            $this->companies();
            $this->sponsors();
            $this->passives();
            $this->pages();
            $this->newsInApp();
            $this->activity();
            $this->versions();
            $this->accounts();
            $this->formerMembers();
            $this->events();
            $this->push();
            $this->reports();
            $this->registrations();
            $this->config();
        } finally {
            $this->d->preview(null);
            $this->d->actAs(null);
            foreach (array_reverse($this->users) as $id) {
                $this->d->deleteUser($id);
            }
        }
    }

    private function user(string $login, string $level): int
    {
        $id = $this->d->createUser($login, $level);
        $this->users[] = $id;
        return $id;
    }

    /** @return array{0: int, 1: mixed} */
    private function req(string $method, string $path, array $body = [], array $query = []): array
    {
        [$s, $data] = $this->d->request($method, $path, $body, $query);
        return [$s, $data];
    }

    /** Bereiche (Issue #7): nur Admins schalten; danach sind für die übrigen Abschnitte alle an. */
    private function features(): void
    {
        $c = $this->c;
        $c->section('Bereiche ein- und ausschalten');
        $admin = $this->user('kptest_bereiche', 'admin');
        $member = $this->user('kptest_bereiche_m', 'member');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/admin/features')[0] === 401, 'GET /admin/features ohne Anmeldung → 401');
        $this->d->actAs($member);
        $c->ok($this->req('GET', '/admin/features')[0] === 403, 'GET /admin/features als Mitglied → 403');
        $c->ok($this->req('PUT', '/admin/features', ['points' => true])[0] === 403, 'PUT /admin/features als Mitglied → 403');

        $this->d->actAs($admin);
        $c->ok($this->req('PUT', '/admin/features', ['inventar' => true])[0] === 400, 'Unbekannter Bereich → 400');
        $c->ok($this->req('PUT', '/admin/features', ['points' => 'ja'])[0] === 400, 'Kein Wahrheitswert → 400');
        [$s, $d] = $this->req('PUT', '/admin/features', ['events' => false]);
        $c->ok($s === 200 && array_column((array) $d, 'enabled', 'key')['events'] === false, 'Termine ausschalten');
        $this->d->actAs(null);
        [$s, $d] = $this->req('GET', '/events');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Ausgeschalteter Bereich → 403 feature_disabled');

        $this->d->actAs($admin);
        $all = ['events' => true, 'calendar' => true, 'news' => true, 'gallery' => true, 'points' => true, 'penalties' => true, 'ranks' => true, 'titles' => true, 'attendance' => true, 'documents' => true, 'board' => true, 'polls' => true, 'birthdays' => true, 'inventory' => true, 'directory' => true, 'offices' => true, 'lists' => true, 'mail' => true, 'companies' => true, 'sponsors' => true, 'pages' => true, 'website' => true, 'passive' => true, 'work_duties' => true];
        [$s, $d] = $this->req('PUT', '/admin/features', $all);
        $c->ok($s === 200 && !in_array(false, array_column((array) $d, 'enabled', 'key'), true), 'Alle Bereiche einschalten');

        // Standardrollen der Bereiche (Issue #28): Termine, Punkte und Strafen bringen je eine mit.
        $roles = array_column((array) $this->req('GET', '/admin/roles')[1], 'capabilities', 'key');
        $c->ok(($roles['events'] ?? null) === self::caps(['member', 'manage_events']) && ($roles['points'] ?? null) === self::caps(['member', 'view_points', 'manage_points']) && ($roles['penalties'] ?? null) === self::caps(['member', 'view_penalties', 'manage_penalties']), 'Standardrollen der eingeschalteten Bereiche');
        // Für die folgenden Abschnitte: eine Leitung wie früher (Punkte, Strafen, Termine).
        // Bei wiederholten Läufen auf derselben Installation gibt es sie schon (Namen sind eindeutig).
        $this->leitung = (string) (array_column((array) $this->req('GET', '/admin/roles')[1], 'key', 'label')['Kptest Leitung'] ?? '');
        if ($this->leitung === '') {
            [, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Leitung', 'capabilities' => self::caps(['member', 'view_points', 'manage_points', 'view_penalties', 'manage_penalties', 'manage_events'])]);
            $this->leitung = (string) (array_column((array) $d, 'key', 'label')['Kptest Leitung'] ?? '');
        }
        $c->ok($this->leitung !== '', 'Rolle „Kptest Leitung“ vorhanden');
        // Anwärter sind eine eigene Rolle, wie ein Admin sie einrichtet.
        $this->anw = (string) (array_column((array) $this->req('GET', '/admin/roles')[1], 'key', 'label')['Kptest Anwärter'] ?? '');
        if ($this->anw === '') {
            [, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Anwärter', 'capabilities' => self::caps(['calendar']), 'new_accounts' => true, 'promotable' => true]);
            $this->anw = (string) (array_column((array) $d, 'key', 'label')['Kptest Anwärter'] ?? '');
        }
        $c->ok($this->anw !== '', 'Rolle „Kptest Anwärter“ vorhanden');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/events')[0] === 200, 'Eingeschalteter Bereich wieder erreichbar');
    }

    private function scores(): void
    {
        $c = $this->c;
        $this->spiess = $this->user('kptest_spiess', $this->leitung);
        $this->m1 = $this->user('kptest_mitglied1', 'member');
        $this->m2 = $this->user('kptest_mitglied2', 'member');
        [$m1, $m2] = [$this->m1, $this->m2];

        $c->section('Nicht angemeldet');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/me')[0] === 401, 'GET /me ohne Anmeldung → 401');
        $c->ok($this->req('GET', '/me/points')[0] === 401, 'GET /me/points ohne Anmeldung → 401');

        $c->section('Mitglied darf nichts verwalten');
        $this->d->actAs($m1);
        $c->ok($this->req('GET', '/members')[0] === 403, 'GET /members als Mitglied → 403');
        $c->ok($this->req('GET', "/members/$m2")[0] === 403, 'GET /members/{id} als Mitglied → 403');
        $c->ok($this->req('POST', '/points', ['user_ids' => [$m1], 'points' => 100, 'reason' => 'Selbstbedienung'])[0] === 403, 'POST /points als Mitglied → 403');
        $c->ok($this->req('POST', '/penalties', ['user_ids' => [$m2], 'amount_cents' => 500, 'reason' => 'x'])[0] === 403, 'POST /penalties als Mitglied → 403');
        $c->ok($this->req('POST', '/catalog', ['title' => 'x', 'points' => 1])[0] === 403, 'POST /catalog als Mitglied → 403');
        $c->ok($this->req('PUT', '/catalog/order', ['ids' => []])[0] === 403, 'PUT /catalog/order als Mitglied → 403');
        [$s, $d] = $this->req('GET', '/me');
        $c->ok($s === 200 && $d['level'] === 'member', 'GET /me als Mitglied → level member');

        $c->section('Leitung vergibt Punkte und Strafen');
        $this->d->actAs($this->spiess);
        [$s, $d] = $this->req('GET', '/me');
        $c->ok($s === 200 && $d['level'] === $this->leitung, 'GET /me als Leitung → ihre Rolle');

        [$s, $cat] = $this->req('POST', '/catalog', ['title' => 'Teilnahme Sommerfest', 'points' => 5]);
        $c->ok($s === 201 && $cat['points'] === 5, 'Katalogeintrag anlegen');
        $this->catalogId = $cat['id'] ?? 0;
        [$s, $d] = $this->req('PATCH', '/catalog/' . $this->catalogId, ['active' => false]);
        $c->ok($s === 200 && $d['active'] === false, 'Katalogeintrag deaktivieren');
        [, $list] = $this->req('GET', '/catalog');
        [, $all] = $this->req('GET', '/catalog', [], ['all' => '1']);
        $c->ok(!in_array($this->catalogId, array_column($list, 'id'), true) && in_array($this->catalogId, array_column($all, 'id'), true), 'Inaktive Einträge nur mit all=1');
        // Reihenfolge per Ziehen (Issue #176): alle IDs, auch inaktive; danach wie vorher.
        $before = array_column($all, 'id');
        $moved = array_merge([$this->catalogId], array_values(array_diff($before, [$this->catalogId])));
        [$s, $d] = $this->req('PUT', '/catalog/order', ['ids' => $moved]);
        $c->ok($s === 200 && array_column($d, 'id') === $moved, 'Katalog umsortieren (mit inaktiven)');
        $c->ok($this->req('PUT', '/catalog/order', ['ids' => array_slice($moved, 1)])[0] === 400, 'Unvollständige Reihenfolge → 400');
        $this->req('PUT', '/catalog/order', ['ids' => $before]);
        $this->req('PATCH', '/catalog/' . $this->catalogId, ['active' => true]);

        [$s, $d] = $this->req('POST', '/points', ['user_ids' => [$m1, $m2], 'catalog_id' => $this->catalogId, 'date' => '2026-06-27']);
        $c->ok($s === 201 && count($d) === 2, 'Punkte aus Katalog an zwei Mitglieder');
        $c->ok(($d[0]['points'] ?? 0) === 5 && ($d[0]['reason'] ?? '') === 'Teilnahme Sommerfest' && ($d[0]['date'] ?? '') === '2026-06-27', 'Punkte, Grund und Datum aus Katalog übernommen');
        $c->ok(($d[0]['created_by_name'] ?? '') !== '', 'Angelegt-von-Name gesetzt');

        [$s, $d] = $this->req('POST', '/points', ['user_ids' => [$m1], 'points' => 3, 'reason' => 'Aufbau Maifest']);
        $c->ok($s === 201, 'Freie Punkte an Mitglied 1');
        $freePoint = $d[0]['id'] ?? 0;

        $c->ok($this->req('POST', '/points', ['user_ids' => [$m1], 'points' => 0, 'reason' => 'x'])[0] === 400, '0 Punkte → 400');
        $c->ok($this->req('POST', '/points', ['user_ids' => [$m1], 'points' => 1.5, 'reason' => 'x'])[0] === 400, 'Kommazahl bei Punkten → 400');
        $c->ok($this->req('POST', '/points', ['user_ids' => [999999], 'points' => 1, 'reason' => 'x'])[0] === 400, 'Unbekanntes Mitglied → 400');
        $c->ok($this->req('POST', '/points', ['user_ids' => [$m1], 'points' => 1, 'reason' => 'x', 'date' => '2026-02-30'])[0] === 400, 'Ungültiges Datum → 400');
        $c->ok($this->req('POST', '/points', ['user_ids' => [], 'points' => 1, 'reason' => 'x'])[0] === 400, 'Kein Mitglied → 400');

        [$s, $d] = $this->req('POST', '/penalties', ['user_ids' => [$m1], 'amount_cents' => 250, 'reason' => 'Zu spät']);
        $c->ok($s === 201 && ($d[0]['amount_cents'] ?? 0) === 250 && ($d[0]['status'] ?? '') === 'open', 'Strafe 2,50 € offen angelegt');
        $pen1 = $d[0]['id'] ?? 0;
        [, $d] = $this->req('POST', '/penalties', ['user_ids' => [$m1], 'amount_cents' => 1000, 'reason' => 'Mütze vergessen']);
        $pen2 = $d[0]['id'] ?? 0;
        [, $d] = $this->req('POST', '/penalties', ['user_ids' => [$m2], 'amount_cents' => 700, 'reason' => 'Handy klingelt']);
        $penM2 = $d[0]['id'] ?? 0;

        $c->ok($this->req('POST', '/penalties', ['user_ids' => [$m1], 'amount_cents' => 0, 'reason' => 'x'])[0] === 400, 'Strafe 0 € → 400');
        $c->ok($this->req('POST', '/penalties', ['user_ids' => [$m1], 'amount_cents' => 100001, 'reason' => 'x'])[0] === 400, 'Strafe > 1.000 € → 400');
        $c->ok($this->req('POST', '/penalties', ['user_ids' => [$m1], 'amount_cents' => 500, 'reason' => ''])[0] === 400, 'Strafe ohne Grund → 400');

        [$s, $d] = $this->req('PATCH', "/penalties/$pen2", ['status' => 'paid']);
        $c->ok($s === 200 && $d['status'] === 'paid' && $d['paid_at'], 'Strafe als bezahlt markiert');
        $c->ok($this->req('PATCH', "/penalties/$pen2", ['status' => 'egal'])[0] === 400, 'Ungültiger Status → 400');

        $c->ok($this->req('DELETE', "/points/$freePoint")[0] === 200, 'Punkte-Eintrag storniert');
        $c->ok($this->req('DELETE', "/points/$freePoint")[0] === 404, 'Doppelte Stornierung → 404');

        [$s, $members] = $this->req('GET', '/members');
        $by = array_column((array) $members, null, 'id');
        $c->ok($s === 200 && ($by[$m1]['points'] ?? -1) === 5 && ($by[$m1]['open_cents'] ?? -1) === 250, 'Übersicht Mitglied 1: 5 Punkte, 2,50 € offen');
        $c->ok(($by[$m2]['points'] ?? -1) === 5 && ($by[$m2]['open_cents'] ?? -1) === 700, 'Übersicht Mitglied 2: 5 Punkte, 7,00 € offen');

        [$s, $d] = $this->req('GET', "/members/$m1");
        $c->ok($s === 200 && count($d['point_list']) === 1 && count($d['penalties']) === 2, 'Detail Mitglied 1 (stornierte Punkte ausgeblendet)');
        $c->ok($this->req('GET', '/members/999999')[0] === 404, 'Unbekanntes Mitglied → 404');

        $c->section('Mitglied sieht nur eigene Daten');
        $this->d->actAs($m1);
        [, $d] = $this->req('GET', '/me');
        $c->ok($d['points'] === 5 && $d['open_cents'] === 250, 'GET /me: Summen Mitglied 1');
        [$s, $d] = $this->req('GET', '/me/points', [], ['user_id' => $m2]);
        $foreign = array_filter((array) $d, static fn (array $r): bool => $r['user_id'] !== $m1);
        $c->ok($s === 200 && count($d) === 1 && $foreign === [], 'GET /me/points?user_id=fremd liefert nur eigene Einträge');
        [, $d] = $this->req('GET', '/me/penalties', [], ['user_id' => $m2]);
        $ids = array_column((array) $d, 'id');
        $c->ok(count($d) === 2 && !in_array($penM2, $ids, true) && in_array($pen1, $ids, true), 'GET /me/penalties zeigt nur eigene Strafen');
        $c->ok($this->req('PATCH', "/penalties/$pen1", ['status' => 'paid'])[0] === 403, 'Mitglied kann eigene Strafe nicht auf bezahlt setzen');
        $c->ok($this->req('DELETE', "/penalties/$pen1")[0] === 403, 'Mitglied kann eigene Strafe nicht stornieren');
    }

    private int $spiess = 0;
    /** Schlüssel der Rolle „Kptest Leitung“ (in features() angelegt) */
    private string $leitung = '';
    /** Eigene Rolle „Kptest Anwärter“ (Issue #23): nur Kalender, für neue Konten, zum Mitglied zu machen */
    private string $anw = '';
    private int $m1 = 0;
    private int $m2 = 0;
    private int $catalogId = 0;

    private function createUsers(): void
    {
        $c = $this->c;
        $c->section('Mitglieder anlegen (nur Admin)');
        $admin = $this->user('kptest_admin', 'admin');

        $this->d->actAs($this->m1);
        $c->ok($this->req('POST', '/users', ['name' => 'Hans Probe'])[0] === 403, 'Mitglied darf keine Benutzer anlegen → 403');
        $this->d->actAs($this->spiess);
        $c->ok($this->req('POST', '/users', ['name' => 'Hans Probe'])[0] === 403, 'Leitung darf keine Benutzer anlegen → 403');

        $this->d->actAs($admin);
        [$s, $u1] = $this->req('POST', '/users', ['name' => 'Kptest Müller']);
        if (isset($u1['id'])) {
            $this->users[] = $u1['id'];
        }
        $c->ok($s === 201 && $u1['username'] === 'kptest.mueller', 'Admin legt Mitglied an, Benutzername aus Name (Umlaut → ue)');
        $c->ok(strlen($u1['password'] ?? '') === 12 && !preg_match('/[0O1lI]/', $u1['password']), 'Startpasswort: 12 Zeichen, keine verwechselbaren Zeichen');
        $c->ok($this->d->checkPassword($u1['id'] ?? 0, $u1['password'] ?? ''), 'Anmeldung mit Startpasswort funktioniert');

        [$s, $u2] = $this->req('POST', '/users', ['name' => 'Kptest Müller']);
        if (isset($u2['id'])) {
            $this->users[] = $u2['id'];
        }
        $c->ok($s === 201 && $u2['username'] === 'kptest.mueller2', 'Gleicher Name → eindeutiger Benutzername mit Zähler');

        $c->ok($this->req('POST', '/users', ['name' => 'X', 'username' => 'kptest.mueller'])[0] === 400, 'Vergebener Benutzername → 400');
        $c->ok($this->req('POST', '/users', ['name' => 'X', 'username' => 'Mit Leerzeichen!'])[0] === 400, 'Ungültiger Benutzername → 400');
        $c->ok($this->req('POST', '/users', ['name' => 'X', 'email' => 'keine-mail'])[0] === 400, 'Ungültige E-Mail → 400');
        $c->ok($this->req('POST', '/users', ['name' => '   '])[0] === 400, 'Leerer Name → 400');

        [, $members] = $this->req('GET', '/members');
        $row = array_column((array) $members, null, 'id')[$u1['id'] ?? 0] ?? null;
        $c->ok($row !== null && $row['level'] === 'member' && $row['name'] === 'Kptest Müller', 'Neues Mitglied mit Rolle Mitglied in der Liste');

        $c->section('Startpasswort zurücksetzen');
        $this->d->actAs($this->spiess);
        $c->ok($this->req('POST', '/members/' . $u1['id'] . '/password')[0] === 403, 'Leitung darf keine Passwörter zurücksetzen → 403');
        $this->d->actAs($admin);
        [$s, $d] = $this->req('POST', '/members/' . $u1['id'] . '/password');
        $c->ok($s === 200 && strlen($d['password']) === 12 && $this->d->checkPassword($u1['id'], $d['password']) && !$this->d->checkPassword($u1['id'], $u1['password']), 'Admin erzeugt neues Startpasswort, altes gilt nicht mehr');
        $c->ok($this->req('POST', "/members/$admin/password")[0] === 400, 'Eigenes Passwort nicht über Zurücksetzen');
    }

    private function password(): void
    {
        $c = $this->c;
        $c->section('Eigenes Passwort ändern');
        $this->d->setPassword($this->m2, 'altes-passwort');
        $this->d->actAs(null);
        $body = ['current_password' => 'altes-passwort', 'new_password' => 'neues-passwort'];
        $c->ok($this->req('POST', '/me/password', $body)[0] === 401, 'Ohne Anmeldung → 401');
        $this->d->actAs($this->m2);
        $c->ok($this->req('POST', '/me/password', ['current_password' => 'falsch', 'new_password' => 'neues-passwort'])[0] === 400, 'Falsches aktuelles Passwort → 400');
        $c->ok($this->req('POST', '/me/password', ['current_password' => 'altes-passwort', 'new_password' => 'kurz'])[0] === 400, 'Neues Passwort zu kurz → 400');
        $c->ok($this->req('POST', '/me/password', ['current_password' => 'altes-passwort', 'new_password' => 'altes-passwort'])[0] === 400, 'Neues = altes Passwort → 400');
        $c->ok($this->req('POST', '/me/password', $body + ['user_id' => $this->m1])[0] === 200, 'Passwort geändert');
        $c->ok($this->d->checkPassword($this->m2, 'neues-passwort'), 'Neues Passwort gilt für das eigene Konto');
        $c->ok(!$this->d->checkPassword($this->m1, 'neues-passwort'), 'Fremdes Konto (user_id-Parameter) bleibt unverändert');
    }

    private function roles(): void
    {
        $c = $this->c;
        $c->section('Rollen: Gast, Mitglied, Verwalter, Leitung, Admin');
        $gast = $this->user('kptest_gast', 'guest');
        $verwalter = $this->user('kptest_verwalter', 'events');
        $admin = $this->user('kptest_admin2', 'admin');
        $m2 = $this->m2;

        // [Methode, Pfad, Inhalt, erwarteter Status je Rolle: anonym, Gast, Mitglied, Termine verwalten, Leitung (eigene Rolle), Admin]
        $matrix = [
            ['GET', '/config', [], [200, 200, 200, 200, 200, 200]],
            ['GET', '/events', [], [200, 200, 200, 200, 200, 200]],
            ['GET', '/news', [], [200, 200, 200, 200, 200, 200]],
            ['GET', '/gallery', [], [200, 200, 200, 200, 200, 200]],
            ['GET', '/me', [], [401, 200, 200, 200, 200, 200]],
            ['GET', '/me/points', [], [401, 403, 200, 200, 200, 200]],
            ['GET', '/me/penalties', [], [401, 403, 200, 200, 200, 200]],
            // Sehen-Rechte einzeln: Gast hat anfangs nur das Öffentliche
            ['GET', '/catalog', [], [401, 403, 200, 200, 200, 200]],
            ['GET', '/ranks', [], [401, 403, 200, 200, 200, 200]],
            ['GET', '/documents', [], [401, 403, 200, 200, 200, 200]],
            // Brett: ohne view_board nur öffentliche Nachrichten (board())
            ['GET', '/board', [], [200, 200, 200, 200, 200, 200]],
            ['GET', '/directory', [], [200, 200, 200, 200, 200, 200]],
            ['GET', '/members', [], [401, 403, 403, 403, 200, 200]],
            ['POST', '/events', ['title' => ''], [401, 403, 403, 400, 400, 400]],
            ['PATCH', "/members/$m2/role", ['level' => 'egal'], [401, 403, 403, 403, 403, 400]],
            ['POST', '/users', ['name' => ''], [401, 403, 403, 403, 403, 400]],
            ['POST', '/points', ['user_ids' => []], [401, 403, 403, 403, 400, 400]],
            ['POST', '/penalties', ['user_ids' => []], [401, 403, 403, 403, 400, 400]],
            ['POST', '/catalog', ['label' => ''], [401, 403, 403, 403, 400, 400]],
            ['GET', '/admin/settings', [], [401, 403, 403, 403, 403, 200]],
        ];
        $who = [null, $gast, $this->m1, $verwalter, $this->spiess, $admin];
        foreach ($matrix as [$method, $path, $body, $expected]) {
            $got = [];
            foreach ($who as $uid) {
                $this->d->actAs($uid);
                $got[] = $this->req($method, $path, $body)[0];
            }
            $c->ok($got === $expected, sprintf('%s %s → %s', $method, $path, implode('/', $got)));
        }

        // Sehen-Rechte einzeln, auch bei Gast (gilt ohne Anmeldung) und Mitglied.
        $this->d->actAs($admin);
        $before = array_column((array) $this->req('GET', '/admin/roles')[1], 'capabilities', 'key');
        $memberCaps = (array) ($before['member'] ?? []);
        $guestCaps = (array) ($before['guest'] ?? []);
        [$s] = $this->req('PATCH', '/admin/roles/member', ['capabilities' => array_values(array_diff($memberCaps, ['view_catalog']))]);
        $c->ok($s === 200, 'Mitglied ohne Punktekatalog');
        $this->d->actAs($this->m1);
        $c->ok($this->req('GET', '/catalog')[0] === 403 && $this->req('GET', '/ranks')[0] === 200, 'Mitglied: Katalog 403, Dienstgrade weiter 200');
        $this->d->actAs($admin);
        $c->ok($this->req('PATCH', '/admin/roles/member', ['capabilities' => [...$memberCaps, 'view_points', 'manage_points']])[0] === 200, 'Mitglied: auch Rechte zum Verwalten');
        $c->ok($this->req('PATCH', '/admin/roles/member', ['capabilities' => $memberCaps])[0] === 200, 'Mitglied wieder wie vorher');
        $c->ok($this->req('PATCH', '/admin/roles/member', ['capabilities' => array_values(array_diff($memberCaps, ['member']))])[0] === 400, 'Mitglied ohne Mitgliedschaft → 400');
        $c->ok($this->req('PATCH', '/admin/roles/guest', ['capabilities' => [...$guestCaps, 'member']])[0] === 400, 'Gast mit Mitgliedschaft → 400');
        [$s] = $this->req('PATCH', '/admin/roles/guest', ['capabilities' => [...array_values(array_diff($guestCaps, ['view_directory'])), 'view_ranks']]);
        $this->d->actAs(null);
        $c->ok($s === 200 && $this->req('GET', '/directory')[0] === 401 && $this->req('GET', '/ranks')[0] === 200, 'Ohne Anmeldung wie Gast: Mitgliederliste 401, Dienstgrade 200');
        $this->d->actAs($gast);
        $c->ok($this->req('GET', '/directory')[0] === 403, 'Gast ohne Mitgliederliste → 403');
        $this->d->actAs($admin);
        $this->req('PATCH', '/admin/roles/member', ['capabilities' => $memberCaps]);
        $this->req('PATCH', '/admin/roles/guest', ['capabilities' => $guestCaps]);
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/directory')[0] === 200, 'Gast wieder wie vorher');

        // Punkte und Strafen sind getrennte Rechte; die Mitgliederliste zeigt nur die eigenen Daten.
        $pw = $this->user('kptest_punktewart', 'points');
        $kw = $this->user('kptest_kassenwart', 'penalties');
        $this->d->actAs($pw);
        $c->ok($this->req('POST', '/points', ['user_ids' => []])[0] === 400 && $this->req('POST', '/penalties', ['user_ids' => []])[0] === 403, '„Punkte verwalten“: Punkte ja, Strafen nein');
        $row = array_column((array) $this->req('GET', '/members')[1], null, 'id')[$this->m1] ?? [];
        $c->ok(array_key_exists('points', $row) && $row['points'] !== null && $row['open_cents'] === null, '„Punkte verwalten“ sieht keine offenen Beträge');
        $this->d->actAs($kw);
        $c->ok($this->req('POST', '/penalties', ['user_ids' => []])[0] === 400 && $this->req('POST', '/points', ['user_ids' => []])[0] === 403 && $this->req('POST', '/catalog', ['title' => ''])[0] === 403, '„Strafen verwalten“: Strafen ja, Punkte und Katalog nein');
        $detail = $this->req('GET', '/members/' . $this->m1)[1];
        $c->ok(array_key_exists('points', (array) $detail) && $detail['points'] === null && ($detail['point_list'] ?? [1]) === [] && is_array($detail['penalties'] ?? null), '„Strafen verwalten“ sieht keine Punkte');
        // Mehrere Personen auf einmal (Vorladen beim Blättern): je Person dasselbe wie GET /members/{id}
        [$s, $many] = $this->req('GET', '/members/details', [], ['ids' => $this->m1 . ',999999,' . $this->m1]);
        $c->ok($s === 200 && is_array($many) && count($many) === 1 && ($many[0] ?? null) == $detail, 'GET /members/details wie GET /members/{id}; unbekannte fehlen, doppelte einmal');
        $c->ok($this->req('GET', '/members/details', [], ['ids' => 'x'])[0] === 400 && $this->req('GET', '/members/details')[0] === 400
            && $this->req('GET', '/members/details', [], ['ids' => implode(',', range(1, 26))])[0] === 400, 'GET /members/details ohne gültige ids oder mit mehr als 25 → 400');

        $this->d->actAs($gast);
        [, $d] = $this->req('GET', '/me');
        $c->ok($d['level'] === 'guest', 'GET /me als Gast-Konto → level guest');

        $this->d->actAs($verwalter);
        [, $d] = $this->req('GET', '/config');
        $caps = (array) ($d['user']['capabilities'] ?? []);
        $c->ok(($d['user']['level'] ?? '') === 'events' && in_array('manage_events', $caps, true) && !in_array('manage_points', $caps, true) && !in_array('manage_penalties', $caps, true), 'GET /config mit „Termine verwalten“ → Termine, ohne Punkte/Strafen');
        [$s, $ev] = $this->req('POST', '/events', ['title' => 'Kptest Verwalter-Termin', 'start_date' => '2099-05-01']);
        $c->ok($s === 201, 'Verwalter legt öffentlichen Termin an');
        if (isset($ev['id'])) {
            $c->ok($this->req('DELETE', '/events/' . $ev['id'])[0] === 200, 'Verwalter löscht öffentlichen Termin');
        }
        $this->d->actAs($this->spiess);
        [, $d] = $this->req('GET', '/config');
        $c->ok(in_array('manage_events', (array) ($d['user']['capabilities'] ?? []), true), 'Leitung darf öffentliche Termine pflegen');

        $this->d->actAs($this->spiess);
        [, $members] = $this->req('GET', '/members');
        $c->ok(!in_array($gast, array_column($members, 'id'), true), 'Mitgliederliste enthält keine Gäste');
        [, $members] = $this->req('GET', '/members', [], ['all' => '1']);
        $c->ok(!in_array($gast, array_column($members, 'id'), true), 'Leitung bekommt auch mit all=1 keine Gäste');
        $c->ok($this->req('POST', '/points', ['user_ids' => [$gast], 'points' => 1, 'reason' => 'x'])[0] === 400, 'Gast kann keine Punkte bekommen → 400');

        $this->d->actAs($admin);
        [, $members] = $this->req('GET', '/members', [], ['all' => '1']);
        $levels = array_column($members, 'level', 'id');
        $c->ok(($levels[$gast] ?? '') === 'guest', 'Admin sieht mit all=1 auch Gäste');

        [$s, $d] = $this->req('PATCH', "/members/$gast/role", ['level' => 'member']);
        $c->ok($s === 200 && $d['level'] === 'member', 'Admin macht Gast zum Mitglied');
        [$s, $d] = $this->req('PATCH', "/members/$gast/role", ['level' => 'events']);
        $c->ok($s === 200 && $d['level'] === 'events', 'Admin gibt die Standardrolle „Termine verwalten“');
        [$s, $d] = $this->req('PATCH', "/members/$gast/role", ['level' => $this->leitung]);
        $c->ok($s === 200 && $d['level'] === $this->leitung, 'Admin gibt eine eigene Rolle');
        $c->ok($this->req('PATCH', "/members/$gast/role", ['level' => 'manager'])[0] === 400, 'Frühere Vorlage „manager“ gibt es in neuen Installationen nicht → 400');
        [$s, $d] = $this->req('PATCH', "/members/$gast/role", ['level' => 'guest']);
        $c->ok($s === 200 && $d['level'] === 'guest', 'Zurück zum Gast');
        $c->ok($this->req('PATCH', "/members/$admin/role", ['level' => 'guest'])[0] === 400, 'Eigene Rolle nicht änderbar → 400');

        $other = $this->user('kptest_admin3', 'admin');
        if ($this->d->canAssignAdmin()) {
            [$s, $d] = $this->req('PATCH', "/members/$gast/role", ['level' => 'admin']);
            $c->ok($s === 200 && $d['level'] === 'admin', 'Standalone: Admin ernennt weiteren Admin');
            [$s] = $this->req('PATCH', "/members/$gast/role", ['level' => 'member']);
            $c->ok($s === 200, 'Standalone: Admin stuft anderen Admin herab');
        } else {
            [$s] = $this->req('PATCH', "/members/$other/role", ['level' => 'guest']);
            [, $d] = $this->req('GET', "/members/$other");
            $c->ok($s === 400 && $d['level'] === 'admin', 'WordPress: Admins sind in der App nicht herabstufbar');
            $c->ok($this->req('PATCH', "/members/$gast/role", ['level' => 'admin'])[0] === 400, 'WordPress: keine Admins in der App ernennen');
        }
    }

    /** Rollen frei anlegen (Issue #28): Rechte wirken sofort, Punktefaktor beim Buchen, Löschen mit Ersatz. */
    private function customRoles(): void
    {
        $c = $this->c;
        $c->section('Eigene Rollen und Punktefaktor');
        $admin = $this->user('kptest_rollen_admin', 'admin');
        $m = $this->user('kptest_rollen_m', 'member');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/admin/roles')[0] === 403, 'GET /admin/roles als Mitglied → 403');

        $this->d->actAs($admin);
        [$s, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Jugend', 'capabilities' => self::caps(['member']), 'points_factor' => 0.5]);
        $role = array_column((array) $d, null, 'label')['Kptest Jugend'] ?? [];
        $c->ok($s === 201 && ($role['points_factor'] ?? null) == 0.5, 'Rolle „Jugend“ mit Faktor 0,5 angelegt');
        $key = (string) ($role['key'] ?? '');
        [$s, $d] = $this->req('PATCH', "/members/$m/role", ['level' => $key]);
        $c->ok($s === 200 && ($d['level'] ?? '') === $key, 'Rolle zugewiesen');
        [, $d] = $this->req('POST', '/points', ['user_ids' => [$m], 'points' => 5, 'reason' => 'Kptest Faktor']);
        $c->ok(($d[0]['points'] ?? null) == 2.5 && ($d[0]['factor'] ?? null) == 0.5, 'Punkte mit Faktor gebucht: 5 × 0,5 = 2,5');
        $members = array_column((array) $this->req('GET', '/members')[1], 'points', 'id');
        $c->ok(($members[$m] ?? null) == 2.5, 'Summe mit Faktor (beide Datenbanken)');

        [$s] = $this->req('PATCH', '/admin/roles/' . $key, ['capabilities' => []]);
        $this->d->actAs($m);
        $c->ok($s === 200 && $this->req('GET', '/me/points')[0] === 403, 'Rechte entzogen → wirkt sofort');

        $this->d->actAs($admin);
        $c->ok($this->req('DELETE', '/admin/roles/' . $key)[0] === 400, 'Löschen ohne Ersatz, obwohl zugeordnet → 400');
        [$s] = $this->req('DELETE', '/admin/roles/' . $key, [], ['replacement' => 'member']);
        $this->d->actAs($m);
        $c->ok($s === 200 && $this->req('GET', '/me')[1]['level'] === 'member', 'Gelöscht, Person ist wieder Mitglied');

        // Wer Konten anlegen darf, ohne Admin zu sein: Passwörter nur von Mitgliedern mit eigenen Rechten.
        $this->d->actAs($admin);
        [, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Kontenpflege', 'capabilities' => self::caps(['member', 'view_accounts', 'create_users'])]);
        $pflege = (string) (array_column((array) $d, 'key', 'label')['Kptest Kontenpflege'] ?? '');
        $holder = $this->user('kptest_rollen_pflege', $pflege);
        $guest = $this->user('kptest_rollen_gast', 'guest');
        $boss = $this->user('kptest_rollen_leitung', $this->leitung);
        $this->d->actAs($holder);
        $c->ok($this->req('POST', "/members/$m/password")[0] === 200, 'Kontenpflege setzt Passwort eines Mitglieds zurück');
        $c->ok($this->req('POST', "/members/$guest/password")[0] === 403, 'Kontenpflege: Passwort eines Gasts → 403');
        $c->ok($this->req('POST', "/members/$boss/password")[0] === 403, 'Kontenpflege: Passwort einer Person mit mehr Rechten → 403');
        $c->ok($this->req('POST', "/members/$admin/password")[0] === 403, 'Kontenpflege: Passwort eines Admins → 403');
        $this->d->actAs($admin);
        $this->req('DELETE', '/admin/roles/' . $pflege, [], ['replacement' => 'member']);
    }

    /**
     * Zusatzrollen (Issue #66): eine Grundrolle (level) und beliebig viele eigene Rollen dazu; Rechte zusammen, kleinster
     * Punktefaktor, dieselben Regeln wie bei der Grundrolle. Gespeichert im Kern, in beiden Varianten gleich.
     */
    private function extraRoles(): void
    {
        $c = $this->c;
        $c->section('Zusatzrollen');
        $admin = $this->user('kptest_zusatz_admin', 'admin');
        $m = $this->user('kptest_zusatz_m', 'member');
        $cand = $this->user('kptest_zusatz_anw', $this->anw);
        $this->d->actAs($admin);
        [, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Zusatz Jugend', 'capabilities' => self::caps(['member']), 'points_factor' => 0.5]);
        $young = (string) (array_column((array) $d, 'key', 'label')['Kptest Zusatz Jugend'] ?? '');

        [$s, $d] = $this->req('PATCH', "/members/$m/role", ['extra_roles' => ['penalties', $young]]);
        $c->ok($s === 200 && ($d['level'] ?? '') === 'member' && ($d['extra_roles'] ?? null) === ['penalties', $young], 'Zusatzrollen vergeben, level bleibt die Grundrolle');
        $list = array_column((array) $this->req('GET', '/members')[1], 'extra_roles', 'id');
        $c->ok(($list[$m] ?? null) === ['penalties', $young], 'Mitgliederliste zeigt die Zusatzrollen');
        $c->ok(($this->req('GET', "/members/$m")[1]['extra_roles'] ?? null) === ['penalties', $young], 'Mitglied zeigt die Zusatzrollen');
        [, $d] = $this->req('POST', '/points', ['user_ids' => [$m], 'points' => 4, 'reason' => 'Kptest Zusatz']);
        $c->ok(($d[0]['factor'] ?? null) == 0.5, 'Kleinster Punktefaktor aller Rollen gilt (0,5)');
        $roles = array_column((array) ($this->req('GET', '/config')[1]['roles'] ?? []), 'extra', 'key');
        $c->ok(($roles['member'] ?? null) === false && ($roles[$young] ?? null) === true, '/config: welche Rollen Zusatzrollen sein können');

        $this->d->actAs($m);
        [, $me] = $this->req('GET', '/me');
        $c->ok(($me['level'] ?? '') === 'member' && ($me['extra_roles'] ?? null) === ['penalties', $young], '/me mit Grundrolle und Zusatzrollen');
        $c->ok(in_array('manage_penalties', (array) ($this->req('GET', '/config')[1]['user']['capabilities'] ?? []), true), 'Rechte der Zusatzrolle in /config');
        [$s] = $this->req('POST', '/penalties', ['user_ids' => [$m], 'amount_cents' => 100, 'reason' => 'Kptest Zusatz']);
        $c->ok($s === 201, 'Recht aus der Zusatzrolle wirkt (Strafen buchen)');
        $c->ok($this->req('PATCH', "/members/$cand/role", ['extra_roles' => ['events']])[0] === 403, 'Ohne „Rollen vergeben“ → 403');

        $this->d->actAs($admin);
        $c->ok($this->req('PATCH', "/members/$m/role", ['extra_roles' => ['admin']])[0] === 400, 'Admin als Zusatzrolle → 400');
        $c->ok($this->req('PATCH', "/members/$m/role", ['extra_roles' => ['member']])[0] === 400, 'Feste Rolle als Zusatzrolle → 400');
        $c->ok($this->req('PATCH', "/members/$m/role", ['extra_roles' => 'events'])[0] === 400, 'Keine Liste → 400');
        $c->ok($this->req('PATCH', "/members/$cand/role", ['extra_roles' => ['events']])[0] === 400, 'Anwärter ohne Mitgliederbereich: keine Zusatzrollen → 400');
        $c->ok($this->req('PATCH', "/members/$admin/role", ['extra_roles' => []])[0] === 400, 'Eigene Rollen nicht änderbar → 400');
        [$s, $d] = $this->req('PATCH', "/members/$cand/role", ['level' => 'member', 'extra_roles' => ['events']]);
        $c->ok($s === 200 && ($d['extra_roles'] ?? null) === ['events'], 'Grundrolle und Zusatzrollen in einem Schritt');
        [$s, $d] = $this->req('PATCH', "/members/$cand/role", ['level' => $this->anw]);
        $c->ok($s === 200 && ($d['extra_roles'] ?? null) === [], 'Grundrolle ohne Mitgliederbereich: Zusatzrollen fallen weg');

        $c->ok($this->req('DELETE', '/admin/roles/' . $young)[0] === 400, 'Rolle nur als Zusatzrolle zugeordnet: Löschen ohne Ersatz → 400');
        [$s] = $this->req('DELETE', '/admin/roles/' . $young, [], ['replacement' => 'member']);
        $c->ok($s === 200 && ($this->req('GET', "/members/$m")[1]['extra_roles'] ?? null) === ['penalties'], 'Gelöscht: als Zusatzrolle entfernt');
        [$s, $d] = $this->req('PATCH', "/members/$m/role", ['extra_roles' => []]);
        $c->ok($s === 200 && ($d['extra_roles'] ?? null) === [], 'Zusatzrollen entfernen');
    }

    /**
     * Vorschau „App als Rolle ansehen“ (Issue #63): nur für Admins, mit genau den Rechten der Rolle (ohne Zusatzrollen),
     * dieselbe Person; @public wie ohne Anmeldung; ändernde Anfragen immer 403 preview_readonly.
     */
    private function preview(): void
    {
        $c = $this->c;
        $c->section('Vorschau als Rolle');
        $admin = $this->user('kptest_vorschau_admin', 'admin');
        $m = $this->user('kptest_vorschau_m', 'member');
        $this->d->actAs($admin);
        [, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Vorschau Kasse', 'capabilities' => self::caps(['member', 'view_points', 'manage_points'])]);
        $cash = (string) (array_column((array) $d, 'key', 'label')['Kptest Vorschau Kasse'] ?? '');
        $this->req('PATCH', "/members/$m/role", ['extra_roles' => ['penalties']]);
        $pdf = base64_encode("%PDF-1.4\n%%EOF\n");
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        [, $all] = $this->req('POST', '/documents', ['title' => "Kptest Vorschau Alle $sfx", 'date' => '2026-10-01', 'file' => ['name' => 'a.pdf', 'data' => $pdf]]);
        [, $mgr] = $this->req('POST', '/documents', ['title' => "Kptest Vorschau Vorstand $sfx", 'date' => '2026-10-01', 'visibility' => 'managers', 'file' => ['name' => 'b.pdf', 'data' => $pdf]]);
        [, $d] = $this->req('GET', '/config');
        $c->ok(array_key_exists('preview', (array) $d) && $d['preview'] === null, 'Ohne Header: preview null');

        $this->d->preview('member');
        [$s, $d] = $this->req('GET', '/config');
        $caps = (array) ($d['user']['capabilities'] ?? []);
        sort($caps);
        $c->ok($s === 200 && ($d['preview']['role'] ?? '') === 'member' && is_string($d['preview']['label'] ?? null), '/config meldet die Vorschau mit Bezeichnung');
        $c->ok(($d['user']['id'] ?? 0) === $admin && ($d['user']['level'] ?? '') === 'member' && ($d['user']['extra_roles'] ?? null) === [], 'Vorschau: dieselbe Person mit der Rolle, ohne Zusatzrollen');
        $expected = \KompanieApp\Core\Auth\Roles::TEMPLATES[\KompanieApp\Core\Auth\Roles::MEMBER];
        sort($expected);
        $c->ok($caps === $expected, 'Vorschau: genau die Rechte der Rolle');
        $c->ok(($d['setupPending'] ?? null) === false, 'Vorschau: kein Einrichtungsassistent');
        [$s, $me] = $this->req('GET', '/me');
        $c->ok($s === 200 && ($me['id'] ?? 0) === $admin && ($me['level'] ?? '') === 'member', '/me: eigene Daten des Admins mit der Rolle');
        $c->ok($this->req('GET', '/admin/roles')[0] === 403, 'Vorschau: Einstellungen → 403');
        $c->ok($this->req('GET', '/members')[0] === 403, 'Vorschau: Mitgliederliste ohne Recht → 403');
        $docs = array_column((array) ($this->req('GET', '/documents')[1]['documents'] ?? []), 'url', 'title');
        $c->ok(isset($docs["Kptest Vorschau Alle $sfx"]) && !isset($docs["Kptest Vorschau Vorstand $sfx"]), 'Vorschau: Dokumente wie die Rolle');
        $c->ok(str_contains((string) ($docs["Kptest Vorschau Alle $sfx"] ?? ''), 'vorschau=member'), 'Vorschau: Adressen der Dateien tragen die Vorschau');
        [$s, $err] = $this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'Kptest Vorschau', 'push' => false]);
        $c->ok($s === 403 && ($err['code'] ?? '') === 'preview_readonly', 'Vorschau: Ändern → 403 preview_readonly');
        $c->ok(($this->req('PUT', '/me/birthday', ['month' => 5, 'day' => 4])[1]['code'] ?? '') === 'preview_readonly', 'Vorschau: eigener Geburtstag nicht änderbar');
        $c->ok(($this->req('POST', '/me/push/status', [])[1]['code'] ?? '') === 'preview_readonly', 'Vorschau: Benachrichtigungen nicht änderbar');
        $c->ok(($this->req('POST', '/me/password', ['current_password' => 'x', 'new_password' => 'y'])[1]['code'] ?? '') === 'preview_readonly', 'Vorschau: Passwort nicht änderbar');
        $c->ok(($this->req('PATCH', "/members/$m/role", ['extra_roles' => []])[1]['code'] ?? '') === 'preview_readonly', 'Vorschau: Admin-Rechte wirken auch beim Ändern nicht');

        $this->d->preview($cash);
        [, $d] = $this->req('GET', '/config');
        $c->ok(in_array('manage_points', (array) ($d['user']['capabilities'] ?? []), true) && !in_array('manage_settings', (array) ($d['user']['capabilities'] ?? []), true), 'Vorschau als eigene Rolle: deren Rechte');
        $c->ok($this->req('GET', '/members')[0] === 200, 'Vorschau als eigene Rolle: Mitgliederliste mit deren Recht');

        $this->d->preview('@public');
        [, $d] = $this->req('GET', '/config');
        $c->ok(($d['preview']['role'] ?? '') === '@public' && $d['user'] === null, 'Vorschau ohne Anmeldung: kein Benutzer');
        $c->ok($this->req('GET', '/me')[0] === 401 && $this->req('GET', '/calendar')[0] === 401, 'Vorschau ohne Anmeldung: interne Inhalte → 401');
        $c->ok($this->req('GET', '/events')[0] === 200, 'Vorschau ohne Anmeldung: öffentliche Inhalte');
        $c->ok(($this->req('POST', '/push/status', [])[1]['code'] ?? '') === 'preview_readonly', 'Vorschau ohne Anmeldung: nur ansehen');

        $this->d->preview('admin');
        [, $d] = $this->req('GET', '/config');
        $c->ok($d['preview'] === null && ($d['user']['level'] ?? '') === 'admin', 'Vorschau als Admin gibt es nicht (ignoriert)');
        $this->d->preview('gibtesnicht');
        [, $d] = $this->req('GET', '/config');
        $c->ok($d['preview'] === null && ($d['user']['level'] ?? '') === 'admin', 'Unbekannte Rolle: ignoriert');
        $c->ok(($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'Kptest Vorschau', 'push' => false])[1]['code'] ?? '') === 'preview_readonly', 'Ungültige Vorschau bleibt trotzdem nur lesend');

        $this->d->actAs($m);
        $this->d->preview('member');
        [, $d] = $this->req('GET', '/config');
        $c->ok($d['preview'] === null && in_array('manage_penalties', (array) ($d['user']['capabilities'] ?? []), true), 'Nicht-Admins: Vorschau ignoriert, eigene Rechte');
        $this->d->preview('admin');
        $c->ok($this->req('GET', '/admin/roles')[0] === 403, 'Nicht-Admins bekommen über die Vorschau keine Rechte');
        $c->ok(($this->req('POST', '/penalties', ['user_ids' => [$m], 'amount_cents' => 100, 'reason' => 'Kptest'])[1]['code'] ?? '') === 'preview_readonly', 'Nicht-Admins mit Header: nur lesend');

        $this->d->preview(null);
        $this->d->actAs($admin);
        [, $d] = $this->req('GET', '/config');
        $c->ok($d['preview'] === null && ($d['user']['level'] ?? '') === 'admin', 'Nach der Vorschau wieder Admin');
        foreach ([$all, $mgr] as $doc) {
            $this->req('DELETE', '/documents/' . ($doc['id'] ?? 0));
        }
        $this->req('PATCH', "/members/$m/role", ['extra_roles' => []]);
        $c->ok($this->req('DELETE', '/admin/roles/' . $cash)[0] === 200, 'Aufräumen');
    }

    /** Rechte einzelner Personen zusätzlich zur Rolle geben oder entziehen (über das Benutzerverzeichnis des Adapters). */
    private function rightOverrides(): void
    {
        $c = $this->c;
        $c->section('Ausnahmen bei den Rechten');
        $admin = $this->user('kptest_rechte_admin', 'admin');
        $m = $this->user('kptest_rechte_m', 'member');
        $caps = function () use ($m): array {
            $this->d->actAs($m);
            $caps = (array) ($this->req('GET', '/config')[1]['user']['capabilities'] ?? []);
            $this->d->actAs(null);
            return $caps;
        };

        $this->d->actAs($m);
        $c->ok($this->req('PUT', "/members/$m/rights", ['grant' => ['view_points', 'manage_points']])[0] === 403, 'Ohne „Rollen vergeben“ → 403');
        $this->d->actAs($admin);
        [$s, $d] = $this->req('PUT', "/members/$m/rights", ['grant' => ['view_points', 'manage_points'], 'revoke' => []]);
        $c->ok($s === 200 && ($d['grant'] ?? null) === ['view_points', 'manage_points'], 'Recht zusätzlich gegeben');
        $c->ok(in_array('manage_points', $caps(), true), 'Gilt sofort für die Person');
        $this->d->actAs($admin);
        $c->ok(($this->req('GET', "/members/$m")[1]['rights']['grant'] ?? null) === ['view_points', 'manage_points'], 'Steht bei der Person');

        $this->d->actAs($admin);
        [$s] = $this->req('PUT', "/members/$m/rights", ['grant' => [], 'revoke' => ['member']]);
        $this->d->actAs($m);
        $c->ok($s === 200 && $this->req('GET', '/me/points')[0] === 403, 'Mitgliederbereich entzogen → kein Zugriff');
        $this->d->actAs($admin);
        [$s] = $this->req('PATCH', "/members/$m/role", ['level' => 'guest']);
        [, $d] = $this->req('PATCH', "/members/$m/role", ['level' => 'member']);
        $c->ok($s === 200 && ($d['level'] ?? '') === 'member' && in_array('member', $caps(), true), 'Als Gast verfallen die Ausnahmen');
        $this->d->actAs($admin);
        $c->ok($this->req('PUT', "/members/$admin/rights", ['grant' => ['view_points', 'manage_points']])[0] === 400, 'Nicht für Admins → 400');

        // Zusatzrollen (Issue #66): Grundlage sind alle Rollen der Person.
        $this->req('PATCH', "/members/$m/role", ['extra_roles' => ['penalties']]);
        [$s, $d] = $this->req('PUT', "/members/$m/rights", ['revoke' => ['view_penalties', 'manage_penalties']]);
        $c->ok($s === 200 && ($d['revoke'] ?? null) === ['view_penalties', 'manage_penalties'] && !in_array('manage_penalties', $caps(), true), 'Recht aus einer Zusatzrolle entzogen');
        $this->d->actAs($admin);
        $this->req('PATCH', "/members/$m/role", ['extra_roles' => []]);
        $c->ok(($this->req('GET', "/members/$m")[1]['rights']['revoke'] ?? null) === [], 'Zusatzrolle weg: Ausnahme fällt weg');
    }

    /**
     * Anwärter (Issue #23) als eigene Rolle: interner Kalender ja, Mitgliederbereich nein; wer Konten anlegt, legt sie an
     * und nimmt sie auf. Dazu Reihenfolge der Rollen und Punktefaktor für Admins.
     */
    private function candidates(): void
    {
        $c = $this->c;
        $c->section('Anwärter');
        $admin = $this->user('kptest_anw_admin', 'admin');
        $cand = $this->user('kptest_anwaerter', $this->anw);
        $guest = $this->user('kptest_anw_gast', 'guest');

        // Kalender wie ein Mitglied (ohne eingerichteten Kalender ggf. 503, aber nie „keine Rechte“), sonst nichts.
        $this->d->actAs($this->m1);
        $memberCalendar = $this->req('GET', '/calendar')[0];
        $this->d->actAs($guest);
        $c->ok($this->req('GET', '/calendar')[0] === 403, 'Gast: kein interner Kalender');
        $this->d->actAs($cand);
        $c->ok($this->req('GET', '/calendar')[0] === $memberCalendar && $memberCalendar !== 403, 'Anwärter sieht den internen Kalender');
        foreach (['/me/points', '/me/penalties', '/members', "/members/{$this->m1}"] as $path) {
            $c->ok($this->req('GET', $path)[0] === 403, "Anwärter: GET $path → 403");
        }
        $c->ok($this->req('GET', '/members/details', [], ['ids' => (string) $this->m1])[0] === 403, 'Anwärter: GET /members/details → 403');
        $types = array_column((array) ($this->req('POST', '/me/push/status')[1]['types'] ?? []), 'key');
        $c->ok(in_array('events', $types, true) && !array_intersect(['points', 'penalties'], $types), 'Anwärter: Benachrichtigungen zu Terminen, nicht zu Punkten oder Strafen');
        [, $cfg] = $this->req('GET', '/config');
        $caps = (array) ($cfg['user']['capabilities'] ?? []);
        $c->ok(in_array('calendar', $caps, true) && !in_array('member', $caps, true), '/config: Recht calendar, nicht member');
        $roles = array_column((array) ($cfg['roles'] ?? []), 'label', 'key');
        $c->ok(isset($roles[$this->anw]), 'Rolle „Anwärter“ in /config');

        // Wer Konten anlegt, legt Anwärter an und nimmt sie auf – nur von Anwärter zu Mitglied.
        $this->d->actAs($admin);
        [, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Aufnahme', 'capabilities' => self::caps(['member', 'view_accounts', 'create_users'])]);
        $aufnahme = (string) (array_column((array) $d, 'key', 'label')['Kptest Aufnahme'] ?? '');
        $c->ok($this->req('POST', '/admin/roles', ['label' => 'Kptest Nur Kalender', 'capabilities' => ['calendar']])[0] === 201, 'Eigene Rolle nur mit dem Kalender');
        $c->ok($this->req('POST', '/admin/roles', ['label' => 'Kptest Ungültig', 'capabilities' => ['calendar', 'view_points', 'manage_points']])[0] === 400, 'Verwalten ohne Mitgliederbereich → 400');
        // „Intern“ (Navigation): wie der Kalender auch ohne Mitgliedschaft; jedes Recht gilt einzeln.
        [$s, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Intern', 'capabilities' => ['calendar', 'view_intern']]);
        $intern = array_column((array) $d, null, 'label')['Kptest Intern'] ?? [];
        $c->ok($s === 201 && ($intern['capabilities'] ?? null) === ['view_intern', 'calendar'], 'Eigene Rolle mit Kalender und „Intern“, ohne Mitgliederbereich');
        [, $d] = $this->req('POST', '/admin/roles', ['label' => 'Kptest Intern Mitglied', 'capabilities' => ['member', 'view_intern']]);
        $internMember = array_column((array) $d, null, 'label')['Kptest Intern Mitglied'] ?? [];
        $c->ok(($internMember['capabilities'] ?? null) === ['view_intern', 'member'], 'Mitgliedschaft schließt „Intern“ nicht ein, beide gespeichert');
        foreach ([$intern, $internMember] as $r) {
            $this->req('DELETE', '/admin/roles/' . (string) ($r['key'] ?? ''));
        }
        $holder = $this->user('kptest_anw_aufnahme', $aufnahme);
        $this->d->actAs($holder);
        [$s, $u] = $this->req('POST', '/users', ['name' => 'Kptest Anwärterin', 'level' => $this->anw]);
        if (isset($u['id'])) {
            $this->users[] = $u['id'];
        }
        $c->ok($s === 201 && ($u['level'] ?? '') === $this->anw, 'Konto als Anwärter anlegen');
        $c->ok($this->req('POST', '/users', ['name' => 'X', 'level' => 'admin'])[0] === 403, 'Neues Konto als Admin ohne Admin-Rechte → 403');
        $c->ok($this->req('POST', '/users', ['name' => 'X', 'level' => $this->leitung])[0] === 403, 'Rolle nicht für neue Konten freigegeben, ohne Rollen vergeben → 403');
        $c->ok($this->req('POST', '/users', ['name' => 'X', 'level' => 'gibtsnicht'])[0] === 400, 'Unbekannte Rolle → 400');
        $c->ok($this->req('POST', '/members/' . ($u['id'] ?? 0) . '/password')[0] === 200, 'Passwort eines Anwärters zurücksetzen');
        $list = array_column((array) $this->req('GET', '/members')[1], 'level', 'id');
        $withCand = array_column((array) $this->req('GET', '/members', [], ['candidates' => '1'])[1], 'level', 'id');
        $c->ok(!isset($list[$u['id'] ?? 0]) && ($withCand[$u['id'] ?? 0] ?? '') === $this->anw && !isset($withCand[$guest]), 'Mitgliederliste: Anwärter nur auf Wunsch, Gäste nie');
        $c->ok($this->req('POST', "/members/{$this->m2}/promote")[0] === 400, 'Mitglied „aufnehmen“ → 400');
        $c->ok($this->req('POST', "/members/$guest/promote")[0] === 400, 'Gast aufnehmen → 400');
        [$s, $d] = $this->req('POST', '/members/' . ($u['id'] ?? 0) . '/promote');
        $c->ok($s === 200 && ($d['level'] ?? '') === 'member', 'Anwärter zum Mitglied gemacht');
        $this->d->actAs($this->spiess);
        $c->ok($this->req('POST', "/members/$cand/promote")[0] === 403, 'Ohne „Mitglieder anlegen“ keine Aufnahme → 403');

        // Aus einer Rolle, die nicht dafür freigegeben ist, nimmt niemand so auf.
        $this->d->actAs($admin);
        $nur = (string) (array_column((array) $this->req('GET', '/admin/roles')[1], 'key', 'label')['Kptest Nur Kalender'] ?? '');
        $friend = $this->user('kptest_anw_freund', $nur !== '' ? $nur : 'guest');
        $this->d->actAs($holder);
        $c->ok($this->req('POST', "/members/$friend/promote")[0] === 400, 'Rolle nicht zum Aufnehmen freigegeben → 400');

        // Reihenfolge aller Rollen per Ziehen, auch der festen (z. B. Anwärter zwischen Gast und Mitglied).
        $this->d->actAs($admin);
        $before = array_column((array) $this->req('GET', '/admin/roles')[1], 'key');
        $wanted = array_values(array_merge(['guest', $this->anw, 'member'], array_diff($before, ['guest', $this->anw, 'member'])));
        [$s, $d] = $this->req('PUT', '/admin/roles/order', ['keys' => $wanted]);
        $c->ok($s === 200 && array_column((array) $d, 'key') === $wanted, 'Rollen umsortiert, auch feste');
        $c->ok(array_column((array) ($this->req('GET', '/config')[1]['roles'] ?? []), 'key') === $wanted, '/config in der neuen Reihenfolge');
        $c->ok($this->req('PUT', '/admin/roles/order', ['keys' => array_slice($wanted, 1)])[0] === 400, 'Nicht alle Rollen → 400');
        $this->req('PUT', '/admin/roles/order', ['keys' => $before]);

        // Punktefaktor auch für Admins
        [$s, $d] = $this->req('PATCH', '/admin/roles/admin', ['points_factor' => 0.5]);
        $c->ok($s === 200 && (array_column((array) $d, 'points_factor', 'key')['admin'] ?? null) == 0.5, 'Punktefaktor für Admins');
        $this->req('PATCH', '/admin/roles/admin', ['points_factor' => 1]);

        $this->req('DELETE', '/admin/roles/' . $aufnahme, [], ['replacement' => 'member']);
        if ($nur !== '') {
            $this->req('DELETE', '/admin/roles/' . $nur, [], ['replacement' => 'member']);
        }
    }

    /** Dienstgrade (Issue #9) mit Punkten: Schwellen gelten für alle, Übersicht, eigener Stand. */
    private function ranks(): void
    {
        $c = $this->c;
        $c->section('Dienstgrade');
        $admin = $this->user('kptest_rang_admin', 'admin');
        $m = $this->user('kptest_rang_m', 'member');
        $guest = $this->user('kptest_rang_gast', 'guest');
        $this->d->actAs($admin);
        // Wiederholte Läufe auf derselben Installation: frühere Testeinträge deaktivieren (vergebene lassen sich nicht löschen).
        foreach ((array) $this->req('GET', '/ranks', [], ['all' => '1'])[1] as $r) {
            if (str_starts_with((string) ($r['title'] ?? ''), 'Kptest') && ($r['active'] ?? false)) {
                $this->req('PATCH', '/ranks/' . $r['id'], ['active' => false]);
            }
        }
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        [$s, $a] = $this->req('POST', '/ranks', ['title' => "Kptest Gefreiter $sfx", 'min_points' => 10]);
        [, $b] = $this->req('POST', '/ranks', ['title' => "Kptest Unteroffizier $sfx", 'min_points' => 30]);
        $c->ok($s === 201 && ($a['min_points'] ?? null) === 10, 'Dienstgrad mit Schwelle anlegen');
        $c->ok($this->req('POST', '/ranks', ['title' => "Kptest Falsch $sfx", 'min_points' => 20])[0] === 400, 'Schwelle unter dem vorigen Dienstgrad → 400');

        $this->d->actAs($guest);
        $c->ok($this->req('GET', '/ranks')[0] === 403, 'Gast: GET /ranks → 403');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/ranks')[0] === 200, 'Mitglied: GET /ranks');
        $c->ok($this->req('PUT', "/members/$m/rank", ['rank_id' => $a['id'] ?? 0])[0] === 403, 'Mitglied befördert nicht → 403');
        $this->d->actAs($this->spiess);
        $c->ok($this->req('GET', '/promotions')[0] === 403, 'Ohne „Dienstgrade verwalten“: keine Übersicht → 403');

        $this->d->actAs($admin);
        $this->req('POST', '/points', ['user_ids' => [$m], 'points' => 5, 'reason' => 'Kptest Rang']);
        $c->ok($this->req('PUT', "/members/$m/rank", ['rank_id' => $a['id'] ?? 0])[0] === 400, 'Befördern unter der Schwelle → 400, auch als Admin');
        $this->req('POST', '/points', ['user_ids' => [$m], 'points' => 10, 'reason' => 'Kptest Rang']);
        [$s, $d] = $this->req('PUT', "/members/$m/rank", ['rank_id' => $a['id'] ?? 0, 'reason' => 'Kptest']);
        $c->ok($s === 200 && ($d['rank']['id'] ?? 0) === ($a['id'] ?? -1) && ($d['points_to_next'] ?? null) === 15, 'Befördert; noch 15 Punkte bis zum nächsten');
        $rows = array_column((array) $this->req('GET', '/promotions')[1], null, 'user_id');
        $c->ok(isset($rows[$m]) && !isset($rows[$guest]) && $rows[$m]['points_to_next'] === 15, 'Beförderungsübersicht ohne Gäste');
        $this->d->actAs($m);
        [, $me] = $this->req('GET', '/me/rank');
        $c->ok(($me['rank']['id'] ?? 0) === ($a['id'] ?? -1) && ($me['next_rank']['id'] ?? 0) === ($b['id'] ?? -1) && count((array) ($me['history'] ?? [])) === 1, 'Eigener Dienstgrad, nächster und Verlauf');

        // Abzeichen (Issue #17): hochladen und entfernen mit „Dienstgrade verwalten“, badge_url überall, wo der Dienstgrad steht
        $badge = '/ranks/' . ($a['id'] ?? 0) . '/badge';
        $png = ['name' => 'abzeichen.png', 'data' => self::pngBase64()];
        $c->ok($this->req('POST', $badge, ['file' => $png])[0] === 403, 'Mitglied lädt kein Abzeichen hoch → 403');
        $this->d->actAs($admin);
        [$s, $r] = $this->req('POST', $badge, ['file' => $png]);
        $c->ok($s === 200 && str_contains((string) ($r['badge_url'] ?? ''), 'abzeichen') && ($r['badge_type'] ?? '') === 'png' && ($r['badge_push'] ?? false) === true, 'Abzeichen (PNG) hochladen');
        $script = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $c->ok($this->req('POST', $badge, ['file' => ['name' => 'a.svg', 'data' => $script]])[0] === 400, 'SVG, von dem nach der Bereinigung nichts bleibt → 400');
        $c->ok($this->req('POST', $badge, ['file' => ['name' => 'a.png', 'data' => $script]])[0] === 400, 'Falsche Signatur → 400');
        $this->d->actAs($m);
        [, $me] = $this->req('GET', '/me/rank');
        $c->ok(($me['rank']['badge_url'] ?? null) === ($r['badge_url'] ?? '') && array_key_exists('badge_url', (array) ($me['next_rank'] ?? [])), 'Eigener Dienstgrad mit Abzeichen');
        $this->d->actAs($admin);
        [$s, $r] = $this->req('DELETE', $badge);
        $c->ok($s === 200 && array_key_exists('badge_url', (array) $r) && $r['badge_url'] === null, 'Abzeichen entfernen');

        $this->d->actAs($admin);
        foreach ([$a, $b] as $r) {
            $this->req('PATCH', '/ranks/' . ($r['id'] ?? 0), ['active' => false]);
        }
    }

    /** Kleines PNG mit transparentem Rand (Base64), für Abzeichen. */
    private static function pngBase64(): string
    {
        $im = imagecreatetruecolor(40, 20);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, (int) imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagefilledrectangle($im, 10, 5, 30, 15, (int) imagecolorallocate($im, 200, 30, 30));
        ob_start();
        imagepng($im);
        return base64_encode((string) ob_get_clean());
    }

    /** Titel (Issue #22): mehrere je Mitglied, Löschschutz, Rechte, Anzeige. */
    private function titles(): void
    {
        $c = $this->c;
        $c->section('Titel');
        $admin = $this->user('kptest_titel_admin', 'admin');
        $m = $this->user('kptest_titel_m', 'member');
        $guest = $this->user('kptest_titel_gast', 'guest');
        $this->d->actAs($admin);
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        [$s, $a] = $this->req('POST', '/titles', ['title' => "Kptest Ehrenmitglied $sfx"]);
        [, $b] = $this->req('POST', '/titles', ['title' => "Kptest Vorsitz $sfx"]);
        $c->ok($s === 201 && ($a['assigned'] ?? null) === 0, 'Titel anlegen');
        $c->ok($this->req('POST', '/titles', ['title' => "kptest ehrenmitglied $sfx"])[0] === 400, 'Doppelter Titel → 400');

        $this->d->actAs($m);
        $c->ok($this->req('GET', '/titles')[0] === 403, 'Mitglied: GET /titles → 403');
        $c->ok($this->req('PUT', "/members/$m/titles", ['title_ids' => [$a['id'] ?? 0]])[0] === 403, 'Mitglied vergibt keine Titel → 403');
        $this->d->actAs($this->spiess);
        $c->ok($this->req('GET', '/titles')[0] === 403, 'Ohne „Titel verwalten“ → 403');

        $this->d->actAs($admin);
        [$s, $d] = $this->req('PUT', "/members/$m/titles", ['title_ids' => [$b['id'] ?? 0, $a['id'] ?? 0]]);
        $c->ok($s === 200 && array_column((array) ($d['titles'] ?? []), 'id') === [$a['id'] ?? -1, $b['id'] ?? -1], 'Mehrere Titel, in der Reihenfolge der Liste');
        $c->ok($this->req('PUT', "/members/$guest/titles", ['title_ids' => [$a['id'] ?? 0]])[0] === 400, 'Gast bekommt keinen Titel → 400');
        $c->ok($this->req('DELETE', '/titles/' . ($a['id'] ?? 0))[0] === 400, 'Zugewiesenen Titel löschen → 400');
        $c->ok($this->req('PATCH', '/titles/' . ($a['id'] ?? 0), ['title' => "Kptest Ehrenkamerad $sfx"])[0] === 200, 'Zugewiesenen Titel umbenennen');
        $list = array_column((array) $this->req('GET', '/members')[1], null, 'id');
        $c->ok(array_column((array) ($list[$m]['titles'] ?? []), 'title') === ["Kptest Ehrenkamerad $sfx", "Kptest Vorsitz $sfx"], 'Titel in der Mitgliederliste');
        $c->ok(count((array) ($this->req('GET', "/members/$m")[1]['titles'] ?? [])) === 2, 'Titel in den Mitgliedsdetails');
        $this->d->actAs($m);
        $c->ok(count((array) ($this->req('GET', '/me')[1]['titles'] ?? [])) === 2, 'Eigene Titel in GET /me');

        $this->d->actAs($admin);
        $this->req('PUT', "/members/$m/titles", ['title_ids' => []]);
        $ok = true;
        foreach ([$a, $b] as $t) {
            $ok = $this->req('DELETE', '/titles/' . ($t['id'] ?? 0))[0] === 200 && $ok;
        }
        $c->ok($ok, 'Nicht mehr zugewiesene Titel löschen');
    }

    /** Anwesenheit (Issue #21): freie Liste, Status, Vorschlag für Punkte einmal je Person, eigene Anwesenheit. */
    private function attendance(): void
    {
        $c = $this->c;
        $c->section('Anwesenheit');
        $admin = $this->user('kptest_anw_admin', 'admin');
        $m = $this->user('kptest_anw_m', 'member');
        $cand = $this->user('kptest_anw_anw', $this->anw);
        $guest = $this->user('kptest_anw_gast', 'guest');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/attendance')[0] === 403, 'Mitglied: GET /attendance → 403');
        // Wer die Anwesenheit führt, sieht die Mitgliederliste der Verwaltung (wie der Knopf in der App), ohne Punkte und Strafen.
        $this->d->actAs($this->user('kptest_anw_helfer', 'attendance'));
        [$s, $list] = $this->req('GET', '/members');
        $row = array_column((array) $list, null, 'id')[$m] ?? [];
        $c->ok($s === 200 && $row !== [] && array_key_exists('points', $row) && $row['points'] === null && ($row['open_cents'] ?? null) === null, '„Anwesenheit verwalten“: Mitgliederliste ohne Punkte und Strafen');
        [$s, $d] = $this->req('GET', "/members/$m");
        $c->ok($s === 200 && ($d['points'] ?? null) === null && ($d['penalties'] ?? null) === [], '„Anwesenheit verwalten“: Details ohne Punkte und Strafen');
        $this->d->actAs($admin);
        [$s, $l] = $this->req('PUT', '/attendance', ['source' => 'free', 'title' => 'Kptest Übung', 'date' => '2026-10-19', 'entries' => [$m => 'present', $cand => 'absent']]);
        $people = array_column((array) ($l['people'] ?? []), null, 'id');
        $c->ok($s === 201 && ($l['counts'] ?? null) === ['present' => 1, 'excused' => 0, 'absent' => 1], 'Freie Liste mit Status anlegen');
        $c->ok(isset($people[$m], $people[$cand]) && !isset($people[$guest]) && $people[$cand]['member'] === false, 'Alle mit einer Rolle, ohne Gäste; Anwärter ohne Punkte');
        $id = (int) ($l['id'] ?? 0);
        $c->ok($this->req('PUT', '/attendance', ['id' => $id, 'entries' => [$guest => 'present']])[0] === 400, 'Gast eintragen → 400');
        [$s, $rows] = $this->req('POST', '/points', ['user_ids' => [$m], 'points' => 3, 'reason' => 'Kptest Übung', 'attendance_id' => $id]);
        $c->ok($s === 201 && ($rows[0]['attendance_id'] ?? null) === $id, 'Punkte aus dem Vorschlag tragen die Liste');
        $c->ok($this->req('POST', '/points', ['user_ids' => [$m], 'points' => 3, 'reason' => 'Kptest Übung', 'attendance_id' => $id])[0] === 400, 'Zweites Mal für dieselbe Liste → 400');
        $c->ok((array_column((array) ($this->req('GET', "/attendance/$id")[1]['people'] ?? []), 'booked', 'id')[$m] ?? false) === true, 'Liste zeigt, wer schon Punkte hat');
        $this->d->actAs($m);
        [, $mine] = $this->req('GET', '/me/attendance');
        $c->ok(in_array($id, array_column((array) ($mine['entries'] ?? []), 'list_id'), true), 'Eigene Anwesenheit');
        $this->d->actAs($admin);
        $c->ok($this->req('DELETE', "/attendance/$id")[0] === 200, 'Liste löschen');
    }

    /** Dokumente (Issue #2): Hochladen (Base64), Prüfung der Signatur, Sichtbarkeit, Kategorien, Rechte. */
    private function documents(): void
    {
        $c = $this->c;
        $c->section('Dokumente');
        $admin = $this->user('kptest_dok_admin', 'admin');
        $m = $this->user('kptest_dok_m', 'member');
        $pdf = base64_encode("%PDF-1.4\n%%EOF\n");
        $this->d->actAs($m);
        $c->ok($this->req('POST', '/documents', ['title' => 'Kptest', 'date' => '2026-10-01', 'file' => ['name' => 'a.pdf', 'data' => $pdf]])[0] === 403, 'Mitglied lädt nicht hoch → 403');
        $this->d->actAs($admin);
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        [, $cat] = $this->req('POST', '/document-categories', ['title' => "Kptest Protokolle $sfx"]);
        [$s, $a] = $this->req('POST', '/documents', ['title' => "Kptest Satzung $sfx", 'date' => '2026-10-01', 'category_id' => $cat['id'] ?? null, 'file' => ['name' => 'satzung.pdf', 'data' => $pdf]]);
        $c->ok($s === 201 && ($a['kind'] ?? '') === 'pdf' && str_contains((string) ($a['url'] ?? ''), 'dokument'), 'PDF hochladen');
        [, $b] = $this->req('POST', '/documents', ['title' => "Kptest Kasse $sfx", 'date' => '2026-10-01', 'visibility' => 'managers', 'file' => ['name' => 'kasse.pdf', 'data' => $pdf]]);
        $c->ok($this->req('POST', '/documents', ['title' => 'Kptest', 'date' => '2026-10-01', 'file' => ['name' => 'a.png', 'data' => $pdf]])[0] === 400, 'Falsche Signatur → 400');
        $this->d->actAs($m);
        $titles = array_column((array) ($this->req('GET', '/documents')[1]['documents'] ?? []), 'title');
        $c->ok(in_array("Kptest Satzung $sfx", $titles, true) && !in_array("Kptest Kasse $sfx", $titles, true), 'Mitglied sieht nur Dokumente für alle');
        $this->d->actAs($admin);
        $this->req('DELETE', '/document-categories/' . ($cat['id'] ?? 0));
        $list = array_column((array) ($this->req('GET', '/documents')[1]['documents'] ?? []), null, 'id');
        $c->ok(array_key_exists((int) ($a['id'] ?? 0), $list) && $list[(int) ($a['id'] ?? 0)]['category_id'] === null, 'Kategorie gelöscht → Dokument ohne Kategorie');
        $ok = true;
        foreach ([$a, $b] as $doc) {
            $ok = $this->req('DELETE', '/documents/' . ($doc['id'] ?? 0))[0] === 200 && $ok;
        }
        $c->ok($ok, 'Dokumente löschen');
    }

    /**
     * Schwarzes Brett (Issue #5): Mitglieder und Anwärter lesen, post_board schreibt; Prüfung, Ablauf bleibt beim Ändern.
     * Öffentliche Nachrichten sehen alle, auch ohne Anmeldung, interne nicht.
     */
    private function board(): void
    {
        $c = $this->c;
        $c->section('Schwarzes Brett');
        $admin = $this->user('kptest_brett_admin', 'admin');
        $m = $this->user('kptest_brett_m', 'member');
        $cand = $this->user('kptest_brett_anw', $this->anw);
        $guest = $this->user('kptest_brett_gast', 'guest');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/board')[0] === 200, 'GET /board ohne Anmeldung → 200 (nur öffentliche)');
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'Kptest'])[0] === 401, 'Ohne Anmeldung schreibt niemand → 401');
        $this->d->actAs($guest);
        $c->ok($this->req('GET', '/board')[0] === 200, 'Gast-Konto: GET /board → 200 (nur öffentliche)');
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'Kptest'])[0] === 403, 'Gast-Konto schreibt nicht → 403');
        $this->d->actAs($m);
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'Kptest'])[0] === 403, 'Mitglied ohne Recht schreibt nicht → 403');
        $c->ok($this->req('GET', '/board/history')[0] === 403, 'Mitglied ohne Recht sieht keinen Verlauf → 403');
        $this->d->actAs($admin);
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => '<p> </p>'])[0] === 400, 'Leerer Text → 400');
        $c->ok($this->req('POST', '/board', ['title' => ' ', 'text' => 'x'])[0] === 400, 'Ohne Titel → 400');
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'x', 'expires_at' => '2000-01-01T00:00:00Z'])[0] === 400, 'Enddatum in der Vergangenheit → 400');
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        $long = str_repeat('Lang ', 20000);
        [$s, $item] = $this->req('POST', '/board', ['title' => "Kptest Brett $sfx", 'text' => "<p>Kptest <b>fett</b><script>x</script></p><p>$long</p>", 'push' => false]);
        $id = (int) ($item['id'] ?? 0);
        $c->ok($s === 201 && ($item['kind'] ?? '') === 'message' && ($item['title'] ?? '') === "Kptest Brett $sfx" && str_starts_with((string) ($item['text'] ?? ''), '<p>Kptest <b>fett</b></p>') && is_string($item['expires_at'] ?? null), 'Nachricht mit Titel und formatiertem Inhalt (bereinigt)');
        $c->ok(strlen((string) ($item['text'] ?? '')) > 65535, 'Keine Längengrenze (mehr als 64 KB)');
        $c->ok(str_starts_with((string) ($item['excerpt'] ?? ''), 'Kptest fett'), 'Textauszug');
        $c->ok(((int) strtotime((string) ($item['expires_at'] ?? ''))) - ((int) strtotime((string) ($item['created_at'] ?? ''))) === 86400, 'Standard: 24 Stunden');
        $c->ok(($item['audience'] ?? '') === 'members', 'Ohne Angabe intern');
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'x', 'audience' => 'alle'])[0] === 400, 'Unbekannte Sichtbarkeit → 400');
        [$s, $pub] = $this->req('POST', '/board', ['title' => "Kptest öffentlich $sfx", 'text' => '<p>Kptest für alle</p>', 'audience' => 'public', 'push' => false, 'mail' => false]);
        $pubId = (int) ($pub['id'] ?? 0);
        $c->ok($s === 201 && ($pub['audience'] ?? '') === 'public', 'Öffentliche Nachricht');
        foreach ([$m => 'Mitglied', $cand => 'Anwärter'] as $who => $label) {
            $this->d->actAs($who);
            [$s, $d] = $this->req('GET', '/board');
            $ids = array_column((array) ($d['items'] ?? []), 'id');
            $c->ok($s === 200 && in_array($id, $ids, true) && in_array($pubId, $ids, true), "$label sieht interne und öffentliche Nachricht");
        }
        foreach ([[null, 'Ohne Anmeldung'], [$guest, 'Gast-Konto']] as [$who, $label]) {
            $this->d->actAs($who);
            [$s, $d] = $this->req('GET', '/board');
            $byId = array_column((array) ($d['items'] ?? []), null, 'id');
            $c->ok($s === 200 && isset($byId[$pubId]) && !isset($byId[$id]), "$label: nur die öffentliche Nachricht");
            $c->ok(isset($byId[$pubId]) && !array_key_exists('last_edit', $byId[$pubId]) && !array_key_exists('mail', $byId[$pubId]), "$label: ohne Angaben für Schreibende");
        }
        // Einzeln: nur die ausgewählte Person (und post_board)
        $this->d->actAs($admin);
        [$s, $opts] = $this->req('GET', '/board/audiences');
        $c->ok($s === 200 && in_array($cand, array_column((array) ($opts['people'] ?? []), 'id'), true) && !in_array($guest, array_column((array) ($opts['people'] ?? []), 'id'), true), 'Auswahl Einzeln: wer das Brett liest, ohne Gäste');
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'x', 'audience' => 'person', 'audience_ids' => []])[0] === 400, 'Einzeln ohne Auswahl → 400');
        $c->ok($this->req('POST', '/board', ['title' => 'Kptest', 'text' => 'x', 'audience' => 'person', 'audience_ids' => [$guest]])[0] === 400, 'Einzeln für Gast-Konto → 400');
        [$s, $one] = $this->req('POST', '/board', ['title' => "Kptest einzeln $sfx", 'text' => '<p>Kptest nur du</p>', 'audience' => 'person', 'audience_ids' => [$cand], 'push' => false, 'mail' => false]);
        $oneId = (int) ($one['id'] ?? 0);
        $c->ok($s === 201 && ($one['audience'] ?? '') === 'person' && ($one['audience_ids'] ?? null) === [$cand], 'Nachricht für eine Person');
        foreach ([[$cand, true, 'Ausgewählte Person'], [$m, false, 'Anderes Mitglied'], [null, false, 'Ohne Anmeldung'], [$admin, true, 'post_board']] as [$who, $sees, $label]) {
            $this->d->actAs($who);
            [, $d] = $this->req('GET', '/board');
            $c->ok(in_array($oneId, array_column((array) ($d['items'] ?? []), 'id'), true) === $sees, "Einzeln: $label " . ($sees ? 'sieht sie' : 'sieht sie nicht'));
        }
        $this->d->actAs($admin);
        $this->req('DELETE', "/board/$oneId");
        // Blöcke: nur für Mitglieder fehlen bei öffentlichen Nachrichten ohne Anmeldung
        [$s, $d] = $this->req('PATCH', "/board/$pubId", ['blocks' => [
            ['type' => 'text', 'html' => '<p>Kptest für alle</p>'],
            ['type' => 'countdown', 'source' => 'date', 'date' => '2099-01-01'],
            ['type' => 'text', 'audience' => 'members', 'html' => '<p>Kptest intern</p>'],
        ]]);
        $c->ok($s === 200 && array_column((array) ($d['blocks'] ?? []), 'type') === ['text', 'countdown', 'text'] && ($d['text'] ?? '') === '<p>Kptest für alle</p>', 'Nachricht aus Blöcken speichern');
        $this->d->actAs(null);
        $byId = array_column((array) ($this->req('GET', '/board')[1]['items'] ?? []), null, 'id');
        $c->ok(array_column((array) ($byId[$pubId]['blocks'] ?? []), 'type') === ['text', 'countdown'], 'Brett ohne Anmeldung ohne Block nur für Mitglieder');
        $this->d->actAs($admin);
        $c->ok($this->req('PATCH', "/board/$pubId", ['blocks' => [['type' => 'text', 'html' => '<p></p>']]])[0] === 400, 'Nachricht nur aus leeren Blöcken → 400');
        [$s, $edited] = $this->req('PATCH', "/board/$pubId", ['audience' => 'members']);
        $c->ok($s === 200 && ($edited['audience'] ?? '') === 'members', 'Sichtbarkeit geändert');
        $this->d->actAs(null);
        [, $d] = $this->req('GET', '/board');
        $c->ok(!in_array($pubId, array_column((array) ($d['items'] ?? []), 'id'), true), 'Wieder intern: ohne Anmeldung nicht mehr sichtbar');
        $this->d->actAs($admin);
        $this->req('DELETE', "/board/$pubId");
        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 40 * 86400);
        [$s, $edited] = $this->req('PATCH', "/board/$id", ['expires_at' => $future]);
        $c->ok($s === 200 && strtotime((string) ($edited['expires_at'] ?? '')) === strtotime($future) && ($edited['updated_at'] ?? null) === ($item['updated_at'] ?? ''), 'Enddatum verlängert (ohne Obergrenze), updated_at bleibt');
        [$s, $edited] = $this->req('PATCH', "/board/$id", ['title' => "Kptest Brett $sfx geändert", 'text' => '<p>geändert</p>']);
        $c->ok($s === 200 && ($edited['title'] ?? '') === "Kptest Brett $sfx geändert" && ($edited['text'] ?? '') === '<p>geändert</p>', 'Titel und Inhalt geändert');
        [$s, $h] = $this->req('GET', "/board/$id/history");
        $c->ok($s === 200 && array_column((array) ($h['revisions'] ?? []), 'action') === ['created', 'expires', 'title', 'content'], 'Verlauf mit allen Änderungen');
        // Dateianhänge: jeder Dateityp, hinzufügen und entfernen mit Verlauf
        $this->d->actAs($m);
        $c->ok($this->req('POST', '/attachments', ['file' => ['name' => 'x.txt', 'data' => base64_encode('x')]])[0] === 403, 'Anhang hochladen ohne post_board/send_mail → 403');
        $this->d->actAs($admin);
        [$s, $att] = $this->req('POST', '/attachments', ['file' => ['name' => "Kptest $sfx.zip", 'data' => base64_encode("PK\x05\x06" . str_repeat("\0", 18))]]);
        $c->ok($s === 201 && ($att['name'] ?? '') === "Kptest $sfx.zip" && ($att['mime'] ?? '') === 'application/zip' && ($att['size'] ?? 0) === 22, 'Anhang hochgeladen');
        [$s, $edited] = $this->req('PATCH', "/board/$id", ['attachments' => [$att['uid'] ?? '']]);
        $c->ok($s === 200 && array_column((array) ($edited['attachments'] ?? []), 'name') === ["Kptest $sfx.zip"], 'Anhang an die Nachricht');
        $this->d->actAs($cand);
        [, $d] = $this->req('GET', '/board');
        $listed = array_column((array) ($d['items'] ?? []), null, 'id')[$id] ?? [];
        $c->ok(array_column((array) ($listed['attachments'] ?? []), 'uid') === [$att['uid'] ?? ''], 'Anwärter sieht den Anhang');
        $this->d->actAs($admin);
        [$s, $edited] = $this->req('PATCH', "/board/$id", ['attachments' => []]);
        [, $h] = $this->req('GET', "/board/$id/history");
        $c->ok($s === 200 && ($edited['attachments'] ?? null) === [] && in_array('attachments', array_column((array) ($h['revisions'] ?? []), 'action'), true), 'Anhang entfernt, im Verlauf');
        [$s, $mail] = $this->req('GET', '/board/mail');
        $c->ok($s === 200 && isset($mail['available'], $mail['recipients']), 'Haken „E-Mail senden“: Stand des Mailversands');
        [$s, $sig] = $this->req('PUT', '/me/signature', ['content' => "<p>Gruß $sfx</p>"]);
        $c->ok($s === 200 && ($sig['signature']['content'] ?? '') === "<p>Gruß $sfx</p>", 'Signatur einrichten');
        [$s, $d] = $this->req('DELETE', '/me/signature');
        $c->ok($s === 200 && array_key_exists('signature', (array) $d) && $d['signature'] === null, 'Signatur löschen');
        $this->d->actAs($cand);
        $c->ok($this->req('GET', '/me/signature')[0] === 200 && $this->req('GET', '/me/mail')[0] === 200, 'Anwärter: Signatur und Mail-Einstellung');
        $this->d->actAs($admin);
        // Umfragen brauchen das Schwarze Brett: beide zusammen aus- und wieder einschalten.
        $c->ok($this->req('PUT', '/admin/features', ['board' => false])[0] === 400, 'Brett aus, solange Umfragen an sind → 400');
        $this->req('PUT', '/admin/features', ['board' => false, 'polls' => false]);
        [$s, $d] = $this->req('GET', '/board');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->req('PUT', '/admin/features', ['board' => true, 'polls' => true]);
        $c->ok($this->req('DELETE', "/board/$id")[0] === 200, 'Vorzeitig löschen');
        $c->ok($this->req('DELETE', "/board/$id")[0] === 404, 'Gelöschte Nachricht → 404');
        [$s, $ended] = $this->req('GET', '/board/history');
        $byId = array_column((array) ($ended['items'] ?? []), null, 'id');
        $c->ok($s === 200 && is_string($byId[$id]['deleted_at'] ?? null) && is_string($byId[$id]['deleted_by_name'] ?? null), 'Gelöschte Nachricht im Verlauf (wer, wann)');
    }

    /**
     * Umfragen (Issue #4): Mitglieder antworten, manage_polls verwaltet; Prüfung, Sichtbarkeit, Anonymität, fest nach der
     * ersten Antwort, Ende, Konto löschen entfernt die Antworten, am Brett nur laufende.
     */
    private function polls(): void
    {
        $c = $this->c;
        $c->section('Umfragen');
        $admin = $this->user('kptest_umfrage_admin', 'admin');
        $m = $this->user('kptest_umfrage_m', 'member');
        $m2 = $this->user('kptest_umfrage_m2', 'member');
        $cand = $this->user('kptest_umfrage_anw', $this->anw);
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/polls')[0] === 401, 'GET /polls ohne Anmeldung → 401');
        $this->d->actAs($cand);
        $c->ok($this->req('GET', '/polls')[0] === 403, 'Anwärter: GET /polls → 403');
        $this->d->actAs($m);
        $c->ok($this->req('POST', '/polls', ['title' => 'x', 'type' => 'text'])[0] === 403, 'Mitglied legt keine Umfrage an → 403');
        $this->d->actAs($admin);
        $c->ok($this->req('POST', '/polls', ['title' => 'Kptest', 'type' => 'single', 'options' => ['nur eine']])[0] === 400, 'Eine Möglichkeit → 400');
        $c->ok($this->req('POST', '/polls', ['title' => 'Kptest', 'type' => 'single', 'options' => ['A', 'B'], 'ends_at' => '2000-01-01T10:00'])[0] === 400, 'Ende in der Vergangenheit → 400');
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        $end = gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 86400);
        [$s, $poll] = $this->req('POST', '/polls', ['title' => "Kptest Umfrage $sfx", 'type' => 'single', 'options' => ['Ja', 'Nein'], 'anonymous' => true, 'results' => 'after_vote', 'ends_at' => $end]);
        $id = (int) ($poll['id'] ?? 0);
        $opts = array_column((array) ($poll['options'] ?? []), 'id', 'title');
        $c->ok($s === 201 && ($poll['status'] ?? '') === 'running' && ($poll['anonymous'] ?? null) === true && count($opts) === 2, 'Anonyme Umfrage anlegen');
        $c->ok(($poll['ends_at'] ?? null) !== null && (int) strtotime((string) $poll['ends_at']) === (int) strtotime($end), 'Ende in UTC');

        $this->d->actAs($m);
        [$s, $d] = $this->req('GET', '/board');
        $item = array_values(array_filter((array) ($d['items'] ?? []), static fn (mixed $i): bool => is_array($i) && ($i['kind'] ?? '') === 'poll' && ($i['id'] ?? 0) === $id))[0] ?? null;
        $c->ok($s === 200 && is_array($item) && ($item['has_voted'] ?? null) === false, 'Laufende Umfrage steht am Brett (noch nicht beantwortet)');
        [$s, $d] = $this->req('GET', "/polls/$id");
        $c->ok($s === 200 && ($d['results_visible'] ?? null) === false, 'after_vote: vor der Antwort keine Ergebnisse');
        $c->ok($this->req('PUT', "/polls/$id/vote", ['option_ids' => [$opts['Ja'] ?? 0, $opts['Nein'] ?? 0]])[0] === 400, 'Zwei Antworten bei Einfachauswahl → 400');
        $c->ok($this->req('PUT', "/polls/$id/vote", ['option_ids' => [999999]])[0] === 400, 'Fremde Möglichkeit → 400');
        [$s, $d] = $this->req('PUT', "/polls/$id/vote", ['option_ids' => [$opts['Ja'] ?? 0]]);
        $c->ok($s === 200 && ($d['has_voted'] ?? null) === true && ($d['results_visible'] ?? null) === true, 'Antworten, danach Ergebnisse sichtbar');
        [$s, $d] = $this->req('PUT', "/polls/$id/vote", ['option_ids' => [$opts['Nein'] ?? 0]]);
        $this->d->actAs($m2);
        $this->req('PUT', "/polls/$id/vote", ['option_ids' => [$opts['Nein'] ?? 0]]);
        [$s, $d] = $this->req('GET', "/polls/$id");
        $counts = array_column((array) ($d['results_data']['options'] ?? []), 'count', 'title');
        $c->ok($counts === ['Ja' => 0, 'Nein' => 2] && ($d['results_data']['voters'] ?? 0) === 2, 'Antwort geändert: Summen stimmen');
        $json = (string) json_encode([$d, $this->req('GET', '/polls')[1]]);
        $c->ok(!str_contains($json, 'kptest_umfrage') && !str_contains($json, '"names"') && !str_contains($json, '"user_id"'), 'Anonym: keine Namen oder IDs in den Antworten');

        $this->d->actAs($admin);
        $c->ok($this->req('PATCH', "/polls/$id", ['anonymous' => false])[0] === 400, 'Anonymität nach der ersten Antwort ändern → 400');
        $c->ok($this->req('PATCH', "/polls/$id", ['results' => 'managers'])[0] === 400, 'Sichtbarkeit nach der ersten Antwort ändern → 400');

        // Konto gelöscht: auch die anonyme Antwort verschwindet (über das Pseudonym).
        $c->ok($this->req('DELETE', "/members/$m2")[0] === 200, 'Konto der zweiten Person aus der App entfernen');
        [$s, $d] = $this->req('GET', "/polls/$id");
        $c->ok(($d['results_data']['voters'] ?? null) === 1 && array_column((array) ($d['results_data']['options'] ?? []), 'count', 'title') === ['Ja' => 0, 'Nein' => 1], 'Konto gelöscht: Teilnahme und Antwort entfernt');

        [$s, $d] = $this->req('POST', "/polls/$id/close");
        $c->ok($s === 200 && ($d['status'] ?? '') === 'ended', 'Vorzeitig beenden');
        $this->d->actAs($m);
        $c->ok($this->req('PUT', "/polls/$id/vote", ['option_ids' => [$opts['Ja'] ?? 0]])[0] === 400, 'Nach dem Ende ändern → 400');
        $c->ok($this->req('DELETE', "/polls/$id/vote")[0] === 400, 'Nach dem Ende zurückziehen → 400');
        [$s, $d] = $this->req('GET', '/board');
        $c->ok(!in_array($id, array_column(array_filter((array) ($d['items'] ?? []), static fn (mixed $i): bool => is_array($i) && ($i['kind'] ?? '') === 'poll'), 'id'), true), 'Beendete Umfrage nicht mehr am Brett');

        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['polls' => false]);
        [$s, $d] = $this->req('GET', '/polls');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->req('PUT', '/admin/features', ['polls' => true]);
        $c->ok($this->req('DELETE', "/polls/$id")[0] === 200, 'Umfrage löschen');
        $c->ok($this->req('GET', "/polls/$id")[0] === 404, 'Gelöschte Umfrage → 404');
    }

    /**
     * Geburtstage (Issue #1): eigener mit Schaltern, Pflege durch create_users (ohne die Schalter), nur Mitglieder sehen,
     * nie das Geburtsjahr, Konto löschen entfernt den Geburtstag, Bereich aus → 403.
     */
    /**
     * Mitgliederliste (Bereich directory, Issue #112: öffentlich): nur Namen, Fotos, Dienstgrade und Titel; Geburtstag und
     * Eintrittsjahr nur, soweit die Person sie zeigt (nicht, nur Mitgliedern, allen).
     */
    private function directory(): void
    {
        $c = $this->c;
        $c->section('Mitgliederliste für alle');
        $admin = $this->user('kptest_liste_admin', 'admin');
        $m = $this->user('kptest_liste_m', 'member');
        $cand = $this->user('kptest_liste_anw', $this->anw);
        $guest = $this->user('kptest_liste_gast', 'guest');
        foreach ([$m => 'Mitglied', $cand => 'Anwärter', $guest => 'Gast-Konto', 0 => 'Ohne Anmeldung'] as $who => $label) {
            $this->d->actAs($who === 0 ? null : $who);
            [$s, $d] = $this->req('GET', '/directory');
            $ids = array_column((array) $d, 'id');
            $c->ok($s === 200 && in_array($m, $ids, true) && in_array($cand, $ids, true) && !in_array($guest, $ids, true), "$label sieht Mitglieder und Anwärter, keine Gäste");
        }
        $entry = array_values(array_filter((array) $d, static fn (mixed $e): bool => is_array($e) && ($e['id'] ?? 0) === $m))[0] ?? [];
        $c->ok(is_string($entry['name'] ?? null) && array_key_exists('photo_url', $entry) && array_key_exists('rank_title', $entry) && is_array($entry['titles'] ?? null), 'Name, Foto, Dienstgrad und Titel');
        $c->ok(array_intersect(['level', 'extra_roles', 'member', 'points', 'open_cents', 'email', 'login'], array_keys($entry)) === [], 'Keine Rollen, Punkte, Strafen oder Kontodaten');
        $byId = array_column((array) $d, null, 'id');
        $c->ok(array_key_exists('candidate_role', $entry) && $entry['candidate_role'] === null && is_string($byId[$cand]['candidate_role'] ?? null), 'Rollenname nur bei Anwärtern');
        $c->ok(array_key_exists('birthday', $entry) && $entry['birthday'] === null && array_key_exists('join_year', $entry) && $entry['join_year'] === null, 'Geburtstag und Eintrittsjahr: ohne Eintrag null');

        // Geburtstag auf der Seite der Person: wählt nur sie selbst; den Eintritt trägt die Verwaltung ein, alle sehen ihn
        $this->d->actAs($m);
        $c->ok($this->req('PUT', '/me/birthday', ['month' => 3, 'day' => 12, 'profile' => 'alle'])[0] === 400, 'Ungültige Anzeige → 400');
        [$s, $d] = $this->req('PUT', '/me/birthday', ['month' => 3, 'day' => 12, 'year' => 1988, 'show_age' => true, 'profile' => 'public']);
        $c->ok($s === 200 && ($d['birthday']['profile'] ?? null) === 'public', 'Geburtstag allen zeigen');
        $this->d->actAs($admin);
        $c->ok($this->req('PUT', "/members/$m/join-year", ['year' => (int) gmdate('Y') + 1])[0] === 400, 'Eintrittsjahr in der Zukunft → 400');
        $c->ok($this->req('PUT', "/members/$m/join-year", ['year' => 1799])[0] === 400, 'Eintrittsjahr vor 1800 → 400');
        [$s, $d] = $this->req('PUT', "/members/$m/join-year", ['year' => 2005]);
        $c->ok($s === 200 && ($d['join_year'] ?? null) === ['year' => 2005, 'date' => '2005'], 'Eintrittsjahr eintragen');
        $this->d->actAs($m);
        // Den eigenen Eintritt nur ansehen. Die Routen zum Ändern gibt es nicht: WordPress antwortet mit 404, die
        // eigenständige Version mit 405.
        foreach (['PUT', 'DELETE'] as $method) {
            $c->ok(in_array($this->req($method, '/me/join-year', ['year' => 2006])[0], [404, 405], true), "Eigenen Eintritt nicht selbst ändern oder entfernen ({$method})");
        }
        $c->ok(($this->req('GET', '/me/join-year')[1]['join_year'] ?? null) === ['year' => 2005, 'date' => '2005'], 'Eigener Eintritt unverändert');
        $this->d->actAs($admin);
        [$s, $d] = $this->req('PUT', "/members/$m/join-year", ['year' => 2004, 'profile' => 'public']);
        $c->ok($s === 200 && ($d['join_year'] ?? null) === ['year' => 2004, 'date' => '2004'], 'Verwaltung ändert das Jahr, profile älterer Apps zählt nicht');
        [$s, $d] = $this->req('GET', "/members/$m");
        $c->ok($s === 200 && ($d['join_year'] ?? null) === ['year' => 2004, 'date' => '2004'], 'Mitgliedsdetails mit Eintrittsjahr');
        [$s, $d] = $this->req('PUT', "/members/$m/join-year", ['date' => '12.03.2004']);
        $c->ok($s === 200 && ($d['join_year'] ?? null) === ['year' => 2004, 'date' => '2004-03-12'], 'Eintritt mit Tag und Monat');
        $c->ok($this->req('PUT', "/members/$m/join-year", ['date' => '30.02.2004'])[0] === 400, 'Eintritt an einem Tag, den es nicht gibt → 400');
        $listed = static fn (mixed $d): array => array_values(array_filter((array) $d, static fn (mixed $e): bool => is_array($e) && ($e['id'] ?? 0) === $m))[0] ?? [];
        [$s, $d] = $this->req('GET', '/members');
        $c->ok($s === 200 && ($listed($d)['joined_on'] ?? null) === '2004-03-12', 'Mitgliederliste der Verwaltung mit Eintritt');
        $this->d->actAs($this->user('kptest_liste_punkte', 'points'));
        [$s, $d] = $this->req('GET', '/members');
        $c->ok($s === 200 && ($listed($d)['joined_on'] ?? null) === '2004-03-12', 'Eintritt auch ohne view_accounts');
        [$s, $d] = $this->req('GET', "/members/$m");
        $c->ok($s === 200 && ($d['join_year'] ?? null) === ['year' => 2004, 'date' => '2004-03-12'], 'Ohne view_accounts Eintritt in den Details');
        $this->d->actAs($cand);
        $c->ok($this->req('PUT', "/members/$m/join-year", ['year' => 2000])[0] === 403, 'Ohne create_users kein fremdes Eintrittsjahr → 403');
        $byViewer = function (?int $viewer) use ($m): array {
            $this->d->actAs($viewer);
            [, $d] = $this->req('GET', '/directory');
            return array_values(array_filter((array) $d, static fn (mixed $e): bool => is_array($e) && ($e['id'] ?? 0) === $m))[0] ?? [];
        };
        $public = $byViewer(null);
        $age = (int) gmdate('Y') - 1988 - (gmdate('m-d') < '03-12' ? 1 : 0);
        $c->ok(($public['birthday']['month'] ?? null) === 3 && ($public['birthday']['day'] ?? null) === 12 && ($public['birthday']['year'] ?? null) === 1988 && in_array($public['birthday']['age'] ?? null, [$age - 1, $age, $age + 1], true), 'Ohne Anmeldung: Geburtstag mit Jahr und Alter');
        $c->ok(($public['join_year'] ?? null) === 2004 && ($public['join_date'] ?? null) === '2004-03-12', 'Ohne Anmeldung: Eintritt zu sehen');
        $c->ok(($byViewer($cand)['join_year'] ?? null) === 2004, 'Anwärter sieht das Eintrittsjahr');
        $c->ok(($byViewer($m)['join_year'] ?? null) === 2004, 'Mitglied sieht das Eintrittsjahr');
        $this->d->actAs($m);
        $this->req('PUT', '/me/birthday', ['month' => 3, 'day' => 12, 'show_age' => false]);
        $b = $byViewer(null)['birthday'] ?? [];
        $c->ok(($b['month'] ?? null) === 3 && array_key_exists('year', $b) && $b['year'] === null && $b['age'] === null, 'Ohne „Alter anzeigen“: nur Tag und Monat');
        $this->d->actAs($m);
        $this->req('PUT', '/me/birthday', ['month' => 3, 'day' => 12, 'profile' => 'none']);
        $own = $byViewer($m);
        $c->ok(array_key_exists('birthday', $own) && $own['birthday'] === null, 'Nicht zeigen: auch Mitglieder sehen den Geburtstag dort nicht');
        $this->d->actAs($m);
        $this->req('DELETE', '/me/birthday');
        $this->d->actAs($admin);
        $c->ok($this->req('PUT', "/members/$m/join-year", ['year' => 2004])[0] === 200 && $this->req('DELETE', "/members/$m/join-year")[0] === 200, 'Verwaltung trägt Eintrittsjahr ein und entfernt es');
        $this->d->actAs($m);
        [$s, $d] = $this->req('GET', '/me/join-year');
        $c->ok($s === 200 && array_key_exists('join_year', (array) $d) && $d['join_year'] === null, 'Danach kein Eintrittsjahr');
        $this->d->actAs(null);
        [$s, $d] = $this->req('GET', '/directory/counts');
        $groups = array_column((array) $d, 'count', 'group');
        $c->ok($s === 200 && ($groups['member'] ?? 0) >= 1 && ($groups[$this->anw] ?? 0) >= 1 && !isset($groups['guest']), 'GET /directory/counts: Anzahl je Gruppe, ohne Gäste');
        $c->ok(array_filter((array) $d, static fn (mixed $e): bool => array_keys((array) $e) !== ['group', 'count']) === [], 'Zähler: nur Gruppe und Anzahl');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/directory/counts')[0] === 200, 'Ohne Anmeldung: GET /directory/counts → 200 (öffentlich wie die Liste)');

        // „Für Gäste ausblenden“: Gäste sehen die Person nicht, die Kompanie schon
        $inList = function (?int $viewer) use ($m): bool {
            $this->d->actAs($viewer);
            return in_array($m, array_column((array) $this->req('GET', '/directory')[1], 'id'), true);
        };
        $total = function (): int {
            $this->d->actAs(null);
            return (int) array_sum(array_column((array) $this->req('GET', '/directory/counts')[1], 'count'));
        };
        $before = $total();
        $this->d->actAs($m);
        $c->ok($this->req('PUT', "/members/$m/guest-hidden", ['hidden' => true])[0] === 403, 'Sich selbst für Gäste ausblenden: nur die Verwaltung → 403');
        $this->d->actAs($admin);
        $c->ok($this->req('PUT', "/members/$m/guest-hidden", [])[0] === 400, 'Für Gäste ausblenden ohne Angabe → 400');
        [$s, $d] = $this->req('PUT', "/members/$m/guest-hidden", ['hidden' => true]);
        $c->ok($s === 200 && $d === ['guest_hidden' => true], 'Verwaltung blendet eine Person für Gäste aus');
        $c->ok(($this->req('GET', "/members/$m")[1]['guest_hidden'] ?? null) === true && ($listed($this->req('GET', '/members')[1])['guest_hidden'] ?? null) === true, 'Verwaltung sieht den Haken beim Mitglied und in der Liste');
        $c->ok(!$inList(null) && !$inList($guest), 'Ausgeblendet: ohne Anmeldung und für Gast-Konten nicht in der Liste');
        $c->ok($inList($m) && $inList($cand) && $inList($admin), 'Mitglieder, Anwärter und Verwaltung sehen die Person weiter');
        $c->ok($total() === $before - 1, 'Zähler ohne Anmeldung ohne die ausgeblendete Person');
        $this->d->actAs($admin);
        [$s, $d] = $this->req('PUT', '/members/guest-hidden', ['ids' => [$m, $cand], 'hidden' => false]);
        $c->ok($s === 200 && $d === ['updated' => 2] && $inList(null), 'Mehrere auf einmal wieder zeigen');
        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['directory' => false]);
        $this->d->actAs(null);
        [$s, $d] = $this->req('GET', '/directory');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['directory' => true]);
    }

    /**
     * Ämter (Issue #112): öffentlich lesen, Pflege mit manage_offices, Amtszeiten mit Konten und freien Namen, verknüpfter
     * Titel folgt den laufenden Amtszeiten, gelöschtes Konto bleibt mit Namen stehen, Bereich aus → 403.
     */
    private function offices(): void
    {
        $c = $this->c;
        $c->section('Ämter');
        $admin = $this->user('kptest_amt_admin', 'admin');
        $m = $this->user('kptest_amt_m', 'member');
        $gone = $this->user('kptest_amt_weg', 'member');
        $this->d->actAs($m);
        $c->ok($this->req('POST', '/office-groups', ['title' => 'Kptest Verein'])[0] === 403, 'Pflege ohne manage_offices → 403');
        $this->d->actAs(null);
        $c->ok($this->req('POST', '/offices', ['title' => 'Kptest'])[0] === 401, 'Pflege ohne Anmeldung → 401');

        $this->d->actAs($admin);
        [$s, $group] = $this->req('POST', '/office-groups', ['title' => 'Kptest Verein']);
        $c->ok($s === 201 && is_int($group['id'] ?? null), 'Gruppe anlegen → 201');
        [$s, $office] = $this->req('POST', '/offices', ['title' => 'Kptest Vorsitz', 'group_id' => $group['id'] ?? null]);
        $c->ok($s === 201 && ($office['group_id'] ?? null) === ($group['id'] ?? 0) && ($office['singular'] ?? null) === '', 'Amt anlegen → 201');
        $oid = (int) ($office['id'] ?? 0);
        [$s, $d] = $this->req('PATCH', "/offices/$oid", ['singular' => 'Kptest Vorsitzender']);
        $c->ok($s === 200 && ($d['singular'] ?? '') === 'Kptest Vorsitzender', 'Einzahl des Amts setzen');
        [$s, $title] = $this->req('POST', '/titles', ['title' => 'Kptest Vorsitz']);
        $tid = (int) ($title['id'] ?? 0);
        [$s, $d] = $this->req('POST', "/offices/$oid/terms", ['start_year' => 1980, 'end_year' => 1990, 'holders' => [['name' => 'Kptest Früher']]]);
        $c->ok($s === 201 && ($d['current'] ?? null) === false && ($d['honor'] ?? null) === false, 'Amtszeit mit freiem Namen (ohne Ehrung)');
        [$s, $d] = $this->req('POST', "/offices/$oid/terms", ['kind' => 'point', 'start_year' => 1985, 'honor' => true, 'holders' => [['name' => 'Kptest Geehrt']]]);
        $c->ok($s === 201 && ($d['honor'] ?? null) === true && ($d['kind'] ?? '') === 'point', 'Einzelnes Jahr mit Haken „Ehrung“ (Issue #180)');
        $honorId = (int) ($d['id'] ?? 0);
        [$s, $d] = $this->req('PATCH', "/office-terms/$honorId", ['honor' => false]);
        $c->ok($s === 200 && ($d['honor'] ?? null) === false && $this->req('DELETE', "/office-terms/$honorId")[0] === 200, 'Ehrung abwählen, Amtszeit löschen');
        [$s, $d] = $this->req('POST', "/offices/$oid/terms", ['start_year' => 2020, 'holders' => [['user_id' => $m], ['user_id' => $gone]]]);
        $termId = (int) ($d['id'] ?? 0);
        $c->ok($s === 201 && ($d['current'] ?? null) === true && array_column($d['holders'] ?? [], 'user_id') === [$m, $gone], 'Laufende Amtszeit mit zwei Konten');
        $c->ok($this->req('POST', "/offices/$oid/terms", ['start_year' => 2000, 'end_year' => 1999, 'holders' => [['name' => 'X']]])[0] === 400, 'Ende vor Beginn → 400');
        [$s, $d] = $this->req('GET', "/offices/$oid/title-preview", [], ['title_id' => (string) $tid]);
        $c->ok($s === 200 && count($d['add'] ?? []) === 2 && ($d['remove'] ?? null) === [], 'Vorschau der Verknüpfung: zwei bekommen den Titel');
        [$s, $d] = $this->req('PATCH', "/offices/$oid", ['title_id' => $tid]);
        $c->ok($s === 200 && ($d['title_id'] ?? null) === $tid, 'Amt mit Titel verknüpfen');
        [, $d] = $this->req('GET', "/members/$m");
        $c->ok(in_array($tid, array_column($d['titles'] ?? [], 'id'), true), 'Laufende Amtszeit vergibt den Titel');
        $c->ok($this->req('PUT', "/members/$m/titles", ['title_ids' => []])[0] === 400, 'Verknüpften Titel nicht von Hand entziehen → 400');

        $this->d->actAs(null);
        [$s, $d] = $this->req('GET', '/offices');
        $o = array_values(array_filter((array) ($d['offices'] ?? []), static fn (mixed $x): bool => is_array($x) && ($x['id'] ?? 0) === $oid))[0] ?? [];
        $c->ok($s === 200 && count($o['terms'] ?? []) === 2 && ($o['terms'][0]['current'] ?? null) === true, 'Öffentlich lesbar, laufende Amtszeit zuerst');
        $holder = $o['terms'][0]['holders'][0] ?? [];
        $c->ok(($holder['user_id'] ?? null) === $m && array_key_exists('photo_url', $holder) && !array_key_exists('title_id', $o), 'Personen der Mitgliederliste mit Konto und Foto, ohne Pflegeangaben');

        $this->d->actAs($admin);
        [$s] = $this->req('DELETE', "/members/$gone");
        [, $d] = $this->req('GET', '/offices');
        $o = array_values(array_filter((array) ($d['offices'] ?? []), static fn (mixed $x): bool => is_array($x) && ($x['id'] ?? 0) === $oid))[0] ?? [];
        $kept = $o['terms'][0]['holders'][1] ?? [];
        $c->ok($s === 200 && is_string($kept['name'] ?? null) && $kept['name'] !== '' && !array_key_exists('user_id', $kept), 'Gelöschtes Konto: Amtszeit bleibt mit Namen');
        [$s, $d] = $this->req('PATCH', "/office-terms/$termId", ['end_year' => 2024]);
        [, $member] = $this->req('GET', "/members/$m");
        $c->ok($s === 200 && !in_array($tid, array_column($member['titles'] ?? [], 'id'), true), 'Amtszeit beendet: Titel entzogen');

        $this->req('PUT', '/admin/features', ['offices' => false]);
        $this->d->actAs(null);
        [$s, $d] = $this->req('GET', '/offices');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['offices' => true]);
        $c->ok($this->req('DELETE', "/offices/$oid")[0] === 200 && $this->req('DELETE', '/office-groups/' . (int) ($group['id'] ?? 0))[0] === 200 && $this->req('DELETE', "/titles/$tid")[0] === 200, 'Aufräumen: Amt, Gruppe und Titel löschen');
    }

    /**
     * Listen (Issue #121): nur mit manage_lists, „Mitglieder aktualisieren“ mit Übersicht, freie Zeilen bleiben, gelöschtes
     * Konto bleibt bis zum Aktualisieren ohne Namen stehen, Punkte nur mit dem Recht dazu, Bereich aus → 403.
     */
    private function lists(): void
    {
        $c = $this->c;
        $c->section('Listen');
        $admin = $this->user('kptest_liste_admin', 'admin');
        $m = $this->user('kptest_liste_m', 'member');
        $gone = $this->user('kptest_liste_weg', 'member');
        $guest = $this->user('kptest_liste_gast', 'guest');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/lists')[0] === 403, 'Ohne manage_lists → 403');
        $this->d->actAs(null);
        $c->ok($this->req('POST', '/lists', ['title' => 'Kptest'])[0] === 401, 'Ohne Anmeldung → 401');

        $this->d->actAs($admin);
        [$s, $list] = $this->req('POST', '/lists', ['title' => 'Kptest Unterschriften', 'rows' => [['kind' => 'free', 'name' => 'Kptest Gast']]]);
        $id = (int) ($list['id'] ?? 0);
        $c->ok($s === 201 && array_column($list['columns'] ?? [], 'field') === ['last_name', 'first_name', null] && count($list['rows'] ?? []) === 1, 'Liste anlegen → 201, mit Vorgabespalten');
        $c->ok($this->req('PUT', "/lists/$id", ['title' => '', 'columns' => $list['columns'] ?? [], 'rows' => []])[0] === 400, 'Ohne Titel → 400');
        $c->ok($this->req('PUT', "/lists/$id", ['title' => 'Kptest', 'columns' => $list['columns'] ?? [], 'rows' => [['kind' => 'member', 'user_id' => $guest]]])[0] === 400, 'Gast als Mitgliedszeile → 400');
        [$s, $d] = $this->req('POST', "/lists/$id/sync-members");
        $added = array_column($d['added'] ?? [], 'user_id');
        $c->ok($s === 200 && ($d['applied'] ?? null) === false && in_array($m, $added, true) && in_array($gone, $added, true) && !in_array($guest, $added, true), 'Mitglieder aktualisieren: Übersicht ohne Gäste');
        [$s, $d] = $this->req('POST', "/lists/$id/sync-members", ['apply' => true]);
        $rows = $d['list']['rows'] ?? [];
        $c->ok($s === 200 && ($d['applied'] ?? null) === true && in_array($m, array_column($rows, 'user_id'), true) && array_intersect_key((array) end($rows), ['kind' => 1, 'name' => 1]) === ['kind' => 'free', 'name' => 'Kptest Gast'], 'Mitglieder aktualisieren: Zeilen angelegt, freie Zeile bleibt');

        [$s] = $this->req('DELETE', "/members/$gone");
        [, $d] = $this->req('GET', "/lists/$id");
        $c->ok($s === 200 && count(array_filter($d['rows'] ?? [], static fn (mixed $r): bool => is_array($r) && ($r['deleted'] ?? false) === true)) === 1, 'Gelöschtes Konto: Zeile bleibt ohne Namen');
        [, $d] = $this->req('POST', "/lists/$id/sync-members", ['apply' => true]);
        $c->ok(($d['removed'] ?? null) === [['user_id' => null, 'name' => null]] && ($d['added'] ?? null) === [], 'Aktualisieren löscht die Zeile des gelöschten Kontos');

        // Ohne manage_points keine Punkte, auch nicht in der Liste.
        $this->req('PUT', '/admin/features', ['points' => true]);
        $columns = [['kind' => 'field', 'field' => 'name'], ['kind' => 'field', 'field' => 'points']];
        [, $d] = $this->req('PUT', "/lists/$id", ['title' => 'Kptest', 'columns' => $columns, 'rows' => [['kind' => 'member', 'user_id' => $m]]]);
        $c->ok(($d['columns'][1]['available'] ?? null) === true && is_numeric($d['rows'][0]['values']['points'] ?? null), 'Admin sieht die Punkte');
        [$s, $d] = $this->req('PUT', "/lists/$id", ['title' => 'Kptest', 'columns' => $columns, 'rows' => [], 'updated_at' => '2000-01-01T00:00:00+00:00']);
        $c->ok($s === 409 && ($d['code'] ?? '') === 'conflict', 'Veralteter Stand → 409 conflict, nichts überschrieben');
        [, $roles] = $this->req('GET', '/admin/roles');
        $c->ok(($roles = array_column((array) $roles, 'capabilities', 'key'))['lists'] === self::caps(['member', 'view_lists', 'manage_lists']), 'Standardrolle „Listen verwalten“');
        $this->req('PATCH', "/members/$m/role", ['extra_roles' => ['lists']]);
        $this->d->actAs($m);
        [$s, $d] = $this->req('GET', "/lists/$id");
        $c->ok($s === 200 && ($d['columns'][1]['available'] ?? null) === false && !array_key_exists('points', (array) ($d['rows'][0]['values'] ?? [])), 'Nur manage_lists: Punkte nicht sichtbar');

        $this->d->actAs($admin);
        [$s, $copy] = $this->req('POST', "/lists/$id/copy");
        $c->ok($s === 201 && ($copy['title'] ?? '') === 'Kptest (Kopie)', 'Liste kopieren → 201');
        $this->req('PUT', '/admin/features', ['lists' => false]);
        [$s, $d] = $this->req('GET', '/lists');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->req('PUT', '/admin/features', ['lists' => true]);
        $c->ok($this->req('DELETE', "/lists/$id")[0] === 200 && $this->req('DELETE', '/lists/' . (int) ($copy['id'] ?? 0))[0] === 200 && $this->req('GET', "/lists/$id")[0] === 404, 'Aufräumen: Listen löschen');
    }

    /**
     * E-Mails aus der Verwaltung: nur mit send_mail; Empfänger aus Rollen, Mitgliedern und freien Adressen je An, Cc und
     * Bcc, je Adresse einmal; ohne eingerichteten Mailversand wird nichts gesendet.
     */
    private function mails(): void
    {
        $c = $this->c;
        $c->section('E-Mails');
        $admin = $this->user('kptest_mail_admin', 'admin');
        $m = $this->user('kptest_mail_m', 'member');
        $guest = $this->user('kptest_mail_gast', 'guest');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/mails/options')[0] === 403 && $this->req('POST', '/mails', ['subject' => 'Kptest', 'text' => 'x'])[0] === 403, 'Ohne send_mail → 403');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/mails')[0] === 401, 'Ohne Anmeldung → 401');

        $this->d->actAs($admin);
        [$s, $o] = $this->req('GET', '/mails/options');
        $keys = array_column((array) ($o['roles'] ?? []), 'key');
        $c->ok($s === 200 && is_bool($o['available'] ?? null) && in_array('member', $keys, true) && !in_array('guest', $keys, true), 'Formular: Rollen ohne Gäste');
        $c->ok(in_array($m, array_column((array) ($o['members'] ?? []), 'id'), true) && !in_array($guest, array_column((array) ($o['members'] ?? []), 'id'), true), 'Formular: Mitglieder ohne Gäste');
        [$s, $p] = $this->req('POST', '/mails/preview', ['to' => ['emails' => ['kptest@example.org']], 'bcc' => ['emails' => ['KPTEST@example.org', 'kptest2@example.org']]]);
        $c->ok($s === 200 && ($p['recipients'] ?? null) === 2 && ($p['to'] ?? null) === 1 && ($p['bcc'] ?? null) === 1, 'Vorschau: je Adresse einmal, An vor Bcc');
        $c->ok($this->req('POST', '/mails/preview', ['to' => ['users' => [$guest]]])[0] === 400, 'Gast als Empfänger → 400');
        $c->ok($this->req('POST', '/mails/preview', ['cc' => ['emails' => ['keine-adresse']]])[0] === 400, 'Ungültige Adresse → 400');
        $c->ok($this->req('POST', '/mails', ['subject' => '', 'text' => '<p>x</p>', 'to' => ['emails' => ['kptest@example.org']]])[0] === 400, 'Ohne Betreff → 400');
        if (($o['available'] ?? false) !== true) {
            $c->ok($this->req('POST', '/mails', ['subject' => 'Kptest', 'text' => '<p>x</p>', 'to' => ['emails' => ['kptest@example.org']]])[0] === 400, 'Mailversand nicht eingerichtet → 400');
        }
        $c->ok($this->req('GET', '/mails')[0] === 200 && $this->req('GET', '/mails/999999999')[0] === 404, 'Verlauf; unbekannte Mail → 404');
        [, $roles] = $this->req('GET', '/admin/roles');
        $c->ok((array_column((array) $roles, 'capabilities', 'key')['mail'] ?? null) === self::caps(['member', 'view_mail', 'send_mail']), 'Standardrolle „E-Mails verwalten“');
        $this->req('PUT', '/admin/features', ['mail' => false]);
        [$s, $d] = $this->req('GET', '/mails/options');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->req('PUT', '/admin/features', ['mail' => true]);
    }

    /**
     * Kompanien (Issue #280): Liste für alle mit view_companies, Pflege und Zuordnung mit manage_companies, Logo mit eigener
     * Adresse, Mitglieder einer Kompanie nur mit dem Bereich Mitgliederliste (und view_directory), Kompanien je Person in der Mitgliederliste.
     */
    private function companies(): void
    {
        $c = $this->c;
        $c->section('Kompanien');
        $admin = $this->user('kptest_company_admin', 'admin');
        $m = $this->user('kptest_company_m', 'member');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/companies')[0] === 200, 'Mitglied sieht die Kompanien');
        $c->ok($this->req('POST', '/companies', ['name' => 'Kptest'])[0] === 403, 'Ohne manage_companies → 403');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/companies')[0] === 200, 'Auch ohne Anmeldung sichtbar');
        $c->ok($this->req('POST', '/companies', ['name' => 'Kptest'])[0] === 401, 'Pflegen ohne Anmeldung → 401');

        $this->d->actAs($admin);
        [$s, $a] = $this->req('POST', '/companies', ['name' => 'Kptest Erste', 'short_name' => 'KT1', 'founded_year' => 1900, 'description' => '<p>Text<script>x</script></p>', 'website_url' => 'https://example.org/']);
        $c->ok($s === 201 && ($a['description'] ?? '') === '<p>Text</p>' && ($a['founded_year'] ?? null) === 1900 && array_key_exists('logo_url', (array) $a) && $a['logo_url'] === null, 'Kompanie anlegen, Beschreibung bereinigt');
        [, $b] = $this->req('POST', '/companies', ['name' => 'Kptest Zweite']);
        $c->ok($this->req('POST', '/companies', ['name' => 'Kptest', 'app_url' => 'http://example.org/'])[0] === 400, 'Link ohne https → 400');
        $mine = [(int) ($a['id'] ?? 0), (int) ($b['id'] ?? 0)];
        $others = array_values(array_diff(array_column((array) $this->req('GET', '/companies')[1], 'id'), $mine));
        [$s, $d] = $this->req('PUT', '/companies/order', ['ids' => [...$others, $mine[1], $mine[0]]]);
        $c->ok($s === 200 && array_slice(array_column((array) $d, 'id'), -2) === [$mine[1], $mine[0]], 'Reihenfolge ändern');
        [$s, $d] = $this->req('POST', "/companies/{$mine[0]}/logo", ['file' => ['name' => 'logo.png', 'data' => self::pngBase64()]]);
        $c->ok($s === 200 && ($d['logo_type'] ?? '') === 'png' && str_contains((string) ($d['logo_url'] ?? ''), 'kompanielogo/' . $mine[0]), 'Logo (PNG) hochladen');
        [$s, $d] = $this->req('PUT', "/members/$m/companies", ['company_ids' => $mine]);
        $c->ok($s === 200 && array_column((array) ($d['companies'] ?? []), 'id') === [$mine[1], $mine[0]], 'Person zwei Kompanien zuordnen (Reihenfolge der Liste)');
        [$s, $d] = $this->req('PATCH', "/companies/{$mine[1]}", ['active' => false]);
        $c->ok($s === 200 && ($d['active'] ?? null) === false && ($d['member_ids'] ?? null) === [$m], 'Als aufgelöst markieren, Zuordnung bleibt');
        $byId = array_column((array) $this->req('GET', '/companies')[1], null, 'id');
        $c->ok(array_column((array) ($byId[$mine[0]]['members'] ?? []), 'id') === [$m] && ($byId[$mine[0]]['member_count'] ?? null) === 1, 'Mitglieder der Kompanie mit Mitgliederliste');
        $this->req('PUT', '/admin/features', ['directory' => false]);
        $byId = array_column((array) $this->req('GET', '/companies')[1], null, 'id');
        $c->ok(!array_key_exists('members', (array) ($byId[$mine[0]] ?? [])) && !array_key_exists('member_count', (array) ($byId[$mine[0]] ?? [])) && ($byId[$mine[0]]['member_ids'] ?? null) === [$m], 'Mitgliederliste aus → keine Mitglieder auf der Kompanieseite, Zuordnung bleibt');
        $this->req('PUT', '/admin/features', ['directory' => true]);
        $dir = array_column((array) $this->req('GET', '/directory')[1], null, 'id');
        $c->ok(array_column((array) ($dir[$m]['companies'] ?? []), 'id') === [$mine[1], $mine[0]], 'Kompanien in der Mitgliederliste');
        [, $roles] = $this->req('GET', '/admin/roles');
        $c->ok((array_column((array) $roles, 'capabilities', 'key')['companies'] ?? null) === self::caps(['member', 'view_company_members', 'manage_companies']), 'Standardrolle „Kompanien verwalten“');
        $this->req('PUT', '/admin/features', ['companies' => false]);
        [$s, $d] = $this->req('GET', '/companies');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->req('PUT', '/admin/features', ['companies' => true]);
        $c->ok($this->req('DELETE', "/companies/{$mine[0]}")[0] === 200 && $this->req('DELETE', "/companies/{$mine[1]}")[0] === 200 && $this->req('PATCH', "/companies/{$mine[0]}", ['name' => 'x'])[0] === 404, 'Aufräumen: Kompanien löschen');
    }

    /**
     * Sponsoren (Issue #279): Liste für alle mit view_sponsors (anfangs auch ohne Anmeldung), Pflege mit manage_sponsors,
     * Logo als PNG (verkleinert) mit eigener Adresse, Reihenfolge, Links nur mit https.
     */
    private function sponsors(): void
    {
        $c = $this->c;
        $c->section('Sponsoren');
        $admin = $this->user('kptest_sponsor_admin', 'admin');
        $m = $this->user('kptest_sponsor_m', 'member');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/sponsors')[0] === 200, 'Mitglied sieht die Sponsoren');
        $c->ok($this->req('POST', '/sponsors', ['name' => 'Kptest'])[0] === 403, 'Ohne manage_sponsors → 403');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/sponsors')[0] === 200, 'Auch ohne Anmeldung sichtbar');
        $c->ok($this->req('POST', '/sponsors', ['name' => 'Kptest'])[0] === 401, 'Pflegen ohne Anmeldung → 401');

        $this->d->actAs($admin);
        [$s, $a] = $this->req('POST', '/sponsors', ['name' => 'Kptest Bäckerei', 'url' => 'https://example.org/']);
        $c->ok($s === 201 && ($a['url'] ?? '') === 'https://example.org/' && array_key_exists('logo_url', (array) $a) && $a['logo_url'] === null, 'Sponsor anlegen');
        [, $b] = $this->req('POST', '/sponsors', ['name' => 'Kptest Autohaus']);
        $c->ok($this->req('POST', '/sponsors', ['name' => 'Kptest', 'url' => 'http://example.org/'])[0] === 400, 'Link ohne https → 400');
        $ids = array_column((array) $this->req('GET', '/sponsors')[1], 'id');
        $mine = [(int) ($a['id'] ?? 0), (int) ($b['id'] ?? 0)];
        $others = array_values(array_diff($ids, $mine));
        [$s, $d] = $this->req('PUT', '/sponsors/order', ['ids' => [...$others, $mine[1], $mine[0]]]);
        $c->ok($s === 200 && array_slice(array_column((array) $d, 'id'), -2) === [$mine[1], $mine[0]], 'Reihenfolge ändern');
        [$s, $d] = $this->req('POST', "/sponsors/{$mine[0]}/logo", ['file' => ['name' => 'logo.png', 'data' => self::pngBase64()]]);
        $c->ok($s === 200 && ($d['logo_type'] ?? '') === 'png' && str_contains((string) ($d['logo_url'] ?? ''), 'sponsorlogo/' . $mine[0]), 'Logo (PNG) hochladen');
        $c->ok($this->req('POST', "/sponsors/{$mine[0]}/logo", ['file' => ['name' => 'logo.gif', 'data' => base64_encode('GIF89a')]])[0] === 400, 'Falsches Format → 400');
        [$s, $d] = $this->req('PATCH', "/sponsors/{$mine[1]}", ['url' => 'https://example.com/']);
        $c->ok($s === 200 && ($d['name'] ?? '') === 'Kptest Autohaus' && ($d['url'] ?? '') === 'https://example.com/', 'Link ändern, Name bleibt');
        [, $roles] = $this->req('GET', '/admin/roles');
        $c->ok((array_column((array) $roles, 'capabilities', 'key')['sponsors'] ?? null) === self::caps(['member', 'manage_sponsors']), 'Standardrolle „Sponsoren verwalten“');
        $this->req('PUT', '/admin/features', ['sponsors' => false]);
        [$s, $d] = $this->req('GET', '/sponsors');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->req('PUT', '/admin/features', ['sponsors' => true]);
        [$s, $d] = $this->req('DELETE', "/sponsors/{$mine[0]}/logo");
        $c->ok($s === 200 && array_key_exists('logo_url', (array) $d) && $d['logo_url'] === null, 'Logo entfernen');
        $c->ok($this->req('DELETE', "/sponsors/{$mine[0]}")[0] === 200 && $this->req('DELETE', "/sponsors/{$mine[1]}")[0] === 200 && $this->req('PATCH', "/sponsors/{$mine[0]}", ['name' => 'x'])[0] === 404, 'Aufräumen: Sponsoren löschen');
    }

    /** Passive (Bereich passive): eigene Einträge ohne Konto, Rechte für persönliche Angaben, Betreuer liest unter Meins. */
    private function passives(): void
    {
        $c = $this->c;
        $c->section('Passive');
        $admin = $this->user('kptest_passive_admin', 'admin');
        $m = $this->user('kptest_passive_m', 'member');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/passive-members')[0] === 403, 'Ohne manage_passive → 403');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/passive-members')[0] === 401, 'Ohne Anmeldung → 401');

        $this->d->actAs($admin);
        $address = ['street' => 'Musterstraße', 'house_number' => '1', 'extra' => '', 'postal_code' => '12345', 'city' => 'Musterstadt', 'country' => 'DE', 'country_name' => ''];
        [$s, $p] = $this->req('POST', '/passive-members', [
            'first_name' => 'Kptest', 'last_name' => 'Passiv', 'address' => $address, 'phone' => '+49 2151 123456', 'email' => 'kptest-passiv@example.org', 'birth_date' => '1950-03-12', 'caretaker_id' => $m,
        ]);
        $id = (int) ($p['id'] ?? 0);
        $c->ok($s === 201 && ($p['birth_date'] ?? '') === '1950-03-12' && ($p['caretaker']['id'] ?? 0) === $m && ($p['address']['city'] ?? '') === 'Musterstadt', 'Passiven anlegen mit allen Angaben');
        $c->ok(!in_array('Kptest Passiv', array_column((array) $this->req('GET', '/members', [], ['all' => '1'])[1], 'name'), true), 'Kein Konto: nicht in der Mitgliederliste');
        [$s, $p] = $this->req('PATCH', "/passive-members/$id", ['phone' => '']);
        $c->ok($s === 200 && ($p['phone'] ?? 'x') === '' && ($p['email'] ?? '') === 'kptest-passiv@example.org', 'Telefon entfernen, E-Mail bleibt');
        $c->ok($this->req('POST', '/passive-members', ['first_name' => 'Kptest'])[0] === 400, 'Ohne Nachnamen → 400');
        // Beitrag: eine Zahlung je Jahr, Jahresbeitrag als Vorschlag
        $year = (int) gmdate('Y');
        [, $settings] = $this->req('GET', '/passive-members/settings');
        [$s, $f] = $this->req('PATCH', '/passive-members/settings', ['fee_cents' => 2400, 'methods' => ['Bar', 'SEPA', 'Kptest']]);
        $c->ok($s === 200 && ($f['fee_cents'] ?? 0) === 2400 && ($f['methods'] ?? []) === ['Bar', 'SEPA', 'Kptest'], 'Jahresbeitrag und Zahlungsarten einrichten');
        $this->req('PATCH', '/passive-members/settings', ['fee_cents' => (int) ($settings['fee_cents'] ?? 0), 'methods' => (array) ($settings['methods'] ?? ['Bar', 'SEPA', 'PayPal'])]);
        [$s, $pay] = $this->req('POST', "/passive-members/$id/payments", ['year' => $year, 'amount_cents' => 2400, 'paid_on' => gmdate('Y-m') . '-01', 'method' => 'SEPA']);
        $payId = (int) ($pay['id'] ?? 0);
        $c->ok($s === 201 && ($pay['amount_cents'] ?? 0) === 2400 && ($pay['method'] ?? '') === 'SEPA', 'Zahlung für das Jahr eintragen (mit Zahlungsart)');
        $c->ok($this->req('POST', "/passive-members/$id/payments", ['year' => $year, 'amount_cents' => 100, 'paid_on' => gmdate('Y-m') . '-01', 'method' => 'Bar'])[0] === 400, 'Zweite Zahlung im selben Jahr → 400');
        [$s, $pay] = $this->req('PATCH', "/passive-payments/$payId", ['amount_cents' => 3000]);
        $c->ok($s === 200 && ($pay['amount_cents'] ?? 0) === 3000, 'Zahlung ändern');
        [, $one] = $this->req('GET', "/passive-members/$id");
        $c->ok(array_column((array) ($one['payments'] ?? []), 'year') === [$year], 'Zahlung steht beim Passiven');

        $this->d->actAs($m);
        [$s, $mine] = $this->req('GET', '/me/passive-members');
        $c->ok($s === 200 && array_column((array) $mine, 'email') === ['kptest-passiv@example.org'], 'Betreuer sieht seinen Passiven mit allen Angaben');
        $c->ok($this->req('PATCH', "/passive-members/$id", ['email' => 'x@example.org'])[0] === 403, 'Betreuer ändert nichts');
        $c->ok(array_column((array) ($mine[0]['payments'] ?? []), 'amount_cents') === [3000], 'Betreuer sieht die Zahlung');
        $c->ok($this->req('PATCH', "/passive-payments/$payId", ['amount_cents' => 1])[0] === 403, 'Betreuer ändert keine Zahlung');

        $this->d->actAs($admin);
        [, $roles] = $this->req('GET', '/admin/roles');
        $c->ok((array_column((array) $roles, 'capabilities', 'key')['passive'] ?? null) === self::caps(['member', 'view_passive', 'manage_passive']), 'Standardrolle „Passive verwalten“');
        $c->ok($this->req('DELETE', "/passive-members/$id")[0] === 200 && $this->req('GET', "/passive-members/$id")[0] === 404, 'Aufräumen: Passiven löschen');
    }

    /** News in der App (Quelle app): schreiben, lesen ohne Anmeldung, ändern mit Stand, löschen; Quelle danach zurück. */
    private function newsInApp(): void
    {
        $c = $this->c;
        $c->section('News in der App');
        $admin = $this->user('kptest_news_admin', 'admin');
        $m = $this->user('kptest_news_m', 'member');
        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['news' => true]);
        [, $settings] = $this->req('GET', '/admin/settings');
        $before = (string) ($settings['news']['source'] ?? 'none');
        $c->ok(in_array('app', (array) ($settings['news']['sources'] ?? []), true), 'Quelle app wählbar');
        [$s] = $this->req('PATCH', '/admin/settings', ['news_source' => 'app']);
        $c->ok($s === 200 && ($this->req('GET', '/config')[1]['newsInApp'] ?? null) === true, 'Quelle app eingestellt, /config newsInApp');
        [$s, $item] = $this->req('POST', '/news', ['title' => 'Kptest Beitrag', 'body' => '<p>Hallo <b>alle</b></p><script>alert(1)</script>']);
        $c->ok($s === 201 && ($item['link'] ?? null) === '' && !str_contains((string) ($item['content'] ?? ''), 'script'), 'Beitrag schreiben, Text bereinigt');
        $id = (string) ($item['id'] ?? '0');
        $this->d->actAs(null);
        $c->ok(in_array('Kptest Beitrag', array_column((array) ($this->req('GET', '/news')[1] ?? []), 'title'), true), 'Ohne Anmeldung in der Liste');
        $this->d->actAs($m);
        $c->ok($this->req('PATCH', '/news/' . $id, ['title' => 'X'])[0] === 403, 'Ohne manage_news → 403');
        $this->d->actAs($admin);
        $loaded = (string) ($this->req('GET', '/news/' . $id)[1]['updated_at'] ?? '');
        [$s, $d] = $this->req('PATCH', '/news/' . $id, ['title' => 'Kptest Beitrag geändert', 'updated_at' => $loaded]);
        $c->ok($s === 200 && ($d['title'] ?? '') === 'Kptest Beitrag geändert', 'Mit aktuellem Stand speichern');
        [$s, $d] = $this->req('PATCH', '/news/' . $id, ['title' => 'Zu spät', 'updated_at' => '2000-01-01T00:00:00Z']);
        $c->ok($s === 409 && ($d['code'] ?? '') === 'conflict', 'Veralteter Stand → 409 conflict');
        [$s, $d] = $this->req('PATCH', '/news/' . $id, ['blocks' => [
            ['type' => 'text', 'html' => '<p>Kptest offen</p>'],
            ['type' => 'countdown', 'date' => '2099-06-12'],
            ['type' => 'text', 'audience' => 'members', 'html' => '<p>Kptest intern</p>'],
        ]]);
        $c->ok($s === 200 && count((array) ($d['blocks'] ?? [])) === 3 && ($d['content'] ?? '') === '<p>Kptest offen</p>', 'Beitrag aus Blöcken speichern');
        $this->d->actAs(null);
        $c->ok(array_column((array) ($this->req('GET', '/news/' . $id)[1]['blocks'] ?? []), 'type') === ['text', 'countdown'], 'Ohne Anmeldung ohne Block nur für Mitglieder');
        $this->d->actAs($admin);
        $c->ok($this->req('DELETE', '/news/' . $id)[0] === 200 && $this->req('GET', '/news/' . $id)[0] === 404, 'Beitrag löschen');
        [$s] = $this->req('PATCH', '/admin/settings', ['news_source' => $before]);
        [$s2, $d] = $this->req('POST', '/news', ['title' => 'X']);
        $c->ok($s === 200 && $s2 === 409 && ($d['code'] ?? '') === 'not_in_app', 'Quelle zurück, Schreiben dann 409 not_in_app');
    }

    /** Eigene Seiten (Issue #287): Lesen nach Zielgruppe, Pflege mit manage_pages, Konflikt beim Speichern, Reihenfolge. */
    private function pages(): void
    {
        $c = $this->c;
        $c->section('Eigene Seiten');
        $admin = $this->user('kptest_pages_admin', 'admin');
        $m = $this->user('kptest_pages_m', 'member');
        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['pages' => true]);
        [$s, $pub] = $this->req('POST', '/pages', ['title' => 'Kptest Anfahrt', 'audience' => 'public', 'body' => '<p>Über die <b>Brücke</b></p><script>alert(1)</script>']);
        $c->ok($s === 201 && !str_contains((string) ($pub['body'] ?? ''), 'script') && str_contains((string) ($pub['body'] ?? ''), '<b>Brücke</b>'), 'Seite anlegen, Text bereinigt');
        [$s, $mem] = $this->req('POST', '/pages', ['title' => 'Kptest Uniform', 'body' => '<p>Intern</p>']);
        $c->ok($s === 201 && ($mem['audience'] ?? '') === 'members', 'Vorgabe: nur Mitglieder');
        $c->ok($this->req('POST', '/pages', ['title' => ''])[0] === 400, 'Ohne Titel → 400');
        $titles = fn (): array => array_column((array) ($this->req('GET', '/pages')[1]['pages'] ?? []), 'title');
        $this->d->actAs(null);
        $c->ok(in_array('Kptest Anfahrt', $titles(), true) && !in_array('Kptest Uniform', $titles(), true), 'Ohne Anmeldung nur die öffentliche');
        $c->ok($this->req('GET', '/pages/' . ($mem['id'] ?? 0))[0] === 404, 'Seite nur für Mitglieder ohne Anmeldung → 404');
        $this->d->actAs($m);
        $c->ok(in_array('Kptest Uniform', $titles(), true), 'Mitglied sieht die Seite für Mitglieder');
        $c->ok($this->req('PATCH', '/pages/' . ($pub['id'] ?? 0), ['title' => 'X'])[0] === 403, 'Ohne manage_pages → 403');
        $this->d->actAs($admin);
        $loaded = (string) ($this->req('GET', '/pages/' . ($pub['id'] ?? 0))[1]['updated_at'] ?? '');
        [$s, $d] = $this->req('PATCH', '/pages/' . ($pub['id'] ?? 0), ['title' => 'Kptest Anfahrt und Parken', 'updated_at' => $loaded]);
        $c->ok($s === 200 && ($d['title'] ?? '') === 'Kptest Anfahrt und Parken', 'Mit aktuellem Stand speichern');
        [$s, $d] = $this->req('PATCH', '/pages/' . ($pub['id'] ?? 0), ['title' => 'Zu spät', 'updated_at' => '2000-01-01T00:00:00Z']);
        $c->ok($s === 409 && ($d['code'] ?? '') === 'conflict', 'Veralteter Stand → 409 conflict');
        $ids = array_column((array) ($this->req('GET', '/pages')[1]['pages'] ?? []), 'id');
        [$s, $d] = $this->req('PUT', '/pages/order', ['ids' => array_reverse($ids)]);
        $c->ok($s === 200 && array_column((array) ($d['pages'] ?? []), 'id') === array_reverse($ids), 'Reihenfolge ändern');
        [, $config] = $this->req('GET', '/config');
        $c->ok(in_array('Kptest Uniform', array_column((array) ($config['pages'] ?? []), 'title'), true), '/config nennt die Seiten');
        $nav = ['items' => ['termine', ['label' => 'Infos', 'icon' => 'seiten', 'items' => ['seiten/' . ($pub['id'] ?? 0), 'seiten/' . ($mem['id'] ?? 0)]]], 'hidden' => []];
        [$s, $d] = $this->req('PUT', '/admin/navigation', ['navigation' => $nav]);
        $c->ok($s === 200 && ($d['navigation'] ?? null) === $nav, 'Jede Seite als eigener Punkt der Navigation');
        $c->ok($this->req('PUT', '/admin/navigation', ['navigation' => ['items' => ['seiten'], 'hidden' => []]])[0] === 400, 'Ohne Nummer kein Punkt der Navigation → 400');
        $this->req('DELETE', '/pages/' . ($mem['id'] ?? 0));
        [, $d] = $this->req('GET', '/admin/navigation');
        $c->ok(($d['navigation']['items'][1]['items'] ?? null) === ['seiten/' . ($pub['id'] ?? 0)], 'Gelöschte Seite fällt aus der Navigation');
        $this->req('PUT', '/admin/navigation', ['navigation' => null]);
        // Blöcke: Text und Countdown, ein Block nur für Mitglieder; body nur mit dem Text für alle
        [$s, $d] = $this->req('PATCH', '/pages/' . ($pub['id'] ?? 0), ['blocks' => [
            ['type' => 'text', 'html' => '<p>Kptest offen</p>'],
            ['type' => 'countdown', 'title' => 'Kptest bis zum Fest', 'date' => '2099-06-12', 'time' => '14:00'],
            ['type' => 'text', 'audience' => 'members', 'html' => '<p>Kptest intern</p>'],
        ]]);
        $c->ok($s === 200 && array_column((array) ($d['blocks'] ?? []), 'type') === ['text', 'countdown', 'text'] && ($d['body'] ?? '') === '<p>Kptest offen</p>', 'Seite aus Blöcken speichern');
        $c->ok(($d['blocks'][1]['starts_at'] ?? '') === '2099-06-12T12:00:00Z', 'Countdown: Ortszeit der Installation als UTC');
        $c->ok($this->req('PATCH', '/pages/' . ($pub['id'] ?? 0), ['blocks' => [['type' => 'video']]])[0] === 400, 'Unbekannter Block → 400');
        $c->ok($this->req('PATCH', '/pages/' . ($pub['id'] ?? 0), ['blocks' => [['type' => 'button', 'label' => 'X', 'url' => 'javascript:alert(1)']]])[0] === 400, 'Knopf mit unsicherem Ziel → 400');
        [$s, $k] = $this->req('POST', '/pages', ['title' => 'Kptest Knopf', 'blocks' => [['type' => 'button', 'label' => 'Termine', 'url' => '#/termine'], ['type' => 'events', 'count' => 2], ['type' => 'news', 'title' => 'Neues', 'count' => 2]]]);
        $c->ok($s === 201 && is_array($k['blocks'][2]['news'] ?? null) && count($k['blocks'][2]['news']) <= 2 && ($k['blocks'][0]['url'] ?? '') === '#/termine' && is_array($k['blocks'][1]['events'] ?? null) && count($k['blocks'][1]['events']) <= 2, 'Knopf, Nächste Termine und Neueste Beiträge');
        $this->req('DELETE', '/pages/' . ($k['id'] ?? 0));
        $this->d->actAs(null);
        [, $d] = $this->req('GET', '/pages/' . ($pub['id'] ?? 0));
        $c->ok(array_column((array) ($d['blocks'] ?? []), 'type') === ['text', 'countdown'], 'Ohne Anmeldung ohne Block nur für Mitglieder');
        $this->d->actAs($m);
        [, $d] = $this->req('GET', '/pages/' . ($pub['id'] ?? 0));
        $c->ok(count((array) ($d['blocks'] ?? [])) === 3, 'Mitglied sieht auch den Block für Mitglieder');
        $this->d->actAs($admin);
        $c->ok($this->req('DELETE', '/pages/' . ($pub['id'] ?? 0))[0] === 200 && $this->req('GET', '/pages/' . ($mem['id'] ?? 0))[0] === 404, 'Aufräumen: Seiten löschen');
    }

    /**
     * Nutzungsauswertung (Issue #175): Nutzung an den Routen erfasst, Auswertung nur für Admins, Erfassung je Person aus
     * löscht die Einträge, gezählt wird weiter ohne Personenbezug; Konto löschen entfernt seine Einträge.
     */
    private function activity(): void
    {
        $c = $this->c;
        $c->section('Nutzungsauswertung');
        $admin = $this->user('kptest_nutzung_admin', 'admin');
        $m = $this->user('kptest_nutzung_m', 'member');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/me')[0] === 200, 'Mitglied öffnet sein Konto');
        $c->ok($this->req('GET', '/admin/activity')[0] === 403, 'Mitglied sieht die Auswertung nicht → 403');

        $this->d->actAs($admin);
        [$s, $o] = $this->req('GET', '/admin/activity');
        $last = array_column((array) ($o['members'] ?? []), 'last_active', 'id');
        $c->ok($s === 200 && ($o['personal'] ?? null) === true && is_int($last[$m] ?? null), 'Übersicht: je Person an, Mitglied zuletzt aktiv');
        $c->ok(($o['active']['d1'] ?? 0) >= 1 && ($o['active']['d1'] ?? 0) <= ($o['users'] ?? 0), 'Aktive Konten heute, höchstens so viele wie Konten');
        [$s, $e] = $this->req('GET', '/admin/activity/entries', [], ['user_id' => $m]);
        $c->ok($s === 200 && array_map(static fn (mixed $r): array => is_array($r) ? [$r['area'] ?? '', $r['action'] ?? ''] : [], (array) ($e['entries'] ?? [])) === [['app', 'view']], 'Verlauf der Person: nur Bereich und Aktion');
        [$s, $status] = $this->req('GET', '/admin/status');
        $usage = $status['statusReports']['payload']['usage'] ?? null;
        $c->ok($s === 200 && ($status['statusReports']['payload']['format'] ?? null) === 3 && is_array($usage) && array_keys($usage) === ['users', 'active', 'areas'], 'Lebenszeichen (Beispiel): Format 3 mit usage');

        [$s, $d] = $this->req('PUT', '/admin/activity/settings', ['personal' => false]);
        $c->ok($s === 200 && ($d['personal'] ?? null) === false, 'Erfassung je Person aus');
        [, $e] = $this->req('GET', '/admin/activity/entries');
        [, $o] = $this->req('GET', '/admin/activity');
        $c->ok(($e['entries'] ?? null) === [] && is_array($o) && array_key_exists('members', $o) && $o['members'] === null, 'Aus: Einträge je Person gelöscht, keine Liste der Konten');
        $this->req('PUT', '/admin/activity/settings', ['personal' => true]);

        $this->d->actAs($m);
        $this->req('GET', '/me');
        $this->d->actAs($admin);
        $c->ok($this->req('DELETE', "/members/$m")[0] === 200, 'Konto löschen');
        [, $e] = $this->req('GET', '/admin/activity/entries', [], ['user_id' => $m]);
        $c->ok(($e['entries'] ?? null) === [], 'Gelöschtes Konto: keine Einträge mehr');
    }

    /** Genaue Versionen für die Sicherheitsprüfung: nur Admins, eigenes Feld, nicht im Lebenszeichen. */
    private function versions(): void
    {
        $c = $this->c;
        $c->section('Versionen der Software');
        $admin = $this->user('kptest_versionen_admin', 'admin');
        $m = $this->user('kptest_versionen_m', 'member');
        $this->d->actAs($m);
        $c->ok($this->req('GET', '/admin/status')[0] === 403, 'Mitglied sieht die Versionen nicht → 403');
        $this->d->actAs(null);
        $c->ok(in_array($this->req('GET', '/admin/status')[0], [401, 403], true), 'Ohne Anmeldung keine Versionen');

        $this->d->actAs($admin);
        [$s, $status] = $this->req('GET', '/admin/status');
        $v = is_array($status['versions'] ?? null) ? $status['versions'] : [];
        $db = is_array($v['database'] ?? null) ? $v['database'] : [];
        $c->ok($s === 200 && ($v['php'] ?? null) === PHP_VERSION && is_string($v['app'] ?? null) && $v['app'] !== '', 'Versionen: PHP und App');
        $c->ok(in_array($db['product'] ?? null, ['MySQL', 'MariaDB', 'SQLite'], true) && preg_match('/^\d+\.\d+/', (string) ($db['version'] ?? '')) === 1, 'Versionen: Datenbank mit Produkt und Nummer');
        $c->ok(array_column((array) ($status['items'] ?? []), 'key') !== [] && in_array('server', array_column((array) $status['items'], 'key'), true), 'Ampel bleibt wie bisher');
        $wp = $v['wordpress'] ?? null;
        if (($v['variant'] ?? '') === 'wordpress') {
            $plugins = is_array($wp['plugins'] ?? null) ? $wp['plugins'] : [];
            $c->ok(is_string($wp['version'] ?? null) && $plugins !== [], 'WordPress: Version und Plugins');
            $c->ok(array_filter($plugins, static fn (mixed $p): bool => !is_array($p) || !is_string($p['slug'] ?? null) || !array_key_exists('name', $p) || !array_key_exists('version', $p) || !is_bool($p['active'] ?? null)) === [], 'WordPress: jedes Plugin mit Slug, Name, Version, aktiv');
            $c->ok(is_array($wp['theme'] ?? null) && is_string($wp['theme']['slug'] ?? null), 'WordPress: aktives Theme');
        } else {
            $c->ok(array_key_exists('wordpress', $v) && $wp === null, 'Ohne WordPress: wordpress ist null');
        }
        $payload = (string) json_encode($status['statusReports']['payload'] ?? null);
        $c->ok(!str_contains($payload, '"plugins"') && !str_contains($payload, '"versions"'), 'Versionen nicht im Lebenszeichen an die Betreuer');
        $this->d->actAs(null);
    }

    private function birthdays(): void
    {
        $c = $this->c;
        $c->section('Geburtstage');
        $admin = $this->user('kptest_geb_admin', 'admin');
        $m = $this->user('kptest_geb_m', 'member');
        $m2 = $this->user('kptest_geb_m2', 'member');
        $cand = $this->user('kptest_geb_anw', $this->anw);
        $guest = $this->user('kptest_geb_gast', 'guest');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/birthdays')[0] === 401, 'GET /birthdays ohne Anmeldung → 401');
        $this->d->actAs($guest);
        $c->ok($this->req('GET', '/birthdays')[0] === 403, 'Gast-Konto: GET /birthdays → 403');
        $this->d->actAs($cand);
        $c->ok($this->req('GET', '/birthdays')[0] === 403, 'Anwärter: GET /birthdays → 403');

        $this->d->actAs($m);
        $c->ok($this->req('PUT', '/me/birthday', ['month' => 2, 'day' => 31])[0] === 400, '31.02. → 400');
        $c->ok($this->req('PUT', '/me/birthday', ['month' => 1, 'day' => 1, 'year' => (int) gmdate('Y') + 1])[0] === 400, 'Geburtstag in der Zukunft → 400');
        // In drei Tagen (Serverzeit; die Zeitzone der Kompanie verschiebt das höchstens um einen Tag).
        $in3 = time() + 3 * 86400;
        $year = (int) gmdate('Y', $in3) - 40;
        $month = (int) gmdate('n', $in3);
        $day = (int) gmdate('j', $in3);
        if ($month === 2 && $day === 29) {
            $year = 1996;
        }
        [$s, $d] = $this->req('PUT', '/me/birthday', ['month' => $month, 'day' => $day, 'year' => $year, 'show_age' => true]);
        $c->ok($s === 200 && ($d['birthday'] ?? null) === ['month' => $month, 'day' => $day, 'year' => $year, 'visible' => true, 'show_age' => true, 'profile' => 'members'], 'Eigenen Geburtstag mit Jahr eintragen');
        $this->d->actAs($m2);
        [$s, $d] = $this->req('GET', '/birthdays', [], ['days' => '7']);
        $entry = array_values(array_filter((array) $d, static fn (mixed $e): bool => is_array($e) && ($e['user_id'] ?? 0) === $m))[0] ?? null;
        $c->ok($s === 200 && is_array($entry) && in_array($entry['days_until'] ?? -1, [2, 3, 4], true) && in_array($entry['age'] ?? null, [40, 41], true), 'Anderes Mitglied sieht ihn unter den anstehenden, mit Alter');
        $c->ok(!str_contains((string) json_encode($d), '"year"') && !str_contains((string) json_encode($d), (string) $year), 'Nie das Geburtsjahr in /birthdays');
        $c->ok($this->req('PUT', "/members/$m/birthday", ['month' => 1, 'day' => 2])[0] === 403, 'Mitglied ändert fremden Geburtstag nicht → 403');

        $this->d->actAs($admin);
        [$s, $d] = $this->req('PUT', "/members/$m/birthday", ['month' => $month, 'day' => $day, 'visible' => false, 'show_age' => false]);
        $c->ok($s === 200 && ($d['birthday'] ?? null) === ['month' => $month, 'day' => $day, 'year' => null, 'visible' => true, 'show_age' => true, 'profile' => 'members'], 'Verwaltung ändert das Datum, die Schalter bleiben');
        [$s, $d] = $this->req('GET', "/members/$m");
        $c->ok($s === 200 && ($d['birthday']['month'] ?? null) === $month, 'Mitgliedsdetails mit Geburtstag');

        $this->d->actAs($m);
        $this->req('PUT', '/me/birthday', ['month' => $month, 'day' => $day, 'visible' => false]);
        $this->d->actAs($m2);
        [, $d] = $this->req('GET', '/birthdays');
        $c->ok(!in_array($m, array_column((array) $d, 'user_id'), true), '„Anderen Mitgliedern zeigen“ aus: nicht in der Liste');

        $this->d->actAs($admin);
        [$s, $d] = $this->req('POST', '/users', ['name' => 'Kptest Geburtstag', 'username' => 'kptest_geb_neu_' . substr(bin2hex(random_bytes(3)), 0, 6), 'birthday' => '1985-06-15']);
        $newId = (int) ($d['id'] ?? 0);
        if ($newId > 0) {
            $this->users[] = $newId;
        }
        [, $detail] = $this->req('GET', "/members/$newId");
        $c->ok($s === 201 && ($detail['birthday'] ?? null) === ['month' => 6, 'day' => 15, 'year' => 1985, 'visible' => true, 'show_age' => false, 'profile' => 'members'], 'Mitglied mit Geburtstag anlegen');
        $c->ok($this->req('DELETE', "/members/$newId")[0] === 200, 'Konto mit Geburtstag entfernen');
        $this->d->actAs($m2);
        [, $d] = $this->req('GET', '/birthdays');
        $c->ok(!in_array($newId, array_column((array) $d, 'user_id'), true), 'Konto gelöscht: Geburtstag weg');

        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['birthdays' => false]);
        $this->d->actAs($m);
        [$s, $d] = $this->req('GET', '/me/birthday');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->d->actAs($admin);
        $this->req('PUT', '/admin/features', ['birthdays' => true]);
        $this->d->actAs($m);
        [$s, $d] = $this->req('DELETE', '/me/birthday');
        $c->ok($s === 200 && array_key_exists('birthday', (array) $d) && $d['birthday'] === null, 'Eigenen Geburtstag entfernen');
    }

    /** Konten verwalten (Issue #24): mehrere anlegen, Angaben ändern, aus der App entfernen mit allen eigenen Daten. */
    /**
     * Inventar (Issue #6): nur mit manage_inventory (Standardrolle und Admin), Prüfung, Orte ohne Unterschied in Groß- und
     * Kleinschreibung, Umlagern (Teil, Zusammenführen, alles, zu viel ohne Teiländerung), genau ein Verlaufseintrag je
     * Änderung und betroffenem Eintrag, Verlauf nach dem Löschen lesbar, Bereich aus → 403.
     */
    private function inventory(): void
    {
        $c = $this->c;
        $c->section('Inventar');
        $admin = $this->user('kptest_inv_admin', 'admin');
        $keeper = $this->user('kptest_inv_wart', 'inventory');
        $m = $this->user('kptest_inv_m', 'member');
        $guest = $this->user('kptest_inv_gast', 'guest');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/inventory')[0] === 401, 'GET /inventory ohne Anmeldung → 401');
        foreach ([$m => 'Mitglied', $guest => 'Gast-Konto'] as $who => $label) {
            $this->d->actAs($who);
            $c->ok($this->req('GET', '/inventory')[0] === 403 && $this->req('POST', '/inventory', ['title' => 'x', 'location' => 'y'])[0] === 403 && $this->req('GET', '/inventory/log')[0] === 403, "$label: Inventar → 403");
        }
        $this->d->actAs($keeper);
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        $c->ok($this->req('POST', '/inventory', ['quantity' => 1, 'location' => "Kptest Lager $sfx"])[0] === 400, 'Ohne Bezeichnung → 400');
        $c->ok($this->req('POST', '/inventory', ['title' => "Kptest Bank $sfx", 'quantity' => 1])[0] === 400, 'Ohne Ort → 400');
        $c->ok($this->req('POST', '/inventory', ['title' => "Kptest Bank $sfx", 'quantity' => -1, 'location' => "Kptest Lager $sfx"])[0] === 400, 'Negative Menge → 400');
        [$s, $item] = $this->req('POST', '/inventory', ['title' => "Kptest Bank $sfx", 'quantity' => '10', 'unit' => 'Stück', 'location' => "Kptest Lager $sfx", 'reason' => 'Inventur']);
        $id = (int) ($item['id'] ?? 0);
        $c->ok($s === 201 && ($item['quantity'] ?? null) === 10 && ($item['created_by_name'] ?? '') === 'Kptest_inv_wart', 'Standardrolle legt einen Eintrag an');
        [$s, $d] = $this->req('POST', '/inventory', ['title' => "Kptest Seil $sfx", 'quantity' => '2,5', 'unit' => 'm', 'location' => "kptest lager $sfx"]);
        $rope = (int) ($d['id'] ?? 0);
        $c->ok($s === 201 && ($d['quantity'] ?? null) === 2.5 && ($d['location'] ?? '') === "Kptest Lager $sfx", 'Dezimalzahl; Ort in der bekannten Schreibweise');
        $c->ok(in_array("Kptest Lager $sfx", (array) $this->req('GET', '/inventory/locations')[1], true), 'Ort unter den Vorschlägen');
        $benchMaterial = (int) ($item['material_id'] ?? 0);
        $ropeMaterial = (int) ($d['material_id'] ?? 0);
        $materials = array_column((array) $this->req('GET', '/inventory/materials')[1], 'title', 'id');
        $c->ok($benchMaterial > 0 && $ropeMaterial > 0 && $benchMaterial !== $ropeMaterial && ($materials[$benchMaterial] ?? '') === "Kptest Bank $sfx", 'Materialliste: je Material eine feste ID');

        $this->d->actAs($admin);
        [$s, $d] = $this->req('PATCH', "/inventory/$id", ['quantity' => 12, 'reason' => 'Nachgezählt']);
        $c->ok($s === 200 && ($d['quantity'] ?? null) === 12, 'Admin ändert die Menge');
        $c->ok(($this->req('PATCH', "/inventory/$id", ['adjust' => -1])[1]['quantity'] ?? null) === 11, 'Minus-Knopf (adjust)');
        $c->ok($this->req('PATCH', "/inventory/$id", ['adjust' => -100])[0] === 400, 'Unter 0 → 400');
        $c->ok($this->req('POST', "/inventory/$id/move", ['quantity' => 12, 'location' => "Kptest Halle $sfx"])[0] === 400, 'Mehr umlagern als vorhanden → 400');
        $c->ok(count((array) $this->req('GET', "/inventory/$id/log")[1]) === 3 && ($this->req('GET', '/inventory')[0] === 200), 'Zu viel: keine Teiländerung, kein Verlauf');
        [$s, $d] = $this->req('POST', "/inventory/$id/move", ['quantity' => 4, 'location' => "Kptest Halle $sfx", 'reason' => 'Fest']);
        $target = (int) ($d['target']['id'] ?? 0);
        $c->ok($s === 200 && ($d['source']['quantity'] ?? null) === 7 && ($d['target']['quantity'] ?? null) === 4 && $target !== $id && ($d['target']['material_id'] ?? 0) === $benchMaterial, 'Teilmenge umlagern → neuer Eintrag desselben Materials am Zielort');
        [$s, $d] = $this->req('POST', "/inventory/$id/move", ['quantity' => 7, 'location' => "KPTEST HALLE $sfx"]);
        $c->ok($s === 200 && is_array($d) && array_key_exists('source', $d) && $d['source'] === null && ($d['target']['id'] ?? 0) === $target && ($d['target']['quantity'] ?? null) === 11, 'Alles umlagern, gleiche Bezeichnung und Einheit → zusammengeführt, Quelle weg');
        [, $log] = $this->req('GET', "/inventory/$id/log");
        $actions = array_column((array) $log, 'action');
        $c->ok($actions === ['move', 'move', 'update', 'update', 'create'], 'Verlauf der Quelle: genau ein Eintrag je Änderung, auch nach dem Wegfallen');
        $c->ok(($log[0]['changes']['move']['source_removed'] ?? null) === true && ($log[0]['user_name'] ?? '') === 'Kptest_inv_admin' && ($log[4]['user_name'] ?? '') === 'Kptest_inv_wart' && ($log[3]['reason'] ?? '') === 'Nachgezählt', 'Verlauf mit Namen, Grund und Umlagern');
        $c->ok(array_column((array) $this->req('GET', "/inventory/$target/log")[1], 'action') === ['move', 'move'], 'Verlauf des Ziels: je Umlagern ein Eintrag');
        [, $all] = $this->req('GET', '/inventory/log', [], ['limit' => '500']);
        $c->ok(count(array_filter((array) $all, static fn (mixed $e): bool => is_array($e) && in_array($e['item_id'] ?? 0, [$id, $target, $rope], true))) === 8, 'Gesamtverlauf');
        [$s, $d] = $this->req('POST', "/inventory/$rope/move", ['quantity' => '2,5', 'location' => "Kptest Halle $sfx"]);
        $c->ok($s === 200 && ($d['target']['id'] ?? 0) === $rope && ($d['target']['location'] ?? '') === "Kptest Halle $sfx", 'Alles ohne passendes Ziel (andere Einheit): nur der Ort ändert sich');

        // Vormerken: über alle Orte, nur wenn genug frei ist; Verfügbarkeit mit Query-Parametern; stornieren
        $from = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');
        $to = (new \DateTimeImmutable('+31 days'))->format('Y-m-d');
        [$s, $r] = $this->req('POST', '/inventory/reservations', ['material_id' => $benchMaterial, 'user_id' => $m, 'quantity' => 5, 'starts_on' => $from, 'ends_on' => $to, 'note' => 'Kptest']);
        $c->ok($s === 201 && ($r['state'] ?? '') === 'reserved' && ($r['quantity'] ?? null) === 5, 'Vormerken für ein Mitglied');
        [$s, $d] = $this->req('GET', '/inventory/availability', [], ['material_id' => (string) $benchMaterial, 'from' => $from, 'to' => $to]);
        $c->ok($s === 200 && ($d['free'] ?? null) === 6 && ($d['stock'] ?? null) === 11, 'Verfügbarkeit im Zeitraum (11 − 5)');
        $c->ok($this->req('POST', '/inventory/reservations', ['material_id' => $benchMaterial, 'user_id' => $m, 'quantity' => 7, 'starts_on' => $to, 'ends_on' => $to])[0] === 400, 'Nicht genug frei → 400');
        $this->d->actAs($m);
        $c->ok(count((array) $this->req('GET', '/me/inventory-reservations')[1]) === 1 && $this->req('POST', '/inventory/reservations', ['material_id' => $benchMaterial, 'user_id' => $m, 'quantity' => 1, 'starts_on' => $from, 'ends_on' => $to])[0] === 403, 'Mitglied sieht eigene Vormerkung, merkt aber nicht vor');
        $this->d->actAs($admin);
        $c->ok(($this->req('POST', '/inventory/reservations/' . (int) ($r['id'] ?? 0) . '/cancel')[1]['state'] ?? '') === 'cancelled', 'Vormerkung stornieren');

        $this->req('PUT', '/admin/features', ['inventory' => false]);
        [$s, $d] = $this->req('GET', '/inventory');
        $c->ok($s === 403 && ($d['code'] ?? '') === 'feature_disabled', 'Bereich aus → 403 feature_disabled');
        $this->req('PUT', '/admin/features', ['inventory' => true]);
        $ok = true;
        foreach ([$target, $rope] as $del) {
            $ok = $this->req('DELETE', "/inventory/$del", ['reason' => 'Kptest aufräumen'])[0] === 200 && $ok;
        }
        $c->ok($ok && $this->req('DELETE', "/inventory/$target")[0] === 404, 'Einträge löschen');
        $c->ok((array_column((array) $this->req('GET', "/inventory/$target/log")[1], 'action')[0] ?? '') === 'delete', 'Verlauf nach dem Löschen lesbar');
        $ok = true;
        foreach ([$benchMaterial, $ropeMaterial] as $del) {
            $ok = $this->req('DELETE', "/inventory/materials/$del")[0] === 200 && $ok;
        }
        $c->ok($ok, 'Materialien ohne Bestand löschen');
    }

    private function accounts(): void
    {
        $c = $this->c;
        $c->section('Konten verwalten');
        $admin = $this->user('kptest_konto_admin', 'admin');
        $this->d->actAs($admin);
        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        [$s, $d] = $this->req('POST', '/users/bulk', ['people' => [['name' => "Kptest Anna $sfx", 'username' => "kptest_anna_$sfx"], ['name' => "Kptest Ben $sfx", 'username' => "kptest_anna_$sfx"]]]);
        $c->ok($s === 400 && str_contains((string) ($d['message'] ?? ''), 'Zeile 2'), 'Mehrere anlegen: doppelter Benutzername → 400, keiner angelegt');
        [$s, $d] = $this->req('POST', '/users/bulk', ['people' => [['name' => "Kptest Anna $sfx", 'username' => "kptest_anna_$sfx"], ['name' => "Kptest Ben $sfx", 'username' => "kptest_ben_$sfx"]]]);
        $ids = array_map('intval', array_column((array) $d, 'id'));
        foreach ($ids as $id) {
            $this->users[] = $id;
        }
        $c->ok($s === 201 && count($ids) === 2 && strlen((string) ($d[0]['password'] ?? '')) >= 12, 'Mehrere anlegen mit Startpasswörtern');
        [$a, $b] = $ids + [0, 0];
        [$s, $p] = $this->req('PATCH', "/members/$a/account", ['name' => "Kptest Anna Neu $sfx", 'email' => "anna_$sfx@example.org"]);
        $c->ok($s === 200 && ($p['name'] ?? '') === "Kptest Anna Neu $sfx" && ($p['email'] ?? '') === "anna_$sfx@example.org", 'Name und E-Mail ändern');
        // Persönliche Angaben (view_personal, manage_personal): Adresse wird geprüft und vereinheitlicht
        $address = ['street' => 'Musterstraße 5a', 'postal_code' => 'D-12345', 'city' => 'Musterstadt', 'country' => 'DE'];
        [$s, $p] = $this->req('PUT', "/members/$a/personal", ['phone' => '+49 171 1234567', 'address' => $address]);
        $c->ok($s === 200 && ($p['address']['house_number'] ?? '') === '5a' && ($p['address']['postal_code'] ?? '') === '12345', 'Adresse speichern: Hausnummer in ihr Feld, PLZ ohne D-');
        $c->ok(($this->req('GET', "/members/$a")[1]['personal']['phone'] ?? '') === '+49 171 1234567', 'Persönliche Angaben auf der Seite der Person');
        $c->ok($this->req('PUT', "/members/$a/personal", ['address' => ['street' => 'Weg', 'postal_code' => '1234', 'city' => 'Ort']])[0] === 400, 'PLZ passt nicht zum Land → 400');
        $this->d->actAs($a);
        [$s, $p] = $this->req('GET', '/me/account');
        $c->ok($s === 200 && ($p['address']['city'] ?? '') === 'Musterstadt', 'Eigene Adresse unter Meins → Konto');
        $c->ok($this->req('GET', "/members/$a")[0] === 403, 'Mitglied ohne Rechte: keine Mitgliedsdetails');
        [$s, $p] = $this->req('PATCH', '/me/account', ['address' => null]);
        $c->ok($s === 200 && array_key_exists('address', (array) $p) && $p['address'] === null && ($p['phone'] ?? '') === '+49 171 1234567', 'Eigene Adresse entfernen, Handynummer bleibt');
        $this->d->actAs($admin);
        $this->req('POST', '/points', ['user_ids' => [$b], 'points' => 2, 'reason' => 'Kptest Konto']);
        $c->ok($this->req('DELETE', "/members/$b")[0] === 200, 'Konto aus der App entfernen');
        $list = array_column((array) $this->req('GET', '/members')[1], 'id');
        $c->ok(!in_array($b, $list, true), 'Entferntes Konto nicht mehr in der Mitgliederliste');
        $detail = $this->req('GET', "/members/$b");
        $c->ok($detail[0] === 404 || ($detail[1]['level'] ?? '') === 'guest', 'Entfernt: gelöscht bzw. (WordPress) Gast ohne Rolle');
        $c->ok($this->req('DELETE', "/members/$admin")[0] === 400, 'Eigenes Konto → 400');
    }

    /** Ehemalige Mitglieder: Rolle Gast (Daten und Anmeldung bleiben), wieder aufnehmen, Import. */
    private function formerMembers(): void
    {
        $c = $this->c;
        $c->section('Ehemalige Mitglieder');
        $admin = $this->user('kptest_ehem_admin', 'admin');
        $m = $this->user('kptest_ehem_m', 'member');
        $this->d->setPassword($m, 'kptest-passwort-1');
        $this->d->actAs($admin);
        $this->req('POST', '/points', ['user_ids' => [$m], 'points' => 3, 'reason' => 'Kptest Ehemalig']);
        // Laufendes Amt (Issue #181): Vorschau, dann endet es mit dem Ausscheiden
        [, $office] = $this->req('POST', '/offices', ['title' => 'Kptest Ehemalig Amt ' . bin2hex(random_bytes(3))]);
        $officeId = (int) ($office['id'] ?? 0);
        [, $term] = $this->req('POST', "/offices/$officeId/terms", ['start_year' => 2020, 'holders' => [['user_id' => $m]]]);
        [$s, $d] = $this->req('GET', "/members/$m/former/offices", [], ['left_on' => '14.03.2024']);
        $c->ok($s === 200 && ($d['end_year'] ?? 0) === 2024 && ($d['terms'][0]['end_year'] ?? 0) === 2024 && ($d['terms'][0]['clamped'] ?? null) === false, 'Vorschau: laufendes Amt endet 2024');
        $c->ok($this->req('GET', "/members/$m/former/offices", [], ['left_on' => 'gestern'])[0] === 400, 'Vorschau mit ungültigem Datum → 400');
        [$s, $d] = $this->req('PUT', "/members/$m/former", ['reason' => 'deceased', 'joined_on' => '1980', 'left_on' => '14.03.2024']);
        $c->ok($s === 200 && ($d['reason'] ?? '') === 'deceased' && ($d['left_on'] ?? '') === '2024-03-14' && ($d['previous_level'] ?? '') === 'member', 'Als verstorben eintragen');
        $c->ok(($d['offices_ended'] ?? null) === 1, 'Ein laufendes Amt beendet');
        [, $all] = $this->req('GET', '/offices');
        $ended = array_values(array_filter((array) ($all['offices'] ?? []), static fn (mixed $o): bool => is_array($o) && ($o['id'] ?? 0) === $officeId))[0]['terms'][0] ?? [];
        $c->ok(($ended['id'] ?? 0) === ($term['id'] ?? -1) && ($ended['end_year'] ?? null) === 2024 && ($ended['current'] ?? null) === false, 'Amtszeit endet mit dem Austrittsjahr');
        $this->req('DELETE', "/offices/$officeId");
        $c->ok(!in_array($m, array_column((array) $this->req('GET', '/members')[1], 'id'), true), 'Nicht mehr in der Mitgliederliste');
        $former = array_column((array) $this->req('GET', '/members/former')[1], null, 'id');
        $c->ok((float) ($former[$m]['points'] ?? 0) === 3.0, 'In der Liste der Ehemaligen, Punkte bleiben');
        $c->ok(($this->req('GET', "/members/$m")[1]['level'] ?? '') === 'guest', 'Rolle Gast');
        $c->ok($this->req('PATCH', "/members/$m/role", ['level' => 'member'])[0] === 400, 'Rolle ändern erst nach „Wieder aufnehmen“ → 400');
        if ($this->d->canAssignAdmin()) {
            $this->d->actAs(null);
            $c->ok($this->req('POST', '/auth/login', ['username' => 'kptest_ehem_m', 'password' => 'kptest-passwort-1'])[0] === 200, 'Anmeldung bleibt möglich');
            $this->d->actAs($admin);
        }
        [$s, $d] = $this->req('DELETE', "/members/$m/former");
        $c->ok($s === 200 && ($d['level'] ?? '') === 'member', 'Wieder aufnehmen: Rolle von vorher');
        $c->ok(in_array($m, array_column((array) $this->req('GET', '/members')[1], 'id'), true), 'Wieder in der Mitgliederliste');

        // Eigenes Konto löschen (ADR 0009): Austritt eingetragen, persönliche Angaben weg, die Chronik bleibt
        $own = $this->user('kptest_ehem_selbst', 'member');
        $this->d->setPassword($own, 'kptest-passwort-1');
        $this->req('POST', '/points', ['user_ids' => [$own], 'points' => 2, 'reason' => 'Kptest Ehemalig']);
        $this->d->actAs($own);
        $c->ok($this->req('POST', '/me/account/delete', ['current_password' => 'falsch'])[0] === 400, 'Eigenes Konto löschen: falsches Passwort → 400');
        $c->ok($this->req('POST', '/me/account/delete', ['current_password' => 'kptest-passwort-1'])[0] === 200, 'Eigenes Konto löschen');
        $this->d->actAs($admin);
        [, $d] = $this->req('GET', "/members/$own");
        $c->ok(($d['former']['reason'] ?? '') === 'left' && ($d['former']['personal_deleted'] ?? false) === true && (float) ($d['points'] ?? 0) === 2.0, 'Als ausgetreten eingetragen, Punkte bleiben');
        if ($this->d->canAssignAdmin()) {
            $c->ok(!$this->d->checkPassword($own, 'kptest-passwort-1'), 'Anmeldung gelöscht');
        }

        $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
        $csv = "Vorname;Nachname;Eintritt;Ausgeschieden;Grund\nKptest$sfx;Altmann;Gründer;01.06.1977;\nKptest$sfx;Seemann;1990;2001;verstorben\n";
        [$s, $d] = $this->req('POST', '/members/former/import', ['csv' => $csv]);
        $c->ok($s === 200 && ($d['new'] ?? 0) === 2 && ($d['applied'] ?? true) === false, 'Import: Vorschau');
        [$s, $d] = $this->req('POST', '/members/former/import', ['csv' => $csv, 'apply' => true]);
        $imported = array_values(array_filter((array) $this->req('GET', '/members/former')[1], static fn (array $f): bool => str_starts_with((string) ($f['name'] ?? ''), "Kptest$sfx ")));
        foreach ($imported as $f) {
            $this->users[] = (int) $f['id'];
        }
        $c->ok($s === 200 && ($d['applied'] ?? false) === true && count($imported) === 2, 'Import: Konten angelegt und als ehemalig eingetragen');
        [$s, $d] = $this->req('POST', '/members/former/import', ['csv' => $csv, 'apply' => true]);
        $c->ok($s === 200 && ($d['new'] ?? -1) === 0 && ($d['existing'] ?? 0) === 2, 'Import: zweiter Lauf legt nichts doppelt an');

        // Mitglieder aus einer Tabelle, mit Ehemaligen (POST /members/import)
        $csv = "Nachname;Vorname;Status;E-Mail;Eintritt;Ausgeschieden;Telefon\nImport$sfx;Kptest;;kptest$sfx@example.org;1999;;0\nAlt$sfx;Kptest;ehemalig;;Gründer;2001;\n";
        [$s, $d] = $this->req('POST', '/members/import', ['csv' => $csv]);
        $c->ok($s === 200 && ($d['new'] ?? null) === ['active' => 1, 'former' => 1, 'no_access' => 0] && ($d['columns']['ignored'][0]['column'] ?? '') === 'Telefon', 'Mitglieder-Import: Vorschau');
        [$s, $d] = $this->req('POST', '/members/import', ['csv' => $csv, 'apply' => true]);
        $created = (array) ($d['created'] ?? []);
        foreach ($created as $u) {
            $this->users[] = (int) $u['id'];
        }
        $former = array_values(array_filter((array) $this->req('GET', '/members/former')[1], static fn (array $f): bool => ($f['name'] ?? '') === "Kptest Alt$sfx"));
        foreach ($former as $f) {
            $this->users[] = (int) $f['id'];
        }
        $c->ok($s === 200 && count($created) === 1 && ($created[0]['password'] ?? '') !== '' && count($former) === 1 && ($former[0]['founder'] ?? false) === true, 'Mitglieder-Import: Mitglied mit Startpasswort, Ehemaliger ohne');
        [$s, $d] = $this->req('POST', '/members/import', ['csv' => $csv, 'apply' => true]);
        $c->ok($s === 200 && ($d['existing'] ?? 0) === 2 && ($d['created'] ?? null) === [], 'Mitglieder-Import: zweiter Lauf legt nichts doppelt an');
        // Mitglied ohne Zugang (z. B. für Chroniken): kein Startpasswort, später „Zugang einrichten“
        [$s, $d] = $this->req('POST', '/users', ['first_name' => 'Kptest', 'last_name' => "Ohne$sfx", 'no_access' => true]);
        $noAccess = (int) ($d['id'] ?? 0);
        if ($noAccess > 0) {
            $this->users[] = $noAccess;
        }
        $c->ok($s === 201 && ($d['no_access'] ?? false) === true && !isset($d['password']), 'Mitglied ohne Zugang anlegen: ohne Startpasswort');
        [, $d] = $this->req('GET', "/members/$noAccess");
        $c->ok(($d['no_access'] ?? null) === true, 'Mitglied ohne Zugang: Marke in den Details');
        [$s, $d] = $this->req('POST', "/members/$noAccess/password");
        $c->ok($s === 200 && ($d['password'] ?? '') !== '' && ($d['username'] ?? '') !== '', 'Zugang einrichten: Startpasswort mit Benutzername');
        [, $d] = $this->req('GET', "/members/$noAccess");
        $c->ok(($d['no_access'] ?? null) === false, 'Nach „Zugang einrichten“ hat das Mitglied Zugang');
    }

    private function events(): void
    {
        $c = $this->c;
        $c->section('Öffentliche Termine');
        $admin = $this->user('kptest_admin4', 'admin');
        $this->d->actAs($admin);
        $tz = new \DateTimeZone('Europe/Berlin');
        $day = static fn (int $n): string => (new \DateTimeImmutable("+$n days", $tz))->format('Y-m-d');

        [$s, $ev1] = $this->req('POST', '/events', ['title' => 'Kptest Sommerfest', 'start_date' => $day(1), 'end_date' => $day(7), 'location' => 'Festplatz', 'url' => 'https://example.org/fest']);
        $c->ok($s === 201 && $ev1['all_day'] === true && $ev1['end'] === $day(8), 'Mehrtägigen Termin anlegen (Ende exklusiv)');
        [$s, $ev2] = $this->req('POST', '/events', ['title' => 'Kptest Vereinsabend', 'start_date' => $day(1), 'start_time' => '19:00', 'end_time' => '23:00']);
        $c->ok($s === 201 && $ev2['all_day'] === false && $ev2['start_time'] === '19:00', 'Termin mit Uhrzeit anlegen');
        [, $old] = $this->req('POST', '/events', ['title' => 'Kptest Alt', 'start_date' => '2020-01-01']);
        $c->ok($this->req('POST', '/events', ['title' => 'X', 'start_date' => '2026-02-30'])[0] === 400, 'Ungültiges Datum → 400');
        $c->ok($this->req('POST', '/events', ['title' => 'X', 'start_date' => $day(7), 'end_date' => $day(1)])[0] === 400, 'Ende vor Start → 400');
        $c->ok($this->req('POST', '/events', ['title' => 'X', 'start_date' => $day(1), 'start_time' => '25:00'])[0] === 400, 'Ungültige Uhrzeit → 400');
        $c->ok($this->req('POST', '/events', ['title' => 'X', 'start_date' => $day(1), 'url' => 'javascript:alert(1)'])[0] === 400, 'javascript:-Link → 400');
        $c->ok($this->req('POST', '/events', ['title' => '<b>X</b>', 'start_date' => $day(1), 'end_time' => '10:00'])[0] === 400, 'Endzeit ohne Startzeit → 400');
        [$s, $d] = $this->req('PATCH', '/events/' . $ev2['id'], ['location' => 'Vereinslokal']);
        $c->ok($s === 200 && $d['location'] === 'Vereinslokal' && $d['start_time'] === '19:00', 'Termin teilweise ändern');
        $c->ok($this->req('PATCH', '/events/999999', ['title' => 'x'])[0] === 404, 'Unbekannter Termin → 404');

        $this->d->actAs(null);
        [, $list] = $this->req('GET', '/events');
        $titles = array_column((array) $list, 'title');
        $c->ok(in_array('Kptest Sommerfest', $titles, true) && !in_array('Kptest Alt', $titles, true), 'Gast sieht kommende, aber keine vergangenen Termine');

        $this->d->actAs($admin);
        foreach ([$ev1['id'], $ev2['id'], $old['id'] ?? 0] as $id) {
            $c->ok($this->req('DELETE', "/events/$id")[0] === 200, "Termin $id löschen");
        }
        $c->ok($this->req('DELETE', '/events/' . $ev1['id'])[0] === 404, 'Gelöschter Termin → 404');
    }

    /** Ein Gerät mit echtem P-256-Schlüssel (der Server prüft ihn), aber ohne Versand. */
    private static function device(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = $key === false ? [] : (array) (openssl_pkey_get_details($key)['ec'] ?? []);
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $raw = "\x04" . str_pad((string) ($ec['x'] ?? ''), 32, "\0", STR_PAD_LEFT) . str_pad((string) ($ec['y'] ?? ''), 32, "\0", STR_PAD_LEFT);
        return ['endpoint' => 'https://fcm.googleapis.com/fcm/send/kptest-' . bin2hex(random_bytes(8)), 'keys' => ['p256dh' => $b64($raw), 'auth' => $b64(random_bytes(16))]];
    }

    /** Web Push (Issue #19): Abos für Konten und Gäste, ohne Nachrichten zu senden. */
    private function push(): void
    {
        $c = $this->c;
        $c->section('Benachrichtigungen');
        $this->d->actAs(null);
        [$s, $d] = $this->req('POST', '/push/status', []);
        $c->ok($s === 200 && is_bool($d['supported'] ?? null), 'POST /push/status öffentlich');
        if (!($d['supported'] ?? false)) {
            $c->ok(true, 'Server ohne Push-Unterstützung: übrige Prüfungen übersprungen');
            return;
        }
        $c->ok(strlen((string) $d['publicKey']) === 87, 'Öffentlicher Schlüssel (65 Bytes, base64url)');
        $guest = self::device();
        $c->ok($this->req('POST', '/me/push', $guest)[0] === 401, 'POST /me/push ohne Anmeldung → 401');
        $c->ok($this->req('POST', '/push', ['endpoint' => 'https://intern.example.test/x'] + $guest)[0] === 400, 'Push-Adresse eines fremden Servers → 400');
        $c->ok($this->req('POST', '/push', $guest + ['types' => ['points']])[0] === 400, 'Gast ohne erlaubte Arten → 400');
        [$s, $d] = $this->req('POST', '/push', $guest + ['types' => ['events', 'points']]);
        $c->ok($s === 200 && $d['types'] === ['events'], 'Gast abonniert nur öffentliche Arten');
        [$s, $d] = $this->req('POST', '/push/status', ['endpoint' => $guest['endpoint'], 'auth' => $guest['keys']['auth']]);
        $c->ok($s === 200 && ($d['subscription']['types'] ?? null) === ['events'] && !in_array('points', array_column((array) $d['types'], 'key'), true), 'Gast sieht sein Abo und nur öffentliche Arten');
        [, $d] = $this->req('POST', '/push/status', ['endpoint' => $guest['endpoint'], 'auth' => self::device()['keys']['auth']]);
        $c->ok(is_array($d) && array_key_exists('subscription', $d) && $d['subscription'] === null, 'Ohne das Geheimnis des Geräts kein Abo sichtbar');
        $c->ok($this->req('PUT', '/push', ['endpoint' => $guest['endpoint'], 'auth' => self::device()['keys']['auth'], 'types' => ['news']])[0] === 404, 'Fremdes Gast-Abo ändern → 404');
        $c->ok($this->req('POST', '/push', ['endpoint' => $guest['endpoint'], 'keys' => self::device()['keys']])[0] === 403, 'Gerät mit anderem Geheimnis übernehmen → 403');

        $this->d->actAs($this->m1);
        [$s, $d] = $this->req('POST', '/me/push', $guest + ['types' => ['points', 'news']]);
        $c->ok($s === 200 && $d['types'] === ['points', 'news'] && $d['details'] === false, 'Mitglied übernimmt das Gerät mit Punkten');
        [$s, $d] = $this->req('PUT', '/me/push', ['endpoint' => $guest['endpoint'], 'details' => true]);
        $c->ok($s === 200 && $d['details'] === true && $d['types'] === ['points', 'news'], 'Details einschalten, Arten bleiben');
        $this->d->actAs($this->m2);
        $c->ok($this->req('PUT', '/me/push', ['endpoint' => $guest['endpoint'], 'types' => ['news']])[0] === 404, 'Abo eines anderen Mitglieds ändern → 404');
        [, $d] = $this->req('DELETE', '/me/push', ['endpoint' => $guest['endpoint']]);
        $c->ok(($d['deleted'] ?? null) === false, 'Abo eines anderen Mitglieds löschen → nichts gelöscht');
        $this->d->actAs(null);
        [, $d] = $this->req('DELETE', '/push', ['endpoint' => $guest['endpoint'], 'auth' => $guest['keys']['auth']]);
        $c->ok(($d['deleted'] ?? null) === false, 'Gast löscht kein Konto-Abo');
        $this->d->actAs($this->m1);
        [, $d] = $this->req('DELETE', '/me/push', ['endpoint' => $guest['endpoint']]);
        $c->ok(($d['deleted'] ?? null) === true, 'Mitglied meldet das Gerät ab');
        // Sitzung beendet, ohne die App abzumelden: Beim nächsten Start gibt das Gerät das Konto-Abo frei.
        $this->req('POST', '/me/push', $guest);
        $this->d->actAs(null);
        $this->req('POST', '/push/status', ['endpoint' => $guest['endpoint'], 'auth' => $guest['keys']['auth']]);
        $this->d->actAs($this->m1);
        [, $d] = $this->req('POST', '/me/push/status', ['endpoint' => $guest['endpoint']]);
        $c->ok(is_array($d) && array_key_exists('subscription', $d) && $d['subscription'] === null, 'Abo eines abgemeldeten Kontos fällt beim nächsten Start weg');

        $c->ok($this->req('GET', '/admin/push')[0] === 403, 'GET /admin/push als Mitglied → 403');
        $admin = $this->user('kptest_admin_push', 'admin');
        $this->d->actAs($admin);
        [$s, $d] = $this->req('GET', '/admin/push');
        $c->ok($s === 200 && is_int($d['devices'] ?? null) && is_int($d['reminderHour'] ?? null), 'GET /admin/push als Admin');
        $hour = (int) ($d['reminderHour'] ?? 18);
        $c->ok($this->req('PATCH', '/admin/push', ['reminder_hour' => 24])[0] === 400, 'Ungültige Stunde → 400');
        [$s, $d] = $this->req('PATCH', '/admin/push', ['reminder_hour' => 7]);
        $c->ok($s === 200 && $d['reminderHour'] === 7, 'Uhrzeit der Erinnerung ändern');
        $this->req('PATCH', '/admin/push', ['reminder_hour' => $hour]);
        // Benachrichtigung am Geburtstag: nur mit dem Bereich Geburtstage
        $c->ok(array_key_exists('birthdays', $d) && ($d['birthdays'] === null || (is_bool($d['birthdays']['enabled'] ?? null) && is_int($d['birthdays']['hour'] ?? null))), 'GET /admin/push nennt die Benachrichtigung am Geburtstag');
        if (is_array($d['birthdays'] ?? null)) {
            $before = $d['birthdays'];
            $c->ok($this->req('PATCH', '/admin/push', ['birthday_hour' => 24])[0] === 400, 'Ungültige Stunde am Geburtstag → 400');
            [$s, $d] = $this->req('PATCH', '/admin/push', ['birthday_notify' => false, 'birthday_hour' => 9]);
            $c->ok($s === 200 && $d['birthdays'] === ['enabled' => false, 'hour' => 9], 'Benachrichtigung am Geburtstag ausschalten und Stunde ändern');
            $this->req('PATCH', '/admin/push', ['birthday_notify' => $before['enabled'], 'birthday_hour' => $before['hour']]);
        }
    }

    /**
     * Fehlermeldungen (Issue #64): nur mit Empfänger (reportUrl in update.json); auch für Gäste, mit Zeitfalle,
     * Honeypot und Einwilligung. Ohne Empfänger antworten die Routen 404, und /config blendet den Knopf aus.
     */
    private function reports(): void
    {
        $c = $this->c;
        $c->section('Fehlermeldungen');
        $this->d->actAs(null);
        [, $config] = $this->req('GET', '/config');
        $c->ok(is_bool($config['reports'] ?? null), '/config sagt, ob Fehlermeldungen möglich sind');
        if (!$config['reports']) {
            [$s, $d] = $this->req('GET', '/reports/form');
            $c->ok($s === 404 && ($d['code'] ?? '') === 'reports_unavailable', 'Ohne Empfänger kein Formular (404)');
            $c->ok($this->req('POST', '/reports', ['description' => 'x', 'consent' => true])[0] === 404, 'Ohne Empfänger keine Meldung (404)');
            return;
        }
        [$s, $form] = $this->req('GET', '/reports/form');
        $c->ok($s === 200 && is_string($form['token'] ?? null) && ($form['details']['role'] ?? '') === 'ohne Anmeldung' && is_string($form['details']['version'] ?? null),
            'Formular für Gäste mit Zeitmarke und den beigefügten Angaben');
        $body = ['token' => $form['token'], 'consent' => true, 'description' => 'Test aus dem Vertragstest', 'page' => '#/termine', 'userAgent' => 'Vertragstest'];
        [$s, $d] = $this->req('POST', '/reports', $body);
        $c->ok($s === 429 && ($d['code'] ?? '') === 'too_fast', 'Sofort abgeschickt → 429 too_fast (Zeitfalle)');
        // Die Zeitmarke gehört zu keinem Konto; das Formular eines Mitglieds nennt dessen Rolle.
        $this->d->actAs($this->m1);
        [, $memberForm] = $this->req('GET', '/reports/form');
        $c->ok(($memberForm['details']['role'] ?? '') !== 'ohne Anmeldung' && ($memberForm['details']['role'] ?? '') !== '', 'Formular nennt die Rolle des Kontos');
        $this->d->actAs(null);
        sleep((int) ($form['minSeconds'] ?? 3));
        $c->ok(($this->req('POST', '/reports', ['consent' => false] + $body)[0]) === 400, 'Ohne Einwilligung → 400');
        $c->ok(($this->req('POST', '/reports', ['description' => ' '] + $body)[0]) === 400, 'Ohne Beschreibung → 400');
        $c->ok(($this->req('POST', '/reports', ['includeName' => true] + $body)[0]) === 400, 'Gast mit Namen → 400');
        $c->ok(($this->req('POST', '/reports', ['screenshot' => ['type' => 'image/png', 'data' => base64_encode('kein Bild')]] + $body)[0]) === 400, 'Kein echtes Bild → 400');
        $c->ok(($this->req('POST', '/reports', ['token' => 'x'] + $body)[1]['code'] ?? '') === 'form_expired', 'Ungültige Zeitmarke → form_expired');
        [$s, $d] = $this->req('POST', '/reports', $body + ['screenshot' => ['type' => 'image/png', 'data' => self::pngBase64()]]);
        $c->ok($s === 201 && ($d['queued'] ?? false) === true, 'Gast meldet einen Fehler mit Bildschirmfoto → 201');
        $this->d->actAs($this->m1);
        [$s] = $this->req('POST', '/reports', ['token' => $memberForm['token'], 'includeName' => true] + $body);
        $c->ok($s === 201, 'Mitglied meldet mit Namen → 201');
        $this->d->actAs(null);
    }

    /**
     * Zugang beantragen (Issue #314), ohne Mailversand: Anfrage, Freigabe mit dem Passwort aus der Anfrage (der Hash
     * muss im jeweiligen Adapter zur Anmeldung taugen), Ablehnung, Rechte.
     */
    private function registrations(): void
    {
        $c = $this->c;
        $c->section('Zugang beantragen');
        $admin = $this->user('kptest_zugang_admin', 'admin');
        $member = $this->user('kptest_zugang_mitglied', 'member');
        $this->d->actAs(null);
        [$s, $d] = $this->req('GET', '/registration/form');
        $c->ok($s === 404 && ($d['code'] ?? '') === 'registration_unavailable', 'Ausgeschaltet: kein Formular (404)');
        $this->d->actAs($member);
        $c->ok($this->req('PUT', '/admin/registration', ['enabled' => true])[0] === 403, 'Einschalten nur für Admins (403)');
        $c->ok($this->req('GET', '/registrations')[0] === 403, 'Anfragen nur mit „Mitglieder anlegen“ (403)');
        $this->d->actAs($admin);
        [$s, $d] = $this->req('PUT', '/admin/registration', ['enabled' => true]);
        $c->ok($s === 200 && ($d['enabled'] ?? false) === true && str_ends_with((string) ($d['link'] ?? ''), '#/registrieren'), 'Admin schaltet „Zugang beantragen“ ein');
        $c->ok($this->req('PUT', '/admin/registration', ['default_role' => 'admin'])[0] === 400, 'Vorgeschlagene Rolle nie Admin (400)');

        $this->d->actAs(null);
        [, $config] = $this->req('GET', '/config');
        $c->ok(($config['registration'] ?? null) === true && array_key_exists('pendingRegistrations', $config) && $config['pendingRegistrations'] === null, '/config: an, Gäste sehen keinen Zähler');
        [$s, $form] = $this->req('GET', '/registration/form');
        $c->ok($s === 200 && is_string($form['token'] ?? null) && is_bool($form['email_confirmation'] ?? null), 'Formular mit Zeitmarke');
        $suffix = substr(bin2hex(random_bytes(3)), 0, 6);
        $body = ['token' => $form['token'], 'consent' => true, 'first_name' => 'Zugang', 'last_name' => 'Test' . $suffix,
            'email' => "zugang.$suffix@example.org", 'username' => "kptest_zugang_$suffix", 'password' => 'Anfrage-Passwort-1'];
        $c->ok(($this->req('POST', '/registration', $body)[1]['code'] ?? '') === 'too_fast', 'Sofort abgeschickt → too_fast (Zeitfalle)');
        sleep((int) ($form['minSeconds'] ?? 3));
        $c->ok($this->req('POST', '/registration', ['consent' => false] + $body)[0] === 400, 'Ohne Einwilligung → 400');
        $c->ok($this->req('POST', '/registration', ['username' => 'kptest_zugang_admin'] + $body)[0] === 400, 'Vergebener Benutzername → 400');
        [$s, $d] = $this->req('POST', '/registration', $body);
        $mail = ($form['email_confirmation'] ?? false) === true;
        $c->ok($s === 201 && ($d['status'] ?? '') === ($mail ? 'confirm_email' : 'pending'), 'Anfrage angenommen');
        if ($mail) {
            // Mit Mailversand müsste erst der Link aus der Mail bestätigt werden; das prüfen die Kern-Tests.
            $this->d->actAs($admin);
            $this->req('PUT', '/admin/registration', ['enabled' => false]);
            return;
        }
        [, $d] = $this->req('POST', '/registration/status', ['username' => $body['username'], 'password' => $body['password']]);
        $c->ok(($d['status'] ?? '') === 'pending', 'Stand der Anfrage: wartet');

        $this->d->actAs($admin);
        [, $list] = $this->req('GET', '/registrations');
        $req = null;
        foreach ($list['requests'] ?? [] as $r) {
            if (($r['username'] ?? '') === $body['username']) {
                $req = $r;
            }
        }
        $c->ok($req !== null && !array_key_exists('password_hash', $req) && ($req['email_confirmed'] ?? true) === false, 'Anfrage in der Liste, ohne Passwort-Hash');
        [, $config] = $this->req('GET', '/config');
        $c->ok(($config['pendingRegistrations'] ?? 0) >= 1, '/config: Zähler für Freigebende');
        $this->d->actAs($member);
        $c->ok($this->req('POST', '/registrations/' . (int) ($req['id'] ?? 0) . '/approve')[0] === 403, 'Mitglied ohne Recht gibt nicht frei (403)');
        $this->d->actAs($admin);
        [$s, $d] = $this->req('POST', '/registrations/' . (int) ($req['id'] ?? 0) . '/approve', ['level' => 'member']);
        $id = (int) ($d['member']['id'] ?? 0);
        if ($id > 0) {
            $this->users[] = $id;
        }
        $c->ok($s === 200 && $id > 0 && ($d['member']['username'] ?? '') === $body['username'], 'Admin gibt frei → Konto angelegt');
        $c->ok($id > 0 && $this->d->checkPassword($id, $body['password']), 'Anmelden mit dem Passwort aus der Anfrage möglich');
        $c->ok($this->req('POST', '/registrations/' . (int) ($req['id'] ?? 0) . '/approve')[0] === 404, 'Schon freigegeben → 404');

        // Zweite Anfrage ablehnen
        $this->d->actAs(null);
        [, $form] = $this->req('GET', '/registration/form');
        sleep((int) ($form['minSeconds'] ?? 3));
        $body2 = ['token' => $form['token'], 'username' => "kptest_zugang2_$suffix", 'email' => "zugang2.$suffix@example.org"] + $body;
        $c->ok($this->req('POST', '/registration', $body2)[0] === 201, 'Zweite Anfrage angenommen');
        $this->d->actAs($admin);
        $second = null;
        foreach ($this->req('GET', '/registrations')[1]['requests'] ?? [] as $r) {
            if (($r['username'] ?? '') === $body2['username']) {
                $second = $r;
            }
        }
        [$s, $d] = $this->req('POST', '/registrations/' . (int) ($second['id'] ?? 0) . '/reject', ['reason' => 'Vertragstest']);
        $c->ok($s === 200 && ($d['rejected'] ?? false) === true, 'Admin lehnt ab');
        $this->d->actAs(null);
        [, $d] = $this->req('POST', '/registration/status', ['username' => $body2['username'], 'password' => $body['password']]);
        $c->ok(($d['status'] ?? '') === 'rejected' && ($d['reason'] ?? '') === 'Vertragstest', 'Stand der Anfrage: abgelehnt mit Begründung');
        $this->d->actAs($admin);
        $this->req('PUT', '/admin/registration', ['enabled' => false]);
        $this->d->actAs(null);
    }

    private function config(): void
    {
        $c = $this->c;
        $c->section('Laufzeit-Konfiguration');
        $this->d->actAs(null);
        [$s, $d] = $this->req('GET', '/config');
        $c->ok($s === 200 && $d['user'] === null && $d['csrf']['token'] === '' && in_array($d['auth']['mode'], ['form', 'redirect'], true), '/config für Gäste ohne Benutzer und Token');
        $c->ok(is_bool($d['features']['points'] ?? null) && is_string($d['version'] ?? null), '/config mit Bereichen und Version');
        $this->d->actAs($this->m1);
        [, $d] = $this->req('GET', '/config');
        $c->ok(($d['user']['id'] ?? 0) === $this->m1 && in_array('member', $d['user']['capabilities'], true) && $d['csrf']['token'] !== '', '/config mit Benutzer, Rechten und Token');
        $c->ok(str_starts_with((string) ($d['csrf']['refreshUrl'] ?? ''), 'http'), '/config nennt die Adresse zum Erneuern des Tokens');
        $exp = array_key_exists('expiresAt', $d['csrf']) ? $d['csrf']['expiresAt'] : 'fehlt';
        $c->ok($exp === null || (is_int($exp) && $exp > time()), '/config nennt den Ablauf des Tokens (Zukunft oder keiner)');
        $c->ok($this->req('GET', '/auth/csrf')[0] === 200, 'Neues CSRF-Token für Angemeldete');
        $this->d->actAs(null);
        $c->ok($this->req('GET', '/auth/csrf')[0] === 401, 'Kein CSRF-Token ohne Anmeldung');
        $c->ok($this->req('GET', '/gibt-es-nicht')[0] === 404, 'Unbekannte Adresse → 404');
    }
}
