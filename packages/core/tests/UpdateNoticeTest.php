<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Port\UpdateTarget;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Push\WebPushCrypto;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\MemorySettings;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Benachrichtigung, wenn die App selbst ein Update eingespielt hat: von der neuen Version, einmal, nur an die Admins. */
final class UpdateNoticeTest extends TestCase
{
    private FakeUsers $users;
    private MemorySettings $settings;
    private App $app;
    private UpdateTarget $target;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->settings = new MemorySettings();
        $this->target = new class () implements UpdateTarget {
            public function variant(): string
            {
                return 'standalone';
            }

            public function problems(array $entry): array
            {
                return [];
            }

            public function autoUpdateAllowed(): bool
            {
                return true;
            }

            public function install(string $zipFile, string $version): void
            {
            }
        };
        $this->app = TestApp::create(
            TestApp::connection(),
            $this->users,
            settings: $this->settings,
            packageConfig: ['kompanie' => 'org/k', 'updatesUrl' => 'https://example.org/updates.json'],
            updateTarget: $this->target,
            version: '1.0.0.2',
        );
        if (!$this->app->push()->supported()) {
            $this->markTestSkipped('ohne Push-Unterstützung');
        }
        foreach (['admin' => Roles::ADMIN, 'mitglied' => Roles::MEMBER] as $name => $role) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $this->assertNotFalse($key);
            $keys = ['p256dh' => WebPushCrypto::b64uEncode(WebPushCrypto::rawPublic($key)), 'auth' => WebPushCrypto::b64uEncode(random_bytes(16))];
            $this->app->push()->subscribe($this->users->find($this->users->add($name, $role)), 'https://fcm.googleapis.com/fcm/send/' . $name, $keys, null, null, '1.2.3.4');
        }
    }

    /** @return list<array{string, string, string}> Gerät, Text, Ziel */
    private function queued(): array
    {
        $rows = $this->app->db->select('SELECT s.endpoint, q.payload FROM {push_queue} q JOIN {push_subscriptions} s ON s.id = q.subscription_id ORDER BY q.id');
        return array_map(static function (array $row): array {
            $msg = json_decode((string) $row['payload'], true);
            return [basename((string) $row['endpoint']), $msg['body'], $msg['route']];
        }, $rows);
    }

    private function last(string $kind, string $from, int $at): void
    {
        $this->settings->set('update_last', ['from' => $from, 'to' => '1.0.0.2', 'kind' => $kind, 'at' => $at, 'ok' => true, 'error' => '']);
    }

    public function testAutomaticUpdateIsAnnouncedOnceToAdmins(): void
    {
        $this->last('auto', '1.0.0.1', 1000);
        $this->app->upgrade();
        $this->app->upgrade();
        $this->assertSame([['admin', 'Version 1.0.0.2 wurde automatisch installiert.', 'einstellungen/neuerungen']], $this->queued());
        $this->assertArrayHasKey(PushService::TYPE_UPDATES, $this->app->push()->types());
    }

    public function testReplacedWithdrawnVersionIsAnnounced(): void
    {
        $this->last('withdrawn', '1.0.0.3', 1000);
        $this->app->upgrade();
        $this->assertSame([['admin', 'Version 1.0.0.3 wurde zurückgezogen. Die App hat sie automatisch durch Version 1.0.0.2 ersetzt.', 'einstellungen/zustand']], $this->queued());
    }

    public function testMissingUpdateKeyIsMentioned(): void
    {
        // Umstieg auf das gemeinsame Paket (ADR 0014)
        $this->last('auto', '1.0.0.1', 1000);
        TestApp::create(
            $this->app->db,
            $this->users,
            settings: $this->settings,
            packageConfig: ['kompanie' => 'org/kern', 'from' => 'org/k', 'updatesUrl' => 'https://example.org/updates/check', 'updateKey' => true],
            updateTarget: $this->target,
            version: '1.0.0.2',
        )->upgrade();
        $this->assertSame([['admin', 'Version 1.0.0.2 wurde automatisch installiert. Für weitere Updates bitte den Update-Schlüssel eintragen.', 'einstellungen/zustand']], $this->queued());
    }

    public function testManualUpdateIsNotAnnounced(): void
    {
        $this->last('manual', '1.0.0.1', 1000);
        $this->app->upgrade();
        $this->last('rollback', '1.0.0.3', 2000);
        $this->app->upgrade();
        $this->assertSame([], $this->queued());
    }
}
