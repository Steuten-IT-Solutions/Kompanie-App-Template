<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

/** Bausteine einer iCalendar-Datei (RFC 5545), für das Kalender-Abo (CalendarFeedService) und Termine der Webseite (SiteAreas). */
final class Ics
{
    /**
     * DTSTART und DTEND: ganztägig als Datum (Ende ausschließlich, wie in der App), sonst in UTC.
     *
     * @param array<string, mixed> $e start, end, all_day
     * @return list<string>
     */
    public static function times(array $e, \DateTimeZone $tz): array
    {
        $start = (string) $e['start'];
        $end = (string) (($e['end'] ?? '') !== '' ? $e['end'] : $start);
        if (($e['all_day'] ?? false) || strlen($start) === 10) {
            $s = substr($start, 0, 10);
            $last = substr($end, 0, 10);
            if ($last <= $s) {
                $last = (new \DateTimeImmutable($s))->modify('+1 day')->format('Y-m-d');
            }
            return ['DTSTART;VALUE=DATE:' . str_replace('-', '', $s), 'DTEND;VALUE=DATE:' . str_replace('-', '', $last)];
        }
        $utc = new \DateTimeZone('UTC');
        $s = (new \DateTimeImmutable($start, $tz))->setTimezone($utc);
        $en = (new \DateTimeImmutable($end, $tz))->setTimezone($utc);
        if ($en < $s) {
            $en = $s;
        }
        return ['DTSTART:' . $s->format('Ymd\THis\Z'), 'DTEND:' . $en->format('Ymd\THis\Z')];
    }

    /** Text für einen Wert in iCalendar: Backslash, Semikolon, Komma und Zeilenumbrüche maskiert. */
    public static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $s);
    }

    /** Zeilen über 75 Bytes falten (RFC 5545, 3.1), ohne ein UTF-8-Zeichen zu teilen. */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $len = 0;
        $limit = 75;
        foreach (mb_str_split($line, 1, 'UTF-8') as $ch) {
            $b = strlen($ch);
            if ($len + $b > $limit) {
                $out .= "\r\n ";
                $len = 1;
                $limit = 75;
            }
            $out .= $ch;
            $len += $b;
        }
        return $out;
    }
}
