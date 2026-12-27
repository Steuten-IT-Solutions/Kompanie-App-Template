<?php
/**
 * Vergleicht die Ausgaben von vergleich-seiten.php vor und nach dem Umzug. Erlaubt sind nur andere Adressen der Bilder (sie
 * kommen jetzt von der App) und der Zugang darin; den prüft der zweite Teil. Exit-Code 1 bei jedem anderen Unterschied.
 */

declare(strict_types=1);

$dir = getenv('VERGLEICH');
$read = static fn (string $name): array => json_decode((string) file_get_contents("$dir/$name.json"), true, 512, JSON_THROW_ON_ERROR);
$files = $read('bilder');
// Adressen der Bilder auf das bringen, was sie zeigen: welches Bild, welche Größe.
$normal = static function (string $html) use ($files): string {
    $html = html_entity_decode($html, ENT_QUOTES);
    $html = (string) preg_replace('/&zugang=[^"\s]+/', '', $html);
    $html = (string) preg_replace_callback('#https?://[^"\s]*/([a-f0-9]{32})-(thumb|large|original)\.jpg#', static fn (array $m): string => 'BILD foto/' . ($files[$m[1]] ?? '?') . '/' . $m[2], $html);
    $html = (string) preg_replace('#https?://[^"\s]*[=/](foto/\d+/\w+)(&v=\w+)?#', 'BILD $1', $html);
    return (string) preg_replace('#https?://[^"\s]*[=/](mitgliedsfoto/\d+)#', 'BILD $1', $html);
};
[$before, $after] = [$read('vorher'), $read('nachher')];
$failed = 0;
$ok = static function (bool $right, string $what, string $detail = '') use (&$failed): void {
    echo $right ? '  ok   ' : '  FAIL ', $what, $right || $detail === '' ? '' : " ($detail)", "\n";
    $failed += $right ? 0 : 1;
};

if (($argv[1] ?? '') === 'ausfall') {
    echo "App nicht erreichbar\n";
    $down = $read('ausfall');
    foreach ($down as $title => $html) {
        if (str_contains($title, 'kalender')) {
            // Persönliches wird nie aufgehoben.
            $ok(!str_contains($html, 'Vorstandssitzung'), "$title: keine Termine", $html);
        } elseif (str_ends_with($title, '(Besucher)') && !str_contains($title, 'Album 2') && !str_contains($title, 'Album 4')) {
            $ok($html === $after[$title], "$title: unverändert", substr($html, 0, 200));
        }
    }
    $ok(str_contains($down['[kompanie_kalender] (Mitglied)'], 'nicht erreichbar'), 'Angemeldete lesen, dass der Kalender gerade nicht erreichbar ist');
    $ok(!str_contains($down['Album 2 (Mitglied)'], '<img'), 'Internes Album bleibt solange verborgen');
    exit($failed === 0 ? 0 : 1);
}

echo "Seiten vor und nach dem Umzug\n";
$ok(str_contains($before['[kompanie_termine] (Besucher)'], 'Sommerfest &amp; mehr') && str_contains($before['[kompanie_kalender] (Mitglied)'], 'Vorstandssitzung')
    && str_contains($before['[kompanie_mitglieder] (Besucher)'], 'Mia Musterfrau') && str_contains($before['[kompanie_aemter] (Besucher)'], 'Kapitän')
    && str_contains($before['News (de)'], 'Zeltfest') && str_contains($before['News (en)'], 'Big fair') && !str_contains($before['News (de)'], 'Kennwort')
    && substr_count($before['[kompanie_galerie] (Mitglied)'], '<img') >= 2, 'die Beispieldaten sind auf den Seiten');
$ok(!str_contains($after['[kompanie_mitglieder] (Besucher)'], 'Vera Verborgen') && !str_contains(implode('', array_filter($after, static fn (string $t): bool => str_ends_with($t, '(Besucher)'), ARRAY_FILTER_USE_KEY)), 'Vorstandssitzung'),
    'für Gäste Ausgeblendetes und interne Termine bleiben verborgen');
foreach ($before as $title => $html) {
    $old = explode("\n", str_replace('<', "\n<", $normal($html)));
    $new = explode("\n", str_replace('<', "\n<", $normal($after[$title] ?? '')));
    if ($old === $new) {
        echo "  ok   $title\n";
        continue;
    }
    $failed++;
    echo "  FAIL $title\n";
    foreach (array_slice(array_diff($old, $new), 0, 4) as $line) {
        echo '       vorher:  ', substr($line, 0, 400), "\n";
    }
    foreach (array_slice(array_diff($new, $old), 0, 4) as $line) {
        echo '       nachher: ', substr($line, 0, 400), "\n";
    }
}

echo "Bilder für Angemeldete der Webseite (ohne Anmeldung in der App)\n";
$status = static function (string $url): string {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false]);
    curl_exec($curl);
    return curl_getinfo($curl, CURLINFO_RESPONSE_CODE) . ' ' . curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
};
$urls = static function (string $title) use ($after): array {
    preg_match_all('#(?:href|src|data-ka-original)="([^"]*/foto/[^"]+)"#', html_entity_decode($after[$title]), $m);
    return array_values(array_unique($m[1]));
};
$internal = $urls('Album 2 (Mitglied)');
$ok(count($internal) >= 3 && count(array_filter($internal, static fn (string $u): bool => str_contains($u, 'zugang='))) === count($internal), 'jede Adresse eines internen Bildes trägt einen Zugang');
foreach ($internal as $url) {
    $size = preg_match('#/(\w+)(?:&|\?)#', $url, $m) === 1 ? $m[1] : '?';
    $ok(str_starts_with($got = $status($url), '200 image/'), "$size mit Zugang", $got);
    $ok(!str_starts_with($got = $status((string) preg_replace('/[?&]zugang=[^&]+/', '', $url)), '200'), "$size ohne Zugang gesperrt", $got);
}
$foreign = (string) preg_replace('#/large#', '/original', $internal[0]);
$ok($foreign !== $internal[0] && !str_starts_with($got = $status($foreign), '200'), 'Zugang gilt nur für die eine Datei', $got ?? '');
$old = (string) preg_replace_callback('/zugang=(\d+)\.(\d+)/', static fn (array $m): string => 'zugang=' . $m[1] . '.' . ((int) $m[2] + 86400), $internal[0]);
$ok(!str_starts_with($got = $status($old), '200'), 'Ablauf lässt sich nicht verlängern', $got);
$ok($urls('Album 2 (Besucher)') === [] && $urls('Album 2 (Gast-Konto)') === [], 'Besucher und Gast-Konten bekommen keine Adressen');

echo $failed === 0 ? "\nAlles gleich.\n" : "\n$failed Unterschiede oder Fehler.\n";
exit($failed === 0 ? 0 : 1);
