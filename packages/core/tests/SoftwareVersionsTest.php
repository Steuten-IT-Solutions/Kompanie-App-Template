<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Domain\SoftwareVersions;
use KompanieApp\Core\Port\PlatformVersions;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Genaue Versionen für die Sicherheitsprüfung (GET /admin/status, Feld versions). */
final class SoftwareVersionsTest extends TestCase
{
    /** @return array<string, array{string, ?string, ?string, ?string, ?string}> */
    public static function databases(): array
    {
        return [
            'MariaDB mit Distribution' => ['mysql', '10.11.6-MariaDB-0+deb12u1-log', 'Debian 12', 'MariaDB', '10.11.6'],
            'MariaDB mit altem Vorsatz' => ['mysql', '5.5.5-10.6.18-MariaDB', null, 'MariaDB', '10.6.18'],
            'MariaDB nur im Kommentar' => ['mysql', '10.4.32', 'mariadb.org binary distribution', 'MariaDB', '10.4.32'],
            'MySQL' => ['mysql', '8.0.36-0ubuntu0.22.04.1', '(Ubuntu)', 'MySQL', '8.0.36'],
            'MySQL ohne Kommentar' => ['mysql', '8.4.3', null, 'MySQL', '8.4.3'],
            'SQLite' => ['sqlite', '3.45.1', null, 'SQLite', '3.45.1'],
            'nichts ermittelbar' => ['mysql', null, null, null, null],
            'unlesbare Version' => ['mysql', 'unbekannt', null, 'MySQL', null],
        ];
    }

    #[DataProvider('databases')]
    public function testDatabaseProductAndVersion(string $driver, ?string $server, ?string $comment, ?string $product, ?string $version): void
    {
        $db = SoftwareVersions::parseDatabase($driver, $server, $comment);
        $this->assertSame($product, $db['product']);
        $this->assertSame($version, $db['version']);
        $this->assertSame($server, $db['server'], 'die Angabe der Datenbank bleibt vollständig erhalten');
    }

    public function testReportWithoutPlatform(): void
    {
        $app = TestApp::create(TestApp::connection());
        $v = $app->softwareVersions()->report();
        $this->assertSame(PHP_VERSION, $v['php']);
        $this->assertSame($app->env->version(), $v['app']);
        $this->assertSame('SQLite', $v['database']['product']);
        $this->assertMatchesRegularExpression('/^3\.\d+\.\d+$/', (string) $v['database']['version']);
        $this->assertNull($v['wordpress'], 'ohne Plattform (eigenständig) keine WordPress-Angaben');
    }

    public function testPlatformErrorGivesNullNotFailure(): void
    {
        $platform = new class () implements PlatformVersions {
            public function wordpress(): array
            {
                throw new \RuntimeException('kaputt');
            }
        };
        $app = TestApp::create(TestApp::connection(), platformVersions: $platform);
        $v = $app->softwareVersions()->report();
        $this->assertSame(['version' => null, 'theme' => null, 'plugins' => null, 'mustUsePlugins' => null, 'dropins' => null], $v['wordpress']);
        $this->assertSame('SQLite', $v['database']['product'], 'die übrigen Angaben bleiben');
    }

    public function testNotInTrafficLightsOrStatusReport(): void
    {
        $platform = new class () implements PlatformVersions {
            public function wordpress(): array
            {
                return ['version' => '6.9', 'theme' => null, 'plugins' => [['slug' => 'geheim-plugin', 'file' => 'geheim-plugin/geheim-plugin.php', 'name' => 'Geheim', 'version' => '1.2.3', 'active' => true]], 'mustUsePlugins' => [], 'dropins' => []];
            }
        };
        $app = TestApp::create(TestApp::connection(), platformVersions: $platform);
        $this->assertSame('geheim-plugin', $app->softwareVersions()->report()['wordpress']['plugins'][0]['slug'] ?? null);
        $this->assertStringNotContainsString('geheim-plugin', (string) json_encode($app->status()->report()), 'nicht in der Ampel');
        $this->assertStringNotContainsString('geheim-plugin', (string) json_encode($app->statusReporter()->payload()), 'nicht im Lebenszeichen an die Betreuer');
    }
}
