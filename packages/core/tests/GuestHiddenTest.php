<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\MemberPhotoService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\UserData;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** „Für Gäste ausblenden“ je Person: wo die Person für Gäste fehlt, wer sie weiter sieht, wer den Haken setzt. */
final class GuestHiddenTest extends TestCase
{
    private const LABEL = 'Nicht öffentlich';

    private FakeUsers $users;
    private App $app;
    private FixedClock $clock;
    private int $admin;
    private int $anna;
    private int $bert;
    private int $candidate;
    private int $guest;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $dir = sys_get_temp_dir() . '/kompanie-guesthidden-' . bin2hex(random_bytes(4));
        $features = ['pages' => true, 'offices' => true, 'directory' => true, 'companies' => true, 'birthdays' => true, 'board' => true, 'polls' => true];
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-10-20 12:00:00'));
        $this->app = TestApp::create(TestApp::connection(), $this->users, [], null, $dir, null, $this->clock, $features);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->anna = $this->users->add('anna', Roles::MEMBER);
        $this->bert = $this->users->add('bert', Roles::MEMBER);
        $this->candidate = $this->users->add('anwaerter', TestApp::candidateRole($this->app));
        $this->guest = $this->users->add('gast', Roles::GUEST);
        $this->users->current = $this->admin;
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, string $path, array $body = [], ?int $as = -1): Response
    {
        $this->users->current = $as === -1 ? $this->admin : $as;
        $res = $this->app->api()->handle(new Request($method, $path, [], $body));
        $this->users->current = $this->admin;
        return $res;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<array-key, mixed>
     */
    private function ok(string $method, string $path, array $body = [], ?int $as = -1): array
    {
        $res = $this->call($method, $path, $body, $as);
        $this->assertLessThan(300, $res->status, $method . ' ' . $path . ': ' . json_encode($res->data));
        return (array) $res->data;
    }

    private function hide(int $id, bool $hidden = true): void
    {
        $this->assertSame(['guest_hidden' => $hidden], $this->ok('PUT', "/members/$id/guest-hidden", ['hidden' => $hidden]));
    }

    /** @return array{name: string, data: string} */
    private static function photo(): array
    {
        $im = imagecreatetruecolor(300, 300);
        ob_start();
        imagejpeg($im);
        return ['name' => 'foto.jpg', 'data' => base64_encode((string) ob_get_clean())];
    }

    /** Rechte der Rolle Gast (gilt auch ohne Anmeldung) um $caps erweitern */
    private function guestMay(string ...$caps): void
    {
        $role = array_column($this->ok('GET', '/admin/roles'), null, 'key')[Roles::GUEST];
        $this->ok('PATCH', '/admin/roles/' . Roles::GUEST, ['label' => $role['label'], 'capabilities' => array_values(array_unique([...$role['capabilities'], ...$caps]))]);
    }

    public function testMemberListAndCounts(): void
    {
        $count = fn (?int $as): int => array_sum(array_column($this->ok('GET', '/directory/counts', [], $as), 'count'));
        $this->assertContains($this->anna, array_column($this->ok('GET', '/directory', [], null), 'id'), 'ohne Haken sichtbar');
        $before = $count(null);
        $this->hide($this->anna);
        foreach ([null, $this->guest] as $as) {
            $list = $this->ok('GET', '/directory', [], $as);
            $this->assertTrue(array_is_list($list));
            $this->assertNotContains($this->anna, array_column($list, 'id'));
            $this->assertContains($this->bert, array_column($list, 'id'), 'andere bleiben');
            $this->assertSame($before - 1, $count($as), 'zählt nicht mit');
        }
        foreach ([$this->admin, $this->anna, $this->bert, $this->candidate] as $as) {
            $this->assertContains($this->anna, array_column($this->ok('GET', '/directory', [], $as), 'id'), 'Mitglieder und Anwärter sehen sie');
            $this->assertSame($before, $count($as));
        }
        $this->hide($this->anna, false);
        $this->assertContains($this->anna, array_column($this->ok('GET', '/directory', [], null), 'id'));
    }

    public function testCompanies(): void
    {
        $this->guestMay('view_companies');
        $id = (int) $this->ok('POST', '/companies', ['name' => 'Erste'])['id'];
        foreach ([$this->anna, $this->bert] as $m) {
            $this->ok('PUT', "/members/$m/companies", ['company_ids' => [$id]]);
        }
        $this->hide($this->anna);
        $guest = $this->ok('GET', '/companies', [], null)[0];
        $this->assertSame([[$this->bert], 1], [array_column($guest['members'], 'id'), $guest['member_count']]);
        $member = $this->ok('GET', '/companies', [], $this->bert)[0];
        $this->assertSame(2, $member['member_count']);
    }

    public function testPhotoIsNotDeliveredToGuests(): void
    {
        $this->ok('PUT', "/members/{$this->anna}/photo", ['file' => self::photo()]);
        $photos = $this->app->memberPhotos();
        $version = $photos->repository()->find($this->anna)['version'] ?? '';
        $deliver = fn (?int $as): array => $photos->forDelivery($as === null ? null : $this->users->find($as), $this->anna, $version, MemberPhotoService::DEFAULT_SIZE);
        $this->assertSame(200, $deliver(null)['status']);
        $this->assertStringContainsString('public', $deliver(null)['headers']['Cache-Control']);
        $this->hide($this->anna);
        $this->assertSame(401, $deliver(null)['status']);
        $this->assertSame(403, $deliver($this->guest)['status']);
        foreach ([$this->anna, $this->bert, $this->candidate, $this->admin] as $as) {
            $res = $deliver($as);
            $this->assertSame(200, $res['status']);
            $this->assertStringContainsString('private', $res['headers']['Cache-Control'], 'nie in gemeinsamen Zwischenspeichern');
        }
    }

    public function testOfficesShowTheTermWithoutTheName(): void
    {
        $this->ok('PUT', "/members/{$this->anna}/photo", ['file' => self::photo()]);
        $office = (int) $this->ok('POST', '/offices', ['title' => 'Vorsitz'])['id'];
        $this->ok('POST', "/offices/$office/terms", ['start_year' => 2018, 'end_year' => 2020, 'holders' => [['user_id' => $this->anna]]]);
        $this->ok('POST', "/offices/$office/terms", ['start_year' => 2024, 'holders' => [['user_id' => $this->bert, 'companions' => [['user_id' => $this->anna]]]]]);
        $page = (int) $this->ok('POST', '/pages', ['title' => 'Kontakt', 'audience' => 'public', 'blocks' => [['type' => 'contacts', 'office_ids' => [$office]]]])['id'];
        $this->hide($this->anna);
        $terms = fn (?int $as): array => $this->ok('GET', '/offices', [], $as)['offices'][0]['terms'];
        foreach ([null, $this->guest] as $as) {
            [$current, $earlier] = $terms($as);
            $this->assertSame([['name' => self::LABEL, 'hidden' => true]], $earlier['holders'], 'kein Konto, kein Foto');
            $this->assertSame([2018, 2020], [$earlier['start_year'], $earlier['end_year']], 'Jahre bleiben');
            $this->assertSame('Bert', $current['holders'][0]['name']);
            $this->assertSame([['name' => self::LABEL, 'hidden' => true]], $current['holders'][0]['companions'], 'auch Begleitpersonen');
            $this->assertStringNotContainsString('Anna', (string) json_encode($this->ok('GET', "/pages/$page", [], $as)));
        }
        $this->assertSame('Anna', $terms($this->bert)[1]['holders'][0]['name']);
        // Laufendes Amt im Block „Ansprechpartner“
        $this->hide($this->bert);
        $holders = $this->ok('GET', "/pages/$page", [], null)['blocks'][0]['offices'][0]['holders'];
        $this->assertSame([['name' => self::LABEL, 'photo_url' => null]], $holders);
        $blocks = [['type' => 'contacts', 'title' => '', 'office_ids' => [$office]]];
        $this->assertSame('Vorsitz: ' . self::LABEL, $this->app->blocks()->plain($blocks, true, null));
        // Wer die Ämter verwaltet, braucht den Namen.
        $this->assertSame('Bert', $terms($this->admin)[0]['holders'][0]['name']);
    }

    public function testBoardPollsAndBirthdays(): void
    {
        $this->guestMay('view_birthdays');
        $this->ok('PUT', '/me/birthday', ['month' => 10, 'day' => 20, 'visible' => true], $this->anna);
        $this->assertSame([$this->anna], array_column($this->ok('GET', '/birthdays', [], null), 'user_id'));
        $message = $this->ok('POST', '/board', ['title' => 'Fest', 'text' => '<p>Kommt alle</p>', 'audience' => 'public']);
        $this->hide($this->anna);
        $this->hide($this->admin);
        $this->assertSame([], $this->ok('GET', '/birthdays', [], null));
        $this->assertSame([$this->anna], array_column($this->ok('GET', '/birthdays', [], $this->bert), 'user_id'));
        $author = fn (?int $as): ?string => array_column($this->ok('GET', '/board', [], $as)['items'], 'author_name', 'id')[$message['id']];
        $this->assertSame(self::LABEL, $author(null));
        $this->assertSame(self::LABEL, $author($this->guest));
        $this->assertSame('Admin', $author($this->bert));
    }

    public function testPushToGuestsHasNoName(): void
    {
        $subscribe = fn (int $user, string $type): int => $this->app->db->insert('push_subscriptions', [
            'endpoint_hash' => hash('sha256', $user . $type), 'endpoint' => "https://push.example.org/$user$type", 'p256dh' => 'x', 'auth' => 'y', 'user_id' => $user,
            'types' => $type, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00',
        ]);
        $this->guestMay('view_birthdays');
        $subscribe($this->guest, 'board_public');
        $guestBirthday = $subscribe($this->guest, 'birthdays');
        $memberBirthday = $subscribe($this->bert, 'birthdays');
        $this->hide($this->admin);
        $this->hide($this->anna);
        $this->ok('POST', '/board', ['title' => 'Fest', 'text' => '<p>Kommt alle</p>', 'audience' => 'public']);
        $payloads = array_column($this->app->db->select('SELECT payload FROM {push_queue}'), 'payload');
        $this->assertNotEmpty($payloads);
        foreach ($payloads as $payload) {
            $this->assertStringNotContainsString('Admin', (string) $payload);
        }
        $this->app->db->execute('DELETE FROM {push_queue}');
        $this->app->pushTriggers()->birthday($this->anna, 'Anna', null);
        $this->assertSame([$memberBirthday], array_map('intval', array_column($this->app->db->select('SELECT subscription_id FROM {push_queue}'), 'subscription_id')));
        $this->assertNotSame($guestBirthday, $memberBirthday);
    }

    /** Austreten, Aufbewahrungsfrist und Wiederaufnehmen machen niemanden wieder öffentlich. */
    public function testStaysHiddenAfterLeavingRetentionAndReturn(): void
    {
        $this->guestMay('view_former');
        $this->hide($this->anna);
        $this->ok('PUT', "/members/{$this->anna}/former", ['reason' => 'left', 'left_on' => '2020']);
        $this->ok('PUT', "/members/{$this->bert}/former", ['reason' => 'left', 'left_on' => '2025']);
        $former = fn (?int $as): array => array_column($this->ok('GET', '/directory/former', [], $as), 'id');
        $this->assertSame([$this->bert], $former(null));
        $member = $this->users->add('clara', Roles::MEMBER);
        $this->assertEqualsCanonicalizing([$this->anna, $this->bert], $former($member));
        $this->ok('PUT', '/admin/former/retention', ['years' => 5]);
        $this->assertSame(1, $this->app->formerMembers()->purgeExpired());
        $this->assertSame([$this->bert], $former(null), 'nach der Aufbewahrungsfrist');
        $this->assertSame([$this->anna => true, $this->bert => false], array_column($this->ok('GET', '/members/former'), 'guest_hidden', 'id'));
        $this->ok('DELETE', "/members/{$this->anna}/former");
        $this->assertNotContains($this->anna, array_column($this->ok('GET', '/directory', [], null), 'id'), 'nach dem Wiederaufnehmen');
        // Mit dem Konto verschwindet der Eintrag.
        $this->ok('DELETE', "/members/{$this->anna}");
        $this->assertSame(0, (int) $this->app->db->scalar('SELECT COUNT(*) FROM {guest_hidden}'));
        $this->assertContains('guest_hidden', UserData::CHRONICLE);
        $this->assertContains('guest_hidden', Backup::CORE_TABLES);
    }

    public function testWhoMaySetIt(): void
    {
        foreach ([null => 401, $this->guest => 403, $this->anna => 403] as $as => $status) {
            $as = $as === '' ? null : $as;
            $this->assertSame($status, $this->call('PUT', "/members/{$this->anna}/guest-hidden", ['hidden' => true], $as)->status);
            $this->assertSame($status, $this->call('PUT', '/members/guest-hidden', ['ids' => [$this->anna], 'hidden' => true], $as)->status);
        }
        $this->ok('POST', '/admin/roles', ['label' => 'Archiv', 'capabilities' => TestApp::caps(['member', 'manage_former'])]);
        $key = (string) array_column($this->ok('GET', '/admin/roles'), 'key', 'label')['Archiv'];
        $archivist = $this->users->add('archiv', $key);
        $this->assertSame(403, $this->call('PUT', "/members/{$this->anna}/guest-hidden", ['hidden' => true], $archivist)->status, 'aktive Mitglieder nur mit create_users');
        $this->ok('PUT', "/members/{$this->anna}/former", ['reason' => 'left', 'left_on' => '2020']);
        $this->assertSame(['guest_hidden' => true], $this->ok('PUT', "/members/{$this->anna}/guest-hidden", ['hidden' => true], $archivist));

        $this->assertSame(400, $this->call('PUT', "/members/{$this->bert}/guest-hidden", [])->status);
        $this->assertSame(400, $this->call('PUT', "/members/{$this->bert}/guest-hidden", ['hidden' => 'ja'])->status);
        $this->assertSame(404, $this->call('PUT', '/members/9999/guest-hidden', ['hidden' => true])->status);
    }

    public function testSeveralAtOnce(): void
    {
        $this->assertSame(['updated' => 2], $this->ok('PUT', '/members/guest-hidden', ['ids' => [$this->anna, $this->bert, $this->anna], 'hidden' => true]));
        $hidden = array_column($this->ok('GET', '/members'), 'guest_hidden', 'id');
        $this->assertSame([true, true, false], [$hidden[$this->anna], $hidden[$this->bert], $hidden[$this->admin]]);
        foreach ([[], 'alle', [0], array_fill(0, 3, 'x')] as $ids) {
            $this->assertSame(400, $this->call('PUT', '/members/guest-hidden', ['ids' => $ids, 'hidden' => false])->status);
        }
        $this->assertSame(404, $this->call('PUT', '/members/guest-hidden', ['ids' => [$this->anna, 9999], 'hidden' => false])->status);
        $this->assertTrue($this->ok('GET', "/members/{$this->anna}")['guest_hidden'], 'bei einem Fehler bleibt alles');
        // Wer keine Konten sieht, sieht auch den Haken nicht.
        $this->ok('POST', '/admin/roles', ['label' => 'Kasse', 'capabilities' => TestApp::caps(['member', 'view_penalties'])]);
        $cashier = $this->users->add('kasse', (string) array_column($this->ok('GET', '/admin/roles'), 'key', 'label')['Kasse']);
        $this->assertArrayNotHasKey('guest_hidden', $this->ok('GET', "/members/{$this->anna}", [], $cashier));
        $this->assertArrayNotHasKey('guest_hidden', $this->ok('GET', '/members', [], $cashier)[0]);
        // Änderungsprotokoll: je Person ein Eintrag mit altem und neuem Wert
        $log = $this->ok('GET', '/admin/changes')['entries'];
        $fields = [];
        foreach ($log as $entry) {
            foreach ($entry['changes'] ?? [] as $f) {
                if ($f['field'] === 'Für Gäste ausgeblendet') {
                    $fields[] = $f['new'];
                }
            }
        }
        $this->assertCount(2, $fields, (string) json_encode($log));
    }

    public function testWhenCreating(): void
    {
        $visible = fn (): array => array_column($this->ok('GET', '/directory', [], null), 'name');
        $this->ok('POST', '/users', ['first_name' => 'Clara', 'last_name' => 'Neu', 'guest_hidden' => true]);
        $this->ok('POST', '/users', ['first_name' => 'Dora', 'last_name' => 'Neu']);
        $this->ok('POST', '/users/bulk', ['people' => [['first_name' => 'Emil', 'last_name' => 'Neu', 'guest_hidden' => true], ['first_name' => 'Fritz', 'last_name' => 'Neu']]]);
        $names = $visible();
        $this->assertNotContains('Clara Neu', $names);
        $this->assertNotContains('Emil Neu', $names);
        $this->assertContains('Dora Neu', $names, 'Vorgabe: sichtbar');
        $this->assertContains('Fritz Neu', $names);
        $this->guestMay('view_former');
        $this->ok('POST', '/members/former', ['first_name' => 'Gerd', 'last_name' => 'Alt', 'reason' => 'left', 'guest_hidden' => true]);
        $this->assertSame([], $this->ok('GET', '/directory/former', [], null));
    }
}
