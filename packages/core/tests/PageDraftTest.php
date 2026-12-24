<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FakeWebsiteHost;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Eigene Seiten als Entwurf (Issue #273): Nur wer pflegt, sieht Entwürfe und ihre Bilder; veröffentlichen, verwerfen,
 * zurückziehen; Seiten nur für die Webseite; ältere Apps bringen nie versehentlich etwas online.
 */
final class PageDraftTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private int $admin;
    private int $member;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->app = TestApp::create(TestApp::connection(), $this->users, websiteHost: new FakeWebsiteHost());
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->member = $this->users->add('anna', Roles::MEMBER);
        $this->users->current = $this->admin;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $query
     */
    private function call(string $method, string $path, array $body = [], ?int $as = -1, array $query = []): Response
    {
        $this->users->current = $as === -1 ? $this->admin : $as;
        $res = $this->app->api()->handle(new Request($method, $path, $query, $body));
        $this->users->current = $this->admin;
        return $res;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function ok(string $method, string $path, array $body = [], array $query = []): array
    {
        $res = $this->call($method, $path, $body, query: $query);
        $this->assertLessThan(300, $res->status, $method . ' ' . $path . ': ' . json_encode($res->data));
        return (array) $res->data;
    }

    /** @return list<array<string, mixed>> */
    private static function text(string $html): array
    {
        return [['id' => 'b1', 'type' => 'text', 'audience' => 'all', 'html' => $html]];
    }

    /** @return list<string> Titel in der Navigation (/config) */
    private function navigation(?int $as): array
    {
        return array_column($this->call('GET', '/config', [], $as)->data['pages'], 'title');
    }

    private function image(): string
    {
        $png = imagecreatetruecolor(4, 3);
        ob_start();
        imagepng($png);
        return (string) $this->ok('POST', '/rich-images', ['file' => ['name' => 'bild.png', 'data' => base64_encode((string) ob_get_clean())]])['uid'];
    }

    private function imageStatus(?int $user, string $uid): int
    {
        return $this->app->richImages()->forDelivery($user === null ? null : $this->users->find($user), $uid)['status'];
    }

    public function testNewPageAsDraft(): void
    {
        $page = $this->ok('POST', '/pages', ['title' => 'Festprogramm', 'audience' => 'public', 'blocks' => self::text('<p>Samstag</p>'), 'draft' => true]);
        $this->assertSame([false, true, 'public', true], [$page['published'], $page['draft'], $page['audience'], $page['in_app']]);
        $path = "/pages/{$page['id']}";
        foreach ([null, $this->member] as $viewer) {
            $this->assertSame(404, $this->call('GET', $path, [], $viewer, ['draft' => '1'])->status);
            $this->assertSame([], $this->call('GET', '/pages', [], $viewer)->data['pages']);
        }
        $this->assertSame([], $this->navigation($this->admin), 'auch für die Pflege kein Punkt der Navigation');
        $this->assertSame('public', $this->ok('GET', '/pages')['pages'][0]['audience'], 'Zielgruppe des Entwurfs');
        $this->assertSame('<p>Samstag</p>', $this->ok('GET', $path)['body'], 'die Pflege sieht den Entwurf');
        // Eine ältere Version der App (nach dem Zurückrollen) kennt published nicht: Der Inhalt steht nur im Entwurf.
        $row = $this->app->db->selectOne('SELECT * FROM {app_pages} WHERE id = ?', [$page['id']]) ?? [];
        $this->assertSame(['', 'members'], [$row['body'], $row['audience']]);
        $this->assertStringNotContainsString('Samstag', (string) $row['blocks']);

        // Eine ältere App speichert ohne draft und published: bleibt ein Entwurf
        $page = $this->ok('PATCH', $path, ['title' => 'Festprogramm 2027', 'body' => '<p>Sonntag</p>']);
        $this->assertSame([false, 'Festprogramm 2027', '<p>Sonntag</p>'], [$page['published'], $page['title'], $page['body']]);
        $this->assertSame('Festprogramm 2027', $this->ok('GET', '/pages')['pages'][0]['title']);
        $this->assertSame(400, $this->call('PATCH', $path, ['draft' => false])->status, 'nie veröffentlicht: nichts zu verwerfen');

        $page = $this->ok('PATCH', $path, ['published' => true]);
        $this->assertSame([true, false], [$page['published'], $page['draft']]);
        $this->assertSame('<p>Sonntag</p>', $this->call('GET', $path, [], null)->data['body']);
        $this->assertArrayNotHasKey('published', $this->call('GET', $path, [], null)->data);
        $this->assertSame(['Festprogramm 2027'], $this->navigation(null));
    }

    public function testDraftBesideThePublishedPage(): void
    {
        $path = '/pages/' . $this->ok('POST', '/pages', ['title' => 'Geschichte', 'audience' => 'public', 'blocks' => self::text('<p>Alt</p>')])['id'];
        $saved = $this->ok('PATCH', $path, ['title' => 'Unsere Geschichte', 'audience' => 'members', 'blocks' => self::text('<p>Neu</p>'), 'draft' => true]);
        $this->assertSame([true, true, 'Unsere Geschichte', '<p>Neu</p>', 'members'], [$saved['published'], $saved['draft'], $saved['title'], $saved['body'], $saved['audience']], 'Antwort: der Entwurf');
        $guest = $this->call('GET', $path, [], null, ['draft' => '1'])->data;
        $this->assertSame(['Geschichte', '<p>Alt</p>'], [$guest['title'], $guest['body']], 'andere sehen weiter, was veröffentlicht ist');
        $this->assertSame('<p>Alt</p>', $this->ok('GET', $path)['body']);
        $this->assertSame('<p>Neu</p>', $this->ok('GET', $path, [], ['draft' => '1'])['body']);
        $this->assertSame(['Geschichte'], $this->navigation(null));

        // Ältere App ohne draft: ändert, was veröffentlicht ist; der Entwurf bleibt
        $this->ok('PATCH', $path, ['body' => '<p>Tippfehler weg</p>']);
        $this->assertSame('<p>Tippfehler weg</p>', $this->call('GET', $path, [], null)->data['body']);
        $this->assertSame('<p>Neu</p>', $this->ok('GET', $path, [], ['draft' => '1'])['body']);

        $this->assertSame(400, $this->call('PATCH', $path, ['published' => false])->status, 'sonst ginge eine Fassung verloren');
        $gone = $this->ok('PATCH', $path, ['draft' => false]);
        $this->assertSame([false, 'Geschichte', '<p>Tippfehler weg</p>'], [$gone['draft'], $gone['title'], $gone['body']]);

        // Zurückziehen und wieder veröffentlichen
        $back = $this->ok('PATCH', $path, ['published' => false]);
        $this->assertSame([false, true, 'public', '<p>Tippfehler weg</p>'], [$back['published'], $back['draft'], $back['audience'], $back['body']]);
        $this->assertSame(404, $this->call('GET', $path, [], $this->member)->status);
        $this->ok('PATCH', $path, ['published' => true, 'title' => 'Chronik']);
        $guest = $this->call('GET', $path, [], null)->data;
        $this->assertSame(['Chronik', '<p>Tippfehler weg</p>'], [$guest['title'], $guest['body']]);
    }

    public function testImagesOfDrafts(): void
    {
        $old = $this->image();
        $new = $this->image();
        $img = static fn (string $uid): array => self::text('<img data-image="' . $uid . '">');
        $path = '/pages/' . $this->ok('POST', '/pages', ['title' => 'Bilder', 'audience' => 'public', 'blocks' => $img($old)])['id'];
        $this->ok('PATCH', $path, ['blocks' => $img($new), 'draft' => true]);
        $this->assertSame([200, 401, 403, 200], [$this->imageStatus(null, $old), $this->imageStatus(null, $new), $this->imageStatus($this->member, $new), $this->imageStatus($this->admin, $new)]);
        // Die veröffentlichte Fassung ändern: das Bild des Entwurfs bleibt
        $this->ok('PATCH', $path, ['title' => 'Fotos', 'blocks' => $img($old)]);
        $this->assertSame(200, $this->imageStatus($this->admin, $new));
        $this->ok('PATCH', $path, ['published' => true]);
        $this->assertSame(200, $this->imageStatus(null, $new), 'veröffentlicht');
        $this->assertNull($this->app->richImages()->repository()->find($old), 'steht nirgends mehr: gelöscht');
        // Zurückgezogen: das Bild bleibt, aber nur für die Pflege
        $this->ok('PATCH', $path, ['published' => false]);
        $this->assertSame([401, 200], [$this->imageStatus(null, $new), $this->imageStatus($this->admin, $new)]);
        $this->ok('PATCH', $path, ['published' => true]);
        $extra = $this->image();
        $this->ok('PATCH', $path, ['blocks' => $img($extra), 'draft' => true]);
        $this->ok('PATCH', $path, ['draft' => false]);
        $this->assertNull($this->app->richImages()->repository()->find($extra), 'Entwurf verworfen: sein Bild gelöscht');
        $this->assertSame(200, $this->imageStatus(null, $new));
    }

    public function testOnlyOnTheWebsite(): void
    {
        $this->app->features()->update(['pages' => true, 'website' => true]);
        $page = $this->ok('POST', '/pages', ['title' => 'Impressum', 'audience' => 'public', 'in_app' => false]);
        $path = "/pages/{$page['id']}";
        $this->assertSame([], $this->navigation(null));
        $this->assertSame([], $this->navigation($this->admin));
        $this->assertSame([], $this->call('GET', '/pages', [], null)->data['pages']);
        $this->assertFalse($this->ok('GET', '/pages')['pages'][0]['in_app']);
        $this->assertSame(200, $this->call('GET', $path, [], null)->status, 'Links auf die Seite gehen weiter');
        $this->assertSame([['id' => $page['id'], 'title' => 'Impressum', 'indexed' => true]], $this->ok('GET', '/admin/website')['pages']);

        $this->assertSame(400, $this->call('PATCH', $path, ['audience' => 'members', 'in_app' => false])->status);
        $this->assertTrue($this->ok('PATCH', $path, ['audience' => 'members'])['in_app'], 'nur für Mitglieder: wieder in der App');
        $this->ok('PATCH', $path, ['audience' => 'public', 'in_app' => false]);
        // Ohne Webseite stünde sie sonst nirgends.
        $this->app->features()->update(['website' => false]);
        $this->assertSame(['Impressum'], $this->navigation(null));
    }

    public function testWebsiteShowsOnlyWhatIsPublished(): void
    {
        $this->app->features()->update(['pages' => true, 'website' => true]);
        $id = $this->ok('POST', '/pages', ['title' => 'Willkommen', 'audience' => 'public', 'blocks' => self::text('<p>Alt</p>'), 'draft' => true])['id'];
        $this->assertSame([], $this->ok('GET', '/admin/website')['pages'], 'Entwürfe stehen nicht zur Wahl');
        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['home_page_id' => $id])->status);
        $this->ok('PATCH', "/pages/$id", ['published' => true]);
        $this->app->settingsService()->update(['legal_imprint_url' => 'https://example.org/impressum', 'legal_privacy_url' => 'https://example.org/datenschutz']);
        $this->ok('PATCH', '/admin/website', ['home_page_id' => $id]);
        $this->ok('PATCH', "/pages/$id", ['blocks' => self::text('<p>Neu</p>'), 'draft' => true]);
        $html = $this->app->website()->render()['html'];
        $this->assertStringContainsString('Alt', $html);
        $this->assertStringNotContainsString('Neu', $html);
        $this->ok('PATCH', "/pages/$id", ['draft' => false]);
        $this->ok('PATCH', "/pages/$id", ['published' => false]);
        $site = $this->ok('GET', '/admin/website');
        $this->assertSame([true, false, false], [$site['home_page_missing'], $site['site_pages'][0]['public'], $site['site_pages'][0]['published']]);
        $this->assertStringNotContainsString('Alt', $this->app->website()->render()['html']);
    }
}
