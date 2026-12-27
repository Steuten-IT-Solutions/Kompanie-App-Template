<?php

declare(strict_types=1);

namespace KompanieApp\WordPress;

use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles as AppRoles;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\PersonName;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\AuthContext;
use KompanieApp\Core\Port\UserDirectory;

/**
 * WordPress-Benutzer als Benutzerverzeichnis der App.
 *
 * Die Rolle in der App steht in der Benutzer-Option ROLE_META (je Website, auch bei Multisite;
 * Schlüssel aus Domain\RoleService), die Rechte dazu kommen aus der App. Admin ist, wer WordPress-Administrator ist. Ältere Installationen hatten
 * die Rolle als WP-Rolle (kompanie_member/_organizer/_manager); solange das Meta fehlt, gilt diese.
 */
final class WpUsers implements UserDirectory, AuthContext
{
    public const ROLE_META = 'kompanie_app_role';

    /**
     * Markiert Konten der Kompanie (je Website): von der App angelegt, aus früheren WP-Rollen übernommen
     * oder von jemandem mit dem WP-Recht zugeordnet. Nur deren Passwort setzt auch zurück, wer das
     * Recht „Mitglieder anlegen“ nur über seine Rolle in der App hat; sonst könnte er ein beliebiges
     * Konto der Webseite erst zum Mitglied machen und dann übernehmen.
     */
    public const ACCOUNT_META = 'kompanie_app_account';

    /** Schlüssel in usermeta: mit dem Präfix der Website (wie update_user_option ohne global). */
    public static function metaKey(): string
    {
        global $wpdb;
        return $wpdb->get_blog_prefix() . self::ROLE_META;
    }

    /**
     * Frühere WP-Rolle zu einer Rolle der App: Wird der Programmcode auf eine Version vor Issue #28
     * zurückgerollt, behalten Mitglieder, Verwalter und Leitung so ihre Rechte.
     */
    /** Wer eines dieser WP-Rechte hat, gilt als Benutzer der Webseite (Passwort nur mit WP-Recht). */
    private const WEBSITE_CAPS = ['edit_posts', 'list_users', 'edit_users', 'create_users', 'promote_users', 'manage_options'];

    /** Frühere WP-Rechte der App (vor #28), auch über eigene WP-Rollen vergeben, z. B. mit einem Rollen-Plugin. */
    public const LEGACY_CAPS = [Roles::CAP_MEMBER, Roles::CAP_MANAGE, Roles::CAP_EVENTS];

    private const LEGACY_WP_ROLES = [AppRoles::MEMBER => Roles::ROLE_MEMBER, AppRoles::ORGANIZER => Roles::ROLE_ORGANIZER, AppRoles::MANAGER => Roles::ROLE_MANAGER];

    /**
     * @param (\Closure(string, int): array<int, Capability>)|null $capabilities Rechte je Grundrolle und Benutzer-ID, mit den
     *        Zusatzrollen aus der Tabelle des Kerns (Domain\RoleService::capabilitiesFor; keine eigenen WP-Rollen dafür)
     * @param (\Closure(string): bool)|null $known Gibt es die Rolle in der App? (für frühere WP-Rollen)
     * @param (\Closure(string): bool)|null $promotable Lässt sich die Rolle mit „Mitglieder anlegen“ zum Mitglied machen?
     *        (Domain\RoleService::promotable)
     */
    public function __construct(
        private readonly ?\Closure $capabilities = null,
        private readonly ?\Closure $known = null,
        private readonly ?\Closure $promotable = null,
    ) {
    }

    public function currentUser(): ?User
    {
        $u = wp_get_current_user();
        return $u->exists() ? $this->toUser($u) : null;
    }

    public function find(int $id): ?User
    {
        $u = $id > 0 ? get_userdata($id) : false;
        // Multisite: nur Benutzer dieser Seite (sonst wären Konten des ganzen Netzwerks erreichbar).
        if (!$u || (is_multisite() && !is_user_member_of_blog($id))) {
            return null;
        }
        return $this->toUser($u);
    }

    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        // Benutzer und Benutzer-Optionen mit zwei Abfragen in den Objekt-Cache holen; sonst kosten get_userdata()
        // und die Rechte (get_user_meta) je Konto eigene Abfragen.
        cache_users($ids);
        $out = [];
        foreach ($ids as $id) {
            $user = $this->find($id);
            if ($user !== null) {
                $out[$id] = $user;
            }
        }
        return $out;
    }

    public function emails(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        cache_users($ids);
        $out = [];
        foreach ($ids as $id) {
            $user = get_userdata($id);
            if ($user instanceof \WP_User) {
                $out[$id] = (string) $user->user_email;
            }
        }
        return $out;
    }

    public function list(bool $includeGuests): array
    {
        // all_with_meta: WordPress lädt die Benutzer-Optionen aller Treffer vorab (cache_users), statt beim Lesen
        // der Rechte und der Rolle in der App je Konto eine Abfrage zu stellen.
        $args = ['orderby' => 'display_name', 'order' => 'ASC', 'fields' => 'all_with_meta'];
        if (!$includeGuests) {
            // Nur Konten mit einer Rolle in der App: neues Meta, alte WP-Rollen (noch nicht übernommen)
            // oder Administratoren. Ob die Rolle Mitglied ist, prüft der Kern.
            $args['meta_query'] = [['key' => self::metaKey(), 'compare' => 'EXISTS']];
            $ids = get_users(['meta_query' => $args['meta_query'], 'fields' => 'ID']);
            $legacy = get_users(['role__in' => [Roles::ROLE_MEMBER, Roles::ROLE_ORGANIZER, Roles::ROLE_MANAGER, 'administrator'], 'fields' => 'ID']);
            $legacyCaps = get_users(['capability__in' => self::LEGACY_CAPS, 'fields' => 'ID']);
            $ids = array_values(array_unique(array_map('intval', array_merge($ids, $legacy, $legacyCaps))));
            if ($ids === []) {
                return [];
            }
            unset($args['meta_query']);
            $args['include'] = $ids;
        }
        $args = apply_filters('kompanie_app_members_query_args', $args);
        return array_values(array_map(fn (\WP_User $u): User => $this->toUser($u), get_users($args)));
    }

    public function create(string $firstName, string $lastName, string $login, string $email, string $password, string $role = AppRoles::MEMBER): int
    {
        $name = PersonName::join($firstName, $lastName);
        $id = wp_insert_user([
            'user_login' => $login,
            'user_pass' => $password,
            'user_email' => $email,
            'display_name' => $name,
            'nickname' => $name,
            'first_name' => $firstName,
            'last_name' => $lastName,
            // Die frühere WP-Rolle nur für Mitglieder (Rückfall bei einem Zurückrollen); andere Rollen sind Abonnenten.
            'role' => $role === AppRoles::MEMBER ? Roles::ROLE_MEMBER : 'subscriber',
        ]);
        if (is_wp_error($id)) {
            throw new \DomainException($id->get_error_message());
        }
        update_user_option((int) $id, self::ROLE_META, $role, false);
        update_user_option((int) $id, self::ACCOUNT_META, '1', false);
        return (int) $id;
    }

    /**
     * Konto wie create(), danach der Hash aus der Selbstregistrierung (password_hash, bcrypt) statt eines Passworts.
     * WordPress prüft solche Hashes selbst: ab 6.8 über password_verify(), davor über phpass, das für Hashes ohne eigenes
     * Präfix auf crypt() zurückfällt. Beim ersten Anmelden schreibt WordPress ihn in sein eigenes Format um.
     */
    public function createWithPasswordHash(string $firstName, string $lastName, string $login, string $email, string $passwordHash, string $role = AppRoles::MEMBER): int
    {
        global $wpdb;
        if (password_get_info($passwordHash)['algo'] === null) {
            throw new \DomainException(I18n::t('Ungültiger Passwort-Hash.'));
        }
        // Zufälliges Passwort, das niemand kennt; gleich danach durch den Hash ersetzt.
        $id = $this->create($firstName, $lastName, $login, $email, wp_generate_password(32, true, true), $role);
        $wpdb->update($wpdb->users, ['user_pass' => $passwordHash, 'user_activation_key' => ''], ['ID' => $id]);
        clean_user_cache($id);
        return $id;
    }

    public function canAssignAdmin(): bool
    {
        return false;
    }

    public function setRole(int $id, string $role): void
    {
        $user = get_userdata($id);
        if (!$user || $this->find($id) === null) {
            throw new \DomainException(I18n::t('Benutzer nicht gefunden.'));
        }
        if ($role === AppRoles::ADMIN || in_array('administrator', (array) $user->roles, true) || is_super_admin($id)) {
            throw new \DomainException(I18n::t('Administratoren werden im WordPress-Backend verwaltet.'));
        }
        // Wer handelt, braucht das Recht in WordPress oder über seine Rolle in der App (der Kern hat die
        // Regeln der App schon geprüft). Ohne angemeldeten Benutzer (WP-CLI, Einrichtung) gilt das nicht.
        // Zum Mitglied machen (z. B. Anwärter) darf auch, wer Konten anlegen darf, wenn die Rolle dafür freigegeben ist (Issue #23).
        $from = $this->find($id)?->role;
        $promotion = $role === AppRoles::MEMBER && $from !== null && $this->promotable !== null && ($this->promotable)($from)
            && $this->currentUser()?->can(Capability::CreateUsers);
        if (!$promotion && !$this->actorMay('promote_user', $id, Capability::PromoteUsers)) {
            throw new \DomainException(I18n::t('Diesen Benutzer darfst du in WordPress nicht ändern.'));
        }
        update_user_option($id, self::ROLE_META, $role, false);
        if (get_current_user_id() === 0 || current_user_can('promote_user', $id)) {
            update_user_option($id, self::ACCOUNT_META, '1', false);
        }
        $user->remove_role(Roles::ROLE_MANAGER);
        $user->remove_role(Roles::ROLE_ORGANIZER);
        $user->remove_role(Roles::ROLE_MEMBER);
        if (isset(self::LEGACY_WP_ROLES[$role])) {
            $user->add_role(self::LEGACY_WP_ROLES[$role]);
        }
        // Ein Konto ohne jede Rolle kann sich nicht sinnvoll anmelden.
        if (empty($user->roles)) {
            $user->add_role('subscriber');
        }
        clean_user_cache($id);
    }

    public function countAdmins(): int
    {
        return count(get_users(['role' => 'administrator', 'fields' => 'ID']));
    }

    public function verifyPassword(int $id, string $password): bool
    {
        $u = get_userdata($id);
        return $u && wp_check_password($password, $u->user_pass, $id);
    }

    public function setPassword(int $id, string $password): void
    {
        $actor = get_current_user_id();
        if ($actor !== 0 && $actor !== $id) {
            // Siehe needsWpRight(): sonst genügt das Recht „Mitglieder anlegen“ der Rolle in der App.
            $may = $this->needsWpRight($id) ? current_user_can('edit_user', $id) : $this->actorMay('edit_user', $id, Capability::CreateUsers);
            if (!$may || $this->find($id) === null) {
                throw new \DomainException(I18n::t('Das Passwort dieses Benutzers darfst du in WordPress nicht ändern.'));
            }
        }
        wp_set_password($password, $id);
        \WP_Session_Tokens::get_instance($id)->destroy_all();
        clean_user_cache($id);
    }

    /** Wie setPassword(), mit dem Hash aus einer freigegebenen Selbstregistrierung (wie createWithPasswordHash). */
    public function setPasswordHash(int $id, string $passwordHash): void
    {
        global $wpdb;
        if (password_get_info($passwordHash)['algo'] === null) {
            throw new \DomainException(I18n::t('Ungültiger Passwort-Hash.'));
        }
        $actor = get_current_user_id();
        if ($actor !== 0 && $actor !== $id) {
            $may = $this->needsWpRight($id) ? current_user_can('edit_user', $id) : $this->actorMay('edit_user', $id, Capability::CreateUsers);
            if (!$may || $this->find($id) === null) {
                throw new \DomainException(I18n::t('Das Passwort dieses Benutzers darfst du in WordPress nicht ändern.'));
            }
        }
        $wpdb->update($wpdb->users, ['user_pass' => $passwordHash, 'user_activation_key' => ''], ['ID' => $id]);
        \WP_Session_Tokens::get_instance($id)->destroy_all();
        clean_user_cache($id);
    }

    public function idsForLogin(string $loginOrEmail): array
    {
        $u = get_user_by('login', $loginOrEmail) ?: get_user_by('email', $loginOrEmail);
        return $u ? [(int) $u->ID] : [];
    }

    public function loginExists(string $login): bool
    {
        return (bool) username_exists($login);
    }

    public function emailExists(string $email): bool
    {
        return (bool) email_exists($email);
    }

    public function profile(int $id): ?array
    {
        $u = $this->find($id) !== null ? get_userdata($id) : false;
        if (!$u) {
            return null;
        }
        [$first, $last] = self::names($u);
        return ['name' => (string) $u->display_name, 'first_name' => $first, 'last_name' => $last, 'login' => (string) $u->user_login, 'email' => (string) $u->user_email];
    }

    public function canChangeLogin(): bool
    {
        return true;
    }

    public function updateProfile(int $id, string $firstName, string $lastName, string $email, ?string $login): void
    {
        $user = get_userdata($id);
        if (!$user || $this->find($id) === null) {
            throw new \DomainException(I18n::t('Benutzer nicht gefunden.'));
        }
        $this->guardAccount($id, I18n::t('Diesen Benutzer darfst du in WordPress nicht ändern.'));
        $rename = $login !== null && $login !== $user->user_login;
        if ($rename && in_array(strtolower($login), array_map('strtolower', (array) apply_filters('illegal_user_logins', [])), true)) {
            throw new \DomainException(I18n::t('Dieser Benutzername ist in WordPress nicht erlaubt.'));
        }
        $name = PersonName::join($firstName, $lastName);
        $res = wp_update_user(['ID' => $id, 'display_name' => $name, 'nickname' => $name, 'first_name' => $firstName, 'last_name' => $lastName, 'user_email' => $email]);
        if (is_wp_error($res)) {
            throw new \DomainException($res->get_error_message());
        }
        clean_user_cache($id);
        if ($rename) {
            $this->rename($user, $login);
        }
    }

    /**
     * Benutzername ändern; die ID und damit alle Daten bleiben. wp_update_user() schreibt user_login nicht (nur beim
     * Anlegen), daher direkt in der Tabelle. Hat WordPress den Namen in Adressen (user_nicename, z. B. /author/…) aus dem
     * alten Benutzernamen gebildet, wird er wie beim Anlegen neu gebildet. Danach sind alle Sitzungen beendet (das
     * Anmelde-Cookie enthält den Benutzernamen); dieses Gerät erneuert der Kern über afterPasswordChange().
     */
    private function rename(\WP_User $old, string $login): void
    {
        global $wpdb;
        $data = ['user_login' => $login];
        $derived = sanitize_title(mb_substr((string) $old->user_login, 0, 50));
        if (preg_match('/^' . preg_quote($derived, '/') . '(-\d+)?$/', (string) $old->user_nicename) === 1) {
            $data['user_nicename'] = $this->uniqueNicename(sanitize_title(mb_substr($login, 0, 50)), (int) $old->ID);
        }
        if ($wpdb->update($wpdb->users, $data, ['ID' => (int) $old->ID]) === false) {
            throw new \DomainException(I18n::t('Der Benutzername ließ sich nicht speichern.'));
        }
        // Mit dem alten Objekt: clean_user_cache() entfernt auch die Zuordnung alter Benutzername → ID.
        clean_user_cache($old);
        \WP_Session_Tokens::get_instance((int) $old->ID)->destroy_all();
    }

    /** Wie wp_insert_user(): bei Bedarf mit -2, -3 … */
    private function uniqueNicename(string $base, int $id): string
    {
        global $wpdb;
        $taken = static fn (string $n): bool => (bool) $wpdb->get_var($wpdb->prepare("SELECT ID FROM $wpdb->users WHERE user_nicename = %s AND ID <> %d LIMIT 1", $n, $id));
        $nicename = $base;
        for ($suffix = 2; $taken($nicename); $suffix++) {
            $nicename = mb_substr($base, 0, 49 - strlen((string) $suffix)) . "-$suffix";
        }
        return $nicename;
    }

    /**
     * Rolle in der App entfernen, Konto-Markierung löschen, alle Sitzungen beenden. Der WordPress-Benutzer bleibt
     * (Entscheidung zu Issue #24): Er kann auch Beiträge haben oder anders zur Webseite gehören.
     */
    public function removeAccount(int $id): void
    {
        $user = get_userdata($id);
        if (!$user || $this->find($id) === null) {
            throw new \DomainException(I18n::t('Benutzer nicht gefunden.'));
        }
        if (in_array('administrator', (array) $user->roles, true) || is_super_admin($id)) {
            throw new \DomainException(I18n::t('Administratoren werden im WordPress-Backend verwaltet.'));
        }
        if ($id !== get_current_user_id()) { // das eigene Konto löscht jede Person selbst (FormerMemberService::deleteOwn)
            $this->guardAccount($id, I18n::t('Diesen Benutzer darfst du in WordPress nicht aus der App entfernen.'));
        }
        global $wpdb;
        // Rolle Gast fest eintragen statt löschen: Ohne Eintrag gälten sonst frühere WP-Rollen bzw. -Rechte der App weiter
        // (legacyRole, z. B. kompanie_member über eine eigene WP-Rolle).
        update_user_option($id, self::ROLE_META, AppRoles::GUEST, false);
        delete_user_meta($id, $wpdb->get_blog_prefix() . self::ACCOUNT_META);
        $user->remove_role(Roles::ROLE_MANAGER);
        $user->remove_role(Roles::ROLE_ORGANIZER);
        $user->remove_role(Roles::ROLE_MEMBER);
        if (empty($user->roles)) {
            $user->add_role('subscriber');
        }
        \WP_Session_Tokens::get_instance($id)->destroy_all();
        clean_user_cache($id);
    }

    /**
     * Ehemaliges Mitglied: Rolle Gast in der App, frühere WP-Rollen der App entfernen, alle Sitzungen beenden. Anders als
     * removeAccount() bleibt die Konto-Markierung: Das Konto gehört weiter zur Kompanie, wieder aufnehmen darf deshalb
     * auch, wer nur „Mitglieder anlegen“ aus der App hat. Die Anmeldung an der Webseite sperrt WordPress nicht; in der App
     * sieht die Person nur, was Gäste sehen.
     */
    public function deactivate(int $id): void
    {
        $user = get_userdata($id);
        if (!$user || $this->find($id) === null) {
            throw new \DomainException(I18n::t('Benutzer nicht gefunden.'));
        }
        if (in_array('administrator', (array) $user->roles, true) || is_super_admin($id)) {
            throw new \DomainException(I18n::t('Administratoren werden im WordPress-Backend verwaltet.'));
        }
        if ($id !== get_current_user_id()) { // wie removeAccount(): das eigene Konto
            $this->guardAccount($id, I18n::t('Diesen Benutzer darfst du in WordPress nicht ändern.'), Capability::ManageFormer);
        }
        update_user_option($id, self::ROLE_META, AppRoles::GUEST, false);
        $user->remove_role(Roles::ROLE_MANAGER);
        $user->remove_role(Roles::ROLE_ORGANIZER);
        $user->remove_role(Roles::ROLE_MEMBER);
        if (empty($user->roles)) {
            $user->add_role('subscriber');
        }
        \WP_Session_Tokens::get_instance($id)->destroy_all();
        clean_user_cache($id);
    }

    /** Registriert am und die Sitzungen (Anmeldung, Ablauf, IP, Browser; ohne Schlüssel); den Benutzer verwaltet WordPress. */
    public function accountData(int $id): array
    {
        $user = get_userdata($id);
        if (!$user) {
            return [];
        }
        $sessions = array_values(array_map(
            static fn (array $s): array => array_intersect_key($s, ['login' => 1, 'expiration' => 1, 'ip' => 1, 'ua' => 1]),
            \WP_Session_Tokens::get_instance($id)->get_all(),
        ));
        return ['registered' => (string) $user->user_registered, 'sessions' => $sessions];
    }

    /** Der Benutzer der Webseite gehört WordPress (Anmeldung, E-Mail-Adresse): nur die Sitzungen beenden. */
    public function forgetLogin(int $id): void
    {
        if (get_userdata($id)) {
            \WP_Session_Tokens::get_instance($id)->destroy_all();
        }
    }

    /** Wieder aufnehmen: Rolle in der App (und für Mitglieder die frühere WP-Rolle) setzen, geprüft wie deactivate(). */
    public function reactivate(int $id, string $role): void
    {
        $user = get_userdata($id);
        if (!$user || $this->find($id) === null) {
            throw new \DomainException(I18n::t('Benutzer nicht gefunden.'));
        }
        if ($role === AppRoles::ADMIN) {
            throw new \DomainException(I18n::t('Administratoren werden im WordPress-Backend verwaltet.'));
        }
        $this->guardAccount($id, I18n::t('Diesen Benutzer darfst du in WordPress nicht ändern.'), Capability::ManageFormer);
        update_user_option($id, self::ROLE_META, $role, false);
        if (isset(self::LEGACY_WP_ROLES[$role])) {
            $user->add_role(self::LEGACY_WP_ROLES[$role]);
        }
        clean_user_cache($id);
    }

    /**
     * Braucht das Ändern dieses Kontos das Recht aus WordPress (statt „Mitglieder anlegen“ aus der App)? Ja für Benutzer
     * der Webseite (Redakteure, Administratoren, eigene WP-Rollen), für Konten, die nicht von der Kompanie sind
     * (ACCOUNT_META), und bei Multisite für Konten, die auch zu anderen Seiten des Netzwerks gehören: Dort könnten sie
     * mehr Rechte haben (z. B. Administrator), und über eine geänderte E-Mail oder ein neues Passwort ließe sich ihr
     * Konto übernehmen. WordPress selbst lässt deshalb nur Netzwerk-Admins fremde Benutzer bearbeiten.
     */
    private function needsWpRight(int $id): bool
    {
        $target = get_userdata($id);
        if (!$target || is_super_admin($id) || array_filter(self::WEBSITE_CAPS, static fn (string $cap): bool => user_can($target, $cap)) !== []) {
            return true;
        }
        if (is_multisite() && count(get_blogs_of_user($id)) > 1) {
            return true;
        }
        global $wpdb;
        return get_user_meta($id, $wpdb->get_blog_prefix() . self::ACCOUNT_META, true) !== '1';
    }

    /**
     * Wie beim Passwort: Benutzer der Webseite (Redakteure usw.) oder Konten, die nicht von der Kompanie sind, nur mit
     * dem Recht aus WordPress; Konten der Kompanie auch mit „Mitglieder anlegen“ aus der App (beim Stilllegen und Wieder
     * aufnehmen als Ehemalige auch mit „Ehemalige verwalten“, $alsoAppCap).
     */
    private function guardAccount(int $id, string $message, ?Capability $alsoAppCap = null): void
    {
        $actor = get_current_user_id();
        if ($actor === 0) {
            return;
        }
        $may = $this->needsWpRight($id)
            ? current_user_can('edit_user', $id)
            : $this->actorMay('edit_user', $id, Capability::CreateUsers) || ($alsoAppCap !== null && $this->actorMay('edit_user', $id, $alsoAppCap));
        if (!$may) {
            throw new \DomainException($message);
        }
    }

    /** Darf der angemeldete Benutzer das: in WordPress (z. B. promote_user) oder über seine Rolle in der App? */
    private function actorMay(string $wpCap, int $id, Capability $appCap): bool
    {
        if (get_current_user_id() === 0 || current_user_can($wpCap, $id)) {
            return true;
        }
        return (bool) $this->currentUser()?->can($appCap);
    }

    /**
     * Rolle in der App: Administrator, sonst das Meta, sonst die frühere WP-Rolle. Bei Multisite nur
     * für Mitglieder dieser Website (wer entfernt wurde, behält sonst die gespeicherte Rolle).
     */
    public static function role(\WP_User $u): string
    {
        if (in_array('administrator', (array) $u->roles, true) || is_super_admin((int) $u->ID)) {
            return AppRoles::ADMIN;
        }
        if (is_multisite() && !is_user_member_of_blog((int) $u->ID)) {
            return AppRoles::GUEST;
        }
        $meta = get_user_meta((int) $u->ID, self::metaKey(), true);
        // admin nur über WordPress, nie über das Meta.
        if (is_string($meta) && $meta !== '' && $meta !== AppRoles::ADMIN) {
            return $meta;
        }
        return self::legacyRole($u);
    }

    private static function hasNoMeta(\WP_User $u): bool
    {
        $meta = get_user_meta((int) $u->ID, self::metaKey(), true);
        return !is_string($meta) || $meta === '';
    }

    /**
     * Rolle nach den früheren WP-Rollen und -Rechten der App (vor Issue #28), wie damals über die Rechte
     * bestimmt: Sie können auch über andere WP-Rollen vergeben sein (z. B. kompanie_member für Redakteure).
     */
    public static function legacyRole(\WP_User $u): string
    {
        $roles = (array) $u->roles;
        return match (true) {
            in_array(Roles::ROLE_MANAGER, $roles, true) || user_can($u, Roles::CAP_MANAGE) => AppRoles::MANAGER,
            in_array(Roles::ROLE_ORGANIZER, $roles, true) || user_can($u, Roles::CAP_EVENTS) => AppRoles::ORGANIZER,
            in_array(Roles::ROLE_MEMBER, $roles, true) || user_can($u, Roles::CAP_MEMBER) => AppRoles::MEMBER,
            default => AppRoles::GUEST,
        };
    }

    private function toUser(\WP_User $u): User
    {
        $role = self::role($u);
        // Frühere WP-Rolle (Verwalter/Leitung), die es in dieser Installation nicht gibt (neu eingerichtet):
        // wie Mitglied statt ganz ohne Rechte.
        if ($this->known !== null && !($this->known)($role) && self::hasNoMeta($u) && $role !== AppRoles::GUEST) {
            $role = AppRoles::MEMBER;
        }
        $caps = $this->capabilities !== null ? ($this->capabilities)($role, (int) $u->ID) : AppRoles::templateCapabilities($role);
        // Rechte, die WordPress selbst vergibt (z. B. ein Redakteur mit „Benutzer anlegen“), gelten weiter. create_users
        // öffnet in der App auch E-Mail und Telefon der Mitglieder: Wer das für Rollen der Webseite nicht will, kürzt die
        // Liste mit dem Filter kompanie_app_wp_capability_map (z. B. return []).
        $wp = ['create_users' => Capability::CreateUsers, 'promote_users' => Capability::PromoteUsers, 'manage_options' => Capability::ManageSettings];
        $wp = apply_filters('kompanie_app_wp_capability_map', $wp, $u);
        foreach (is_array($wp) ? $wp : [] as $wpCap => $cap) {
            if (!is_string($wpCap) || !$cap instanceof Capability) {
                continue;
            }
            if (!in_array($cap, $caps, true) && user_can($u, $wpCap)) {
                $caps[] = $cap;
            }
        }
        // Konten anlegen und Rollen vergeben setzen Konten sehen voraus (Capability::READ_OF): Wem WordPress eines davon gibt,
        // der sieht die Konten auch.
        if ((in_array(Capability::CreateUsers, $caps, true) || in_array(Capability::PromoteUsers, $caps, true)) && !in_array(Capability::ViewAccounts, $caps, true)) {
            $caps[] = Capability::ViewAccounts;
        }
        // Ehemalige verwaltete früher, wer Mitglieder anlegt: Wem WordPress das gibt, der behält auch das (wie die Migration
        // RoleService::migrateFormerRights für die Rollen der App).
        if (is_array($wp) && ($wp['create_users'] ?? null) === Capability::CreateUsers && user_can($u, 'create_users') && !in_array(Capability::ManageFormer, $caps, true)) {
            $caps[] = Capability::ManageFormer;
        }
        // Wer die Einstellungen der Webseite verwaltet, ist dort Admin und sieht auch die Nutzungsauswertung (Issue #175) und
        // das Änderungsprotokoll.
        foreach ([Capability::ViewActivity, Capability::ViewChanges] as $adminCap) {
            if (in_array(Capability::ManageSettings, $caps, true) && !in_array($adminCap, $caps, true)) {
                $caps[] = $adminCap;
            }
        }
        [$first, $last] = self::names($u);
        return new User((int) $u->ID, (string) $u->display_name, (string) $u->user_login, $role, $caps, $first, $last);
    }

    /**
     * Vor- und Nachname aus dem WordPress-Profil; fehlen beide (z. B. im Backend ohne angelegt), aus dem Anzeigenamen
     * geteilt: das letzte Wort ist der Nachname.
     *
     * @return array{0: string, 1: string}
     */
    private static function names(\WP_User $u): array
    {
        $first = trim((string) $u->first_name);
        $last = trim((string) $u->last_name);
        return $first === '' && $last === '' ? PersonName::split((string) $u->display_name) : [$first, $last];
    }

    /**
     * Konten der Kompanie hat die App früher am ersten Leerzeichen geteilt („Hans | Peter Schulz“). Einmal auf das
     * letzte Wort als Nachname umstellen („Hans Peter | Schulz“), aber nur, wo Vor- und Nachname noch genau so stehen;
     * von Hand im Profil gepflegte Namen bleiben.
     *
     * @return int umgestellte Konten
     */
    public static function splitLegacyNames(): int
    {
        global $wpdb;
        $count = 0;
        foreach (get_users(['meta_key' => $wpdb->get_blog_prefix() . self::ACCOUNT_META, 'meta_value' => '1', 'fields' => 'all_with_meta']) as $u) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $u->display_name));
            $old = explode(' ', $name, 2);
            if (count(explode(' ', $name)) < 3 || (string) $u->first_name !== $old[0] || (string) $u->last_name !== ($old[1] ?? '')) {
                continue;
            }
            [$first, $last] = PersonName::split($name);
            update_user_meta((int) $u->ID, 'first_name', $first);
            update_user_meta((int) $u->ID, 'last_name', $last);
            clean_user_cache((int) $u->ID);
            $count++;
        }
        return $count;
    }
}
