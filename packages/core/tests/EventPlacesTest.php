<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\EventResponseService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Push\WebPushCrypto;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\Sql\PdoConnection;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\MemorySettings;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Begleitung und Plätze bei Terminen (Issue #573, EventResponseService): Einstellung je Termin durch alle, die Termine
 * pflegen, Begleitung belegt Plätze, Warteliste mit Nachrücken (auch an Wartenden vorbei, die mit Begleitung nicht ganz
 * passen), bestehende Zusagen behalten ihren Platz, Benachrichtigung an wer nachrückt.
 */
final class EventPlacesTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private int $admin;
    private int $anna;
    private int $ben;
    private int $carl;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-11-14 11:00:00', new \DateTimeZone('UTC')));
        $this->app = TestApp::create(TestApp::connection(), $this->users, clock: $this->clock);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->anna = $this->users->add('anna', Roles::MEMBER);
        $this->ben = $this->users->add('ben', Roles::MEMBER);
        $this->carl = $this->users->add('carl', Roles::MEMBER);
        $this->users->current = $this->admin;
        $this->app->settings->set(EventResponseService::ENABLED_SETTING, true);
    }

    protected function tearDown(): void
    {
        TestApp::dropTables($this->app->db);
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

    private function appEvent(array $fields = []): string
    {
        $this->ok('PATCH', '/admin/settings', ['calendar_source' => 'app']);
        $entry = $this->ok('POST', '/calendar/entries', $fields + ['title' => 'Ball', 'start_date' => '2026-11-20', 'start_time' => '19:00']);
        return 'i' . $entry['id'];
    }

    /** @return array<string, mixed> responses des Termins für $as */
    private function responses(string $id, ?int $as = -1): array
    {
        foreach ($this->ok('GET', '/calendar', [], $as) as $e) {
            if ($e['id'] === $id) {
                return $e['responses'];
            }
        }
        $this->fail("Termin $id fehlt");
    }

    /** @return array<string, mixed> responses nach der eigenen Antwort */
    private function respond(string $id, int $as, string $status, ?int $guests = null): array
    {
        $body = ['status' => $status] + ($guests === null ? [] : ['guests' => $guests]);
        return $this->ok('PUT', "/calendar/$id/response", $body, $as)['responses'];
    }

    public function testSettingPerEventByThoseWhoMaintainEvents(): void
    {
        $id = $this->appEvent();
        $r = $this->responses($id, $this->anna);
        $this->assertFalse($r['guests_allowed']);
        $this->assertNull($r['capacity']);
        $this->assertSame(0, $r['taken']);
        $this->assertSame(400, $this->call('PUT', "/calendar/$id/response", ['status' => 'yes', 'guests' => 1], $this->anna)->status, 'Begleitung nicht vorgesehen');
        $this->assertSame(403, $this->call('PUT', "/calendar/$id/places", ['guests' => '1', 'capacity' => 10], $this->anna)->status);
        $this->assertSame(400, $this->call('PUT', "/calendar/$id/places", ['guests' => 'ja'])->status);
        $this->assertSame(400, $this->call('PUT', "/calendar/$id/places", ['guests' => '1', 'capacity' => 0])->status);

        $set = $this->ok('PUT', "/calendar/$id/places", ['guests' => '1', 'capacity' => '10'])['responses'];
        $this->assertTrue($set['guests_allowed']);
        $this->assertSame(10, $set['capacity']);
        // Keine Obergrenze je Zusage (Entscheidung 01.12.2026), nur die Plätze
        $r = $this->respond($id, $this->anna, 'yes', 7);
        $this->assertSame(['yes', 7, 8, 1, 7], [$r['mine'], $r['guests'], $r['taken'], $r['yes'], $r['yes_guests']]);
        $this->assertSame(400, $this->call('PUT', "/calendar/$id/response", ['status' => 'yes', 'guests' => -1], $this->anna)->status);
        // Ohne guests bleibt die Zahl; eine Absage setzt sie zurück
        $this->assertSame(7, $this->ok('PUT', "/calendar/$id/response", ['status' => 'yes', 'note' => 'mit Familie'], $this->anna)['responses']['guests']);
        $this->assertSame(0, $this->respond($id, $this->anna, 'no')['guests']);

        // Beides aus entfernt die Einstellung
        $off = $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => null])['responses'];
        $this->assertSame([false, null], [$off['guests_allowed'], $off['capacity']]);
        $this->assertSame(0, (int) $this->app->db->scalar('SELECT COUNT(*) FROM {event_places}'));
        $this->assertContains('event_places', Backup::CORE_TABLES);
    }

    public function testWaitlistAndMovingUp(): void
    {
        $id = $this->appEvent();
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '1', 'capacity' => 4]);
        $this->assertSame(3, $this->respond($id, $this->anna, 'yes', 2)['taken']);
        // Ben braucht 2 Plätze, frei ist 1: Warteliste
        $ben = $this->respond($id, $this->ben, 'yes', 1);
        $this->assertSame(['wait', 1, 1, 1], [$ben['mine'], $ben['position'], $ben['waiting'], $ben['yes']]);
        // Carl braucht 1 Platz: rückt an Ben vorbei (Ben passt mit Begleitung nicht ganz)
        $carl = $this->respond($id, $this->carl, 'yes');
        $this->assertSame(['yes', 4, null], [$carl['mine'], $carl['taken'], $carl['position']]);

        $list = $this->ok('GET', "/calendar/$id/responses");
        $this->assertSame([$this->anna, $this->carl], array_column($list['yes'], 'id'));
        $this->assertSame([2, 0], array_column($list['yes'], 'guests'));
        $this->assertSame([$this->ben], array_column($list['waiting'], 'id'));
        $this->assertNotContains($this->ben, array_column($list['none'], 'id'));
        // Wartende zählen nicht als Zusage in der Anwesenheit
        $att = $this->app->eventResponses()->forAttendance($id);
        $this->assertNotNull($att);
        $this->assertArrayNotHasKey($this->ben, $att['rows']);

        // Wer zugesagt hat, behält seinen Platz, auch wenn mehr Begleitung nicht passt
        $res = $this->call('PUT', "/calendar/$id/response", ['status' => 'yes', 'guests' => 3], $this->anna);
        $this->assertSame(409, $res->status);
        $this->assertSame(['yes', 2], [$this->responses($id, $this->anna)['mine'], $this->responses($id, $this->anna)['guests']]);

        // Anna kommt allein: 2 Plätze frei, Ben rückt nach
        $this->respond($id, $this->anna, 'yes', 0);
        $ben = $this->responses($id, $this->ben);
        $this->assertSame(['yes', null, 0, 4], [$ben['mine'], $ben['position'], $ben['waiting'], $ben['taken']]);
    }

    public function testCapacityChangesAndLeavingTheWaitlist(): void
    {
        $id = $this->appEvent();
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 1]);
        $this->respond($id, $this->anna, 'yes');
        $this->assertSame(1, $this->respond($id, $this->ben, 'yes')['position']);
        $this->assertSame(2, $this->respond($id, $this->carl, 'yes')['position']);
        // Absage verlässt die Warteliste, Carl rückt auf Platz 1 der Warteliste
        $this->respond($id, $this->ben, 'no');
        $this->assertSame(1, $this->responses($id, $this->carl)['position']);
        // Ben sagt wieder zu: hinten anstellen
        $this->assertSame(2, $this->respond($id, $this->ben, 'yes')['position']);
        // Weniger Plätze lassen Zusagen stehen
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 1]);
        $this->assertSame('yes', $this->responses($id, $this->anna)['mine']);
        // Mehr Plätze: der Reihe nach
        $r = $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 2])['responses'];
        $this->assertSame([2, 1], [$r['taken'], $r['waiting']]);
        $this->assertSame('yes', $this->responses($id, $this->carl)['mine']);
        // Zurücknehmen macht Platz
        $this->ok('DELETE', "/calendar/$id/response", [], $this->anna);
        $this->assertSame('yes', $this->responses($id, $this->ben)['mine']);
        // Unbegrenzt: alle Wartenden rücken nach
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 1]);
        $this->respond($id, $this->anna, 'yes');
        $this->assertSame('wait', $this->responses($id, $this->anna)['mine']);
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => '']);
        $this->assertSame('yes', $this->responses($id, $this->anna)['mine']);
    }

    public function testForOthersAndNoMovingUpAfterTheDeadline(): void
    {
        $id = $this->appEvent(['respond_until' => '2026-11-16']);
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 1]);
        $this->respond($id, $this->anna, 'yes');
        // Wer die Anwesenheit erfasst, sagt für Ben zu: Warteliste
        $this->assertSame('wait', $this->ok('PUT', "/calendar/$id/responses/{$this->ben}", ['status' => 'yes'])['status']);
        $this->clock->at = new \DateTimeImmutable('2026-11-17 08:00:00', new \DateTimeZone('UTC'));
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 5]);
        $this->assertSame('wait', $this->responses($id, $this->ben)['mine'], 'nach dem Anmeldeschluss rückt niemand nach');
    }

    public function testWhoMovesUpIsNotified(): void
    {
        if (!$this->app->push()->supported()) {
            $this->markTestSkipped('ohne Push-Unterstützung');
        }
        foreach ([$this->ben => 'ben', $this->carl => 'carl'] as $user => $device) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $this->assertNotFalse($key);
            $keys = ['p256dh' => WebPushCrypto::b64uEncode(WebPushCrypto::rawPublic($key)), 'auth' => WebPushCrypto::b64uEncode(random_bytes(16))];
            $this->app->push()->subscribe($this->users->find($user), 'https://fcm.googleapis.com/fcm/send/' . $device, $keys, ['events'], null, '1.2.3.4');
        }
        $id = $this->appEvent();
        $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 1]);
        foreach (array_column($this->app->db->select('SELECT types FROM {push_subscriptions}'), 'types') as $t) {
            $this->assertStringContainsString(PushService::TYPE_WAITLIST, (string) $t, 'bestehenden Abos angeboten');
        }
        $this->respond($id, $this->anna, 'yes');
        $this->respond($id, $this->ben, 'yes');
        $this->respond($id, $this->carl, 'yes');
        $this->app->db->execute('DELETE FROM {push_queue}');
        $this->respond($id, $this->anna, 'no');
        $queue = $this->app->db->select('SELECT s.endpoint FROM {push_queue} q JOIN {push_subscriptions} s ON s.id = q.subscription_id');
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/ben'], array_column($queue, 'endpoint'));
    }

    /**
     * Datenbank und Abstand der Termine in Sekunden: mit Abstand treffen sich alle beim selben Termin, dicht hintereinander
     * auch bei verschiedenen (dabei brach MySQL Antworten mit einem Deadlock ab).
     *
     * @return array<string, array{0: string, 1: float}>
     */
    public static function drivers(): array
    {
        return [
            'SQLite' => ['sqlite', 0.05],
            'MySQL/MariaDB' => ['mysql', 0.05],
            'MySQL/MariaDB, dicht hintereinander' => ['mysql', 0.004],
        ];
    }

    /**
     * Mehrere sagen im selben Augenblick zu: Nie mehr Zusagen als Plätze, und keine Antwort geht verloren. Jede
     * Zusage läuft in einem eigenen Prozess mit eigener Verbindung, wie auf dem Server.
     *
     * @dataProvider drivers
     */
    public function testSimultaneousAnswersNeverOverbook(string $driver, float $gap): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('ohne pcntl/posix');
        }
        if ($driver === 'mysql' && !getenv('KOMPANIE_TEST_MYSQL')) {
            $this->markTestSkipped('KOMPANIE_TEST_MYSQL nicht gesetzt');
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'kompanie-plaetze-');
        $prefix = 'kt' . bin2hex(random_bytes(3)) . '_';
        $connect = static function () use ($driver, $file, $prefix): PdoConnection {
            if ($driver === 'sqlite') {
                return PdoConnection::sqlite($file, $prefix);
            }
            [$host, $name, $user, $pass] = explode(';', (string) getenv('KOMPANIE_TEST_MYSQL')) + ['', '', '', ''];
            return PdoConnection::mysql($host, $name, $user, $pass, $prefix);
        };
        $settings = new MemorySettings();
        $this->app = TestApp::create($connect(), $this->users, settings: $settings, clock: $this->clock);
        $settings->set(EventResponseService::ENABLED_SETTING, true);
        $people = [$this->anna, $this->ben, $this->carl, $this->admin];
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $ids[] = $id = $this->appEvent();
            $this->ok('PUT', "/calendar/$id/places", ['guests' => '0', 'capacity' => 1]);
        }
        $start = microtime(true) + 0.3;
        $children = [];
        foreach ($people as $person) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    $app = TestApp::create($connect(), $this->users, settings: $settings, clock: $this->clock, features: false);
                    $this->users->current = $person;
                    foreach ($ids as $n => $id) {
                        // Alle zugleich, Termin für Termin
                        usleep(max(0, (int) (($start + $n * $gap - microtime(true)) * 1e6)));
                        $app->api()->handle(new Request('PUT', "/calendar/$id/response", [], ['status' => 'yes']));
                    }
                } finally {
                    // Ohne Aufräumen beenden: Verbindung und PHPUnit gehören dem Elternprozess
                    posix_kill((int) getmypid(), SIGKILL);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $rows = $connect()->select("SELECT event_key, SUM(CASE WHEN status = 'yes' THEN 1 ELSE 0 END) AS yes, COUNT(*) AS n FROM {event_responses} GROUP BY event_key");
        @unlink($file);
        $this->assertSame(array_fill(0, 10, [1, 4]), array_map(static fn (array $r): array => [(int) $r['yes'], (int) $r['n']], $rows));
    }
}
