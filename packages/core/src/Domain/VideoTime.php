<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

/**
 * Aufnahmezeit von Videos (MP4, MOV) aus dem Movie Header (moov/mvhd), für die Sortierung im Album.
 *
 * Google Drive liefert für Videos keine Aufnahmezeit (videoMediaMetadata kennt nur Maße und Dauer). Handys schreiben
 * sie aber in den Kopf der Datei: creation_time im mvhd, in Sekunden seit 1904 in UTC. Gelesen werden nur die
 * Kopfzeilen der Atome (je 8 bis 16 Bytes) und der Anfang von mvhd, nie die Videodaten; liegt moov am Ende der Datei
 * (bei Handys üblich), springt der Leser über mdat hinweg. So reichen auch bei Videos in Drive wenige kleine
 * Ausschnitte. WebM hat keine verlässliche Aufnahmezeit und bleibt ohne.
 */
final class VideoTime
{
    /** Sekunden von 1904-01-01 bis 1970-01-01 (Zeitrechnung von QuickTime/MP4). */
    private const EPOCH_1904 = 2082844800;

    /** Höchstens so viele Atome auf einer Ebene ansehen (Schutz vor kaputten Dateien). */
    private const MAX_ATOMS = 64;

    /**
     * Aufnahmezeit als Unix-Zeitstempel (UTC) oder null.
     *
     * @param \Closure(int, int): string $read liest $length Bytes ab $offset (am Dateiende weniger oder '')
     * @param int $size Größe der Datei; 0, wenn unbekannt (dann bis $read nichts mehr liefert)
     */
    public static function read(\Closure $read, int $size): ?int
    {
        $limit = $size > 0 ? $size : PHP_INT_MAX;
        $moov = self::find($read, 0, $limit, 'moov');
        if ($moov === null) {
            return null;
        }
        $mvhd = self::find($read, $moov[0], $moov[1], 'mvhd');
        if ($mvhd === null) {
            return null;
        }
        $body = $read($mvhd[0], 12);
        if (strlen($body) < 8) {
            return null;
        }
        $version = ord($body[0]);
        if ($version === 1) {
            if (strlen($body) < 12) {
                return null;
            }
            $parts = unpack('Nhi/Nlo', substr($body, 4, 8));
            $seconds = is_array($parts) ? ((int) $parts['hi'] << 32) | (int) $parts['lo'] : 0;
        } else {
            $seconds = self::u32(substr($body, 4, 4));
        }
        $ts = $seconds - self::EPOCH_1904;
        // 0 (nicht gesetzt) und Unsinn verwerfen: vor 1990 oder mehr als einen Tag in der Zukunft
        return $ts >= 631152000 && $ts <= time() + 86400 ? $ts : null;
    }

    /** Wie read(), aus einer Datei auf dem Server. */
    public static function readFile(string $file): ?int
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            $read = static function (int $offset, int $length) use ($fh): string {
                if (fseek($fh, $offset) !== 0 || $length < 1) {
                    return '';
                }
                return (string) fread($fh, $length);
            };
            return self::read($read, (int) (fstat($fh)['size'] ?? 0));
        } finally {
            fclose($fh);
        }
    }

    /** Zeitstempel als Ortszeit 'Y-m-d H:i:s', so wie Fotos ihre Aufnahmezeit tragen (EXIF ist Ortszeit). */
    public static function local(?int $ts, \DateTimeZone $tz): ?string
    {
        return $ts === null ? null : (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d H:i:s');
    }

    /**
     * Erstes Atom $type zwischen $from und $to.
     *
     * @return array{0: int, 1: int}|null Anfang und Ende seines Inhalts
     */
    private static function find(\Closure $read, int $from, int $to, string $type): ?array
    {
        $pos = $from;
        for ($i = 0; $i < self::MAX_ATOMS && $pos + 8 <= $to; $i++) {
            $head = $read($pos, 16);
            if (strlen($head) < 8) {
                return null;
            }
            $name = substr($head, 4, 4);
            if (!preg_match('/^[\x20-\x7E\xA9]{4}$/', $name)) {
                return null; // kein MP4/MOV-Aufbau (z. B. WebM)
            }
            $length = self::u32(substr($head, 0, 4));
            $header = 8;
            if ($length === 1) { // 64-Bit-Länge (große mdat)
                if (strlen($head) < 16) {
                    return null;
                }
                $parts = unpack('Nhi/Nlo', substr($head, 8, 8));
                $length = is_array($parts) ? ((int) $parts['hi'] << 32) | (int) $parts['lo'] : 0;
                $header = 16;
            } elseif ($length === 0) { // bis zum Ende der Datei
                $length = $to - $pos;
            }
            if ($length < $header) {
                return null;
            }
            if ($name === $type) {
                return [$pos + $header, min($to, $pos + $length)];
            }
            $pos += $length;
        }
        return null;
    }

    private static function u32(string $b): int
    {
        return strlen($b) < 4 ? 0 : (int) unpack('N', $b)[1];
    }
}
