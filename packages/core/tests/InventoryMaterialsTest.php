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
 * Materialliste im Inventar: Einträge je Ort und Ausgaben verweisen auf ein Material statt über den Namen; Zuordnung
 * vorhandener Einträge, Ändern für alle Orte, Umlagern und Zurücknehmen über das Material, Löschen, beide Datenbanken.
 */
final class InventoryMaterialsTest extends TestCase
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

    /** Eintrag wie von einer älteren Version (ohne Material) */
    private function legacyItem(string $title, string $unit, string $location, string $quantity, string $category = '', bool $deleted = false): int
    {
        $now = '2026-10-01 10:00:00';
        return $this->app->db->insert('inventory_items', [
            'title' => $title, 'category' => $category, 'quantity' => $quantity, 'unit' => $unit, 'location' => $location, 'note' => '',
            'created_by' => $this->admin, 'created_at' => $now, 'updated_by' => $this->admin, 'updated_at' => $now,
        ] + ($deleted ? ['deleted_at' => $now, 'deleted_by' => $this->admin] : []));
    }

    #[DataProvider('drivers')]
    public function testExistingItemsAreAssigned(string $driver): void
    {
        $this->setUpApp($driver);
        $a = $this->legacyItem('Ärmelband', 'Stück', 'Lager', '4.000');
        $b = $this->legacyItem('ärmelband', 'stück', 'Halle', '2.000', 'Uniform');
        $c = $this->legacyItem('Ärmelband', 'Meter', 'Lager', '1.500');
        $d = $this->legacyItem('Fahne', '', 'Keller', '1.000', '', true);

        $items = $this->ok('GET', '/inventory');
        $byId = array_column($items, null, 'id');
        $this->assertSame($byId[$a]['material_id'], $byId[$b]['material_id'], 'gleiche Bezeichnung und Einheit, auch mit Umlaut in anderer Schreibweise');
        $this->assertNotSame($byId[$a]['material_id'], $byId[$c]['material_id'], 'andere Einheit: anderes Material');
        $materials = $this->ok('GET', '/inventory/materials');
        $rows = array_map(static fn (array $m): array => [$m['title'], $m['unit'], $m['category']], $materials);
        sort($rows); // die App sortiert selbst (nach Sprache); die Datenbank nach Bytes
        $this->assertSame([['Fahne', null, null], ['Ärmelband', 'Meter', null], ['Ärmelband', 'Stück', 'Uniform']], $rows);
        $this->assertNotNull($this->app->db->selectOne('SELECT material_id FROM {inventory_items} WHERE id = ?', [$d])['material_id'], 'auch gelöschte');

        // Ein Eintrag einer älteren Version (nach dem Zurückrollen) kommt zum vorhandenen Material
        $e = $this->legacyItem('ÄRMELBAND', 'Stück', 'Keller', '1.000');
        $this->app = TestApp::create($this->db, $this->users, [], null, null, null, new FixedClock(new \DateTimeImmutable('2026-10-20 12:00:00', new \DateTimeZone('Europe/Berlin'))), ['inventory' => true]);
        $byId = array_column($this->ok('GET', '/inventory'), null, 'id');
        $this->assertSame($byId[$a]['material_id'], $byId[$e]['material_id']);
        $this->assertCount(3, $this->ok('GET', '/inventory/materials'));
    }

    #[DataProvider('drivers')]
    public function testCreateChangeMoveAndReturn(string $driver): void
    {
        $this->setUpApp($driver);
        $lager = $this->ok('POST', '/inventory', ['title' => 'Bierzeltgarnitur', 'quantity' => 10, 'unit' => 'Stück', 'location' => 'Lager', 'category' => 'Feste']);
        // Gleiche Bezeichnung und Einheit: dasselbe Material, Schreibweise und Kategorie vom Material
        $halle = $this->ok('POST', '/inventory', ['title' => 'bierzeltgarnitur', 'quantity' => 2, 'unit' => 'stück', 'location' => 'Halle']);
        $this->assertSame($lager['material_id'], $halle['material_id']);
        $this->assertSame(['Bierzeltgarnitur', 'Stück', 'Feste'], [$halle['title'], $halle['unit'], $halle['category']]);
        // Per material_id
        $keller = $this->ok('POST', '/inventory', ['material_id' => $lager['material_id'], 'quantity' => 0, 'location' => 'Keller']);
        $this->assertSame(['Bierzeltgarnitur', 'Stück'], [$keller['title'], $keller['unit']]);
        $this->assertSame(404, $this->call('POST', '/inventory', ['material_id' => 999, 'location' => 'Keller'])->status);

        // Material umbenennen: gilt für alle Orte, Verlauf je Eintrag
        $m = $this->ok('PATCH', '/inventory/materials/' . $lager['material_id'], ['title' => 'Festzeltgarnitur', 'reason' => 'neuer Name'], $this->keeper);
        $this->assertSame('Festzeltgarnitur', $m['title']);
        $this->assertSame(['Festzeltgarnitur'], array_values(array_unique(array_column($this->ok('GET', '/inventory'), 'title'))));
        $log = $this->ok('GET', '/inventory/' . $halle['id'] . '/log');
        $this->assertSame(['old' => 'Bierzeltgarnitur', 'new' => 'Festzeltgarnitur'], ((array) $log[0]['changes'])['title']);
        // Ändern am Eintrag geht auch ans Material
        $this->ok('PATCH', '/inventory/' . $halle['id'], ['category' => 'Zelt', 'note' => 'hinten links']);
        $this->assertSame(['Zelt'], array_values(array_unique(array_column($this->ok('GET', '/inventory'), 'category'))));
        // Ein anderes Material mit derselben Bezeichnung und Einheit gibt es nicht doppelt
        $hut = $this->ok('POST', '/inventory', ['title' => 'Hut', 'quantity' => 1, 'unit' => 'Stück', 'location' => 'Lager']);
        $this->assertSame(400, $this->call('PATCH', '/inventory/materials/' . $hut['material_id'], ['title' => 'festzeltgarnitur'])->status);
        $this->assertSame(403, $this->call('PATCH', '/inventory/materials/' . $hut['material_id'], ['title' => 'Mütze'], $this->anna)->status);

        // Umlagern findet den Zielort über das Material
        $moved = $this->ok('POST', '/inventory/' . $lager['id'] . '/move', ['quantity' => 3, 'location' => 'halle']);
        $this->assertSame([$halle['id'], 5], [$moved['target']['id'], $moved['target']['quantity']]);
        // Ausgeben und zurück an einen neuen Ort: neuer Eintrag desselben Materials
        $issue = $this->ok('POST', '/inventory/' . $lager['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 2])['issue'];
        $this->assertSame($lager['material_id'], $issue['material_id']);
        $back = $this->ok('POST', '/inventory/issues/' . $issue['id'] . '/return', ['location' => 'Garage']);
        $this->assertSame([$lager['material_id'], 'Garage', 2], [$back['item']['material_id'], $back['item']['location'], $back['item']['quantity']]);

        $labels = array_column($this->app->db->select('SELECT label FROM {change_log} ORDER BY id'), 'label');
        $this->assertContains('Festzeltgarnitur', $labels);
    }

    public function testDeleteMaterial(): void
    {
        $this->setUpApp();
        $item = $this->ok('POST', '/inventory', ['title' => 'Säbel', 'quantity' => 2, 'location' => 'Lager']);
        $empty = $this->ok('POST', '/inventory', ['title' => 'Säbel', 'quantity' => 0, 'location' => 'Halle']);
        $mid = $item['material_id'];
        $this->assertSame(400, $this->call('DELETE', '/inventory/materials/' . $mid)->status, 'noch Bestand');
        $issue = $this->ok('POST', '/inventory/' . $item['id'] . '/issue', ['user_id' => $this->anna, 'quantity' => 2])['issue'];
        $this->assertSame(400, $this->call('DELETE', '/inventory/materials/' . $mid)->status, 'noch ausgegeben');
        $this->ok('POST', '/inventory/issues/' . $issue['id'] . '/return', ['location' => 'Halle']);
        $this->ok('PATCH', '/inventory/' . $empty['id'], ['quantity' => 0]);
        $this->ok('PATCH', '/inventory/' . $item['id'], ['quantity' => 0]);
        $this->assertSame(403, $this->call('DELETE', '/inventory/materials/' . $mid, [], $this->anna)->status);
        $this->ok('DELETE', '/inventory/materials/' . $mid, ['reason' => 'ausgemustert']);
        $this->assertSame([], $this->ok('GET', '/inventory'));
        $this->assertSame([], $this->ok('GET', '/inventory/materials'));
        $this->assertSame('delete', $this->ok('GET', '/inventory/' . $item['id'] . '/log')[0]['action']);
        $this->assertSame(404, $this->call('DELETE', '/inventory/materials/' . $mid)->status);
        // Neu anlegen mit demselben Namen: neues Material
        $again = $this->ok('POST', '/inventory', ['title' => 'Säbel', 'quantity' => 1, 'location' => 'Lager']);
        $this->assertNotSame($mid, $again['material_id']);
        $this->assertContains('inventory_materials', Backup::CORE_TABLES);
    }
}
