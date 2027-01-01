<?php

declare(strict_types=1);

namespace KompanieApp\Contract;

use KompanieApp\Core\Infra\BufferedStream;
use KompanieApp\Core\Infra\SequentialHttp;
use KompanieApp\Core\Port\ExtendedHttpClient;
use KompanieApp\Core\Port\StreamingHttpClient;

/**
 * Nur für Tests: simuliert Google Drive, einen Kalender (https://kalender.test/test.ics)
 * und einen News-Feed (https://news.test/feed), damit E2E-Tests ohne Netz laufen.
 * Inhalte wie in der WordPress-Testinstanz (scripts/setup-test-wp.sh, tests/wordpress/drive-mock.php).
 * Mehrere Anfragen und Downloads nacheinander (SequentialHttp), damit dieselben Wege wie mit cURL laufen.
 */
final class MockHttp implements ExtendedHttpClient, StreamingHttpClient
{
    use SequentialHttp;

    /** Simulierter Empfänger der Fehlermeldungen (Issue #64): nimmt jede an und legt sie im Datenverzeichnis ab. */
    public const REPORT_URL = 'https://meldungen.test/reports';
    /** Kleines Video (WebM, 2 Sekunden) für die Galerie */
    public const VIDEO = __DIR__ . '/../fixtures/galerie-video.webm';
    /** Ergänzung der update.json für die Testinstallation (Kernel, $packageOverride) */
    public const PACKAGE = ['reportUrl' => self::REPORT_URL, 'kompanie' => 'org/kompanie-test'];

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 15, bool $followRedirects = true): array
    {
        $ok = static fn (string|array $b, string $type = 'application/json'): array => ['status' => 200, 'headers' => ['content-type' => $type], 'body' => is_string($b) ? $b : (string) json_encode($b)];
        if (str_starts_with($url, 'https://oauth2.googleapis.com/token')) {
            parse_str((string) $body, $form);
            // „Mit Google verbinden“: Der Code TESTCODE gilt, alles andere lehnt Google ab.
            if (($form['grant_type'] ?? '') === 'authorization_code') {
                return ($form['code'] ?? '') === 'TESTCODE'
                    ? $ok(['access_token' => 'TEST', 'expires_in' => 3600, 'refresh_token' => 'TESTREFRESH', 'scope' => 'https://www.googleapis.com/auth/drive.readonly https://www.googleapis.com/auth/calendar.readonly'])
                    : ['status' => 400, 'headers' => [], 'body' => '{"error":"invalid_grant","error_description":"Bad Request"}'];
            }
            return $ok(['access_token' => 'TEST', 'expires_in' => 3600]);
        }
        if (str_starts_with($url, 'https://oauth2.googleapis.com/revoke')) {
            return $ok('');
        }
        if (str_starts_with($url, 'https://www.googleapis.com/drive/v3/about')) {
            return $ok(['user' => ['emailAddress' => 'kompanie@example.org']]);
        }
        if ($url === self::REPORT_URL) {
            $dir = (string) getenv('KOMPANIE_DATA_DIR');
            if ($dir !== '' && is_dir($dir)) {
                file_put_contents($dir . '/mock-reports.jsonl', (string) $body . "\n", FILE_APPEND | LOCK_EX);
            }
            return ['status' => 201, 'headers' => ['content-type' => 'application/json'], 'body' => '{"ok":true}'];
        }
        if (str_starts_with($url, 'https://kalender.test/')) {
            return $ok(self::ics(), 'text/calendar');
        }
        if (str_starts_with($url, 'https://news.test/')) {
            return $ok(self::rss(), 'application/rss+xml');
        }
        if (str_starts_with($url, 'https://lh3.googleusercontent.com/drive-storage/')) {
            // Vorschaubild eines Videos (thumbnailLink)
            $im = imagecreatetruecolor(1600, 900);
            imagefill($im, 0, 0, (int) imagecolorallocate($im, 160, 60, 40));
            ob_start();
            imagejpeg($im, null, 80);
            return $ok((string) ob_get_clean(), 'image/jpeg');
        }
        if (!str_starts_with($url, 'https://www.googleapis.com/drive/v3/files')) {
            return ['status' => 404, 'headers' => [], 'body' => ''];
        }
        if (str_contains($url, '/files/VID1?')) {
            // Video (Issue #182): Vorschaubild und Ausschnitte per Range wie bei Google
            if (str_contains($url, 'fields=thumbnailLink')) {
                return $ok(['thumbnailLink' => 'https://lh3.googleusercontent.com/drive-storage/VID1=s220']);
            }
            $video = (string) file_get_contents(self::VIDEO);
            if (preg_match('/^bytes=(\d+)-(\d+)$/', (string) ($headers['Range'] ?? ''), $r)) {
                $end = min((int) $r[2], strlen($video) - 1);
                return ['status' => 206, 'headers' => ['content-type' => 'video/webm', 'content-range' => 'bytes ' . $r[1] . '-' . $end . '/' . strlen($video)], 'body' => substr($video, (int) $r[1], $end - (int) $r[1] + 1)];
            }
            return $ok($video, 'video/webm');
        }
        if (preg_match('#/files/([^/?]+)\?alt=media#', $url, $m)) {
            $colors = ['IMG1' => [47, 93, 138], 'IMG2' => [217, 164, 65], 'IMG3' => [46, 107, 63], 'IMG4' => [120, 60, 120]];
            $c = $colors[$m[1]] ?? [120, 120, 120];
            $im = imagecreatetruecolor(1200, 800);
            imagefill($im, 0, 0, (int) imagecolorallocate($im, $c[0], $c[1], $c[2]));
            ob_start();
            imagejpeg($im, null, 80);
            return $ok((string) ob_get_clean(), 'image/jpeg');
        }
        $folder = 'application/vnd.google-apps.folder';
        $y = gmdate('Y');
        $tree = [
            'TESTROOT' => [['id' => 'Y', 'name' => $y, 'mimeType' => $folder]],
            'Y' => [
                ['id' => 'A1', 'name' => 'Sommerfest', 'mimeType' => $folder, 'createdTime' => $y . '-06-28T00:00:00Z'],
                ['id' => 'A2', 'name' => 'Vereinsabend', 'mimeType' => $folder, 'createdTime' => $y . '-03-01T00:00:00Z'],
                ['id' => 'A3', 'name' => 'Umzug', 'mimeType' => $folder, 'createdTime' => $y . '-05-01T00:00:00Z'],
            ],
            'A3' => [
                ['id' => 'IMG5', 'name' => '5.jpg', 'mimeType' => 'image/jpeg', 'md5Checksum' => '5'],
                ['id' => 'VID1', 'name' => 'umzug.webm', 'mimeType' => 'video/webm', 'md5Checksum' => 'v1', 'size' => (string) filesize(self::VIDEO), 'videoMediaMetadata' => ['width' => 160, 'height' => 90, 'durationMillis' => '2000']],
            ],
            'A1' => [
                ['id' => 'IMG1', 'name' => '1.jpg', 'mimeType' => 'image/jpeg', 'md5Checksum' => '1'],
                ['id' => 'IMG2', 'name' => '2.jpg', 'mimeType' => 'image/jpeg', 'md5Checksum' => '2'],
                ['id' => 'I1', 'name' => 'intern', 'mimeType' => $folder],
            ],
            'I1' => [['id' => 'IMG3', 'name' => '3.jpg', 'mimeType' => 'image/jpeg', 'md5Checksum' => '3']],
            'A2' => [['id' => 'I2', 'name' => 'intern', 'mimeType' => $folder]],
            'I2' => [['id' => 'IMG4', 'name' => '4.jpg', 'mimeType' => 'image/jpeg', 'md5Checksum' => '4']],
        ];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        // Ein Ordner oder mehrere (Sammelabfrage): Einträge mit parents wie bei Google.
        preg_match_all("/'([^']+)' in parents/", (string) ($q['q'] ?? ''), $m);
        $files = [];
        foreach ($m[1] as $parent) {
            foreach ($tree[$parent] ?? [] as $f) {
                $files[] = $f + ['parents' => [$parent]];
            }
        }
        return $ok(['files' => $files]);
    }

    public function stream(string $url, array $headers, \Closure $onHead, \Closure $onData, int $timeoutSeconds = 120): bool
    {
        return BufferedStream::emit($this->request('GET', $url, $headers, null, $timeoutSeconds), $onHead, $onData);
    }

    private static function ics(): string
    {
        // Alles relativ zu heute: Die App zeigt nur 365 Tage voraus, ein festes Datum im nächsten Jahr läge Anfang Januar dahinter.
        $day = static fn (int $n): string => date('Ymd', time() + $n * 86400);
        $in7 = $day(7);
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
            . "BEGIN:VEVENT\r\nUID:e1\r\nDTSTART;VALUE=DATE:{$day(120)}\r\nDTEND;VALUE=DATE:{$day(121)}\r\nSUMMARY:Frühlingsfest\r\nLOCATION:Marktplatz\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:e2\r\nDTSTART;TZID=Europe/Berlin:{$in7}T190000\r\nDTEND;TZID=Europe/Berlin:{$in7}T230000\r\nSUMMARY:Vereinsabend\r\nLOCATION:Vereinslokal\r\nDESCRIPTION:Bitte pünktlich sein!\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:e3\r\nDTSTART;VALUE=DATE:{$day(170)}\r\nDTEND;VALUE=DATE:{$day(174)}\r\nSUMMARY:Sommerfest\r\nLOCATION:Festplatz\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
    }

    private static function rss(): string
    {
        $d1 = gmdate('D, d M Y H:i:s O', time() - 86400);
        $d2 = gmdate('D, d M Y H:i:s O', time() - 5 * 86400);
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
<channel><title>Musterkompanie</title><link>https://news.test/</link>
<item><title>Rückblick auf das Frühlingsfest</title><link>https://news.test/rueckblick</link><pubDate>$d1</pubDate>
<description>Ein schöner Tag mit vielen Gästen.</description>
<content:encoded><![CDATA[<p>Ein <strong>schöner</strong> Tag mit vielen Gästen.</p><script>alert(1)</script>]]></content:encoded></item>
<item><title>Neue Termine &amp; Treffpunkte</title><link>https://news.test/termine</link><pubDate>$d2</pubDate>
<description>Alle Termine für das neue Jahr.</description></item>
</channel></rss>
XML;
    }
}
