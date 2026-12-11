<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Mcp\Tools;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0007 „MCP-Server mit den Funktionen der App aktuell halten“: Jede Route der API hat ein Werkzeug des MCP-Servers,
 * ist in api/mcp-coverage.txt bewusst ausgenommen oder steht dort noch auf der Liste [offen]. Kommt eine Route hinzu,
 * schlägt dieser Test fehl, bis jemand entschieden hat, ob ein KI-Assistent sie nutzen soll.
 *
 * Die Prüfung hält auch die Datei selbst sauber: keine Regel ohne passende Route, keine offene Zeile, die schon ein
 * Werkzeug hat oder ausgenommen ist, und kein Werkzeug ohne Route.
 */
final class McpCoverageTest extends TestCase
{
    private const FILE = __DIR__ . '/../../../api/mcp-coverage.txt';
    private const HINT = 'Siehe docs/adr/0007-mcp-server-aktuell-halten.md.';

    /** @var list<array{method: string, path: string}> */
    private array $routes = [];
    /** @var list<array{method: string, path: string, reason: string, line: int}> */
    private array $exempt = [];
    /** @var list<array{method: string, path: string, line: int}> */
    private array $open = [];

    protected function setUp(): void
    {
        $app = TestApp::create(TestApp::connection(), new FakeUsers());
        foreach ($app->api()->routes() as $route) {
            $this->routes[] = ['method' => $route->method, 'path' => $route->path];
        }
        $this->parse();
    }

    /** Liest api/mcp-coverage.txt: Abschnitte [ausgenommen] und [offen], # leitet Kommentare ein. */
    private function parse(): void
    {
        $lines = file(self::FILE, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines, 'api/mcp-coverage.txt fehlt.');
        $section = null;
        foreach ($lines as $i => $raw) {
            $line = trim($raw);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if ($line === '[ausgenommen]' || $line === '[offen]') {
                $section = $line;
                continue;
            }
            $number = $i + 1;
            [$pattern, $reason] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            $parts = preg_split('/\s+/', $pattern);
            self::assertIsArray($parts);
            self::assertCount(2, $parts, "api/mcp-coverage.txt Zeile $number: erwartet „METHODE PFAD“.");
            [$method, $path] = $parts;
            self::assertMatchesRegularExpression('#^(\*|GET|POST|PUT|PATCH|DELETE)$#', $method, "api/mcp-coverage.txt Zeile $number: unbekannte Methode.");
            self::assertMatchesRegularExpression('#^(/|\*$)#', $path, "api/mcp-coverage.txt Zeile $number: der Pfad beginnt mit / (oder ist * für alle).");
            if ($section === '[ausgenommen]') {
                self::assertNotSame('', $reason, "api/mcp-coverage.txt Zeile $number: Ausnahme ohne Grund. Eine Ausnahme braucht „| Grund“.");
                $this->exempt[] = ['method' => $method, 'path' => $path, 'reason' => $reason, 'line' => $number];
            } elseif ($section === '[offen]') {
                self::assertNotSame('*', $method, "api/mcp-coverage.txt Zeile $number: offene Einträge nennen genau eine Route.");
                self::assertStringEndsNotWith('*', $path, "api/mcp-coverage.txt Zeile $number: offene Einträge nennen genau eine Route.");
                $this->open[] = ['method' => $method, 'path' => $path, 'line' => $number];
            } else {
                self::fail("api/mcp-coverage.txt Zeile $number: steht vor [ausgenommen] bzw. [offen].");
            }
        }
    }

    private static function ruleMatches(string $ruleMethod, string $rulePath, string $method, string $path): bool
    {
        if ($ruleMethod !== '*' && $ruleMethod !== $method) {
            return false;
        }
        return str_ends_with($rulePath, '*') ? str_starts_with($path, substr($rulePath, 0, -1)) : $rulePath === $path;
    }

    /** @return array{method: string, path: string, reason: string, line: int}|null */
    private function exemptionFor(string $method, string $path): ?array
    {
        foreach ($this->exempt as $rule) {
            if (self::ruleMatches($rule['method'], $rule['path'], $method, $path)) {
                return $rule;
            }
        }
        return null;
    }

    private function isOpen(string $method, string $path): bool
    {
        foreach ($this->open as $entry) {
            if ($entry['method'] === $method && $entry['path'] === $path) {
                return true;
            }
        }
        return false;
    }

    private function routeExists(string $method, string $path): bool
    {
        foreach ($this->routes as $route) {
            if ($route['method'] === $method && $route['path'] === $path) {
                return true;
            }
        }
        return false;
    }

    public function testEveryRouteHasAToolOrADecision(): void
    {
        $missing = [];
        foreach ($this->routes as $route) {
            ['method' => $method, 'path' => $path] = $route;
            if (!Tools::covers($method, $path) && $this->exemptionFor($method, $path) === null && !$this->isOpen($method, $path)) {
                $missing[] = "$method $path";
            }
        }
        self::assertSame([], $missing, "Neue Routen ohne Werkzeug des MCP-Servers. Lege in packages/core/src/Mcp/Tools.php ein Werkzeug an "
            . 'oder trage die Route mit Grund unter [ausgenommen] in api/mcp-coverage.txt ein (nicht unter [offen]). ' . self::HINT);
    }

    public function testOpenEntriesAreStillOpen(): void
    {
        $stale = [];
        foreach ($this->open as $entry) {
            ['method' => $method, 'path' => $path, 'line' => $line] = $entry;
            if (!$this->routeExists($method, $path)) {
                $stale[] = "Zeile $line: $method $path gibt es nicht mehr";
            } elseif (Tools::covers($method, $path)) {
                $stale[] = "Zeile $line: $method $path hat jetzt ein Werkzeug";
            } elseif (($rule = $this->exemptionFor($method, $path)) !== null) {
                $stale[] = "Zeile $line: $method $path ist schon ausgenommen (Zeile {$rule['line']})";
            }
        }
        self::assertSame([], $stale, 'Diese Zeilen unter [offen] in api/mcp-coverage.txt bitte streichen. ' . self::HINT);
    }

    public function testEveryExemptionMatchesARoute(): void
    {
        $unused = [];
        foreach ($this->exempt as $rule) {
            $used = false;
            foreach ($this->routes as $route) {
                if (self::ruleMatches($rule['method'], $rule['path'], $route['method'], $route['path'])) {
                    $used = true;
                    break;
                }
            }
            if (!$used) {
                $unused[] = "Zeile {$rule['line']}: {$rule['method']} {$rule['path']}";
            }
        }
        self::assertSame([], $unused, 'Ausnahmen in api/mcp-coverage.txt ohne passende Route (Route umbenannt oder entfernt?). ' . self::HINT);
    }

    public function testEveryOpenEntryIsListedOnce(): void
    {
        $keys = array_map(static fn (array $e): string => $e['method'] . ' ' . $e['path'], $this->open);
        self::assertSame([], array_values(array_unique(array_diff_assoc($keys, array_unique($keys)))), 'Doppelte Zeilen unter [offen] in api/mcp-coverage.txt.');
    }

    /** Ein Werkzeug für eine bewusst ausgenommene Route widerspricht der Entscheidung: eins von beiden muss weg. */
    public function testNoToolForAnExemptRoute(): void
    {
        $conflicts = [];
        foreach (Tools::all() as $tool) {
            $rule = $this->exemptionFor($tool['method'], $tool['path']);
            if ($rule !== null) {
                $conflicts[] = "{$tool['name']}: {$tool['method']} {$tool['path']} ist ausgenommen (Zeile {$rule['line']})";
            }
        }
        self::assertSame([], $conflicts, 'Werkzeuge für Routen, die api/mcp-coverage.txt bewusst ausnimmt. Ist das Werkzeug gewollt, '
            . 'die Ausnahme anpassen (im Pull Request nennen); sonst das Werkzeug entfernen. ' . self::HINT);
    }

    public function testEveryToolCallsAnExistingRoute(): void
    {
        $broken = [];
        foreach (Tools::all() as $tool) {
            if (!$this->routeExists($tool['method'], $tool['path'])) {
                $broken[] = "{$tool['name']}: {$tool['method']} {$tool['path']}";
            }
        }
        self::assertSame([], $broken, 'Werkzeuge des MCP-Servers rufen eine Route auf, die es nicht gibt (Route geändert, Werkzeug nicht?). ' . self::HINT);
    }
}
