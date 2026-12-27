<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\HttpClient;
use KompanieApp\Core\Port\Settings;
use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Verbindung mit dem WordPress-Plugin „Kompanie-Verbindung“ (ADR 0010): Die Webseite führt Anmeldung und Konten, die App
 * bleibt ein eigenes Programm. Beide reden nur über HTTP miteinander und teilen keinen Programmcode.
 *
 * Nachrichten in beide Richtungen: POST mit JSON {to, action, time, nonce, data}, im Header X-Kompanie-Signature der
 * HMAC-SHA256 über den ganzen Inhalt mit dem gemeinsamen Schlüssel. to verhindert, dass eine Nachricht an die Gegenseite
 * zurückgespielt wird, time und nonce, dass dieselbe zweimal gilt.
 */
final class WordPressLink
{
    /** Aktive Verbindung {key, site, api, login, logout, editor, since}; enthält den Schlüssel, nie in Sicherungen */
    public const SETTING = 'wordpress_link';
    /** Ausgegebener Code, der noch auf das Plugin wartet {key, expires} */
    public const PENDING_SETTING = 'wordpress_link_pending';
    public const SIGNATURE_HEADER = 'X-Kompanie-Signature';
    public const CODE_LIFETIME = 1800;

    private const CODE_PREFIX = 'kompanie1.';
    private const MAX_AGE = 300;
    private const TIMEOUT = 15;

    public function __construct(
        private readonly Settings $settings,
        private readonly HttpClient $http,
        private readonly Connection $db,
        private readonly bool $testCopy = false,
    ) {
    }

    /** @return array{key: string, site: string, api: string, login: string, logout: string, editor: string, since: int}|null */
    public function current(): ?array
    {
        $link = $this->settings->get(self::SETTING);
        // Eine Testkopie meldet mit den Passwörtern der Sicherung an: Sie darf die Konten der echten Webseite nicht ändern.
        if ($this->testCopy || !is_array($link)) {
            return null;
        }
        foreach (['key', 'site', 'api', 'login', 'logout', 'editor'] as $field) {
            if (!is_string($link[$field] ?? null) || $link[$field] === '') {
                return null;
            }
        }
        return ['key' => $link['key'], 'site' => $link['site'], 'api' => $link['api'], 'login' => $link['login'], 'logout' => $link['logout'], 'editor' => $link['editor'], 'since' => (int) ($link['since'] ?? 0)];
    }

    public function active(): bool
    {
        return $this->current() !== null;
    }

    /**
     * Code zum Verbinden: Der Admin kopiert ihn in das Plugin. Er enthält die Adresse der App und den künftigen Schlüssel
     * und gilt CODE_LIFETIME Sekunden; ein neuer Code macht den vorigen ungültig.
     */
    public function createCode(string $apiUrl): string
    {
        if ($this->testCopy) {
            throw new \DomainException(I18n::t('Eine Testkopie lässt sich nicht mit WordPress verbinden.'));
        }
        $key = bin2hex(random_bytes(32));
        $this->settings->set(self::PENDING_SETTING, ['key' => $key, 'expires' => time() + self::CODE_LIFETIME]);
        return self::CODE_PREFIX . self::base64Url((string) json_encode(['url' => $apiUrl, 'key' => $key], JSON_UNESCAPED_SLASHES));
    }

    /**
     * Prüft eine Nachricht des Plugins.
     *
     * @return array{action: string, data: array<mixed>, pairing: bool}|null null: nicht echt, abgelaufen oder schon gesehen
     */
    public function receive(string $body, string $signature): ?array
    {
        $key = $this->current()['key'] ?? null;
        $pairing = false;
        if ($key === null || !self::signed($body, $signature, $key)) {
            $pending = $this->settings->get(self::PENDING_SETTING);
            if ($this->testCopy || !is_array($pending) || !is_string($pending['key'] ?? null) || (int) ($pending['expires'] ?? 0) < time() || !self::signed($body, $signature, $pending['key'])) {
                return null;
            }
            $pairing = true;
        }
        $m = json_decode($body, true);
        if (!is_array($m) || ($m['to'] ?? null) !== 'app' || !is_string($m['action'] ?? null) || !is_int($m['time'] ?? null) || !is_string($m['nonce'] ?? null)
            || abs(time() - $m['time']) > self::MAX_AGE || preg_match('/^[a-f0-9]{32}$/', $m['nonce']) !== 1 || !$this->firstUse($m['nonce'])) {
            return null;
        }
        // Mit dem Schlüssel aus einem Code geht nur das Verbinden selbst.
        if ($pairing !== ($m['action'] === 'pair')) {
            return null;
        }
        return ['action' => $m['action'], 'data' => is_array($m['data'] ?? null) ? $m['data'] : [], 'pairing' => $pairing];
    }

    /**
     * Macht aus dem ausgegebenen Code die Verbindung.
     *
     * @param array<mixed> $data Adressen der Webseite: site, api, login, logout, editor
     */
    public function pair(array $data): void
    {
        $pending = $this->settings->get(self::PENDING_SETTING);
        if (!is_array($pending) || !is_string($pending['key'] ?? null)) {
            throw new \DomainException(I18n::t('Der Code zum Verbinden gilt nicht mehr. Bitte in der App einen neuen erstellen.'));
        }
        $link = ['key' => $pending['key'], 'since' => time()];
        $hosts = [];
        foreach (['site', 'api', 'login', 'logout', 'editor'] as $field) {
            $url = $data[$field] ?? null;
            $parts = is_string($url) ? parse_url($url) : false;
            if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || ($parts['host'] ?? '') === '') {
                throw new \DomainException(I18n::t('Die Webseite hat eine ungültige Adresse gemeldet.'));
            }
            $link[$field] = (string) $url;
            $hosts[] = strtolower($parts['host']);
        }
        if (count(array_unique($hosts)) !== 1) {
            throw new \DomainException(I18n::t('Die Webseite hat eine ungültige Adresse gemeldet.'));
        }
        $this->settings->set(self::SETTING, $link);
        $this->settings->delete(self::PENDING_SETTING);
    }

    /** Verbindung lösen: Die App meldet wieder selbst an, die Konten bleiben. */
    public function disconnect(): void
    {
        $site = $this->current()['site'] ?? null;
        $this->settings->delete(self::SETTING);
        $this->settings->delete(self::PENDING_SETTING);
        if ($site !== null) {
            LinkedNews::onDisconnect($this->settings, $site);
        }
    }

    /**
     * Schickt dem Plugin eine Nachricht.
     *
     * @param array<string, mixed> $data
     * @return array<mixed> Antwort (data)
     * @throws \DomainException mit einer Meldung für Menschen: Webseite nicht erreichbar oder Änderung abgelehnt
     */
    public function call(string $action, array $data): array
    {
        $link = $this->current() ?? throw new \DomainException(I18n::t('Die App ist nicht mit WordPress verbunden.'));
        $body = self::message('wordpress', $action, $data);
        try {
            $res = $this->http->request('POST', $link['api'], ['Content-Type' => 'application/json', self::SIGNATURE_HEADER => self::sign($body, $link['key'])], $body, self::TIMEOUT, false);
        } catch (\RuntimeException $e) {
            error_log('Kompanie-App: WordPress nicht erreichbar (' . $action . '): ' . $e->getMessage());
            throw new \DomainException(I18n::t('Die Webseite ist gerade nicht erreichbar. Bitte später erneut versuchen.'));
        }
        $answer = json_decode($res['body'], true);
        if (!is_array($answer) || !is_bool($answer['ok'] ?? null)) {
            error_log('Kompanie-App: Antwort von WordPress unverständlich (' . $action . '): HTTP ' . $res['status']);
            throw new \DomainException(I18n::t('Die Webseite hat unerwartet geantwortet. Bitte prüfen, ob das Plugin „Kompanie-Verbindung“ aktiv ist.'));
        }
        if (!$answer['ok']) {
            throw new \DomainException(is_string($answer['message'] ?? null) && $answer['message'] !== '' ? $answer['message'] : I18n::t('Die Webseite hat die Änderung abgelehnt.'));
        }
        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /** Adresse zum Anmelden auf der Webseite; $state kommt mit dem Einmalcode zurück. */
    public function loginUrl(string $state): string
    {
        return self::withQuery($this->current()['login'] ?? '', ['state' => $state]);
    }

    /** Editor für einen neuen bzw. den Beitrag $id; ohne Anmeldung kommt erst die Anmeldeseite. */
    public function editorUrl(?int $id = null): string
    {
        $url = $this->current()['editor'] ?? '';
        return $id === null ? $url : self::withQuery($url, ['id' => (string) $id]);
    }

    /** Adresse zum Abmelden von der Webseite: signiert, damit keine fremde Seite jemanden abmelden kann. */
    public function logoutUrl(int $externalId): string
    {
        $link = $this->current() ?? throw new \LogicException('Nicht verbunden.');
        $body = self::message('wordpress', 'logout', ['account' => $externalId]);
        return self::withQuery($link['logout'], ['m' => self::base64Url($body), 's' => self::sign($body, $link['key'])]);
    }

    /** @param array<string, mixed> $data */
    public static function message(string $to, string $action, array $data): string
    {
        return (string) json_encode(['to' => $to, 'action' => $action, 'time' => time(), 'nonce' => bin2hex(random_bytes(16)), 'data' => $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function sign(string $body, string $key): string
    {
        return hash_hmac('sha256', $body, $key);
    }

    private static function signed(string $body, string $signature, string $key): bool
    {
        return hash_equals(self::sign($body, $key), $signature);
    }

    /** Merkt sich den Einmalwert länger, als eine Nachricht gelten kann; der Primärschlüssel lässt jeden nur einmal zu. */
    private function firstUse(string $nonce): bool
    {
        $now = time();
        $this->db->execute('DELETE FROM {cache} WHERE name LIKE ? AND expires_at < ?', ['link:%', $now]);
        try {
            $this->db->insert('cache', ['name' => 'link:' . $nonce, 'value' => '1', 'expires_at' => $now + 3 * self::MAX_AGE]);
        } catch (\RuntimeException) {
            return false;
        }
        return true;
    }

    /** @param array<string, string> $query */
    private static function withQuery(string $url, array $query): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }

    private static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
