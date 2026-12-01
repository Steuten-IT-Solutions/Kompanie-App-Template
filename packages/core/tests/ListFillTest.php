<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\ListService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\UserData;
use KompanieApp\Core\Tests\Support\FakeMailer;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\NullScheduler;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Listen zum Ausfüllen (Issue #572): Eingabespalten, Werte mit festen Kennungen, Freigabe für die Personen der Liste,
 * eigene und übernommene Zeilen, Sichtbarkeit, Ausfüllschluss mit Erinnerung, Recht edit_list_rows, Zählung für die
 * Kachel und Änderungsprotokoll.
 */
final class ListFillTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private FixedClock $clock;
    private int $admin;
    private int $anna;
    private int $bernd;
    private int $cand;
    private string $young;
    /** Konto mit Mitgliederbereich und manage_lists, aber ohne edit_list_rows */
    private int $lister;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-10-22 12:00:00'));
        $features = ['events' => false, 'calendar' => false, 'news' => false, 'gallery' => false, 'directory' => true, 'lists' => true];
        $this->app = TestApp::create(TestApp::connection(), $this->users, [], null, null, null, $this->clock, $features, [], new NullScheduler(), null, null, new FakeMailer());
        $this->admin = $this->users->create('Ada', 'Zander', 'admin', 'admin@example.org', 'geheim123', Roles::ADMIN);
        $this->users->current = $this->admin;
        // Mails konfiguriert: Benachrichtigungen gehen dann auch per Mail (notification_mails, zum Nachsehen im Test)
        $this->ok($this->admin, 'PATCH', '/admin/mail', ['from' => 'info@example.org', 'host' => 'smtp.example.org', 'port' => 587, 'secure' => 'starttls', 'user' => 'info', 'password' => 'geheim']);
        // Eine Rolle ohne Mitgliederbereich (wie Anwärter), die eine Liste als Gruppe wählen kann
        $roles = $this->ok($this->admin, 'POST', '/admin/roles', ['label' => 'Jugend', 'capabilities' => ['calendar']]);
        $this->young = (string) array_column($roles, 'key', 'label')['Jugend'];
        $this->anna = $this->users->create('Anna', 'Müller', 'anna', 'anna@example.org', 'geheim123');
        $this->bernd = $this->users->create('Bernd', 'Özdemir', 'bernd', 'bernd@example.org', 'geheim123');
        $this->cand = $this->users->create('Carl', 'Anwärter', 'carl', 'carl@example.org', 'geheim123', $this->young);
        $this->lister = $this->users->create('Lena', 'Listig', 'lena', 'lena@example.org', 'geheim123');
        $lister = $this->lister;
        $this->users->capabilities = static fn (string $level, int $id): array => $id === $lister
            ? [...TestApp::capabilities(['member']), Capability::ViewLists, Capability::ManageLists]
            : Roles::templateCapabilities($level);
        $this->users->current = $this->admin;
    }

    private function call(?int $user, string $method, string $path, array $body = []): Response
    {
        $this->users->current = $user;
        try {
            return $this->app->api()->handle(new Request($method, $path, [], $body));
        } finally {
            $this->users->current = $this->admin;
        }
    }

    /** @return array<string, mixed> */
    private function ok(?int $user, string $method, string $path, array $body = []): array
    {
        $res = $this->call($user, $method, $path, $body);
        $this->assertLessThan(300, $res->status, $method . ' ' . $path . ': ' . json_encode($res->data));
        return json_decode((string) json_encode($res->data), true);
    }

    /**
     * Liste mit Name, Text-, Haken-, Zahl- und Auswahlspalte, den Mitgliedern und zwei freien Zeilen („Fahrer“).
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function fillList(array $changes = []): array
    {
        $list = $this->ok($this->admin, 'POST', '/lists', ['title' => 'Grillfest', 'columns' => [
            ['kind' => 'field', 'field' => 'name'],
            ['kind' => 'blank', 'label' => 'Ich bringe', 'input' => 'text'],
            ['kind' => 'blank', 'label' => 'Dabei', 'input' => 'check'],
            ['kind' => 'blank', 'label' => 'Personen', 'input' => 'number'],
            ['kind' => 'blank', 'label' => 'Essen', 'input' => 'choice', 'choices' => ['Wurst', ' Vegetarisch ', 'Wurst', '']],
            ['kind' => 'blank', 'label' => 'Unterschrift'],
        ]]);
        $list = $this->ok($this->admin, 'POST', "/lists/{$list['id']}/sync-members", ['apply' => true])['list'];
        return $this->save($list, $changes + ['rows' => [...self::rowsIn($list), ['kind' => 'free', 'name' => 'Fahrer'], ['kind' => 'free', 'name' => 'Fahrer']]]);
    }

    /**
     * @param array<string, mixed> $list
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function save(array $list, array $changes): array
    {
        $in = ['title' => $list['title'], 'columns' => $list['columns'], 'rows' => self::rowsIn($list), 'groups' => $list['groups']];
        return $this->ok($this->admin, 'PUT', '/lists/' . $list['id'], $changes + $in);
    }

    /**
     * Zeilen zum Speichern, wie die App sie schickt (mit Kennung).
     *
     * @param array<string, mixed> $list
     * @return list<array<string, mixed>>
     */
    private static function rowsIn(array $list): array
    {
        return array_map(static fn (array $r): array => $r['kind'] === 'free'
            ? ['kind' => 'free', 'name' => $r['name'], 'key' => $r['key']]
            : ['kind' => 'member', 'user_id' => $r['user_id'], 'key' => $r['key']], $list['rows']);
    }

    /** @param array<string, mixed> $list */
    private static function col(array $list, string $label): string
    {
        foreach ($list['columns'] as $c) {
            if ($c['label'] === $label) {
                return $c['key'];
            }
        }
        throw new \LogicException($label);
    }

    /** @param array<string, mixed> $list */
    private function row(array $list, int|string $who): string
    {
        foreach ($list['rows'] as $r) {
            if (is_int($who) ? ($r['user_id'] ?? null) === $who : ($r['kind'] === 'free' && $r['name'] === $who)) {
                return $r['key'];
            }
        }
        throw new \LogicException((string) $who);
    }

    /**
     * @param array<string, mixed> $list
     * @return array<string, mixed>
     */
    private function cell(?int $user, array $list, string $row, string $col, mixed $value, bool $claim = true): Response
    {
        return $this->call($user, 'PUT', "/lists/{$list['id']}/cells", ['row' => $row, 'column' => $col, 'value' => $value, 'claim' => $claim]);
    }

    /** @return array<string, array<string, string>> Zeile => Spalte => Wert */
    private function cells(int $id): array
    {
        return $this->app->lists()->repository()->values($id);
    }

    public function testInputColumnsAndStableKeys(): void
    {
        $list = $this->fillList();
        $this->assertSame(['', 'text', 'check', 'number', 'choice', ''], array_column($list['columns'], 'input'));
        $this->assertSame(['Wurst', 'Vegetarisch'], $list['columns'][4]['choices'], 'ohne leere und doppelte');
        $this->assertCount(6, array_unique(array_column($list['columns'], 'key')));
        $this->assertFalse($list['shared']);
        $this->assertSame('all', $list['visibility']);

        $text = self::col($list, 'Ich bringe');
        $choice = self::col($list, 'Essen');
        $annaRow = $this->row($list, $this->anna);
        $this->assertSame(200, $this->cell($this->admin, $list, $annaRow, $text, 'Salat')->status);
        $this->assertSame(200, $this->cell($this->admin, $list, $annaRow, $choice, 'Wurst')->status);

        // Umsortieren behält Kennungen und Werte
        $rows = array_reverse(self::rowsIn($list));
        $cols = array_reverse($list['columns']);
        $saved = $this->save($list, ['rows' => $rows, 'columns' => $cols]);
        $this->assertSame($text, self::col($saved, 'Ich bringe'));
        $this->assertSame(['Salat', 'Wurst'], [$this->cells($list['id'])[$annaRow][$text], $this->cells($list['id'])[$annaRow][$choice]]);

        // Ältere App ohne Kennungen: Spalten über die Reihenfolge, Mitgliedszeilen über das Konto
        $plain = array_map(static fn (array $c): array => array_diff_key($c, ['key' => 1, 'input' => 1, 'choices' => 1]), $saved['columns']);
        $old = $this->save($saved, ['columns' => $plain, 'rows' => array_map(static fn (array $r): array => array_diff_key($r, ['key' => 1]), self::rowsIn($saved))]);
        $this->assertSame(array_column($saved['columns'], 'key'), array_column($old['columns'], 'key'));
        $this->assertSame(array_column($saved['columns'], 'input'), array_column($old['columns'], 'input'), 'ohne input bleibt die Art');
        $this->assertSame('Salat', $this->cells($list['id'])[$annaRow][$text] ?? null);

        // Eine Möglichkeit der Auswahl fällt weg: der Wert auch; Spalte entfernt: ihre Werte auch
        $cols = array_map(static fn (array $c): array => $c['key'] === $choice ? ['choices' => ['Vegetarisch']] + $c : $c, $old['columns']);
        $cols = array_values(array_filter($cols, static fn (array $c): bool => $c['key'] !== $text));
        $this->save($old, ['columns' => $cols]);
        $this->assertSame([], $this->cells($list['id']));

        // Kopie ohne Werte, Übernahmen und Freigabe
        $this->assertSame(200, $this->cell($this->admin, $old, $annaRow, self::col($old, 'Personen'), '2')->status);
        $copy = $this->ok($this->admin, 'POST', "/lists/{$list['id']}/copy");
        $this->assertSame([], $this->cells($copy['id']));
        $this->assertFalse($copy['shared']);
        $this->assertContains('list_values', Backup::CORE_TABLES);
    }

    public function testValidation(): void
    {
        $list = $this->fillList();
        $base = ['title' => 'Grillfest', 'rows' => self::rowsIn($list)];
        foreach ([
            ['columns' => [['kind' => 'blank', 'input' => 'datei']]],
            ['columns' => [['kind' => 'blank', 'input' => 'choice', 'choices' => ['', ' ']]]],
            ['columns' => [['kind' => 'blank', 'input' => 'choice', 'choices' => range(1, 21)]]],
            ['columns' => [['kind' => 'blank', 'label' => 'Papier']], 'shared' => true],
            ['visibility' => 'geheim', 'columns' => $list['columns']],
            ['fill_until' => '2026-13-01T10:00', 'columns' => $list['columns']],
        ] as $i => $bad) {
            $res = $this->call($this->admin, 'PUT', '/lists/' . $list['id'], $bad + $base);
            $this->assertSame(400, $res->status, 'Fall ' . $i . ': ' . json_encode($res->data));
        }
        $row = $this->row($list, $this->anna);
        foreach ([
            ['Personen', 'zwei'], ['Personen', '1.2345'], ['Essen', 'Fisch'], ['Ich bringe', "zwei\nZeilen"], ['Ich bringe', str_repeat('x', 201)], ['Dabei', 'ja'],
        ] as [$col, $value]) {
            $this->assertSame(400, $this->cell($this->admin, $list, $row, self::col($list, $col), $value)->status, $col . ': ' . $value);
        }
        $this->assertSame(404, $this->cell($this->admin, $list, $row, self::col($list, 'Unterschrift'), 'x')->status, 'Spalte auf Papier');
        $this->assertSame(404, $this->cell($this->admin, $list, 'r-gibt-es-nicht', self::col($list, 'Dabei'), true)->status);
        $this->cell($this->admin, $list, $row, self::col($list, 'Personen'), '1.5');
        $this->cell($this->admin, $list, $row, self::col($list, 'Dabei'), true);
        $this->assertSame(['1,5', '1'], [$this->cells($list['id'])[$row][self::col($list, 'Personen')], $this->cells($list['id'])[$row][self::col($list, 'Dabei')]]);
    }

    public function testMembersFillOwnRowsAndTakeFreeOnes(): void
    {
        $list = $this->fillList();
        $text = self::col($list, 'Ich bringe');
        $annaRow = $this->row($list, $this->anna);
        // Nicht freigegeben: nur sichtbar für die mit edit_list_rows
        $this->assertSame(404, $this->call($this->anna, 'GET', "/fill-lists/{$list['id']}")->status);
        $this->assertSame([], $this->ok($this->anna, 'GET', '/fill-lists'));
        $this->assertSame(['lists' => 0, 'open' => 0], $this->ok($this->anna, 'GET', '/config')['listsToFill']);

        $list = $this->save($list, ['shared' => true]);
        $this->assertSame(['lists' => 1, 'open' => 1], $this->ok($this->anna, 'GET', '/config')['listsToFill']);
        $fill = $this->ok($this->anna, 'GET', "/fill-lists/{$list['id']}");
        $this->assertFalse($fill['can_claim'], 'Anna hat eine eigene Zeile');
        $editable = array_column(array_map(static fn (array $r): array => [$r['key'], $r['editable']], $fill['rows']), 1, 0);
        $this->assertSame([$annaRow], array_keys(array_filter($editable)));

        $this->assertSame(200, $this->cell($this->anna, $list, $annaRow, $text, 'Salat')->status);
        $this->assertSame(403, $this->cell($this->anna, $list, $this->row($list, $this->bernd), $text, 'Bier')->status);
        $this->assertSame(403, $this->cell($this->anna, $list, $this->row($list, 'Fahrer'), $text, 'Auto')->status, 'mit eigener Zeile keine freie');
        $this->assertSame(['lists' => 1, 'open' => 0], $this->ok($this->anna, 'GET', '/config')['listsToFill']);

        // Ohne eigene Zeile (Anwärter gehören erst mit ihrer Gruppe dazu): eine leere freie Zeile übernehmen
        $this->assertSame(404, $this->call($this->cand, 'GET', "/fill-lists/{$list['id']}")->status);
        $list = $this->save($list, ['groups' => ['members', $this->young]]);
        $this->assertTrue($this->ok($this->cand, 'GET', "/fill-lists/{$list['id']}")['can_claim']);
        $fahrer = array_values(array_filter($list['rows'], static fn (array $r): bool => $r['kind'] === 'free'));
        $this->assertSame(200, $this->cell($this->cand, $list, $fahrer[0]['key'], $text, 'Auto mit 4 Plätzen')->status);
        $this->assertSame(403, $this->cell($this->cand, $list, $fahrer[1]['key'], $text, 'Noch ein Auto')->status, 'höchstens eine Zeile je Person');
        $detail = $this->ok($this->admin, 'GET', "/lists/{$list['id']}");
        $this->assertSame([$this->cand, 'Carl Anwärter'], [$detail['rows'][count($detail['rows']) - 2]['owner_id'], $detail['rows'][count($detail['rows']) - 2]['owner_name']]);
        $this->assertSame(403, $this->cell($this->anna, $list, $fahrer[0]['key'], $text, 'weg')->status, 'übernommene Zeile gehört Carl');
        // Ganz leeren gibt die Zeile wieder frei
        $this->assertSame(200, $this->cell($this->cand, $list, $fahrer[0]['key'], $text, '')->status);
        $this->assertNull($this->ok($this->admin, 'GET', "/lists/{$list['id']}")['rows'][count($detail['rows']) - 2]['owner_id']);

        // edit_list_rows (Admin) ändert jede Zeile, ohne zu übernehmen, wenn er es nicht will
        $this->assertSame(200, $this->cell($this->admin, $list, $this->row($list, $this->bernd), $text, 'Bier')->status);
        $this->assertSame(200, $this->cell($this->admin, $list, $fahrer[1]['key'], $text, 'Bus', false)->status);
        $this->assertNull($this->ok($this->admin, 'GET', "/lists/{$list['id']}")['rows'][count($detail['rows']) - 1]['owner_id']);
        // manage_lists ohne edit_list_rows: nur die eigene Zeile
        $this->assertSame(403, $this->cell($this->lister, $list, $annaRow, $text, 'anders')->status);
        $this->assertSame(200, $this->cell($this->lister, $list, $this->row($list, $this->lister), $text, 'Kohle')->status);
    }

    public function testVisibilityOwn(): void
    {
        $list = $this->fillList(['shared' => true, 'visibility' => 'own']);
        $rows = $this->ok($this->anna, 'GET', "/fill-lists/{$list['id']}")['rows'];
        $this->assertSame([[$this->anna, true]], array_map(static fn (array $r): array => [$r['user_id'] ?? null, $r['own']], $rows));
        // Wer Listen sieht (view_lists), sieht alles
        $this->assertCount(count($list['rows']), $this->ok($this->lister, 'GET', "/fill-lists/{$list['id']}")['rows']);
        // Ohne eigene Zeile: die freien zum Übernehmen
        $list = $this->save($list, ['groups' => ['members', $this->young]]);
        $this->assertSame(['free', 'free'], array_column($this->ok($this->cand, 'GET', "/fill-lists/{$list['id']}")['rows'], 'kind'));
    }

    public function testDeadlineAndReminder(): void
    {
        $list = $this->fillList(['shared' => true, 'fill_until' => '2026-10-24T18:00']);
        $this->assertSame('2026-10-24T16:00:00+00:00', $list['fill_until'], 'Ortszeit der Kompanie, gespeichert in UTC');
        $text = self::col($list, 'Ich bringe');

        $this->assertSame(0, $this->app->lists()->sendReminders(), 'noch mehr als 24 Stunden');
        $this->clock->at = new \DateTimeImmutable('2026-10-23 17:00:00 UTC');
        $this->cell($this->anna, $list, $this->row($list, $this->anna), $text, 'Salat');
        $this->assertSame(1, $this->app->lists()->sendReminders());
        $this->assertSame(0, $this->app->lists()->sendReminders(), 'nur einmal');
        $mails = array_map('intval', array_column($this->app->db->select("SELECT user_id FROM {notification_mails} WHERE type = ? AND title LIKE 'Bitte noch%'", [PushService::TYPE_LISTS]), 'user_id'));
        $this->assertNotContains($this->anna, $mails, 'Anna hat schon eingetragen');
        $this->assertContains($this->bernd, $mails);

        // Neuer Ausfüllschluss: wieder eine Erinnerung
        $list = $this->save($list, ['fill_until' => '2026-10-24T18:30']);
        $this->assertSame(1, $this->app->lists()->sendReminders());

        $this->clock->at = new \DateTimeImmutable('2026-10-24 18:00:00 UTC');
        $fill = $this->ok($this->bernd, 'GET', "/fill-lists/{$list['id']}");
        $this->assertTrue($fill['closed']);
        $this->assertSame([], array_filter(array_column($fill['rows'], 'editable')));
        $this->assertSame(403, $this->cell($this->bernd, $list, $this->row($list, $this->bernd), $text, 'zu spät')->status);
        $this->assertSame(['lists' => 1, 'open' => 0], $this->ok($this->bernd, 'GET', '/config')['listsToFill']);
        // manage_lists darf nach dem Schluss noch (die eigene Zeile)
        $this->assertSame(200, $this->cell($this->lister, $list, $this->row($list, $this->lister), $text, 'Nachtrag')->status);
    }

    public function testNotificationOnFirstShare(): void
    {
        $list = $this->fillList();
        $this->assertSame(0, (int) $this->app->db->scalar('SELECT COUNT(*) FROM {notification_mails} WHERE type = ?', [PushService::TYPE_LISTS]));
        $list = $this->save($list, ['shared' => true]);
        $to = array_map('intval', array_column($this->app->db->select('SELECT user_id FROM {notification_mails} WHERE type = ?', [PushService::TYPE_LISTS]), 'user_id'));
        sort($to);
        $this->assertSame([$this->anna, $this->bernd, $this->lister], $to, 'alle mit offener Zeile außer der Person, die freigibt');
        // Zurücknehmen und wieder freigeben: keine zweite Nachricht
        $list = $this->save($list, ['shared' => false]);
        $this->save($list, ['shared' => true]);
        $this->assertSame(3, (int) $this->app->db->scalar('SELECT COUNT(*) FROM {notification_mails} WHERE type = ?', [PushService::TYPE_LISTS]));
        $this->assertContains(PushService::TYPE_LISTS, array_keys($this->app->push()->types()));
    }

    public function testChangeLogAndDeletedAccount(): void
    {
        $list = $this->fillList(['shared' => true]);
        $text = self::col($list, 'Ich bringe');
        $annaRow = $this->row($list, $this->anna);
        $this->cell($this->anna, $list, $annaRow, $text, 'Salat');
        $this->cell($this->anna, $list, $annaRow, $text, 'Nudelsalat');
        $entries = $this->app->db->select("SELECT label, changes FROM {change_log} WHERE type = 'Eintrag in einer Liste' ORDER BY id");
        $this->assertCount(2, $entries);
        $this->assertSame('Grillfest: Anna Müller – Ich bringe', $entries[1]['label']);
        $this->assertStringContainsString('Nudelsalat', (string) $entries[1]['changes']);
        $this->assertStringContainsString('Salat', (string) $entries[1]['changes']);

        // Konto gelöscht: seine Einträge verschwinden mit der Verknüpfung
        $this->assertTrue(UserData::purge($this->app->db, $this->anna));
        $this->assertArrayNotHasKey($annaRow, $this->cells($list['id']));
        $this->assertSame(ListService::REMIND_INTERVAL, \KompanieApp\Core\App::TASKS[ListService::REMIND_TASK]);
    }
}
