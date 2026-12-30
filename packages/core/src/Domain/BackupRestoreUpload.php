<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\BackupCrypto;

/**
 * Sicherung zum Wiederherstellen in Stücken hochladen (ChunkUpload), danach POST /admin/backup mit der Kennung. Mit Fotos,
 * Dokumenten und Anhängen ist sie schnell größer, als der Server in einer Anfrage annimmt.
 *
 * Die Datei liegt bis zum Wiederherstellen so im geschützten Ordner, wie sie hochgeladen wurde (eine verschlüsselte bleibt
 * verschlüsselt), neben den Sicherungen, die die App dort selbst ablegt (ServerBackupService).
 */
final class BackupRestoreUpload extends ChunkUpload
{
    /** Grenze gegen Versehen; vorher ist meist der Arbeitsspeicher von PHP das Hindernis. */
    public const MAX_BYTES = 2000 * 1024 * 1024;
    public const DIR = '.backup-uploads';

    protected function dir(): string
    {
        return self::DIR;
    }

    protected function extension(): string
    {
        return 'backup';
    }

    protected function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    /** Einmal die Datei, einmal ihr Inhalt (Dokumente, Fotos) */
    protected function spaceFactor(): int
    {
        return 2;
    }

    protected function tooLarge(int $size): ApiError
    {
        return ApiError::invalid(I18n::t('Die Datei ist {size} groß; eine Sicherung darf höchstens {max} haben.', ['size' => ServerLimits::format($size), 'max' => ServerLimits::format(self::MAX_BYTES)]));
    }

    protected function noSpace(int $free): ApiError
    {
        return ApiError::invalid(I18n::t('Auf dem Server ist nicht genug Platz für die Sicherung (frei sind {free}).', ['free' => ServerLimits::format($free)]));
    }

    /** Verschlüsselt, gepackt (.json.gz) oder JSON */
    protected function checkHead(string $bytes): void
    {
        if (!BackupCrypto::isEncrypted($bytes) && strncmp($bytes, "\x1f\x8b", 2) !== 0 && !str_starts_with(ltrim($bytes, "\xEF\xBB\xBF \r\n\t"), '{')) {
            throw ApiError::invalid(I18n::t('Das ist keine Datensicherung der Kompanie-App.'));
        }
    }
}
