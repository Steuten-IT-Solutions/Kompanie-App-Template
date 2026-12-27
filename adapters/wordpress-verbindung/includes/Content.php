<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Inhalte der App für die Shortcodes. Was Gäste sehen, wird kurz gemerkt (sonst fragte jeder Seitenaufruf die App) und bis zu
 * einem Tag aufgehoben, falls die App nicht erreichbar ist. Persönliches (interner Kalender, interne Alben) nie.
 */
final class Content
{
    private const PREFIX = 'kompanie_verbindung_i_';
    /** Antwortet die App nicht, erst nach dieser Zeit wieder fragen: Sonst wartete jeder Seitenaufruf auf sie. */
    private const PAUSE = 'kompanie_verbindung_pause';
    private const FRESH = MINUTE_IN_SECONDS;
    private const KEEP = DAY_IN_SECONDS;
    private const TIMEOUT = 5;

    /**
     * Für alle gleich, Sicht eines Gastes.
     *
     * @param array<string, int> $params
     * @return array<mixed>|null null: App nicht erreichbar und nichts aufgehoben
     */
    public static function shared(string $block, array $params = []): ?array
    {
        $key = self::PREFIX . md5($block . '|' . wp_json_encode($params) . '|' . (Link::current()['app'] ?? ''));
        $kept = get_transient($key);
        $kept = is_array($kept) && is_array($kept['data'] ?? null) ? $kept : null;
        if ($kept !== null && (int) $kept['at'] > time() - self::FRESH) {
            return $kept['data'];
        }
        $data = self::ask($block, $params, null);
        if ($data === null) {
            return $kept['data'] ?? null;
        }
        // Alben, die es nicht gibt, nicht merken: Die Nummer steht in der Adresse, jede beliebige ergäbe einen Eintrag.
        if (!array_key_exists('album', $data) || $data['album'] !== null) {
            set_transient($key, ['at' => time(), 'data' => $data], self::KEEP);
        }
        return $data;
    }

    /**
     * Für die angemeldete Person, nie gemerkt.
     *
     * @param array<string, int> $params
     * @return array<mixed>|null
     */
    public static function personal(string $block, array $params = []): ?array
    {
        return self::ask($block, $params, get_current_user_id() ?: null);
    }

    /**
     * Was das Konto in der App darf, soweit es auf der Webseite zählt; null: App nicht erreichbar.
     *
     * @return array<mixed>|null
     */
    public static function rights(int $account): ?array
    {
        return self::ask('rights', [], $account);
    }

    /**
     * Angemeldete sehen ihre Fassung, alle anderen (und Angemeldete, solange die App nicht erreichbar ist) die für Gäste.
     *
     * @param array<string, int> $params
     * @return array<mixed>|null
     */
    public static function viewer(string $block, array $params = []): ?array
    {
        return (is_user_logged_in() ? self::personal($block, $params) : null) ?? self::shared($block, $params);
    }

    /**
     * @param array<string, int> $params
     * @return array<mixed>|null
     */
    private static function ask(string $block, array $params, ?int $account): ?array
    {
        if (get_transient(self::PAUSE)) {
            return null;
        }
        try {
            $data = Link::call('content', ['block' => $block, 'account' => $account, 'params' => $params], self::TIMEOUT);
        } catch (\RuntimeException $e) {
            set_transient(self::PAUSE, '1', MINUTE_IN_SECONDS);
            return null;
        }
        return is_bool($data['visible'] ?? null) ? $data : null;
    }

    /** Gemerktes vergessen, auch die Pause (nach dem Verbinden oder Abgleichen). */
    public static function forget(): void
    {
        global $wpdb;
        delete_transient(self::PAUSE);
        foreach ($wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_' . self::PREFIX) . '%')) as $name) {
            delete_transient(substr((string) $name, strlen('_transient_')));
        }
    }
}
