<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

/**
 * Das WordPress-Plugin „Kompanie-Verbindung“ im Paket der App (scripts/package.php): ein fertiges ZIP und dazu die
 * signierten Angaben {type, version, sha256}. So passen App und Plugin immer zusammen. Die App reicht beides nur weiter;
 * ob die Signatur stimmt, prüft das Plugin selbst, bevor es sich aktualisiert.
 */
final class PluginPackage
{
    public const FILE = 'kompanie-verbindung.zip';
    private const DIR = '/src/lib/verbindung/';

    public function __construct(private readonly string $root)
    {
    }

    public function file(): ?string
    {
        $file = $this->root . self::DIR . self::FILE;
        return is_file($file) ? $file : null;
    }

    /** Signierte Angaben zum ZIP; null, wenn sie fehlen (Entwicklung, Paket ohne Signatur) */
    public function signed(): ?string
    {
        $json = @file_get_contents($this->root . self::DIR . 'kompanie-verbindung.json');
        return is_string($json) && $json !== '' ? $json : null;
    }
}
