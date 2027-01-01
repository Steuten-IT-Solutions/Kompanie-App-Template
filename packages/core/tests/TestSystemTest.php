<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Tests\Support\FakeTestSystem;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Schalter „Testsystem“ in den Einstellungen (Domain\TestSystemService) */
final class TestSystemTest extends TestCase
{
    private FakeUsers $users;

    private function app(?FakeTestSystem $system): App
    {
        $this->users = new FakeUsers();
        $app = TestApp::create(TestApp::connection(), $this->users, testSystem: $system);
        $this->users->current = $this->users->add('admin', Roles::ADMIN);
        return $app;
    }

    /** @param array<string, mixed> $body */
    private function call(App $app, string $method, array $body = []): Response
    {
        return $app->api()->handle(new Request($method, '/admin/test-system', [], $body));
    }

    private function queueMail(App $app): void
    {
        $now = $app->time()->nowUtc();
        $app->db->insert('notification_mails', ['user_id' => 1, 'email' => 'a@example.org', 'type' => 'news', 'title' => 'T', 'body' => '', 'route' => 'news', 'status' => 'pending', 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);
    }

    public function testSwitchesAndDropsWhatWaits(): void
    {
        $system = new FakeTestSystem();
        $app = $this->app($system);
        $this->assertSame(['enabled' => false], $this->call($app, 'GET')->data);
        foreach ([true, false] as $on) {
            $this->queueMail($app);
            $app->push()->repository()->enqueue([['subscription_id' => 1, 'payload' => '{}']], 'normal', 60, $app->time()->nowUtc());
            $app->settings->set(PushService::NEWS_SETTING, ['ids' => ['1'], 'newest' => '']);
            $this->assertSame(['enabled' => $on], $this->call($app, 'PUT', ['enabled' => $on])->data);
            $this->assertSame($on, $system->on);
            $this->assertSame(0, $app->notificationMails()->pendingCount());
            $this->assertSame(0, $app->push()->repository()->counts()['queued']);
            $this->assertNull($app->settings->get(PushService::NEWS_SETTING), 'nächster Abgleich merkt sich nur den Stand');
        }
    }

    public function testPushIsOffOnPurposeNotMissingOnTheServer(): void
    {
        $push = static fn (App $app): array => array_column($app->status()->report()['items'], null, 'key')['push'];
        $app = TestApp::create(TestApp::connection(), new FakeUsers(), testCopy: true);
        $this->assertFalse($app->push()->supported());
        $this->assertSame(\KompanieApp\Core\Push\WebPushCrypto::requirements(), $app->push()->adminStatus()['missing'], 'nur, was dem Server fehlt');
        $this->assertSame(['ok', 'Diese App ist ein Testsystem und verschickt keine Benachrichtigungen.'], [$push($app)['level'], $push($app)['text']]);
        $this->assertStringNotContainsString('Testsystem', $push($this->app(null))['text']);
    }

    public function testNothingIsDroppedWithoutASwitch(): void
    {
        $system = new FakeTestSystem();
        $app = $this->app($system);
        $this->queueMail($app);
        $this->assertSame(200, $this->call($app, 'PUT', ['enabled' => false])->status);
        $this->assertSame(1, $app->notificationMails()->pendingCount(), 'schon aus');
        $system->refuse = 'Verbunden';
        $res = $this->call($app, 'PUT', ['enabled' => true]);
        $this->assertSame(400, $res->status);
        $this->assertSame('Verbunden', $res->data['message']);
        $this->assertSame(1, $app->notificationMails()->pendingCount(), 'Wechsel abgelehnt');
        $this->assertSame(400, $this->call($app, 'PUT', ['enabled' => 'ja'])->status);
    }

    public function testOnlyWithTheRightAndOnlyWhereThereIsASwitch(): void
    {
        $app = $this->app(new FakeTestSystem());
        $this->users->current = $this->users->add('mitglied', Roles::MEMBER);
        $this->assertSame(403, $this->call($app, 'PUT', ['enabled' => true])->status);
        $this->assertSame(404, $this->call($this->app(null), 'GET')->status);
    }
}
