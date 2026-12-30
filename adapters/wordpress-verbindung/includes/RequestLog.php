<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Anfragen-Protokoll: Hat ein Admin es in der App eingeschaltet, notiert das Plugin am Ende jeder PHP-Anfrage der Webseite
 * eine Zeile. Sie liegt nur kurz hier: Die App holt die Zeilen ab, sobald jemand die Übersicht öffnet, und das Plugin schickt
 * sie stündlich. Werte von Parametern und die volle IP-Adresse werden gar nicht erst gespeichert.
 */
final class RequestLog
{
    /** {until: Unix-Zeit, dir: zufälliger Name des Ordners} */
    private const OPTION = 'kompanie_verbindung_anfragen';
    /** Mehr nimmt die App nicht auf einmal an; darüber wird bis zum nächsten Abholen nichts notiert. */
    private const MAX_BYTES = 3_000_000;

    /** @var array<string, int> Aufgaben dieses Cron-Laufs: Name => Millisekunden */
    private static array $tasks = [];
    /** @var array{key: string, name: string, start: float}|null */
    private static ?array $running = null;

    public static function init(): void
    {
        if (!self::active() || PHP_SAPI === 'cli') {
            return;
        }
        // wp-cron.php nimmt jedes Ereignis direkt vor seiner Aufgabe aus dem Plan: Das zeigt, wann eine Aufgabe beginnt.
        add_filter('pre_reschedule_event', static function (mixed $pre, mixed $event): mixed {
            if (is_object($event)) {
                self::begin($event->timestamp ?? null, $event->hook ?? null, $event->args ?? null);
            }
            return $pre;
        }, PHP_INT_MAX, 2);
        add_filter('pre_unschedule_event', static function (mixed $pre, mixed $time, mixed $hook, mixed $args): mixed {
            self::begin($time, $hook, $args);
            return $pre;
        }, PHP_INT_MAX, 4);
        add_action('shutdown', static function (): void {
            self::write();
        }, PHP_INT_MAX);
    }

    /** Bis wann aufzeichnen; 0: aus. Schon Notiertes bleibt, bis die App es abholt. */
    public static function set(int $until): void
    {
        $dir = get_option(self::OPTION)['dir'] ?? null;
        update_option(self::OPTION, ['until' => $until, 'dir' => is_string($dir) ? $dir : 'kompanie-verbindung-' . bin2hex(random_bytes(12))], true);
    }

    /** Notiertes herausgeben und vergessen: eine Zeile JSON je Anfrage. */
    public static function take(): string
    {
        $file = self::file();
        if ($file === null || !is_file($file)) {
            return '';
        }
        // Erst umbenennen: Was währenddessen dazukommt, landet in einer neuen Datei.
        $taken = $file . '.' . bin2hex(random_bytes(4));
        if (!@rename($file, $taken)) {
            return '';
        }
        $lines = (string) file_get_contents($taken);
        @unlink($taken);
        return $lines;
    }

    /** Stündlich zur App; ist sie nicht erreichbar, bleibt es für das nächste Mal liegen. */
    public static function deliver(): void
    {
        $lines = self::take();
        if ($lines === '') {
            return;
        }
        try {
            Link::call('requests', ['lines' => $lines]);
        } catch (\RuntimeException) {
            self::append($lines);
        }
    }

    public static function remove(): void
    {
        $file = self::file();
        if ($file !== null) {
            foreach (glob(dirname($file) . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) {
                @unlink($f);
            }
            @rmdir(dirname($file));
        }
        delete_option(self::OPTION);
    }

    private static function active(): bool
    {
        $o = get_option(self::OPTION);
        return is_array($o) && (int) ($o['until'] ?? 0) > time() && Link::current() !== null;
    }

    private static function begin(mixed $time, mixed $hook, mixed $args): void
    {
        // Nur fällige: Trägt eine Aufgabe künftige Ereignisse aus, beginnt keine neue.
        if (!wp_doing_cron() || !is_numeric($time) || (int) $time > time() || !is_string($hook)) {
            return;
        }
        // Ein wiederkehrendes Ereignis meldet sich zweimal (neu einplanen, austragen).
        $key = $hook . '|' . $time . '|' . md5(serialize($args));
        if (self::$running === null || self::$running['key'] !== $key) {
            self::end();
            self::$running = ['key' => $key, 'name' => $hook, 'start' => microtime(true)];
        }
    }

    private static function end(): void
    {
        if (self::$running !== null) {
            $name = self::$running['name'];
            self::$tasks[$name] = (self::$tasks[$name] ?? 0) + (int) round((microtime(true) - self::$running['start']) * 1000);
            self::$running = null;
        }
    }

    private static function write(): void
    {
        self::end();
        $text = static fn (string $key): string => is_string($_SERVER[$key] ?? null) ? $_SERVER[$key] : '';
        $uri = $text('REQUEST_URI');
        $start = is_numeric($_SERVER['REQUEST_TIME_FLOAT'] ?? null) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(true);
        self::append(wp_json_encode([
            'at' => $start,
            'kind' => self::kind($uri),
            'method' => substr($text('REQUEST_METHOD'), 0, 10),
            'uri' => self::withoutValues($uri),
            'ms' => (int) round((microtime(true) - $start) * 1000),
            'status' => (int) http_response_code(),
            'auth' => is_user_logged_in(),
            'agent' => substr($text('HTTP_USER_AGENT'), 0, 300),
            'ip' => wp_privacy_anonymize_ip($text('REMOTE_ADDR')),
            'hooks' => (object) array_slice(self::$tasks, 0, 40, true),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }

    private static function append(string $lines): void
    {
        $file = self::file();
        if ($file === null) {
            return;
        }
        if (!is_dir(dirname($file)) && wp_mkdir_p(dirname($file))) {
            file_put_contents(dirname($file) . '/.htaccess', "Require all denied\n");
            file_put_contents(dirname($file) . '/index.html', '');
        }
        if (!is_file($file) || (int) @filesize($file) < self::MAX_BYTES) {
            @file_put_contents($file, $lines, FILE_APPEND | LOCK_EX);
        }
    }

    private static function file(): ?string
    {
        $dir = get_option(self::OPTION)['dir'] ?? null;
        return is_string($dir) && preg_match('/^kompanie-verbindung-[a-f0-9]{24}$/', $dir) === 1 ? wp_upload_dir(null, false)['basedir'] . "/$dir/anfragen.log" : null;
    }

    /** /?s=Name → /?s; nur rest_route behält ihren Wert, sie ist selbst eine Adresse. */
    private static function withoutValues(string $uri): string
    {
        $query = (string) wp_parse_url($uri, PHP_URL_QUERY);
        $pairs = array_map(static fn (string $p): string => str_starts_with($p, 'rest_route=') ? $p : explode('=', $p, 2)[0], $query !== '' ? explode('&', $query) : []);
        return substr(explode('?', $uri, 2)[0] . ($pairs !== [] ? '?' . implode('&', $pairs) : ''), 0, 1000);
    }

    /** Art der Anfrage, wie die App sie in der Übersicht zeigt */
    private static function kind(string $uri): string
    {
        $path = '/' . ltrim(substr((string) wp_parse_url($uri, PHP_URL_PATH), strlen(rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/'))), '/');
        return match (true) {
            wp_doing_cron() || str_ends_with($path, '/wp-cron.php') => 'cron',
            str_ends_with($path, '/wp-login.php') => 'login',
            str_starts_with($path, '/wp-admin') => 'admin',
            str_starts_with($path, '/' . rest_get_url_prefix() . '/') || isset($_GET['rest_route']) => 'rest',
            str_ends_with($path, '.php') && $path !== '/index.php' => 'other',
            default => 'page',
        };
    }
}
