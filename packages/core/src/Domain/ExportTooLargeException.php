<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

/** Google exportiert eine Google-eigene Datei nicht, weil das Ergebnis größer als 10 MB wäre (DriveClient::export). */
final class ExportTooLargeException extends \RuntimeException
{
}
