<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\PasswordResetService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Tests\Support\FakeMailer;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\MemorySettings;
use KompanieApp\Core\Tests\Support\NullScheduler;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** „Passwort vergessen“ per E-Mail: Link anfordern, neues Passwort festlegen, nichts verraten, Grenzen. */
final class PasswordResetTest extends TestCase
{
    private FixedClock $clock;
    private FakeUsers $users;
    private FakeMailer $mailer;
    private int $anna;

    protected function setUp(): void
    {
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-22 12:00:00 UTC'));
        $this->users = new FakeUsers();
        $this->mailer = new FakeMailer();
        $this->anna = $this->users->add('anna', Roles::MEMBER);
        $this->users->updateProfile($this->anna, 'Anna', 'Muster', 'anna@example.org', null);
    }

    private function app(bool $mail = true): App
    {
        $settings = new MemorySettings();
        if ($mail) {
            $settings->set('smtp_host', 'smtp.example.org');
            $settings->set('mail_from', 'info@kompanie.example');
        }
        return TestApp::create(TestApp::connection(), $this->users, settings: $settings, clock: $this->clock, mailer: $this->mailer, scheduler: new NullScheduler());
    }

    /** @return array{0: int, 1: mixed} */
    private function post(App $app, string $path, array $body, string $client = '203.0.113.5'): array
    {
        $res = $app->api()->handle(new Request('POST', $path, [], $body, [], $client));
        return [$res->status, $res->data];
    }

    /** Link anfordern, Aufgabe ausführen: die Token aus den neuen Mails. @return list<string> */
    private function tokens(App $app, string $username, string $client = '203.0.113.5'): array
    {
        $before = count($this->mailer->sent);
        [$s, $d] = $this->post($app, '/auth/password-reset', ['username' => $username], $client);
        $this->assertSame([200, ['requested' => true]], [$s, $d]);
        $app->runTask(PasswordResetService::TASK);
        return array_map(function ($mail): string {
            $this->assertSame(1, preg_match('~#/passwort/([0-9a-f]{64})~', $mail->text, $m));
            return $m[1];
        }, array_slice($this->mailer->sent, $before));
    }

    public function testLinkSetsANewPasswordOnce(): void
    {
        $app = $this->app();
        [$token] = $this->tokens($app, 'Anna');
        $mail = $this->mailer->sent[0];
        $this->assertSame('anna@example.org', $mail->to);
        $this->assertStringContainsString('anna', $mail->text);
        $this->assertSame(0, (int) $app->db->scalar('SELECT COUNT(*) FROM {password_resets} WHERE token_hash = ?', [$token]), 'nur der Hash');

        [$s, $d] = $this->post($app, '/auth/password-reset/confirm', ['token' => $token, 'password' => 'kurz']);
        $this->assertSame(400, $s, json_encode($d));
        [$s, $d] = $this->post($app, '/auth/password-reset/confirm', ['token' => $token, 'password' => 'ganz-neues-passwort']);
        $this->assertSame(200, $s, json_encode($d));
        $this->assertTrue($this->users->verifyPassword($this->anna, 'ganz-neues-passwort'));
        $this->assertNull($this->users->currentUser(), 'niemand wird angemeldet');

        [$s, $d] = $this->post($app, '/auth/password-reset/confirm', ['token' => $token, 'password' => 'noch-ein-passwort']);
        $this->assertSame([400, 'link_invalid'], [$s, $d['code']]);
        $this->assertTrue($this->users->verifyPassword($this->anna, 'ganz-neues-passwort'));
    }

    public function testUnknownAccountsGetTheSameAnswerAndNoMail(): void
    {
        $app = $this->app();
        $this->users->add('ohnemail', Roles::MEMBER);
        $this->assertSame([], $this->tokens($app, 'niemand@example.org'));
        $this->assertSame([], $this->tokens($app, 'ohnemail'));
        $this->assertCount(1, $this->tokens($app, 'ANNA@example.org'));
        $this->assertSame(1, (int) $app->db->scalar('SELECT COUNT(*) FROM {password_resets}'), 'Anfragen ohne Konto bleiben nicht liegen');
    }

    public function testSharedAddressGetsOneMailPerAccount(): void
    {
        $app = $this->app();
        $otto = $this->users->add('otto', Roles::MEMBER);
        $this->users->updateProfile($otto, 'Otto', 'Muster', 'anna@example.org', null);
        $tokens = $this->tokens($app, 'anna@example.org');
        $this->assertCount(2, $tokens);
        $this->assertStringContainsString('otto', $this->mailer->sent[1]->text);
    }

    public function testLinksExpireAndEndWithANewPasswordOrAddress(): void
    {
        $app = $this->app();
        $confirm = fn (string $token): int => $this->post($app, '/auth/password-reset/confirm', ['token' => $token, 'password' => 'ganz-neues-passwort'])[0];

        [$token] = $this->tokens($app, 'anna');
        $this->clock->at = $this->clock->now()->modify('+61 minutes');
        $this->assertSame(400, $confirm($token), 'abgelaufen');

        [$token] = $this->tokens($app, 'anna');
        $this->users->updateProfile($this->anna, 'Anna', 'Muster', 'neu@example.org', null);
        $this->assertSame(400, $confirm($token), 'E-Mail-Adresse geändert');

        [$token] = $this->tokens($app, 'anna');
        $this->users->current = $this->anna;
        [$s, $d] = $this->post($app, '/me/password', ['current_password' => 'geheim123', 'new_password' => 'selbst-geaendert']);
        $this->assertSame(200, $s, json_encode($d));
        $this->users->current = null;
        $this->assertSame(400, $confirm($token), 'Passwort inzwischen geändert');
        $this->assertTrue($this->users->verifyPassword($this->anna, 'selbst-geaendert'));
    }

    public function testOldAddressIsToldAboutANewOne(): void
    {
        $app = $this->app();
        $admin = $this->users->add('chef', Roles::ADMIN);
        $this->users->current = $admin;
        $patch = fn (array $body): int => $app->api()->handle(new Request('PATCH', "/members/{$this->anna}/account", [], $body))->status;
        $this->assertSame(200, $patch(['first_name' => 'Anne', 'email' => 'ANNA@example.org']));
        $this->assertCount(0, $this->mailer->sent, 'nur Groß-/Kleinschreibung');
        $this->assertSame(200, $patch(['email' => 'neu@example.org']));
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame('ANNA@example.org', $this->mailer->sent[0]->to);
        $this->assertStringContainsString('anna', $this->mailer->sent[0]->text);
        $this->assertStringNotContainsString('neu@example.org', $this->mailer->sent[0]->text);
    }

    public function testFormerMembersKeepIt(): void
    {
        $app = $this->app();
        $admin = $this->users->add('chef', Roles::ADMIN);
        $this->users->current = $admin;
        $call = fn (string $method, string $path, array $body): int => $app->api()->handle(new Request($method, $path, [], $body))->status;
        $this->assertSame(200, $call('PUT', "/members/{$this->anna}/former", ['reason' => 'left']));
        $before = count($this->mailer->sent);
        [$token] = $this->tokens($app, 'anna');
        $this->assertCount($before + 1, $this->mailer->sent);
        $this->assertSame(200, $this->post($app, '/auth/password-reset/confirm', ['token' => $token, 'password' => 'ganz-neues-passwort'])[0]);
        $this->assertTrue($this->users->verifyPassword($this->anna, 'ganz-neues-passwort'));

        // Weil die Adresse „Passwort vergessen“ öffnet, gelten auch die Grenzen für Konten mit Zugang.
        $this->assertSame(201, $call('POST', '/admin/roles', ['label' => 'Pflege', 'capabilities' => TestApp::caps(['member', 'view_personal', 'manage_personal'])]));
        $this->users->current = $this->users->add('pflege', 'r1');
        $this->assertSame(403, $call('PUT', "/members/{$this->anna}/personal", ['email' => 'fremd@example.org']));
    }

    public function testRequestsAreLimited(): void
    {
        $app = $this->app();
        $mails = 0;
        for ($i = 0; $i < PasswordResetService::CLIENT_RATE; $i++) {
            $mails += count($this->tokens($app, 'anna'));
        }
        $this->assertSame(PasswordResetService::ACCOUNT_RATE, $mails, 'je Konto');
        $this->assertSame(429, $this->post($app, '/auth/password-reset', ['username' => 'anna'])[0], 'je Absender');
        $this->assertSame([], $this->tokens($app, 'anna', '198.51.100.7'), 'andere Absender, gleiches Konto');
    }

    public function testOnlyWithMailAndNotInBackups(): void
    {
        $app = $this->app(false);
        [$s, $d] = $this->post($app, '/auth/password-reset', ['username' => 'anna']);
        $this->assertSame([404, 'password_reset_unavailable'], [$s, $d['code']]);
        $this->assertFalse($app->api()->handle(new Request('GET', '/config', [], [], [], '203.0.113.5'))->data['passwordReset']);
        $this->assertTrue($this->app()->api()->handle(new Request('GET', '/config', [], [], [], '203.0.113.5'))->data['passwordReset']);
        $this->assertNotContains('password_resets', Backup::CORE_TABLES);
    }
}
