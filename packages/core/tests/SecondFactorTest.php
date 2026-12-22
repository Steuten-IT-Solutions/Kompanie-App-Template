<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\SecondFactorService;
use KompanieApp\Core\Domain\Totp;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Zweiter Faktor: Codes nach RFC 6238, einrichten, Ersatzcodes, zurücksetzen. */
final class SecondFactorTest extends TestCase
{
    private FixedClock $clock;
    private FakeUsers $users;
    private App $app;
    private int $admin;

    protected function setUp(): void
    {
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-22 12:00:00 UTC'));
        $this->users = new FakeUsers();
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->app = TestApp::create(TestApp::connection(), $this->users, clock: $this->clock);
        $this->users->current = $this->admin;
    }

    /** @return array{0: int, 1: mixed} */
    private function api(string $method, string $path, array $body = []): array
    {
        $res = $this->app->api()->handle(new Request($method, $path, [], $body, [], '203.0.113.5'));
        return [$res->status, $res->data];
    }

    private function step(): int
    {
        return intdiv($this->clock->now()->getTimestamp(), Totp::PERIOD);
    }

    /** @return array{0: string, 1: list<string>} Schlüssel und Ersatzcodes */
    private function enable(): array
    {
        [$s, $d] = $this->api('POST', '/me/second-factor', ['current_password' => 'geheim123']);
        $this->assertSame(200, $s, json_encode($d));
        [$s, $done] = $this->api('POST', '/me/second-factor/confirm', ['code' => Totp::code($d['secret'], $this->step())]);
        $this->assertSame(200, $s, json_encode($done));
        return [$d['secret'], $done['recovery_codes']];
    }

    public function testCodesMatchRfc6238(): void
    {
        // Anhang B, SHA-1, Schlüssel „12345678901234567890“; dort 8 Ziffern, hier die letzten 6
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
            $this->assertSame($code, Totp::code($secret, intdiv($time, 30)), (string) $time);
        }
        $this->assertSame(1, Totp::match($secret, '287082', 89), 'ein Zeitschritt später gilt er noch');
        $this->assertNull(Totp::match($secret, '287082', 90));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', Totp::secret());
    }

    public function testSetUpNeedsPasswordAndCode(): void
    {
        $factor = $this->app->secondFactor();
        $this->assertSame(400, $this->api('POST', '/me/second-factor', ['current_password' => 'falsch'])[0]);
        [, $d] = $this->api('POST', '/me/second-factor', ['current_password' => 'geheim123']);
        $this->assertStringContainsString('secret=' . $d['secret'], $d['uri']);
        $this->assertFalse($factor->required($this->admin), 'vor dem ersten Code gilt nichts');
        $this->assertFalse($factor->verify($this->admin, Totp::code($d['secret'], $this->step())));
        [$s, $e] = $this->api('POST', '/me/second-factor/confirm', ['code' => '000000']);
        $this->assertSame([400, 'second_factor_wrong'], [$s, $e['code']]);

        [$secret, $codes] = $this->enable();
        $this->assertTrue($factor->required($this->admin));
        $this->assertCount(SecondFactorService::RECOVERY_COUNT, array_unique($codes));
        $this->assertSame([200, ['enabled' => true, 'recovery_left' => 10]], $this->api('GET', '/me/second-factor'));
        $this->assertSame(400, $this->api('POST', '/me/second-factor', ['current_password' => 'geheim123'])[0], 'schon eingerichtet');
        $row = json_encode($this->app->db->selectOne('SELECT recovery FROM {second_factors}'));
        $this->assertStringNotContainsString($codes[0], (string) $row, 'nur Hashes');
        $this->assertNotSame('', $secret);
    }

    public function testEachCodeWorksOnce(): void
    {
        [$secret, $codes] = $this->enable();
        $factor = $this->app->secondFactor();
        $this->assertFalse($factor->verify($this->admin, Totp::code($secret, $this->step())), 'schon beim Einrichten benutzt');
        $this->clock->at = $this->clock->now()->modify('+30 seconds');
        $code = Totp::code($secret, $this->step());
        $this->assertTrue($factor->verify($this->admin, substr($code, 0, 3) . ' ' . substr($code, 3)), 'mit Leerzeichen');
        $this->assertFalse($factor->verify($this->admin, $code));
        $this->assertTrue($factor->verify($this->admin, strtoupper($codes[3])));
        $this->assertFalse($factor->verify($this->admin, $codes[3]));
        $this->assertSame(9, $this->api('GET', '/me/second-factor')[1]['recovery_left']);
    }

    public function testDisableNeedsPasswordAndCode(): void
    {
        [, $codes] = $this->enable();
        $this->assertSame(400, $this->api('POST', '/me/second-factor/disable', ['current_password' => 'falsch', 'code' => $codes[0]])[0]);
        $this->assertSame(400, $this->api('POST', '/me/second-factor/disable', ['current_password' => 'geheim123', 'code' => '123456'])[0]);
        $this->assertTrue($this->app->secondFactor()->required($this->admin));
        $this->assertSame(200, $this->api('POST', '/me/second-factor/disable', ['current_password' => 'geheim123', 'code' => $codes[0]])[0]);
        $this->assertFalse($this->app->secondFactor()->required($this->admin));
    }

    public function testResetOnlyByAnotherAdmin(): void
    {
        $this->enable();
        $this->users->current = $this->users->add('max', Roles::MEMBER);
        $this->assertSame(403, $this->api('DELETE', '/members/' . $this->admin . '/second-factor')[0]);

        $this->users->current = $this->admin;
        $this->assertSame(400, $this->api('DELETE', '/members/' . $this->admin . '/second-factor')[0], 'nicht der eigene');
        $second = $this->users->add('zweiter', Roles::ADMIN);
        $this->users->current = $second;
        $this->assertTrue($this->api('GET', '/config')[1]['auth']['secondFactor']);
        $this->assertTrue($this->api('GET', '/members/' . $this->admin)[1]['second_factor']);
        $this->assertSame(200, $this->api('DELETE', '/members/' . $this->admin . '/second-factor')[0]);
        $this->assertFalse($this->app->secondFactor()->required($this->admin));
        $this->assertSame(404, $this->api('DELETE', '/members/' . $this->admin . '/second-factor')[0]);
    }

    /** Für alle Rollen: selbst einrichten und ausschalten; ein Admin setzt zurück, wer Konten verwaltet nicht. */
    public function testForEveryRole(): void
    {
        foreach ([Roles::MEMBER, Roles::GUEST] as $role) {
            $id = $this->users->add('konto-' . $role, $role);
            $this->users->current = $id;
            $this->assertTrue($this->api('GET', '/config')[1]['auth']['secondFactor']);
            $this->assertSame([200, ['enabled' => false, 'recovery_left' => 0]], $this->api('GET', '/me/second-factor'));
            [, $codes] = $this->enable();
            $this->assertTrue($this->app->secondFactor()->required($id));

            // Wer verwaltet, aber kein Admin ist, sieht ihn nicht und setzt ihn nicht zurück
            $this->users->current = $this->users->add('verwalter-' . $role, Roles::MANAGER);
            $this->assertArrayNotHasKey('second_factor', $this->api('GET', '/members/' . $id)[1]);
            $this->assertSame(403, $this->api('DELETE', '/members/' . $id . '/second-factor')[0]);
            $this->users->current = $this->admin;
            $this->assertTrue($this->api('GET', '/members/' . $id)[1]['second_factor']);

            $this->users->current = $id;
            $this->assertSame(200, $this->api('POST', '/me/second-factor/disable', ['current_password' => 'geheim123', 'code' => $codes[0]])[0]);
            $this->assertFalse($this->app->secondFactor()->required($id));

            $this->enable();
            $this->users->current = $this->admin;
            $this->assertSame(200, $this->api('DELETE', '/members/' . $id . '/second-factor')[0]);
            $this->assertFalse($this->app->secondFactor()->required($id));
        }
    }

    public function testStaysWhenTheRoleChanges(): void
    {
        $this->enable();
        $this->users->setRole($this->admin, Roles::MEMBER);
        $this->assertTrue($this->app->secondFactor()->required($this->admin));
    }

    public function testNotInBackups(): void
    {
        $this->assertNotContains('second_factors', Backup::CORE_TABLES);
    }
}
