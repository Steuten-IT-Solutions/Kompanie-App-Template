<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\Sql\Connection;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ausrüstung je Mitglied (Issue #575): aus dem Inventar ausgeben und zurücknehmen, Verlauf, Rechte, Meine Ausrüstung,
 * Hinweis beim Eintragen als ehemalig, gelöschtes Konto, beide Datenbanken.
 */
final class InventoryEquipmentTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private ?Connection $db = null;
    private int $admin;
    private int $anna;
    private int $ben;
    private int $guest;
    private int $keeper;

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            TestApp::dropTables($this->db);
        }
    }

    /** @param array<string, bool> $features */
    private function setUpApp(string $driver = 'sqlite', array $features = ['inventory' => true]): void
    {
        $this->users = new FakeUsers();
        $this->db = TestApp::connection($driver);
        $clock = new FixedClock(new \DateTimeImmutable('2026-10-20 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->app = TestApp::create($this->db, $this->users, [], null, null, null, $clock, $features);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->anna = $this->users->add('anna', Roles::MEMBER);
        $this->ben = $this->users->add('ben', Roles::MEMBER);
        $this->guest = $this->users->add('gast', Roles::GUEST);
        $this->keeper = $this->users->add('zeugwart', 'inventory');
        $this->users->current = $this->admin;
    }

    private function call(string $method, string $path, array $body = [], ?int $as = -1): Response
    {
        if ($as !== -1) {
            $this->users->current = $as;
        }
        $res = $this->app->api()->handle(new Request($method, $path, [], $body));
        $this->users->current = $this->admin;
        return $res;
    }

    /** @return array<string, mixed> */
    private function ok(string $method, string $path, array $body = [], ?int $as = -1): array
    {
        $res = $this->call($method, $path, $body, $as);
        $this->assertLessThan(300, $res->status, $method . ' ' . $path . ': ' . json_encode($res->data));
        return (array) $res->data;
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return getenv('KOMPANIE_TEST_MYSQL') ? ['sqlite' => ['sqlite'], 'mysql' => ['mysql']] : ['sqlite' => ['sqlite']];
    }

    #[DataProvider('drivers')]
    public function testIssueAndReturn(string $driver): void
    {
        $this->setUpApp($driver);
        $item = $this->ok('POST', '/inventory', ['title' => 'Schärpe', 'quantity' => 10, 'unit' => 'Stück', 'location' => 'Lager']);

        $res = $this->ok('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 2, 'date' => '2026-10-01', 'note' => 'Größe 52'], $this->keeper);
        $this->assertSame(8, $res['item']['quantity'], 'vom Lagerort abgezogen');
        $issue = $res['issue'];
        $this->assertSame(['user_id' => $this->anna, 'name' => 'Anna', 'title' => 'Schärpe', 'unit' => 'Stück', 'location' => 'Lager', 'quantity' => 2, 'issued_on' => '2026-10-01', 'note' => 'Größe 52'], array_intersect_key($issue, array_flip(['user_id', 'name', 'title', 'unit', 'location', 'quantity', 'issued_on', 'note'])));
        $this->assertSame('2026-10-20', $this->ok('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->ben, 'quantity' => '1,5'])['issue']['issued_on'], 'ohne Datum: heute');

        $this->assertSame(400, $this->call('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 7])->status, 'mehr als vorhanden');
        $this->assertSame(400, $this->call('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 1, 'date' => '2026-10-21'])->status, 'nicht in der Zukunft');
        $this->assertSame(404, $this->call('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->guest, 'quantity' => 1])->status, 'keine Gäste');
        $this->assertSame(6.5, $this->ok('GET', '/inventory')[0]['quantity']);

        $all = $this->ok('GET', '/inventory/issues');
        $this->assertSame(['Anna', 'Ben'], array_column($all, 'name'));
        $this->assertCount(1, $this->ok('GET', '/members/' . $this->anna . '/equipment'));

        // Teilweise zurück an den Herkunftsort
        $back = $this->ok('POST', '/inventory/issues/' . $issue['id'] . '/return', ['quantity' => 1], $this->keeper);
        $this->assertSame([$item['id'], 7.5], [$back['item']['id'], $back['item']['quantity']]);
        $this->assertSame(1, $back['issue']['quantity']);
        $this->assertSame(400, $this->call('POST', '/inventory/issues/' . $issue['id'] . '/return', ['quantity' => 2])->status, 'mehr als ausgegeben');
        // Rest an einen anderen Ort: neuer Eintrag mit derselben Bezeichnung
        $back = $this->ok('POST', '/inventory/issues/' . $issue['id'] . '/return', ['location' => 'Schützenhalle']);
        $this->assertSame(['Schützenhalle', 1], [$back['item']['location'], $back['item']['quantity']]);
        $this->assertNull($back['issue'], 'ganz zurück: Ausgabe weg');
        $this->assertSame(404, $this->call('POST', '/inventory/issues/' . $issue['id'] . '/return')->status);
        $this->assertSame([], $this->ok('GET', '/members/' . $this->anna . '/equipment'));

        // Verlauf: Ausgeben am Eintrag im Lager, Zurücknehmen am Eintrag am Ort
        $log = $this->ok('GET', '/inventory/' . $item['id'] . '/log');
        $this->assertSame(['return', 'issue', 'issue', 'create'], array_column($log, 'action'));
        $this->assertSame(['old' => 10, 'new' => 8], ((array) $log[2]['changes'])['quantity']);
        $this->assertSame('Anna', ((array) $log[2]['changes'])['issue']['name']);
        $this->assertSame(['issue_id' => $issue['id'], 'user_id' => $this->anna, 'name' => 'Anna', 'quantity' => 1], ((array) $log[0]['changes'])['return']);

        // Änderungsprotokoll
        $labels = array_column($this->app->db->select('SELECT label FROM {change_log} ORDER BY id'), 'label');
        $this->assertContains('Anna: Schärpe', $labels);
    }

    public function testRights(): void
    {
        $this->setUpApp();
        $item = $this->ok('POST', '/inventory', ['title' => 'Säbel', 'quantity' => 3, 'location' => 'Lager']);
        $this->assertSame(403, $this->call('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 1], $this->anna)->status);
        $this->assertSame(403, $this->call('GET', '/inventory/issues', [], $this->anna)->status);
        $this->assertSame(403, $this->call('GET', '/members/' . $this->ben . '/equipment', [], $this->anna)->status);
        $issue = $this->ok('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 1, 'note' => 'Nr. 12'])['issue'];
        $this->assertSame(403, $this->call('POST', '/inventory/issues/' . $issue['id'] . '/return', [], $this->anna)->status);

        // Meine Ausrüstung: nur lesen, ohne Recht für das Inventar
        $mine = $this->ok('GET', '/me/equipment', [], $this->anna);
        $this->assertSame([['Säbel', 1, 'Nr. 12']], array_map(static fn (array $i): array => [$i['title'], $i['quantity'], $i['note']], $mine));
        $this->assertSame([], $this->ok('GET', '/me/equipment', [], $this->ben));
        $this->assertSame(1, $this->ok('GET', '/config', [], $this->anna)['myEquipment']);
        $this->assertSame(0, $this->ok('GET', '/config', [], $this->ben)['myEquipment']);
        $this->assertNull($this->ok('GET', '/config', [], null)['myEquipment']);
    }

    public function testWithoutInventory(): void
    {
        $this->setUpApp('sqlite', ['inventory' => false]);
        $this->assertNull($this->ok('GET', '/config', [], $this->anna)['myEquipment']);
        $this->assertSame(403, $this->call('GET', '/me/equipment', [], $this->anna)->status);
        $this->assertNull($this->ok('GET', '/members/' . $this->anna . '/former/offices')['equipment']);
    }

    public function testFormerHintAndDeletedAccount(): void
    {
        $this->setUpApp();
        $item = $this->ok('POST', '/inventory', ['title' => 'Hut', 'quantity' => 5, 'location' => 'Lager']);
        $this->ok('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 4]);
        $this->assertSame(4, $this->ok('GET', '/members/' . $this->anna . '/former/offices')['equipment']);
        $this->assertSame(0, $this->ok('GET', '/members/' . $this->ben . '/former/offices')['equipment']);

        // Eintragen als ehemalig geht trotzdem; danach keine neue Ausgabe mehr
        $this->ok('PUT', '/members/' . $this->anna . '/former', ['reason' => 'left', 'left_on' => '2026-10-01']);
        $this->assertSame(404, $this->call('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 1])->status);

        // Gelöschtes Konto: Die Ausgabe bleibt mit dem gespeicherten Namen
        $this->app->userDeleted($this->anna);
        $this->users->removeAccount($this->anna);
        $issues = $this->ok('GET', '/inventory/issues');
        $this->assertSame([['user_id' => null, 'name' => 'Anna', 'deleted' => true, 'quantity' => 4]], array_map(static fn (array $i): array => array_intersect_key($i, array_flip(['name', 'user_id', 'deleted', 'quantity'])), $issues));
        $this->ok('POST', '/inventory/issues/' . $issues[0]['id'] . '/return');
        $this->assertSame(5, $this->ok('GET', '/inventory')[0]['quantity']);
        $this->assertContains('inventory_issues', Backup::CORE_TABLES);
    }
}
