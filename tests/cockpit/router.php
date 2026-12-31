<?php
/**
 * Attrappe des Cockpits für tests/update und tests/release: Update-Schlüssel, Pakete und Liste wie im README von
 * project-cockpit („Update keys of the company apps“), mit Dateien statt Datenbank.
 *   KOMPANIE_COCKPIT=ordner KOMPANIE_COCKPIT_KEY=<öffentlicher Schlüssel, base64> php -S 127.0.0.1:… tests/cockpit/router.php
 * Ordner: keys.json {Schlüssel: {kompanie, name, allowed: [Versionen] oder null = alle, blocked?}}, list.json, <SHA-256>.zip.
 */

declare(strict_types=1);

$dir = (string) getenv('KOMPANIE_COCKPIT');
$public = (string) base64_decode((string) getenv('KOMPANIE_COCKPIT_KEY'));
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$read = static fn (string $f): mixed => is_file("$dir/$f") ? json_decode((string) file_get_contents("$dir/$f"), true) : null;
$answer = static function (int $status, array $data): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};
$open = static function (?array $env) use ($public): ?array {
    $payload = base64_decode((string) ($env['payload'] ?? ''));
    $sig = base64_decode((string) ($env['signature'] ?? ''));
    return strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($sig, $payload, $public) ? json_decode($payload, true) : null;
};
$list = $read('list.json');
$payload = $open($list);
file_put_contents("$dir/log", $_SERVER['REQUEST_METHOD'] . " $path $body\n", FILE_APPEND);

if ($path === '/updates/check' || str_starts_with($path, '/updates/packages/') && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $key = ((array) $read('keys.json'))[$_SERVER['HTTP_X_UPDATE_KEY'] ?? ''] ?? null;
    if ($key === null || ($key['blocked'] ?? false)) {
        $answer(403, ['code' => $key === null ? 'unknown_key' : 'blocked']);
    }
    $known = (array) $read('installations.json');
    $versions = array_values(array_diff(array_column($payload['versions'] ?? [], 'version'), $payload['withdrawn'] ?? []));
    $allowed = $key['allowed'] === null ? $versions : array_values(array_intersect($versions, $key['allowed']));
    if ($path === '/updates/check') {
        $r = json_decode($body, true);
        if (!preg_match('/^[0-9a-f]{32}$/', (string) ($r['installation'] ?? '')) || !is_bool($r['test'] ?? null)) {
            $answer(400, ['code' => 'invalid']);
        }
        $slot = $r['test'] ? 'test' : 'echt';
        if (($known[$slot] ?? $r['installation']) !== $r['installation']) {
            $answer(403, ['code' => 'installation_limit']);
        }
        file_put_contents("$dir/installations.json", json_encode([$slot => $r['installation']] + $known));
        $answer(200, ['ok' => true, 'kompanie' => $key['kompanie'], 'name' => $key['name'], 'state' => 'active', 'offer' => 'app', 'maintenance' => ['until' => '2099-12-31', 'renewal' => null], 'allowed' => $allowed, 'list' => $list]);
    }
    [, , , $version, $file] = explode('/', $path);
    if (!in_array($_SERVER['HTTP_X_INSTALLATION'] ?? '', $known, true)) {
        $answer(403, ['code' => 'unknown_installation']);
    }
    if (!in_array($version, $allowed, true)) {
        $answer(403, ['code' => 'version_not_included']);
    }
    foreach ($payload['versions'] as $v) {
        foreach ($v['files'] as $f) {
            if ($v['version'] === $version && basename($f['url']) === $file) {
                readfile("$dir/{$f['sha256']}.zip");
                exit;
            }
        }
    }
    $answer(404, ['code' => 'not_found']);
}
if (preg_match('#^/updates/packages/([0-9a-f]{64})$#', $path, $m)) {
    [$size, $offset] = [(int) $_SERVER['HTTP_X_SIZE'], (int) $_SERVER['HTTP_X_OFFSET']];
    if (strlen($body) > 3_000_000 || !sodium_crypto_sign_verify_detached((string) base64_decode($_SERVER['HTTP_X_SIGNATURE']), "kompanie-app-upload\n$m[1]\n$size\n$offset\n" . hash('sha256', $body), $public)) {
        $answer(401, ['code' => 'bad_signature']);
    }
    if (is_file("$dir/$m[1].zip")) {
        $answer(201, ['complete' => true]);
    }
    $part = "$dir/$m[1].part";
    clearstatcache();
    if ((is_file($part) ? filesize($part) : 0) !== $offset) {
        $answer(409, ['code' => 'offset', 'offset' => is_file($part) ? filesize($part) : 0]);
    }
    file_put_contents($part, $body, FILE_APPEND);
    clearstatcache();
    if (filesize($part) < $size) {
        $answer(200, ['complete' => false, 'offset' => filesize($part)]);
    }
    rename($part, "$dir/$m[1].zip");
    $answer(hash_file('sha256', "$dir/$m[1].zip") === $m[1] ? 201 : 422, ['complete' => true]);
}
if ($path === '/updates/list') {
    $new = $open(json_decode($body, true));
    if ($new === null) {
        $answer(401, ['code' => 'bad_signature']);
    }
    if ($payload !== null && $new['serial'] < $payload['serial']) {
        $answer(409, ['code' => 'older']);
    }
    $missing = [];
    foreach ($new['versions'] as $v) {
        foreach (in_array($v['version'], $new['withdrawn'], true) ? [] : $v['files'] as $f) {
            is_file("$dir/{$f['sha256']}.zip") || $missing[] = $f['sha256'];
        }
    }
    if ($missing !== []) {
        $answer(409, ['code' => 'packages_missing', 'missing' => $missing]);
    }
    file_put_contents("$dir/list.json", $body);
    $answer(200, ['serial' => $new['serial']]);
}
$answer(404, ['code' => 'not_found']);
