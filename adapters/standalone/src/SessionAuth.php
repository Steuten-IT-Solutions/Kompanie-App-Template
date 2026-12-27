<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\AuthContext;
use KompanieApp\Core\Domain\SecondFactorService;
use KompanieApp\Core\Port\Authenticator;
use KompanieApp\Core\Port\DeviceSessions;

/**
 * Anmeldung der eigenständigen Version: Anmeldeformular in der App, eigene Sitzung.
 *
 * CSRF-Schutz: Das Token ist ein HMAC über den Hash des Sitzungsschlüssels. Es bleibt für die
 * ganze Sitzung gültig, kann nur mit dem Cookie neu geholt werden und ändert sich mit der Sitzung.
 * Zusätzlich (siehe verifyRequest): Änderungen nur mit JSON-Inhalt und nicht von fremden Seiten.
 */
final class SessionAuth implements Authenticator, AuthContext
{
    public const CSRF_HEADER = 'X-CSRF-Token';
    /** Kennzeichnet Geräte, auf denen sich ein Konto schon angemeldet hat (siehe LoginThrottle). */
    public const DEVICE_COOKIE = 'kompanie_device';
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    private User|null|false $user = false;

    /** @param \Closure(): SecondFactorService $secondFactor aus der App (erst beim Anmelden gebraucht) */
    public function __construct(
        private readonly Sessions $sessions,
        private readonly PdoUsers $users,
        private readonly LoginThrottle $throttle,
        private readonly HttpContext $http,
        private readonly StandaloneEnvironment $env,
        private readonly string $secret,
        private readonly \KompanieApp\Core\Port\Settings $settings,
        private readonly \Closure $secondFactor,
        private readonly ?WordPressLink $link = null,
    ) {
    }

    public function currentUser(): ?User
    {
        if ($this->user === false) {
            $id = $this->sessions->userId();
            $this->user = $id !== null ? $this->users->find($id) : null;
        }
        return $this->user;
    }

    /** Für diese Anfrage als diese Person handeln (Bild mit Zugang in der Adresse, WebsiteContent); ohne Sitzung und Cookie. */
    public function actAs(User $user): void
    {
        $this->user = $user;
    }

    public function mode(): string
    {
        return $this->linked() ? 'redirect' : 'form';
    }

    /** Verbunden mit WordPress (WordPressLink): Anmelden und Abmelden laufen über die Webseite (WordPressLogin). */
    private function linked(): bool
    {
        return $this->link?->active() === true;
    }

    public function loginUrl(): ?string
    {
        return $this->linked() ? $this->env->wordPressUrl('anmelden') : null;
    }

    public function logoutUrl(): ?string
    {
        if (!$this->linked() || $this->currentUser() === null) {
            return null;
        }
        $url = $this->env->wordPressUrl('abmelden');
        return $url . (str_contains($url, '?') ? '&' : '?') . 't=' . $this->logoutToken();
    }

    /** Eigenes Token für die Adresse zum Abmelden: Das CSRF-Token gehört nie in eine Adresse. */
    public function logoutToken(): string
    {
        $hash = $this->currentUser() !== null ? $this->sessions->tokenHash() : null;
        return $hash === null ? '' : hash_hmac('sha256', 'logout|' . $hash, $this->secret);
    }

    public function csrfHeader(): string
    {
        return self::CSRF_HEADER;
    }

    public function csrfToken(): string
    {
        $hash = $this->currentUser() !== null ? $this->sessions->tokenHash() : null;
        return $hash === null ? '' : hash_hmac('sha256', 'csrf|' . $hash, $this->secret);
    }

    public function sessionKey(): string
    {
        $hash = $this->currentUser() !== null ? $this->sessions->tokenHash() : null;
        return $hash === null ? '' : hash_hmac('sha256', 'session|' . $hash, $this->secret);
    }

    /** Das Token hängt an der Sitzung und läuft nicht vorher ab. */
    public function csrfExpiresAt(): ?int
    {
        return null;
    }

    public function csrfRefreshUrl(): string
    {
        return $this->env->apiUrl('auth/csrf');
    }

    /**
     * Prüft eine API-Anfrage vor der Ausführung.
     *
     * @throws ApiError 415 ohne JSON, 403 csrf_invalid bei fremder Herkunft oder falschem Token
     */
    public function verifyRequest(): void
    {
        if (in_array($this->http->method(), self::SAFE_METHODS, true)) {
            return;
        }
        // HTML-Formulare fremder Seiten können kein application/json senden. Anfragen mit Inhalt
        // müssen es angeben (Formulare schicken immer einen Content-Type mit). Ohne Inhalt geht es
        // weiter zur Rechteprüfung, damit eine abgelaufene Sitzung 401 ergibt.
        $type = strtolower(trim(explode(';', (string) $this->http->header('Content-Type'))[0]));
        if (($type !== '' || $this->http->hasBody()) && $type !== 'application/json') {
            throw new ApiError(415, 'unsupported_media_type', I18n::t('Bitte Daten als JSON senden.'));
        }
        // Browser melden, ob eine Anfrage von einer fremden Seite kommt.
        if (strtolower((string) $this->http->header('Sec-Fetch-Site')) === 'cross-site') {
            throw new ApiError(403, 'csrf_invalid', I18n::t('Anfrage von einer fremden Seite abgelehnt.'));
        }
        $origin = $this->http->header('Origin');
        if ($origin !== null && $origin !== 'null' && !$this->sameOrigin($origin)) {
            throw new ApiError(403, 'csrf_invalid', I18n::t('Anfrage von einer fremden Seite abgelehnt.'));
        }
        if ($origin === 'null') {
            throw new ApiError(403, 'csrf_invalid', I18n::t('Anfrage von einer fremden Seite abgelehnt.'));
        }
        if ($this->currentUser() === null) {
            return; // Gäste ändern nichts außer der Anmeldung selbst.
        }
        $sent = (string) $this->http->header(self::CSRF_HEADER);
        if ($sent === '' || !hash_equals($this->csrfToken(), $sent)) {
            throw new ApiError(403, 'csrf_invalid', I18n::t('Die Sitzung wurde erneuert. Bitte noch einmal versuchen.'));
        }
    }

    public function login(string $username, string $password, bool $remember, string $code = ''): User
    {
        if ($this->linked()) {
            // Sonst ginge die Anmeldung an Schutz-Plugins und dem zweiten Faktor der Webseite vorbei.
            throw new ApiError(400, 'use_login_page', I18n::t('Bitte über die Anmeldeseite der Webseite anmelden.'));
        }
        $ip = $this->http->clientIp();
        if ($username === '' || $password === '') {
            throw ApiError::invalid(I18n::t('Bitte Benutzername und Passwort eingeben.'));
        }
        $row = $this->users->findForLogin($username);
        // Gezählt wird je Konto, gleich in welcher Schreibweise oder ob per Name oder E-Mail.
        $id = $row ? (int) $row['id'] : 0;
        $account = $row ? 'u' . $id : 'n' . mb_strtolower(trim($username));
        $knownDevice = $row !== null && $this->isKnownDevice($id);
        if (!$this->throttle->attempt($account, $ip, $knownDevice)) {
            throw new ApiError(429, 'too_many_attempts', I18n::t('Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.'));
        }
        // Auch ohne Konto einen Hash gleicher Stärke prüfen, damit die Antwortzeit nichts verrät.
        $hash = $row ? (string) $row['password_hash'] : $this->dummyHash();
        if (!PasswordCheck::verify($password, $hash) || !$row) {
            throw new ApiError(400, 'login_failed', I18n::t('Benutzername oder Passwort ist falsch.'));
        }
        $this->throttle->success($account, $ip, $knownDevice);
        $this->checkSecondFactor($id, $ip, trim($code));
        $this->users->rehashIfNeeded($id, $password, $hash);
        $this->users->touchLogin($id);
        // Nie eine bestehende Sitzung weiterverwenden (Session Fixation).
        $this->sessions->destroy();
        $this->sessions->start($id, $remember);
        if ($remember) {
            // Nur auf eigenen Geräten („Angemeldet bleiben“) als bekanntes Gerät merken.
            $this->rememberDevice($id);
        }
        $this->user = false;
        return $this->currentUser() ?? throw new \LogicException('Anmeldung fehlgeschlagen.');
    }

    /** Anmeldung, die die verbundene Webseite bestätigt hat (WordPressLogin); immer mit neuer Sitzung. */
    public function startLinked(int $userId, bool $remember, string $external): void
    {
        $this->users->touchLogin($userId);
        $this->sessions->destroy();
        $this->sessions->start($userId, $remember, $external);
        $this->user = false;
    }

    /**
     * Zweiter Faktor, falls eingerichtet. Falsche Codes zählen getrennt vom Passwort: Sonst setzte das richtige Passwort den
     * Zähler zurück, und wer es kennt, könnte Codes beliebig oft raten.
     */
    private function checkSecondFactor(int $userId, string $ip, string $code): void
    {
        $factor = ($this->secondFactor)();
        if (!$factor->required($userId)) {
            return;
        }
        if ($code === '') {
            throw new ApiError(403, 'second_factor_required', I18n::t('Bitte gib den Code aus deiner Authenticator-App ein.'));
        }
        $account = 'code|u' . $userId;
        if (!$this->throttle->attempt($account, $ip, false)) {
            throw new ApiError(429, 'too_many_attempts', I18n::t('Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.'));
        }
        if (!$factor->verify($userId, $code)) {
            throw new ApiError(400, 'second_factor_wrong', I18n::t('Der Code ist falsch oder schon benutzt. Bitte den nächsten Code eingeben.'));
        }
        $this->throttle->success($account, $ip, false);
    }

    /**
     * Vergleichs-Hash mit den aktuellen Einstellungen von password_hash (z. B. höhere Kosten unter
     * PHP 8.4), einmal erzeugt und gespeichert: So kostet eine Anmeldung mit unbekanntem Namen
     * genau eine Prüfung, wie mit bekanntem.
     */
    private function dummyHash(): string
    {
        $hash = $this->settings->get('login_dummy_hash');
        if (!is_string($hash) || password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
            $this->settings->set('login_dummy_hash', $hash);
        }
        return $hash;
    }

    private function isKnownDevice(int $userId): bool
    {
        $v = (string) $this->http->cookie(self::DEVICE_COOKIE);
        $parts = explode('.', $v);
        return count($parts) === 3 && $parts[0] === (string) $userId
            && hash_equals(hash_hmac('sha256', 'device|' . $parts[0] . '|' . $parts[1], $this->secret), $parts[2]);
    }

    private function rememberDevice(int $userId): void
    {
        if ($this->isKnownDevice($userId)) {
            return;
        }
        $nonce = bin2hex(random_bytes(8));
        $value = $userId . '.' . $nonce . '.' . hash_hmac('sha256', 'device|' . $userId . '|' . $nonce, $this->secret);
        $this->http->setCookie(self::DEVICE_COOKIE, $value, time() + Sessions::LIFETIME);
    }

    public function logout(): void
    {
        $this->sessions->destroy();
        $this->user = null;
    }

    /** setPassword() hat alle Sitzungen beendet; dieses Gerät bekommt eine neue. */
    public function afterPasswordChange(int $userId): void
    {
        $this->sessions->start($userId, $this->sessions->lastRemember() ?? true);
        $this->user = false;
    }

    public function afterPasswordReset(int $userId): void
    {
        $this->throttle->forget('u' . $userId, $this->http->clientIp());
    }

    /** Verbunden mit WordPress beginnt jede Sitzung dort: Hier eine zu beenden, meldete das Gerät nicht wirklich ab. */
    public function devices(): ?DeviceSessions
    {
        return $this->linked() ? null : $this->sessions;
    }

    private function sameOrigin(string $origin): bool
    {
        $o = parse_url($origin);
        $b = parse_url($this->env->appUrl());
        if (!is_array($o) || !is_array($b)) {
            return false;
        }
        $port = static fn (array $u): int => (int) ($u['port'] ?? (($u['scheme'] ?? '') === 'https' ? 443 : 80));
        return strtolower($o['scheme'] ?? '') === strtolower($b['scheme'] ?? '')
            && strtolower($o['host'] ?? '') === strtolower($b['host'] ?? '')
            && $port($o) === $port($b);
    }
}
