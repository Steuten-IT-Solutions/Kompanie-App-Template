<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\Blocks\Blocks;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Infra\ArrayCache;
use KompanieApp\Core\Infra\RemoteNewsSource;
use KompanieApp\Core\Tests\Support\FakeHttpClient;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FakeWebsiteHost;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\MemorySettings;
use KompanieApp\Core\Tests\Support\TestApp;
use KompanieApp\Core\Website\SiteAreas;
use PHPUnit\Framework\TestCase;

/**
 * News and public events as pages of the website (SiteAreas), only what guests see in the App; block „Neueste Beiträge“
 * (news) for pages.
 */
final class WebsiteAreasTest extends TestCase
{
    private const SITE = 'https://example.org/?page=';
    private FakeUsers $users;
    private FakeWebsiteHost $host;
    private FixedClock $clock;
    private App $app;
    private int $admin;
    private int $home;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->host = new FakeWebsiteHost();
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-11-13 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->start(TestApp::create(TestApp::connection(), $this->users, ['name' => 'Testkompanie'], clock: $this->clock, websiteHost: $this->host));
        $this->ok('PATCH', '/admin/settings', ['news_source' => 'app']);
    }

    /** Website with home page, news and events in the menu. */
    private function start(App $app): void
    {
        $this->app = $app;
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->users->current = $this->admin;
        $app->settingsService()->update(['legal_imprint_url' => 'https://example.org/impressum', 'legal_privacy_url' => 'https://example.org/datenschutz']);
        $this->home = (int) $this->ok('POST', '/pages', ['title' => 'Willkommen', 'audience' => 'public', 'body' => '<p>Hallo</p>'])['id'];
    }

    private function areas(): array
    {
        return $this->ok('PATCH', '/admin/website', ['home_page_id' => $this->home, 'pages' => [['id' => $this->home], ['id' => SiteAreas::NEWS, 'menu' => true], ['id' => SiteAreas::EVENTS, 'menu' => true]]]);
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

    private function news(string $title, string $text = 'Text', array $more = []): int
    {
        $this->clock->at = $this->clock->at?->modify('+1 minute');
        return (int) $this->ok('POST', '/news', ['title' => $title, 'blocks' => [['id' => 'a1', 'type' => 'text', 'html' => '<p>' . $text . '</p>'], ...$more]])['id'];
    }

    private function html(string $path, array $query = []): string
    {
        $res = $this->app->website()->render($path, $query);
        $this->assertSame(200, $res['status'], $path);
        return $res['html'];
    }

    public function testChosenInTheAdministration(): void
    {
        $d = $this->ok('GET', '/admin/website');
        $this->assertSame([
            ['id' => -1, 'kind' => 'news', 'title' => 'Aktuelles', 'visible' => true],
            ['id' => -2, 'kind' => 'events', 'title' => 'Termine', 'visible' => true],
            ['id' => -3, 'kind' => 'gallery', 'title' => 'Galerie', 'visible' => false],
            ['id' => -4, 'kind' => 'contact', 'title' => 'Kontakt', 'visible' => false],
        ], $d['areas']);
        $d = $this->areas();
        $this->assertSame(['page', 'news', 'events'], array_column($d['site_pages'], 'kind'));
        $this->assertSame(['willkommen', 'aktuelles', 'termine'], array_column($d['site_pages'], 'slug'));
        $this->assertSame([true, true, true], array_column($d['site_pages'], 'public'));
        $this->assertSame(['Willkommen'], array_column($d['pages'], 'title'), 'Startseite und Impressum bleiben eigene Seiten');
        foreach ([['home_page_id' => -1], ['imprint_page_id' => -2], ['privacy_page_id' => -1], ['pages' => [['id' => -3]]], ['pages' => [['id' => -9]]]] as $bad) {
            $this->assertSame(400, $this->call('PATCH', '/admin/website', $bad)->status, json_encode($bad) ?: '');
        }

        // Eigene Adresse, nicht im Menü
        $this->ok('PATCH', '/admin/website', ['pages' => [['id' => $this->home], ['id' => -1, 'slug' => 'neues', 'menu' => false]]]);
        $this->assertStringContainsString('<h1 class="site-title">Aktuelles</h1>', $this->html('neues'));
        $this->assertStringNotContainsString('?page=neues">', $this->html(''));
        $this->assertSame(404, $this->app->website()->render('termine')['status'], 'nicht gewählt');
    }

    public function testNewsListAndPosts(): void
    {
        $this->areas();
        $this->assertStringContainsString('Noch keine Beiträge.', $this->html('aktuelles'));
        $first = $this->news('Schützenfest & Kirmes', 'Am <b>Samstag</b> geht es los.', [
            ['type' => 'text', 'audience' => 'members', 'html' => '<p>Geheimer Treffpunkt</p>'],
        ]);
        $html = $this->html('aktuelles');
        $address = self::SITE . 'aktuelles/' . $first . '-schuetzenfest-kirmes';
        $this->assertStringContainsString('<h2><a href="' . $address . '">Schützenfest &amp; Kirmes</a></h2><p class="site-date"><time datetime="2026-11-13">13. November 2026</time></p><p>Am Samstag geht es los.</p>', $html);
        $this->assertStringContainsString('aria-current="page">Aktuelles</a>', $html);
        $this->assertStringNotContainsString('Geheimer Treffpunkt', $html);

        $html = $this->html('aktuelles/' . $first . '-schuetzenfest-kirmes');
        $this->assertStringContainsString('<title>Schützenfest &amp; Kirmes – Testkompanie</title>', $html);
        $this->assertStringContainsString('Am <b>Samstag</b> geht es los.', $html);
        $this->assertStringNotContainsString('Geheimer Treffpunkt', $html, 'wie für Gäste, auch wenn ein Admin angemeldet ist');
        $this->assertStringContainsString('<link rel="canonical" href="' . $address . '">', $html);
        $this->assertStringContainsString('<a href="' . self::SITE . 'aktuelles">Alle Beiträge</a>', $html);
        $this->assertStringContainsString('aria-current="page">Aktuelles</a>', $html, 'im Menü bleibt der Bereich markiert');
        $this->assertStringNotContainsString('noindex', $html);

        // Nur die Nummer zählt: alter oder fehlender Titel führt zur richtigen Adresse.
        $this->ok('PATCH', '/news/' . $first, ['title' => 'Kirmes']);
        foreach (['-schuetzenfest-kirmes', '', '-'] as $old) {
            $res = $this->app->website()->render('aktuelles/' . $first . $old);
            $this->assertSame([301, self::SITE . 'aktuelles/' . $first . '-kirmes'], [$res['status'], $res['location']], $old);
        }
        foreach (['aktuelles/999', 'aktuelles/0', 'aktuelles/x', 'aktuelles/' . $first . '-kirmes/mehr', 'termine/' . $first . '-kirmes', 'willkommen/' . $first, $first . '-kirmes'] as $path) {
            $this->assertSame(404, $this->app->website()->render($path)['status'], $path);
        }
        $this->assertSame(200, $this->call('DELETE', '/news/' . $first)->status);
        $this->assertSame(404, $this->app->website()->render('aktuelles/' . $first . '-kirmes')['status'], 'gelöscht');
    }

    public function testFurtherPagesOfTheList(): void
    {
        $this->areas();
        for ($i = 1; $i <= 12; $i++) {
            $this->news('Beitrag ' . $i . '.');
        }
        $html = $this->html('aktuelles');
        $this->assertSame(10, substr_count($html, '<h2><a '));
        $this->assertStringContainsString('Beitrag 12.', $html);
        $this->assertStringNotContainsString('Beitrag 2.', $html);
        $this->assertStringContainsString('rel="next" href="' . self::SITE . 'aktuelles&amp;seite=2">Ältere Beiträge</a>', $html);
        $this->assertStringNotContainsString('Neuere Beiträge', $html);
        $html = $this->html('aktuelles', ['seite' => '2']);
        $this->assertSame(2, substr_count($html, '<h2><a '));
        $this->assertStringContainsString('rel="prev" href="' . self::SITE . 'aktuelles">Neuere Beiträge</a>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="' . self::SITE . 'aktuelles&amp;seite=2">', $html);
        foreach (['3', '0', '-1', 'x', ['1'], '99999999999999999999'] as $page) {
            $this->assertSame(404, $this->app->website()->render('aktuelles', ['seite' => $page])['status'], json_encode($page) ?: '');
        }
        $this->host->short = true;
        $this->ok('POST', '/admin/website/entry');
        $this->assertStringContainsString('href="https://example.org/aktuelles?seite=2"', $this->html('aktuelles'));
    }

    public function testPostsWithPeopleNotForSearchEngines(): void
    {
        $this->areas();
        $group = $this->ok('POST', '/office-groups', ['title' => 'Vorstand']);
        $office = $this->ok('POST', '/offices', ['title' => 'Kassierer', 'group_id' => $group['id'] ?? null]);
        $id = $this->news('Neuer Vorstand', 'Text', [['type' => 'contacts', 'title' => 'Vorstand', 'office_ids' => [(int) ($office['id'] ?? $this->app->db->scalar('SELECT MAX(id) FROM {offices}'))]]]);
        $this->assertStringContainsString('content="noindex"', $this->html('aktuelles/' . $id . '-neuer-vorstand'));
        $this->assertStringNotContainsString('noindex', $this->html('aktuelles'));
        $this->ok('PATCH', '/admin/website', ['pages' => [['id' => $this->home], ['id' => -1, 'index' => false]]]);
        $this->assertStringContainsString('content="noindex"', $this->html('aktuelles'));
        $this->assertStringContainsString('content="noindex"', $this->html('aktuelles/' . $this->news('Fest') . '-fest'), 'gilt auch für die Beiträge');
    }

    public function testEvents(): void
    {
        $this->areas();
        $this->assertStringContainsString('Zurzeit steht nichts an.', $this->html('termine'));
        $over = (int) $this->ok('POST', '/events', ['title' => 'Vorbei', 'start_date' => '2026-02-01'])['id'];
        $fest = (int) $this->ok('POST', '/events', ['title' => 'Schützenfest', 'start_date' => '2027-06-12', 'start_time' => '19:00', 'end_date' => '2027-06-13', 'end_time' => '01:00', 'location' => 'Zelt, Am Rhein', 'description' => "Mit Musik;\nSpeis & Trank", 'url' => 'https://example.org/fest'])['id'];
        $html = $this->html('termine');
        $address = self::SITE . 'termine/' . $fest . '-schuetzenfest';
        $this->assertStringContainsString('<strong><a href="' . $address . '">Schützenfest</a></strong><span class="muted"> · Zelt, Am Rhein</span>', $html);
        $this->assertStringNotContainsString('Vorbei', $html);

        $html = $this->html('termine/' . $fest . '-schuetzenfest');
        $this->assertStringContainsString('Speis &amp; Trank', $html);
        $this->assertStringContainsString('Zelt, Am Rhein · <a href="https://', $html);
        $this->assertStringContainsString('<a class="site-btn" href="' . $address . '&amp;ics=1">In den Kalender eintragen</a><a class="site-btn site-btn-secondary" href="https://example.org/fest"', $html);
        $this->assertStringContainsString('<a href="' . self::SITE . 'termine">Alle Termine</a>', $html);
        $res = $this->app->website()->render('termine/' . $fest);
        $this->assertSame([301, $address], [$res['status'], $res['location']]);

        $res = $this->app->website()->render('termine/' . $fest . '-schuetzenfest', ['ics' => '1']);
        $this->assertSame([200, 'text/calendar; charset=utf-8', $fest . '-schuetzenfest.ics'], [$res['status'], $res['type'] ?? null, $res['file'] ?? null]);
        $ics = str_replace("\r\n ", '', $res['html']);
        foreach (['BEGIN:VCALENDAR', 'UID:' . $fest . '@example.org', 'DTSTART:20270612T170000Z', 'DTEND:20270612T230000Z', 'SUMMARY:Schützenfest', 'LOCATION:Zelt\, Am Rhein', 'DESCRIPTION:Mit Musik\;\nSpeis & Trank', 'URL:' . $address, 'END:VCALENDAR'] as $line) {
            $this->assertStringContainsString($line . "\r\n", $ics);
        }

        // Vergangene Termine: die Adresse bleibt, aber nichts mehr für den Kalender.
        $html = $this->html('termine/' . $over . '-vorbei');
        $this->assertStringContainsString('Dieser Termin ist vorbei.', $html);
        $this->assertStringNotContainsString('In den Kalender eintragen', $html);
    }

    public function testOnlyWhatGuestsSee(): void
    {
        $this->areas();
        $id = $this->news('Fest');
        $caps = $this->app->roles()->find(Roles::GUEST)['capabilities'] ?? [];
        $this->app->roles()->update(Roles::GUEST, ['capabilities' => array_values(array_diff($caps, ['view_news', 'view_events']))]);
        $d = $this->ok('GET', '/admin/website');
        $this->assertSame([false, false, false, false], array_column($d['areas'], 'visible'));
        $this->assertSame([true, false, false], array_column($d['site_pages'], 'public'), 'die Verwaltung sagt, was fehlt');
        foreach (['aktuelles', 'aktuelles/' . $id . '-fest', 'termine'] as $path) {
            $this->assertSame(404, $this->app->website()->render($path)['status'], $path);
        }
        $this->assertStringNotContainsString('Aktuelles', $this->html(''), 'auch nicht im Menü');
        $res = $this->call('PATCH', '/admin/website', ['pages' => [['id' => $this->home]]]);
        $this->assertSame(200, $res->status);
        $this->assertSame(400, $this->call('PATCH', '/admin/website', ['pages' => [['id' => $this->home], ['id' => -1]]])->status, 'neu erst, wenn Gäste sie sehen');

        $this->app->roles()->update(Roles::GUEST, ['capabilities' => $caps]);
        $this->areas();
        $this->app->features()->update(['news' => false]);
        $this->assertSame(404, $this->app->website()->render('aktuelles')['status'], 'Bereich aus');
        $this->assertSame(200, $this->app->website()->render('termine')['status']);
    }

    public function testBeforeImprintNothing(): void
    {
        $this->areas();
        $id = $this->news('Fest');
        $this->app->settingsService()->update(['legal_imprint_url' => '']);
        foreach (['aktuelles', 'aktuelles/' . $id . '-fest', 'termine'] as $path) {
            $this->assertSame(404, $this->app->website()->render($path)['status'], $path);
        }
    }

    public function testFurtherLanguages(): void
    {
        $this->app->settings->set('languages', 'de,en');
        $this->ok('PATCH', '/pages/' . $this->home, ['translations' => ['en' => ['title' => 'Welcome']]]);
        $d = $this->areas();
        $versions = array_map(static fn (array $p): array => (array) $p['versions'], $d['site_pages']);
        $this->assertSame(['title' => 'News', 'slug' => 'news', 'url' => self::SITE . 'en/news', 'partly' => false], $versions[1]['en'], 'übersetzt sich von selbst');
        $this->assertSame('events', $versions[2]['en']['slug']);
        $fest = $this->news('Schützenfest', 'Wir feiern.');
        $only = $this->news('Nur deutsch', 'Kein Englisch.');
        $this->ok('PATCH', '/news/' . $fest, ['translations' => ['en' => ['title' => 'Shooting festival', 'blocks' => ['a1' => ['html' => '<p>We celebrate.</p>']]]]]);

        $html = $this->html('en/news');
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('<a href="' . self::SITE . 'en/news/' . $fest . '-shooting-festival">Shooting festival</a>', $html);
        $this->assertStringContainsString('hreflang="de" href="' . self::SITE . 'aktuelles"', $html);
        $res = $this->app->website()->render('en/news/' . $fest . '-schuetzenfest');
        $this->assertSame([301, self::SITE . 'en/news/' . $fest . '-shooting-festival'], [$res['status'], $res['location']]);

        $html = $this->html('en/news/' . $fest . '-shooting-festival');
        $this->assertStringContainsString('We celebrate.', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="de" href="' . self::SITE . 'aktuelles/' . $fest . '-schuetzenfest">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="' . self::SITE . 'en/news/' . $fest . '-shooting-festival">', $html);
        $this->assertStringContainsString('<a class="site-lang" href="' . self::SITE . 'en/news/' . $fest . '-shooting-festival" lang="en"', $this->html('aktuelles/' . $fest . '-schuetzenfest'));

        // Ohne Übersetzung: deutsch mit Hinweis, für Suchmaschinen zählt die deutsche Adresse.
        $html = $this->html('en/news/' . $only . '-nur-deutsch');
        $this->assertStringContainsString('Only available in German', $html);
        $this->assertStringContainsString('Kein Englisch.', $html);
        $this->assertStringContainsString('<link rel="canonical" href="' . self::SITE . 'aktuelles/' . $only . '-nur-deutsch">', $html);
        $this->assertStringNotContainsString('rel="alternate"', $html);
    }

    public function testNewsFromAnotherWebsite(): void
    {
        $post = ['id' => 7, 'title' => ['rendered' => 'Fest &amp; Feier'], 'date_gmt' => '2026-05-01T10:00:00', 'excerpt' => ['rendered' => '<p>Kurz</p>'], 'link' => 'https://verein.example/fest',
            '_embedded' => ['wp:featuredmedia' => [['source_url' => 'https://verein.example/bild.jpg']]]];
        $http = new FakeHttpClient(static fn (): array => ['status' => 200, 'body' => (string) json_encode([$post]), 'headers' => ['X-WP-TotalPages' => '1']]);
        $settings = new MemorySettings(['news_source' => 'wordpress', 'news_url' => 'https://verein.example/']);
        $this->users = new FakeUsers();
        $this->start(TestApp::create(TestApp::connection(), $this->users, ['name' => 'Testkompanie'], $http, settings: $settings, clock: $this->clock, news: new RemoteNewsSource($settings, $http, new ArrayCache()), websiteHost: $this->host));
        $this->areas();
        $html = $this->html('aktuelles');
        $this->assertStringContainsString('<a href="https://verein.example/fest" target="_blank" rel="noopener noreferrer">Fest &amp; Feier</a>', $html);
        $this->assertStringNotContainsString('bild.jpg', $html, 'nichts von fremden Servern laden');
        $this->assertSame(404, $this->app->website()->render('aktuelles/7-fest-feier')['status']);

        $http->handler = static fn () => throw new \RuntimeException('Zeitüberschreitung');
        $settings->set('news_url', 'https://kaputt.example/');
        $this->assertStringContainsString('Die Beiträge sind gerade nicht erreichbar.', $this->html('aktuelles'));
    }

    public function testBlockAndLinks(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $ids[$i] = $this->news('Beitrag ' . $i, 'Text ' . $i);
        }
        $event = (int) $this->ok('POST', '/events', ['title' => 'Kirmes', 'start_date' => '2027-06-12'])['id'];
        $this->ok('PATCH', '/pages/' . $this->home, ['blocks' => [
            ['type' => 'news', 'title' => 'Neues', 'count' => 2],
            ['type' => 'events', 'title' => 'Demnächst'],
            ['type' => 'button', 'label' => 'Alles Neue', 'url' => '#/news'],
            ['type' => 'button', 'label' => 'Kirmes', 'url' => '#/termine/termin/' . $event],
            ['type' => 'button', 'label' => 'Erster Beitrag', 'url' => '#/news/' . $ids[1]],
        ]]);
        $block = $this->ok('GET', '/pages/' . $this->home, [], null)['blocks'][0];
        $this->assertSame(['Neues', 2, ['Beitrag 4', 'Beitrag 3']], [$block['title'], $block['count'], array_column($block['news'], 'title')], 'neueste zuerst');
        $this->assertSame(['id', 'title', 'date', 'excerpt', 'image', 'link'], array_keys($block['news'][0]));
        $this->assertStringStartsWith("Neues\n13.11.2026: Beitrag 4\n13.11.2026: Beitrag 3", $this->app->blocks()->plain(Blocks::decode($this->app->db->scalar('SELECT blocks FROM {app_pages}'), ''), false));

        // Solange die Bereiche nicht auf der Webseite sind, führt alles in die App.
        $this->ok('PATCH', '/admin/website', ['home_page_id' => $this->home]);
        $html = $this->html('');
        $this->assertStringContainsString('<a href="https://example.org/app/#/news/' . $ids[4] . '">Beitrag 4</a>', $html);
        $this->assertStringContainsString('href="https://example.org/app/#/termine/termin/' . $event . '"', $html);
        $this->areas();
        $html = $this->html('');
        $this->assertStringContainsString('<a href="' . self::SITE . 'aktuelles/' . $ids[4] . '-beitrag-4">Beitrag 4</a>', $html);
        $this->assertStringContainsString('<a href="' . self::SITE . 'termine/' . $event . '-kirmes">Kirmes</a>', $html);
        $this->assertStringContainsString('href="' . self::SITE . 'aktuelles"', $html);
        $this->assertStringNotContainsString('example.org/app/#/news', $html);
        $this->assertStringNotContainsString('example.org/app/#/termine', $html);
        foreach (['termine/' . $event, 'aktuelles/' . $ids[1]] as $path) {
            $this->assertStringContainsString('href="' . self::SITE . $path, $html, $path);
        }

        foreach ([['count' => 11], ['count' => 0], ['count' => 'viele'], ['title' => str_repeat('x', 101)]] as $bad) {
            $this->assertSame(400, $this->call('POST', '/pages', ['title' => 'X', 'blocks' => [['type' => 'news'] + $bad]])->status, json_encode($bad) ?: '');
        }
        $this->app->features()->update(['news' => false]);
        $this->assertNotContains('news', array_column($this->ok('GET', '/pages/' . $this->home, [], null)['blocks'], 'type'), 'Bereich aus: Block fällt weg');
        $this->assertSame([], $this->ok('GET', '/pages/' . $this->home)['blocks'][0]['news']);
    }

    /** Albums open on the website, with public pictures only; the list of all albums only if it was chosen. */
    public function testAlbums(): void
    {
        $this->ok('PATCH', '/admin/settings', ['gallery_source' => 'server', 'gallery_store' => 'server']);
        $img = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($img);
        $file = ['name' => 'bild.jpg', 'data' => base64_encode((string) ob_get_clean())];
        $add = fn (int $album, bool $intern = false) => $this->ok('POST', "/admin/gallery/albums/$album/photos", ['file' => $file, 'intern' => $intern]);
        $id = (int) $this->ok('POST', '/admin/gallery/albums', ['title' => 'Schützenfest', 'year' => 2026])['id'];
        $add($id);
        $add($id);
        $add($id, true);
        $members = (int) $this->ok('POST', '/admin/gallery/albums', ['title' => 'Nur intern', 'year' => 2026])['id'];
        $add($members, true);
        $photos = $this->app->gallery()->album($id, true)['photos'] ?? [];
        $public = array_values(array_column(array_filter($photos, static fn (array $p): bool => !$p['intern']), 'id'));
        $intern = array_values(array_column(array_filter($photos, static fn (array $p): bool => $p['intern']), 'id'))[0];
        $this->ok('PATCH', '/pages/' . $this->home, ['title' => 'Willkommen', 'audience' => 'public', 'blocks' => [
            ['type' => 'album', 'album_id' => $id, 'count' => 2],
            ['type' => 'button', 'label' => 'Bild', 'url' => "#/galerie/$id/bild/{$public[1]}"],
            ['type' => 'button', 'label' => 'Intern', 'url' => '#/galerie/' . $members],
            ['type' => 'button', 'label' => 'Alle', 'url' => '#/galerie'],
        ]]);

        // Die Galerie steht nicht auf der Webseite: einzelne Alben gehen trotzdem auf, die Liste gibt es nicht.
        $this->ok('PATCH', '/admin/website', ['home_page_id' => $this->home]);
        $path = "galerie/$id-schuetzenfest";
        $html = $this->html('');
        $this->assertStringContainsString('<a class="block-album-grid" href="' . self::SITE . $path . '"', $html);
        $this->assertStringContainsString('href="' . self::SITE . $path . '&amp;bild=' . $public[1] . '"', $html);
        $this->assertStringContainsString("href=\"https://example.org/app/#/galerie/$members\"", $html, 'nur für Mitglieder: weiter in die App');
        $this->assertStringContainsString('href="https://example.org/app/#/galerie"', $html);
        $this->assertSame(404, $this->app->website()->render('galerie')['status']);
        $html = $this->html($path);
        $this->assertSame(2, substr_count($html, 'loading="lazy"'), 'nur öffentliche Bilder');
        $this->assertStringContainsString('noindex', $html, 'Bilder zeigen Personen');
        $this->assertStringNotContainsString('Alle Alben', $html);
        $this->assertSame(['status' => 301, 'location' => self::SITE . $path . '&bild=' . $public[0]], array_intersect_key($this->app->website()->render("galerie/$id-alt", ['bild' => (string) $public[0]]), ['status' => 1, 'location' => 1]));

        // Einzelnes Bild mit Weiter und Zurück
        $first = $this->html($path, ['bild' => (string) $public[0]]);
        $this->assertStringContainsString('Bild 1 von 2', $first);
        $this->assertStringContainsString('rel="next" href="' . self::SITE . $path . '&amp;bild=' . $public[1] . '"', $first);
        $this->assertStringNotContainsString('rel="prev"', $first);
        foreach ([(string) $intern, '99999', 'x', ['1']] as $bad) {
            $this->assertSame(404, $this->app->website()->render($path, ['bild' => $bad])['status']);
        }
        $this->assertSame(404, $this->app->website()->render("galerie/$members-nur-intern")['status'], 'Album ohne öffentliche Bilder');

        // Als Seite gewählt: Liste mit Titelbild und Anzahl, für Suchmaschinen erst mit dem Häkchen
        $pages = [['id' => $this->home], ['id' => SiteAreas::GALLERY, 'menu' => true]];
        $d = $this->ok('PATCH', '/admin/website', ['pages' => $pages]);
        $this->assertSame([true, false], array_column($d['site_pages'], 'indexed'));
        $list = $this->html('galerie');
        $this->assertStringContainsString('<strong>Schützenfest</strong><span class="muted">2 Bilder</span>', $list);
        $this->assertStringNotContainsString('Nur intern', $list);
        $this->assertStringContainsString('noindex', $list);
        $this->assertStringContainsString('Alle Alben', $this->html($path));
        $this->assertStringContainsString('href="' . self::SITE . 'galerie"', $this->html(''));
        $pages[1]['index'] = true;
        $this->ok('PATCH', '/admin/website', ['pages' => $pages]);
        $this->assertStringNotContainsString('noindex', $this->html($path));
        $this->assertStringContainsString('noindex', $this->html($path, ['bild' => (string) $public[0]]), 'nur das Album');

        $this->app->features()->update(['gallery' => false]);
        $this->assertSame(404, $this->app->website()->render($path)['status'], 'Bereich aus');
    }
}
