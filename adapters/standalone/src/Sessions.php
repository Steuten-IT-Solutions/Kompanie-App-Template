<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Domain\DeviceName;
use KompanieApp\Core\Port\DeviceSessions;
use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Sitzungen per Cookie. Im Cookie steht ein Zufallsschlüssel, in der Datenbank nur sein Hash.
 *
 * - Mit „Angemeldet bleiben“: 400 Tage (mehr erlauben Chrome und Edge für Cookies nicht),
 *   beim Öffnen der App nach 30 Tagen automatisch verlängert (gleicher Schlüssel, siehe maybeRenew).
 * - Ohne: Sitzungs-Cookie, serverseitig höchstens 2 Tage.
 */
final class Sessions implements DeviceSessions
{
    public const COOKIE = 'kompanie_session';
    public const LIFETIME = 400 * 86400;
    public const SHORT = 2 * 86400;
    public const RENEW_AFTER = 30 * 86400;
    /** „Zuletzt benutzt“ höchstens so oft schreiben */
    private const SEEN_EVERY = 3600;

    /** @var array{id: int, user_id: int, token_hash: string, remember: int, renewed_at: string}|null|false */
    private array|null|false $current = false;

    /** „Angemeldet bleiben“ der zuletzt beendeten Sitzung dieses Geräts. */
    private ?bool $lastRemember = null;

    public function __construct(
        private readonly Connection $db,
        private readonly HttpContext $http,
    ) {
    }

    /** Aktuelle Sitzung aus dem Cookie, falls gültig. */
    public function current(): ?array
    {
        if ($this->current !== false) {
            return $this->current;
        }
        $token = $this->http->cookie(self::COOKIE);
        $this->current = null;
        if ($token === null || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $this->db->selectOne('SELECT * FROM {sessions} WHERE token_hash = ? AND expires_at > ?', [hash('sha256', $token), gmdate('Y-m-d H:i:s')]);
        $this->current = $row ?: null;
        return $this->current;
    }

    public function userId(): ?int
    {
        return ($s = $this->current()) ? (int) $s['user_id'] : null;
    }

    /** Hash des Sitzungsschlüssels; Grundlage des CSRF-Tokens. */
    public function tokenHash(): ?string
    {
        return ($s = $this->current()) ? (string) $s['token_hash'] : null;
    }

    /** @param string $external Prüfwert der Sitzung auf der verbundenen Webseite, mit der diese endet (WordPressLink) */
    public function start(int $userId, bool $remember, string $external = ''): void
    {
        $token = bin2hex(random_bytes(32));
        $now = time();
        $expires = $now + ($remember ? self::LIFETIME : self::SHORT);
        $id = $this->db->insert('sessions', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'remember' => $remember ? 1 : 0,
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'renewed_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $expires),
            'last_seen_at' => gmdate('Y-m-d H:i:s', $now),
            'external_session' => $external,
        ] + $this->device());
        $this->http->setCookie(self::COOKIE, $token, $remember ? $expires : 0);
        $this->current = ['id' => $id, 'user_id' => $userId, 'token_hash' => hash('sha256', $token), 'remember' => $remember ? 1 : 0, 'renewed_at' => gmdate('Y-m-d H:i:s', $now)];
        // Abgelaufene Sitzungen gelegentlich aufräumen.
        if (random_int(1, 20) === 1) {
            $this->db->execute('DELETE FROM {sessions} WHERE expires_at < ?', [gmdate('Y-m-d H:i:s')]);
        }
    }

    /**
     * Verlängert eine dauerhafte Sitzung, wenn sie älter als RENEW_AFTER ist: neue Ablaufzeit, gleicher Schlüssel.
     *
     * Bewusst kein neuer Schlüssel: Beim Öffnen laufen mehrere Anfragen zugleich (der Service Worker holt die Seite im
     * Hintergrund, die App ihre Daten), alle noch mit dem alten Cookie. Ein sofort gelöschter alter Schlüssel machte
     * jede davon zur Anfrage ohne Anmeldung, ebenso eine Antwort mit dem neuen Cookie, die das Gerät nie erreicht. Die
     * App gab dann das Push-Abo des Geräts frei und zeigte die Anmeldung (Änderungsprotokoll der Bruderschaft, 18.12.2026:
     * genau 30 Tage nach der Anmeldung). Ein neuer Schlüssel brächte hier keinen Schutz: Wer den alten kennt, wäre bis
     * dahin ohnehin angemeldet gewesen. Neue Schlüssel gibt es bei jeder Anmeldung und nach dem Ändern des Passworts.
     */
    public function maybeRenew(): bool
    {
        $s = $this->current();
        $token = $this->http->cookie(self::COOKIE);
        if (!$s || $token === null || !(int) $s['remember'] || strtotime($s['renewed_at'] . ' UTC') > time() - self::RENEW_AFTER) {
            return false;
        }
        $now = time();
        $expires = $now + self::LIFETIME;
        $this->db->update('sessions', ['renewed_at' => gmdate('Y-m-d H:i:s', $now), 'expires_at' => gmdate('Y-m-d H:i:s', $expires)], ['id' => (int) $s['id']]);
        $this->http->setCookie(self::COOKIE, $token, $expires);
        $this->current = ['renewed_at' => gmdate('Y-m-d H:i:s', $now)] + $s;
        return true;
    }

    /** @return array{browser: string, system: string} */
    private function device(): array
    {
        return DeviceName::parse((string) $this->http->header('User-Agent'));
    }

    /** Beim Öffnen der App: merken, dass dieses Gerät benutzt wird. */
    public function seen(): void
    {
        $s = $this->current();
        $last = $s['last_seen_at'] ?? null;
        if ($s && (!is_string($last) || strtotime($last . ' UTC') <= time() - self::SEEN_EVERY)) {
            $this->db->update('sessions', ['last_seen_at' => gmdate('Y-m-d H:i:s')] + $this->device(), ['id' => (int) $s['id']]);
        }
    }

    public function of(int $userId): array
    {
        $current = (int) ($this->current()['id'] ?? 0);
        $unix = static fn (string $utc): int => (int) strtotime($utc . ' UTC');
        $rows = $this->db->select('SELECT id, browser, system, remember, created_at, renewed_at, last_seen_at FROM {sessions} WHERE user_id = ? AND expires_at > ?', [$userId, gmdate('Y-m-d H:i:s')]);
        $out = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'current' => (int) $r['id'] === $current,
            'browser' => (string) $r['browser'],
            'system' => (string) $r['system'],
            'remember' => (bool) (int) $r['remember'],
            'created_at' => $unix((string) $r['created_at']),
            // Sitzungen von vor dieser Anzeige: letzter bekannter Zeitpunkt ist die Verlängerung
            'last_seen_at' => $unix((string) ($r['last_seen_at'] ?? $r['renewed_at'])),
        ], $rows);
        usort($out, static fn (array $a, array $b): int => [$b['current'], $b['last_seen_at'], $b['id']] <=> [$a['current'], $a['last_seen_at'], $a['id']]);
        return $out;
    }

    public function end(int $userId, int $sessionId): bool
    {
        return $this->db->execute('DELETE FROM {sessions} WHERE id = ? AND user_id = ?', [$sessionId, $userId]) > 0;
    }

    /**
     * Nur Sitzungen behalten, deren Anmeldung auf der verbundenen Webseite noch gilt. Sitzungen ohne eine solche (nach einem
     * neuen Passwort in der App) bleiben, solange die Person dort überhaupt noch angemeldet ist.
     *
     * @param list<string> $valid
     */
    public function keepExternal(int $userId, array $valid): void
    {
        foreach ($this->db->select('SELECT id, external_session FROM {sessions} WHERE user_id = ?', [$userId]) as $row) {
            $external = (string) $row['external_session'];
            if ($external === '' ? $valid === [] : !in_array($external, $valid, true)) {
                $this->db->execute('DELETE FROM {sessions} WHERE id = ?', [(int) $row['id']]);
            }
        }
    }

    public function endOthers(int $userId): int
    {
        return $this->db->execute('DELETE FROM {sessions} WHERE user_id = ? AND id <> ?', [$userId, (int) ($this->current()['id'] ?? 0)]);
    }

    public function lastRemember(): ?bool
    {
        return $this->lastRemember;
    }

    public function destroy(): void
    {
        if ($s = $this->current()) {
            $this->lastRemember = (bool) (int) $s['remember'];
            $this->db->execute('DELETE FROM {sessions} WHERE id = ?', [(int) $s['id']]);
        }
        if ($this->http->cookie(self::COOKIE) !== null) {
            $this->http->setCookie(self::COOKIE, '', 1);
        }
        $this->current = null;
    }

    public function destroyAllFor(int $userId): void
    {
        $this->db->execute('DELETE FROM {sessions} WHERE user_id = ?', [$userId]);
        if ($this->userId() === $userId) {
            $this->lastRemember = (bool) (int) $this->current['remember'];
            $this->current = null;
        }
    }
}
