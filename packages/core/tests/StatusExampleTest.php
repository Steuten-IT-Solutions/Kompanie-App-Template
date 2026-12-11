<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\ActivityService;
use KompanieApp\Core\Domain\Features;
use KompanieApp\Core\Telemetry\Code;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FakeWebsiteHost;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use KompanieApp\Core\Update\StatusReporter;
use PHPUnit\Framework\TestCase;

/**
 * Vertrag mit dem Cockpit (docs/STATUSMELDUNGEN.md): Schlüssel nach den dokumentierten Regeln und ein Beispiel-Lebenszeichen
 * mit allen Bereichen (docs/status-heartbeat.example.json). Das Cockpit lädt das Beispiel täglich und prüft, dass sein
 * Empfänger es vollständig übernimmt. So fällt eine Änderung der Meldung auf, bevor eine Installation sie sendet
 * (02.12.2026: der neue Bereich work_duties ließ das Cockpit stundenlang jede Meldung ablehnen).
 *
 * Beispiel neu schreiben: KOMPANIE_UPDATE_EXAMPLES=1 vendor/bin/phpunit --filter StatusExampleTest
 */
final class StatusExampleTest extends TestCase
{
    private const EXAMPLE = __DIR__ . '/../../../docs/status-heartbeat.example.json';
    private const KEY = '/^[a-z][a-z0-9_]{0,31}$/D';

    public function testAreaKeysFollowTheDocumentedRule(): void
    {
        foreach ([...Features::keys(), ...array_keys(ActivityService::EXTRA_AREAS)] as $key) {
            $this->assertMatchesRegularExpression(self::KEY, $key, 'Bereich ' . $key);
        }
        foreach (Code::cases() as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z0-9_]{1,40}$/D', $code->value, 'Fehlercode ' . $code->name);
        }
    }

    public function testExampleHeartbeatIsCurrent(): void
    {
        $users = new FakeUsers();
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-01 12:00:00 UTC'));
        $app = TestApp::create(TestApp::connection(), $users, clock: $clock, websiteHost: new FakeWebsiteHost(),
            packageConfig: ['statusUrl' => 'https://status.example.org/', 'kompanie' => 'Steuten-IT-Solutions/kompanie-musterstadt']);
        try {
            $member = $users->find($users->add('mitglied', Roles::MEMBER));
            $this->assertNotNull($member);
            // Jeder Bereich einmal genutzt, damit usage.areas alle Schlüssel enthält.
            foreach (ActivityService::areas() as $area) {
                $app->activity()->record($member, $area, 'view');
            }
            // Fehlerzähler laufen nur mit Zustimmung zu den Statusmeldungen.
            $app->settings->set(StatusReporter::SETTING, true);
            $app->telemetry()->record(Code::CalendarFetch, 'ics_http_404', 'Beispiel');
            $payload = $app->statusReporter()->payload();

            $this->assertSame(Features::keys(), $payload['features'], 'alle Bereiche eingeschaltet');
            $this->assertEqualsCanonicalizing(ActivityService::areas(), array_keys((array) $payload['usage']['areas']), 'jeder Bereich in usage.areas');
            foreach (array_keys($payload['checks']) as $key) {
                $this->assertMatchesRegularExpression(self::KEY, $key, 'Ampel ' . $key);
            }

            // Was je Umgebung oder Lauf anders ist, bekommt feste Werte (alle in der Form, die das Cockpit verlangt).
            $payload = [
                ...$payload,
                'installation' => '0123456789abcdef0123456789abcdef',
                'version' => '1.4.0.3',
                'variant' => 'standalone',
                'php' => '8.3',
                'database' => 'sqlite',
                'checks' => array_map(static fn (): string => 'ok', $payload['checks']),
                'nonce' => '0123456789abcdef',
            ];
            $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            if (getenv('KOMPANIE_UPDATE_EXAMPLES') === '1') {
                file_put_contents(self::EXAMPLE, $json);
            }
            $this->assertFileExists(self::EXAMPLE, "Beispiel fehlt. Inhalt:\n" . $json);
            $this->assertSame((string) file_get_contents(self::EXAMPLE), $json,
                "docs/status-heartbeat.example.json ist veraltet (Statusmeldung geändert? Dann auch das Cockpit prüfen).\n"
                . "Neu schreiben: KOMPANIE_UPDATE_EXAMPLES=1 vendor/bin/phpunit --filter StatusExampleTest");
        } finally {
            TestApp::dropTables($app->db);
        }
    }
}
