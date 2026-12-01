<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\JubileeService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\UserData;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Jubiläen (Issue #574, JubileeService): Stufen ohne Vorgabe, nur aktive Mitglieder mit Eintritt, Jahr oder Datum,
 * geehrt abhaken mit Datum, Zahl an der Kachel, Rechte, Übersicht zum Jahresbeginn, Bericht, Daten der Person.
 */
final class JubileeTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private int $admin;
    private int $anna;
    private int $ben;
    private int $guest;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        // 10. März 2026, 12 Uhr in Berlin
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-03-10 11:00:00', new \DateTimeZone('UTC')));
        $this->app = TestApp::create(TestApp::connection(), $this->users, clock: $this->clock);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->anna = $this->users->add('anna', Roles::MEMBER);
        $this->ben = $this->users->add('ben', Roles::MEMBER);
        $this->guest = $this->users->add('gast', Roles::GUEST);
        $this->users->current = $this->admin;
        $this->app->joinYears()->repository()->save($this->anna, 2001, '2001-04-15', null, $this->admin, '2026-01-01 00:00:00');
        $this->app->joinYears()->repository()->save($this->ben, 1986, '', null, $this->admin, '2026-01-01 00:00:00');
        // Gäste sind keine aktiven Mitglieder, auch mit Eintritt
        $this->app->joinYears()->repository()->save($this->guest, 2001, '', null, $this->admin, '2026-01-01 00:00:00');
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

    public function testEmptyUntilLevelsAreSet(): void
    {
        $list = $this->ok('GET', '/jubilees');
        $this->assertSame(['year' => 2026, 'levels' => [], 'entries' => []], $list);
        $this->assertSame(0, $this->ok('GET', '/config')['jubileesDue']);
        $this->assertSame([], $this->app->jubilees()->levels(), 'keine Vorgabe');
    }

    public function testListPerYear(): void
    {
        $this->assertSame([25, 40, 50], $this->ok('PATCH', '/jubilees/settings', ['levels' => '50, 25 40,25'])['levels']);
        $list = $this->ok('GET', '/jubilees');
        $this->assertSame([25, 40, 50], $list['levels']);
        $entries = $list['entries'];
        $this->assertCount(2, $entries, 'ohne Gast');
        // Ben: nur das Jahr → 1. Januar, deshalb zuerst
        $this->assertSame(['user_id' => $this->ben, 'joined' => '1986', 'years' => 40, 'date' => '2026-01-01', 'exact' => false, 'honored_on' => null], array_intersect_key($entries[0], array_flip(['user_id', 'years', 'date', 'exact', 'joined', 'honored_on'])));
        $this->assertSame(['user_id' => $this->anna, 'years' => 25, 'date' => '2026-04-15', 'exact' => true], array_intersect_key($entries[1], array_flip(['user_id', 'years', 'date', 'exact'])));
        $this->assertSame(2, $this->ok('GET', '/config')['jubileesDue']);

        $this->assertSame([], $this->ok('GET', '/jubilees', [], -1, ['year' => '2027'])['entries']);
        $next = $this->ok('GET', '/jubilees', [], -1, ['year' => '2036'])['entries'];
        $this->assertSame([$this->ben, 50], [$next[0]['user_id'], $next[0]['years']]);
        $this->assertCount(1, $next, '2036: nur Ben (50), Anna wird 35');
        $this->assertSame(400, $this->call('GET', '/jubilees', [], -1, ['year' => 'x'])->status);
        $this->assertSame(400, $this->call('PATCH', '/jubilees/settings', ['levels' => '25, 0'])->status);
        $this->assertSame(400, $this->call('PATCH', '/jubilees/settings', ['levels' => 'fünfzig'])->status);
    }

    public function testHonorWithDate(): void
    {
        $this->ok('PATCH', '/jubilees/settings', ['levels' => [25, 40]]);
        $h = $this->ok('PUT', '/jubilees/honors', ['user_id' => $this->ben, 'years' => 40, 'date' => '2026-02-01']);
        $this->assertSame('2026-02-01', $h['honored_on']);
        $this->assertSame(1, $this->ok('GET', '/config')['jubileesDue']);
        $again = $this->ok('PUT', '/jubilees/honors', ['user_id' => $this->ben, 'years' => 40, 'date' => '2026-03-01']);
        $this->assertSame($h['id'], $again['id'], 'Datum ändern statt doppelt');
        $ben = array_column($this->ok('GET', '/jubilees')['entries'], null, 'user_id')[$this->ben];
        $this->assertSame(['honor_id' => $h['id'], 'honored_on' => '2026-03-01'], ['honor_id' => $ben['honor_id'], 'honored_on' => $ben['honored_on']]);
        $this->assertSame('2026-03-10', $this->ok('PUT', '/jubilees/honors', ['user_id' => $this->anna, 'years' => 25])['honored_on'], 'ohne Datum: heute');

        $this->assertSame(400, $this->call('PUT', '/jubilees/honors', ['user_id' => $this->ben, 'years' => 40, 'date' => '2026-03-11'])->status, 'nicht in der Zukunft');
        $this->assertSame(404, $this->call('PUT', '/jubilees/honors', ['user_id' => $this->guest, 'years' => 25])->status, 'nur Mitglieder');
        $this->ok('DELETE', '/jubilees/honors/' . $h['id']);
        $this->assertSame(404, $this->call('DELETE', '/jubilees/honors/' . $h['id'])->status);
        $this->assertSame(1, $this->ok('GET', '/config')['jubileesDue']);

        // Änderungsprotokoll: Abhaken und Entfernen mit Person und Jahren
        $labels = array_column($this->app->db->select('SELECT label FROM {change_log} ORDER BY id'), 'label');
        $this->assertContains('Ben: 40 Jahre', $labels);
    }

    public function testRights(): void
    {
        $this->ok('PATCH', '/jubilees/settings', ['levels' => [25]]);
        $this->assertNull($this->ok('GET', '/config', [], $this->anna)['jubileesDue'], 'ohne Recht keine Kachel');
        $this->assertSame(403, $this->call('GET', '/jubilees', [], $this->anna)->status);
        $this->assertSame(Capability::ViewJubilees, Capability::ManageJubilees->requires());
        $this->assertContains(Capability::ViewJubilees, Roles::GRANTABLE);

        $role = $this->app->roles()->create(['label' => 'Vorstand', 'capabilities' => [...TestApp::caps(['member']), 'view_jubilees']])['key'];
        $board = $this->users->add('vorstand', $role);
        $this->assertSame(1, $this->ok('GET', '/config', [], $board)['jubileesDue']);
        $this->assertCount(1, $this->ok('GET', '/jubilees', [], $board)['entries']);
        $this->assertSame(403, $this->call('PUT', '/jubilees/honors', ['user_id' => $this->anna, 'years' => 25], $board)->status, 'nur sehen');
        $this->assertSame(403, $this->call('PATCH', '/jubilees/settings', ['levels' => [10]], $board)->status);
    }

    public function testOverviewAtNewYear(): void
    {
        $this->clock->at = new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'));
        $this->assertSame(0, $this->app->jubilees()->sendOverview(), 'ohne Stufen nichts');
        $this->ok('PATCH', '/jubilees/settings', ['levels' => [25, 40]]);
        $this->assertContains(PushService::TYPE_JUBILEES, $this->app->push()->availableTypes($this->users->find($this->admin)));
        $this->assertNotContains(PushService::TYPE_JUBILEES, $this->app->push()->availableTypes($this->users->find($this->anna)));

        $this->clock->at = new \DateTimeImmutable('2026-01-01 04:00:00', new \DateTimeZone('UTC'));
        $this->app->jubilees()->sendOverview();
        $this->assertNull($this->app->settings->get(JubileeService::OVERVIEW_SETTING), 'vor der Stunde der Geburtstage nichts');
        $this->clock->at = new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'));
        $this->app->jubilees()->sendOverview();
        $this->assertSame(2026, (int) $this->app->settings->get(JubileeService::OVERVIEW_SETTING), 'einmal im Jahr');
        $this->app->settings->set(JubileeService::OVERVIEW_SETTING, 2025);
        $this->clock->at = new \DateTimeImmutable('2026-01-09 08:00:00', new \DateTimeZone('UTC'));
        $this->app->jubilees()->sendOverview();
        $this->assertSame(2025, (int) $this->app->settings->get(JubileeService::OVERVIEW_SETTING), 'nach der ersten Januarwoche nicht mehr nachholen');
    }

    public function testReportAndPersonalData(): void
    {
        $this->ok('PATCH', '/jubilees/settings', ['levels' => [25, 40]]);
        $this->ok('PUT', '/jubilees/honors', ['user_id' => $this->ben, 'years' => 40, 'date' => '2026-02-01']);
        $report = $this->ok('GET', '/admin/report', [], -1, ['from' => '2026-01-01', 'to' => '2026-12-31', 'sections' => 'jubilees']);
        $rows = $report['sections'][0]['tables'][0]['rows'];
        $this->assertSame([['2026', 'Ben', '1986', '40', '01.02.2026'], ['15.04.2026', 'Anna', '15.04.2001', '25', '']], $rows);

        $this->assertContains('jubilee_honors', Backup::CORE_TABLES);
        $this->assertArrayHasKey('jubilee_honors', UserData::tables());
        $this->app->db->execute('DELETE FROM {jubilee_honors} WHERE user_id = ?', [$this->ben]);
        $this->assertSame([], $this->app->jubilees()->repository()->all());
    }
}
