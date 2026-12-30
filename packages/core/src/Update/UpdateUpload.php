<?php

declare(strict_types=1);

namespace KompanieApp\Core\Update;

use KompanieApp\Core\Domain\ChunkUpload;
use KompanieApp\Core\Domain\ServerLimits;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;

/**
 * Update-Paket hochladen statt herunterladen (z. B. wenn der Server die Pakete nicht laden kann oder eine bestimmte
 * Version eingespielt werden soll), in Stücken (ChunkUpload).
 *
 * Eingespielt wird nur ein Paket, das genau so in der signierten Update-Liste steht (SHA-256 und Größe,
 * UpdateService::identifyUpload): Ein Admin kann so keinen fremden oder veränderten Code auf den Server bringen.
 */
final class UpdateUpload extends ChunkUpload
{
    /** Größtes Paket; die Pakete sind heute etwa 12 MB groß. */
    public const MAX_BYTES = 100 * 1024 * 1024;
    public const DIR = '.update-uploads';

    protected function dir(): string
    {
        return self::DIR;
    }

    protected function extension(): string
    {
        return 'zip';
    }

    protected function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    protected function spaceFactor(): int
    {
        return 3;
    }

    protected function tooLarge(int $size): ApiError
    {
        return ApiError::invalid(I18n::t('Die Datei ist {size} groß; ein Update-Paket hat höchstens {max}.', ['size' => ServerLimits::format($size), 'max' => ServerLimits::format(self::MAX_BYTES)]));
    }

    protected function noSpace(int $free): ApiError
    {
        return ApiError::invalid(I18n::t('Auf dem Server ist nicht genug Platz für das Update (frei sind {free}).', ['free' => ServerLimits::format($free)]));
    }

    protected function checkHead(string $bytes): void
    {
        if (strncmp($bytes, "PK\x03\x04", 4) !== 0) {
            throw ApiError::invalid(I18n::t('Die Datei ist kein Update-Paket (ZIP-Datei, z. B. kompanie-app-standalone.zip).'));
        }
    }
}
