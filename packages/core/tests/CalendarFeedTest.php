<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\CalendarFeedService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Tests\Support\FakeHttpClient;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Kalender-Abo (Issue #571, CalendarFeedService): persönliche Adresse, neue Adresse und neues Passwort machen die alte
 * ungültig, Schalter, Rechte, Inhalt (ohne Absagen, eigene Rückmeldung, Link in die App), vergangene Termine dauerhaft
 * (bei iCal über die Kopie in calendar_archive), Format nach RFC 5545.
 */
final class CalendarFeedTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private int $admin;
    private int $anna;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        // 30. November 2026, 13 Uhr in Berlin
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('UTC')));
        $this->app = TestApp::create(TestApp::connection(), $this->users, clock: $this->clock);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->anna = $this->users->add('anna', Roles::MEMBER);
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

    /** Token aus der Adresse (wie der Adapter es aus kalender/<Token>.ics liest) */
    private function token(string $url): string
    {
        $this->assertMatchesRegularExpression('#^https://example\.org/app/kalender/(kcf_[A-Za-z0-9_-]+)\.ics$#', $url);
        return (string) preg_replace('#^.*/kalender/(.+)\.ics$#', '$1', $url);
    }

    /** @return array{status: int, headers: array<string, string>, body?: string} */
    private function fetch(string $url): array
    {
        return $this->app->calendarFeed()->forDelivery($this->token($url));
    }

    private function entry(string $title, string $date, string $time = '10:00'): string
    {
        $entry = $this->ok('POST', '/calendar/entries', ['title' => $title, 'start_date' => $date, 'start_time' => $time]);
        return 'i' . $entry['id'];
    }

    public function testFeedOfTheInternalCalendar(): void
    {
        $this->ok('PATCH', '/admin/settings', ['calendar_source' => 'app', 'calendar_responses' => '1']);
        $work = $this->entry('Arbeitsdienst', '2026-12-05');
        $party = $this->entry('Weihnachtsfeier', '2026-12-19', '18:30');
        $this->entry('Schützenfest 2024', '2024-07-06');
        $declined = $this->entry('Vorstandssitzung', '2026-12-10');
        $this->ok('PUT', "/calendar/$party/response", ['status' => 'yes'], $this->anna);
        $this->ok('PUT', "/calendar/$declined/response", ['status' => 'no'], $this->anna);

        $this->assertTrue($this->ok('GET', '/config', [], $this->anna)['calendarFeed']);
        $links = $this->ok('GET', '/me/calendar-feed', [], $this->anna);
        $this->assertStringStartsWith('webcal://example.org/app/kalender/kcf_' . $this->anna . '-0-', $links['webcal']);
        $this->assertSame('https://calendar.google.com/calendar/render?cid=' . rawurlencode($links['webcal']), $links['google']);
        $this->assertSame($links, $this->ok('GET', '/me/calendar-feed', [], $this->anna), 'gleiche Adresse bei jedem Aufruf');

        $res = $this->fetch($links['url']);
        $this->assertSame(200, $res['status']);
        $this->assertSame('text/calendar; charset=utf-8', $res['headers']['Content-Type']);
        $ics = $res['body'] ?? '';
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("SUMMARY:Arbeitsdienst\r\n", $ics);
        // 10 Uhr in Berlin (Winterzeit) = 9 Uhr UTC
        $this->assertStringContainsString("DTSTART:20261205T090000Z\r\n", $ics);
        $this->assertStringContainsString('SUMMARY:Schützenfest 2024', $ics, 'vergangene Termine bleiben');
        $this->assertStringNotContainsString('Vorstandssitzung', $ics, 'abgesagt: fehlt');
        $this->assertSame(1, substr_count($ics, 'Du hast zugesagt.'));
        $this->assertStringContainsString('Noch keine Rückmeldung. Zu- oder absagen in der App.', $this->unfold($ics));
        $this->assertStringContainsString('URL:https://example.org/app/#/termine/termin/' . $work, $this->unfold($ics));
        $this->assertStringContainsString('UID:' . $work . '@example.org', $ics);

        // Gleicher Inhalt zu einer anderen Zeit: gleiches ETag (DTSTAMP zählt nicht), damit „nicht geändert“ greift
        $this->clock->at = $this->clock->now()->modify('+5 minutes');
        $this->assertSame($res['headers']['ETag'], $this->fetch($links['url'])['headers']['ETag']);

        // Andere sehen ihre eigene Adresse, nicht die von Anna
        $this->assertNotSame($links['url'], $this->ok('GET', '/me/calendar-feed')['url']);
    }

    public function testNewAddressAndNewPasswordEndTheOldOne(): void
    {
        $this->ok('PATCH', '/admin/settings', ['calendar_source' => 'app']);
        $first = $this->ok('GET', '/me/calendar-feed', [], $this->anna)['url'];
        $second = $this->ok('POST', '/me/calendar-feed', [], $this->anna)['url'];
        $this->assertNotSame($first, $second);
        $this->assertSame(404, $this->fetch($first)['status'], 'alte Adresse gilt nicht mehr');
        $this->assertSame(200, $this->fetch($second)['status']);

        $this->ok('POST', '/me/password', ['current_password' => 'geheim123', 'new_password' => 'NeuesPasswort-2026'], $this->anna);
        $this->assertSame(404, $this->fetch($second)['status'], 'neues Passwort beendet das Abo');
        $third = $this->ok('GET', '/me/calendar-feed', [], $this->anna)['url'];
        $this->assertSame(200, $this->fetch($third)['status']);

        // Startpasswort durch die Verwaltung ebenso
        $this->ok('POST', "/members/{$this->anna}/password");
        $this->assertSame(404, $this->fetch($third)['status']);

        // Verändert oder fremd: nichts
        $feed = $this->app->calendarFeed();
        $token = $this->token($this->ok('GET', '/me/calendar-feed', [], $this->anna)['url']);
        $this->assertSame(200, $feed->forDelivery($token)['status']);
        $this->assertSame(404, $feed->forDelivery(substr($token, 0, -1) . (str_ends_with($token, 'A') ? 'B' : 'A'))['status']);
        $this->assertSame(404, $feed->forDelivery(preg_replace('/^kcf_\d+-/', 'kcf_' . $this->admin . '-', $token) ?? '')['status']);
        $this->assertSame(404, $feed->forDelivery('kcf_x')['status']);
    }

    public function testSwitchAndRights(): void
    {
        $this->ok('PATCH', '/admin/settings', ['calendar_source' => 'app']);
        $url = $this->ok('GET', '/me/calendar-feed', [], $this->anna)['url'];
        $this->assertTrue($this->ok('GET', '/admin/settings')['calendar']['feed'], 'Vorgabe an');
        $this->assertSame(400, $this->call('PATCH', '/admin/settings', ['calendar_feed' => 'ja'])->status);

        $this->assertFalse($this->ok('PATCH', '/admin/settings', ['calendar_feed' => '0'])['calendar']['feed']);
        $this->assertSame(404, $this->fetch($url)['status']);
        $this->assertFalse($this->ok('GET', '/config', [], $this->anna)['calendarFeed']);
        $this->assertSame(403, $this->call('GET', '/me/calendar-feed', [], $this->anna)->status);
        $this->ok('PATCH', '/admin/settings', ['calendar_feed' => '1']);
        $this->assertSame(200, $this->fetch($url)['status'], 'wieder eingeschaltet: dieselbe Adresse gilt');

        // Ohne Termine, die die Person sehen darf (und ohne Arbeitsdienste): kein Abo
        $this->app->features()->update(['calendar' => false, 'events' => false, 'work_duties' => false]);
        $this->assertSame(404, $this->fetch($url)['status']);
        $this->assertFalse($this->ok('GET', '/config', [], $this->anna)['calendarFeed']);
        // Öffentliche Termine, wenn es den internen Kalender nicht gibt
        $this->app->features()->update(['events' => true]);
        $this->ok('POST', '/events', ['title' => 'Königsschießen', 'start_date' => '2027-05-01', 'start_time' => '14:00']);
        $res = $this->fetch($url);
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('SUMMARY:Königsschießen', $res['body'] ?? '');
        $this->assertStringContainsString('#/termine/termin/p', $this->unfold($res['body'] ?? ''));

        // Ohne Anmeldung: nichts
        $this->users->current = 0;
        $this->assertSame(401, $this->app->api()->handle(new Request('GET', '/me/calendar-feed', [], []))->status);
    }

    /** iCal liefert nur 90 Tage zurück: Was vorbei ist, bleibt über die Kopie im Abo. */
    public function testPastIcsEventsStayThroughTheArchive(): void
    {
        $body = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:fest\r\nDTSTART:20261120T170000Z\r\nDTEND:20261120T200000Z\r\nSUMMARY:Herbstfest\r\nLOCATION:Festzelt\\, Markt\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:probe\r\nDTSTART:20261216T180000Z\r\nDTEND:20261216T200000Z\r\nSUMMARY:Probe\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $http = new FakeHttpClient(static function () use (&$body): array {
            return ['status' => 200, 'body' => $body];
        });
        $this->app = TestApp::create(TestApp::connection(), $this->users, http: $http, clock: $this->clock);
        $this->ok('PATCH', '/admin/settings', ['calendar_source' => 'ics', 'calendar_ics_url' => 'https://example.org/k.ics']);
        $this->app->calendar()->refreshIfStale();
        $this->assertSame(1, $this->app->calendarFeed()->archive(), 'nur der vergangene Termin');
        $this->assertSame(0, $this->app->calendarFeed()->archive(), 'nicht doppelt');
        $this->assertContains('calendar_archive', Backup::CORE_TABLES);

        $url = $this->ok('GET', '/me/calendar-feed', [], $this->anna)['url'];
        $ics = $this->fetch($url)['body'] ?? '';
        $this->assertSame(1, substr_count($ics, 'SUMMARY:Herbstfest'), 'live und Kopie nur einmal');
        $this->assertStringContainsString("LOCATION:Festzelt\\, Markt\r\n", $ics);

        // Ein halbes Jahr später liefert iCal das Fest nicht mehr
        $this->clock->at = new \DateTimeImmutable('2027-06-01 12:00:00', new \DateTimeZone('UTC'));
        $body = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:sommer\r\nDTSTART:20270610T170000Z\r\nSUMMARY:Sommerfest\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->app->calendar()->clearCache();
        $this->app->calendar()->refreshIfStale();
        $ics = $this->fetch($url)['body'] ?? '';
        $this->assertStringContainsString('SUMMARY:Herbstfest', $ics, 'aus der Kopie');
        $this->assertStringContainsString("DTSTART:20261120T170000Z\r\n", $ics);
        $this->assertStringContainsString('SUMMARY:Sommerfest', $ics);
        $this->assertStringNotContainsString('SUMMARY:Probe', $ics, 'nie kopiert, weil nie vorbei gesehen');
    }

    /** Zeilen höchstens 75 Bytes (ohne Zeilenende), UTF-8 nicht zerteilt, Sonderzeichen maskiert. */
    public function testFoldingAndEscaping(): void
    {
        $this->ok('PATCH', '/admin/settings', ['calendar_source' => 'app']);
        $title = 'Übungsabend; Grüße, Schützen ' . str_repeat('äöü', 30);
        $this->entry($title, '2026-12-03');
        $ics = $this->fetch($this->ok('GET', '/me/calendar-feed', [], $this->anna)['url'])['body'] ?? '';
        foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), $line);
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'UTF-8 nicht zerteilt: ' . $line);
        }
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $ics), 'nur CRLF');
        $this->assertStringContainsString('SUMMARY:Übungsabend\\; Grüße\\, Schützen ' . str_repeat('äöü', 30), $this->unfold($ics));
    }

    public function testSettingValues(): void
    {
        $this->assertSame([CalendarFeedService::SETTING => 'off'], CalendarFeedService::validEnabled('0'));
        $this->assertSame([CalendarFeedService::SETTING => 'on'], CalendarFeedService::validEnabled('1'));
        $this->assertSame([], CalendarFeedService::validEnabled(null), 'nicht mitgeschickt: unverändert');
    }

    private function unfold(string $ics): string
    {
        return str_replace("\r\n ", '', $ics);
    }
}
