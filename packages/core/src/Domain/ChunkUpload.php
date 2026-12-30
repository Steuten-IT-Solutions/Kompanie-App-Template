<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\FileStorage;

/**
 * Eine große Datei in Stücken hochladen, damit jede Anfrage unter post_max_size des Servers bleibt (und unter Grenzen des
 * Webservers davor, der größere Anfragen mit 413 ablehnt): Update-Pakete (Update\UpdateUpload) und Sicherungen
 * (BackupRestoreUpload).
 *
 * Die Sitzung liegt im geschützten Bereich der Dateiablage (dir()/<Kennung>.json, die Datei daneben mit extension()).
 * Liegengebliebene löscht prune() nach STALE Sekunden.
 */
abstract class ChunkUpload
{
    /** Größtes Stück (Rohdaten); kleiner, wenn post_max_size es verlangt (Base64 braucht ein Drittel mehr). */
    public const CHUNK_MAX = 4 * 1024 * 1024;
    private const CHUNK_MIN = 256 * 1024;
    public const STALE = 86400;

    public function __construct(private readonly FileStorage $files, private readonly Time $time)
    {
    }

    /** Eigener Ordner im geschützten Bereich */
    abstract protected function dir(): string;

    /** Endung der Datei, ohne Punkt */
    abstract protected function extension(): string;

    abstract protected function maxBytes(): int;

    /** So viel Platz muss frei sein, als Vielfaches der Datei. */
    abstract protected function spaceFactor(): int;

    /** @return ApiError Meldung, wenn die Datei größer als maxBytes() ist */
    abstract protected function tooLarge(int $size): ApiError;

    /** @return ApiError Meldung, wenn der Platz nicht reicht */
    abstract protected function noSpace(int $free): ApiError;

    /** Prüft den Anfang der Datei (erstes Stück); wirft ApiError, wenn es keine passende ist. */
    abstract protected function checkHead(string $bytes): void;

    /**
     * Sitzung anlegen.
     *
     * @return array{id: string, chunk_size: int, max_bytes: int}
     */
    public function start(mixed $size): array
    {
        $size = Input::integer($size) ?? 0;
        if ($size < 1) {
            throw ApiError::invalid(I18n::t('Die Datei ist leer.'));
        }
        if ($size > $this->maxBytes()) {
            throw $this->tooLarge($size);
        }
        $this->prune();
        $id = bin2hex(random_bytes(16));
        $free = @disk_free_space(dirname($this->path($id, $this->extension())));
        if ($free !== false && $free < $this->spaceFactor() * $size) {
            throw $this->noSpace((int) $free);
        }
        if (@file_put_contents($this->path($id, $this->extension()), '') === false) {
            throw new \RuntimeException(I18n::t('Die Datei lässt sich auf dem Server nicht zwischenspeichern.'));
        }
        $this->save($id, ['size' => $size, 'received' => 0, 'last' => 0]);
        return ['id' => $id, 'chunk_size' => self::chunkSize(), 'max_bytes' => $this->maxBytes()];
    }

    /** @return array{received: int} */
    public function chunk(mixed $upload, mixed $offset, mixed $data): array
    {
        [$id, $session] = $this->load($upload);
        $offset = Input::integer($offset);
        $bytes = is_string($data) ? base64_decode($data, true) : false;
        if ($offset === null || $bytes === false || $bytes === '') {
            throw ApiError::invalid(I18n::t('Es ist kein Stück der Datei angekommen.'));
        }
        $len = strlen($bytes);
        $received = $session['received'];
        if ($offset < $received && $offset + $len === $received && $len === $session['last']) {
            return ['received' => $received]; // das letzte Stück noch einmal (Antwort verloren): schon da
        }
        if ($offset !== $received) {
            throw ApiError::invalid(I18n::t('Das Stück passt nicht (erwartet ab Byte {offset}). Bitte die Datei neu hochladen.', ['offset' => $received]));
        }
        if ($len > self::CHUNK_MAX || $received + $len > $session['size']) {
            throw ApiError::invalid(I18n::t('Das Stück ist größer als angekündigt.'));
        }
        if ($offset === 0) {
            $this->checkHead($bytes);
        }
        if (@file_put_contents($this->path($id, $this->extension()), $bytes, FILE_APPEND) !== $len) {
            throw ApiError::invalid(I18n::t('Das Stück lässt sich nicht speichern (Platte voll?).'));
        }
        $session['received'] = $received + $len;
        $session['last'] = $len;
        $this->save($id, $session);
        return ['received' => $session['received']];
    }

    /** Pfad der vollständig angekommenen Datei. */
    public function file(mixed $upload): string
    {
        [$id, $session] = $this->load($upload);
        $path = $this->path($id, $this->extension());
        clearstatcache(true, $path);
        if ($session['received'] !== $session['size'] || (int) @filesize($path) !== $session['size']) {
            throw ApiError::invalid(I18n::t('Die Datei ist noch nicht vollständig angekommen.'));
        }
        return $path;
    }

    /** Sitzung und Datei löschen (fertig oder abgebrochen); unbekannte Kennungen still übergehen. */
    public function remove(mixed $upload): void
    {
        if (is_string($upload) && preg_match('/^[a-f0-9]{32}$/', $upload) === 1) {
            $this->files->delete($this->dir() . '/' . $upload . '.' . $this->extension(), false);
            $this->files->delete($this->dir() . '/' . $upload . '.json', false);
        }
    }

    /** Liegengebliebene Sitzungen löschen (ohne neues Stück seit STALE Sekunden). */
    public function prune(): void
    {
        $dir = dirname($this->path('x', 'json'));
        $limit = $this->time->timestamp() - self::STALE;
        foreach ([...(glob($dir . '/*.json') ?: []), ...(glob($dir . '/*.' . $this->extension()) ?: [])] as $file) {
            if (preg_match('/^[a-f0-9]{32}$/', pathinfo($file, PATHINFO_FILENAME)) === 1 && (int) @filemtime($file) < $limit) {
                @unlink($file);
            }
        }
    }

    /** Größe eines Stücks: höchstens CHUNK_MAX, als Base64 in JSON unter post_max_size. */
    public static function chunkSize(): int
    {
        $post = ServerLimits::postMaxSize();
        $size = self::CHUNK_MAX;
        if ($post !== null) {
            $size = min($size, (int) floor(($post - 64 * 1024) * 3 / 4));
        }
        $size -= $size % (64 * 1024);
        return max(self::CHUNK_MIN, $size);
    }

    /** @return array{0: string, 1: array{size: int, received: int, last: int}} */
    private function load(mixed $upload): array
    {
        $id = is_string($upload) && preg_match('/^[a-f0-9]{32}$/', $upload) === 1 ? $upload : null;
        $raw = $id !== null ? @file_get_contents($this->path($id, 'json')) : false;
        $s = is_string($raw) ? json_decode($raw, true) : null;
        if ($id === null || !is_array($s) || !is_int($s['size'] ?? null) || !is_int($s['received'] ?? null) || !is_int($s['last'] ?? null)) {
            throw ApiError::notFound(I18n::t('Die Sitzung zum Hochladen gibt es nicht (mehr). Bitte die Datei neu hochladen.'));
        }
        return [$id, ['size' => $s['size'], 'received' => $s['received'], 'last' => $s['last']]];
    }

    /** @param array{size: int, received: int, last: int} $session */
    private function save(string $id, array $session): void
    {
        if (@file_put_contents($this->path($id, 'json'), (string) json_encode($session)) === false) {
            throw new \RuntimeException(I18n::t('Die Sitzung zum Hochladen lässt sich nicht speichern.'));
        }
    }

    private function path(string $id, string $ext): string
    {
        return $this->files->path($this->dir() . '/' . $id . '.' . $ext, false);
    }
}
