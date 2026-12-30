<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/** Einstellungen → Kompanie-Verbindung: verbinden, Stand sehen, abgleichen, lösen; dazu die Einstellungen der App (AppSettings). */
final class Settings
{
    private const PAGE = 'kompanie-verbindung';
    private const ACTION = 'kompanie_verbindung';

    public static function init(): void
    {
        add_action('admin_menu', static function (): void {
            add_options_page('Kompanie-Verbindung', 'Kompanie-Verbindung', 'manage_options', self::PAGE, [self::class, 'render']);
        });
        add_action('admin_enqueue_scripts', static function (mixed $hook): void {
            if ($hook === 'settings_page_' . self::PAGE) {
                wp_enqueue_media(); // Auswahl des Platzhalterbilds
            }
        });
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Dafür fehlt dir das Recht.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        $notice = '';
        $anchor = '';
        try {
            if ($do === 'pair') {
                Link::pair(isset($_POST['code']) && is_string($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '');
                $notice = Queue::syncAll() ? 'ok:Verbunden. Alle Benutzer sind abgeglichen.' : 'error:Verbunden, aber der Abgleich der Benutzer ist gescheitert.';
            } elseif ($do === 'sync') {
                $notice = Queue::syncAll() ? 'ok:Alle Benutzer sind abgeglichen.' : 'error:Der Abgleich ist gescheitert.';
            } elseif ($do === 'disconnect') {
                Link::disconnect();
                $notice = 'ok:Die Verbindung ist gelöst.';
            } else {
                [$message, $anchor] = AppSettings::handle($do, wp_unslash($_POST)) ?? ['', ''];
                $notice = $message !== '' ? 'ok:' . $message : '';
            }
        } catch (\RuntimeException $e) {
            $notice = 'error:' . $e->getMessage();
        }
        set_transient('kompanie_verbindung_hinweis_' . get_current_user_id(), $notice, 60);
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE) . ($anchor !== '' ? '#' . $anchor : ''));
        exit;
    }

    public static function render(): void
    {
        $key = 'kompanie_verbindung_hinweis_' . get_current_user_id();
        $notice = get_transient($key);
        delete_transient($key);
        $link = Link::current();
        echo '<div class="wrap"><h1>Kompanie-Verbindung</h1>';
        if (is_string($notice) && str_contains($notice, ':')) {
            [$type, $text] = explode(':', $notice, 2);
            echo '<div class="notice notice-' . ($type === 'ok' ? 'success' : 'error') . '"><p>' . esc_html($text) . '</p></div>';
        }
        if ($link === null) {
            echo '<p>Diese Webseite ist noch nicht mit der Kompanie-App verbunden. Erstelle in der App einen Code und füge ihn hier ein. Er gilt 30 Minuten.</p>';
            self::form('pair', '<p><label for="kompanie-code">Code aus der App</label><br><input type="text" id="kompanie-code" name="code" class="large-text code" autocomplete="off" required></p>', 'Verbinden', 'primary');
            echo '</div>';
            return;
        }
        echo '<p>Verbunden mit <a href="' . esc_url($link['app']) . '">' . esc_html($link['name']) . '</a>. Alle melden sich weiter auf dieser Webseite an, auch für die App.</p>';
        try {
            echo '<p>Die App ist erreichbar, Version ' . esc_html((string) (Link::call('ping', [], 5)['version'] ?? '?')) . '. Dieses Plugin: Version ' . esc_html(Updates::version()) . '.</p>';
        } catch (\RuntimeException $e) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($e->getMessage()) . ' Startet auch die App selbst nicht, hilft der Reparaturmodus ihres Installers (install.php).</p></div>';
        }
        echo '<p>Auf der Webseite zeigen: <code>[kompanie_termine]</code> die öffentlichen Termine, <code>[kompanie_kalender]</code> den internen Kalender für Angemeldete, <code>[kompanie_galerie]</code> die Galerie, <code>[kompanie_aemter]</code> die Ämter (nur eine Gruppe: <code>[kompanie_aemter gruppe="…"]</code>) und <code>[kompanie_mitglieder]</code> die Mitgliederliste.</p>';
        $state = get_option(Queue::STATE);
        if (is_array($state) && (int) ($state['at'] ?? 0) > 0) {
            echo '<p>Zuletzt abgeglichen: ' . esc_html((string) wp_date('d.m.Y H:i', (int) $state['at'])) . ' Uhr, ' . (int) ($state['count'] ?? 0) . ' Benutzer.</p>';
        }
        if (is_array($state) && is_string($state['error'] ?? null) && $state['error'] !== '') {
            echo '<div class="notice notice-error inline"><p>Letzter Fehler: ' . esc_html($state['error']) . '</p></div>';
        }
        $names = [];
        foreach (is_array($state) ? array_slice((array) ($state['skipped'] ?? []), 0, 20) : [] as $id) {
            $user = get_userdata((int) $id);
            if ($user) {
                $names[] = $user->user_login;
            }
        }
        if ($names !== []) {
            echo '<div class="notice notice-warning inline"><p>Nicht übernommen, weil es in der App schon ein anderes Konto mit diesem Benutzernamen gibt: ' . esc_html(implode(', ', $names)) . '</p></div>';
        }
        self::form('sync', '', 'Jetzt abgleichen', 'secondary');
        AppSettings::render($link['app'], self::rawForm(...));
        echo '<hr><h2>Verbindung lösen</h2>';
        self::form('disconnect', '<p class="description">Danach meldet die App wieder selbst an. Die Benutzer der Webseite bleiben.</p>', 'Verbindung lösen', 'secondary');
        echo '</div>';
    }

    private static function form(string $do, string $fields, string $button, string $type): void
    {
        self::rawForm($do, $fields, get_submit_button($button, $type, 'submit', false), '');
    }

    private static function rawForm(string $do, string $fields, string $buttons, string $id): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($id !== '' ? ' id="' . esc_attr($id) . '"' : '') . '>';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="do" value="' . esc_attr($do) . '">';
        echo $fields . $buttons; // phpcs:ignore WordPress.Security.EscapeOutput -- von den Aufrufern zusammengesetzt und dort maskiert
        echo '</form><br>';
    }
}
