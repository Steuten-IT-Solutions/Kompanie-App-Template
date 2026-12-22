<?php

declare(strict_types=1);

namespace KompanieApp\WordPress;

use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\Authenticator;
use KompanieApp\Core\Port\DeviceSessions;

/**
 * Anmeldung über WordPress. Standard ist die Weiterleitung zu wp-login.php, damit
 * Login-Schutz- und Zwei-Faktor-Plugins der Webseite weiter greifen.
 * CSRF-Schutz ist der REST-Nonce von WordPress im Header X-WP-Nonce.
 */
final class WpAuthenticator implements Authenticator
{
    public function __construct(private readonly WpEnvironment $env)
    {
    }

    public function mode(): string
    {
        return 'redirect';
    }

    /**
     * Zurück in die App mit ?anmeldung=1: wp-login.php leitet nur nach einer erfolgreichen Anmeldung dorthin. Fehlt
     * danach die Anmeldung in der App, kam das Cookie auf dem Gerät nicht an (loginRepair.ts in der App).
     */
    public function loginUrl(): ?string
    {
        return wp_login_url(add_query_arg('anmeldung', '1', $this->env->appUrl()));
    }

    public function logoutUrl(): ?string
    {
        // wp_logout_url() liefert eine HTML-maskierte Adresse (&amp;); für JSON und JavaScript entschlüsseln.
        return is_user_logged_in() ? html_entity_decode(wp_logout_url($this->env->appUrl()), ENT_QUOTES, 'UTF-8') : null;
    }

    public function csrfHeader(): string
    {
        return 'X-WP-Nonce';
    }

    public function csrfToken(): string
    {
        return is_user_logged_in() ? wp_create_nonce('wp_rest') : '';
    }

    /**
     * Ein Nonce gilt im Zeitabschnitt, in dem es entstand, und im nächsten (je die halbe nonce_life, sonst 12 Stunden):
     * also bis zum Ende des nächsten Abschnitts (wie wp_verify_nonce mit wp_nonce_tick rechnet).
     */
    public function csrfExpiresAt(): ?int
    {
        if (!is_user_logged_in()) {
            return null;
        }
        $life = (int) apply_filters('nonce_life', DAY_IN_SECONDS, 'wp_rest');
        return (int) floor(((int) wp_nonce_tick('wp_rest') + 1) * ($life / 2));
    }

    /** Hash des Sitzungs-Tokens von WordPress (Anmelde-Cookie); ohne Cookie (z. B. WP-CLI) nur die Benutzer-ID. */
    public function sessionKey(): string
    {
        return is_user_logged_in() ? hash('sha256', get_current_user_id() . '|' . wp_get_session_token()) : '';
    }

    /**
     * Die REST-API von WordPress behandelt eine Anfrage ohne gültigen Nonce als nicht
     * angemeldet. Ein neues Token gibt es deshalb über die App-Seite (nur Cookie).
     */
    public function csrfRefreshUrl(): string
    {
        return $this->env->appUrl('csrf');
    }

    /**
     * Bei WordPress meldet man sich über wp-login.php an. Eine Anmeldung über die API
     * würde Login-Schutz- und Zwei-Faktor-Plugins umgehen und wäre ohne Nonce von
     * fremden Seiten auslösbar (Login-CSRF).
     */
    public function login(string $username, string $password, bool $remember, string $code = ''): User
    {
        throw new ApiError(400, 'use_login_page', I18n::t('Bitte über die Anmeldeseite der Webseite anmelden.'));
    }

    public function logout(): void
    {
        wp_logout();
    }

    /** Ein neues Passwort beendet alle Sitzungen; dieses Gerät bleibt angemeldet. */
    public function afterPasswordChange(int $userId): void
    {
        if (!headers_sent()) {
            Session::withCookieSync(static fn () => wp_set_auth_cookie($userId, true, is_ssl()));
        }
    }

    /** „Passwort vergessen“ gehört hier zur Anmeldeseite von WordPress. */
    public function afterPasswordReset(int $userId): void
    {
    }

    /** Sitzungen verwaltet WordPress (Benutzer → Profil → Überall sonst abmelden). */
    public function devices(): ?DeviceSessions
    {
        return null;
    }
}
