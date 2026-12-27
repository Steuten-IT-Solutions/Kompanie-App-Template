<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Konten der Webseite für die App: beschreiben, anlegen und ändern. WordPress führt Name, Benutzername, E-Mail-Adresse und
 * Passwort, die App ihre Rollen. Was jemand ändern darf, prüft auch WordPress: Benutzer der Webseite (z. B. Redakteure)
 * ändert nur, wer es hier darf; Konten der Kompanie auch, wer in der App das Recht dazu hat.
 */
final class Accounts
{
    /** Rolle in der App und Kennzeichen „Konto der Kompanie“, je Website (gleiche Namen wie im früheren Plugin Kompanie-App). */
    public const ROLE_META = 'kompanie_app_role';
    public const ACCOUNT_META = 'kompanie_app_account';

    private const GUEST = 'guest';
    private const ADMIN = 'admin';
    /**
     * WordPress-Rollen der App, die höchste zuerst. Rechte auf der Webseite geben sie keine, aber andere Plugins und Themes
     * können damit Inhalte nur Mitgliedern zeigen.
     */
    private const WP_ROLES = ['kompanie_manager' => 'manager', 'kompanie_organizer' => 'organizer', 'kompanie_member' => 'member'];
    /** Wer eines dieser Rechte hat, gilt als Benutzer der Webseite. */
    private const WEBSITE_CAPS = ['edit_posts', 'list_users', 'edit_users', 'create_users', 'promote_users', 'manage_options'];

    private static function key(string $meta): string
    {
        global $wpdb;
        return $wpdb->get_blog_prefix() . $meta;
    }

    public static function isAdmin(\WP_User $u): bool
    {
        return in_array('administrator', (array) $u->roles, true) || is_super_admin((int) $u->ID);
    }

    /** @return array<string, mixed> Angaben für die App, ohne Passwort */
    public static function describe(\WP_User $u): array
    {
        return [
            'id' => (int) $u->ID,
            'login' => (string) $u->user_login,
            'email' => (string) $u->user_email,
            'name' => (string) $u->display_name,
            'first_name' => (string) $u->first_name,
            'last_name' => (string) $u->last_name,
            'registered' => (string) $u->user_registered,
            'admin' => self::isAdmin($u),
            'rights' => self::rights($u),
            'app_role' => self::appRole($u),
        ];
    }

    /**
     * Rechte in der App, die WordPress vergibt (z. B. ein Redakteur mit „Benutzer anlegen“). Wer das nicht will, kürzt die
     * Liste mit dem Filter kompanie_app_wp_capability_map (z. B. return []).
     *
     * @return list<string>
     */
    private static function rights(\WP_User $u): array
    {
        $map = apply_filters('kompanie_app_wp_capability_map', ['create_users' => 'create_users', 'promote_users' => 'promote_users', 'manage_options' => 'manage_settings'], $u);
        $out = [];
        foreach (is_array($map) ? $map : [] as $wp => $app) {
            if (is_string($wp) && is_string($app) && user_can($u, $wp)) {
                $out[] = $app;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * WordPress-Rollen anlegen, wie im früheren Plugin Kompanie-App (gleiche Namen und Rechte).
     *
     * @param array<mixed> $labels Rolle der App => Bezeichnung, nur Rollen, die es in der App gibt
     */
    public static function installRoles(array $labels): void
    {
        $caps = ['kompanie_member' => ['kompanie_member']];
        $caps['kompanie_organizer'] = [...$caps['kompanie_member'], 'kompanie_manage_events', 'kompanie_manage_documents'];
        $caps['kompanie_manager'] = [...$caps['kompanie_organizer'], 'kompanie_manage'];
        foreach (self::WP_ROLES as $wpRole => $appRole) {
            $label = $labels[$appRole] ?? null;
            if (is_string($label) && $label !== '' && get_role($wpRole) === null) {
                add_role($wpRole, $label, array_fill_keys(['read', ...$caps[$wpRole]], true));
            }
        }
        foreach ($caps['kompanie_manager'] as $cap) {
            get_role('administrator')?->add_cap($cap);
        }
    }

    private static function appRole(\WP_User $u): string
    {
        $meta = get_user_meta((int) $u->ID, self::key(self::ROLE_META), true);
        if (is_string($meta) && $meta !== '' && $meta !== self::ADMIN) {
            return $meta;
        }
        foreach (self::WP_ROLES as $wpRole => $role) {
            if (in_array($wpRole, (array) $u->roles, true)) {
                return $role;
            }
        }
        return self::GUEST;
    }

    /** @return list<string> Prüfwerte der gültigen Sitzungen */
    public static function sessions(int $id): array
    {
        $all = get_user_meta($id, 'session_tokens', true);
        $now = time();
        $out = [];
        foreach (is_array($all) ? $all : [] as $verifier => $session) {
            $expires = is_array($session) ? (int) ($session['expiration'] ?? 0) : (int) $session;
            if ($expires >= $now) {
                $out[] = (string) $verifier;
            }
        }
        return $out;
    }

    /**
     * @param array<mixed> $d
     * @return array<string, mixed>
     * @throws \RuntimeException mit einer Meldung für Menschen
     */
    public static function create(array $d): array
    {
        if (!self::allowed($d) && !self::actorCan($d, 'create_users')) {
            throw new \RuntimeException('Benutzer darfst du auf der Webseite nicht anlegen.');
        }
        $name = self::text($d, 'name');
        $id = wp_insert_user([
            'user_login' => self::text($d, 'login'),
            // Mit einem Hash (Selbstregistrierung) zuerst ein Passwort, das niemand kennt.
            'user_pass' => isset($d['password_hash']) ? wp_generate_password(32, true, true) : self::text($d, 'password'),
            'user_email' => self::text($d, 'email'),
            'display_name' => $name,
            'nickname' => $name,
            'first_name' => self::text($d, 'first_name'),
            'last_name' => self::text($d, 'last_name'),
            'role' => get_role('kompanie_member') !== null && self::text($d, 'role') === 'member' ? 'kompanie_member' : 'subscriber',
        ]);
        if (is_wp_error($id)) {
            throw new \RuntimeException(wp_strip_all_tags($id->get_error_message()));
        }
        if (isset($d['password_hash'])) {
            self::storeHash((int) $id, self::text($d, 'password_hash'));
        }
        self::storeRole((int) $id, self::text($d, 'role'));
        update_user_option((int) $id, self::ACCOUNT_META, '1', false);
        return ['account' => self::describe(self::user((int) $id))];
    }

    /** @param array<mixed> $d */
    public static function update(array $d): void
    {
        $user = self::target($d);
        $id = (int) $user->ID;
        self::guard($d, $user, 'Diesen Benutzer darfst du auf der Webseite nicht ändern.');
        $login = isset($d['login']) && is_string($d['login']) && $d['login'] !== $user->user_login ? $d['login'] : null;
        if ($login !== null) {
            $illegal = array_map('strtolower', (array) apply_filters('illegal_user_logins', []));
            if ($login === '' || sanitize_user($login, true) !== $login || in_array(strtolower($login), $illegal, true)) {
                throw new \RuntimeException('Dieser Benutzername ist in WordPress nicht erlaubt.');
            }
            $other = username_exists($login);
            if ($other && (int) $other !== $id) {
                throw new \RuntimeException('Diesen Benutzernamen gibt es auf der Webseite schon.');
            }
        }
        $name = self::text($d, 'name');
        $res = wp_update_user(['ID' => $id, 'display_name' => $name, 'nickname' => $name, 'first_name' => self::text($d, 'first_name'), 'last_name' => self::text($d, 'last_name'), 'user_email' => self::text($d, 'email')]);
        if (is_wp_error($res)) {
            throw new \RuntimeException(wp_strip_all_tags($res->get_error_message()));
        }
        clean_user_cache($id);
        if ($login !== null) {
            self::rename($user, $login);
        }
    }

    /**
     * wp_update_user() ändert den Benutzernamen nicht, deshalb direkt in der Tabelle. War die Adresse der Autorenseite aus dem
     * alten Namen gebildet, wird sie neu gebildet. Danach gelten alte Anmelde-Cookies nicht mehr (sie enthalten den Namen).
     */
    private static function rename(\WP_User $old, string $login): void
    {
        global $wpdb;
        $data = ['user_login' => $login];
        $derived = sanitize_title(mb_substr((string) $old->user_login, 0, 50));
        if (preg_match('/^' . preg_quote($derived, '/') . '(-\d+)?$/', (string) $old->user_nicename) === 1) {
            $base = sanitize_title(mb_substr($login, 0, 50));
            $nicename = $base;
            for ($i = 2; $wpdb->get_var($wpdb->prepare("SELECT ID FROM $wpdb->users WHERE user_nicename = %s AND ID <> %d LIMIT 1", $nicename, $old->ID)); $i++) {
                $nicename = mb_substr($base, 0, 49 - strlen((string) $i)) . "-$i";
            }
            $data['user_nicename'] = $nicename;
        }
        if ($wpdb->update($wpdb->users, $data, ['ID' => (int) $old->ID]) === false) {
            throw new \RuntimeException('Der Benutzername ließ sich nicht speichern.');
        }
        clean_user_cache($old); // mit dem alten Objekt: entfernt auch die Zuordnung alter Name → ID
        self::endSessions((int) $old->ID);
    }

    /** @param array<mixed> $d */
    public static function password(array $d): void
    {
        $user = self::target($d);
        self::guard($d, $user, 'Das Passwort dieses Benutzers darfst du auf der Webseite nicht ändern.');
        if (isset($d['password_hash'])) {
            self::storeHash((int) $user->ID, self::text($d, 'password_hash'));
        } else {
            $password = self::text($d, 'password', false);
            if ($password === '') {
                throw new \RuntimeException('Das Passwort fehlt.');
            }
            wp_set_password($password, (int) $user->ID);
        }
        self::endSessions((int) $user->ID);
        clean_user_cache((int) $user->ID);
    }

    /** @param array<mixed> $d */
    public static function verifyPassword(array $d): bool
    {
        $user = self::target($d);
        return wp_check_password(self::text($d, 'password', false), $user->user_pass, (int) $user->ID);
    }

    /** @param array<mixed> $d */
    public static function role(array $d): void
    {
        $user = self::target($d);
        self::refuseAdmin($user);
        if (!self::allowed($d) && !self::actorCan($d, 'promote_user', (int) $user->ID)) {
            throw new \RuntimeException('Diesen Benutzer darfst du auf der Webseite nicht ändern.');
        }
        self::storeRole((int) $user->ID, self::text($d, 'role'));
        // Zum Konto der Kompanie macht einen Benutzer nur, wer hier Rollen vergeben darf: Sonst könnte jemand ein beliebiges
        // Konto der Webseite erst zum Mitglied machen und dann übernehmen.
        if (($d['system'] ?? false) === true || self::actorCan($d, 'promote_user', (int) $user->ID)) {
            update_user_option((int) $user->ID, self::ACCOUNT_META, '1', false);
        }
    }

    /**
     * Aus der App entfernt bzw. ausgeschieden: Gast, überall abgemeldet. Der Benutzer bleibt, er kann Beiträge haben.
     *
     * @param array<mixed> $d remove: auch nicht mehr Konto der Kompanie
     */
    public static function leave(array $d): void
    {
        $user = self::target($d);
        self::refuseAdmin($user);
        self::guard($d, $user, 'Diesen Benutzer darfst du auf der Webseite nicht ändern.');
        self::storeRole((int) $user->ID, self::GUEST);
        if (($d['remove'] ?? false) === true) {
            delete_user_meta((int) $user->ID, self::key(self::ACCOUNT_META));
        }
        self::endSessions((int) $user->ID);
    }

    /** @param array<mixed> $d */
    public static function comeBack(array $d): void
    {
        $user = self::target($d);
        self::refuseAdmin($user);
        self::guard($d, $user, 'Diesen Benutzer darfst du auf der Webseite nicht ändern.');
        self::storeRole((int) $user->ID, self::text($d, 'role'));
    }

    /** @param array<mixed> $d */
    public static function endSessionsOf(array $d): void
    {
        self::endSessions((int) self::target($d)->ID);
    }

    private static function endSessions(int $id): void
    {
        \WP_Session_Tokens::get_instance($id)->destroy_all();
    }

    /** Die Rolle steht auch hier: für die Anzeige im Profil und damit sich zum früheren Plugin zurückwechseln lässt. */
    private static function storeRole(int $id, string $role): void
    {
        if ($role === self::ADMIN || preg_match('/^[a-z0-9_-]{1,10}$/', $role) !== 1) {
            throw new \RuntimeException('Administratoren werden im WordPress-Backend verwaltet.');
        }
        update_user_option($id, self::ROLE_META, $role, false);
        $user = self::user($id);
        foreach (self::WP_ROLES as $wpRole => $appRole) {
            $user->remove_role($wpRole);
            if ($appRole === $role && get_role($wpRole) !== null) {
                $user->add_role($wpRole);
            }
        }
        // Ohne jede Rolle könnte sich die Person nicht sinnvoll anmelden.
        if (empty($user->roles)) {
            $user->add_role('subscriber');
        }
        clean_user_cache($id);
    }

    private static function storeHash(int $id, string $hash): void
    {
        global $wpdb;
        if (password_get_info($hash)['algo'] === null) {
            throw new \RuntimeException('Ungültiger Passwort-Hash.');
        }
        $wpdb->update($wpdb->users, ['user_pass' => $hash, 'user_activation_key' => ''], ['ID' => $id]);
        clean_user_cache($id);
    }

    private static function refuseAdmin(\WP_User $u): void
    {
        if (self::isAdmin($u)) {
            throw new \RuntimeException('Administratoren werden im WordPress-Backend verwaltet.');
        }
    }

    /** @param array<mixed> $d */
    private static function target(array $d): \WP_User
    {
        $id = $d['id'] ?? null;
        $user = is_int($id) && $id > 0 ? get_userdata($id) : false;
        // Multisite: nur Benutzer dieser Website
        if (!$user || (is_multisite() && !is_user_member_of_blog((int) $user->ID))) {
            throw new \RuntimeException('Diesen Benutzer gibt es auf der Webseite nicht (mehr).');
        }
        return $user;
    }

    private static function user(int $id): \WP_User
    {
        return get_userdata($id) ?: throw new \RuntimeException('Diesen Benutzer gibt es auf der Webseite nicht (mehr).');
    }

    /** @param array<mixed> $d */
    private static function guard(array $d, \WP_User $target, string $message): void
    {
        $id = (int) $target->ID;
        if (($d['system'] ?? false) === true || self::actorCan($d, 'edit_user', $id)) {
            return;
        }
        if (self::needsWpRight($target) || !self::allowed($d)) {
            throw new \RuntimeException($message);
        }
    }

    /**
     * Braucht das Ändern das Recht aus WordPress? Ja für Benutzer der Webseite, für Konten, die nicht von der Kompanie sind,
     * und bei Multisite für Konten, die auch zu anderen Websites gehören: Über eine neue E-Mail-Adresse oder ein neues
     * Passwort ließe sich sonst ein Konto mit mehr Rechten übernehmen.
     */
    private static function needsWpRight(\WP_User $target): bool
    {
        $id = (int) $target->ID;
        if (is_super_admin($id) || array_filter(self::WEBSITE_CAPS, static fn (string $cap): bool => user_can($target, $cap)) !== []) {
            return true;
        }
        if (is_multisite() && count(get_blogs_of_user($id)) > 1) {
            return true;
        }
        return get_user_meta($id, self::key(self::ACCOUNT_META), true) !== '1';
    }

    /** @param array<mixed> $d Handelt die App selbst, oder hat die Person das Recht in der App? */
    private static function allowed(array $d): bool
    {
        return ($d['system'] ?? false) === true || ($d['app_right'] ?? false) === true;
    }

    /** @param array<mixed> $d */
    private static function actorCan(array $d, string $cap, mixed ...$args): bool
    {
        $actor = $d['actor'] ?? null;
        return is_int($actor) && $actor > 0 && user_can($actor, $cap, ...$args);
    }

    /** @param array<mixed> $d */
    private static function text(array $d, string $key, bool $trim = true): string
    {
        $v = $d[$key] ?? '';
        return is_string($v) ? ($trim ? trim($v) : $v) : '';
    }
}
