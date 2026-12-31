<?php
/**
 * Schickt das gemeinsame Paket und seine Update-Liste ans Cockpit (scripts/publish-shared.sh, scripts/control-shared.sh).
 *
 *   php scripts/cockpit-send.php --base=https://…/updates/ --package=kompanie-app-standalone.zip
 *       in Stücken, jedes signiert; ein abgebrochener Upload geht beim nächsten Mal weiter
 *   php scripts/cockpit-send.php --base=https://…/updates/ --list=updates.json
 *       Fehlen dem Cockpit Pakete, gibt es deren SHA-256 (mit Komma getrennt) aus und endet mit Code 3
 *
 * Ohne Passwort: Das Cockpit prüft die Signatur mit dem öffentlichen Schlüssel (KOMPANIE_SIGNING_KEY signiert).
 * Protokoll: README von project-cockpit, „Update keys of the company apps“.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/adapters/standalone/autoload.php';

use KompanieApp\Core\Update\SignedEnvelope;

/** Höchstens so viel nimmt das Cockpit je Stück an. */
const KOMPANIE_PIECE = 3_000_000;

$opt = getopt('', ['base:', 'package:', 'list:']);
$fail = static function (string $msg): never {
    fwrite(STDERR, "Fehler: $msg\n");
    exit(1);
};
$base = (string) ($opt['base'] ?? '');
if (!preg_match('#^(https://|http://127\.0\.0\.1[:/])\S+/updates/$#', $base)) {
    $fail('--base muss mit https:// beginnen und auf /updates/ enden.');
}

/**
 * POST; bei Netzfehlern und Antworten ab 500 mehrere Versuche.
 *
 * @param list<string> $headers
 * @return array{0: int, 1: array<string, mixed>}
 */
$post = static function (string $path, string $body, array $headers) use ($base, $fail): array {
    for ($attempt = 1; ; $attempt++) {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'], CURLOPT_USERAGENT => 'Kompanie-App-Release', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $answer = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        if (is_string($answer) && $status > 0 && $status < 500 && $status !== 429) {
            $data = json_decode($answer, true);
            return [$status, is_array($data) ? $data : []];
        }
        if ($attempt === 4) {
            $fail("Das Cockpit antwortet nicht richtig ($path): " . ($error !== '' ? $error : "HTTP $status"));
        }
        sleep($attempt * 3);
    }
};
// Keine Pfeilfunktion: Mit „never“ lehnt PHP 8.2 sie ab.
$refused = static function (string $what, int $status, array $data) use ($fail): never {
    $fail("$what: Das Cockpit lehnt ab (HTTP $status" . (is_string($data['code'] ?? null) ? ", {$data['code']}" : '') . ').');
};

if (isset($opt['list'])) {
    $list = @file_get_contents((string) $opt['list']);
    if ($list === false) {
        $fail("{$opt['list']} ist nicht lesbar.");
    }
    [$status, $data] = $post('list', $list, ['Content-Type: application/json']);
    if ($status === 409 && ($data['code'] ?? '') === 'packages_missing') {
        echo implode(',', array_filter((array) ($data['missing'] ?? []), static fn (mixed $s): bool => is_string($s) && preg_match('/^[0-9a-f]{64}$/', $s) === 1)), "\n";
        exit(3);
    }
    if ($status === 409 && ($data['code'] ?? '') === 'older') {
        // Ein gleichzeitiger Lauf hat schon eine neuere Liste geschickt; sie enthält diese Änderung (gemeinsamer Branch).
        fwrite(STDERR, "Das Cockpit hat schon eine neuere Liste.\n");
        exit(0);
    }
    if ($status !== 200) {
        $refused('Update-Liste', $status, $data);
    }
    fwrite(STDERR, "Update-Liste ist im Cockpit.\n");
    exit(0);
}

$file = (string) ($opt['package'] ?? '');
$size = (int) @filesize($file);
$in = $size > 0 ? fopen($file, 'rb') : false;
if ($in === false) {
    $fail('Paket nicht lesbar: ' . $file);
}
$key = (string) getenv('KOMPANIE_SIGNING_KEY');
if ($key === '') {
    $fail('KOMPANIE_SIGNING_KEY fehlt.');
}
[$secret] = SignedEnvelope::keyPairFromSecret($key);
$sha = (string) hash_file('sha256', $file);
$offset = 0;
$back = 0;
while (true) {
    fseek($in, $offset);
    $piece = (string) stream_get_contents($in, KOMPANIE_PIECE);
    $signature = base64_encode(sodium_crypto_sign_detached("kompanie-app-upload\n$sha\n$size\n$offset\n" . hash('sha256', $piece), $secret));
    [$status, $data] = $post("packages/$sha", $piece, ['Content-Type: application/octet-stream', "X-Size: $size", "X-Offset: $offset", "X-Signature: $signature"]);
    if ($status === 201) {
        fwrite(STDERR, basename($file) . " ist im Cockpit ($size Bytes).\n");
        exit(0);
    }
    $next = $data['offset'] ?? null;
    $jump = $status === 409 && ($data['code'] ?? '') === 'offset';
    if (($status !== 200 && !$jump) || !is_int($next) || $next < 0 || $next >= $size || ($jump && ++$back > 5)) {
        $refused(basename($file), $status, $data);
    }
    $offset = $next;
}
