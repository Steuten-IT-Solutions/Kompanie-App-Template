<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Anmeldung der App über die Anmeldeseite von WordPress: Schutz-Plugins und zweiter Faktor der Webseite gelten auch für die
 * App. Nach der Anmeldung bekommt die App einen Einmalcode über den Browser und löst ihn direkt beim Server ein.
 */
final class Login
{
    public const QUERY = 'kompanie-verbindung';
    private const CODE_PREFIX = 'kompanie_verbindung_code_';
    private const CODE_LIFETIME = 120;
    /** Merkt im Browser, dass die Anmeldung aus der App kommt (rememberStart). */
    private const START_COOKIE = 'kompanie_verbindung_anmelden';
    private const START_LIFETIME = HOUR_IN_SECONDS;
    /** Dasselbe am Konto, wenn aus der App heraus ein neues Passwort angefordert wurde: So lange gilt der Link von WordPress. */
    private const RESET_PREFIX = 'kompanie_verbindung_app_';
    /** Länger lassen Chrome und Edge Cookies nicht zu. */
    private const LIFETIME = 400 * DAY_IN_SECONDS;
    private const RENEW_AFTER = 30 * DAY_IN_SECONDS;

    public static function init(): void
    {
        add_filter('auth_cookie_expiration', [self::class, 'expiration'], 10, 3);
        // Erst bei init und mit der letzten Priorität: Plugins zum Umleiten nach der Anmeldung (z. B. auf die vorige Seite)
        // tragen sich früher ein und schickten die Person sonst an der App vorbei.
        add_action('init', static function (): void {
            add_filter('login_redirect', [self::class, 'redirectAfterLogin'], PHP_INT_MAX, 3);
        }, PHP_INT_MAX);
        add_action('retrieve_password_key', [self::class, 'rememberReset']);
        add_action('login_footer', [self::class, 'checkRememberMe']);
        add_action('init', [self::class, 'route'], 20);
        add_action('template_redirect', [self::class, 'maybeRenew'], 0);
    }

    /** „Angemeldet bleiben“ hält 400 statt 14 Tage; ohne den Haken bleibt es bei 2 Tagen. */
    public static function expiration(int $length, int $userId, bool $remember): int
    {
        return $remember && Link::current() !== null ? max($length, self::LIFETIME) : $length;
    }

    public static function checkRememberMe(): void
    {
        $redirect = isset($_REQUEST['redirect_to']) && is_string($_REQUEST['redirect_to']) ? wp_unslash($_REQUEST['redirect_to']) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        if (str_contains($redirect, self::QUERY . '=') || ($redirect === '' && self::started())) {
            echo "<script>(function(){var r=document.getElementById('rememberme');if(r){r.checked=true;}})();</script>\n";
        }
    }

    public static function route(): void
    {
        $step = $_GET[self::QUERY] ?? null; // phpcs:ignore WordPress.Security.NonceVerification -- signiert bzw. an state gebunden
        if (!is_string($step)) {
            return;
        }
        $link = Link::current();
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        if ($link === null) {
            wp_safe_redirect(home_url('/'));
            exit;
        }
        if ($step === 'anmelden') {
            self::redirect(self::start($link['app']));
        }
        if ($step === 'app') {
            self::redirect(self::appLogin($link['app']));
        }
        if ($step === 'news') {
            News::openEditor();
        }
        if ($step === 'abmelden') {
            self::logout();
            self::redirect($link['app']);
        }
    }

    /** Adresse der App liegt oft auf einer anderen Domain (wp_safe_redirect ließe sie nicht zu); sie kommt aus der Verbindung. */
    private static function redirect(string $url): never
    {
        wp_redirect($url, 303); // phpcs:ignore WordPress.Security.SafeRedirect
        exit;
    }

    private static function start(string $app): string
    {
        $state = isset($_GET['state']) && is_string($_GET['state']) ? $_GET['state'] : ''; // phpcs:ignore WordPress.Security.NonceVerification
        if (preg_match('/^[a-f0-9]{64}$/', $state) !== 1) {
            return $app;
        }
        if (!is_user_logged_in()) {
            self::rememberStart(true);
            return wp_login_url(add_query_arg([self::QUERY => 'anmelden', 'state' => $state], home_url('/')));
        }
        $id = get_current_user_id();
        if (is_multisite() && !is_user_member_of_blog($id)) {
            wp_die('Dein Konto gehört nicht zu dieser Webseite.', '', ['response' => 403]);
        }
        self::maybeRenew();
        self::rememberStart(false);
        return self::issue($id, wp_get_session_token(), $state, self::remembered(), $app);
    }

    /**
     * Nach der Anmeldung zurück in die App, wenn sie dort begonnen hat. WordPress verliert das Ziel bei „Passwort vergessen“:
     * Der Link „Anmelden“ danach führt ins Profil auf der Webseite. Ein ausdrücklich verlangtes anderes Ziel bleibt.
     */
    public static function redirectAfterLogin(mixed $to, mixed $requested, mixed $user): mixed
    {
        if (Link::current() === null) {
            return $to;
        }
        $requested = is_string($requested) ? $requested : '';
        // Auch vor dem Anmelden: WordPress schreibt das Ergebnis dann in das Formular.
        if (str_starts_with($requested, home_url('/')) && str_contains($requested, self::QUERY . '=')) {
            return $requested;
        }
        if (!$user instanceof \WP_User) {
            return $to;
        }
        // Ohne Ziel steht im Formular die Übersicht des Backends. Wollte jemand wirklich dorthin, steht sie in der Adresse der
        // Anmeldeseite.
        $none = $requested === '' || ($requested === admin_url() && !str_contains((string) wp_get_raw_referer(), 'redirect_to='));
        if (!$none || (!self::started() && get_transient(self::RESET_PREFIX . $user->ID) === false)) {
            return $to;
        }
        delete_transient(self::RESET_PREFIX . $user->ID);
        return add_query_arg(self::QUERY, 'app', home_url('/'));
    }

    /** Neues Passwort angefordert: Der Link aus der Mail öffnet sich womöglich in einem anderen Browser, ohne das Cookie. */
    public static function rememberReset(mixed $login): void
    {
        $user = self::started() && is_string($login) ? get_user_by('login', $login) : false;
        if ($user) {
            set_transient(self::RESET_PREFIX . $user->ID, 1, DAY_IN_SECONDS);
        }
    }

    private static function started(): bool
    {
        return isset($_COOKIE[self::START_COOKIE]) && Link::current() !== null;
    }

    private static function rememberStart(bool $on): void
    {
        if (headers_sent() || (!$on && !isset($_COOKIE[self::START_COOKIE]))) {
            return;
        }
        setcookie(self::START_COOKIE, $on ? '1' : '', ['expires' => $on ? time() + self::START_LIFETIME : 1, 'path' => '/', 'domain' => (string) COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
    }

    /** Anmeldung in der App neu beginnen: Nur sie kann den Zufallswert (state) dafür ausgeben. */
    private static function appLogin(string $app): string
    {
        return $app . (str_contains($app, '?') ? '&' : '?') . http_build_query(['r' => '/wordpress/anmelden']);
    }

    /** Einmalcode anlegen; gespeichert wird nur sein Prüfwert. */
    public static function issue(int $userId, string $sessionToken, string $state, bool $remember, string $app): string
    {
        $code = bin2hex(random_bytes(32));
        set_transient(self::CODE_PREFIX . hash('sha256', $code), ['user' => $userId, 'state' => hash('sha256', $state), 'session' => hash('sha256', $sessionToken), 'remember' => $remember], self::CODE_LIFETIME);
        $separator = str_contains($app, '?') ? '&' : '?';
        return $app . $separator . http_build_query(['r' => '/wordpress/zurueck', 'code' => $code, 'state' => $state]);
    }

    /**
     * Einmalcode einlösen (Nachricht der App).
     *
     * @return array{account: array<string, mixed>, session: string, remember: bool}|null
     */
    public static function redeem(string $code, string $state): ?array
    {
        $key = self::CODE_PREFIX . hash('sha256', $code);
        $entry = get_transient($key);
        // Nur wer ihn wirklich löscht, hat ihn eingelöst: Der Code gilt auch bei zwei Anfragen zugleich nur einmal.
        if (!is_array($entry) || !delete_transient($key) || !hash_equals((string) $entry['state'], hash('sha256', $state))) {
            return null;
        }
        $user = get_userdata((int) $entry['user']);
        // Inzwischen abgemeldet? Dann gilt auch der Code nicht mehr.
        if (!$user || !in_array($entry['session'], Accounts::sessions((int) $user->ID), true)) {
            return null;
        }
        return ['account' => Accounts::describe($user), 'session' => (string) $entry['session'], 'remember' => (bool) $entry['remember']];
    }

    /** Abmelden aus der App: nur mit ihrer Signatur und nur das Konto, das sich dort abmeldet. */
    private static function logout(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification
        $m = isset($_GET['m']) && is_string($_GET['m']) ? (string) base64_decode(strtr($_GET['m'], '-_', '+/'), true) : '';
        $s = isset($_GET['s']) && is_string($_GET['s']) ? $_GET['s'] : '';
        // phpcs:enable
        $message = $m !== '' ? Link::receive($m, $s) : null;
        if ($message !== null && $message['action'] === 'logout' && is_user_logged_in() && ($message['data']['account'] ?? null) === get_current_user_id()) {
            wp_logout();
        }
    }

    private static function remembered(): bool
    {
        $cookie = wp_parse_auth_cookie('', 'logged_in');
        return is_array($cookie) && (int) $cookie['expiration'] - time() > 3 * DAY_IN_SECONDS;
    }

    /**
     * Dauerhafte Anmeldung bei Besuchen verlängern, wenn sie älter als RENEW_AFTER ist. Das Sitzungstoken bleibt gleich:
     * Anfragen, die gleichzeitig mit dem alten Cookie laufen, bleiben angemeldet.
     */
    public static function maybeRenew(): void
    {
        if (!is_user_logged_in() || headers_sent() || Link::current() === null) {
            return;
        }
        $cookie = wp_parse_auth_cookie('', 'logged_in');
        $now = time();
        $remaining = is_array($cookie) ? (int) $cookie['expiration'] - $now : 0;
        if (!is_array($cookie) || $remaining <= 3 * DAY_IN_SECONDS || $remaining > self::LIFETIME - self::RENEW_AFTER) {
            return;
        }
        $id = get_current_user_id();
        $tokens = \WP_Session_Tokens::get_instance($id);
        $session = $tokens->get((string) $cookie['token']);
        if (!is_array($session)) {
            return;
        }
        $session['expiration'] = $now + self::LIFETIME;
        $tokens->update((string) $cookie['token'], $session);
        wp_set_auth_cookie($id, true, is_ssl(), (string) $cookie['token']);
    }
}
