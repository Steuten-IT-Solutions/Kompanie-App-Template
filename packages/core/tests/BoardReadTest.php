<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\BoardService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Push\WebPushCrypto;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\UserData;
use KompanieApp\Core\Tests\Support\FakeHttpClient;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\NullScheduler;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Lesebestätigung am Brett (Issue #576): gelesen melden, Zahl und Namen nur für Verfasser und post_board, ältere
 * Nachrichten ohne Lesedaten, Erinnerung nach Stunden oder Tagen, Löschen mit Nachricht und Konto.
 */
final class BoardReadTest extends TestCase
{
    private FakeUsers $users;
    private FixedClock $clock;
    private FakeHttpClient $http;
    private App $app;
    private int $admin;
    private int $m;
    private int $cand;
    private int $guest;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-10-20 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->http = new FakeHttpClient(static fn (): array => ['status' => 201, 'body' => '']);
        $off = array_fill_keys(['events', 'calendar', 'news', 'gallery', 'points', 'penalties', 'ranks', 'titles', 'attendance', 'documents'], false);
        $this->app = TestApp::create(TestApp::connection(), $this->users, [], $this->http, null, null, $this->clock, ['board' => true] + $off, [], new NullScheduler());
        $this->app->scheduleTasks();
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->m = $this->users->add('mitglied', Roles::MEMBER);
        $this->cand = $this->users->add('anwaerter', TestApp::candidateRole($this->app));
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

    /** @return array<string, mixed> */
    private function post(string $title, array $extra = []): array
    {
        return $this->ok('POST', '/board', ['title' => $title, 'text' => '<p>Text</p>', 'push' => false, 'mail' => false] + $extra);
    }

    /** @return array<string, mixed> die Nachricht $id in der Liste, wie $as sie sieht */
    private function item(int $id, ?int $as): array
    {
        foreach ($this->ok('GET', '/board', [], $as)['items'] as $item) {
            if ($item['kind'] === 'message' && $item['id'] === $id) {
                return $item;
            }
        }
        $this->fail("Nachricht $id fehlt");
    }

    private function move(string $modifier): void
    {
        $this->clock->at = $this->clock->now()->modify($modifier);
    }

    public function testReadsCountedAndShownOnlyToAuthorAndPosters(): void
    {
        $id = $this->post('Kein Training')['id'];
        $this->assertSame(['read' => 0, 'total' => 2], $this->item($id, $this->admin)['reads'], 'Mitglied und Anwärter, ohne Verfasser und Gast');
        $this->assertFalse($this->item($id, $this->m)['read']);
        $this->assertArrayNotHasKey('reads', $this->item($id, $this->m), 'Zahl nur für Verfasser und post_board');
        $this->assertArrayNotHasKey('read', $this->item($id, $this->admin), 'der Verfasser zählt nicht');

        $this->assertSame(['marked' => 1], $this->ok('POST', '/board/read', ['ids' => [$id, 999]], $this->m));
        $this->move('+1 hour');
        $this->assertSame(['marked' => 0], $this->ok('POST', '/board/read', ['ids' => [$id]], $this->m), 'nur das erste Mal zählt');
        $this->assertSame(['marked' => 0], $this->ok('POST', '/board/read', ['ids' => [$id]], $this->guest), 'Gäste zählen nicht');
        $this->assertSame(401, $this->call('POST', '/board/read', ['ids' => [$id]], null)->status);
        $this->assertSame(400, $this->call('POST', '/board/read', ['ids' => 'x'], $this->m)->status);
        $this->assertTrue($this->item($id, $this->m)['read']);
        $this->assertSame(['read' => 1, 'total' => 2], $this->item($id, $this->admin)['reads']);

        $readers = $this->ok('GET', '/board/' . $id . '/reads');
        $this->assertSame([['name' => 'Mitglied', 'at' => '2026-10-20T10:00:00+00:00']], $readers['read']);
        $this->assertSame([['name' => 'Anwaerter']], $readers['unread']);
        $this->assertSame(404, $this->call('GET', '/board/' . $id . '/reads', [], $this->m)->status, 'nur Verfasser und post_board');

        // Nachricht an eine Person: nur sie zählt
        $only = $this->post('Nur für dich', ['audience' => 'person', 'audience_ids' => [$this->cand]])['id'];
        $this->assertSame(['read' => 0, 'total' => 1], $this->item($only, $this->admin)['reads']);
        $this->assertSame(['marked' => 0], $this->ok('POST', '/board/read', ['ids' => [$only]], $this->m), 'nicht lesbar');

        // Ältere Nachrichten (vor dem Update) haben keine Lesedaten
        $this->app->db->execute('UPDATE {board_messages} SET reads_tracked = 0 WHERE id = ?', [$only]);
        $this->assertArrayNotHasKey('reads', $this->item($only, $this->admin));
        $this->assertArrayNotHasKey('read', $this->item($only, $this->cand));
        $this->assertSame(['marked' => 0], $this->ok('POST', '/board/read', ['ids' => [$only]], $this->cand));
        $this->assertSame(404, $this->call('GET', '/board/' . $only . '/reads')->status);
    }

    public function testDeletedWithMessageAndAccount(): void
    {
        $id = $this->post('Hinweis')['id'];
        $this->ok('POST', '/board/read', ['ids' => [$id]], $this->m);
        $this->ok('POST', '/board/read', ['ids' => [$id]], $this->cand);
        $this->assertContains('board_reads', Backup::CORE_TABLES);
        $this->assertArrayHasKey('board_reads', UserData::tables());
        $this->assertCount(1, $this->ok('GET', '/me/data', [], $this->m)['data']['board_reads']);

        $this->app->userDeleted($this->m);
        $this->assertSame(1, (int) $this->app->db->scalar('SELECT COUNT(*) FROM {board_reads}'));

        $this->ok('DELETE', '/board/' . $id);
        $this->move('+' . (BoardService::HISTORY_KEEP_DAYS + 1) . ' days');
        $this->app->board()->cleanup();
        $this->assertSame(0, (int) $this->app->db->scalar('SELECT COUNT(*) FROM {board_reads}'));
    }

    public function testReminder(): void
    {
        // Erlaubt: 1–23 Stunden oder ganze Tage bis 30, vor dem Enddatum (Standard: 24 Stunden)
        foreach ([25, 31 * 24, -1, '2', 24] as $bad) {
            $this->assertSame(400, $this->call('POST', '/board', ['title' => 'T', 'text' => 'x', 'push' => false, 'reminder_hours' => $bad])->status, (string) json_encode($bad));
        }
        $this->assertNull($this->post('Ohne', ['reminder_hours' => null])['reminder']);
        $long = $this->post('Lang', ['reminder_hours' => 48, 'expires_at' => '2026-10-25T12:00:00+01:00']);
        $this->assertSame(['hours' => 48, 'at' => '2026-10-22T10:00:00+00:00', 'sent_at' => null], $long['reminder']);
        $this->assertArrayNotHasKey('reminder', $this->item($long['id'], $this->m), 'nur Verfasser und post_board');

        $id = $this->post('Heute Abend', ['reminder_hours' => 2])['id'];
        $this->ok('POST', '/board/read', ['ids' => [$id]], $this->m);
        $this->assertContains(PushService::TYPE_BOARD_REMINDER, $this->app->push()->availableTypes($this->users->find($this->m)));
        $this->assertNotContains(PushService::TYPE_BOARD_REMINDER, $this->app->push()->availableTypes($this->users->find($this->guest)));

        $this->move('+1 hour');
        $this->app->runTask(BoardService::REMIND_TASK);
        $this->assertNull($this->app->board()->repository()->find($id)['reminded_at'], 'noch nicht fällig');
        $this->move('+1 hour');
        $this->assertSame(1, $this->app->board()->sendReminders());
        $this->assertSame(0, $this->app->board()->sendReminders(), 'nur einmal');
        $reminded = array_values(array_filter($this->ok('GET', '/board/' . $id . '/history')['revisions'], static fn (array $r): bool => $r['action'] === 'reminded'));
        $this->assertSame(['recipients' => 1], $reminded[0]['after'], 'nur der Anwärter hat noch nicht gelesen');
        $this->assertSame('2026-10-20T12:00:00+00:00', $this->item($id, $this->admin)['reminder']['sent_at']);
        $this->assertSame(400, $this->call('PATCH', '/board/' . $id, ['reminder_hours' => 3])->status, 'nach dem Versand nicht mehr änderbar');

        // Ändern: ab dem Schreiben gerechnet, nicht in der Vergangenheit; früheres Enddatum lässt sie wegfallen
        $this->assertSame(400, $this->call('PATCH', '/board/' . $long['id'], ['reminder_hours' => 1])->status, 'schon vorbei');
        $this->assertSame(72, $this->ok('PATCH', '/board/' . $long['id'], ['reminder_hours' => 72])['reminder']['hours']);
        $changed = $this->ok('PATCH', '/board/' . $long['id'], ['expires_at' => '2026-10-21T12:00:00+02:00']);
        $this->assertNull($changed['reminder']);
        $actions = array_column($this->ok('GET', '/board/' . $long['id'] . '/history')['revisions'], 'after', 'action');
        $this->assertNull($actions['reminder'], 'Wegfall im Verlauf');
    }

    public function testReminderNotifiesOnlyUnread(): void
    {
        if (!$this->app->push()->supported()) {
            $this->markTestSkipped('ohne Push-Unterstützung');
        }
        foreach ([$this->m => 'mitglied', $this->cand => 'anwaerter', $this->admin => 'admin'] as $user => $device) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $this->assertNotFalse($key);
            $keys = ['p256dh' => WebPushCrypto::b64uEncode(WebPushCrypto::rawPublic($key)), 'auth' => WebPushCrypto::b64uEncode(random_bytes(16))];
            $this->app->push()->subscribe($this->users->find($user), 'https://fcm.googleapis.com/fcm/send/' . $device, $keys, ['board'], null, '1.2.3.4');
        }
        $id = $this->post('Bitte lesen', ['reminder_hours' => 1])['id'];
        $types = array_column($this->app->db->select('SELECT types FROM {push_subscriptions} ORDER BY id'), 'types');
        foreach ($types as $t) {
            $this->assertStringContainsString(PushService::TYPE_BOARD_REMINDER, (string) $t, 'bestehenden Abos angeboten (anfangs an)');
        }
        $this->ok('POST', '/board/read', ['ids' => [$id]], $this->m);
        $this->move('+1 hour');
        $this->app->db->execute('DELETE FROM {push_queue}');
        $this->assertSame(1, $this->app->board()->sendReminders());
        $queue = $this->app->db->select('SELECT s.endpoint FROM {push_queue} q JOIN {push_subscriptions} s ON s.id = q.subscription_id');
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/anwaerter'], array_column($queue, 'endpoint'));
    }
}
