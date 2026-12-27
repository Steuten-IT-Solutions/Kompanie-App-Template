<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Port\SiteLink;

/** Verbindung mit WordPress für die Einstellungen der App (WordPressLink). */
final class StandaloneSiteLink implements SiteLink
{
    public function __construct(
        private readonly WordPressLink $link,
        private readonly StandaloneEnvironment $env,
        private readonly PluginPackage $plugin,
        private readonly bool $testCopy,
    ) {
    }

    public function status(): array
    {
        $link = $this->link->current();
        return [
            'available' => !$this->testCopy,
            'connected' => $link !== null,
            'site' => $link['site'] ?? null,
            'since' => $link['since'] ?? null,
            'plugin' => $this->plugin->file() !== null ? $this->env->wordPressUrl('plugin') : null,
        ];
    }

    public function createCode(): array
    {
        return ['code' => $this->link->createCode($this->env->wordPressUrl('nachricht')), 'expires' => time() + WordPressLink::CODE_LIFETIME];
    }

    public function disconnect(): void
    {
        $this->link->disconnect();
    }

    public function recordRequests(int $until): void
    {
        if ($this->link->active()) {
            try {
                $this->link->call('requests', ['until' => $until]);
            } catch (\DomainException) {
                // Steht im Fehlerprotokoll (WordPressLink); die App zeichnet ihre eigenen Anfragen trotzdem auf.
            }
        }
    }

    public function takeRequests(): array
    {
        if (!$this->link->active()) {
            return [];
        }
        try {
            $lines = $this->link->call('requests', [])['lines'] ?? null;
        } catch (\DomainException) {
            return [];
        }
        return is_string($lines) ? self::requests($lines) : [];
    }

    /**
     * Zeilen des Plugins (je eine Anfrage als JSON) mit geprüften Typen
     *
     * @return list<array{at: float, kind: string, method: string, uri: string, ms: int, status: int, auth: bool, agent: string, ip: string, hooks: array<string, int>}>
     */
    public static function requests(string $lines): array
    {
        $out = [];
        foreach (explode("\n", $lines) as $line) {
            $e = json_decode($line, true);
            if (!is_array($e) || !is_numeric($e['at'] ?? null)) {
                continue;
            }
            $text = static fn (string $key): string => is_string($e[$key] ?? null) ? $e[$key] : '';
            $number = static fn (string $key): int => is_int($e[$key] ?? null) ? $e[$key] : 0;
            $out[] = ['at' => (float) $e['at'], 'kind' => $text('kind'), 'method' => $text('method'), 'uri' => $text('uri'), 'ms' => $number('ms'), 'status' => $number('status'),
                'auth' => ($e['auth'] ?? null) === true, 'agent' => $text('agent'), 'ip' => $text('ip'), 'hooks' => array_filter(is_array($e['hooks'] ?? null) ? $e['hooks'] : [], 'is_int')];
        }
        return $out;
    }
}
