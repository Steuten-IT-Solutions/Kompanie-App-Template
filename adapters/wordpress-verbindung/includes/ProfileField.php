<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/** „Rolle in der App“ im Benutzerprofil. */
final class ProfileField
{
    private const FIELD = 'kompanie_verbindung_rolle';
    private const NONCE = 'kompanie_verbindung_rolle_nonce';

    public static function init(): void
    {
        add_action('show_user_profile', [self::class, 'render']);
        add_action('edit_user_profile', [self::class, 'render']);
        // Nach den anderen Änderungen am Benutzer, die die App vorher kennen muss.
        add_action('profile_update', static fn (mixed $id) => self::save((int) $id), 20);
        add_action('admin_notices', [self::class, 'notice']);
    }

    public static function render(\WP_User $user): void
    {
        // Die eigene Rolle ändert niemand selbst (wie in der App).
        if (Link::current() === null || !current_user_can('promote_users') || (int) $user->ID === get_current_user_id()) {
            return;
        }
        echo '<h2>' . esc_html(Link::current()['name'] . ' – App') . '</h2><table class="form-table" role="presentation"><tr>';
        echo '<th scope="row"><label for="' . esc_attr(self::FIELD) . '">Rolle in der App</label></th><td>';
        try {
            $info = Link::call('roles', ['account' => get_current_user_id(), 'target' => (int) $user->ID], 5);
        } catch (\RuntimeException) {
            echo 'Die App ist gerade nicht erreichbar.</td></tr></table>';
            return;
        }
        $current = (string) ($info['current'] ?? '');
        if (($info['admin'] ?? false) === true) {
            echo '<strong>' . esc_html((string) ($info['label'] ?? '')) . '</strong> – Administratoren dürfen in der App alles.';
        } elseif (($info['editable'] ?? false) !== true) {
            echo '<strong>' . esc_html((string) ($info['label'] ?? '')) . '</strong><p class="description">Diese Rolle darfst du nicht ändern.</p>';
        } else {
            $options = array_filter((array) ($info['roles'] ?? []), 'is_string');
            echo '<select name="' . esc_attr(self::FIELD) . '" id="' . esc_attr(self::FIELD) . '">';
            if (!isset($options[$current])) {
                // Rolle, die es in der App nicht (mehr) gibt: nicht stillschweigend die erste Option speichern.
                echo '<option value="" selected disabled>Unbekannte Rolle – bitte wählen</option>';
            }
            foreach ($options as $value => $label) {
                printf('<option value="%s"%s>%s</option>', esc_attr((string) $value), selected($current, (string) $value, false), esc_html($label));
            }
            echo '</select><input type="hidden" name="' . esc_attr(self::FIELD) . '_vorher" value="' . esc_attr($current) . '">';
            wp_nonce_field(self::FIELD . '_' . $user->ID, self::NONCE);
        }
        echo '</td></tr></table>';
    }

    private static function save(int $id): void
    {
        $nonce = isset($_POST[self::NONCE]) && is_string($_POST[self::NONCE]) ? sanitize_key(wp_unslash($_POST[self::NONCE])) : '';
        $role = isset($_POST[self::FIELD]) && is_string($_POST[self::FIELD]) ? sanitize_key(wp_unslash($_POST[self::FIELD])) : '';
        if ($role === '' || !wp_verify_nonce($nonce, self::FIELD . '_' . $id) || !current_user_can('promote_users') || !current_user_can('edit_user', $id) || $id === get_current_user_id()) {
            return;
        }
        if ($role === (isset($_POST[self::FIELD . '_vorher']) && is_string($_POST[self::FIELD . '_vorher']) ? sanitize_key(wp_unslash($_POST[self::FIELD . '_vorher'])) : '')) {
            return;
        }
        unset($_POST[self::NONCE]); // profile_update kann in einer Anfrage mehrmals kommen.
        try {
            Api::call('PATCH', '/members/{target}/role', ['level' => $role], $id);
        } catch (\RuntimeException $e) {
            set_transient(self::FIELD . '_' . get_current_user_id(), $e->getMessage(), 60);
        }
    }

    /** Die Änderung in der App ist gescheitert: nicht schweigend untergehen lassen. */
    public static function notice(): void
    {
        $key = self::FIELD . '_' . get_current_user_id();
        $message = get_transient($key);
        if (is_string($message) && $message !== '') {
            delete_transient($key);
            echo '<div class="notice notice-error"><p>' . esc_html('Rolle in der App nicht geändert: ' . $message) . '</p></div>';
        }
    }
}
