<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Domain\ExifTime;
use KompanieApp\Core\Domain\JpegMetadata;
use PHPUnit\Framework\TestCase;

/** Aufnahmezeit aus dem EXIF lesen und als einziges EXIF in neu kodierte JPEGs schreiben (Sortierung im Album). */
final class ExifTimeTest extends TestCase
{
    /** TIFF wie von Handykameras: IFD0 mit DateTime (Bearbeitung), Exif-IFD mit DateTimeOriginal, dazu GPS-Zeiger. */
    public static function tiff(string $original, string $modified = '2026:12:20 10:00:00', bool $le = true): string
    {
        $u16 = fn (int $v): string => pack($le ? 'v' : 'n', $v);
        $u32 = fn (int $v): string => pack($le ? 'V' : 'N', $v);
        $entry = fn (int $tag, int $type, int $count, int $value): string => $u16($tag) . $u16($type) . $u32($count) . $u32($value);
        // IFD0 bei 8: 3 Einträge (2 + 36 + 4 = 42 Bytes) → Exif-IFD bei 50 (2 + 12 + 4 = 18) → Texte bei 68 und 88
        return ($le ? 'II' : 'MM') . $u16(42) . $u32(8)
            . $u16(3) . $entry(0x0132, 2, 20, 68) . $entry(0x8769, 4, 1, 50) . $entry(0x8825, 4, 1, 0) . $u32(0)
            . $u16(1) . $entry(0x9003, 2, 20, 88) . $u32(0)
            . $modified . "\0" . $original . "\0";
    }

    public static function jpeg(?string $tiff = null): string
    {
        $im = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($im, null, 90);
        $jpeg = (string) ob_get_clean();
        if ($tiff === null) {
            return $jpeg;
        }
        $payload = "Exif\0\0" . $tiff;
        // vor dem EXIF ein JFIF-Segment wie bei vielen Kameras
        return substr($jpeg, 0, 2) . "\xFF\xE0\x00\x10JFIF\0\x01\x01\0\0\x01\0\x01\0\0" . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    public function testReadsDateTimeOriginalInBothByteOrders(): void
    {
        $this->assertSame('2026:06:27 18:45:10', ExifTime::read(self::jpeg(self::tiff('2026:06:27 18:45:10'))));
        $this->assertSame('2026:06:27 18:45:10', ExifTime::read(self::jpeg(self::tiff('2026:06:27 18:45:10', le: false))));
    }

    public function testFallsBackToDateTimeAndIgnoresInvalidTimes(): void
    {
        $this->assertSame('2026:12:20 10:00:00', ExifTime::read(self::jpeg(self::tiff('0000:00:00 00:00:00'))));
        $this->assertNull(ExifTime::read(self::jpeg(self::tiff('    :  :     :  :  ', '0000:00:00 00:00:00'))));
        $this->assertNull(ExifTime::read(self::jpeg()), 'ohne EXIF');
        $this->assertNull(ExifTime::read('kein Bild'));
        $this->assertNull(ExifTime::read("\xFF\xD8\xFF\xE1\x00\x50Exif\0\0II"), 'abgeschnitten');
    }

    public function testReadsPngAndWebp(): void
    {
        $tiff = self::tiff('2025:05:01 09:30:00');
        $png = "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . str_repeat("\0", 13) . 'CRC_' . pack('N', strlen($tiff)) . 'eXIf' . $tiff . 'CRC_';
        $this->assertSame('2025:05:01 09:30:00', ExifTime::read($png));
        $exif = "Exif\0\0" . $tiff;
        $webp = 'RIFF' . pack('V', 0) . 'WEBP' . 'VP8X' . pack('V', 10) . str_repeat("\0", 10) . 'EXIF' . pack('V', strlen($exif)) . $exif;
        $this->assertSame('2025:05:01 09:30:00', ExifTime::read($webp));
    }

    public function testEmbedsOnlyTheTimeAndSurvivesNothingElse(): void
    {
        $clean = JpegMetadata::strip(self::jpeg(self::tiff('2026:06:27 18:45:10')));
        $this->assertNull(ExifTime::read($clean), 'nach dem Bereinigen ohne Zeit');
        $out = ExifTime::embed($clean, '2026:06:27 18:45:10');
        $this->assertSame('2026:06:27 18:45:10', ExifTime::read($out));
        $this->assertSame([40, 30], array_slice((array) getimagesizefromstring($out), 0, 2));
        $this->assertNotFalse(@imagecreatefromstring($out), 'Bild bleibt lesbar');
        $this->assertSame(strlen($clean) + 106, strlen($out), 'nur ein kleines EXIF (Zeit, keine weiteren Angaben)');
        if (function_exists('exif_read_data')) {
            $exif = (array) @exif_read_data('data://image/jpeg;base64,' . base64_encode($out));
            $this->assertSame('2026:06:27 18:45:10', $exif['DateTimeOriginal'] ?? null, 'auch für fremde Leser (wie Drive) gültig');
            $this->assertArrayNotHasKey('GPSLatitude', $exif);
        }
        $this->assertSame('kein jpeg', ExifTime::embed('kein jpeg', '2026:06:27 18:45:10'));
        $this->assertSame($clean, ExifTime::embed($clean, 'gestern'));
    }
}
