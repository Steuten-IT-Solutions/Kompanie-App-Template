<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\I18n\I18n;

/**
 * Aufnahmezeit von Fotos: aus dem EXIF des Originals lesen und in das neu kodierte JPEG zurückschreiben.
 *
 * Hochgeladene Bilder werden neu kodiert und verlieren dabei alle Metadaten (JpegMetadata, auch der GPS-Ort). Damit
 * Alben trotzdem nach Aufnahmezeit sortiert sind, bekommt das neue JPEG ein EXIF mit nur der Aufnahmezeit (DateTime und
 * DateTimeOriginal, ohne Ort, Kamera oder Seriennummer). Google Drive liest sie daraus (imageMediaMetadata.time), und
 * der Abgleich übernimmt sie wie bei Fotos, die direkt in Drive liegen.
 *
 * Gelesen wird ohne die PHP-Erweiterung exif, die nicht jeder Hoster hat: aus JPEG (APP1), PNG (eXIf) und WebP (EXIF).
 */
final class ExifTime
{
    private const TAG_DATETIME = 0x0132;
    private const TAG_EXIF_IFD = 0x8769;
    private const TAG_ORIGINAL = 0x9003;
    private const TAG_DIGITIZED = 0x9004;

    /** Höchstens so viele Bytes vom Anfang einer Datei lesen: Dort steht das EXIF (bei JPEG höchstens 64 KB). */
    public const HEAD_BYTES = 262144;

    /** Aufnahmezeit im EXIF-Format „JJJJ:MM:TT hh:mm:ss“ (Ortszeit der Kamera) oder null. */
    public static function read(string $bytes): ?string
    {
        $tiff = self::tiff($bytes);
        return $tiff !== null ? self::fromTiff($tiff) : null;
    }

    /** Wie read(), aber aus dem Anfang einer Datei. */
    public static function readFile(string $file): ?string
    {
        $head = @file_get_contents($file, false, null, 0, self::HEAD_BYTES);
        return is_string($head) && $head !== '' ? self::read($head) : null;
    }

    /** JPEG mit einem EXIF, das nur die Aufnahmezeit trägt, direkt nach dem Bildanfang; anderes bleibt unverändert. */
    public static function embed(string $jpeg, string $time): string
    {
        if (!str_starts_with($jpeg, "\xFF\xD8") || self::valid($time) === null) {
            return $jpeg;
        }
        $value = $time . "\0"; // ASCII mit Nullbyte: 20 Bytes
        // TIFF (big endian): IFD0 bei 8 mit DateTime und Zeiger aufs Exif-IFD (bei 38), dahinter die beiden Texte.
        $tiff = "MM\x00\x2A" . pack('N', 8)
            . pack('n', 2)
            . pack('nnNN', self::TAG_DATETIME, 2, 20, 56)
            . pack('nnNN', self::TAG_EXIF_IFD, 4, 1, 38)
            . pack('N', 0)
            . pack('n', 1)
            . pack('nnNN', self::TAG_ORIGINAL, 2, 20, 76)
            . pack('N', 0)
            . $value . $value;
        $payload = "Exif\x00\x00" . $tiff;
        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    /** Wie embed(), an Ort und Stelle. */
    public static function embedFile(string $file, string $time): void
    {
        $data = @file_get_contents($file);
        if ($data === false || $data === '') {
            return;
        }
        $out = self::embed($data, $time);
        if ($out !== $data && @file_put_contents($file, $out) === false) {
            throw new \RuntimeException(I18n::t('Das Bild kann nicht gespeichert werden.'));
        }
    }

    /** Der TIFF-Block des EXIF in JPEG, PNG oder WebP. */
    private static function tiff(string $b): ?string
    {
        if (str_starts_with($b, "\xFF\xD8")) {
            return self::jpegTiff($b);
        }
        if (str_starts_with($b, "\x89PNG\r\n\x1A\n")) {
            return self::chunk($b, 8, 'eXIf', false);
        }
        if (str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP') {
            $data = self::chunk($b, 12, 'EXIF', true);
            return $data !== null && str_starts_with($data, "Exif\x00\x00") ? substr($data, 6) : $data;
        }
        return null;
    }

    private static function jpegTiff(string $b): ?string
    {
        $pos = 2;
        $len = strlen($b);
        while ($pos + 4 <= $len) {
            if ($b[$pos] !== "\xFF") {
                return null;
            }
            $marker = ord($b[$pos + 1]);
            if ($marker === 0xFF) {
                $pos++;
                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) { // ab den Bilddaten kommt kein EXIF mehr
                return null;
            }
            if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $pos += 2;
                continue;
            }
            $size = self::u16(substr($b, $pos + 2, 2), false);
            if ($size < 2) {
                return null;
            }
            if ($marker === 0xE1 && substr($b, $pos + 4, 6) === "Exif\x00\x00") {
                return substr($b, $pos + 10, $size - 8);
            }
            $pos += 2 + $size;
        }
        return null;
    }

    /** Inhalt des ersten Chunks $type; PNG: Länge big endian vor dem Typ, RIFF: Typ vor der Länge (little endian). */
    private static function chunk(string $b, int $pos, string $type, bool $riff): ?string
    {
        $len = strlen($b);
        while ($pos + 8 <= $len) {
            $size = $riff ? self::u32(substr($b, $pos + 4, 4), true) : self::u32(substr($b, $pos, 4), false);
            $name = $riff ? substr($b, $pos, 4) : substr($b, $pos + 4, 4);
            if ($name === $type) {
                return substr($b, $pos + 8, $size);
            }
            // PNG: Länge, Typ, Daten, CRC; RIFF: Typ, Länge, Daten, auf gerade Länge aufgefüllt
            $pos += 8 + $size + ($riff ? $size % 2 : 4);
        }
        return null;
    }

    /** DateTimeOriginal, sonst DateTimeDigitized, sonst DateTime aus IFD0. */
    private static function fromTiff(string $t): ?string
    {
        $order = substr($t, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return null;
        }
        $le = $order === 'II';
        if (self::u16(substr($t, 2, 2), $le) !== 42) {
            return null;
        }
        $ifd0 = self::entries($t, self::u32(substr($t, 4, 4), $le), $le);
        $exif = isset($ifd0[self::TAG_EXIF_IFD]) ? self::entries($t, self::u32($ifd0[self::TAG_EXIF_IFD][2], $le), $le) : [];
        foreach ([$exif[self::TAG_ORIGINAL] ?? null, $exif[self::TAG_DIGITIZED] ?? null, $ifd0[self::TAG_DATETIME] ?? null] as $entry) {
            $time = $entry !== null ? self::ascii($t, $entry, $le) : null;
            if ($time !== null) {
                return $time;
            }
        }
        return null;
    }

    /**
     * Einträge eines IFD nach Tag.
     *
     * @return array<int, array{0: int, 1: int, 2: string}> Typ, Anzahl, Wert/Offset (4 Bytes)
     */
    private static function entries(string $t, int $offset, bool $le): array
    {
        if ($offset < 8 || $offset + 2 > strlen($t)) {
            return [];
        }
        $n = min(self::u16(substr($t, $offset, 2), $le), 512);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $e = substr($t, $offset + 2 + 12 * $i, 12);
            if (strlen($e) < 12) {
                break;
            }
            $out[self::u16(substr($e, 0, 2), $le)] = [self::u16(substr($e, 2, 2), $le), self::u32(substr($e, 4, 4), $le), substr($e, 8, 4)];
        }
        return $out;
    }

    /** @param array{0: int, 1: int, 2: string} $entry */
    private static function ascii(string $t, array $entry, bool $le): ?string
    {
        [$type, $count, $value] = $entry;
        if ($type !== 2 || $count < 19 || $count > 64) {
            return null;
        }
        $raw = $count <= 4 ? $value : substr($t, self::u32($value, $le), $count);
        return self::valid(substr($raw, 0, 19));
    }

    /** „JJJJ:MM:TT hh:mm:ss“ mit echtem Datum, sonst null (Kameras ohne Uhr schreiben Nullen oder Leerzeichen). */
    private static function valid(string $s): ?string
    {
        if (!preg_match('/^(\d{4}):(\d{2}):(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $s, $m)) {
            return null;
        }
        [, $y, $mo, $d, $h, $mi, $se] = array_map('intval', $m);
        if ($y < 1900 || !checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $se > 59) {
            return null;
        }
        return $s;
    }

    private static function u16(string $b, bool $le): int
    {
        return strlen($b) < 2 ? 0 : (int) unpack($le ? 'v' : 'n', $b)[1];
    }

    private static function u32(string $b, bool $le): int
    {
        return strlen($b) < 4 ? 0 : (int) unpack($le ? 'V' : 'N', $b)[1];
    }
}
