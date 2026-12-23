<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Mail\Mail;
use KompanieApp\Core\Push\PushService;

/**
 * „Passwort vergessen“ per E-Mail: Die Person gibt Benutzername oder E-Mail-Adresse an, bekommt einen Link und legt damit
 * ein neues Passwort fest.
 *
 * - Nur mit dem Anmeldeformular der App (eigenständige Version; WordPress hat auf seiner Anmeldeseite ein eigenes
 *   Verfahren) und nur mit eingerichtetem Mailversand. Sonst hilft wie bisher ein Admin mit einem neuen Startpasswort.
 * - Die Antwort verrät nicht, ob es ein Konto gibt: Die Anfrage kommt nur in eine Warteschlange (Tabelle password_resets,
 *   nicht in Sicherungen), das Konto sucht erst die Aufgabe. So ist auch die Antwortzeit immer dieselbe.
 * - Gespeichert wird nur der Hash des Links. Er gilt VALID_MINUTES, ein Mal, und nur, solange die E-Mail-Adresse des Kontos
 *   dieselbe ist. Nach jedem neuen Passwort des Kontos gelten ältere Links nicht mehr (forget).
 * - Das neue Passwort meldet alle Geräte ab und niemanden an: Danach meldet sich die Person wie sonst an.
 */
final class PasswordResetService
{
    public const TASK = 'password_resets';
    public const INTERVAL = 3600;

    public const VALID_MINUTES = 60;
    /** Anfragen je Anfragendem (IP-Hash) und Stunde */
    public const CLIENT_RATE = 5;
    /** Mails je Konto und Stunde */
    public const ACCOUNT_RATE = 3;
    /** Längster Wert, nach dem gesucht wird (wie die Spalte lookup) */
    public const LOOKUP_MAX = 190;
    private const PER_RUN = 20;

    public function __construct(private readonly App $app)
    {
    }

    public function enabled(): bool
    {
        return $this->app->authenticator->mode() === 'form' && $this->app->mail()->configured();
    }

    private function requireEnabled(): void
    {
        if (!$this->enabled()) {
            throw new ApiError(404, 'password_reset_unavailable', I18n::t('In dieser App lässt sich das Passwort nicht per E-Mail zurücksetzen. Bitte wende dich an die Admins.'));
        }
    }

    /**
     * Link anfordern. Immer dieselbe Antwort, auch ohne passendes Konto.
     *
     * @return array{requested: true}
     */
    public function request(mixed $lookup, string $client): array
    {
        $this->requireEnabled();
        $lookup = trim(is_string($lookup) ? $lookup : '');
        if ($lookup === '' || mb_strlen($lookup) > self::LOOKUP_MAX) {
            throw ApiError::invalid(I18n::t('Bitte Benutzername oder E-Mail-Adresse eingeben.'));
        }
        if ($this->app->cache->increment('password_reset_c_' . hash('sha256', PushService::clientKey($client)), 3600) > self::CLIENT_RATE) {
            throw new ApiError(429, 'too_many_attempts', I18n::t('Zu viele Anfragen in kurzer Zeit. Bitte versuche es später erneut.'));
        }
        $now = $this->app->time()->timestamp();
        $this->app->db->insert('password_resets', [
            'lookup' => $lookup,
            'user_id' => 0,
            'email' => '',
            'token_hash' => null,
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + self::VALID_MINUTES * 60),
        ]);
        $this->app->scheduler->runSoon(self::TASK);
        return ['requested' => true];
    }

    /**
     * Neues Passwort mit dem Link aus der Mail festlegen.
     *
     * @return array{changed: true}
     */
    public function confirm(mixed $token, mixed $password): array
    {
        $this->requireEnabled();
        $user = $this->userOf($token);
        $password = is_string($password) ? $password : '';
        Passwords::check($password);
        try {
            $this->app->users->setPassword($user->id, $password);
        } catch (\DomainException $e) {
            throw ApiError::forbidden($e->getMessage());
        }
        $this->forget($user->id);
        // Wie beim Ändern des Passworts: Zugänge für KI-Assistenten und die Adresse des Kalender-Abos gelten nicht mehr.
        $this->app->accessTokens()->revokeAllFor($user->id);
        $this->app->calendarFeed()->revokeAll($user->id);
        $this->app->authenticator->afterPasswordReset($user->id);
        $this->app->changeLog()->event($user, 'Passwort mit dem Link aus der Mail neu gesetzt', subject: $user->id);
        return ['changed' => true];
    }

    /** Links eines Kontos ungültig machen (neues Passwort, gleich auf welchem Weg). */
    public function forget(int $userId): void
    {
        $this->app->db->execute('DELETE FROM {password_resets} WHERE user_id = ?', [$userId]);
    }

    private function userOf(mixed $token): User
    {
        $row = is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token)
            ? $this->app->db->selectOne('SELECT user_id, email FROM {password_resets} WHERE token_hash = ? AND expires_at >= ?', [hash('sha256', $token), $this->app->time()->nowUtc()])
            : null;
        $user = $row !== null ? $this->app->users->find((int) $row['user_id']) : null;
        if ($user === null || !$this->app->members()->canSignIn($user) || $this->email($user->id) !== (string) $row['email']) {
            throw new ApiError(400, 'link_invalid', I18n::t('Der Link ist ungültig oder abgelaufen. Bitte fordere einen neuen an.'));
        }
        return $user;
    }

    private function email(int $userId): string
    {
        return $this->app->users->emails([$userId])[$userId] ?? '';
    }

    /** Aufgabe: Mails zu den angeforderten Links verschicken und Abgelaufenes löschen. */
    public function runTask(): void
    {
        $db = $this->app->db;
        $db->execute('DELETE FROM {password_resets} WHERE expires_at < ?', [$this->app->time()->nowUtc()]);
        if (!$this->enabled()) {
            return;
        }
        $rows = $db->select('SELECT id, lookup FROM {password_resets} WHERE user_id = 0 ORDER BY id LIMIT ' . self::PER_RUN);
        foreach ($rows as $row) {
            if ($db->execute('DELETE FROM {password_resets} WHERE id = ?', [(int) $row['id']]) !== 1) {
                continue;
            }
            foreach ($this->app->users->idsForLogin((string) $row['lookup']) as $id) {
                $user = $this->app->users->find($id);
                $email = $this->email($id);
                if ($user !== null && $email !== '' && $this->app->members()->canSignIn($user)
                    && $this->app->cache->increment('password_reset_u_' . $id, 3600) <= self::ACCOUNT_RATE) {
                    $this->sendLink($user, $email);
                }
            }
        }
        if (count($rows) === self::PER_RUN) {
            $this->app->scheduler->runSoon(self::TASK);
        }
    }

    private function sendLink(User $user, string $email): void
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->app->time()->timestamp();
        $id = $this->app->db->insert('password_resets', [
            'lookup' => '',
            'user_id' => $user->id,
            'email' => $email,
            'token_hash' => hash('sha256', $token),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + self::VALID_MINUTES * 60),
        ]);
        $app = $this->app->config->name();
        $url = $this->app->env->appUrl() . '#/passwort/' . $token;
        $mail = I18n::in($this->app->languages()->forRecipient($user->id), static fn (): Mail => Mail::fromParagraphs($email, $user->name, I18n::t('Neues Passwort festlegen') . ': ' . $app, [
            I18n::t('Hallo {name},', ['name' => $user->firstName !== '' ? $user->firstName : $user->name]),
            I18n::t('für dein Konto „{login}“ in der App „{app}“ wurde ein neues Passwort angefordert. Mit diesem Link legst du es fest:', ['login' => $user->login, 'app' => $app]),
            $url,
            I18n::t('Der Link gilt {minutes} Minuten und nur ein Mal. Hast du kein neues Passwort angefordert, kannst du diese Mail einfach ignorieren; dein Passwort bleibt, wie es ist.', ['minutes' => self::VALID_MINUTES]),
        ]));
        $error = null;
        try {
            $mailer = $this->app->mailer();
            $result = $mailer->send($mail);
            $mailer->close();
            $error = $result->ok ? null : (string) $result->error;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        if ($error !== null) {
            $this->app->db->execute('DELETE FROM {password_resets} WHERE id = ?', [$id]);
            error_log('Kompanie-App: Mail zum Zurücksetzen des Passworts nicht gesendet: ' . $error);
        }
    }
}
