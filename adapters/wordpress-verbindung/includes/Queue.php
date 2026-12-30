<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Meldet der App, was sich an den Benutzern der Webseite ändert. Jede Änderung wird zuerst als eigene Option vermerkt und am
 * Ende der Anfrage geschickt; ist die App nicht erreichbar, holt WP-Cron es nach. Stündlich gleicht er außerdem alle Konten
 * ab, für Änderungen an WordPress vorbei (z. B. Plugins, die Benutzernamen direkt in der Datenbank ändern).
 */
final class Queue
{
    public const HOOK = 'kompanie_verbindung_abgleich';
    public const STATE = 'kompanie_verbindung_stand';
    private const PREFIX = 'kompanie_verbindung_q_';
    private const CHUNK = 200;
    /** Gelöschte zuerst: Ihr Benutzername kann schon neu vergeben sein. */
    private const TYPES = ['deleted', 'accounts', 'passwords', 'sessions'];

    /** Änderungen, die von der App selbst kommen, kennt sie schon. */
    private static bool $muted = false;
    private static bool $dirty = false;

    public static function init(): void
    {
        $changed = static fn (mixed $id) => self::note('accounts', (int) $id);
        foreach (['user_register', 'profile_update', 'set_user_role', 'add_user_role', 'remove_user_role', 'add_user_to_blog', 'granted_super_admin', 'revoked_super_admin'] as $hook) {
            add_action($hook, $changed);
        }
        add_action('deleted_user', static fn (mixed $id) => self::note('deleted', (int) $id));
        // Multisite: läuft im Kontext der betroffenen Website, auch beim Löschen im ganzen Netzwerk.
        add_action('remove_user_from_blog', static fn (mixed $id) => self::note('deleted', (int) $id));
        // Nicht wp_set_password: Den Haken löst WordPress auch aus, wenn es beim Anmelden nur den Hash erneuert.
        add_action('after_password_reset', static function (mixed $user): void {
            if ($user instanceof \WP_User) {
                self::note('passwords', (int) $user->ID);
            }
        });
        add_action('profile_update', static function (mixed $id, mixed $old = null): void {
            $user = get_userdata((int) $id);
            if ($user && $old instanceof \WP_User && $user->user_pass !== $old->user_pass) {
                self::note('passwords', (int) $id);
            }
        }, 10, 2);
        // Sitzung auf der Webseite beendet (abgemeldet, „Überall abmelden“): damit begonnene Sitzungen der App enden auch.
        add_action('update_user_meta', static function (mixed $metaId, mixed $id, mixed $key, mixed $value): void {
            if ($key === 'session_tokens') {
                $old = get_user_meta((int) $id, 'session_tokens', true);
                if (array_diff_key(is_array($old) ? $old : [], is_array($value) ? $value : []) !== []) {
                    self::note('sessions', (int) $id);
                }
            }
        }, 10, 4);
        add_action('delete_user_meta', static function (mixed $metaIds, mixed $id, mixed $key): void {
            if ($key === 'session_tokens') {
                self::note('sessions', (int) $id);
            }
        }, 10, 3);
        add_action('shutdown', static function (): void {
            if (self::$dirty) {
                self::flush(5);
            }
        });
        add_action(self::HOOK, static function (): void {
            self::syncAll();
            RequestLog::deliver();
        });
        add_action('init', static function (): void {
            if (Link::current() !== null && !wp_next_scheduled(self::HOOK)) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOOK);
            }
        });
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    /**
     * Führt eine Änderung im Auftrag der App aus, ohne sie ihr zu melden.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function quietly(callable $fn): mixed
    {
        $before = self::$muted;
        self::$muted = true;
        try {
            return $fn();
        } finally {
            self::$muted = $before;
        }
    }

    private static function note(string $type, int $id): void
    {
        if (self::$muted || $id <= 0 || Link::current() === null) {
            return;
        }
        update_option(self::PREFIX . $type . '_' . $id, bin2hex(random_bytes(8)) . ':' . get_current_user_id(), false);
        self::$dirty = true;
    }

    /** Vermerkte Änderungen schicken; was scheitert, bleibt vermerkt. */
    public static function flush(int $timeout = 15): bool
    {
        self::$dirty = false;
        if (Link::current() === null) {
            return true;
        }
        try {
            foreach (self::TYPES as $type) {
                foreach (array_chunk(self::pending($type), self::CHUNK, true) as $rows) {
                    self::send($type, $rows, $timeout);
                    self::done($type, $rows);
                }
            }
        } catch (\RuntimeException $e) {
            self::report($e->getMessage());
            return false;
        }
        return true;
    }

    /** @param array<int, string> $rows ID des Benutzers => Kennung des Vermerks */
    private static function send(string $type, array $rows, int $timeout): void
    {
        $ids = array_keys($rows);
        // Wer es geändert hat, für das Änderungsprotokoll der App
        $actors = (object) array_filter(array_map(static fn (string $mark): int => (int) (explode(':', $mark)[1] ?? 0), $rows));
        if ($type === 'accounts') {
            $accounts = [];
            foreach ($ids as $id) {
                $user = get_userdata($id);
                if ($user && (!is_multisite() || is_user_member_of_blog($id))) {
                    $accounts[] = Accounts::describe($user);
                }
            }
            if ($accounts !== []) {
                Link::call('accounts', ['accounts' => $accounts, 'actors' => $actors], $timeout);
            }
        } elseif ($type === 'sessions') {
            foreach ($ids as $id) {
                Link::call('sessions', ['id' => $id, 'valid' => Accounts::sessions($id)], $timeout);
            }
        } else {
            Link::call($type, ['ids' => $ids, 'actors' => $actors], $timeout);
        }
    }

    /** @return array<int, string> ID des Benutzers => Kennung des Vermerks */
    private static function pending(string $type): array
    {
        global $wpdb;
        $prefix = self::PREFIX . $type . '_';
        $out = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like($prefix) . '%')) as $row) {
            $out[(int) substr($row->option_name, strlen($prefix))] = (string) $row->option_value;
        }
        return $out;
    }

    /**
     * Nur löschen, was seitdem nicht neu vermerkt wurde.
     *
     * @param array<int, string> $rows
     */
    private static function done(string $type, array $rows): void
    {
        global $wpdb;
        foreach ($rows as $id => $mark) {
            $name = self::PREFIX . $type . '_' . $id;
            $wpdb->delete($wpdb->options, ['option_name' => $name, 'option_value' => $mark]);
            wp_cache_delete($name, 'options');
        }
    }

    /** Alle Konten abgleichen. Gelöscht wird dabei nie etwas: Dafür braucht es die eigene Meldung. */
    public static function syncAll(): bool
    {
        Link::cleanUp();
        Content::forget();
        if (Link::current() === null || !self::flush()) {
            return false;
        }
        try {
            $count = 0;
            $skipped = [];
            for ($page = 1; ; $page++) {
                $users = get_users(['number' => self::CHUNK, 'paged' => $page, 'orderby' => 'ID', 'fields' => 'all_with_meta']);
                if ($users === []) {
                    break;
                }
                $answer = Link::call('accounts', ['accounts' => array_values(array_map([Accounts::class, 'describe'], $users))]);
                $count += (int) ($answer['stored'] ?? 0);
                $skipped = array_merge($skipped, array_filter((array) ($answer['skipped'] ?? []), 'is_int'));
                if (count($users) < self::CHUNK) {
                    break;
                }
            }
            update_option(self::STATE, ['at' => time(), 'count' => $count, 'skipped' => array_values($skipped), 'error' => ''], false);
        } catch (\RuntimeException $e) {
            self::report($e->getMessage());
            return false;
        }
        return true;
    }

    private static function report(string $error): void
    {
        $state = get_option(self::STATE);
        update_option(self::STATE, ['error' => $error, 'error_at' => time()] + (is_array($state) ? $state : []), false);
    }
}
