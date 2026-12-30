<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\Features;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FakeWebsiteHost;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use KompanieApp\Core\Website\BlockHtml;
use KompanieApp\Core\Website\Slug;
use KompanieApp\Core\Website\WebsiteRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Website (Issue #273): area only with a WebsiteHost, right manage_website, home page and further pages from public pages
 * as a guest sees them, menu, addresses, imprint and privacy policy first, entry file, status page.
 */
final class WebsiteTest extends TestCase
{
    private FakeUsers $users;
    private FakeWebsiteHost $host;
    private App $app;
    private int $admin;
    private int $member;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->host = new FakeWebsiteHost();
        $this->app = TestApp::create(TestApp::connection(), $this->users, ['name' => 'Testkompanie'], clock: new FixedClock(new \DateTimeImmutable('2026-11-13 12:00:00')), websiteHost: $this->host);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->member = $this->users->add('anna', Roles::MEMBER);
        $this->users->current = $this->admin;
        $this->app->settingsService()->update(['legal_imprint_url' => 'https://example.org/impressum', 'legal_privacy_url' => 'https://example.org/datenschutz']);
    }

    /** Public page of the App with one text block. */
    private function page(string $title, string $text = 'Text', string $audience = 'public'): int
    {
        return (int) $this->ok('POST', '/pages', ['title' => $title, 'audience' => $audience, 'body' => '<p>' . $text . '</p>'])['id'];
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
    private function ok(string $method, string $path, array $body = []): array
    {
        $res = $this->call($method, $path, $body);
        $this->assertLessThan(300, $res->status, $method . ' ' . $path . ': ' . json_encode($res->data));
        return (array) $res->data;
    }

    public function testOnlyWithHost(): void
    {
        $users = new FakeUsers();
        $app = TestApp::create(TestApp::connection(), $users);
        $users->current = $users->add('admin', Roles::ADMIN);
        $this->assertFalse($app->features()->enabled('website'), 'ohne Ort für die Webseite (WordPress) immer aus');
        $this->assertNotContains('website', array_column($app->features()->describe(), 'key'));
        $app->features()->update(['website' => true]);
        $this->assertFalse($app->features()->enabled('website'));
        $res = $app->api()->handle(new Request('GET', '/admin/website'));
        $this->assertSame(403, $res->status);
        $this->assertSame('feature_disabled', $res->data['code'] ?? null);
        $this->assertNull($app->website()->statusItem());

        $this->assertTrue($this->app->features()->enabled('website'));
        $this->assertContains('website', array_column($this->app->features()->describe(), 'key'));
    }

    /** Only the website booked: no way to the App anywhere, neither for the note nor for pages, buttons and lists. */
    public function testWithoutApp(): void
    {
        $this->assertStringContainsString('Zur App', $this->app->website()->render()['html']);
        $blocks = [
            ['type' => 'button', 'label' => 'Zur Galerie', 'url' => '#/galerie'],
            ['type' => 'button', 'label' => 'Extern', 'url' => 'https://example.net/'],
            ['type' => 'events', 'title' => 'Termine', 'count' => 3],
        ];
        foreach (['both' => true, 'website' => false] as $offer => $links) {
            $users = new FakeUsers();
            $app = TestApp::create(TestApp::connection(), $users, ['name' => 'Testkompanie'], features: ['pages' => true, 'website' => true, 'events' => true], packageConfig: ['offer' => $offer], websiteHost: new FakeWebsiteHost());
            $note = $app->website()->render()['html'];
            $this->assertStringContainsString('Hier entsteht unsere Webseite', $note);
            $page = (new WebsiteRenderer($app, new FakeWebsiteHost()))->page('Start', $blocks, true);
            $this->assertStringContainsString('Extern', $page);
            foreach ([$note, $page] as $html) {
                $this->assertSame($links, str_contains($html, 'Zur App'), $offer);
                $this->assertSame($links, str_contains($html, '>App</a>'), $offer);
                $this->assertSame($links, preg_match('~<a [^>]*href="' . preg_quote($app->env->appUrl(), '~') . '[#"]~', $html) === 1, $offer);
            }
            $this->assertSame($links, str_contains($page, 'Zur Galerie'));
            $this->assertSame($links, str_contains($page, 'Alle Termine'));

            $app->features()->update(['website' => false]);
            $this->assertStringContainsString('Hier entsteht unsere Webseite', $app->website()->render('ueber-uns')['html'], 'Bereich aus: nur der Hinweis');
        }
    }

    public function testNeedsPagesAndRight(): void
    {
        $this->assertSame(400, $this->call('PUT', '/admin/features', ['pages' => false])->status, 'Webseite braucht Seiten');
        $this->ok('PUT', '/admin/features', ['pages' => false, 'website' => false]);
        $this->ok('PUT', '/admin/features', ['pages' => true, 'website' => true]);
        $roles = array_column($this->app->roles()->all(), 'capabilities', 'label');
        $this->assertContains('manage_website', $roles['Webseite verwalten'] ?? [], 'Standardrolle des Bereichs');

        $this->assertSame(403, $this->call('GET', '/admin/website', [], $this->member)->status);
        $this->assertSame(401, $this->call('GET', '/admin/website', [], null)->status);
        $this->assertSame(200, $this->call('GET', '/admin/website')->status);
    }

    public function testHomePageAsGuest(): void
    {
        $members = $this->ok('POST', '/pages', ['title' => 'Intern', 'body' => '<p>Nur intern</p>']);
        $png = imagecreatetruecolor(4, 3);
        ob_start();
        imagepng($png);
        $uid = $this->call('POST', '/rich-images', ['file' => ['name' => 'bild.png', 'data' => base64_encode((string) ob_get_clean())]])->data['uid'];
        $page = $this->ok('POST', '/pages', ['title' => 'Willkommen', 'audience' => 'public', 'blocks' => [
            ['type' => 'text', 'html' => '<p>Hallo <b>Welt</b></p>'],
            ['type' => 'text', 'audience' => 'members', 'html' => '<p>Geheimer Treffpunkt</p>'],
            ['type' => 'notice', 'title' => 'Hinweis', 'text' => 'Bitte "pünktlich" & leise', 'tone' => 'warning'],
            ['type' => 'button', 'label' => 'Alle Termine', 'url' => '#/termine'],
            ['type' => 'countdown', 'title' => 'Schützenfest', 'source' => 'date', 'date' => '2026-11-15', 'time' => '14:30'],
            ['type' => 'countdown', 'title' => 'Kirmes', 'source' => 'date', 'date' => '2026-11-15', 'design' => 'banner', 'image' => $uid],
        ]]);

        $html = $this->app->website()->render();
        $this->assertStringContainsString('Hier entsteht unsere Webseite', $html['html'], 'ohne Startseite ein Hinweis');
        $this->assertStringContainsString('noindex', $html['html']);

        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['home_page_id' => $members['id']])->status, 'nur für Mitglieder');
        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['home_page_id' => 9999])->status);
        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['home_page_id' => 'eins'])->status);
        $d = $this->ok('PATCH', '/admin/website', ['home_page_id' => $page['id']]);
        $this->assertSame($page['id'], $d['home_page_id']);
        $this->assertSame([['id' => $page['id'], 'title' => 'Willkommen', 'indexed' => true]], $d['pages'], 'nur Seiten für alle');
        $this->assertFalse($d['home_page_missing']);

        // Auch angemeldet sieht die Webseite aus wie für Gäste.
        $html = $this->app->website()->render()['html'];
        $this->assertStringContainsString('<title>Willkommen – Testkompanie</title>', $html);
        $this->assertStringContainsString('<p>Hallo <b>Welt</b></p>', $html);
        $this->assertStringNotContainsString('Geheimer Treffpunkt', $html);
        $this->assertStringContainsString('Bitte &quot;pünktlich&quot; &amp; leise', $html);
        $this->assertStringContainsString('href="https://example.org/app/#/termine"', $html, 'Seiten der App unter der Adresse der App');
        $this->assertStringContainsString('<span class="block-countdown-value">2</span><span class="block-countdown-unit">Tage</span>', $html);
        $this->assertStringContainsString('So., 15. November 2026, 14:30 Uhr', $html);
        $this->assertMatchesRegularExpression('~<div class="block-countdown-banner has-photo"><img class="block-countdown-photo" src="[^"]+" alt="" loading="lazy"><div class="block-countdown-over"><h2>Kirmes</h2>~', $html, 'Banner mit Foto');
        $this->assertStringContainsString('webseite.css&amp;v=', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('noindex', $html);

        // Seite nur noch für Mitglieder: Platzhalter, die Verwaltung sagt es.
        $this->ok('PATCH', '/pages/' . $page['id'], ['audience' => 'members']);
        $this->assertNull($this->app->website()->homePage());
        $this->assertTrue($this->ok('GET', '/admin/website')['home_page_missing']);
        $this->ok('PATCH', '/admin/website', ['home_page_id' => null]);
        $this->assertNull($this->ok('GET', '/admin/website')['home_page_id']);
    }

    public function testPagesWithAddressesAndMenu(): void
    {
        $home = $this->page('Willkommen');
        $about = $this->page('Über uns & Geschichte', 'Seit 1900');
        $fest = $this->page('Schützenfest');
        $intern = $this->page('Intern', 'Geheim', 'members');
        $d = $this->ok('PATCH', '/admin/website', ['home_page_id' => $home]);
        $this->assertSame([$home], array_column($d['site_pages'], 'id'), 'Startseite gehört immer dazu');

        $d = $this->ok('PATCH', '/admin/website', ['pages' => [
            ['id' => $fest, 'slug' => 'fest', 'menu' => true],
            ['id' => $home, 'menu' => true],
            ['id' => $about, 'slug' => '', 'menu' => false],
        ]]);
        $this->assertSame(['fest', 'willkommen', 'ueber-uns-geschichte'], array_column($d['site_pages'], 'slug'), 'Adresse sonst aus dem Titel');
        $this->assertSame(['https://example.org/?page=fest', 'https://example.org/', 'https://example.org/?page=ueber-uns-geschichte'], array_column($d['site_pages'], 'url'));

        $res = $this->app->website()->render('ueber-uns-geschichte');
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('Seit 1900', $res['html']);
        $this->assertStringContainsString('<title>Über uns &amp; Geschichte – Testkompanie</title>', $res['html']);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.org/?page=ueber-uns-geschichte">', $res['html']);
        $this->assertStringContainsString('<li><a href="https://example.org/?page=fest">Schützenfest</a></li><li><a href="https://example.org/">Willkommen</a></li></ul>', $res['html'], 'Menü in der Reihenfolge der Liste, nur mit Häkchen');
        $this->assertStringContainsString('<a href="https://example.org/?page=fest" aria-current="page">', $this->app->website()->render('fest')['html']);
        $res = $this->app->website()->render('willkommen');
        $this->assertSame([301, 'https://example.org/'], [$res['status'], $res['location']], 'Startseite nur unter einer Adresse');
        foreach (['intern', 'gibt-es-nicht', '../app', 'FEST', '-'] as $slug) {
            $res = $this->app->website()->render($slug);
            $this->assertSame(404, $res['status'], $slug);
            $this->assertStringContainsString('noindex', $res['html']);
            $this->assertStringNotContainsString('rel="canonical"', $res['html']);
        }

        // Nicht mehr für alle: weg von der Webseite und aus dem Menü, in der Verwaltung noch zu sehen.
        $this->ok('PATCH', '/pages/' . $fest, ['audience' => 'members']);
        $this->assertSame(404, $this->app->website()->render('fest')['status']);
        $this->assertStringNotContainsString('Schützenfest', $this->app->website()->render()['html']);
        $d = $this->ok('GET', '/admin/website');
        $this->assertSame([false, true, true], array_column($d['site_pages'], 'public'));
        $this->ok('PATCH', '/admin/website', ['pages' => array_map(static fn (array $p): array => ['id' => $p['id'], 'slug' => $p['slug'], 'menu' => $p['menu']], $d['site_pages'])]);
        // Gelöschte Seite: verschwindet von selbst.
        $this->assertSame(200, $this->call('DELETE', '/pages/' . $fest)->status);
        $this->assertSame([$home, $about], array_column($this->ok('GET', '/admin/website')['site_pages'], 'id'));

        $bad = [
            'nur für Mitglieder' => [['id' => $intern]],
            'gibt es nicht' => [['id' => 9999]],
            'zweimal dieselbe Seite' => [['id' => $about], ['id' => $about]],
            'zweimal dieselbe Adresse' => [['id' => $about, 'slug' => 'a'], ['id' => $home, 'slug' => 'a']],
            'Umlaut' => [['id' => $about, 'slug' => 'über']],
            'Schrägstrich' => [['id' => $about, 'slug' => 'a/b']],
            'Ordner der App' => [['id' => $about, 'slug' => 'app']],
            'zu lang' => [['id' => $about, 'slug' => str_repeat('a', 61)]],
            'keine Liste' => 'alles',
        ];
        foreach ($bad as $why => $pages) {
            $this->assertSame(400, $this->call('PATCH', '/admin/website', ['pages' => $pages])->status, $why);
        }
        $this->assertSame([$home, $about], array_column($this->ok('GET', '/admin/website')['site_pages'], 'id'), 'Fehler ändern nichts');
    }

    /** Knöpfe zu eigenen Seiten bleiben auf der Webseite, wenn die Seite dort steht. */
    public function testLinksBetweenPages(): void
    {
        $about = $this->page('Über uns');
        $app = $this->page('Nur in der App');
        $home = (int) $this->ok('POST', '/pages', ['title' => 'Start', 'audience' => 'public', 'blocks' => [
            ['type' => 'button', 'label' => 'Mehr', 'url' => '#/seiten/' . $about],
            ['type' => 'button', 'label' => 'App', 'url' => '#/seiten/' . $app],
        ]])['id'];
        $this->ok('PATCH', '/admin/website', ['home_page_id' => $home, 'pages' => [['id' => $about]]]);
        $html = $this->app->website()->render()['html'];
        $this->assertStringContainsString('href="https://example.org/?page=ueber-uns"', $html);
        $this->assertStringContainsString('href="https://example.org/app/#/seiten/' . $app . '"', $html);
    }

    /** Vor Impressum und Datenschutzerklärung geht nichts anderes online. */
    public function testLegalPagesFirst(): void
    {
        $this->app->settingsService()->update(['legal_imprint_url' => '', 'legal_privacy_url' => '']);
        $this->host->state = 'installed';
        $this->host->short = false;
        $home = $this->page('Willkommen');
        $about = $this->page('Über uns');
        $imprint = $this->page('Impressum', 'Verantwortlich');
        $privacy = $this->page('Datenschutz', 'Wir speichern nichts');
        $d = $this->ok('PATCH', '/admin/website', ['home_page_id' => $home, 'imprint_page_id' => $imprint, 'pages' => [['id' => $about, 'menu' => true]]]);
        $this->assertFalse($d['legal']['online']);
        $this->assertStringContainsString('Datenschutzerklärung', $d['legal']['message']);
        $this->assertSame('warn', $this->app->website()->statusItem()['level'] ?? null);
        $html = $this->app->website()->render()['html'];
        $this->assertStringContainsString('Hier entsteht unsere Webseite', $html);
        $this->assertStringNotContainsString('Über uns', $html, 'auch kein Menü');
        $this->assertSame(404, $this->app->website()->render('ueber-uns')['status']);
        $this->assertStringContainsString('Verantwortlich', $this->app->website()->render('impressum')['html'], 'das Impressum selbst geht zuerst online');

        $d = $this->ok('PATCH', '/admin/website', ['privacy_page_id' => $privacy]);
        $this->assertTrue($d['legal']['online']);
        $this->assertNull($d['legal']['message']);
        $this->assertSame('ok', $this->app->website()->statusItem()['level'] ?? null);
        $this->assertSame(200, $this->app->website()->render('ueber-uns')['status']);
        $html = $this->app->website()->render()['html'];
        $this->assertStringContainsString('<a href="https://example.org/?page=impressum">Impressum</a><a href="https://example.org/?page=datenschutz">Datenschutz</a>', $html);

        // Seite weg: der Link aus den Einstellungen springt ein, ohne ihn ist die Webseite wieder zu.
        $this->ok('PATCH', '/pages/' . $imprint, ['audience' => 'members']);
        $this->assertFalse($this->ok('GET', '/admin/website')['legal']['online']);
        $this->app->settingsService()->update(['legal_imprint_url' => 'https://verein.example/impressum']);
        $this->assertStringContainsString('<a href="https://verein.example/impressum">Impressum</a>', $this->app->website()->render('ueber-uns')['html']);
        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['privacy_page_id' => $imprint])->status, 'nur für Mitglieder');
    }

    public function testShortAddresses(): void
    {
        $home = $this->page('Willkommen');
        $about = $this->page('Über uns');
        $this->ok('PATCH', '/admin/website', ['home_page_id' => $home, 'pages' => [['id' => $about]]]);
        $this->assertFalse($this->ok('POST', '/admin/website/addresses')['addresses']['short'], 'erst mit Einstiegsdatei');
        $d = $this->ok('POST', '/admin/website/entry');
        $this->assertSame([true, 'installed'], [$d['addresses']['short'], $d['addresses']['state']], 'mit der Einstiegsdatei gleich eingerichtet');
        $this->assertSame('https://example.org/ueber-uns', array_column($d['site_pages'], 'url', 'id')[$about]);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.org/ueber-uns">', $this->app->website()->render('ueber-uns')['html']);

        // Gehen sie nicht mehr (z. B. Umzug), nimmt die Webseite nach der täglichen Prüfung wieder die langen.
        $this->host->short = false;
        $this->app->website()->statusItem();
        $this->assertTrue($this->ok('GET', '/admin/website')['addresses']['short'], 'gerade erst geprüft');
        $this->app->cache->delete('website_short_checked');
        $this->app->website()->statusItem();
        $d = $this->ok('GET', '/admin/website');
        $this->assertFalse($d['addresses']['short']);
        $this->assertSame('https://example.org/?page=ueber-uns', array_column($d['site_pages'], 'url', 'id')[$about]);
        $this->assertSame([$home, $about], [$d['home_page_id'], $d['site_pages'][1]['id'] === $about ? $about : $d['site_pages'][0]['id']], 'Seiten bleiben');
    }

    /** Weitere Sprachen: eigene Adresse unter /en/, online erst mit Startseite, Impressum und Datenschutz. */
    public function testFurtherLanguages(): void
    {
        $site = $this->app->website();
        $home = $this->page('Willkommen', 'Hallo');
        $about = (int) $this->ok('POST', '/pages', ['title' => 'Über uns', 'audience' => 'public', 'blocks' => [
            ['type' => 'text', 'html' => '<p>Seit 1900</p>'],
            ['type' => 'notice', 'title' => 'Hinweis', 'text' => 'Bitte pünktlich'],
            ['type' => 'text', 'audience' => 'members', 'html' => '<p>Nur intern</p>'],
            ['type' => 'button', 'label' => 'Zum Fest', 'url' => '#/seiten/' . $home],
        ]])['id'];
        $fest = $this->page('Schützenfest', 'Umzug');
        $imprint = $this->page('Impressum', 'Verantwortlich');
        $d = $this->ok('PATCH', '/admin/website', ['home_page_id' => $home, 'imprint_page_id' => $imprint, 'pages' => [['id' => $about, 'menu' => true], ['id' => $fest, 'menu' => true]]]);
        $this->assertSame([], $d['languages'], 'nur die Basissprache: nichts zu tun');
        $this->assertSame(404, $site->render('en')['status']);

        $this->app->settings->set('languages', 'de,en');
        $title = fn (int $id, string $title, array $blocks = []): array => $this->ok('PATCH', '/pages/' . $id, ['translations' => ['en' => ['title' => $title, 'blocks' => $blocks]]]);
        $d = $this->ok('GET', '/admin/website');
        $this->assertSame([['locale' => 'en', 'online' => false, 'missing' => ['home', 'imprint'], 'url' => 'https://example.org/?page=en']], $d['languages'], 'Datenschutz ist ein Link und gilt für alle Sprachen');
        $title($imprint, 'Legal notice');
        $this->assertStringContainsString('<html lang="en">', $site->render('en/legal-notice')['html'], 'Impressum zuerst');
        $this->assertStringNotContainsString('site-lang', $site->render()['html'], 'noch keine Wahl der Sprache');
        $title($about, 'About us', [$this->ok('GET', '/pages/' . $about)['blocks'][0]['id'] => ['html' => '<p>Since 1900</p>']]);
        $this->assertSame(404, $site->render('en/about-us')['status'], 'Startseite fehlt noch');
        $title($home, 'Welcome');
        $d = $this->ok('GET', '/admin/website');
        $this->assertSame([true, []], [$d['languages'][0]['online'], $d['languages'][0]['missing']]);
        $versions = array_map(static fn (array $p): array => (array) $p['versions'], array_column($d['site_pages'], null, 'id'));
        $this->assertSame(['title' => 'About us', 'slug' => 'about-us', 'url' => 'https://example.org/?page=en/about-us', 'partly' => true], $versions[$about]['en']);
        $this->assertSame([], $versions[$fest], 'ohne englischen Titel keine Fassung');

        $html = $site->render('en/about-us')['html'];
        $this->assertStringContainsString('<h1 class="site-title">About us</h1>', $html);
        $this->assertStringContainsString('Since 1900', $html);
        $this->assertStringContainsString('Partly only available in German', $html);
        $this->assertStringContainsString('Bitte pünktlich', $html, 'was fehlt, in der Basissprache');
        $this->assertStringNotContainsString('Nur intern', $html);
        $this->assertStringContainsString('<li><a href="https://example.org/?page=en/about-us" aria-current="page">About us</a></li></ul>', $html, 'Menü nur mit übersetzten Seiten');
        $this->assertStringContainsString('<a href="https://example.org/?page=en/legal-notice">Legal notice</a>', $html);
        $this->assertStringContainsString('<a class="site-lang" href="https://example.org/?page=ueber-uns" lang="de" hreflang="de">Deutsch</a>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.org/?page=en/about-us">', $html);
        $alternates = '<link rel="alternate" hreflang="de" href="https://example.org/?page=ueber-uns"><link rel="alternate" hreflang="en" href="https://example.org/?page=en/about-us"><link rel="alternate" hreflang="x-default" href="https://example.org/?page=ueber-uns">';
        $this->assertStringContainsString($alternates, $html);
        $this->assertStringNotContainsString('name="description"', $html, 'die Beschreibung gibt es nur in der Basissprache');
        $this->assertStringContainsString('class="site-btn" href="https://example.org/?page=en"', $html, 'Knöpfe bleiben in der Sprache');
        $this->assertSame('de', \KompanieApp\Core\I18n\I18n::locale(), 'danach gilt wieder die vorige Sprache');

        $html = $site->render('ueber-uns')['html'];
        $this->assertStringContainsString('<html lang="de">', $html);
        $this->assertStringContainsString($alternates, $html);
        $this->assertStringContainsString('<a class="site-lang" href="https://example.org/?page=en/about-us" lang="en" hreflang="en">English</a>', $html);
        $html = $site->render('schuetzenfest')['html'];
        $this->assertStringContainsString('<a class="site-lang" href="https://example.org/?page=en"', $html, 'ohne Fassung zur Startseite der Sprache');
        $this->assertStringNotContainsString('rel="alternate"', $html);
        $this->assertStringContainsString('<title>Welcome – Testkompanie</title>', $site->render('en')['html']);
        $this->assertSame([301, 'https://example.org/?page=en'], [$site->render('en/welcome')['status'], $site->render('en/welcome')['location']]);
        foreach (['en/ueber-uns', 'en/schuetzenfest', 'en/a/b', 'fr', 'fr/about-us', 'de/ueber-uns'] as $path) {
            $this->assertSame(404, $site->render($path)['status'], $path);
        }
        $this->assertStringContainsString('Page not found', $site->render('en/nothing')['html']);

        // Die Adresse bleibt, wenn sich der Titel ändert; wählen lässt sie sich auch.
        $title($about, 'Our history');
        $this->assertSame(200, $site->render('en/about-us')['status']);
        $d = $this->ok('PATCH', '/admin/website', ['pages' => [['id' => $home], ['id' => $about, 'slug' => 'ueber-uns', 'slugs' => ['en' => 'history']], ['id' => $imprint]]]);
        $slugs = array_map(static fn (array $p): ?string => ((array) $p['versions'])['en']['slug'] ?? null, array_column($d['site_pages'], null, 'id'));
        $this->assertSame([$home => 'welcome', $about => 'history', $imprint => 'legal-notice'], $slugs, 'ohne Angabe bleiben sie');
        $this->assertSame('our-history', ((array) $this->ok('PATCH', '/admin/website', ['pages' => [['id' => $about, 'slugs' => ['en' => '']]]])['site_pages'][0]['versions'])['en']['slug'], 'leer: aus dem Titel');
        foreach ([
            'Umlaut' => [['id' => $about, 'slugs' => ['en' => 'über']]],
            'andere Sprache' => [['id' => $about, 'slugs' => ['fr' => 'a']]],
            'keine Liste' => [['id' => $about, 'slugs' => 'a']],
            'doppelt' => [['id' => $about, 'slugs' => ['en' => 'a']], ['id' => $home, 'slugs' => ['en' => 'a']]],
            'Adresse einer Sprache' => [['id' => $about, 'slug' => 'en']],
        ] as $why => $pages) {
            $this->assertSame(400, $this->call('PATCH', '/admin/website', ['pages' => $pages])->status, $why);
        }

        // Kurze Adressen; Sprache wieder aus: alles nur noch auf Deutsch.
        $this->ok('POST', '/admin/website/entry');
        $this->assertStringContainsString('hreflang="en" href="https://example.org/en/our-history"', $site->render('en/our-history')['html']);
        $this->host->rules = 'outdated';
        $this->assertStringContainsString('hreflang="en" href="https://example.org/?page=en/our-history"', $site->render('en/our-history')['html'], 'Regeln einer älteren Version kennen keine Sprachen');
        $this->app->cache->delete('website_short_checked');
        $site->statusItem();
        $this->assertSame('installed', $this->host->rules, 'einmal am Tag ersetzt');
        $this->app->settings->set('languages', 'de');
        $this->assertSame(404, $site->render('en/our-history')['status']);
        $this->assertStringNotContainsString('hreflang', $site->render('ueber-uns')['html']);
        $this->ok('PATCH', '/admin/website', ['pages' => [['id' => $about]]]);
        $this->app->settings->set('languages', 'de,en');
        $this->assertSame(200, $site->render('en/our-history')['status'], 'die Adresse bleibt für später');
    }

    public function testSlug(): void
    {
        $this->assertSame('ueber-uns', Slug::from('Über uns'));
        $this->assertSame('strasse-7', Slug::from('  Straße / 7! '));
        $this->assertSame('', Slug::from('!?'));
        $this->assertSame(60, strlen(Slug::from(str_repeat('a', 80))));
        $this->assertTrue(Slug::valid('a-1'));
        foreach (['', '-a', 'a-', 'a--b', 'A', "a\n", 'a.b'] as $bad) {
            $this->assertFalse(Slug::valid($bad), json_encode($bad) ?: '');
        }
    }

    public function testSearchEngines(): void
    {
        $home = $this->page('Willkommen');
        $history = $this->page('Geschichte');
        $group = $this->ok('POST', '/office-groups', ['title' => 'Vorstand']);
        $office = $this->ok('POST', '/offices', ['title' => 'Kassierer', 'group_id' => $group['id'] ?? null]);
        $officeId = $office['id'] ?? $this->app->db->scalar('SELECT MAX(id) FROM {offices}');
        $board = (int) $this->ok('POST', '/pages', ['title' => 'Vorstand', 'audience' => 'public', 'blocks' => [['type' => 'contacts', 'title' => 'Vorstand', 'office_ids' => [(int) $officeId]]]])['id'];
        $pages = static fn (?bool $history_, ?bool $board_): array => ['home_page_id' => $home, 'pages' => [['id' => $home], ['id' => $history, 'index' => $history_], ['id' => $board, 'index' => $board_]]];
        $noindex = fn (string $slug): bool => str_contains($this->app->website()->render($slug)['html'], '<meta name="robots" content="noindex">');

        $d = $this->ok('PATCH', '/admin/website', $pages(null, null));
        $this->assertSame([true, true, false], array_column($d['site_pages'], 'indexed'), 'mit Ansprechpartnern von selbst nicht');
        $this->assertSame([null, null, null], array_column($d['site_pages'], 'index'));
        $this->assertSame([false, true], [$noindex('geschichte'), $noindex('vorstand')]);
        $this->assertStringContainsString('rel="canonical"', $this->app->website()->render('geschichte')['html']);

        $d = $this->ok('PATCH', '/admin/website', $pages(false, true));
        $this->assertSame([true, false, true], array_column($d['site_pages'], 'indexed'));
        $this->assertSame([true, false], [$noindex('geschichte'), $noindex('vorstand')]);
        // Anderes ändern lässt die Wahl stehen
        $d = $this->ok('PATCH', '/admin/website', ['home_page_id' => $home]);
        $this->assertSame([null, false, true], array_column($d['site_pages'], 'index'));
    }

    public function testHeaderImage(): void
    {
        $upload = function (): string {
            ob_start();
            imagepng(imagecreatetruecolor(4, 3) ?: throw new \RuntimeException());
            return (string) $this->ok('POST', '/rich-images', ['file' => ['name' => 'kopf.png', 'data' => base64_encode((string) ob_get_clean())]])['uid'];
        };
        $status = fn (string $uid): int => $this->app->richImages()->forDelivery(null, $uid)['status'];
        $home = $this->page('Willkommen');
        $history = $this->page('Geschichte');
        $uid = $upload();
        $this->assertSame(401, $status($uid), 'erst nach dem Speichern öffentlich');
        $d = $this->ok('PATCH', '/admin/website', ['home_page_id' => $home, 'pages' => [['id' => $history]], 'header_image' => $uid]);
        $this->assertSame([$uid, 4, 3], [$d['header_image']['uid'], $d['header_image']['width'], $d['header_image']['height']]);
        $this->assertSame(200, $status($uid));
        $this->assertStringContainsString('<div class="site-hero"><img src="' . $d['header_image']['url'] . '"', $this->app->website()->render()['html']);
        $this->assertStringNotContainsString('site-hero', $this->app->website()->render('geschichte')['html'], 'nur auf der Startseite');

        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['header_image' => str_repeat('a', 32)])->status);
        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['header_image' => 'x'])->status);
        $this->ok('PATCH', '/admin/website', ['home_page_id' => $home]);
        $this->assertSame(200, $status($uid), 'ohne Angabe bleibt es');
        $next = $upload();
        $this->ok('PATCH', '/admin/website', ['header_image' => $next]);
        $this->assertNull($this->app->richImages()->repository()->find($uid), 'ersetzt: gelöscht');
        $this->app->features()->update(['website' => false]);
        $this->assertSame(401, $status($next), 'Bereich aus: nicht mehr öffentlich');
        $this->app->features()->update(['website' => true]);
        $this->assertNull($this->ok('PATCH', '/admin/website', ['header_image' => null])['header_image']);
        $this->assertNull($this->app->richImages()->repository()->find($next));
    }

    public function testEntryAndStatus(): void
    {
        $d = $this->ok('GET', '/admin/website');
        $this->assertSame('missing', $d['entry']['state']);
        $this->assertSame('warn', $this->app->website()->statusItem()['level'] ?? null);
        $this->assertSame('installed', $this->ok('POST', '/admin/website/entry')['entry']['state']);
        $this->assertSame(409, $this->call('POST', '/admin/website/entry')->status, 'nicht zweimal');
        $this->assertStringContainsString('noch keine Startseite', $this->app->website()->statusItem()['text'] ?? '');
        $page = $this->ok('POST', '/pages', ['title' => 'Start', 'audience' => 'public', 'body' => '<p>Hallo</p>']);
        $this->ok('PATCH', '/admin/website', ['home_page_id' => $page['id']]);
        $this->assertSame('ok', $this->app->website()->statusItem()['level'] ?? null);
        $this->assertContains('website', array_column($this->app->status()->report()['items'], 'key'));

        $this->host->state = 'occupied';
        $this->host->file = 'index.html';
        $this->assertStringContainsString('index.html', $this->ok('GET', '/admin/website')['entry']['message']);
        $this->assertSame(409, $this->call('POST', '/admin/website/entry')->status, 'fremde Startseite nie ersetzen');
        $this->host->state = 'root';
        $this->assertSame('error', $this->app->website()->statusItem()['level'] ?? null);

        $this->app->features()->update(['website' => false]);
        $this->assertNull($this->app->website()->statusItem(), 'Bereich aus: nichts auf der Statusseite');
    }

    public function testFormatting(): void
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('2026-11-13 12:00:00', $tz);
        $this->assertSame([[1, 'Tag'], [0, 'Stunden']], BlockHtml::remaining($now, new \DateTimeImmutable('2026-11-14 12:00:00', $tz)));
        $this->assertSame([[2, 'Stunden'], [1, 'Minute']], BlockHtml::remaining($now, new \DateTimeImmutable('2026-11-13 14:01:00', $tz)));
        $this->assertSame([[5, 'Minuten'], [30, 'Sekunden']], BlockHtml::remaining($now, new \DateTimeImmutable('2026-11-13 12:05:30', $tz)));
        $later = new \DateTimeImmutable('2026-11-16 12:05:00', $tz);
        $this->assertSame([[3, 'Tage'], [5, 'Minuten']], BlockHtml::remaining($now, $later, ['day', 'hour', 'minute']), 'gewählt, Null ausgeblendet');
        $this->assertSame([[72, 'Stunden'], [5, 'Minuten']], BlockHtml::remaining($now, $later, ['hour', 'minute']), 'größte nimmt den Rest auf');
        $this->assertSame([[2, 'Stunden'], [1, 'Minute']], BlockHtml::remaining($now, new \DateTimeImmutable('2026-11-13 14:01:00', $tz), ['day']), 'alles null: automatisch');
        $this->assertSame('Sa., 26. Juni 2027 · 19:00–23:00 Uhr', BlockHtml::eventWhen(['start_date' => '2027-06-26', 'start_time' => '19:00', 'end_date' => null, 'end_time' => '23:00', 'all_day' => false]));
        $this->assertSame('25.–28. Juni 2027', BlockHtml::eventWhen(['start_date' => '2027-06-25', 'start_time' => null, 'end_date' => '2027-06-28', 'end_time' => null, 'all_day' => true]));
        $this->assertSame('30. Juni–2. Juli 2027', BlockHtml::eventWhen(['start_date' => '2027-06-30', 'start_time' => null, 'end_date' => '2027-07-02', 'end_time' => null, 'all_day' => true]));
        $this->assertContains('website', Features::keys());
    }
}
