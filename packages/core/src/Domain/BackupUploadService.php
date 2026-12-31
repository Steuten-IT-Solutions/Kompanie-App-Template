<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\BackupCrypto;
use KompanieApp\Core\Update\OffsiteBackup;

/**
 * Sicherungen automatisch in Google Drive ablegen, damit nach dem Verlust des Servers eine aktuelle Sicherung außerhalb
 * liegt (die Sicherungen vor Updates liegen auf demselben Server).
 *
 * Braucht eine Verbindung über „Mit Google verbinden“ mit der Berechtigung drive.file: Die App legt in „Meine Ablage“
 * des verbundenen Google-Kontos einen eigenen Ordner an, lädt einmal pro Woche eine Sicherung hoch und behält die
 * letzten KEEP. Geprüft wird täglich (TASK); scheitert das Hochladen, versucht sie es am nächsten Tag wieder.
 *
 * Vor jedem Update kommt die Sicherung vom Server zusätzlich in denselben Ordner (storeBeforeUpdate, die letzten
 * KEEP_BEFORE_UPDATE); scheitert das, fragt UpdateService nach, ob trotzdem aktualisiert werden soll.
 *
 * Ist ein Passwort für Sicherungen eingerichtet (BackupEncryptionService), gehen sie verschlüsselt nach Drive (Endung
 * .json.enc), sonst unverschlüsselt. Vorher packt die App sie mit gzip (etwa ein Viertel kleiner, Text deutlich mehr;
 * Fotos und Dateien stehen als Base64 darin): ohne Passwort als .json.gz, mit Passwort gepackt und dann verschlüsselt.
 * Fehlt PHP die Erweiterung zlib, gehen sie ungepackt (.json) wie früher. Wiederherstellen erkennt beides.
 */
final class BackupUploadService implements OffsiteBackup
{
    public const TASK = 'backup_upload';
    public const INTERVAL = 86400;
    /** Abstand zwischen zwei Sicherungen in Tagen */
    public const EVERY_DAYS = 7;
    /** So viele Sicherungen bleiben im Ordner (ältere löscht die App). */
    public const KEEP = 8;
    /** So viele Sicherungen vor Updates bleiben im Ordner (wie auf dem Server). */
    public const KEEP_BEFORE_UPDATE = 5;
    /** Einstellung (gehört zu den Daten): {enabled: bool, folder_id: string} */
    public const SETTING = 'backup_drive';
    /**
     * Zustand dieser Installation (nicht in Sicherungen): {last_ok: int, last_try: int, error: string, upload: Messung des
     * letzten erfolgreichen Hochladens (DriveClient::lastUploadStats) oder null}
     */
    public const STATE_SETTING = 'backup_drive_state';
    private const PREFIX = 'sicherung-';
    /** Endung unverschlüsselter, gepackter Sicherungen (mit Passwort: gepackt und verschlüsselt, Endung wie bisher .json.enc) */
    public const GZIP_EXTENSION = '.json.gz';
    private const PREFIX_UPDATE = 'vor-update-';

    public function __construct(private readonly App $app)
    {
    }

    /** Gibt es hier eine Datensicherung und eine Verbindung über „Mit Google verbinden“? */
    public function available(): bool
    {
        return $this->app->backup !== null && $this->app->drive()->oauth() !== null;
    }

    public function enabled(): bool
    {
        return ($this->config()['enabled'] ?? false) === true;
    }

    /**
     * Lädt die App Sicherungen hoch (wöchentlich und vor einem Update)? In einem Testsystem nicht, auch wenn die
     * eingespielte Sicherung der echten App das einschaltet: Es ändert in Google Drive nichts (ReadOnlyHttpClient).
     */
    public function active(): bool
    {
        return !$this->app->testCopy && $this->enabled() && $this->available() && $this->app->drive()->backupAccess();
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $state = $this->state();
        $folder = (string) ($this->config()['folder_id'] ?? '');
        return [
            'available' => $this->available(),
            'access' => $this->app->drive()->backupAccess(),
            'enabled' => $this->enabled(),
            // Mit Passwort für Sicherungen verschlüsselt, sonst unverschlüsselt
            'encrypted' => $this->app->backupEncryption()->configured(),
            'email' => $this->app->drive()->oauthEmail(),
            'folder_url' => $folder !== '' ? 'https://drive.google.com/drive/folders/' . rawurlencode($folder) : null,
            'last_ok' => $state['last_ok'] > 0 ? $state['last_ok'] : null,
            'last_try' => $state['last_try'] > 0 ? $state['last_try'] : null,
            // Im Testsystem pausiert das Hochladen: ein früherer Fehler ist dort nichts, worum sich jemand kümmern muss.
            'error' => $state['error'] !== '' && !$this->app->testCopy ? $state['error'] : null,
            // Wie lange das letzte Hochladen gedauert hat (Größe, Stücke, Sekunden), damit sich langsame Uploads einordnen lassen
            'last_upload' => $state['upload'],
            'every_days' => self::EVERY_DAYS,
            'keep' => self::KEEP,
        ];
    }

    /** @return array<string, mixed> status() */
    public function setEnabled(bool $on): array
    {
        if ($on && !$this->available()) {
            throw ApiError::invalid(I18n::t('Dafür braucht die App eine Verbindung über „Mit Google verbinden“ (Einstellungen → Google-Zugang).'));
        }
        if ($on && !$this->app->drive()->backupAccess()) {
            throw ApiError::invalid(I18n::t('Die Verbindung zu Google erlaubt noch nicht, Dateien anzulegen. Bitte unter Einstellungen → Google-Zugang die Verbindung trennen und neu mit Google verbinden; dabei das Häkchen für eigene Dateien in Google Drive setzen.'));
        }
        $this->app->settings->set(self::SETTING, ['enabled' => $on] + $this->config());
        return $this->status();
    }

    /** Tägliche Prüfung: hochladen, wenn die letzte Sicherung älter als EVERY_DAYS ist. Fehler gehen an App::runTask. */
    public function runTask(): void
    {
        if (!$this->active()) {
            return;
        }
        // Eine Stunde Spielraum, weil die Aufgabe nicht auf die Minute genau läuft.
        if ($this->state()['last_ok'] > $this->app->time()->timestamp() - self::EVERY_DAYS * 86400 + 3600) {
            return;
        }
        $this->upload();
    }

    /**
     * Sicherung jetzt hochladen und alte löschen.
     *
     * @return array<string, mixed> status()
     * @throws \RuntimeException mit verständlicher Meldung (auch im Zustand vermerkt)
     */
    public function upload(): array
    {
        $backup = $this->app->backup;
        if ($backup === null || !$this->available() || !$this->app->drive()->backupAccess()) {
            throw ApiError::invalid(I18n::t('Sicherungen in Google Drive sind noch nicht eingerichtet.'));
        }
        $now = $this->app->time()->timestamp();
        $state = $this->state();
        $state['last_try'] = $now;
        $tmp = null;
        try {
            // Erst Stück für Stück in eine temporäre Datei (mit Passwort verschlüsselt), dann in Stücken hochladen: Die
            // Sicherung muss nie ganz in den Arbeitsspeicher (Fotos, Dokumente und Anhänge machen sie schnell größer als
            // memory_limit).
            $date = self::PREFIX . $this->app->time()->format($now, 'Y-m-d-His');
            $gzip = BackupEncryptionService::gzipAvailable();
            if ($this->encrypt()) {
                $tmp = $this->app->backupEncryption()->exportToTempFile($backup, $gzip);
                $this->store($tmp, $date . '-' . $this->keyTag() . BackupCrypto::EXTENSION, self::PREFIX, self::KEEP, $state);
            } else {
                $tmp = $this->app->backupEncryption()->exportPlainToTempFile($backup, $gzip);
                $this->store($tmp, $date . ($gzip ? self::GZIP_EXTENSION : '.json'), self::PREFIX, self::KEEP, $state);
            }
        } catch (\Throwable $e) {
            $state['error'] = $e instanceof \JsonException ? I18n::t('Die Sicherung ließ sich nicht erstellen: {error}', ['error' => $e->getMessage()]) : $e->getMessage();
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($state['error'], 0, $e);
        } finally {
            $tmp !== null && BackupEncryptionService::discard($tmp);
            $this->app->settings->set(self::STATE_SETTING, $state);
        }
        return $this->status();
    }

    /**
     * Sicherung vor einem Update (schon auf dem Server geschrieben) hochladen. Zählt wie die wöchentliche: Sie ist eine
     * vollständige Sicherung außerhalb des Servers.
     */
    public function storeBeforeUpdate(string $path, string $version, ?callable $onProgress = null): void
    {
        if (!$this->active()) {
            throw new \RuntimeException(I18n::t('Sicherungen in Google Drive sind nicht eingeschaltet.'));
        }
        $now = $this->app->time()->timestamp();
        $state = $this->state();
        $state['last_try'] = $now;
        $packed = null;
        try {
            // Die Sicherung auf dem Server bleibt unverschlüsselt (sie liegt neben der Datenbank); mit Passwort für
            // Sicherungen geht sie verschlüsselt nach Drive.
            $date = self::PREFIX_UPDATE . $this->app->time()->format($now, 'Y-m-d-His');
            $gzip = BackupEncryptionService::gzipAvailable();
            if ($this->encrypt()) {
                $packed = $this->app->backupEncryption()->encryptFile($path, $gzip);
                $this->store($packed, $date . '-' . $this->keyTag() . '-' . $version . BackupCrypto::EXTENSION, self::PREFIX_UPDATE, self::KEEP_BEFORE_UPDATE, $state, $onProgress);
            } elseif ($gzip) {
                $packed = $this->app->backupEncryption()->gzipFile($path);
                $this->store($packed, $date . '-' . $version . self::GZIP_EXTENSION, self::PREFIX_UPDATE, self::KEEP_BEFORE_UPDATE, $state, $onProgress);
            } else {
                $this->store($path, $date . '-' . $version . '.json', self::PREFIX_UPDATE, self::KEEP_BEFORE_UPDATE, $state, $onProgress);
            }
        } catch (\RuntimeException $e) {
            $state['error'] = $e->getMessage();
            throw $e;
        } finally {
            $packed !== null && BackupEncryptionService::discard($packed);
            $this->app->settings->set(self::STATE_SETTING, $state);
        }
    }

    /**
     * Datei in den Ordner hochladen, ältere mit demselben Anfang über $keep hinaus löschen.
     *
     * @param array{last_ok: int, last_try: int, error: string, upload: array<string, int|float>|null} $state
     * @param (callable(int, int): void)|null $onProgress übertragene Bytes, Größe
     */
    private function store(string $path, string $name, string $prefix, int $keep, array &$state, ?callable $onProgress = null): void
    {
        $folder = $this->folder();
        $type = str_ends_with($name, BackupCrypto::EXTENSION) ? 'application/octet-stream' : (str_ends_with($name, self::GZIP_EXTENSION) ? 'application/gzip' : 'application/json');
        $this->app->drive()->uploadFile($folder, $name, $path, $type, DriveClient::UPLOAD_CHUNK, $onProgress);
        $state['upload'] = $this->app->drive()->lastUploadStats();
        $this->prune($folder, $prefix, $keep);
        $state['last_ok'] = $state['last_try'];
        $state['error'] = '';
    }

    /** Ordner der Sicherungen; legt ihn (neu) an, wenn es ihn nicht gibt (z. B. gelöscht oder anderes Google-Konto). */
    private function folder(): string
    {
        $drive = $this->app->drive();
        $config = $this->config();
        $id = (string) ($config['folder_id'] ?? '');
        if ($id === '' || !$drive->folderExists($id)) {
            $id = $drive->createFolder('Sicherungen ' . $this->app->config->name());
            $this->app->settings->set(self::SETTING, ['folder_id' => $id] + $config);
        }
        return $id;
    }

    /**
     * Verschlüsselt hochladen? Mit Passwort ja, ohne nein. Ist eins eingerichtet, fehlt aber sodium (später abgeschaltet):
     * Fehler statt still unverschlüsselt (der Zustand und die Ampel zeigen ihn).
     */
    private function encrypt(): bool
    {
        $enc = $this->app->backupEncryption();
        if (!$enc->configured() && $enc->stored()) {
            throw new \RuntimeException(I18n::t('Es ist ein Passwort für Sicherungen eingerichtet, aber PHP fehlt die Erweiterung sodium: Die Sicherung geht nicht unverschlüsselt nach Google Drive. Bitte beim Hoster nachfragen.'));
        }
        return $enc->configured();
    }

    /** Kennung des Schlüssels im Dateinamen (Anfang des Fingerabdrucks): zeigt, mit welchem Passwort eine Sicherung geht. */
    private function keyTag(): string
    {
        return 'k' . substr(str_replace(' ', '', (string) $this->app->backupEncryption()->fingerprint()), 0, 8);
    }

    /**
     * Ältere Sicherungen über $keep hinaus löschen (der Name enthält Datum und Uhrzeit). Ohne Passwort für Sicherungen
     * wechseln die unverschlüsselten (.json) durch. Mit Passwort löscht sie die unverschlüsselten ganz, sobald eine
     * verschlüsselte hochgeladen ist: Lesbare Sicherungen mit Passwort-Prüfwerten und Adressen sollen nicht monatelang im
     * Ordner bleiben. Solange das Passwort nicht einmal
     * geprüft wurde (BackupEncryptionService::verified), wechseln nur die Sicherungen mit dem aktuellen Schlüssel (keyTag)
     * durch: Ein vertipptes Passwort darf keine lesbare Sicherung kosten (unverschlüsselte, mit einem früheren Passwort).
     * Fehler hier sind nicht schlimm.
     */
    private function prune(string $folder, string $prefix, int $keep): void
    {
        try {
            $names = [];
            $plain = [];
            $encrypted = $this->app->backupEncryption()->configured();
            $verified = $encrypted && $this->app->backupEncryption()->verified();
            $tag = '-' . $this->keyTag();
            foreach ($this->app->drive()->listChildren($folder) as $f) {
                $name = (string) ($f['name'] ?? '');
                if (DriveClient::isFolder($f) || !(str_starts_with($name, self::PREFIX) || str_starts_with($name, self::PREFIX_UPDATE))) {
                    continue;
                }
                $plainFile = str_ends_with($name, '.json') || str_ends_with($name, self::GZIP_EXTENSION);
                if (!$encrypted) {
                    // ohne Passwort: wie bisher die unverschlüsselten (gepackt oder nicht) durchwechseln; verschlüsselte von früher bleiben
                    if (str_starts_with($name, $prefix) && $plainFile) {
                        $names[(string) $f['id']] = $name;
                    }
                } elseif ($plainFile) {
                    $verified && $plain[] = (string) $f['id'];
                } elseif (str_starts_with($name, $prefix) && str_ends_with($name, BackupCrypto::EXTENSION) && ($verified || str_contains($name, $tag))) {
                    $names[(string) $f['id']] = $name;
                }
            }
            arsort($names);
            foreach ([...$plain, ...array_slice(array_keys($names), $keep)] as $id) {
                $this->app->drive()->deleteFile((string) $id);
            }
        } catch (\RuntimeException $e) {
            error_log('Kompanie-App: alte Sicherungen in Google Drive nicht gelöscht: ' . $e->getMessage());
        }
    }

    /** @return array{enabled?: bool, folder_id?: string} */
    private function config(): array
    {
        $c = $this->app->settings->get(self::SETTING);
        if (!is_array($c)) {
            return [];
        }
        $out = [];
        if (is_bool($c['enabled'] ?? null)) {
            $out['enabled'] = $c['enabled'];
        }
        if (is_string($c['folder_id'] ?? null)) {
            $out['folder_id'] = $c['folder_id'];
        }
        return $out;
    }

    /** @return array{last_ok: int, last_try: int, error: string, upload: array<string, int|float>|null} */
    private function state(): array
    {
        $s = $this->app->settings->get(self::STATE_SETTING);
        $s = is_array($s) ? $s : [];
        return [
            'last_ok' => is_int($s['last_ok'] ?? null) ? $s['last_ok'] : 0,
            'last_try' => is_int($s['last_try'] ?? null) ? $s['last_try'] : 0,
            'error' => is_string($s['error'] ?? null) ? $s['error'] : '',
            'upload' => self::uploadStats($s['upload'] ?? null),
        ];
    }

    /**
     * Gespeicherte Messung prüfen: nur bekannte Schlüssel mit Zahlen.
     *
     * @return array<string, int|float>|null
     */
    private static function uploadStats(mixed $raw): ?array
    {
        if (!is_array($raw) || !is_int($raw['bytes'] ?? null) || !is_int($raw['chunks'] ?? null)) {
            return null;
        }
        $out = ['bytes' => $raw['bytes'], 'chunks' => $raw['chunks'], 'retries' => is_int($raw['retries'] ?? null) ? $raw['retries'] : 0];
        foreach (['start_seconds', 'read_seconds', 'send_seconds', 'slowest_seconds', 'total_seconds'] as $k) {
            $out[$k] = is_int($raw[$k] ?? null) || is_float($raw[$k] ?? null) ? (float) $raw[$k] : 0.0;
        }
        return $out;
    }
}
