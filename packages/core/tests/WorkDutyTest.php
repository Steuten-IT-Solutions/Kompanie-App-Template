<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\UserData;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Arbeitsdienste (WorkDutyService): anlegen, einteilen, selbst melden mit Plätzen, austragen bis 24 Stunden vorher,
 * absagen mit Grund, Stand nach dem Dienst, wer was sieht, Rechte und Bereich.
 */
final class WorkDutyTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private int $admin;
    private int $anna;
    private int $ben;
    private int $cara;
    private int $guest;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        // Montag, 2. März 2026, 10 Uhr in Berlin
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-03-02 09:00:00', new \DateTimeZone('UTC')));
        $this->app = TestApp::create(TestApp::connection(), $this->users, clock: $this->clock);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->anna = $this->users->add('anna', Roles::MEMBER);
        $this->ben = $this->users->add('ben', Roles::MEMBER);
        $this->cara = $this->users->add('cara', Roles::MEMBER);
        $this->guest = $this->users->add('gast', Roles::GUEST);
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

    private function fails(int $status, string $method, string $path, array $body = [], ?int $as = -1): void
    {
        $res = $this->call($method, $path, $body, $as);
        $this->assertSame($status, $res->status, $method . ' ' . $path . ': ' . json_encode($res->data));
    }

    /** @return array<string, mixed> */
    private function duty(array $in = []): array
    {
        return $this->ok('POST', '/work-duties', $in + ['title' => 'Zelt aufbauen', 'date' => '2026-03-07', 'start_time' => '09:00', 'end_time' => '13:00', 'location' => 'Festplatz', 'needed' => 2]);
    }

    public function testCreateUpdateAndDelete(): void
    {
        $d = $this->duty(['description' => "Bitte Handschuhe\nmitbringen"]);
        $this->assertSame('Zelt aufbauen', $d['title']);
        $this->assertSame('2026-03-07', $d['date']);
        $this->assertSame('09:00', $d['start_time']);
        $this->assertSame(2, $d['needed']);
        $this->assertTrue($d['self_signup'], 'Melden ist anfangs erlaubt');
        $this->assertSame(2, $d['free']);
        $this->assertNotEmpty($d['candidates'], 'Auswahl für die Verwaltung');
        $this->assertNotContains($this->guest, array_column($d['candidates'], 'id'), 'keine Gäste');

        $u = $this->ok('PATCH', "/work-duties/{$d['id']}", ['needed' => '', 'self_signup' => false]);
        $this->assertNull($u['needed']);
        $this->assertFalse($u['self_signup']);
        $this->assertSame('Festplatz', $u['location'], 'nicht genannte Felder bleiben');

        $this->fails(400, 'POST', '/work-duties', ['title' => '', 'date' => '2026-03-07']);
        $this->fails(400, 'POST', '/work-duties', ['title' => 'X', 'date' => '7.3.2026']);
        $this->fails(400, 'POST', '/work-duties', ['title' => 'X', 'date' => '2026-03-07', 'start_time' => '25:00']);
        $this->fails(400, 'POST', '/work-duties', ['title' => 'X', 'date' => '2026-03-07', 'end_time' => '12:00']);
        $this->fails(400, 'POST', '/work-duties', ['title' => 'X', 'date' => '2026-03-07', 'needed' => 0]);
        $this->fails(400, 'POST', '/work-duties', ['title' => 'X', 'date' => '2026-03-07', 'event_key' => 'gibt-es-nicht']);

        $this->ok('DELETE', "/work-duties/{$d['id']}");
        $this->fails(404, 'GET', "/work-duties/{$d['id']}");
    }

    public function testAssignAndSignUpWithLimitedPlaces(): void
    {
        $d = $this->duty();
        $after = $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna]]);
        $this->assertSame([['user_id' => $this->anna, 'source' => 'assigned']], array_map(static fn (array $p): array => ['user_id' => $p['user_id'], 'source' => $p['source']], $after['people']));
        $this->assertSame(1, $after['free']);
        $this->fails(400, 'PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->guest]]);

        $ben = $this->ok('POST', "/work-duties/{$d['id']}/signup", [], $this->ben);
        $this->assertSame('signup', $ben['mine']['source']);
        $this->assertSame(0, $ben['free']);
        $this->fails(400, 'POST', "/work-duties/{$d['id']}/signup", [], $this->ben);
        // voll
        $cara = $this->ok('GET', "/work-duties/{$d['id']}", [], $this->cara);
        $this->assertFalse($cara['can_signup']);
        $this->fails(400, 'POST', "/work-duties/{$d['id']}/signup", [], $this->cara);
        // Gäste nie
        $this->fails(403, 'POST', "/work-duties/{$d['id']}/signup", [], $this->guest);

        // Die Verwaltung setzt die ganze Auswahl: Ben bleibt gemeldet, Anna fällt weg, Cara kommt dazu
        $after = $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->ben, $this->cara]]);
        $sources = array_column($after['people'], 'source', 'user_id');
        $this->assertSame([$this->ben => 'signup', $this->cara => 'assigned'], [$this->ben => $sources[$this->ben], $this->cara => $sources[$this->cara]]);
        $this->assertArrayNotHasKey($this->anna, $sources);

        // Melden abgeschaltet
        $closed = $this->duty(['self_signup' => false]);
        $this->assertFalse($this->ok('GET', "/work-duties/{$closed['id']}", [], $this->anna)['can_signup']);
        $this->fails(400, 'POST', "/work-duties/{$closed['id']}/signup", [], $this->anna);
    }

    public function testWithdrawUntil24HoursBeforeAndCancelWithReason(): void
    {
        $d = $this->duty();
        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna]]);
        $this->ok('POST', "/work-duties/{$d['id']}/signup", [], $this->ben);

        // Eingeteilte tragen sich nicht selbst aus, sie sagen mit Grund ab
        $this->fails(400, 'DELETE', "/work-duties/{$d['id']}/signup", [], $this->anna);
        $this->fails(400, 'PUT', "/work-duties/{$d['id']}/cancel", ['note' => ' '], $this->anna);
        $anna = $this->ok('PUT', "/work-duties/{$d['id']}/cancel", ['note' => 'Krank'], $this->anna);
        $this->assertTrue($anna['mine']['cancelled']);
        $this->assertSame(1, $anna['free'], 'Abgesagte belegen keinen Platz');

        // Selbst Gemeldete: austragen statt absagen, solange es geht
        $this->fails(400, 'PUT', "/work-duties/{$d['id']}/cancel", ['note' => 'Keine Zeit'], $this->ben);
        $ben = $this->ok('DELETE', "/work-duties/{$d['id']}/signup", [], $this->ben);
        $this->assertNull($ben['mine']);
        $this->ok('POST', "/work-duties/{$d['id']}/signup", [], $this->ben);

        // Weniger als 24 Stunden vor Beginn (7.3., 9 Uhr): nur noch absagen
        $this->clock->at = new \DateTimeImmutable('2026-03-06 10:00:00', new \DateTimeZone('Europe/Berlin'));
        $this->assertFalse($this->ok('GET', "/work-duties/{$d['id']}", [], $this->ben)['can_withdraw']);
        $this->fails(400, 'DELETE', "/work-duties/{$d['id']}/signup", [], $this->ben);
        $this->assertTrue($this->ok('PUT', "/work-duties/{$d['id']}/cancel", ['note' => 'Keine Zeit'], $this->ben)['mine']['cancelled']);

        // Mitglieder sehen Abgesagte nicht und keine Gründe; die Verwaltung sieht beides
        $cara = $this->ok('GET', "/work-duties/{$d['id']}", [], $this->cara);
        $this->assertSame([], $cara['people']);
        $full = $this->ok('GET', "/work-duties/{$d['id']}");
        $notes = array_column($full['people'], 'cancel_note', 'user_id');
        $this->assertSame('Krank', $notes[$this->anna]);
        $this->assertSame(2, $full['cancelled']);

        // Absage zurücknehmen, solange der Dienst nicht begonnen hat
        $this->assertFalse($this->ok('DELETE', "/work-duties/{$d['id']}/cancel", [], $this->anna)['mine']['cancelled']);
        $this->clock->at = new \DateTimeImmutable('2026-03-07 09:30:00', new \DateTimeZone('Europe/Berlin'));
        $this->fails(400, 'DELETE', "/work-duties/{$d['id']}/cancel", [], $this->ben);
        $this->fails(400, 'PUT', "/work-duties/{$d['id']}/cancel", ['note' => 'Doch nicht'], $this->anna);
        $this->assertFalse($this->ok('GET', "/work-duties/{$d['id']}", [], $this->cara)['can_signup'], 'begonnen');
    }

    public function testStatusAfterTheDuty(): void
    {
        $d = $this->duty();
        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna, $this->ben]]);
        // vorher nur „entschuldigt“
        $this->fails(400, 'PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->anna, 'status' => 'present']);
        $this->ok('PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->ben, 'status' => 'excused']);
        $this->fails(400, 'PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->cara, 'status' => 'excused']);
        $this->fails(400, 'PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->anna, 'status' => 'da']);

        $this->clock->at = new \DateTimeImmutable('2026-03-07 15:00:00', new \DateTimeZone('Europe/Berlin'));
        $after = $this->ok('PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->anna, 'status' => 'present']);
        $this->assertSame([$this->anna => 'present', $this->ben => 'excused'], array_column($after['people'], 'status', 'user_id'));
        $this->assertSame(0, $after['open']);
        $this->assertArrayNotHasKey('status', $this->ok('GET', "/work-duties/{$d['id']}", [], $this->anna)['people'][0], 'Mitglieder sehen den Stand nicht');
        $this->assertNull($this->ok('PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->anna, 'status' => null])['people'][0]['status']);
    }

    public function testBookPointsAndPenalties(): void
    {
        $this->fails(400, 'POST', '/work-duties', ['title' => 'X', 'date' => '2026-03-07', 'points' => 0]);
        $this->fails(400, 'POST', '/work-duties', ['title' => 'X', 'date' => '2026-03-07', 'penalty_cents' => 100001]);
        $d = $this->duty(['points' => 5, 'penalty_cents' => 1000]);
        $this->assertSame(5, $d['points']);
        $this->assertSame(['points' => 0, 'penalties' => 0], $d['to_book']);
        $this->assertArrayNotHasKey('points', $this->ok('GET', "/work-duties/{$d['id']}", [], $this->anna), 'Beträge sieht nur die Verwaltung');
        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna, $this->ben, $this->cara]]);
        $this->fails(400, 'POST', "/work-duties/{$d['id']}/points");

        $this->clock->at = new \DateTimeImmutable('2026-03-07 15:00:00', new \DateTimeZone('Europe/Berlin'));
        $this->ok('PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->anna, 'status' => 'present']);
        $this->ok('PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->ben, 'status' => 'absent']);
        $this->ok('PUT', "/work-duties/{$d['id']}/status", ['user_id' => $this->cara, 'status' => 'excused']);
        $this->assertSame(['points' => 1, 'penalties' => 1], $this->ok('GET', "/work-duties/{$d['id']}")['to_book']);

        // Nur mit dem Recht zum Buchen
        $this->fails(403, 'POST', "/work-duties/{$d['id']}/points", [], $this->anna);
        $after = $this->ok('POST', "/work-duties/{$d['id']}/points");
        $this->assertSame(['points' => 0, 'penalties' => 1], $after['to_book']);
        $this->assertSame([$this->anna => true, $this->ben => false, $this->cara => false], array_column($after['people'], 'points_booked', 'user_id'));
        $rows = $this->app->db->select('SELECT user_id, points, reason, entry_date, work_duty_id FROM {points}');
        $this->assertCount(1, $rows);
        $this->assertSame([$this->anna, 5, 'Arbeitsdienst: Zelt aufbauen', '2026-03-07', $d['id']], [(int) $rows[0]['user_id'], (int) $rows[0]['points'], $rows[0]['reason'], substr((string) $rows[0]['entry_date'], 0, 10), (int) $rows[0]['work_duty_id']]);
        $this->fails(400, 'POST', "/work-duties/{$d['id']}/points");

        $after = $this->ok('POST', "/work-duties/{$d['id']}/penalties");
        $this->assertSame([$this->ben => true], array_filter(array_column($after['people'], 'penalty_booked', 'user_id')));
        $penalty = $this->app->db->selectOne('SELECT id, user_id, amount_cents FROM {penalties} WHERE work_duty_id = ?', [$d['id']]);
        $this->assertSame([$this->ben, 1000], [(int) ($penalty['user_id'] ?? 0), (int) ($penalty['amount_cents'] ?? 0)]);

        // Storniert: wieder zu buchen
        $this->ok('DELETE', '/penalties/' . (int) ($penalty['id'] ?? 0));
        $this->assertSame(['points' => 0, 'penalties' => 1], $this->ok('GET', "/work-duties/{$d['id']}")['to_book']);

        // Ohne Betrag am Dienst gibt es nichts zu buchen; ohne Bereich Arbeitsdienste geht es nicht
        $this->ok('PATCH', "/work-duties/{$d['id']}", ['penalty_cents' => null]);
        $this->fails(400, 'POST', "/work-duties/{$d['id']}/penalties");
        $this->app->features()->update(['work_duties' => false]);
        $this->fails(403, 'POST', "/work-duties/{$d['id']}/points");
    }

    public function testListsAndTileCount(): void
    {
        $past = $this->duty(['date' => '2026-02-20', 'title' => 'Aufräumen']);
        $next = $this->duty();
        $this->ok('PUT', "/work-duties/{$next['id']}/people", ['user_ids' => [$this->anna]]);
        $this->ok('PUT', "/work-duties/{$past['id']}/people", ['user_ids' => [$this->anna]]);

        $this->assertSame([$next['id']], array_column($this->ok('GET', '/work-duties', [], $this->ben), 'id'), 'unter Intern nur kommende');
        $manage = $this->ok('GET', '/work-duties/manage');
        $this->assertSame([$next['id']], array_column($manage['upcoming'], 'id'));
        $this->assertSame([$past['id']], array_column($manage['past'], 'id'));

        $this->assertSame(['mine' => 1], $this->ok('GET', '/config', [], $this->anna)['workDuties']);
        $this->assertSame(['mine' => 0], $this->ok('GET', '/config', [], $this->ben)['workDuties']);
    }

    public function testRightsAndFeature(): void
    {
        $d = $this->duty();
        $this->fails(403, 'GET', '/work-duties/manage', [], $this->anna);
        $this->fails(403, 'POST', '/work-duties', ['title' => 'X', 'date' => '2026-03-07'], $this->anna);
        $this->fails(403, 'PUT', "/work-duties/{$d['id']}/people", ['user_ids' => []], $this->anna);
        $this->fails(403, 'GET', '/work-duties', [], $this->guest);

        $this->app->features()->update(['work_duties' => false]);
        $this->fails(403, 'GET', '/work-duties', [], $this->anna);
        $this->assertNull($this->ok('GET', '/config', [], $this->anna)['workDuties']);
    }

    public function testBackupAndPersonalData(): void
    {
        $this->assertContains('work_duties', Backup::CORE_TABLES);
        $this->assertContains('work_duty_people', Backup::CORE_TABLES);
        $this->assertArrayHasKey('work_duty_people', UserData::tables());
        $d = $this->duty();
        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna]]);
        $this->ok('DELETE', "/members/{$this->anna}");
        $this->assertSame([], $this->ok('GET', "/work-duties/{$d['id']}")['people']);
    }

    public function testChangeLog(): void
    {
        $d = $this->duty();
        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna]]);
        $this->ok('PUT', "/work-duties/{$d['id']}/cancel", ['note' => 'Krank'], $this->anna);
        $rows = $this->app->db->select("SELECT * FROM {change_log} WHERE type = 'Arbeitsdienst' ORDER BY id");
        $this->assertCount(3, $rows);
        $this->assertStringContainsString('abgesagt: Krank', (string) json_encode($rows[2], JSON_UNESCAPED_UNICODE));
    }
}
