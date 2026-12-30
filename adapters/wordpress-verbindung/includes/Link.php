<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Verbindung mit der App: gemeinsamer Schlüssel und signierte Nachrichten (docs/verbindung-wordpress.md).
 *
 * Eine Nachricht ist JSON {to, action, time, nonce, data}; im Header X-Kompanie-Signature steht der HMAC-SHA256 über den
 * ganzen Inhalt. to, time und nonce verhindern, dass eine mitgelesene Nachricht noch einmal gilt.
 */
final class Link
{
    public const OPTION = 'kompanie_verbindung_link';
    private const NONCE_PREFIX = 'kompanie_verbindung_n_';
    private const CODE_PREFIX = 'kompanie1.';
    private const MAX_AGE = 300;

    /** @return array{key: string, app: string, api: string, name: string}|null */
    public static function current(): ?array
    {
        $link = get_option(self::OPTION);
        if (!is_array($link)) {
            return null;
        }
        foreach (['key', 'app', 'api', 'name'] as $field) {
            if (!is_string($link[$field] ?? null) || $link[$field] === '') {
                return null;
            }
        }
        return ['key' => $link['key'], 'app' => $link['app'], 'api' => $link['api'], 'name' => $link['name']];
    }

    /**
     * Mit dem Code aus der App verbinden.
     *
     * @throws \RuntimeException mit einer Meldung für den Admin
     */
    public static function pair(string $code): void
    {
        $code = trim($code);
        $data = str_starts_with($code, self::CODE_PREFIX) ? json_decode((string) base64_decode(strtr(substr($code, strlen(self::CODE_PREFIX)), '-_', '+/'), true), true) : null;
        $api = is_array($data) ? ($data['url'] ?? null) : null;
        $key = is_array($data) ? ($data['key'] ?? null) : null;
        if (!is_string($api) || !is_string($key) || preg_match('/^[a-f0-9]{64}$/', $key) !== 1 || !in_array(wp_parse_url($api, PHP_URL_SCHEME), ['https', 'http'], true)) {
            throw new \RuntimeException('Das ist kein gültiger Code. Bitte den ganzen Code aus der App kopieren.');
        }
        $answer = self::send($api, $key, 'pair', [
            'site' => home_url('/'),
            // Über den Host der Startseite: Alle Adressen müssen zur selben Webseite gehören.
            'api' => add_query_arg('rest_route', '/' . Messages::ROUTE, home_url('/')),
            'login' => add_query_arg(Login::QUERY, 'anmelden', home_url('/')),
            'logout' => add_query_arg(Login::QUERY, 'abmelden', home_url('/')),
            'editor' => add_query_arg(Login::QUERY, 'news', home_url('/')),
        ]);
        if (!is_string($answer['app'] ?? null) || $answer['app'] === '') {
            throw new \RuntimeException('Die App hat unerwartet geantwortet.');
        }
        update_option(self::OPTION, ['key' => $key, 'app' => $answer['app'], 'api' => $api, 'name' => is_string($answer['name'] ?? null) && $answer['name'] !== '' ? $answer['name'] : 'App'], true);
        Accounts::installRoles(is_array($answer['roles'] ?? null) ? $answer['roles'] : []);
    }

    /**
     * Nachricht an die App.
     *
     * @param array<string, mixed> $data
     * @return array<mixed>
     * @throws \RuntimeException wenn die App nicht erreichbar ist oder ablehnt
     */
    public static function call(string $action, array $data, int $timeout = 15): array
    {
        $link = self::current();
        if ($link === null) {
            throw new \RuntimeException('Die Webseite ist nicht mit der App verbunden.');
        }
        return self::send($link['api'], $link['key'], $action, $data, $timeout);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<mixed>
     */
    private static function send(string $url, string $key, string $action, array $data, int $timeout = 15): array
    {
        $body = (string) wp_json_encode(['to' => 'app', 'action' => $action, 'time' => time(), 'nonce' => bin2hex(random_bytes(16)), 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $res = wp_remote_post($url, [
            'timeout' => $timeout,
            'redirection' => 0,
            'headers' => ['Content-Type' => 'application/json', 'X-Kompanie-Signature' => hash_hmac('sha256', $body, $key)],
            'body' => $body,
        ]);
        if (is_wp_error($res)) {
            throw new \RuntimeException('Die App ist nicht erreichbar: ' . $res->get_error_message());
        }
        $answer = json_decode(wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) === 403) {
            throw new \RuntimeException('Die App hat die Nachricht nicht angenommen. Gilt der Code noch, und stimmt die Uhrzeit auf beiden Servern?');
        }
        if (!is_array($answer) || !is_bool($answer['ok'] ?? null)) {
            throw new \RuntimeException('Die App hat unerwartet geantwortet (HTTP ' . wp_remote_retrieve_response_code($res) . ').');
        }
        if (!$answer['ok']) {
            throw new \RuntimeException(is_string($answer['message'] ?? null) ? $answer['message'] : 'Die App hat die Nachricht abgelehnt.');
        }
        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /**
     * Nachricht der App prüfen.
     *
     * @return array{action: string, data: array<mixed>}|null
     */
    public static function receive(string $body, string $signature): ?array
    {
        $link = self::current();
        if ($link === null || !hash_equals(hash_hmac('sha256', $body, $link['key']), $signature)) {
            return null;
        }
        $m = json_decode($body, true);
        if (!is_array($m) || ($m['to'] ?? null) !== 'wordpress' || !is_string($m['action'] ?? null) || !is_int($m['time'] ?? null) || !is_string($m['nonce'] ?? null)
            || abs(time() - $m['time']) > self::MAX_AGE || preg_match('/^[a-f0-9]{32}$/', $m['nonce']) !== 1) {
            return null;
        }
        // Der Name einer Option ist eindeutig: Von zwei gleichen Nachrichten gelingt das Anlegen nur einer.
        global $wpdb;
        $first = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::NONCE_PREFIX . $m['nonce'], (string) time()));
        if ($first !== 1) {
            return null;
        }
        return ['action' => $m['action'], 'data' => is_array($m['data'] ?? null) ? $m['data'] : []];
    }

    /** Alte Einmalwerte löschen; eine Nachricht mit ihnen wäre längst zu alt. */
    public static function cleanUp(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like(self::NONCE_PREFIX) . '%', time() - 3 * self::MAX_AGE));
    }

    public static function disconnect(): void
    {
        try {
            self::call('disconnect', []);
        } catch (\RuntimeException) {
            // Gibt es die App nicht mehr, muss sich die Verbindung trotzdem lösen lassen.
        }
        delete_option(self::OPTION);
        Queue::unschedule();
        RequestLog::remove();
    }
}
