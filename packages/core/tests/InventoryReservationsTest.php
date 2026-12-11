<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\InventoryReservationService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Storage\Sql\Connection;
use KompanieApp\Core\Storage\UserData;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Inventar vormerken: Material über alle Orte für ein Mitglied an ganzen Tagen vormerken, nur wenn genug frei ist;
 * ändern, stornieren, ab dem ersten Tag von mehreren Orten ausgeben (mit Rückgabedatum), Zustände und Rechte.
 */
final class InventoryReservationsTest extends TestCase
{
    private FakeUsers $users;
    private FixedClock $clock;
    private App $app;
    private ?Connection $db = null;
    private int $admin;
    private int $anna;
    private int $ben;
    private int $guest;
    private int $keeper;
    private int $viewer;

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
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-10-20 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->app = TestApp::create($this->db, $this->users, [], null, null, null, $this->clock, $features);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->anna = $this->users->add('anna', Roles::MEMBER);
        $this->ben = $this->users->add('ben', Roles::MEMBER);
        $this->guest = $this->users->add('gast', Roles::GUEST);
        $this->keeper = $this->users->add('zeugwart', 'inventory');
        $this->viewer = $this->users->add('leser', Roles::MEMBER);
        $viewer = $this->viewer;
        $before = $this->users->capabilities ?? static fn (string $level): array => Roles::templateCapabilities($level);
        $this->users->capabilities = static fn (string $level, int $id): array => $id === $viewer
            ? [...$before($level, $id), Capability::ViewInventory]
            : $before($level, $id);
        $this->users->current = $this->admin;
    }

    private function day(string $date): void
    {
        $this->clock->at = new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone('Europe/Berlin'));
    }

    private function call(string $method, string $path, array $body = [], ?int $as = -1, array $query = []): Response
    {
        if ($as !== -1) {
            $this->users->current = $as;
        }
        $res = $this->app->api()->handle(new Request($method, $path, $query, $body));
        $this->users->current = $this->admin;
        return $res;
    }

    /** @return array<string, mixed> */
    private function ok(string $method, string $path, array $body = [], ?int $as = -1, array $query = []): array
    {
        $res = $this->call($method, $path, $body, $as, $query);
        $this->assertLessThan(300, $res->status, $method . ' ' . $path . ': ' . json_encode($res->data));
        return (array) $res->data;
    }

    private function free(int $material, string $from, string $to, ?int $exclude = null): int|float
    {
        $query = ['material_id' => (string) $material, 'from' => $from, 'to' => $to] + ($exclude === null ? [] : ['exclude' => (string) $exclude]);
        return $this->ok('GET', '/inventory/availability', [], -1, $query)['free'];
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return getenv('KOMPANIE_TEST_MYSQL') ? ['sqlite' => ['sqlite'], 'mysql' => ['mysql']] : ['sqlite' => ['sqlite']];
    }

    /** Zwei Orte (6 + 4 Stück): frei über alle Orte, Überschneidungen nach Tagen, zu wenig frei → keine Vormerkung. */
    #[DataProvider('drivers')]
    public function testAvailabilityOverAllPlaces(string $driver): void
    {
        $this->setUpApp($driver);
        $lager = $this->ok('POST', '/inventory', ['title' => 'Schärpe', 'quantity' => 6, 'unit' => 'Stück', 'location' => 'Lager']);
        $this->ok('POST', '/inventory', ['material_id' => $lager['material_id'], 'quantity' => 4, 'location' => 'Keller']);
        $m = $lager['material_id'];
        $this->assertSame(10, $this->free($m, '2026-11-01', '2026-11-03'));

        $a = $this->ok('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->anna, 'quantity' => 7, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-03', 'note' => 'Größe 52'], $this->keeper);
        $this->assertSame('reserved', $a['state']);
        $this->assertSame('Anna', $a['name']);
        $this->assertSame('Schärpe', $a['title']);
        $this->assertSame('Stück', $a['unit']);
        $this->assertSame(3, $this->free($m, '2026-11-02', '2026-11-02'));
        $this->assertSame(10, $this->free($m, '2026-11-04', '2026-11-10'), 'danach wieder alles frei');
        $this->assertSame(10, $this->free($m, '2026-11-01', '2026-11-03', $a['id']), 'ohne die eigene Vormerkung');

        // Zwei Vormerkungen, die sich nicht überschneiden, binden zusammen nicht mehr als die größere
        $this->ok('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->ben, 'quantity' => 3, 'starts_on' => '2026-11-03', 'ends_on' => '2026-11-05']);
        $this->assertSame(0, $this->free($m, '2026-11-01', '2026-11-05'), 'am 3.: 7 + 3');
        $this->assertSame(7, $this->free($m, '2026-11-04', '2026-11-08'));
        $res = $this->call('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->ben, 'quantity' => 8, 'starts_on' => '2026-11-04', 'ends_on' => '2026-11-04']);
        $this->assertSame(400, $res->status, 'nicht genug frei');
        $this->assertStringContainsString('nur 7 Stück frei', (string) json_encode($res->data, JSON_UNESCAPED_UNICODE));
        $this->assertSame(400, $this->call('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->ben, 'quantity' => 1, 'starts_on' => '2026-11-03', 'ends_on' => '2026-11-03'])->status, 'nichts mehr frei');

        // Ausgabe ohne Vormerkung verringert den Bestand
        $this->ok('POST', '/inventory/' . $lager['id'] . '/issue', ['user_id' => $this->ben, 'quantity' => 2]);
        $this->assertSame(5, $this->free($m, '2026-11-04', '2026-11-08'));
        $this->assertCount(2, $this->ok('GET', '/inventory/reservations', [], $this->viewer));
    }

    /** Eingaben: Zeitraum, Menge, Material, Person; Rechte. */
    #[DataProvider('drivers')]
    public function testValidationAndRights(string $driver): void
    {
        $this->setUpApp($driver);
        $item = $this->ok('POST', '/inventory', ['title' => 'Säbel', 'quantity' => 3, 'location' => 'Lager']);
        $base = ['material_id' => $item['material_id'], 'user_id' => $this->anna, 'quantity' => 1, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-02'];
        foreach ([
            'Beginn vergangen' => ['starts_on' => '2026-10-19'],
            'Ende vor Beginn' => ['ends_on' => '2026-10-31'],
            'kein Datum' => ['ends_on' => '2. November'],
            'zu lang' => ['ends_on' => '2027-11-02'],
            'Menge 0' => ['quantity' => 0],
            'Menge negativ' => ['quantity' => -1],
        ] as $what => $change) {
            $this->assertSame(400, $this->call('POST', '/inventory/reservations', $change + $base)->status, $what);
        }
        $this->assertSame(404, $this->call('POST', '/inventory/reservations', ['material_id' => 999] + $base)->status, 'Material fehlt');
        $this->assertSame(404, $this->call('POST', '/inventory/reservations', ['user_id' => $this->guest] + $base)->status, 'keine Gäste');
        $this->assertSame(201, $this->call('POST', '/inventory/reservations', ['starts_on' => '2026-10-20', 'ends_on' => '2026-10-20'] + $base)->status, 'heute geht');

        $this->assertSame(403, $this->call('POST', '/inventory/reservations', $base, $this->anna)->status, 'Mitglieder merken nicht vor');
        $this->assertSame(403, $this->call('POST', '/inventory/reservations', $base, $this->viewer)->status, 'nur sehen');
        $this->assertSame(403, $this->call('GET', '/inventory/reservations', [], $this->anna)->status);
        $this->assertSame(1, $this->ok('GET', '/config', [], $this->anna)['myReservations']);
        $this->assertSame(0, $this->ok('GET', '/config', [], $this->ben)['myReservations']);
        $this->assertCount(1, $this->ok('GET', '/me/inventory-reservations', [], $this->anna));
        $this->assertCount(1, $this->ok('GET', '/members/' . $this->anna . '/inventory-reservations', [], $this->viewer));
    }

    /** Ändern, stornieren, Zustände über die Zeit (abzuholen, verfallen). */
    #[DataProvider('drivers')]
    public function testUpdateCancelAndStates(string $driver): void
    {
        $this->setUpApp($driver);
        $item = $this->ok('POST', '/inventory', ['title' => 'Fahne', 'quantity' => 2, 'location' => 'Lager']);
        $m = $item['material_id'];
        $r = $this->ok('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->anna, 'quantity' => 2, 'starts_on' => '2026-10-22', 'ends_on' => '2026-10-23']);
        $other = $this->ok('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->ben, 'quantity' => 1, 'starts_on' => '2026-10-25', 'ends_on' => '2026-10-25']);

        $this->assertSame(400, $this->call('PATCH', '/inventory/reservations/' . $other['id'], ['starts_on' => '2026-10-23'])->status, 'würde überbuchen');
        $changed = $this->ok('PATCH', '/inventory/reservations/' . $r['id'], ['quantity' => 1, 'user_id' => $this->ben, 'note' => 'Umzug'], $this->keeper);
        $this->assertSame(['Ben', 1, 'Umzug'], [$changed['name'], $changed['quantity'], $changed['note']]);
        $this->ok('PATCH', '/inventory/reservations/' . $other['id'], ['starts_on' => '2026-10-23']);

        $this->day('2026-10-22');
        $this->assertSame('due', $this->ok('GET', '/inventory/reservations')[0]['state']);
        $this->ok('PATCH', '/inventory/reservations/' . $r['id'], ['ends_on' => '2026-10-24']);
        $this->assertSame(400, $this->call('PATCH', '/inventory/reservations/' . $r['id'], ['starts_on' => '2026-10-21'])->status, 'neuer Beginn in der Vergangenheit');

        $this->ok('POST', '/inventory/reservations/' . $other['id'] . '/cancel');
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $other['id'] . '/cancel')->status, 'schon storniert');
        $this->assertSame(400, $this->call('PATCH', '/inventory/reservations/' . $other['id'], ['quantity' => 1])->status);
        $this->assertSame(2, $this->free($m, '2026-10-25', '2026-10-25'), 'storniert zählt nicht');

        $this->day('2026-10-25');
        $states = array_column($this->ok('GET', '/inventory/reservations'), 'state', 'id');
        $this->assertSame(['expired', 'cancelled'], [$states[$r['id']], $states[$other['id']]]);
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/issue', ['parts' => [['item_id' => $item['id'], 'quantity' => 1]]])->status, 'Zeitraum vorbei');
        $this->assertSame(2, $this->free($m, '2026-10-25', '2026-10-30'), 'verfallen zählt nicht');
        $this->assertSame([], $this->ok('GET', '/me/inventory-reservations', [], $this->ben));
    }

    /** Jetzt ausgeben von zwei Orten: Rückgabedatum, Verfügbarkeit bis zur Rückgabe, überfällig, zurück. */
    #[DataProvider('drivers')]
    public function testIssueFromSeveralPlaces(string $driver): void
    {
        $this->setUpApp($driver);
        $lager = $this->ok('POST', '/inventory', ['title' => 'Schärpe', 'quantity' => 2, 'unit' => 'Stück', 'location' => 'Lager']);
        $keller = $this->ok('POST', '/inventory', ['material_id' => $lager['material_id'], 'quantity' => 3, 'location' => 'Keller']);
        $other = $this->ok('POST', '/inventory', ['title' => 'Säbel', 'quantity' => 3, 'location' => 'Lager']);
        $m = $lager['material_id'];
        $r = $this->ok('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->anna, 'quantity' => 4, 'starts_on' => '2026-10-21', 'ends_on' => '2026-10-23', 'note' => 'Größe 52']);
        $parts = ['parts' => [['item_id' => $lager['id'], 'quantity' => 2], ['item_id' => $keller['id'], 'quantity' => 1]]];
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/issue', $parts)->status, 'erst ab dem ersten Tag');

        $this->day('2026-10-21');
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/issue', ['parts' => [['item_id' => $other['id'], 'quantity' => 1]]])->status, 'anderes Material');
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/issue', ['parts' => [['item_id' => $keller['id'], 'quantity' => 5]]])->status, 'mehr als vorgemerkt');
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/issue', ['parts' => []])->status);
        $this->assertSame(403, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/issue', $parts, $this->viewer)->status);
        $issued = $this->ok('POST', '/inventory/reservations/' . $r['id'] . '/issue', $parts, $this->keeper);
        $this->assertSame(['issued', 3, false], [$issued['state'], $issued['quantity'], $issued['overdue']]);
        $this->assertCount(2, $issued['issues']);
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/issue', $parts)->status, 'schon ausgegeben');
        $this->assertSame(400, $this->call('POST', '/inventory/reservations/' . $r['id'] . '/cancel')->status);

        $equipment = $this->ok('GET', '/members/' . $this->anna . '/equipment');
        $this->assertCount(2, $equipment);
        $this->assertSame(['2026-10-23', $r['id'], 'Größe 52', false], [$equipment[0]['due_on'], $equipment[0]['reservation_id'], $equipment[0]['note'], $equipment[0]['overdue']]);
        $this->assertSame(2, $this->free($m, '2026-10-21', '2026-10-23'), '5 − 3 unterwegs');
        $this->assertSame(5, $this->free($m, '2026-10-24', '2026-10-30'), 'nach dem Rückgabedatum wieder frei');
        $this->assertSame(0, $this->ok('GET', '/config', [], $this->anna)['myReservations'], 'nichts mehr abzuholen');

        $this->day('2026-10-26');
        $this->assertTrue($this->ok('GET', '/inventory/reservations')[0]['overdue']);
        $this->assertTrue($this->ok('GET', '/me/equipment', [], $this->anna)[0]['overdue']);
        $this->assertSame(2, $this->free($m, '2026-10-30', '2026-10-31'), 'überfällig bleibt vergeben');
        $res = $this->call('POST', '/inventory/reservations', ['material_id' => $m, 'user_id' => $this->ben, 'quantity' => 3, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-01']);
        $this->assertSame(400, $res->status);

        foreach ($equipment as $issue) {
            $this->ok('POST', '/inventory/issues/' . $issue['id'] . '/return');
        }
        $this->assertSame('returned', $this->ok('GET', '/inventory/reservations')[0]['state']);
        $this->assertSame(5, $this->free($m, '2026-10-30', '2026-10-31'));
        $back = array_column(array_filter($this->ok('GET', '/inventory'), static fn (array $i): bool => $i['material_id'] === $m), 'quantity', 'location');
        $this->assertSame(['Keller' => 3, 'Lager' => 2], [...$back], 'jeweils an den Ort zurück, von dem es kam');
    }

    /** Material mit offener Vormerkung lässt sich nicht löschen; gelöschtes Konto behält den Namen. */
    public function testMaterialDeleteAndDeletedAccount(): void
    {
        $this->setUpApp();
        $item = $this->ok('POST', '/inventory', ['title' => 'Fahne', 'quantity' => 1, 'location' => 'Lager']);
        $r = $this->ok('POST', '/inventory/reservations', ['material_id' => $item['material_id'], 'user_id' => $this->anna, 'quantity' => 1, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-01']);
        $this->ok('DELETE', '/inventory/' . $item['id']);
        $this->assertSame(400, $this->call('DELETE', '/inventory/materials/' . $item['material_id'])->status);

        UserData::purge($this->app->db, $this->anna);
        $row = $this->ok('GET', '/inventory/reservations')[0];
        $this->assertSame([null, true, 'Anna'], [$row['user_id'], $row['deleted'], $row['name']]);
        $this->ok('POST', '/inventory/reservations/' . $r['id'] . '/cancel');
        $this->ok('DELETE', '/inventory/materials/' . $item['material_id']);
    }

    /** Ohne Bereich Inventar gibt es nichts. */
    public function testWithoutFeature(): void
    {
        $this->setUpApp('sqlite', []);
        $this->assertNull($this->ok('GET', '/config', [], $this->anna)['myReservations']);
        $this->assertSame(403, $this->call('GET', '/inventory/reservations')->status);
        $this->assertSame(403, $this->call('GET', '/me/inventory-reservations', [], $this->anna)->status);
    }

    public function testPeak(): void
    {
        $busy = [['2026-01-01', '2026-01-03', 5], ['2026-01-03', '2026-01-05', 2], ['2026-01-06', '2026-01-06', 6]];
        $this->assertSame(7, InventoryReservationService::peak($busy, '2026-01-01', '2026-01-05'));
        $this->assertSame(6, InventoryReservationService::peak($busy, '2026-01-04', '2026-01-10'));
        $this->assertSame(0, InventoryReservationService::peak($busy, '2026-01-07', '2026-01-10'));
    }
}
