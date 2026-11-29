<?php

declare(strict_types=1);

namespace KompanieApp\WordPress;

use KompanieApp\Core\App;
use KompanieApp\Core\Domain\RequestLogService;

/**
 * Anfragen-Protokoll unter WordPress (RequestLogService): am Ende jeder PHP-Anfrage, bei der das Plugin geladen ist, eine
 * Zeile, wenn ein Admin es eingeschaltet hat. Nicht dabei: was der Webserver ohne PHP ausliefert (Dateien, Seiten aus
 * einem Seitencache wie Jetpack Boost) und WP-CLI.
 */
final class WpRequestLog
{
    /** Anfang der Adressen der App-Schnittstelle (WpEnvironment::NAMESPACE ohne Version) */
    private const NS = 'kompanie-app/';

    /** @var array<string, int> Aufgaben dieses Cron-Laufs: Name → Millisekunden */
    private static array $hooks = [];
    /** @var array{key: string, name: string, start: float}|null Laufende Aufgabe: Schlüssel des Ereignisses, Name und Startzeit */
    private static ?array $current = null;

    /** Action shutdown, vor dem Verschicken nach der Antwort (WpScheduler::runAfterResponse), damit die Dauer stimmt. */
    public static function register(callable $app): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        // WP-Cron: wp-cron.php nimmt vor jeder Aufgabe ihr Ereignis aus dem Plan (wp_reschedule_event bei
        // wiederkehrenden, dann wp_unschedule_event) und ruft gleich danach ihren Hook auf. Die Filter davor zeigen also,
        // wann eine Aufgabe beginnt und damit, wann die vorige fertig ist. Nur Zeitstempel merken, kein Zugriff auf
        // die App: Ob das Protokoll an ist, klärt erst shutdown.
        $mark = static function ($pre, $timestamp, $hook, $args) {
            // Nur fällige Ereignisse: Trägt eine Aufgabe künftige aus (wp_clear_scheduled_hook), beginnt keine neue.
            if (wp_doing_cron() && is_numeric($timestamp) && (int) $timestamp <= time()) {
                self::markCron(is_string($hook) ? $hook : '', is_array($args) ? $args : [], (int) $timestamp, microtime(true));
            }
            return $pre;
        };
        add_filter('pre_reschedule_event', static fn ($pre, $event) => is_object($event) ? $mark($pre, $event->timestamp ?? 0, $event->hook ?? '', $event->args ?? []) : $pre, PHP_INT_MAX, 2);
        add_filter('pre_unschedule_event', $mark, PHP_INT_MAX, 4);
        add_action('shutdown', static function () use ($app): void {
            try {
                $a = $app();
                if ($a instanceof App && $a->requestLog()->active()) {
                    $a->requestLog()->record(self::entry() + (wp_doing_cron() ? ['hooks' => self::cronHooks(microtime(true))] : []));
                }
            } catch (\Throwable) {
                // Das Protokoll darf keine Anfrage stören.
            }
        }, PHP_INT_MAX - 1, 0);
    }

    /**
     * Beginn einer Aufgabe im Cron-Lauf: schließt die vorige ab. Derselbe Lauf meldet sich zweimal (erst beim neu
     * Einplanen, dann beim Austragen); das zählt als ein Beginn. Die App-Aufgaben laufen alle über einen Hook, deshalb
     * mit dem Namen der Aufgabe (kompanie_app_task:gallery_sync).
     *
     * @param array<mixed> $args
     */
    public static function markCron(string $hook, array $args, int $timestamp, float $now): void
    {
        $key = $hook . '|' . $timestamp . '|' . md5(serialize($args));
        if (self::$current !== null && self::$current['key'] === $key) {
            return;
        }
        self::closeCron($now);
        $name = $hook === WpScheduler::HOOK && is_string($args[0] ?? null) ? $hook . ':' . $args[0] : $hook;
        self::$current = ['key' => $key, 'name' => $name, 'start' => $now];
    }

    /**
     * Aufgaben des Laufs bis jetzt (die letzte endet hier) und zurücksetzen.
     *
     * @return array<string, int> Name → Millisekunden (mehrfach gelaufene zusammengezählt)
     */
    public static function cronHooks(float $now): array
    {
        self::closeCron($now);
        $hooks = self::$hooks;
        self::$hooks = [];
        return $hooks;
    }

    private static function closeCron(float $now): void
    {
        if (self::$current !== null) {
            $name = self::$current['name'];
            self::$hooks[$name] = (self::$hooks[$name] ?? 0) + (int) round(max(0.0, $now - self::$current['start']) * 1000);
            self::$current = null;
        }
    }

    /** @return array{at: float, kind: string, method: string, uri: string, ms: int, status: int, auth: bool, agent: string, ip: string} */
    private static function entry(): array
    {
        $server = $_SERVER;
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $start = is_numeric($server['REQUEST_TIME_FLOAT'] ?? null) ? (float) $server['REQUEST_TIME_FLOAT'] : microtime(true);
        $status = http_response_code();
        return [
            'at' => $start,
            'kind' => self::kind(
                $uri,
                (string) wp_parse_url(home_url('/'), PHP_URL_PATH),
                function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json',
                wp_doing_cron(),
                is_admin() && !wp_doing_ajax(),
            ),
            'method' => is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET',
            'uri' => $uri,
            'ms' => (int) round((microtime(true) - $start) * 1000),
            'status' => is_int($status) ? $status : 0,
            'auth' => is_user_logged_in(),
            'agent' => is_string($server['HTTP_USER_AGENT'] ?? null) ? $server['HTTP_USER_AGENT'] : '',
            'ip' => is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '',
        ];
    }

    /**
     * Art der Anfrage aus der Adresse (ohne Nebenwirkungen, damit testbar): App-Schnittstelle, App-Seite und ihre Dateien,
     * WP-Cron, wp-admin (auch admin-ajax), Anmeldung, andere REST-Schnittstellen, Seite.
     */
    public static function kind(string $uri, string $home, string $restPrefix, bool $cron, bool $admin): string
    {
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $query = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');
        parse_str($query, $get);
        $home = rtrim($home, '/');
        $rel = $home !== '' && str_starts_with($path, $home) ? substr($path, strlen($home)) : $path;
        $route = is_string($get['rest_route'] ?? null) ? $get['rest_route'] : null;
        if ($cron || str_ends_with($rel, '/wp-cron.php')) {
            return 'cron';
        }
        if (str_starts_with($rel, '/' . $restPrefix . '/' . self::NS) || ($route !== null && str_starts_with($route, '/' . self::NS))) {
            return 'app-api';
        }
        if ($rel === '/app' || str_starts_with($rel, '/app/') || isset($get[AppPage::QUERY_VAR])) {
            return 'app';
        }
        if (str_ends_with($rel, '/wp-login.php')) {
            return 'login';
        }
        if ($admin || str_starts_with($rel, '/wp-admin/') || $rel === '/wp-admin') {
            return 'admin';
        }
        if (str_starts_with($rel, '/' . $restPrefix . '/') || $rel === '/' . $restPrefix || $route !== null) {
            return 'rest';
        }
        if (str_ends_with($rel, '.php') && $rel !== '/index.php') {
            return 'other';
        }
        return 'page';
    }
}
