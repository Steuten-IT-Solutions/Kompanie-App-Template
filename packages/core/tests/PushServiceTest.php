<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\EventResponseService;
use KompanieApp\Core\Domain\LanguageService;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Port\NewsSource;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Push\WebPushCrypto;
use KompanieApp\Core\Tests\Support\FakeHttpClient;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\MemorySettings;
use KompanieApp\Core\Tests\Support\NullScheduler;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Web Push (Issue #19): Typen je Bereich, Abos, Gäste, Warteschlange, Versand, Auslöser. */
final class PushServiceTest extends TestCase
{
    private FakeUsers $users;
    private FakeHttpClient $http;
    private FixedClock $clock;
    private MemorySettings $settings;
    private NullScheduler $scheduler;
    /** Antwort der Push-Dienste je Endpoint (Status), sonst 201 */
    private array $pushStatus = [];
    /** Inhalt des iCal-Feeds */
    private string $ics = '';
    /** Neuigkeiten der Quelle: [Titel, Datum], neueste zuerst */
    private array $feed = [];

    /** @return list<array{0: string, 1: string}> */
    public function feed(): array
    {
        return $this->feed;
    }

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-10-19 10:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->settings = new MemorySettings(['calendar_ics_url' => 'https://example.org/k.ics']);
        $this->scheduler = new NullScheduler();
        $this->http = new FakeHttpClient(function (string $method, string $url) {
            if (str_ends_with($url, '.ics')) {
                return ['status' => 200, 'body' => $this->ics];
            }
            return ['status' => $this->pushStatus[$url] ?? 201, 'body' => ''];
        });
    }

    /** @param array<string, bool>|null $features */
    private function app(?array $features = null): App
    {
        $app = TestApp::create(TestApp::connection(), $this->users, [], $this->http, null, $this->settings, $this->clock, $features, [], $this->scheduler);
        $app->scheduleTasks();
        return $app;
    }

    /** @return array{endpoint: string, keys: array{p256dh: string, auth: string}, key: \OpenSSLAsymmetricKey, auth: string} */
    private static function device(string $name): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $auth = random_bytes(16);
        return [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/send/' . $name,
            'keys' => ['p256dh' => WebPushCrypto::b64uEncode(WebPushCrypto::rawPublic($key)), 'auth' => WebPushCrypto::b64uEncode($auth)],
            'key' => $key,
            'auth' => $auth,
        ];
    }

    /** @return array<int, array{url: string, body: ?string, headers: array}> Anfragen an Push-Dienste */
    private function pushes(): array
    {
        return array_values(array_filter($this->http->calls, static fn (array $c): bool => str_starts_with($c['url'], 'https://fcm.googleapis.com/fcm/send/')));
    }

    /** Entschlüsselt den Inhalt einer gesendeten Nachricht als Gerät. */
    private static function decrypt(string $body, array $device): array
    {
        $salt = substr($body, 0, 16);
        $idlen = ord($body[20]);
        $asPublic = substr($body, 21, $idlen);
        $data = substr($body, 21 + $idlen);
        $ua = WebPushCrypto::rawPublic($device['key']);
        $ecdh = (string) openssl_pkey_derive(self::key($asPublic), $device['key'], 32);
        $prkKey = hash_hmac('sha256', $ecdh, $device['auth'], true);
        $ikm = hash_hmac('sha256', "WebPush: info\0" . $ua . $asPublic . "\x01", $prkKey, true);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
        $plain = (string) openssl_decrypt(substr($data, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($data, -16));
        return (array) json_decode(rtrim($plain, "\x02"), true);
    }

    private static function key(string $raw): \OpenSSLAsymmetricKey
    {
        $key = WebPushCrypto::publicKeyFromRaw($raw);
        self::assertNotNull($key);
        return $key;
    }

    public function testTypesFollowFeaturesAndRoles(): void
    {
        $app = $this->app();
        $member = $this->users->find($this->users->add('m', Roles::MEMBER));
        $guest = $this->users->find($this->users->add('g', Roles::GUEST));
        $p = $app->push();
        $this->assertSame(['board', 'board_reminder', 'polls', 'birthdays', 'reports', 'penalties', 'points', 'ranks', 'titles', 'events', 'reminder', 'lists', 'work_duties', 'news'], $p->availableTypes($member), 'Zu- und Absagen erst nach dem Einschalten');
        $app->settings->set(EventResponseService::ENABLED_SETTING, true);
        $this->assertSame(['board', 'board_reminder', 'polls', 'birthdays', 'reports', 'penalties', 'points', 'ranks', 'titles', 'events', 'reminder', 'responses', 'waitlist', 'lists', 'work_duties', 'news'], $p->availableTypes($member));
        $this->assertSame(['board_public', 'events', 'reminder', 'news'], $p->availableTypes(null), 'Gäste ohne Konto: nur Öffentliches');
        $this->assertSame(['board_public', 'reports', 'events', 'reminder', 'news'], $p->availableTypes($guest), 'Konto ohne Mitgliederbereich; Antworten auf Fehlermeldungen für alle Konten');

        $app->features()->update(['penalties' => false, 'news' => false, 'events' => false, 'ranks' => false, 'titles' => false, 'board' => false, 'polls' => false, 'birthdays' => false]);
        $this->assertSame(['reports', 'points', 'events', 'reminder', 'responses', 'waitlist', 'lists', 'work_duties'], $p->availableTypes($member), 'Termine aus dem Kalender');
        $this->assertSame([], $p->availableTypes(null), 'ohne öffentliche Termine und News nichts für Gäste');
        $this->assertSame(0, $p->notifyAll('news', PushService::message('x', 'y', 'news')), 'ausgeschalteter Bereich: kein Versand');
    }

    public function testSubscribeValidatesAndGuestsNeedTheirSecret(): void
    {
        $app = $this->app();
        $p = $app->push();
        $d = self::device('a');
        $sub = $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '1.2.3.4');
        $this->assertSame(['board_public', 'events', 'reminder', 'news'], $sub['types']);

        foreach ([
            'kein https' => ['http://fcm.googleapis.com/fcm/send/x', $d['keys']],
            'fremder Server' => ['https://intern.example.test/x', $d['keys']],
            'ähnlicher Name' => ['https://evilfcm.googleapis.com.example.test/x', $d['keys']],
            'eigener Port' => ['https://fcm.googleapis.com:8443/x', $d['keys']],
            'kaputter Schlüssel' => ['https://fcm.googleapis.com/fcm/send/b', ['p256dh' => WebPushCrypto::b64uEncode(str_repeat("\x04", 65)), 'auth' => $d['keys']['auth']]],
            'auth zu kurz' => ['https://fcm.googleapis.com/fcm/send/c', ['p256dh' => $d['keys']['p256dh'], 'auth' => 'abc']],
        ] as $name => [$endpoint, $keys]) {
            try {
                $p->subscribe(null, $endpoint, $keys, null, null, '1.2.3.4');
                $this->fail($name);
            } catch (ApiError $e) {
                $this->assertSame(400, $e->status, $name);
            }
        }

        // Gäste ändern und löschen nur mit dem auth-Geheimnis des Geräts.
        try {
            $p->update(null, $d['endpoint'], WebPushCrypto::b64uEncode(random_bytes(16)), ['news'], null);
            $this->fail('falsches Geheimnis');
        } catch (ApiError $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertSame(['news'], $p->update(null, $d['endpoint'], $d['keys']['auth'], ['news', 'penalties'], null)['types'], 'nur erlaubte Typen');
        $this->assertFalse($p->unsubscribe(null, $d['endpoint'], WebPushCrypto::b64uEncode(random_bytes(16))));
        $this->assertTrue($p->unsubscribe(null, $d['endpoint'], $d['keys']['auth']));
    }

    /** Standardmäßig an: Neu angebotene Arten (neue Rolle, Bereich) kommen dazu, selbst abgeschaltete bleiben aus. */
    public function testNewlyOfferedTypesSwitchOnButOptOutsStayOff(): void
    {
        $app = $this->app();
        $p = $app->push();
        $id = $this->users->add('neu', Roles::GUEST);
        $d = self::device('neu');
        $p->subscribe($this->users->find($id), $d['endpoint'], $d['keys'], null, null, '');
        $sub = $p->update($this->users->find($id), $d['endpoint'], null, ['board_public', 'events', 'reminder'], null);
        $this->assertSame(['board_public', 'events', 'reminder'], $sub['types'], 'News selbst abgeschaltet');
        $this->assertSame(0, $p->addNewTypes(), 'ohne Änderung nichts zu tun');

        $this->users->setRole($id, Roles::MEMBER);
        $app->db->execute('DELETE FROM {change_log}');
        $this->assertSame(1, $p->addNewTypes());
        $row = $app->db->selectOne('SELECT actor_id, action, changes FROM {change_log}');
        $this->assertSame([0, 'update'], [(int) ($row['actor_id'] ?? -1), (string) ($row['action'] ?? '')], 'neue Arten von selbst an: System, alt → neu');
        $changes = (array) json_decode((string) ($row['changes'] ?? ''), true);
        $this->assertNotSame([], $changes);
        $this->assertSame(['aus', 'an'], [$changes[0]['o'] ?? null, $changes[0]['n'] ?? null], 'nur die neu eingeschalteten Arten');
        $this->assertNotContains($p->types()['news']['label'], array_column($changes, 'f'), 'selbst abgeschaltete News bleibt aus');
        $sub = $p->repository()->byEndpoint($d['endpoint']);
        $this->assertNotNull($sub);
        $this->assertSame(['board', 'board_public', 'board_reminder', 'polls', 'birthdays', 'penalties', 'points', 'ranks', 'titles', 'events', 'reminder', 'lists', 'work_duties'], $sub['types'], 'neue Arten der Rolle an, News bleibt aus');
        $this->assertSame(0, $p->addNewTypes(), 'nur einmal');

        // Bereich aus und wieder an: Die Art kennt das Gerät schon, abgeschaltet bleibt abgeschaltet.
        $p->update($this->users->find($id), $d['endpoint'], null, ['board', 'events'], null);
        $app->features()->update(['polls' => false]);
        $app->features()->update(['polls' => true]);
        $p->addNewTypes();
        $this->assertSame(['board', 'events'], $p->repository()->byEndpoint($d['endpoint'])['types'] ?? null);

        // Ein Bereich, den es beim Anmelden des Geräts nicht gab, kommt dazu (auch ohne erstes Einschalten).
        $app->features()->update(['news' => false]);
        $other = self::device('ohne-news');
        $p->subscribe($this->users->find($id), $other['endpoint'], $other['keys'], ['events'], null, '');
        $app->features()->update(['news' => true]);
        $sub = $p->addNewTypesTo($p->own($this->users->find($id), $other['endpoint'], null), $this->users->find($id));
        $this->assertSame(['events', 'news'], $sub['types']);
        $this->assertSame(['events', 'news'], $p->repository()->byEndpoint($other['endpoint'])['types'] ?? null);
    }

    /** Abos von vor der Regel: Was gerade angeboten wird, gilt als bekannt; erst später Neues kommt dazu. */
    public function testOlderSubscriptionsKeepTheirChoice(): void
    {
        $app = $this->app();
        $p = $app->push();
        $id = $this->users->add('alt', Roles::GUEST);
        $d = self::device('alt');
        $p->repository()->insert($id, $d['endpoint'], $d['keys']['p256dh'], $d['keys']['auth'], ['events'], false, $app->time()->nowUtc());
        $legacy = $p->repository()->byEndpoint($d['endpoint']);
        $this->assertNotNull($legacy);
        $this->assertNull($legacy['offered']);
        $this->assertSame(0, $p->addNewTypes());
        $sub = $p->repository()->byEndpoint($d['endpoint']);
        $this->assertSame(['events'], $sub['types'] ?? null, 'News und Erinnerung bleiben aus (vielleicht abgeschaltet)');
        $this->assertSame(['events', 'board_public', 'reports', 'reminder', 'news'], $sub['offered'] ?? null);

        $this->users->setRole($id, Roles::MEMBER);
        $app->push()->addNewTypes();
        $this->assertContains('polls', $p->repository()->byEndpoint($d['endpoint'])['types'] ?? []);
        $this->assertNotContains('news', $p->repository()->byEndpoint($d['endpoint'])['types'] ?? []);
    }

    public function testDeviceMovesToAnotherAccountOnlyWithItsSecret(): void
    {
        $app = $this->app();
        $p = $app->push();
        $anna = $this->users->find($this->users->add('anna', Roles::MEMBER));
        $max = $this->users->find($this->users->add('max', Roles::MEMBER));
        $d = self::device('shared');
        $p->subscribe($anna, $d['endpoint'], $d['keys'], ['points'], true, '');
        $other = self::device('other');
        try {
            $p->subscribe($max, $d['endpoint'], $other['keys'], null, null, '');
            $this->fail('fremdes Gerät übernimmt das Abo');
        } catch (ApiError $e) {
            $this->assertSame(403, $e->status);
        }
        $sub = $p->subscribe($max, $d['endpoint'], $d['keys'], null, null, '');
        $this->assertSame($max->id, $sub['user_id'], 'dasselbe Gerät, anderes Konto');
        $this->assertFalse($sub['details'], 'Einstellungen des vorigen Kontos werden nicht übernommen');
    }

    /** Entfernte Geräte von Konten kommen mit Grund ins Änderungsprotokoll (Gäste nicht). */
    public function testRemovedDevicesAreLoggedWithReason(): void
    {
        $app = $this->app();
        $p = $app->push();
        $anna = $this->users->find($this->users->add('anna', Roles::MEMBER));
        $max = $this->users->find($this->users->add('max', Roles::MEMBER));
        $entries = function () use ($app): array {
            $out = [];
            foreach ($app->db->select("SELECT * FROM {change_log} WHERE action = 'event' ORDER BY id ASC") as $r) {
                $fields = [];
                foreach ((array) json_decode((string) $r['changes'], true) as $c) {
                    $fields[(string) $c['f']] = $c['n'] ?? null;
                }
                $out[] = ['actor' => (int) $r['actor_id'], 'subject' => (int) $r['subject_user_id'], 'label' => (string) $r['label'], 'action' => (string) $r['action'], 'fields' => $fields];
            }
            $app->db->execute('DELETE FROM {change_log}');
            return $out;
        };

        // Der Push-Dienst kennt das Gerät nicht mehr (410): System, mit Push-Dienst und Zeitpunkten.
        $a = self::device('a');
        $p->subscribe($anna, $a['endpoint'], $a['keys'], ['points'], null, '');
        $this->assertSame([], $entries(), 'Einschalten ist kein Entfernen');
        $app->pushTriggers()->pointsAdded([['id' => 1, 'user_id' => $anna->id, 'points' => 1, 'reason' => 'x']]);
        $this->assertSame(1, $p->processQueue());
        $this->clock->at = $this->clock->now()->modify('+1 hour');
        $this->pushStatus[$a['endpoint']] = 410;
        $app->pushTriggers()->pointsAdded([['id' => 2, 'user_id' => $anna->id, 'points' => 1, 'reason' => 'y'], ['id' => 3, 'user_id' => $anna->id, 'points' => 1, 'reason' => 'z']]);
        $p->processQueue();
        $log = $entries();
        $this->assertCount(1, $log, 'ein Eintrag je Gerät, auch bei mehreren abgelehnten Nachrichten');
        $this->assertSame(0, $log[0]['actor']);
        $this->assertSame($anna->id, $log[0]['subject']);
        $this->assertSame('event', $log[0]['action']);
        $this->assertSame('Benachrichtigungen von ' . $anna->name . ' auf einem Gerät entfernt', $log[0]['label']);
        $this->assertStringContainsString('kennt das Gerät nicht mehr (HTTP 410)', (string) $log[0]['fields']['Grund']);
        $this->assertSame('Google (Chrome, Edge oder Android)', $log[0]['fields']['Push-Dienst']);
        $this->assertSame('19.10.2026 10:00', $log[0]['fields']['Eingeschaltet am'], 'Ortszeit der Kompanie');
        $this->assertSame('19.10.2026 10:00', $log[0]['fields']['Zuletzt zugestellt']);
        $this->assertSame($p->types()['points']['label'], $log[0]['fields']['Arten'], 'was an war');

        // Selbst ausgeschaltet und beim Abmelden vom Konto: die Person selbst.
        $b = self::device('b');
        $p->subscribe($anna, $b['endpoint'], $b['keys'], null, null, '');
        $this->assertTrue($p->unsubscribe($anna, $b['endpoint'], null));
        $p->subscribe($anna, $b['endpoint'], $b['keys'], null, null, '');
        $this->assertTrue($p->unsubscribe($anna, $b['endpoint'], null, true));
        $log = $entries();
        $this->assertSame([$anna->id, $anna->id], array_column($log, 'actor'));
        $this->assertSame('Auf dem Gerät ausgeschaltet', $log[0]['fields']['Grund']);
        $this->assertStringStartsWith('Vom Konto abgemeldet; vorgemerkt', (string) $log[1]['fields']['Grund']);
        $this->assertSame('noch nie', $log[0]['fields']['Zuletzt zugestellt']);

        // App ohne Anmeldung geöffnet, anderes Konto auf dem Gerät (beim Start und beim Einschalten).
        $p->subscribe($anna, $b['endpoint'], $b['keys'], null, null, '');
        $this->assertTrue($p->releaseForeign(null, $b['endpoint'], $b['keys']['auth']));
        $p->subscribe($anna, $b['endpoint'], $b['keys'], null, null, '');
        $this->assertTrue($p->releaseForeign($max, $b['endpoint'], $b['keys']['auth']));
        $p->subscribe($anna, $b['endpoint'], $b['keys'], null, null, '');
        $p->subscribe($max, $b['endpoint'], $b['keys'], null, null, '');
        $log = $entries();
        $this->assertSame([$anna->id, $anna->id, $anna->id], array_column($log, 'subject'));
        $this->assertSame([0, 0, $max->id], array_column($log, 'actor'));
        $this->assertStringContainsString('ohne Anmeldung', (string) $log[0]['fields']['Grund']);
        $this->assertSame('Auf dem Gerät hat sich ein anderes Konto angemeldet', $log[1]['fields']['Grund']);
        $this->assertSame('Auf dem Gerät hat sich ein anderes Konto angemeldet', $log[2]['fields']['Grund']);

        // Zu viele Geräte: das älteste fällt weg.
        for ($i = 0; $i <= PushService::MAX_PER_USER; $i++) {
            $d = self::device('many' . $i);
            $p->subscribe($anna, $d['endpoint'], $d['keys'], null, null, '');
        }
        $log = $entries();
        $this->assertCount(1, $log);
        $this->assertStringContainsString('das älteste wurde entfernt', (string) $log[0]['fields']['Grund']);

        // Gäste: keine Person, kein Eintrag.
        $g = self::device('guest');
        $p->subscribe(null, $g['endpoint'], $g['keys'], null, null, '');
        $this->assertTrue($p->unsubscribe(null, $g['endpoint'], $g['keys']['auth']));
        $this->assertSame([], $entries());
    }

    /** Einschalten und Ändern der Benachrichtigungen eines Kontos mit altem und neuem Wert (Gäste nicht). */
    public function testTurningOnAndChangingIsLoggedWithOldAndNewValues(): void
    {
        $app = $this->app();
        $p = $app->push();
        $labels = $p->types();
        $anna = $this->users->find($this->users->add('anna', Roles::MEMBER));
        $entries = function () use ($app): array {
            $out = [];
            foreach ($app->db->select("SELECT * FROM {change_log} WHERE action <> 'event' ORDER BY id ASC") as $r) {
                $fields = [];
                foreach ((array) json_decode((string) $r['changes'], true) as $c) {
                    $fields[(string) $c['f']] = [$c['o'] ?? null, $c['n'] ?? null];
                }
                $out[] = ['actor' => (int) $r['actor_id'], 'subject' => (int) $r['subject_user_id'], 'type' => (string) $r['type'], 'label' => (string) $r['label'], 'action' => (string) $r['action'], 'fields' => $fields];
            }
            $app->db->execute('DELETE FROM {change_log}');
            return $out;
        };
        $a = self::device('a');
        $p->subscribe($anna, $a['endpoint'], $a['keys'], ['penalties', 'points'], false, '');
        $log = $entries();
        $this->assertCount(1, $log);
        $this->assertSame(['actor' => $anna->id, 'subject' => $anna->id, 'type' => 'Benachrichtigungen', 'label' => $anna->name . ', Google (Chrome, Edge oder Android)', 'action' => 'create'], array_diff_key($log[0], ['fields' => 1]));
        $this->assertSame([null, 'an'], $log[0]['fields'][$labels['penalties']['label']], 'neu: jede Art mit an oder aus');
        $this->assertSame([null, 'an'], $log[0]['fields'][$labels['points']['label']]);
        $this->assertSame([null, 'aus'], $log[0]['fields'][$labels['events']['label']]);

        // Arten und Betrag/Grund ändern: alt → neu; dasselbe noch einmal: kein Eintrag.
        $p->update($anna, $a['endpoint'], null, ['points'], true);
        $p->update($anna, $a['endpoint'], null, ['points'], true);
        $p->subscribe($anna, $a['endpoint'], $a['keys'], null, null, '');
        $log = $entries();
        $this->assertCount(1, $log);
        $this->assertSame('update', $log[0]['action']);
        $this->assertSame([$labels['penalties']['label'] => ['an', 'aus'], 'Betrag und Grund zeigen' => ['aus', 'an']], $log[0]['fields'], 'nur was sich geändert hat');

        // Gäste: kein Eintrag.
        $g = self::device('g');
        $p->subscribe(null, $g['endpoint'], $g['keys'], null, null, '');
        $p->update(null, $g['endpoint'], $g['keys']['auth'], ['events'], null);
        $this->assertSame([], $entries());
    }

    public function testGuestLimit(): void
    {
        $p = $this->app()->push();
        for ($i = 0; $i < PushService::GUEST_RATE; $i++) {
            $d = self::device('g' . $i);
            $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '9.9.9.9');
        }
        $d = self::device('zu-viel');
        try {
            $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '9.9.9.9');
            $this->fail('Begrenzung greift nicht');
        } catch (ApiError $e) {
            $this->assertSame(429, $e->status);
        }
        $this->assertSame('too_many_attempts', $e->errorCode);
        $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '8.8.8.8');
        $this->assertSame(PushService::GUEST_RATE + 1, $p->repository()->countGuests(), 'andere Adresse geht');

        // IPv6: ein /64-Netz zählt als ein Anfragender.
        for ($i = 0; $i < PushService::GUEST_RATE; $i++) {
            $d = self::device('v6-' . $i);
            $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '2001:db8:1:2::' . dechex($i + 1));
        }
        // IPv4 in IPv6-Form zählt je IPv4-Adresse, nicht alle zusammen.
        for ($i = 0; $i < PushService::GUEST_RATE; $i++) {
            $d = self::device('v4m-' . $i);
            $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '::ffff:7.7.7.7');
        }
        $d = self::device('v4m-andere');
        $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '::ffff:6.6.6.6');
        $d = self::device('v6-zu-viel');
        try {
            $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '2001:db8:1:2:ffff::1');
            $this->fail('Begrenzung für IPv6 greift nicht');
        } catch (ApiError $e) {
            $this->assertSame(429, $e->status);
        }
    }

    public function testGuestRulesStaleAccountsAndExpiry(): void
    {
        $app = $this->app();
        $p = $app->push();
        $d = self::device('a');
        foreach ([[], ['points']] as $types) {
            try {
                $p->subscribe(null, $d['endpoint'], $d['keys'], $types, null, '1.1.1.1');
                $this->fail('ohne Arten angenommen');
            } catch (ApiError $e) {
                $this->assertSame(400, $e->status, 'Abo ohne (erlaubte) Arten');
            }
        }
        try {
            $p->subscribe(null, 'https://fcm.googleapis.com\\@intern.example.test/x', $d['keys'], null, null, '1.1.1.1');
            $this->fail('Adresse mit Sonderzeichen angenommen');
        } catch (ApiError $e) {
            $this->assertSame(400, $e->status);
        }

        // Konto nicht mehr angemeldet: Das Gerät (mit seinem Geheimnis) gibt das Abo frei, ohne Geheimnis nicht.
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $p->subscribe($m, $d['endpoint'], $d['keys'], null, null, '');
        $this->assertFalse($p->releaseForeign(null, $d['endpoint'], self::device('x')['keys']['auth']));
        $this->assertFalse($p->releaseForeign($m, $d['endpoint'], $d['keys']['auth']), 'noch angemeldet');
        $this->assertTrue($p->releaseForeign(null, $d['endpoint'], $d['keys']['auth']));
        $this->assertNull($p->repository()->byEndpoint($d['endpoint']));

        // Vorgemerkt (Wunsch 21.12.2026): Meldet sich dasselbe Konto auf dem Gerät wieder an, sind die Einstellungen
        // zurück; nur mit dem Geheimnis des Geräts, nur einmal, nicht für ein anderes Konto.
        $other = $this->users->find($this->users->add('o', Roles::MEMBER));
        $p->subscribe($m, $d['endpoint'], $d['keys'], [PushService::TYPE_POINTS], true, '');
        $this->assertTrue($p->releaseForeign(null, $d['endpoint'], $d['keys']['auth']));
        $this->assertFalse($p->restoreParked($m, $d['endpoint'], self::device('x')['keys']['auth']), 'fremdes Geheimnis');
        $this->assertTrue($p->restoreParked($m, $d['endpoint'], $d['keys']['auth']));
        $back = $p->repository()->byEndpoint($d['endpoint']);
        $this->assertSame([$m->id, [PushService::TYPE_POINTS], true], [$back['user_id'] ?? null, $back['types'] ?? null, $back['details'] ?? null]);
        $this->assertFalse($p->restoreParked($m, $d['endpoint'], $d['keys']['auth']), 'nur einmal');
        $p->releaseForeign(null, $d['endpoint'], $d['keys']['auth']);
        $this->assertFalse($p->restoreParked($other, $d['endpoint'], $d['keys']['auth']), 'anderes Konto');
        $this->assertFalse($p->restoreParked($m, $d['endpoint'], $d['keys']['auth']), 'anderes Konto verwirft die Vormerkung');
        // Auf dem Gerät selbst ausgeschaltet: nichts zurückholen.
        $p->subscribe($m, $d['endpoint'], $d['keys'], null, null, '');
        $p->releaseForeign(null, $d['endpoint'], $d['keys']['auth']);
        $p->subscribe($m, $d['endpoint'], $d['keys'], null, null, '');
        $p->unsubscribe($m, $d['endpoint'], null);
        $this->assertFalse($p->restoreParked($m, $d['endpoint'], $d['keys']['auth']), 'selbst ausgeschaltet');
        // Beim Abmelden vom Konto vorgemerkt.
        $p->subscribe($m, $d['endpoint'], $d['keys'], null, null, '');
        $p->unsubscribe($m, $d['endpoint'], null, true);
        $this->assertTrue($p->restoreParked($m, $d['endpoint'], $d['keys']['auth']), 'nach dem Abmelden');
        $p->repository()->delete((int) $p->repository()->byEndpoint($d['endpoint'])['id']);

        // Gast-Abos ohne Änderung und ohne Nachricht seit 180 Tagen verfallen; Konten nicht.
        $p->subscribe(null, $d['endpoint'], $d['keys'], null, null, '1.1.1.1');
        $k = self::device('k');
        $p->subscribe($m, $k['endpoint'], $k['keys'], null, null, '');
        $this->clock->at = $this->clock->now()->modify('+179 days');
        $this->assertSame(0, $p->expireGuests());
        // App auf dem Gerät geöffnet (Status abgefragt): zählt wie eine Änderung.
        $app->api()->handle(new Request('POST', '/push/status', [], ['endpoint' => $d['endpoint'], 'auth' => $d['keys']['auth']]));
        $this->clock->at = $this->clock->now()->modify('+2 days');
        $this->assertSame(0, $p->expireGuests());
        $this->clock->at = $this->clock->now()->modify('+180 days');
        $this->assertSame(1, $p->expireGuests());
        $this->assertNotNull($p->repository()->byEndpoint($k['endpoint']));
    }

    /**
     * Ablauf in der App: Das Gerät fragt ohne Anmeldung nach (Abo vorgemerkt, nichts geht mehr an das Gerät), nach der
     * Anmeldung desselben Kontos fragt es wieder nach und hat seine Benachrichtigungen zurück (Änderungsprotokoll mit System).
     */
    public function testParkedSubscriptionComesBackAfterLogin(): void
    {
        $app = $this->app();
        $p = $app->push();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $d = self::device('d');
        $p->subscribe($m, $d['endpoint'], $d['keys'], [PushService::TYPE_POINTS], null, '');
        $status = static fn (string $path) => $app->api()->handle(new Request('POST', $path, [], ['endpoint' => $d['endpoint'], 'auth' => $d['keys']['auth']]));

        $this->users->current = null;
        $this->assertNull($status('/push/status')->data['subscription'], 'ohne Anmeldung kein Abo');
        $this->assertNull($p->repository()->byEndpoint($d['endpoint']));
        $this->assertSame(0, $p->notifyUser($m->id, PushService::TYPE_POINTS, PushService::message('t', 'b', '')), 'vorgemerkt: nichts an das Gerät');

        $this->users->current = $m->id;
        $this->assertSame([PushService::TYPE_POINTS], $status('/me/push/status')->data['subscription']['types'] ?? null, 'nach der Anmeldung zurück');
        $last = $app->db->selectOne('SELECT action, actor_id FROM {change_log} ORDER BY id DESC LIMIT 1');
        $this->assertSame(['create', 0], [(string) ($last['action'] ?? ''), (int) ($last['actor_id'] ?? -1)], 'vom System zurückgeholt');
    }

    public function testNewsOnlyGenuinelyNewPosts(): void
    {
        $test = $this;
        $news = new class ($test) implements NewsSource {
            public function __construct(private readonly PushServiceTest $test)
            {
            }

            public function available(): bool
            {
                return true;
            }

            public function page(int $page, int $perPage): array
            {
                $items = array_map(static fn (array $i): array => ['id' => $i[0], 'title' => $i[0], 'date' => gmdate('c', (int) strtotime($i[1]))], $this->test->feed());
                return ['items' => array_slice($items, 0, $perPage), 'totalPages' => 1];
            }

            public function item(string $id): ?array
            {
                return null;
            }
        };
        $app = TestApp::create(TestApp::connection(), $this->users, [], $this->http, null, $this->settings, $this->clock, null, [], $this->scheduler, $news);
        $g = self::device('g');
        $app->push()->subscribe(null, $g['endpoint'], $g['keys'], ['news'], null, '1.1.1.1');
        $t = $app->pushTriggers();
        $check = static fn (): int => $t->checkNews();
        $this->feed = [['B', 'Mon, 02 Mar 2026 10:00:00 +0100'], ['A', 'Sun, 01 Mar 2026 10:00:00 +0100'], ['Alt', 'Sun, 01 Feb 2026 10:00:00 +0100']];
        $this->assertSame(0, $check(), 'erster Lauf: nur merken');
        array_unshift($this->feed, ['C', 'Thu, 05 Mar 2026 10:00:00 +0100']);
        $this->assertSame(1, $check());
        $this->assertSame(0, $check(), 'nicht doppelt');
        // C gelöscht, ein älterer Beitrag rückt nach: nicht neu.
        array_shift($this->feed);
        $this->feed[] = ['Uralt', 'Thu, 01 Jan 2026 10:00:00 +0100'];
        $this->assertSame(0, $check());
        // Viele auf einmal: eine Zusammenfassung.
        foreach (['D', 'E', 'F', 'G'] as $n => $title) {
            array_unshift($this->feed, [$title, sprintf('Sun, %02d Mar 2026 10:00:00 +0100', 10 + $n)]);
        }
        $this->assertSame(1, $check());
        $app->push()->repository()->dequeue(array_column($app->push()->repository()->claim('9999-12-31 00:00:00', '9999-12-31 00:00:00', 100), 'id'));
    }

    public function testMembersWithUnconfiguredCalendarGetPublicEvents(): void
    {
        $this->settings = new MemorySettings([]);
        $app = $this->app();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $this->assertFalse($app->push()->usesCalendar($m), 'Kalender an, aber ohne Adresse');
    }

    public function testQueueSendsEncryptedSignedMessagesAndCleansUp(): void
    {
        $app = $this->app();
        $p = $app->push();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $a = self::device('a');
        $b = self::device('b');
        $p->subscribe($m, $a['endpoint'], $a['keys'], null, true, '');
        $p->subscribe($m, $b['endpoint'], $b['keys'], ['points'], false, '');

        $app->pushTriggers()->penaltiesAdded([['id' => 7, 'user_id' => $m->id, 'amount_cents' => 250, 'reason' => 'Zu spät']]);
        $this->assertSame(1, $p->repository()->counts()['queued'], 'nur das Gerät mit dem Typ');
        $this->assertContains(PushService::TASK_SEND, $this->scheduler->soon, 'Versand vorgezogen');
        $this->assertSame(1, $p->processQueue());
        $sent = $this->pushes();
        $this->assertCount(1, $sent);
        $this->assertSame('aes128gcm', $sent[0]['headers']['Content-Encoding']);
        $this->assertSame('86400', $sent[0]['headers']['TTL']);
        $this->assertSame('high', $sent[0]['headers']['Urgency'], 'jede Nachricht zeigt eine Benachrichtigung: hohe Priorität');
        $this->assertMatchesRegularExpression('/^vapid t=[^.]+\.[^.]+\.[^,]+, k=[A-Za-z0-9_-]{87}$/', $sent[0]['headers']['Authorization']);
        $msg = self::decrypt((string) $sent[0]['body'], $a);
        $this->assertSame('meins/strafen/7', $msg['route'], 'führt zum Eintrag (Issue #190)');
        $this->assertSame('https://example.org/app/#/meins/strafen/7', $msg['url'], 'für Service Worker einer früheren App');
        $this->assertSame('2,50 € – Zu spät', $msg['body'], 'Details eingeschaltet');
        $this->assertSame(0, $p->repository()->counts()['queued']);

        // 410: Abo weg; 503: später erneut, nach drei Versuchen verworfen.
        $this->pushStatus[$a['endpoint']] = 410;
        $this->pushStatus[$b['endpoint']] = 503;
        $app->pushTriggers()->pointsAdded([['id' => 9, 'user_id' => $m->id, 'points' => 2.5, 'reason' => 'Sommerfest']]);
        $p->processQueue();
        $this->assertNull($p->repository()->byEndpoint($a['endpoint']));
        $this->assertSame(1, $p->repository()->counts()['queued']);
        for ($i = 0; $i < 3; $i++) {
            $this->clock->at = $this->clock->now()->modify('+20 minutes');
            $p->processQueue();
        }
        $this->assertSame(0, $p->repository()->counts()['queued'], 'nach drei Versuchen verworfen');
        $this->assertNotNull($p->repository()->byEndpoint($b['endpoint']), '5xx löscht das Abo nicht');
    }

    public function testLogShowsLastSendPerTypeAndWhatThePushServiceDid(): void
    {
        $app = $this->app();
        $p = $app->push();
        $empty = ['types' => [], 'accepted' => null, 'rejected' => null];
        $this->assertSame($empty, $p->logStatus(), 'noch nichts verschickt');
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $a = self::device('a');
        $b = self::device('b');
        $p->subscribe($m, $a['endpoint'], $a['keys'], ['penalties', 'points'], null, '');
        $p->subscribe($m, $b['endpoint'], $b['keys'], ['points'], null, '');

        // Je Art der letzte Versand mit der Zahl der Geräte; ohne Gerät mit der Art: 0.
        $app->pushTriggers()->penaltiesAdded([['id' => 1, 'user_id' => $m->id, 'amount_cents' => 100, 'reason' => 'x']]);
        $this->clock->at = $this->clock->now()->modify('+5 minutes');
        $app->pushTriggers()->pointsAdded([['id' => 2, 'user_id' => $m->id, 'points' => 1, 'reason' => 'y']]);
        $this->assertSame(3, $p->processQueue());
        $log = $p->logStatus();
        $labels = $p->types();
        $this->assertSame([
            ['type' => 'points', 'label' => $labels['points']['label'], 'at' => '2026-10-19T10:05:00+02:00', 'devices' => 2],
            ['type' => 'penalties', 'label' => $labels['penalties']['label'], 'at' => '2026-10-19T10:00:00+02:00', 'devices' => 1],
        ], $log['types'], 'neueste zuerst, Zeit in der Zeitzone der Kompanie');
        $this->assertSame(['at' => '2026-10-19T10:05:00+02:00', 'count' => 3], $log['accepted']);
        $this->assertNull($log['rejected']);
        $this->assertSame($log, $p->adminStatus()['log']);

        // Abgelehnt: endgültig (400) und abgemeldet (410), mit dem letzten Grund; angenommen bleibt beim letzten Mal.
        $this->clock->at = $this->clock->now()->modify('+1 hour');
        $this->pushStatus[$a['endpoint']] = 400;
        $this->pushStatus[$b['endpoint']] = 410;
        $app->pushTriggers()->pointsAdded([['id' => 3, 'user_id' => $m->id, 'points' => 1, 'reason' => 'z']]);
        $this->assertSame(0, $p->processQueue());
        $log = $p->logStatus();
        $this->assertSame('2026-10-19T10:05:00+02:00', $log['accepted']['at'] ?? null);
        $this->assertSame(2, $log['rejected']['count'] ?? null);
        $this->assertSame('2026-10-19T11:05:00+02:00', $log['rejected']['at'] ?? null);
        $this->assertContains($log['rejected']['reason'] ?? null, ['HTTP 400', 'Gerät beim Push-Dienst abgemeldet (HTTP 410)']);

        // Später wieder Strafen: Strafen rücken wieder nach oben.
        $this->clock->at = $this->clock->now()->modify('+1 minute');
        $app->pushTriggers()->penaltiesAdded([['id' => 4, 'user_id' => $m->id, 'amount_cents' => 100, 'reason' => 'x']]);
        $this->assertSame(['penalties', 'points'], array_column($p->logStatus()['types'], 'type'));

        // Ausgeschalteter Bereich: seine Art erscheint nicht mehr.
        $app->features()->update(['penalties' => false]);
        $this->assertSame(['points'], array_column($p->logStatus()['types'], 'type'));
    }

    public function testLogCountsDevicesOfAllLanguagesAsOneSend(): void
    {
        // Mit Deutsch und Englisch schickt perLanguage je Sprache eine Nachricht. Das Protokoll zeigte früher nur den
        // letzten Teil (Englisch, oft ohne Gerät) und meldete „an kein Gerät“, obwohl die deutschen Geräte sie bekamen.
        $app = $this->app();
        $app->settings->set(LanguageService::SETTING, 'en');
        $this->assertSame(['de', 'en'], $app->languages()->enabled());
        $p = $app->push();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $child = $this->users->add('geburtstag', Roles::MEMBER);
        $a = self::device('a');
        $b = self::device('b');
        $p->subscribe($m, $a['endpoint'], $a['keys'], ['birthdays'], null, '');
        $p->subscribe($m, $b['endpoint'], $b['keys'], ['birthdays'], null, '');

        $this->assertSame(2, $app->pushTriggers()->birthday($child, 'Geburtstagskind', null));
        $log = $p->logStatus()['types'];
        $this->assertSame([['birthdays', 2]], array_map(static fn (array $t): array => [$t['type'], $t['devices']], $log), 'beide deutschen Geräte, nicht 0 aus dem englischen Teil');

        // Der nächste Versand ersetzt den vorigen (zuletzt verschickt), statt dazuzuzählen.
        $this->clock->at = $this->clock->now()->modify('+1 day');
        $this->assertSame(2, $app->pushTriggers()->birthday($child, 'Geburtstagskind', null));
        $this->assertSame(2, $p->logStatus()['types'][0]['devices']);
    }

    public function testClaimedMessagesAreNotSentTwiceAndOldOnesExpire(): void
    {
        $app = $this->app();
        $p = $app->push();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $a = self::device('a');
        $p->subscribe($m, $a['endpoint'], $a['keys'], ['points'], null, '');
        $app->pushTriggers()->pointsAdded([['id' => 1, 'user_id' => $m->id, 'points' => 1, 'reason' => 'x']]);

        // Ein anderer Lauf hat die Nachricht gerade beansprucht: Dieser sendet sie nicht noch einmal.
        $now = gmdate('Y-m-d H:i:s', $this->clock->now()->getTimestamp());
        $this->assertCount(1, $p->repository()->claim($now, gmdate('Y-m-d H:i:s', $this->clock->now()->getTimestamp() + 600), 10));
        $this->assertSame([], $p->repository()->claim($now, $now, 10), 'schon beansprucht');
        $this->assertSame(0, $p->processQueue());
        $this->assertSame([], $this->pushes());
        // Bricht der Lauf ab, ist sie nach der Sperre wieder fällig; die Lebensdauer zählt ab dem Einreihen.
        $this->clock->at = $this->clock->now()->modify('+11 minutes');
        $this->assertSame(1, $p->processQueue());
        $this->assertSame((string) (86400 - 660), $this->pushes()[0]['headers']['TTL']);

        // Zu alt (länger als die Lebensdauer in der Warteschlange): verworfen statt gesendet.
        $app->pushTriggers()->pointsAdded([['id' => 2, 'user_id' => $m->id, 'points' => 1, 'reason' => 'y']]);
        $this->clock->at = $this->clock->now()->modify('+25 hours');
        $this->assertSame(0, $p->processQueue());
        $this->assertCount(1, $this->pushes());
        $this->assertSame(0, $p->repository()->counts()['queued']);

        // FCM mit 403 für alle: eher unser Fehler (z. B. Uhrzeit) – Abos bleiben.
        $this->pushStatus[$a['endpoint']] = 403;
        $app->pushTriggers()->pointsAdded([['id' => 3, 'user_id' => $m->id, 'points' => 1, 'reason' => 'z']]);
        $p->processQueue();
        $this->assertNotNull($p->repository()->byEndpoint($a['endpoint']));
        // Testnachricht mit 403: Hinweis, das Gerät neu anzumelden; das Abo bleibt (könnte auch an uns liegen).
        try {
            $p->sendTest((array) $p->repository()->byEndpoint($a['endpoint']));
            $this->fail('403 ohne Fehler');
        } catch (ApiError $e) {
            $this->assertSame('push_key_mismatch', $e->errorCode);
        }
        $this->assertNotNull($p->repository()->byEndpoint($a['endpoint']));
        // 403 nur für eines, FCM nimmt andere an: Dieses Abo gehört zu einem anderen Schlüssel und wird entfernt.
        $b = self::device('b');
        $p->subscribe($m, $b['endpoint'], $b['keys'], ['points'], null, '');
        $app->pushTriggers()->pointsAdded([['id' => 4, 'user_id' => $m->id, 'points' => 1, 'reason' => 'z']]);
        $p->processQueue();
        $this->assertNull($p->repository()->byEndpoint($a['endpoint']));
        $this->assertNotNull($p->repository()->byEndpoint($b['endpoint']));
    }

    public function testPointsMessageWithoutDetailsSwitch(): void
    {
        $app = $this->app();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $a = self::device('a');
        $app->push()->subscribe($m, $a['endpoint'], $a['keys'], null, false, '');
        $app->pushTriggers()->penaltiesAdded([['id' => 1, 'user_id' => $m->id, 'amount_cents' => 100, 'reason' => 'Geheim']]);
        $app->pushTriggers()->pointsAdded([['id' => 2, 'user_id' => $m->id, 'points' => -1.5, 'reason' => 'Abzug']]);
        $app->push()->processQueue();
        $bodies = array_map(fn (array $c): array => self::decrypt((string) $c['body'], $a), $this->pushes());
        $this->assertSame('Tippen zum Ansehen.', $bodies[0]['body'], 'Betrag und Grund nur mit Details');
        $this->assertSame('−1,5 – Abzug', $bodies[1]['body']);
        $this->assertSame('Punkte abgezogen', $bodies[1]['title']);
        $this->assertSame(['meins/strafen/1', 'meins/punkte/2'], [$bodies[0]['route'], $bodies[1]['route']], 'führt zum Eintrag (Issue #190)');
    }

    public function testPromotionCarriesBadgeImage(): void
    {
        $app = $this->app();
        $admin = $this->users->find($this->users->add('admin', Roles::ADMIN));
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $a = self::device('a');
        $app->push()->subscribe($m, $a['endpoint'], $a['keys'], ['ranks'], true, '');
        $plain = $app->ranks()->create(['title' => 'Gefreiter']);
        $badged = $app->ranks()->create(['title' => 'Unteroffizier']);
        $im = imagecreatetruecolor(300, 300);
        ob_start();
        imagepng($im);
        $app->ranks()->uploadBadge($badged['id'], ['name' => 'uffz.png', 'data' => base64_encode((string) ob_get_clean())]);
        $app->ranks()->change($admin, $m->id, $plain['id'], '');
        $app->ranks()->change($admin, $m->id, $badged['id'], '');
        $app->push()->processQueue();
        $bodies = array_map(fn (array $c): array => self::decrypt((string) $c['body'], $a), $this->pushes());
        $this->assertCount(2, $bodies);
        $this->assertArrayNotHasKey('image', $bodies[0], 'ohne Abzeichen wie bisher');
        $version = $app->ranks()->repository()->find($badged['id'])['badge_version'] ?? '';
        $this->assertSame('https://example.org/app/abzeichen/' . $badged['id'] . '?v=' . $version . '&s=256', $bodies[1]['image'] ?? null, 'Abzeichen als PNG (256 Pixel), vollständige Adresse');
        $this->assertSame('Beförderung', $bodies[1]['title']);
    }

    private function ics(string ...$events): void
    {
        $this->ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . implode('', $events) . "END:VCALENDAR\r\n";
    }

    private static function vevent(string $uid, string $start, string $summary, string $location = ''): string
    {
        return "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTART;TZID=Europe/Berlin:{$start}T190000\r\nDTEND;TZID=Europe/Berlin:{$start}T210000\r\nSUMMARY:$summary\r\nLOCATION:$location\r\nEND:VEVENT\r\n";
    }

    public function testCalendarChangesFirstRunSilentThenNewAndChanged(): void
    {
        $app = $this->app();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $d = self::device('m');
        $g = self::device('g');
        $app->push()->subscribe($m, $d['endpoint'], $d['keys'], ['events'], null, '');
        $app->push()->subscribe(null, $g['endpoint'], $g['keys'], ['events'], null, '1.1.1.1');

        $this->ics(self::vevent('a', '20261101', 'Probe', 'Halle'));
        $this->assertSame(0, $app->pushTriggers()->checkCalendar(), 'erster Lauf: nur merken');
        $app->calendar()->clearCache();
        $this->ics(self::vevent('a', '20261101', 'Probe umbenannt', 'Halle'), self::vevent('b', '20261102', 'Fest'));
        $this->assertSame(1, $app->pushTriggers()->checkCalendar(), 'neuer Termin, Titeländerung zählt nicht; nur an Mitglieder mit Kalender');
        $app->calendar()->clearCache();
        $this->ics(self::vevent('a', '20261101', 'Probe umbenannt', 'Sporthalle'), self::vevent('b', '20261102', 'Fest'));
        $this->assertSame(1, $app->pushTriggers()->checkCalendar(), 'Ort geändert');
        $app->push()->processQueue();
        $msgs = array_map(fn (array $c): array => self::decrypt((string) $c['body'], $d), $this->pushes());
        $this->assertSame(['Termine: neu', 'Termine: geändert'], array_column($msgs, 'title'));
        $this->assertSame('Probe umbenannt – Ort: Halle → Sporthalle', $msgs[1]['body'], 'nur die Änderung, nicht der ganze Termin');
        // Issue #190: Ziel ist der Termin mit der Kennung aus dem Kalender.
        $ids = array_column($app->calendar()->events(), 'id', 'title');
        $this->assertSame(['termine/termin/' . $ids['Fest'], 'termine/termin/' . $ids['Probe umbenannt']], array_column($msgs, 'route'));
    }

    public function testWatchFetchesCalendarAndSendsInTheSameRun(): void
    {
        $this->settings->set('calendar_cache_minutes', 60);
        $app = $this->app();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $d = self::device('m');
        $app->push()->subscribe($m, $d['endpoint'], $d['keys'], ['events'], null, '');

        $this->ics(self::vevent('a', '20261101', 'Probe', 'Halle'));
        $app->runTask(PushService::TASK_WATCH);
        $this->assertSame([], $this->pushes(), 'erster Lauf: nur merken');

        // Kopie noch frisch (60 Minuten), Termin inzwischen verlegt: Der Abgleich ruft trotzdem ab und verschickt gleich.
        $this->clock->at = $this->clock->now()->modify('+15 minutes');
        $this->ics(self::vevent('a', '20261101', 'Probe', 'Sporthalle'));
        $app->runTask(PushService::TASK_WATCH);
        $pushes = $this->pushes();
        $this->assertCount(1, $pushes, 'im selben Lauf verschickt, nicht erst mit push_send');
        $this->assertSame('Probe – Ort: Halle → Sporthalle', self::decrypt((string) $pushes[0]['body'], $d)['body']);
    }

    public function testPublicEventsGoToGuestsAndAccountsWithoutCalendar(): void
    {
        $app = $this->app();
        $m = $this->users->find($this->users->add('m', Roles::MEMBER));
        $d = self::device('m');
        $g = self::device('g');
        $app->push()->subscribe($m, $d['endpoint'], $d['keys'], ['events'], null, '');
        $app->push()->subscribe(null, $g['endpoint'], $g['keys'], ['events'], null, '1.1.1.1');
        $admin = $this->users->add('admin', Roles::ADMIN);
        $this->users->current = $admin;
        $res = $app->api()->handle(new Request('POST', '/events', [], ['title' => 'Sommerfest', 'start_date' => '2026-11-07', 'location' => 'Festplatz']));
        $this->assertSame(201, $res->status);
        $this->assertSame(1, $app->push()->repository()->counts()['queued'], 'nur der Gast (das Mitglied hat den Kalender)');
        $id = $res->data['id'];
        $app->api()->handle(new Request('PATCH', "/events/$id", [], ['title' => 'Sommerfest 2026'], ['id' => (string) $id]));
        $this->assertSame(1, $app->push()->repository()->counts()['queued'], 'nur der Titel geändert: nichts');
        $app->api()->handle(new Request('PATCH', "/events/$id", [], ['start_date' => '2026-11-08'], ['id' => (string) $id]));
        $this->assertSame(2, $app->push()->repository()->counts()['queued'], 'Datum geändert');
        $app->push()->processQueue();
        $msg = self::decrypt((string) $this->pushes()[0]['body'], $g);
        $this->assertSame('Termine: neu', $msg['title']);
        $this->assertSame('Sommerfest – Sa 07.11.2026 – Festplatz', $msg['body']);
        $this->assertSame('termine/termin/p' . $id, $msg['route'], 'öffentlicher Termin mit „p“ wie in der Liste (Issue #190)');
    }

    public function testChangedEventShowsOnlyTheChange(): void
    {
        $app = $this->app();
        $g = self::device('g');
        $app->push()->subscribe(null, $g['endpoint'], $g['keys'], ['events'], null, '1.1.1.1');
        $this->users->current = $this->users->add('admin', Roles::ADMIN);
        $id = $app->api()->handle(new Request('POST', '/events', [], ['title' => 'Probe', 'start_date' => '2026-11-07', 'start_time' => '19:00', 'end_time' => '21:00', 'location' => 'Halle']))->data['id'];
        $patch = fn (array $body) => $app->api()->handle(new Request('PATCH', "/events/$id", [], $body, ['id' => (string) $id]));
        $patch(['start_time' => '20:00', 'end_time' => '22:00']);
        $patch(['end_time' => '23:00']);
        $patch(['start_date' => '2026-11-08', 'location' => '']);
        $patch(['location' => 'Sporthalle']);
        $patch(['start_time' => '', 'end_time' => '']);
        $app->push()->processQueue();
        $bodies = array_map(fn (array $c): string => self::decrypt((string) $c['body'], $g)['body'], array_slice($this->pushes(), 1));
        $this->assertSame([
            'Probe – Uhrzeit: 19:00 Uhr → 20:00 Uhr',
            'Probe – Ende: 22:00 Uhr → 23:00 Uhr',
            'Probe – Datum: Sa 07.11.2026, 20:00 Uhr → So 08.11.2026, 20:00 Uhr · Ort: entfällt (vorher Halle)',
            'Probe – Ort: Sporthalle',
            'Probe – Datum: So 08.11.2026, 20:00 Uhr → So 08.11.2026',
        ], $bodies);
    }

    public function testReminderOncePerDayFromTheConfiguredHour(): void
    {
        $app = $this->app();
        $g = self::device('g');
        $app->push()->subscribe(null, $g['endpoint'], $g['keys'], ['reminder'], null, '1.1.1.1');
        $admin = $this->users->add('admin', Roles::ADMIN);
        $this->users->current = $admin;
        $id = $app->api()->handle(new Request('POST', '/events', [], ['title' => 'Vereinsabend', 'start_date' => '2026-10-20', 'start_time' => '19:00']))->data['id'];
        $app->push()->repository()->dequeue(array_column($app->push()->repository()->claim('9999-12-31 00:00:00', '9999-12-31 00:00:00', 100), 'id'));
        $tz = new \DateTimeZone('Europe/Berlin');
        $t = $app->pushTriggers();
        $this->assertSame(0, $t->sendReminders(new \DateTimeImmutable('2026-10-19 17:59', $tz)), 'vor 18 Uhr nichts');
        $this->assertSame(1, $t->sendReminders(new \DateTimeImmutable('2026-10-19 18:05', $tz)));
        $this->assertSame(0, $t->sendReminders(new \DateTimeImmutable('2026-10-19 19:30', $tz)), 'nur einmal am Tag');
        $app->push()->setReminderHour(20);
        $this->assertSame(0, $t->sendReminders(new \DateTimeImmutable('2026-10-20 19:30', $tz)));
        $app->push()->processQueue();
        $msg = self::decrypt((string) $this->pushes()[0]['body'], $g);
        $this->assertSame('Morgen: Vereinsabend', $msg['title']);
        $this->assertSame('Vereinsabend (19:00 Uhr)', $msg['body']);
        $this->assertSame('termine/termin/p' . $id, $msg['route'], 'ein Termin: dorthin (Issue #190)');
    }

    /**
     * Zu- und Absagen: Quelle „In der App“, Anna und Ben (Mitglieder) je mit einem Gerät; liefert die Geräte und
     * eine Funktion, die Termine anlegt (Kennung wie im Kalender).
     *
     * @return array{0: App, 1: array<string, array>, 2: \Closure(array): string, 3: array<string, int>}
     */
    private function responsesSetup(): array
    {
        $app = $this->app();
        $admin = $this->users->add('admin', Roles::ADMIN);
        $ids = ['anna' => $this->users->add('anna', Roles::MEMBER), 'ben' => $this->users->add('ben', Roles::MEMBER)];
        $this->users->current = $admin;
        $app->api()->handle(new Request('PATCH', '/admin/settings', [], ['calendar_source' => 'app', 'calendar_responses' => '1']));
        $devices = [];
        foreach ($ids as $name => $id) {
            $devices[$name] = self::device($name);
            $app->push()->subscribe($this->users->find($id), $devices[$name]['endpoint'], $devices[$name]['keys'], ['responses', 'reminder'], null, '');
        }
        $create = function (array $fields) use ($app): string {
            $res = $app->api()->handle(new Request('POST', '/calendar/entries', [], $fields));
            $this->assertSame(201, $res->status, (string) json_encode($res->data));
            return 'i' . $res->data['id'];
        };
        return [$app, $devices, $create, $ids];
    }

    /** @return array<string, list<array<string, mixed>>> Gerät => entschlüsselte Nachrichten */
    private function messagesTo(App $app, array $devices): array
    {
        $app->push()->processQueue();
        $out = [];
        foreach ($this->pushes() as $c) {
            foreach ($devices as $name => $d) {
                if ($c['url'] === $d['endpoint']) {
                    $out[$name][] = self::decrypt((string) $c['body'], $d);
                }
            }
        }
        return $out;
    }

    private function respondAs(App $app, int $userId, string $eventId, string $status): void
    {
        $before = $this->users->current;
        $this->users->current = $userId;
        $res = $app->api()->handle(new Request('PUT', "/calendar/$eventId/response", [], ['status' => $status]));
        $this->assertSame(200, $res->status, (string) json_encode($res->data));
        $this->users->current = $before;
    }

    public function testResponseReminderOnlyToThoseWithoutAnswer(): void
    {
        [$app, $devices, $create, $ids] = $this->responsesSetup();
        // Heute 19.10.: Vorlauf 3 Tage → Termine am 22.10.; mit Anmeldeschluss am 20.10. (morgen) unabhängig vom Beginn
        $work = $create(['title' => 'Arbeitsdienst', 'start_date' => '2026-10-22', 'start_time' => '10:00']);
        $create(['title' => 'Fest', 'start_date' => '2026-10-28', 'respond_until' => '2026-10-20']);
        $create(['title' => 'Später', 'start_date' => '2026-10-25']);
        $create(['title' => 'Schluss vorbei', 'start_date' => '2026-10-22', 'respond_until' => '2026-10-18']);
        $this->respondAs($app, $ids['anna'], $work, 'yes');
        $app->push()->repository()->dequeue(array_column($app->push()->repository()->claim('9999-12-31 00:00:00', '9999-12-31 00:00:00', 100), 'id'));

        $tz = new \DateTimeZone('Europe/Berlin');
        $t = $app->pushTriggers();
        $this->assertSame(0, $t->sendResponseReminders(new \DateTimeImmutable('2026-10-19 17:59', $tz)), 'vor der Uhrzeit nichts');
        $this->assertSame(2, $t->sendResponseReminders(new \DateTimeImmutable('2026-10-19 18:05', $tz)));
        $this->assertSame(0, $t->sendResponseReminders(new \DateTimeImmutable('2026-10-19 19:00', $tz)), 'nur einmal am Tag');
        $msgs = $this->messagesTo($app, $devices);
        $this->assertSame('Zu- oder absagen: Fest', $msgs['anna'][0]['title']);
        $this->assertSame('Mi 28.10.2026 – Anmeldeschluss morgen. Du hast noch nicht zu- oder abgesagt.', $msgs['anna'][0]['body']);
        $this->assertStringStartsWith('termine/termin/i', $msgs['anna'][0]['route']);
        $this->assertSame(['Zu- oder absagen: 2 Termine', 'Arbeitsdienst · Fest. Du hast noch nicht zu- oder abgesagt.', 'termine'], [$msgs['ben'][0]['title'], $msgs['ben'][0]['body'], $msgs['ben'][0]['route']]);

        // Ausgeschaltet: keine Erinnerung; Vorlauf einstellbar
        $res = $app->api()->handle(new Request('PATCH', '/admin/settings', [], ['calendar_response_reminder' => '0']));
        $this->assertFalse($res->data['calendar']['response_reminder']);
        $this->assertSame(0, $t->sendResponseReminders(new \DateTimeImmutable('2026-10-21 18:05', $tz)));
        $res = $app->api()->handle(new Request('PATCH', '/admin/settings', [], ['calendar_response_reminder' => '1', 'calendar_response_reminder_days' => 4]));
        $this->assertSame([true, 4], [$res->data['calendar']['response_reminder'], $res->data['calendar']['response_reminder_days']]);
        $this->assertSame(400, $app->api()->handle(new Request('PATCH', '/admin/settings', [], ['calendar_response_reminder_days' => 31]))->status);
        $this->assertSame(2, $t->sendResponseReminders(new \DateTimeImmutable('2026-10-21 18:05', $tz)), 'Später (25.10.) an beide');
    }

    public function testDayBeforeReminderSkipsDeclinedEvents(): void
    {
        [$app, $devices, $create, $ids] = $this->responsesSetup();
        $probe = $create(['title' => 'Probe', 'start_date' => '2026-10-20', 'start_time' => '19:00']);
        $fest = $create(['title' => 'Fest', 'start_date' => '2026-10-20', 'start_time' => '20:00']);
        $this->respondAs($app, $ids['anna'], $probe, 'no');
        $this->respondAs($app, $ids['ben'], $probe, 'no');
        $this->respondAs($app, $ids['ben'], $fest, 'no');
        $app->push()->repository()->dequeue(array_column($app->push()->repository()->claim('9999-12-31 00:00:00', '9999-12-31 00:00:00', 100), 'id'));
        $this->assertSame(1, $app->pushTriggers()->sendReminders(new \DateTimeImmutable('2026-10-19 18:05', new \DateTimeZone('Europe/Berlin'))));
        $msgs = $this->messagesTo($app, $devices);
        $this->assertSame('Morgen: Fest', $msgs['anna'][0]['title'], 'ohne die abgesagte Probe');
        $this->assertArrayNotHasKey('ben', $msgs, 'alles abgesagt: keine Erinnerung');
    }

    public function testReminderForSeveralEventsOpensTheList(): void
    {
        $app = $this->app();
        $g = self::device('g');
        $app->push()->subscribe(null, $g['endpoint'], $g['keys'], ['reminder'], null, '1.1.1.1');
        $this->users->current = $this->users->add('admin', Roles::ADMIN);
        foreach (['Probe', 'Vereinsabend'] as $title) {
            $app->api()->handle(new Request('POST', '/events', [], ['title' => $title, 'start_date' => '2026-10-20', 'start_time' => '19:00']));
        }
        $app->push()->repository()->dequeue(array_column($app->push()->repository()->claim('9999-12-31 00:00:00', '9999-12-31 00:00:00', 100), 'id'));
        $this->assertSame(1, $app->pushTriggers()->sendReminders(new \DateTimeImmutable('2026-10-19 18:05', new \DateTimeZone('Europe/Berlin'))));
        $app->push()->processQueue();
        $msg = self::decrypt((string) $this->pushes()[0]['body'], $g);
        $this->assertSame(['Morgen: 2 Termine', 'termine'], [$msg['title'], $msg['route']]);
    }

    /** Issue #18: ein VAPID-Token je Push-Dienst und Lauf, alle Personen einer Buchung gemeinsam eingereiht. */
    public function testOneVapidTokenPerServiceAndBatchedQueue(): void
    {
        $app = $this->app();
        $p = $app->push();
        $rows = [];
        foreach (['a', 'b', 'c'] as $i => $name) {
            $m = $this->users->find($this->users->add($name, Roles::MEMBER));
            $device = self::device($name);
            $p->subscribe($m, $device['endpoint'], $device['keys'], ['points'], null, '');
            $rows[] = ['id' => $i + 1, 'user_id' => $m->id, 'points' => 2, 'reason' => 'Fest'];
        }
        $moz = self::device('m');
        $p->subscribe($this->users->find($rows[0]['user_id']), 'https://updates.push.services.mozilla.com/wpush/v2/m', $moz['keys'], ['points'], null, '');
        $app->pushTriggers()->pointsAdded($rows);
        $this->assertSame(4, $p->repository()->counts()['queued'], 'je Gerät ein Eintrag');
        $this->assertSame(4, $p->processQueue());
        $tokens = [];
        foreach ($this->http->calls as $call) {
            $tokens[(string) parse_url($call['url'], PHP_URL_HOST)][] = $call['headers']['Authorization'] ?? '';
        }
        $this->assertCount(3, $tokens['fcm.googleapis.com']);
        $this->assertCount(1, array_unique($tokens['fcm.googleapis.com']), 'ein Token für alle Nachrichten an denselben Dienst');
        $this->assertNotSame($tokens['fcm.googleapis.com'][0], $tokens['updates.push.services.mozilla.com'][0], 'eigenes Token je Dienst (Audience)');
        $this->assertSame(4, (int) $app->db->scalar('SELECT COUNT(*) FROM {push_subscriptions} WHERE last_sent_at IS NOT NULL'), 'Zustellung bei allen vermerkt');
    }
}
