<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\Sql\Connection;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\MemorySettings;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Gemeinsames Paket ohne Angaben einer Kompanie (config/neutral, ADR 0012): Sprache und Aussehen kommen aus der Installation. */
final class NeutralPackageTest extends TestCase
{
    private FakeUsers $users;
    private MemorySettings $settings;
    private Connection $db;
    private int $count = 0;

    protected function setUp(): void
    {
        $this->db = TestApp::connection();
        $this->users = new FakeUsers();
        $this->settings = new MemorySettings();
    }

    protected function tearDown(): void
    {
        I18n::setBase(I18n::SOURCE_LOCALE);
    }

    /** @param array<string, mixed>|null $config null = das neutrale Paket aus dem Repo */
    private function app(?array $config = null, bool $own = true): App
    {
        $config ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/neutral/kompanie.json'), true);
        $app = TestApp::create($this->db, $this->users, $config, settings: $this->settings, ownBranding: $own);
        $this->users->current = $this->users->add('admin' . ++$this->count, Roles::ADMIN);
        return $app;
    }

    /** @param array<string, mixed> $body */
    private function call(App $app, string $method, string $path, array $body = []): Response
    {
        return $app->api()->handle(new Request($method, $path, [], $body));
    }

    public function testSetupChoosesTheBaseLanguage(): void
    {
        $app = $this->app();
        $config = $app->api()->config();
        $this->assertTrue($config['setupBranding']);
        $this->assertSame('de', $config['base_language']);

        $this->assertSame(400, $this->call($app, 'PUT', '/admin/setup/language', ['language' => 'fr'])->status);
        $this->assertSame(['language' => 'en'], $this->call($app, 'PUT', '/admin/setup/language', ['language' => 'en'])->data);
        $this->assertSame('en', $app->api()->config()['base_language']);
        $this->assertSame('Hello, {name}', $this->call($app, 'GET', '/admin/branding')->data['defaults']['greeting']);

        // Nächste Anfrage: aus der Einstellung, auch in den Vorgaben
        I18n::setBase('de');
        $app = $this->app();
        $this->assertSame('en', I18n::base());
        $this->call($app, 'PUT', '/admin/branding', ['name' => 'Rifle Company']);
        $this->assertSame('The app of Rifle Company', $app->config->description());
        $this->assertSame('Rifle Company', $app->config->shortName());

        // Nach der Einrichtung ist sie fest
        $this->call($app, 'POST', '/admin/setup/done');
        $this->assertFalse($app->api()->config()['setupBranding']);
        $this->assertSame(400, $this->call($app, 'PUT', '/admin/setup/language', ['language' => 'de'])->status);
        $this->assertSame('en', I18n::base());
        $this->assertNotContains('base_language', Backup::LOCAL_SETTINGS, 'gehört zu den Inhalten, also zur Sicherung');
    }

    public function testOnlyAdminsChoose(): void
    {
        $app = $this->app();
        $this->users->current = $this->users->add('anna', Roles::MEMBER);
        $this->assertFalse($app->api()->config()['setupBranding']);
        $this->assertSame(403, $this->call($app, 'PUT', '/admin/setup/language', ['language' => 'en'])->status);
    }

    public function testPackageOfACompanyKeepsItsLanguage(): void
    {
        $this->settings->set('base_language', 'en');
        $app = $this->app(['name' => 'Musterverein']);
        $this->assertSame('de', I18n::base());
        $this->assertFalse($app->api()->config()['setupBranding']);
        $this->assertSame(400, $this->call($app, 'PUT', '/admin/setup/language', ['language' => 'en'])->status);
        $this->app(own: false);
        $this->assertSame('de', I18n::base(), 'im WordPress-Plugin gilt kompanie.json');
    }
}
