<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;

/**
 * Genaue Versionen der Software unter der App (PHP, Datenbank, bei WordPress Core, Theme und Plugins), damit Admins und
 * ihre KI-Assistenten (Werkzeug get_app_status) prüfen können, ob etwas veraltet oder unsicher ist.
 *
 * Nur für Admins über GET /admin/status. Bewusst nicht in der Ampel (StatusService::report) und nicht im Lebenszeichen
 * an die Betreuer (StatusReporter::payload): Eine Liste der Plugins mit Versionen hilft auch Angreifern.
 * Was sich nicht ermitteln lässt, ist null, nie ein Fehler: Die Statusseite soll auch dann laden.
 */
final class SoftwareVersions
{
    public function __construct(private readonly App $app)
    {
    }

    /**
     * @return array{
     *     app: string, variant: string, php: string,
     *     database: array{product: ?string, version: ?string, server: ?string, comment: ?string},
     *     wordpress: ?array<string, mixed>
     * }
     */
    public function report(): array
    {
        return [
            'app' => $this->app->env->version(),
            'variant' => $this->app->env->variant(),
            'php' => PHP_VERSION,
            'database' => $this->database(),
            'wordpress' => $this->wordpress(),
        ];
    }

    /** @return array{product: ?string, version: ?string, server: ?string, comment: ?string} */
    private function database(): array
    {
        $driver = $this->app->db->driver();
        if ($driver === 'sqlite') {
            return self::parseDatabase('sqlite', $this->query('SELECT sqlite_version()'), null);
        }
        // VERSION() nennt MariaDB im Text; @@version_comment hilft bei Abwandlungen (z. B. Percona, Distribution)
        return self::parseDatabase($driver, $this->query('SELECT VERSION()'), $this->query('SELECT @@version_comment'));
    }

    private function query(string $sql): ?string
    {
        try {
            $value = $this->app->db->scalar($sql);
        } catch (\Throwable) {
            return null;
        }
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /**
     * Produkt und Versionsnummer aus dem, was die Datenbank über sich sagt.
     * Beispiele: „10.11.6-MariaDB-0+deb12u1-log“ → MariaDB 10.11.6; „5.5.5-10.6.18-MariaDB“ (alter Vorsatz für
     * Replikation) → MariaDB 10.6.18; „8.0.36-0ubuntu0.22.04.1“ → MySQL 8.0.36; SQLite „3.45.1“ → SQLite 3.45.1.
     *
     * @return array{product: ?string, version: ?string, server: ?string, comment: ?string}
     */
    public static function parseDatabase(string $driver, ?string $server, ?string $comment): array
    {
        if ($driver === 'sqlite') {
            return ['product' => 'SQLite', 'version' => self::number($server), 'server' => $server, 'comment' => null];
        }
        if ($driver !== 'mysql') {
            return ['product' => null, 'version' => self::number($server), 'server' => $server, 'comment' => $comment];
        }
        $mariadb = stripos((string) $server, 'mariadb') !== false || stripos((string) $comment, 'mariadb') !== false;
        $text = (string) $server;
        if ($mariadb && str_starts_with($text, '5.5.5-')) {
            $text = substr($text, 6);
        }
        return [
            // Ohne Angabe der Datenbank lässt sich MySQL nicht von MariaDB unterscheiden
            'product' => $server === null && $comment === null ? null : ($mariadb ? 'MariaDB' : 'MySQL'),
            'version' => self::number($text),
            'server' => $server,
            'comment' => $comment,
        ];
    }

    /** Erste Versionsnummer (z. B. 10.11.6) am Anfang des Textes, sonst null. */
    private static function number(?string $text): ?string
    {
        return $text !== null && preg_match('/^\d+(?:\.\d+)*/', $text, $m) === 1 ? $m[0] : null;
    }

    /** @return array<string, mixed>|null */
    private function wordpress(): ?array
    {
        if ($this->app->platformVersions === null) {
            return null;
        }
        try {
            return $this->app->platformVersions->wordpress();
        } catch (\Throwable) {
            return ['version' => null, 'theme' => null, 'plugins' => null, 'mustUsePlugins' => null, 'dropins' => null];
        }
    }
}
