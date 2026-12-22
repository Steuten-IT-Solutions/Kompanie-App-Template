<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;

/**
 * Zweiter Faktor für Admins (eigenständige Version): Nach dem Passwort fragt die Anmeldung einen Einmalcode aus einer
 * Authenticator-App ab (Totp). Freiwillig je Konto; einrichten können ihn nur Admins, weil ihr Konto alles darf.
 *
 * - Einrichten: Passwort eingeben, Schlüssel in die Authenticator-App übernehmen, mit einem Code bestätigen. Erst dann gilt
 *   er; alle anderen Geräte werden abgemeldet. Dazu gibt es RECOVERY_COUNT Ersatzcodes, je ein Mal gültig, falls das Handy fehlt.
 * - Jeder Code gilt ein Mal (last_step), auch wenn er noch angezeigt wird.
 * - Verloren: ein anderer Admin setzt ihn zurück (DELETE /members/{id}/second-factor) oder die Kommandozeile
 *   (bin/kompanie.php second-factor-off). „Passwort vergessen“ schaltet ihn nicht ab.
 * - Tabelle second_factors, nicht in Sicherungen und nicht in der Auskunft (der Schlüssel ist ein Geheimnis).
 */
final class SecondFactorService
{
    public const RECOVERY_COUNT = 10;
    /** Falsche Codes beim Einrichten und Ausschalten je Konto in 15 Minuten (beim Anmelden zählt der LoginThrottle) */
    public const ATTEMPTS = 10;

    public function __construct(private readonly App $app)
    {
    }

    public function available(): bool
    {
        return $this->app->authenticator->mode() === 'form';
    }

    /** Muss dieses Konto beim Anmelden einen Code eingeben? Nur, solange es Admin ist (abschalten könnte es ihn sonst nicht). */
    public function required(int $userId): bool
    {
        return ($this->app->users->find($userId)?->isAdmin() ?? false) && $this->row($userId, true) !== null;
    }

    /** @return array{enabled: bool, recovery_left: int} */
    public function status(User $user): array
    {
        $this->requireAllowed($user);
        $row = $this->row($user->id, true);
        return ['enabled' => $row !== null, 'recovery_left' => $row !== null ? count(self::hashes($row)) : 0];
    }

    /**
     * Neuen Schlüssel erzeugen; gilt erst nach confirm().
     *
     * @return array{secret: string, uri: string}
     */
    public function begin(User $user, mixed $password): array
    {
        $this->requireAllowed($user);
        $this->app->members()->checkPassword($user, $password);
        if ($this->required($user->id)) {
            throw ApiError::invalid(I18n::t('Der zweite Faktor ist schon eingerichtet.'));
        }
        $secret = Totp::secret();
        $this->remove($user->id);
        $this->app->db->insert('second_factors', [
            'user_id' => $user->id,
            'secret' => $secret,
            'last_step' => 0,
            'recovery' => '[]',
            'created_at' => $this->app->time()->nowUtc(),
            'enabled_at' => null,
        ]);
        return ['secret' => $secret, 'uri' => Totp::uri($secret, $this->app->config->name(), $user->login)];
    }

    /**
     * Mit dem ersten Code einschalten. Die Ersatzcodes stehen nur in dieser Antwort.
     *
     * @return array{recovery_codes: list<string>}
     */
    public function confirm(User $user, mixed $code): array
    {
        $this->requireAllowed($user);
        $this->countAttempt($user->id);
        $row = $this->row($user->id, false);
        $step = $row !== null ? Totp::match((string) $row['secret'], self::normalize($code), $this->app->time()->timestamp()) : null;
        if ($step === null) {
            throw $this->wrongCode();
        }
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
            $codes[] = strtolower(Passwords::readable(5) . '-' . Passwords::readable(5));
        }
        $n = $this->app->db->execute(
            'UPDATE {second_factors} SET enabled_at = ?, last_step = ?, recovery = ? WHERE user_id = ? AND enabled_at IS NULL',
            [$this->app->time()->nowUtc(), $step, json_encode(array_map(self::hash(...), $codes)), $user->id],
        );
        if ($n !== 1) {
            throw ApiError::invalid(I18n::t('Der zweite Faktor ist schon eingerichtet.'));
        }
        // Wer das Passwort schon hatte und angemeldet ist, soll nicht ohne Code angemeldet bleiben.
        $this->app->authenticator->devices()?->endOthers($user->id);
        $this->app->changeLog()->event($user, 'Zweiter Faktor eingeschaltet', subject: $user->id);
        return ['recovery_codes' => $codes];
    }

    /** Selbst ausschalten: Passwort und ein gültiger Code (oder Ersatzcode). */
    public function disable(User $user, mixed $password, mixed $code): void
    {
        $this->requireAllowed($user);
        $this->app->members()->checkPassword($user, $password);
        $this->countAttempt($user->id);
        if (!$this->verify($user->id, $code)) {
            throw $this->wrongCode();
        }
        $this->remove($user->id);
        $this->app->changeLog()->event($user, 'Zweiter Faktor ausgeschaltet', subject: $user->id);
    }

    /** Ein Admin setzt den zweiten Faktor einer anderen Person zurück (z. B. Handy verloren). */
    public function reset(User $actor, int $id): void
    {
        if (!$actor->isAdmin()) {
            throw ApiError::forbidden(I18n::t('Den zweiten Faktor zurücksetzen dürfen nur Admins.'));
        }
        if ($actor->id === $id) {
            throw ApiError::invalid(I18n::t('Den eigenen zweiten Faktor schaltest du unter Meins → Konto aus.'));
        }
        $target = $this->app->users->find($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        if (!$this->required($id)) {
            throw ApiError::notFound(I18n::t('Diese Person hat keinen zweiten Faktor eingerichtet.'));
        }
        $this->remove($id);
        $this->app->changeLog()->event($actor, 'Zweiter Faktor zurückgesetzt: ' . $target->name, subject: $id);
    }

    /** Ohne Prüfung entfernen (Kommandozeile). */
    public function remove(int $userId): void
    {
        $this->app->db->execute('DELETE FROM {second_factors} WHERE user_id = ?', [$userId]);
    }

    /** Einmalcode oder Ersatzcode prüfen und verbrauchen (auch bei gleichzeitigen Anfragen nur ein Mal gültig). */
    public function verify(int $userId, mixed $code): bool
    {
        $row = $this->row($userId, true);
        $code = self::normalize($code);
        if ($row === null || $code === '') {
            return false;
        }
        $step = Totp::match((string) $row['secret'], $code, $this->app->time()->timestamp());
        if ($step !== null) {
            return $this->app->db->execute('UPDATE {second_factors} SET last_step = ? WHERE user_id = ? AND last_step < ?', [$step, $userId, $step]) === 1;
        }
        $hashes = self::hashes($row);
        $rest = array_values(array_diff($hashes, [self::hash($code)]));
        return count($rest) < count($hashes)
            && $this->app->db->execute('UPDATE {second_factors} SET recovery = ? WHERE user_id = ? AND recovery = ?', [json_encode($rest), $userId, (string) $row['recovery']]) === 1;
    }

    private function requireAllowed(User $user): void
    {
        if (!$this->available() || $this->app->preview()->active()) {
            throw ApiError::notFound(I18n::t('Einen zweiten Faktor gibt es in dieser App nicht.'));
        }
        if (!$user->isAdmin()) {
            throw ApiError::forbidden(I18n::t('Einen zweiten Faktor können nur Admins einrichten.'));
        }
    }

    private function countAttempt(int $userId): void
    {
        if ($this->app->cache->increment('second_factor_' . $userId, 900) > self::ATTEMPTS) {
            throw new ApiError(429, 'too_many_attempts', I18n::t('Zu viele Versuche. Bitte in 15 Minuten erneut versuchen.'));
        }
    }

    private function wrongCode(): ApiError
    {
        return new ApiError(400, 'second_factor_wrong', I18n::t('Der Code ist falsch oder schon benutzt. Bitte den nächsten Code eingeben.'));
    }

    /** @return array<string, mixed>|null */
    private function row(int $userId, bool $enabled): ?array
    {
        return $this->app->db->selectOne('SELECT * FROM {second_factors} WHERE user_id = ? AND enabled_at IS ' . ($enabled ? 'NOT NULL' : 'NULL'), [$userId]);
    }

    /** Leerzeichen (Apps zeigen „123 456“) und Großschreibung (Ersatzcodes) spielen keine Rolle. */
    private static function normalize(mixed $code): string
    {
        return is_string($code) ? strtolower((string) preg_replace('/\s+/', '', $code)) : '';
    }

    private static function hash(string $code): string
    {
        // Zufällige Codes (rund 50 Bit) und höchstens wenige Versuche: ein langsamer Hash wie für Passwörter ist nicht nötig.
        return hash('sha256', $code);
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function hashes(array $row): array
    {
        $list = json_decode((string) $row['recovery'], true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
