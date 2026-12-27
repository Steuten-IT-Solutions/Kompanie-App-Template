<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Updates des Plugins: Die App bringt das passende Plugin mit und bietet es hier an; WordPress zeigt es wie jedes andere
 * Update und spielt es auf Wunsch von selbst ein.
 *
 * Der App wird dabei nicht vertraut: Eingespielt wird nur ein Paket, dessen Angaben mit einem der Schlüssel aus
 * update-keys.json (beim Packen eingetragen) signiert sind. Sonst könnte, wer die App übernimmt, auch die Webseite übernehmen.
 */
final class Updates
{
    private const HOST = 'kompanie-verbindung.invalid'; // Update URI im Kopf des Plugins
    private const PACKAGE = 'https://' . self::HOST . '/paket.zip';
    private const SLUG = 'kompanie-verbindung';

    public static function init(): void
    {
        add_filter('update_plugins_' . self::HOST, static fn (mixed $update, mixed $data, mixed $file): mixed => $file === self::plugin() ? (self::offer() ?? $update) : $update, 10, 3);
        add_filter('upgrader_pre_download', static fn (mixed $reply, mixed $package): mixed => $package === self::PACKAGE ? self::download() : $reply, 10, 2);
        add_filter('plugins_api', static fn (mixed $result, mixed $action, mixed $args): mixed => $action === 'plugin_information' && is_object($args) && ($args->slug ?? '') === self::SLUG ? self::details() : $result, 10, 3);
    }

    public static function version(): string
    {
        return (string) (get_file_data(self::file(), ['v' => 'Version'])['v'] ?? '');
    }

    /** @return array<string, mixed>|null Angaben für die Update-Liste von WordPress; null: gerade nicht zu ermitteln */
    private static function offer(): ?array
    {
        if (self::keys() === [] || Link::current() === null) {
            return null;
        }
        try {
            $signed = Link::call('plugin', ['zip' => false], 5)['signed'] ?? null;
            $version = self::open($signed)['version'];
        } catch (\RuntimeException) {
            return null;
        }
        return ['id' => 'https://' . self::HOST . '/', 'slug' => self::SLUG, 'version' => $version, 'new_version' => $version, 'url' => '', 'package' => self::PACKAGE, 'requires' => '6.2', 'requires_php' => '8.1'];
    }

    /** @return string|\WP_Error Pfad des geprüften Pakets */
    private static function download(): string|\WP_Error
    {
        try {
            $answer = Link::call('plugin', ['zip' => true], 30);
            $info = self::open($answer['signed'] ?? null);
            $zip = is_string($answer['zip'] ?? null) ? base64_decode($answer['zip'], true) : false;
            if ($zip === false || !hash_equals($info['sha256'], hash('sha256', $zip))) {
                throw new \RuntimeException('Das Paket des Plugins ist beschädigt.');
            }
            if (version_compare($info['version'], self::version(), '<')) {
                throw new \RuntimeException('Das Paket des Plugins ist älter als das installierte.');
            }
        } catch (\RuntimeException $e) {
            return new \WP_Error('kompanie_verbindung', $e->getMessage());
        }
        $file = wp_tempnam(self::SLUG . '.zip');
        if ($file === '' || file_put_contents($file, $zip) !== strlen($zip)) {
            return new \WP_Error('kompanie_verbindung', 'Das Paket ließ sich nicht zwischenspeichern.');
        }
        return $file;
    }

    /**
     * Signierte Angaben prüfen.
     *
     * @return array{version: string, sha256: string}
     */
    private static function open(mixed $signed): array
    {
        $fail = static fn (): \RuntimeException => new \RuntimeException('Die Signatur des Pakets ist ungültig.');
        $envelope = is_string($signed) ? json_decode($signed, true) : null;
        if (!is_array($envelope) || !is_string($envelope['payload'] ?? null) || !is_string($envelope['signature'] ?? null) || !is_string($envelope['keyId'] ?? null)) {
            throw $fail();
        }
        $key = base64_decode(self::keys()[$envelope['keyId']] ?? '', true);
        $payload = base64_decode($envelope['payload'], true);
        $signature = base64_decode($envelope['signature'], true);
        if (!is_string($key) || strlen($key) !== 32 || !is_string($payload) || !is_string($signature) || strlen($signature) !== 64 || !sodium_crypto_sign_verify_detached($signature, $payload, $key)) {
            throw $fail();
        }
        $info = json_decode($payload, true);
        // type: Der gleiche Schlüssel signiert auch die Pakete der App; die passen hier nicht.
        if (!is_array($info) || ($info['type'] ?? null) !== self::SLUG || !is_string($info['version'] ?? null) || !is_string($info['sha256'] ?? null)) {
            throw $fail();
        }
        return ['version' => $info['version'], 'sha256' => $info['sha256']];
    }

    /** @return array<string, string> Kennung => öffentlicher Schlüssel (Base64); leer in der Entwicklung */
    private static function keys(): array
    {
        $file = dirname(__DIR__) . '/update-keys.json';
        $keys = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($keys) ? array_filter($keys, 'is_string') : [];
    }

    private static function file(): string
    {
        return dirname(__DIR__) . '/kompanie-verbindung.php';
    }

    private static function plugin(): string
    {
        return plugin_basename(self::file());
    }

    /** Fenster „Details“ in der Plugin-Liste: Sonst fragte WordPress wordpress.org nach einem Plugin, das es dort nicht gibt. */
    private static function details(): object
    {
        return (object) ['name' => 'Kompanie-Verbindung', 'slug' => self::SLUG, 'version' => self::offer()['version'] ?? self::version(), 'sections' => ['description' => '<p>Verbindet diese Webseite mit der Kompanie-App. Das Update kommt mit der App; Neuerungen stehen dort unter „Was ist neu“.</p>']];
    }
}
