<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Tests\Support\FakeMailer;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Arbeitsdienste, Teil 2: Benachrichtigungen (Art work_duties, hier über die Mails nachgesehen) und Kalender-Abo.
 */
final class WorkDutyNotificationTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private FixedClock $clock;
    private int $admin;
    private int $anna;
    private int $ben;
    private int $spiess;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        // Montag, 2. März 2026, 10 Uhr in Berlin
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-03-02 09:00:00', new \DateTimeZone('UTC')));
        $this->app = TestApp::create(TestApp::connection(), $this->users, clock: $this->clock, mailer: new FakeMailer());
        $this->admin = $this->users->create('Ada', 'Zander', 'admin', 'admin@example.org', 'geheim123', Roles::ADMIN);
        $this->users->current = $this->admin;
        $this->ok('PATCH', '/admin/mail', ['from' => 'info@example.org', 'host' => 'smtp.example.org', 'port' => 587, 'secure' => 'starttls', 'user' => 'info', 'password' => 'geheim']);
        $this->anna = $this->users->create('Anna', 'Müller', 'anna', 'anna@example.org', 'geheim123');
        $this->ben = $this->users->create('Ben', 'Becker', 'ben', 'ben@example.org', 'geheim123');
        $this->spiess = $this->users->create('Sven', 'Spieß', 'sven', 'sven@example.org', 'geheim123', Roles::ADMIN);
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

    /** @return array<string, mixed> */
    private function duty(array $in = []): array
    {
        return $this->ok('POST', '/work-duties', $in + ['title' => 'Zelt aufbauen', 'date' => '2026-03-07', 'start_time' => '09:00', 'end_time' => '13:00', 'location' => 'Festplatz']);
    }

    /** @return list<array{user_id: int, title: string, body: string}> Mails der Art work_duties, älteste zuerst; danach geleert */
    private function mails(): array
    {
        $rows = $this->app->db->select('SELECT user_id, title, body FROM {notification_mails} WHERE type = ? ORDER BY id', [PushService::TYPE_WORK_DUTIES]);
        $this->app->db->execute('DELETE FROM {notification_mails}');
        return array_map(static fn (array $r): array => ['user_id' => (int) $r['user_id'], 'title' => (string) $r['title'], 'body' => (string) $r['body']], $rows);
    }

    public function testAssignChangeRemoveAndDelete(): void
    {
        $this->assertContains(PushService::TYPE_WORK_DUTIES, $this->app->push()->availableTypes($this->app->users->find($this->anna)));
        $d = $this->duty();
        $this->assertSame([], $this->mails(), 'Anlegen allein benachrichtigt niemanden');

        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna, $this->ben, $this->admin]]);
        $mails = $this->mails();
        $this->assertSame([$this->anna, $this->ben], array_column($mails, 'user_id'), 'nicht an die Person, die einteilt');
        $this->assertSame('Eingeteilt: Zelt aufbauen', $mails[0]['title']);
        $this->assertStringContainsString('Sa 07.03.2026, 09:00–13:00 Uhr – Festplatz', $mails[0]['body']);

        // Titel allein: keine Nachricht; Ort geändert: an alle außer Abgesagten
        $this->ok('PATCH', "/work-duties/{$d['id']}", ['title' => 'Zelt aufbauen und schmücken']);
        $this->assertSame([], $this->mails());
        $this->ok('PUT', "/work-duties/{$d['id']}/cancel", ['note' => 'Krank'], $this->ben);
        $cancel = $this->mails();
        $this->assertSame([$this->admin, $this->spiess], array_column($cancel, 'user_id'), 'Absage an alle mit manage_work_duties');
        $this->assertSame('Absage: Ben Becker', $cancel[0]['title']);
        $this->assertStringContainsString('Grund: Krank', $cancel[0]['body']);
        $this->ok('PATCH', "/work-duties/{$d['id']}", ['location' => 'Schützenhalle']);
        $mails = $this->mails();
        $this->assertSame([$this->anna], array_column($mails, 'user_id'), 'Ben hat abgesagt, Ada ändert selbst');
        $this->assertSame('Geändert: Zelt aufbauen und schmücken', $mails[0]['title']);

        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->ben, $this->admin]]);
        $mails = $this->mails();
        $this->assertSame([$this->anna], array_column($mails, 'user_id'));
        $this->assertSame('Ausgetragen: Zelt aufbauen und schmücken', $mails[0]['title']);

        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->ben, $this->anna]], $this->spiess);
        $this->mails();
        $this->ok('DELETE', "/work-duties/{$d['id']}", [], $this->spiess);
        $mails = $this->mails();
        $this->assertSame([$this->anna], array_column($mails, 'user_id'), 'nicht an Abgesagte und nicht an die Person, die löscht');
        $this->assertSame('Fällt aus: Zelt aufbauen und schmücken', $mails[0]['title']);
    }

    public function testNoNotificationsForPastDuties(): void
    {
        $d = $this->duty(['date' => '2026-02-20']);
        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna]]);
        $this->ok('PATCH', "/work-duties/{$d['id']}", ['location' => 'anderswo']);
        $this->assertSame([], $this->mails());
    }

    public function testReminderTheDayBefore(): void
    {
        $d = $this->duty(['date' => '2026-03-03', 'self_signup' => true]);
        $this->duty(['title' => 'Später', 'date' => '2026-03-04']);
        $this->ok('POST', "/work-duties/{$d['id']}/signup", [], $this->anna);
        $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna, $this->ben]]);
        $this->ok('PUT', "/work-duties/{$d['id']}/cancel", ['note' => 'Urlaub'], $this->ben);
        $this->mails();

        $triggers = $this->app->pushTriggers();
        $berlin = new \DateTimeZone('Europe/Berlin');
        $this->assertSame(0, $triggers->sendWorkDutyReminders(new \DateTimeImmutable('2026-03-02 10:00', $berlin)), 'vor der Uhrzeit der Erinnerung');
        $this->assertSame([], $this->mails());
        $triggers->sendWorkDutyReminders(new \DateTimeImmutable('2026-03-02 18:30', $berlin));
        $mails = $this->mails();
        $this->assertSame([$this->anna], array_column($mails, 'user_id'), 'ohne Abgesagte, nur der Dienst von morgen');
        $this->assertSame('Morgen Arbeitsdienst: Zelt aufbauen', $mails[0]['title']);
        $triggers->sendWorkDutyReminders(new \DateTimeImmutable('2026-03-02 19:30', $berlin));
        $this->assertSame([], $this->mails(), 'einmal am Tag');

        $this->app->features()->update(['work_duties' => false]);
        $this->assertNotContains(PushService::TYPE_WORK_DUTIES, $this->app->push()->availableTypes($this->app->users->find($this->anna)));
    }

    public function testCalendarFeed(): void
    {
        $this->ok('PATCH', '/admin/settings', ['calendar_source' => 'app']);
        $entry = $this->ok('POST', '/calendar/entries', ['title' => 'Schützenfest', 'start_date' => '2026-03-14', 'start_time' => '14:00']);
        $events = array_column($this->ok('GET', '/work-duties/events'), 'title', 'key');
        $this->assertSame('Schützenfest', $events['i' . $entry['id']] ?? null);

        $linked = $this->duty(['title' => 'Ausschank', 'date' => '2026-03-14', 'start_time' => '15:00', 'end_time' => '18:00', 'event_key' => 'i' . $entry['id']]);
        $own = $this->duty(['date' => '2026-03-07']);
        $allDay = $this->duty(['title' => 'Aufräumen', 'date' => '2026-03-15', 'start_time' => null, 'end_time' => null, 'location' => '']);
        $cancelled = $this->duty(['title' => 'Abgesagt', 'date' => '2026-03-08']);
        foreach ([$linked, $own, $allDay, $cancelled] as $d) {
            $this->ok('PUT', "/work-duties/{$d['id']}/people", ['user_ids' => [$this->anna]]);
        }
        $this->ok('PUT', "/work-duties/{$cancelled['id']}/cancel", ['note' => 'Keine Zeit'], $this->anna);

        $links = $this->ok('GET', '/me/calendar-feed', [], $this->anna);
        $token = (string) preg_replace('#^.*/kalender/(.+)\.ics$#', '$1', $links['url']);
        $ics = str_replace("\r\n ", '', $this->app->calendarFeed()->forDelivery($token)['body'] ?? '');
        $this->assertSame(1, substr_count($ics, 'SUMMARY:Schützenfest'));
        $this->assertStringNotContainsString('SUMMARY:Arbeitsdienst: Ausschank', $ics, 'verknüpft: nicht doppelt');
        $this->assertStringContainsString('Du hast dabei Arbeitsdienst: Ausschank (15:00–18:00)', $ics);
        $this->assertStringContainsString("SUMMARY:Arbeitsdienst: Zelt aufbauen\r\n", $ics);
        // 9 Uhr in Berlin (Winterzeit) = 8 Uhr UTC
        $this->assertStringContainsString("DTSTART:20260307T080000Z\r\nDTEND:20260307T120000Z\r\n", $ics);
        $this->assertStringContainsString('URL:https://example.org/app/#/arbeitsdienste/' . $own['id'], $ics);
        $this->assertStringContainsString('UID:arbeitsdienst-' . $own['id'] . '@example.org', $ics);
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20260315\r\nDTEND;VALUE=DATE:20260316\r\n", $ics);
        $this->assertStringNotContainsString('Abgesagt', $ics);

        // Ohne Termine (Kalender aus) bekommt ein Mitglied das Abo trotzdem für die eigenen Dienste
        $this->app->features()->update(['calendar' => false, 'events' => false]);
        $this->assertTrue($this->ok('GET', '/config', [], $this->anna)['calendarFeed']);
        $this->app->features()->update(['work_duties' => false]);
        $this->assertFalse($this->ok('GET', '/config', [], $this->anna)['calendarFeed']);
    }
}
