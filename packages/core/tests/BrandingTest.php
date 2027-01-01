<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\BrandingService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Einstellungen → Aussehen (Domain\BrandingService, ADR 0011) */
final class BrandingTest extends TestCase
{
    private const PACKAGE = ['name' => 'Musterverein', 'greeting' => 'Moin, {name}', 'colors' => ['primary' => '#2E6B3F', 'accent' => '#d9a441']];
    private const PAGE = '<!doctype html><html><head><meta name="theme-color" content="#2e6b3f" /><meta name="apple-mobile-web-app-title" content="Musterverein" />'
        . '<meta name="description" content="Alt" /><link rel="apple-touch-icon" href="/app/icons/apple-touch-icon.png" />'
        . '<link rel="icon" type="image/png" href="/app/icons/favicon-32.png" /><title>Musterverein</title></head><body></body></html>';

    private FakeUsers $users;

    private function app(bool $own = true, bool $testCopy = false): App
    {
        $this->users = new FakeUsers();
        $app = TestApp::create(TestApp::connection(), $this->users, self::PACKAGE, ownBranding: $own, testCopy: $testCopy);
        $this->users->current = $this->users->add('admin', Roles::ADMIN);
        return $app;
    }

    /** @param array<string, mixed> $body */
    private function call(App $app, string $method, string $path = '/admin/branding', array $body = []): Response
    {
        return $app->api()->handle(new Request($method, $path, [], $body));
    }

    /** @return array<string, string> alle Bilder in den erwarteten Maßen */
    private static function images(): array
    {
        $out = [];
        foreach (BrandingService::IMAGES as $name => $size) {
            [$w, $h] = is_array($size) ? $size : [$size, $size];
            $img = imagecreatetruecolor($w, $h);
            ob_start();
            imagepng($img);
            $out[$name] = base64_encode((string) ob_get_clean());
        }
        return $out;
    }

    public function testWithoutOwnValuesThePackageApplies(): void
    {
        $app = $this->app();
        $data = $this->call($app, 'GET')->data;
        $this->assertNull($data['values']['name']);
        $this->assertSame(['name' => 'Musterverein', 'short_name' => 'Musterverein', 'description' => 'Die App der Musterverein', 'greeting' => 'Moin, {name}',
            'guest_welcome' => '', 'primary' => '#2e6b3f', 'accent' => '#d9a441', 'background' => null, 'font' => 'System'], $data['defaults']);
        $this->assertFalse($data['logo']['own']);
        $this->assertNull($app->api()->config()['branding']);
        $this->assertSame(self::PAGE, $app->branding()->applyToPage(self::PAGE));
        $this->assertNull($app->branding()->manifestIcons());
    }

    public function testOwnNameAndColorsApplyEverywhere(): void
    {
        $app = $this->app();
        $res = $this->call($app, 'PUT', body: ['name' => "  Neuer \"Verein\"\n", 'primary' => '#AA2244', 'font' => 'Oswald', 'greeting' => 'Moin, {name}']);
        $this->assertSame(200, $res->status, (string) json_encode($res->data));
        $this->assertSame('Neuer "Verein"', $res->data['values']['name']);
        $this->assertNull($res->data['values']['greeting'], 'wie im Paket = nicht gesetzt');
        $this->assertSame('Neuer "Verein"', $res->data['defaults']['short_name'], 'Kurzname folgt dem Namen');
        $this->assertSame('Musterverein', $res->data['defaults']['name'], 'Vorgabe bleibt der Name aus dem Paket');
        $this->assertSame('Neuer "Verein"', $app->config->name());
        $this->assertSame('Neuer "Verein"', $app->config->shortName());
        $this->assertSame('#aa2244', $app->config->primaryColor());
        $this->assertSame('#d9a441', $app->config->accentColor());

        $config = $app->api()->config()['branding'];
        $this->assertSame('Neuer "Verein"', $config['name']);
        $this->assertSame('#aa2244', $config['theme_color']);
        $this->assertNull($config['logo']);

        $html = $app->branding()->applyToPage(self::PAGE);
        $this->assertStringContainsString('<title>Neuer &quot;Verein&quot;</title>', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="#aa2244" />', $html);
        $this->assertStringContainsString('<meta name="apple-mobile-web-app-title" content="Neuer &quot;Verein&quot;" />', $html);
        $this->assertStringContainsString('html:root{--primary:#aa2244;', $html);
        $this->assertStringContainsString("--font-head:'Oswald'", $html);
        $this->assertStringContainsString('/app/icons/favicon-32.png', $html, 'ohne eigenes Logo das Symbol aus dem Paket');

        // Kurzname wie der alte Name ist eine eigene Angabe, nicht die Vorgabe
        $this->assertSame('Musterverein', $this->call($app, 'PUT', body: ['short_name' => 'Musterverein'])->data['values']['short_name']);
        $this->assertSame('Musterverein', $app->config->shortName());

        // Alles zurück: keine Einstellung bleibt übrig
        $this->call($app, 'PUT', body: ['name' => null, 'short_name' => '', 'primary' => null, 'font' => null]);
        $this->assertNull($app->settings->get(BrandingService::SETTING));
        $this->assertSame('Musterverein', $app->config->name());
    }

    public function testRejectsInvalidValues(): void
    {
        $app = $this->app();
        foreach ([
            ['name' => str_repeat('a', 81)], ['name' => ['x']], ['greeting' => 'Hallo'], ['primary' => 'red'], ['primary' => '#fff;}'], ['font' => 'Comic'],
            ['background' => '#111111'], ['translations' => ['xx' => ['greeting' => 'Hi, {name}']]], ['translations' => ['de' => ['greeting' => 'Hi, {name}']]],
            ['translations' => ['en' => ['greeting' => 'Hi']]],
        ] as $body) {
            $this->assertSame(400, $this->call($app, 'PUT', body: $body)->status, (string) json_encode($body));
        }
        $this->assertNull($app->settings->get(BrandingService::SETTING));
    }

    public function testTranslations(): void
    {
        $app = $this->app();
        $this->call($app, 'PUT', body: ['translations' => ['en' => ['greeting' => 'Hi, {name}', 'guest_welcome' => '']]]);
        $this->assertSame(['en' => ['greeting' => 'Hi, {name}']], $app->api()->config()['branding']['translations']);
        $this->call($app, 'PUT', body: ['translations' => ['en' => ['greeting' => '']]]);
        $this->assertNull($app->api()->config()['branding']);
    }

    public function testLogoReplacesAllIcons(): void
    {
        $app = $this->app();
        $images = self::images();
        $res = $this->call($app, 'PUT', '/admin/branding/logo', ['images' => $images]);
        $this->assertSame(200, $res->status, (string) json_encode($res->data));
        $version = $res->data['logo']['version'];
        $this->assertSame('https://example.org/app/marke/logo?v=' . $version, $res->data['logo']['url']);

        $out = $app->branding()->imageForDelivery('icon-192', $version);
        $this->assertSame(200, $out['status']);
        $this->assertSame('public, max-age=31536000, immutable', $out['headers']['Cache-Control']);
        $this->assertSame([192, 192], array_slice((array) getimagesizefromstring((string) ($out['body'] ?? '')), 0, 2));
        $this->assertStringContainsString('no-cache', $app->branding()->imageForDelivery('icon-192', 'alt')['headers']['Cache-Control']);
        $this->assertSame(404, $app->branding()->imageForDelivery('passwd', $version)['status']);

        $icons = $app->branding()->manifestIcons();
        $this->assertSame('https://example.org/app/marke/icon-maskable-512?v=' . $version, $icons[2]['src'] ?? null);
        $this->assertSame('maskable', $icons[2]['purpose'] ?? null);
        $html = $app->branding()->applyToPage(self::PAGE);
        $this->assertStringContainsString('href="https://example.org/app/marke/favicon-32?v=' . $version . '"', $html);
        $this->assertStringContainsString('href="https://example.org/app/marke/apple-touch-icon?v=' . $version . '"', $html);
        $this->assertStringContainsString('--brand-logo:url("https://example.org/app/marke/logo-small?v=' . $version . '");', $html);

        // Benachrichtigungen tragen das eigene Symbol
        $payload = (new \ReflectionMethod(PushService::class, 'json'))->invoke($app->push(), PushService::message('T', 'B', 'news'));
        $this->assertSame('https://example.org/app/marke/icon-192?v=' . $version, json_decode($payload, true)['icon'] ?? null);

        // Texte speichern lässt das Logo stehen
        $this->assertTrue($this->call($app, 'PUT', body: ['name' => 'Neu'])->data['logo']['own']);
        $this->assertFalse($this->call($app, 'DELETE', '/admin/branding/logo')->data['logo']['own']);
        $this->assertSame(404, $app->branding()->imageForDelivery('icon-192', $version)['status']);
        $this->assertSame('Neu', $app->config->name());
    }

    public function testRejectsIncompleteOrWrongImages(): void
    {
        $app = $this->app();
        $images = self::images();
        $missing = $images;
        unset($missing['favicon-32']);
        foreach ([null, [], $missing, $images + ['mehr' => $images['logo']], ['icon-192' => $images['icon-512']] + $images, ['logo' => base64_encode('<svg/>')] + $images] as $i => $bad) {
            $this->assertSame(400, $this->call($app, 'PUT', '/admin/branding/logo', ['images' => $bad])->status, "Fall $i");
        }
        $this->assertNull($app->branding()->imageUrl('logo'));
    }

    public function testTestSystemUsesMarkedIcons(): void
    {
        $app = $this->app(testCopy: true);
        $this->call($app, 'PUT', '/admin/branding/logo', ['images' => self::images()]);
        $this->assertStringContainsString('/marke/test-icon-192?v=', $app->branding()->manifestIcons()[0]['src'] ?? '');
        $this->assertStringContainsString('/marke/test-favicon-32?v=', $app->branding()->applyToPage(self::PAGE));
    }

    public function testIgnoresBrokenStoredValues(): void
    {
        $app = $this->app();
        $app->settings->set(BrandingService::SETTING, ['name' => ['x'], 'primary' => '#fff}</style>', 'font' => 'X', 'images' => '../x', 'translations' => 'x']);
        $this->assertSame([], $app->branding()->own());
        $this->assertSame('Musterverein', $app->config->name());
    }

    public function testOwnColorsForDarkMode(): void
    {
        $app = $this->app();
        $this->assertNull($this->call($app, 'GET')->data['dark']);
        $dark = ['primary' => '#1F4D2E', 'accent' => '#e0b050', 'background' => '#0d1210', 'card' => '#18211c', 'text' => '#f0f0ea'];
        $res = $this->call($app, 'PUT', body: ['dark' => $dark]);
        $this->assertSame(200, $res->status, (string) json_encode($res->data));
        $this->assertSame(['primary' => '#1f4d2e'] + $dark, $res->data['dark']);
        $html = $app->branding()->applyToPage(self::PAGE);
        $this->assertStringContainsString("html:root:where([data-theme='dark']){--primary:#1f4d2e;", $html);
        $this->assertStringContainsString('--bg:#0d1210;--card:#18211c;--ink:#f0f0ea;', $html);
        $this->assertStringContainsString('html:root{--primary:#2e6b3f;', $html, 'hell bleibt wie im Paket');

        // Andere Felder speichern lässt sie stehen; null stellt wieder auf automatisch
        $this->assertNotNull($this->call($app, 'PUT', body: ['name' => 'Neu'])->data['dark']);
        foreach ([['primary' => '#000000'], ['text' => 'red'] + $dark, ['background' => '#ffffff'] + $dark, ['text' => '#333333'] + $dark, 'x'] as $bad) {
            $this->assertSame(400, $this->call($app, 'PUT', body: ['dark' => $bad])->status, (string) json_encode($bad));
        }
        $this->assertNull($this->call($app, 'PUT', body: ['dark' => null])->data['dark']);
        $this->assertStringNotContainsString('#0d1210', $app->branding()->applyToPage(self::PAGE));
    }

    public function testPresetsRestoreNameColorsAndLogo(): void
    {
        $app = $this->app();
        $presets = '/admin/branding/presets';
        $this->assertSame([], $this->call($app, 'GET', $presets)->data['presets']);
        // Ohne eigene Angaben: Die Variante steht für das mitgelieferte Aussehen
        $res = $this->call($app, 'POST', $presets, ['name' => ' Wie  geliefert ']);
        $this->assertSame(201, $res->status, (string) json_encode($res->data));
        $this->assertSame('Wie geliefert', $res->data['presets'][0]['name']);
        $this->assertTrue($res->data['presets'][0]['active']);
        $this->assertNull($res->data['presets'][0]['icon']);
        $plain = $res->data['presets'][0]['id'];

        $dark = ['primary' => '#1f4d2e', 'accent' => '#e0b050', 'background' => '#0d1210', 'card' => '#18211c', 'text' => '#f0f0ea'];
        $this->call($app, 'PUT', body: ['name' => 'Fest', 'primary' => '#aa2244', 'dark' => $dark, 'translations' => ['en' => ['greeting' => 'Hi, {name}']]]);
        $version = $this->call($app, 'PUT', '/admin/branding/logo', ['images' => self::images()])->data['logo']['version'];
        $before = $this->call($app, 'GET')->data;
        $list = $this->call($app, 'POST', $presets, ['name' => 'Jubiläum'])->data['presets'];
        $this->assertSame([[false, 'Wie geliefert'], [true, 'Jubiläum']], array_map(static fn (array $p): array => [$p['active'], $p['name']], array_reverse($list)));
        $this->assertStringStartsWith('data:image/png;base64,', $list[0]['icon']);
        $party = $list[0]['id'];

        // Auswählen ersetzt alles, auch das Logo
        $data = $this->call($app, 'POST', "$presets/$plain/apply")->data;
        $this->assertNull($data['values']['name']);
        $this->assertNull($data['dark']);
        $this->assertFalse($data['logo']['own']);
        $this->assertNull($app->settings->get(BrandingService::SETTING));
        $this->assertSame(404, $app->branding()->imageForDelivery('logo', $version)['status']);

        // … und zurück: genau wie vorher, mit denselben Adressen der Bilder
        $this->assertEquals($before, $this->call($app, 'POST', "$presets/$party/apply")->data);
        $this->assertSame(200, $app->branding()->imageForDelivery('test-icon-512', $version)['status']);

        // Überschreiben, umbenennen, löschen
        $this->call($app, 'DELETE', '/admin/branding/logo');
        $this->assertFalse($this->call($app, 'GET', $presets)->data['presets'][0]['active']);
        $row = $this->call($app, 'PUT', "$presets/$party")->data['presets'][0];
        $this->assertTrue($row['active']);
        $this->assertNull($row['icon']);
        $this->assertSame(0, (int) $app->db->scalar('SELECT COUNT(*) FROM {brand_preset_images}'));
        $this->assertSame('jubiläum 2', $this->call($app, 'PATCH', "$presets/$party", ['name' => 'jubiläum 2'])->data['presets'][0]['name']);
        $this->assertCount(1, $this->call($app, 'DELETE', "$presets/$plain")->data['presets']);
        foreach ([['PATCH', ''], ['PUT', ''], ['DELETE', ''], ['POST', '/apply']] as [$method, $suffix]) {
            $this->assertSame(404, $this->call($app, $method, "$presets/$plain$suffix", ['name' => 'X'])->status, $method);
        }
        $this->assertSame('Fest', $app->config->name(), 'Löschen einer Variante ändert das Aussehen nicht');
    }

    public function testPresetNamesAndLimit(): void
    {
        $app = $this->app();
        foreach ([null, ' ', ['x'], str_repeat('a', 61)] as $name) {
            $this->assertSame(400, $this->call($app, 'POST', '/admin/branding/presets', ['name' => $name])->status);
        }
        for ($i = 1; $i <= 20; $i++) {
            $this->assertSame(201, $this->call($app, 'POST', '/admin/branding/presets', ['name' => "Variante $i"])->status);
        }
        $this->assertSame(400, $this->call($app, 'POST', '/admin/branding/presets', ['name' => 'Eine zu viel'])->status);
        $id = $this->call($app, 'GET', '/admin/branding/presets')->data['presets'][0]['id'];
        $this->assertSame(400, $this->call($app, 'PATCH', "/admin/branding/presets/$id", ['name' => 'VARIANTE 2'])->status, 'Name schon vergeben');
        $this->assertSame(200, $this->call($app, 'PATCH', "/admin/branding/presets/$id", ['name' => 'VARIANTE 1'])->status);
    }

    public function testBrokenPresetNeverBreaksTheApp(): void
    {
        $app = $this->app();
        $now = '2026-12-31 12:00:00';
        // Unvollständig aus einer Sicherung: ungültige Werte und fehlende Bilder zählen nicht
        $id = $app->db->insert('brand_presets', ['name' => 'Alt', 'data' => json_encode(['name' => 'Alt', 'primary' => 'red', 'images' => str_repeat('a', 16)]), 'created_at' => $now, 'updated_at' => $now]);
        $data = $this->call($app, 'POST', "/admin/branding/presets/$id/apply")->data;
        $this->assertSame('Alt', $data['values']['name']);
        $this->assertNull($data['values']['primary']);
        $this->assertFalse($data['logo']['own']);
    }

    public function testOnlyInStandaloneAndOnlyForAdmins(): void
    {
        $app = $this->app(own: false);
        $this->assertSame(404, $this->call($app, 'GET')->status);
        $this->assertSame(404, $this->call($app, 'PUT', body: ['name' => 'X'])->status);
        $this->assertSame(404, $this->call($app, 'POST', '/admin/branding/presets', ['name' => 'X'])->status);
        $app->settings->set(BrandingService::SETTING, ['name' => 'X']);
        $this->assertSame('Musterverein', $app->config->name());

        $app = $this->app();
        $this->users->current = $this->users->add('anna', Roles::MEMBER);
        foreach ([['GET', '/admin/branding'], ['PUT', '/admin/branding'], ['PUT', '/admin/branding/logo'], ['DELETE', '/admin/branding/logo'],
            ['GET', '/admin/branding/presets'], ['POST', '/admin/branding/presets'], ['PATCH', '/admin/branding/presets/1'], ['PUT', '/admin/branding/presets/1'], ['DELETE', '/admin/branding/presets/1'], ['POST', '/admin/branding/presets/1/apply']] as [$method, $path]) {
            $this->assertSame(403, $this->call($app, $method, $path)->status, "$method $path");
        }
    }
}
