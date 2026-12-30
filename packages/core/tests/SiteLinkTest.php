<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Port\SiteLink;
use KompanieApp\Core\Tests\Support\FakeSiteLink;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Verbindung mit einer WordPress-Webseite in den Einstellungen (Port\SiteLink) */
final class SiteLinkTest extends TestCase
{
    private FakeUsers $users;

    private function send(App $app, string $method, string $path): Response
    {
        return $app->api()->handle(new Request($method, $path));
    }

    private function app(?SiteLink $link): App
    {
        $this->users = new FakeUsers();
        return TestApp::create(TestApp::connection(), $this->users, siteLink: $link);
    }

    public function testAdminConnectsAndDisconnects(): void
    {
        $app = $this->app(new FakeSiteLink());
        $this->users->current = $this->users->add('admin', Roles::ADMIN);
        $this->assertTrue($this->send($app, 'GET', '/admin/wordpress')->data['connected']);
        $this->assertSame('kompanie1.abc', $this->send($app, 'POST', '/admin/wordpress/code')->data['code']);
        $this->assertFalse($this->send($app, 'DELETE', '/admin/wordpress')->data['connected']);
    }

    public function testOnlyAdminsMayConnect(): void
    {
        $app = $this->app(new FakeSiteLink());
        // Mit „Einstellungen“ (z. B. über ein Recht der Webseite), aber kein Admin: Mit einem Code könnte die Person sich über
        // eine eigene Webseite zum Admin machen.
        $id = $this->users->add('technik', Roles::MEMBER);
        $this->users->capabilities = static fn (string $role, int $user): array => $user === $id ? [Capability::ManageSettings] : [];
        $this->users->current = $id;
        $this->assertSame(200, $this->send($app, 'GET', '/admin/wordpress')->status);
        $this->assertSame(403, $this->send($app, 'POST', '/admin/wordpress/code')->status);
        $this->assertSame(403, $this->send($app, 'DELETE', '/admin/wordpress')->status);
        $this->users->current = $this->users->add('mitglied', Roles::MEMBER);
        $this->assertSame(403, $this->send($app, 'GET', '/admin/wordpress')->status);
    }

    public function testNotOnWordPressAndNotInATestCopy(): void
    {
        $app = $this->app(null);
        $this->users->current = $this->users->add('admin', Roles::ADMIN);
        $this->assertSame(404, $this->send($app, 'GET', '/admin/wordpress')->status);
        $app = $this->app(new FakeSiteLink(testCopy: true));
        $this->users->current = $this->users->add('admin', Roles::ADMIN);
        $this->assertSame(400, $this->send($app, 'POST', '/admin/wordpress/code')->status);
    }
}
