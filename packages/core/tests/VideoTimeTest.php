<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Domain\VideoTime;
use PHPUnit\Framework\TestCase;

/** Aufnahmezeit von Videos aus moov/mvhd (MP4, MOV), auch wenn moov hinter den Videodaten liegt. */
final class VideoTimeTest extends TestCase
{
    private const EPOCH_1904 = 2082844800;

    private static function atom(string $type, string $body): string
    {
        return pack('N', strlen($body) + 8) . $type . $body;
    }

    /**
     * MP4 wie vom Handy: ftyp, mdat (Videodaten), moov mit mvhd am Ende.
     *
     * @param bool $wide mdat mit 64-Bit-Länge, mvhd in Version 1
     */
    public static function mp4(int $ts, bool $moovFirst = false, bool $wide = false, int $data = 3000): string
    {
        $ftyp = self::atom('ftyp', 'mp42' . "\0\0\0\0" . 'mp42isom');
        $mdat = $wide
            ? pack('N', 1) . 'mdat' . pack('NN', 0, $data + 16) . str_repeat('v', $data)
            : self::atom('mdat', str_repeat('v', $data));
        $t = $ts + self::EPOCH_1904;
        $mvhd = $wide
            ? self::atom('mvhd', "\x01\0\0\0" . pack('NN', 0, $t) . pack('NN', 0, $t) . str_repeat("\0", 80))
            : self::atom('mvhd', "\0\0\0\0" . pack('N', $t) . pack('N', $t) . str_repeat("\0", 80));
        $moov = self::atom('moov', $mvhd . self::atom('trak', str_repeat('t', 50)));
        return $moovFirst ? $ftyp . $moov . $mdat : $ftyp . $mdat . $moov;
    }

    /** @return array{0: \Closure(int, int): string, 1: \ArrayObject<int, int>} Leser und Liste der gelesenen Längen */
    private static function reader(string $bytes): array
    {
        $log = new \ArrayObject();
        return [static function (int $offset, int $length) use ($bytes, $log): string {
            $log[] = $length;
            return (string) substr($bytes, $offset, $length);
        }, $log];
    }

    public function testReadsCreationTimeWhereverMoovIs(): void
    {
        $ts = (int) gmmktime(14, 30, 5, 6, 27, 2026);
        foreach ([[false, false], [true, false], [false, true]] as [$first, $wide]) {
            $file = self::mp4($ts, $first, $wide);
            [$read, $log] = self::reader($file);
            $this->assertSame($ts, VideoTime::read($read, strlen($file)), json_encode([$first, $wide]));
            $this->assertLessThan(100, array_sum($log->getArrayCopy()), 'nur Kopfzeilen, keine Videodaten');
        }
    }

    public function testLocalTimeAndUnusableValues(): void
    {
        $ts = (int) gmmktime(14, 30, 5, 6, 27, 2026);
        $this->assertSame('2026-06-27 16:30:05', VideoTime::local($ts, new \DateTimeZone('Europe/Berlin')), 'Sommerzeit');
        $this->assertNull(VideoTime::local(null, new \DateTimeZone('UTC')));
        [$read] = self::reader(self::mp4(-self::EPOCH_1904)); // creation_time 0 = nicht gesetzt
        $this->assertNull(VideoTime::read($read, 0));
        [$read] = self::reader("\x1A\x45\xDF\xA3" . str_repeat("\0", 60)); // WebM
        $this->assertNull(VideoTime::read($read, 64));
        [$read] = self::reader(self::atom('ftyp', 'mp42') . self::atom('mdat', 'x'));
        $this->assertNull(VideoTime::read($read, 0), 'ohne moov');
        $this->assertNull(VideoTime::readFile('/gibt/es/nicht.mp4'));
    }

    public function testReadsFromFile(): void
    {
        $ts = (int) gmmktime(8, 0, 0, 1, 2, 2025);
        $file = (string) tempnam(sys_get_temp_dir(), 'vt');
        file_put_contents($file, self::mp4($ts));
        try {
            $this->assertSame($ts, VideoTime::readFile($file));
        } finally {
            unlink($file);
        }
    }
}
