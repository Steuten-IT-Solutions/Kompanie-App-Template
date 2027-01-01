<?php

declare(strict_types=1);

namespace KompanieApp\Core\Update;

use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\HttpClient;
use KompanieApp\Core\Port\Settings;

/**
 * Update-Schlüssel der Kompanie (ADR 0013): Das gemeinsame Paket fragt damit beim Cockpit nach neuen Versionen und lädt sie
 * dort. Pakete aus Kompanie-Repos kennen keinen Schlüssel, ihre Update-Liste ist öffentlich.
 *
 * Das Cockpit entscheidet, was es zu einem Schlüssel herausgibt; die App prüft weiter selbst die Signatur der Liste und
 * die Prüfsumme des Pakets. Gesendet werden Schlüssel, Installations-ID, Version und ob es ein Testsystem ist.
 * Protokoll: README von project-cockpit, „Update keys of the company apps“.
 */
final class UpdateKey
{
    /** Der Schlüssel; gehört wie die Installations-ID zur Installation (Backup::LOCAL_SETTINGS) */
    public const SETTING = 'update_key';
    /** Letzte Antwort: {kompanie, name, offer, error}; error = Code der Ablehnung, sonst leer */
    public const ACCESS = 'update_access';

    /**
     * @param array<string, mixed> $config update.json des Pakets
     * @param \Closure(): string $installation Installations-ID
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly HttpClient $http,
        private readonly array $config,
        private readonly string $version,
        private readonly bool $testCopy,
        private readonly \Closure $installation,
    ) {
    }

    /**
     * Braucht dieses Paket einen Schlüssel?
     *
     * @param array<string, mixed> $config
     */
    public static function needed(array $config): bool
    {
        return ($config['updateKey'] ?? false) === true;
    }

    /**
     * Kennung der Kompanie für Status- und Fehlermeldungen. Beim gemeinsamen Paket nennt sie das Cockpit zum Schlüssel;
     * leer, solange keiner eingetragen ist. Die Umstiegsversion (ADR 0014) kennt bis dahin die bisherige („from“).
     *
     * @param array<string, mixed> $config
     */
    public static function kompanie(Settings $settings, array $config): string
    {
        $access = self::needed($config) ? $settings->get(self::ACCESS) : $config;
        $kompanie = is_array($access) ? ($access['kompanie'] ?? '') : '';
        if ($kompanie === '' && self::needed($config)) {
            $kompanie = $config['from'] ?? '';
        }
        return is_string($kompanie) ? $kompanie : '';
    }

    /** Weiß die App, zu welcher Kompanie sie gehört? Pakete aus Kompanie-Repos immer. */
    public static function identified(Settings $settings, array $config): bool
    {
        return !self::needed($config) || self::kompanie($settings, $config) !== '';
    }

    public function get(): string
    {
        $key = $this->settings->get(self::SETTING);
        return is_string($key) ? $key : '';
    }

    /** Gebuchtes Angebot laut Cockpit, null = keine Angabe; vor der ersten Antwort das aus der Umstiegsversion */
    public function offer(): mixed
    {
        $access = $this->access();
        return ($access['kompanie'] ?? '') === '' ? ($this->config['offer'] ?? null) : ($access['offer'] ?? null);
    }

    /** @return array{set: bool, hint: string, name: string, error: string} für Admins; nie der ganze Schlüssel */
    public function status(): array
    {
        $key = $this->get();
        $a = $this->access();
        return ['set' => $key !== '', 'hint' => $key === '' ? '' : substr($key, -5), 'name' => (string) ($a['name'] ?? ''), 'error' => (string) ($a['error'] ?? '')];
    }

    /**
     * Neuen Schlüssel eintragen. Gespeichert wird er erst, wenn das Cockpit ihn annimmt: Ein Tippfehler ersetzt nie einen
     * gültigen Schlüssel.
     *
     * @throws \RuntimeException mit verständlicher Meldung
     */
    public function set(string $key): void
    {
        $key = strtoupper(trim($key));
        if (!preg_match('/^[A-Z0-9][A-Z0-9 -]{8,80}\z/', $key)) {
            throw new \RuntimeException(self::message('unknown_key'));
        }
        $answer = $this->request($key);
        $this->settings->set(self::SETTING, $key);
        $this->remember($answer);
    }

    /**
     * Schlüssel aus dem Installer übernehmen: Er hat damit schon gefragt und das Paket geladen.
     *
     * @param array<string, mixed> $answer Antwort des Cockpits
     */
    public static function adopt(Settings $settings, string $key, string $installation, array $answer): void
    {
        $settings->set(StatusReporter::ID_SETTING, $installation);
        $settings->set(self::SETTING, $key);
        if (is_string($answer['kompanie'] ?? null)) {
            $settings->set(self::ACCESS, self::accessFrom($answer));
        }
    }

    /**
     * Fragt nach neuen Versionen.
     *
     * @return array{list: ?string, allowed: list<string>, maintenance: mixed} signierte Liste (null: noch keine Version)
     * @throws UpdateKeyRefused|\RuntimeException
     */
    public function check(): array
    {
        $key = $this->get();
        if ($key === '') {
            throw new UpdateKeyRefused('missing', I18n::t('Es ist noch kein Update-Schlüssel eingetragen.'));
        }
        try {
            $answer = $this->request($key);
        } catch (UpdateKeyRefused $e) {
            // Kennung und Name bleiben: Status- und Fehlermeldungen gehen auch mit einem gesperrten Schlüssel weiter.
            $this->settings->set(self::ACCESS, ['error' => $e->reason] + $this->access());
            throw $e;
        }
        $this->remember($answer);
        return [
            'list' => is_array($answer['list'] ?? null) ? (string) json_encode($answer['list'], JSON_UNESCAPED_SLASHES) : null,
            'allowed' => array_values(array_filter((array) ($answer['allowed'] ?? []), 'is_string')),
            'maintenance' => $answer['maintenance'] ?? null,
        ];
    }

    /**
     * Kopfzeilen für ein Paket. Nur für Adressen neben der Abfrage: Der Schlüssel darf nie woandershin gehen.
     *
     * @return array<string, string>
     */
    public function headers(string $url): array
    {
        $base = (string) preg_replace('#[^/]*$#', '', $this->url());
        return $this->get() !== '' && $base !== '' && str_starts_with($url, $base) ? ['X-Update-Key' => $this->get(), 'X-Installation' => ($this->installation)()] : [];
    }

    /** Grund einer Ablehnung aus der Antwort des Cockpits; leer, wenn sie keinen nennt */
    public static function reason(int $status, string $body): string
    {
        $data = $status === 403 ? json_decode($body, true) : null;
        return is_array($data) && is_string($data['code'] ?? null) && preg_match('/^[a-z_]{1,40}\z/', $data['code']) ? $data['code'] : '';
    }

    public static function message(string $reason): string
    {
        return match ($reason) {
            'unknown_key' => I18n::t('Diesen Update-Schlüssel gibt es nicht. Bitte die Eingabe prüfen oder bei den Betreuern der App nachfragen.'),
            'blocked' => I18n::t('Der Update-Schlüssel ist gesperrt. Bitte bei den Betreuern der App melden.'),
            'no_contract' => I18n::t('Zum Update-Schlüssel gehört kein Wartungsvertrag. Bitte bei den Betreuern der App melden.'),
            'installation_limit' => I18n::t('Der Update-Schlüssel gilt für eine echte App und ein Testsystem und wird schon von einer anderen App benutzt. Bitte bei den Betreuern der App melden.'),
            'version_not_included' => I18n::t('Diese Version ist erst nach dem Ende des Wartungsvertrags erschienen und deshalb nicht enthalten.'),
            default => I18n::t('Der Update-Schlüssel wurde nicht angenommen. Bitte bei den Betreuern der App melden.'),
        };
    }

    /** @return array<string, mixed> */
    private function request(string $key): array
    {
        $res = $this->http->request('POST', $this->url(), ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'X-Update-Key' => $key], (string) json_encode([
            'installation' => ($this->installation)(),
            'version' => $this->version,
            'test' => $this->testCopy,
        ]), 20, false); // ohne Weiterleitung: Der Schlüssel geht nur an diese Adresse
        $reason = self::reason($res['status'], $res['body']);
        if ($reason !== '') {
            throw new UpdateKeyRefused($reason, self::message($reason));
        }
        if ($res['status'] !== 200) {
            throw new \RuntimeException(I18n::t('Die Update-Liste ist nicht erreichbar (HTTP {status}).', ['status' => $res['status']]));
        }
        $answer = json_decode($res['body'], true);
        if (!is_array($answer) || !is_string($answer['kompanie'] ?? null) || $answer['kompanie'] === '') {
            throw new \RuntimeException(I18n::t('Die Update-Liste hat ein unbekanntes Format.'));
        }
        return $answer;
    }

    /** @param array<string, mixed> $answer */
    private function remember(array $answer): void
    {
        $this->settings->set(self::ACCESS, self::accessFrom($answer));
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{kompanie: string, name: string, offer: mixed, error: string}
     */
    private static function accessFrom(array $answer): array
    {
        return [
            'kompanie' => (string) $answer['kompanie'],
            'name' => is_string($answer['name'] ?? null) ? $answer['name'] : '',
            'offer' => $answer['offer'] ?? null,
            'error' => '',
        ];
    }

    /** @return array<string, mixed> */
    private function access(): array
    {
        $a = $this->settings->get(self::ACCESS);
        return is_array($a) ? $a : [];
    }

    private function url(): string
    {
        return StatusReporter::safeUrl($this->config['updatesUrl'] ?? '');
    }
}
