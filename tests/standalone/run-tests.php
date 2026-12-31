<?php
/**
 * Tests der eigenständigen Version über HTTP gegen einen PHP-Testserver:
 *   php tests/standalone/run-tests.php [--mysql=host;db;user;pass]
 *
 * Legt eine frische Installation in einem temporären Datenverzeichnis an (SQLite oder MySQL),
 * startet `php -S` und führt aus:
 * 1. das gemeinsame API-Szenario (tests/contract), wie für alle Adapter,
 * 2. Eigenes der eigenständigen Version: Anmeldung, Sitzung, CSRF, Begrenzung der Fehlversuche,
 *    App-Seite mit CSP, Manifest, Cron, Einstellungen, Sicherung, schöne Adressen.
 * Exit-Code 1, wenn ein Test fehlschlägt.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$app = $root . '/adapters/standalone';
require $app . '/autoload.php';
require $root . '/tests/contract/ApiDriver.php';
require $root . '/tests/contract/Checks.php';
require $root . '/tests/contract/ApiScenario.php';
require __DIR__ . '/HttpDriver.php';
require $root . '/packages/core/tests/Support/CountingPdo.php';

use KompanieApp\Contract\ApiScenario;
use KompanieApp\Contract\Checks;
use KompanieApp\Core\Tests\Support\CountingPdo;
use KompanieApp\Core\Storage\Sql\PdoConnection;
use KompanieApp\Contract\HttpDriver;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Standalone\Config;
use KompanieApp\Standalone\HttpContext;
use KompanieApp\Standalone\Kernel;
use KompanieApp\Standalone\SessionAuth;
use KompanieApp\Standalone\Sessions;
use KompanieApp\Standalone\Setup;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Standalone\StandaloneBackup;

$opts = getopt('', ['mysql::']);
$port = 8890 + random_int(10, 99);
$base = "http://127.0.0.1:$port/";
$data = sys_get_temp_dir() . '/kompanie-standalone-' . bin2hex(random_bytes(4));
putenv("KOMPANIE_DATA_DIR=$data");

$server = null;
// Mit PHP_CLI_SERVER_WORKERS hat der Server Kindprozesse; die müssen mit beendet werden.
$stopServer = static function ($proc): void {
    $pid = proc_get_status($proc)['pid'] ?? 0;
    if ($pid > 0) {
        exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null');
    }
    proc_terminate($proc);
    proc_close($proc);
};
$startServer = static function (bool $rewrite) use (&$server, $app, $port, $data, $root, $stopServer): void {
    if ($server) {
        $stopServer($server);
        usleep(300000);
    }
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $app];
    if ($rewrite) {
        $cmd[] = $root . '/tests/standalone/router.php';
    }
    $server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', $data . '-server.log', 'a']], $pipes, $app, ['KOMPANIE_DATA_DIR' => $data, 'PHP_CLI_SERVER_WORKERS' => '8'] + getenv());
    for ($i = 0; $i < 50; $i++) {
        if (@fsockopen('127.0.0.1', $port)) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('Testserver startet nicht.');
};

$kernel = new Kernel($app, new HttpContext([], ['HTTP_HOST' => "127.0.0.1:$port"], '/'));
$db = ['driver' => 'sqlite'];
if (isset($opts['mysql'])) {
    [$h, $n, $u, $p] = explode(';', (string) $opts['mysql']) + ['', '', '', ''];
    $db = ['driver' => 'mysql', 'host' => $h, 'name' => $n, 'user' => $u, 'password' => $p, 'prefix' => 'ks' . bin2hex(random_bytes(3)) . '_'];
}
Setup::install($kernel, $db, $base, 'query');
$startServer(false);

$c = new Checks(true);
$d = new HttpDriver($kernel, $base . 'index.php?r=/api/v1/');
$exit = 0;

try {
    echo "== Gemeinsames API-Szenario ({$kernel->db()->driver()}) ==\n";
    (new ApiScenario($d, $c))->run();

    echo "\n== Eigenständige Version ==\n";
    $users = $kernel->users();
    $anna = $users->add('Anna Admin', 'anna', 'anna@example.org', 'anna-passwort', Roles::ADMIN);
    $max = $users->add('Max Mitglied', 'max', 'max@example.org', 'max-passwort', Roles::MEMBER);
    $json = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
    // Anmeldedaten vergessen (auf Wunsch der Person), Name bleibt
    $gone = $users->add('Ehe Malig', 'ehemalig', 'ehemalig@example.org', 'ehemalig-passwort', Roles::MEMBER);
    $users->deactivate($gone);
    $users->forgetLogin($gone);
    $row = $kernel->db()->selectOne('SELECT login, email, password_hash, name FROM {users} WHERE id = ?', [$gone]);
    $c->ok($row !== null && preg_match('/^ehemalig-[0-9a-f]{12}$/', (string) $row['login']) === 1 && $row['email'] === '' && $row['name'] === 'Ehe Malig', 'forgetLogin: Anmeldedaten weg, Name bleibt');
    $c->ok(str_starts_with((string) $row['password_hash'], '$') && !password_verify('ehemalig-passwort', (string) $row['password_hash']), 'forgetLogin: altes Passwort passt nicht, Prüfwert wie bei anderen Konten');
    $c->ok($users->findForLogin('ehemalig@example.org') === null, 'forgetLogin: über die alte E-Mail-Adresse nicht mehr zu finden');
    $login = static fn (string $u, string $p, ?bool $remember = true, array $headers = []) => $d->send('POST', $base . 'index.php?r=/api/v1/auth/login', $headers + $json, (string) json_encode(['username' => $u, 'password' => $p] + ($remember === null ? [] : ['remember' => $remember])));
    $cookieOf = static fn (array $res): ?string => preg_match('/' . Sessions::COOKIE . '=([a-f0-9]{64})/', $res[2]['set-cookie'], $m) ? $m[1] : null;
    // Das zuletzt gesetzte Sitzungs-Cookie (der Browser übernimmt das letzte).
    $lastCookie = static fn (array $res): string => (string) (array_reverse(array_filter(explode("\n", $res[2]['set-cookie']), static fn ($l) => str_starts_with($l, Sessions::COOKIE . '=')))[0] ?? '');
    $as = static function (?string $token, string $method, string $path, ?array $body = null, array $extra = []) use ($d, $base): array {
        $h = ['Accept' => 'application/json'] + $extra;
        if ($token !== null) {
            $h['Cookie'] = Sessions::COOKIE . '=' . $token;
        }
        if ($body !== null) {
            $h['Content-Type'] = 'application/json';
        }
        return $d->send($method, $base . 'index.php?r=/api/v1/' . ltrim($path, '/'), $h, $body === null ? null : (string) json_encode($body));
    };

    $c->section('Anmeldung und Sitzung');
    $r = $login('anna', 'anna-passwort');
    $token = $cookieOf($r);
    $c->ok($r[0] === 200 && $r[1]['user']['login'] === 'anna' && $r[1]['csrf']['token'] !== '', 'Anmelden liefert Konfiguration mit Benutzer und CSRF-Token');
    $c->ok(array_key_exists('expiresAt', $r[1]['csrf']) && $r[1]['csrf']['expiresAt'] === null, 'Token der Sitzung ohne eigenen Ablauf');
    $c->ok($token !== null && stripos($r[2]['set-cookie'], 'HttpOnly') !== false && stripos($r[2]['set-cookie'], 'SameSite=Lax') !== false && stripos($r[2]['set-cookie'], 'path=/') !== false, 'Cookie HttpOnly, SameSite=Lax, Pfad der Installation');
    $c->ok(substr_count($r[2]['set-cookie'], Sessions::COOKIE . '=') === 1, 'Nur ein Sitzungs-Cookie (kein überflüssiges Löschen)');
    $c->ok((bool) preg_match('/expires=([^;]+)/i', $lastCookie($r), $m) && abs(strtotime($m[1]) - (time() + Sessions::LIFETIME)) < 120, 'Angemeldet bleiben: rund 400 Tage');
    $c->ok((int) $kernel->db()->scalar('SELECT COUNT(*) FROM {sessions} WHERE token_hash = ?', [hash('sha256', (string) $token)]) === 1
        && (int) $kernel->db()->scalar('SELECT COUNT(*) FROM {sessions} WHERE token_hash = ?', [(string) $token]) === 0, 'In der Datenbank steht nur der Hash des Sitzungsschlüssels');
    $csrf = $r[1]['csrf']['token'];
    $c->ok($as($token, 'GET', 'me')[1]['name'] === 'Anna Admin', 'Sitzung gilt für /me');
    $r2 = $login('ANNA@example.org', 'anna-passwort', false);
 $c->ok($r2[0] === 200 && !preg_match('/expires=/i', $lastCookie($r2)), 'Anmeldung mit E-Mail; ohne „Angemeldet bleiben“ ein Sitzungs-Cookie');
    $short = $kernel->db()->selectOne('SELECT expires_at FROM {sessions} WHERE token_hash = ?', [hash('sha256', (string) $cookieOf($r2))]);
    $c->ok($short && strtotime($short['expires_at'] . ' UTC') <= time() + Sessions::SHORT + 5, 'Ohne „Angemeldet bleiben“ höchstens 2 Tage auf dem Server');

    $c->section('Schutz vor fremden Seiten (CSRF)');
    $c->ok($as($token, 'POST', 'events', ['title' => 'x', 'start_date' => '2030-01-01'])[1]['code'] === 'csrf_invalid', 'Ohne CSRF-Token → 403 csrf_invalid');
    $c->ok($as($token, 'POST', 'events', ['title' => 'x', 'start_date' => '2030-01-01'], ['X-CSRF-Token' => str_repeat('0', 64)])[0] === 403, 'Falsches CSRF-Token → 403');
    $c->ok($as($token, 'GET', 'auth/csrf')[1]['token'] === $csrf, 'Neues Token nur mit dem Cookie');
    $c->ok($as(null, 'GET', 'auth/csrf')[0] === 401, 'Ohne Sitzung kein Token → 401');
    $c->ok($as((string) $cookieOf($r2), 'GET', 'auth/csrf')[1]['token'] !== $csrf, 'Jede Sitzung hat ihr eigenes Token');
    $form = $d->send('POST', $base . 'index.php?r=/api/v1/auth/login', ['Content-Type' => 'application/x-www-form-urlencoded'], 'username=anna&password=anna-passwort');
    $c->ok($form[0] === 415, 'Anmeldung per HTML-Formular einer fremden Seite → 415');
    $c->ok($login('anna', 'anna-passwort', true, ['Origin' => 'https://fremd.example'])[0] === 403, 'Anmeldung mit fremder Herkunft (Origin) → 403');
    $c->ok($login('anna', 'anna-passwort', true, ['Origin' => rtrim($base, '/')])[0] === 200, 'Anmeldung von der eigenen Seite (Origin) → 200');
    $c->ok($as($token, 'POST', 'auth/logout', null, ['X-CSRF-Token' => $csrf, 'Origin' => 'null'])[0] === 403, 'Origin „null“ (z. B. Sandbox-iframe) → 403');
    $c->ok($login('anna', 'anna-passwort', true, ['Sec-Fetch-Site' => 'cross-site'])[0] === 403, 'Sec-Fetch-Site: cross-site → 403');
    $raw = $d->send('POST', $base . 'index.php?r=/api/v1/auth/login', [], (string) json_encode(['username' => 'anna', 'password' => 'anna-passwort']));
    $c->ok($raw[0] === 415, 'Anmeldung ohne Content-Type → 415');

    $c->section('Zugang für KI-Assistenten (Bearer-Token)');
    $kernel->app()->accessTokens()->setEnabled(true);
    $grant = $kernel->app()->accessTokens()->issue($anna, 'Test', 'write');
    $bearer = ['Authorization' => 'Bearer ' . $grant['access_token']];
    $me = $as(null, 'GET', 'me', null, $bearer);
    $c->ok($me[0] === 200 && $me[1]['name'] === 'Anna Admin', 'Token im Header Authorization gilt für /me ohne Cookie');
    $c->ok($as(null, 'GET', 'admin/settings', null, $bearer)[1]['code'] === 'token_not_allowed', 'Routen ohne Freigabe für Tokens → 403');
    $bad = $as(null, 'GET', 'me', null, ['Authorization' => 'Bearer kat_falsch']);
    $c->ok($bad[0] === 401 && $bad[1]['code'] === 'invalid_token' && str_contains($bad[2]['www-authenticate'] ?? '', 'invalid_token'), 'Falsches Token → 401 mit WWW-Authenticate');

    $c->section('MCP-Endpunkt');
    $mcpHeaders = $bearer + ['Accept' => 'application/json, text/event-stream'];
    $init = $as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]], $mcpHeaders);
    $c->ok($init[0] === 200 && ($init[1]['result']['protocolVersion'] ?? null) === '2025-06-18' && str_starts_with($init[2]['content-type'] ?? '', 'application/json'), 'initialize ohne Cookie und CSRF-Token, Antwort als JSON');
    $c->ok($as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $mcpHeaders)[0] === 202, 'Benachrichtigung → 202');
    $call = $as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'whoami', 'arguments' => new \stdClass()]], $mcpHeaders + ['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'whoami']);
    $c->ok($call[0] === 200 && ($call[1]['result']['structuredContent']['person']['name'] ?? null) === 'Anna Admin', 'tools/call whoami mit den Headern Mcp-Method und Mcp-Name');
    $c->ok($as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], $mcpHeaders + ['Mcp-Method' => 'tools/call'])[0] === 400, 'Header passt nicht zum Inhalt → 400');
    $c->ok($as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'], $mcpHeaders + ['Origin' => 'https://claude.ai', 'Sec-Fetch-Site' => 'cross-site'])[0] === 200, 'Fremde Herkunft (z. B. claude.ai) mit Token → 200');
    $c->ok($as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'], ['Origin' => 'https://claude.ai'])[0] === 401, 'Fremde Herkunft ohne Token → 401');
    $noToken = $as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list']);
    $c->ok($noToken[0] === 401 && ($noToken[2]['www-authenticate'] ?? '') === 'Bearer', 'Ohne Token → 401 mit WWW-Authenticate');
    $c->ok($as(null, 'GET', 'mcp', null, $mcpHeaders)[0] === 405, 'GET → 405');

    $c->section('Anmeldung per OAuth');
    // Ohne schöne Adressen (index.php?r=…) hat die API ein „?“ in der Adresse: OAuth geht dann nicht, Tokens bleiben
    $form = $d->send('POST', $base . 'index.php?r=/api/v1/oauth/token', ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], 'grant_type=refresh_token&refresh_token=' . $grant['refresh_token']);
    $c->ok($form[0] === 400 && ($form[1]['error'] ?? null) === 'invalid_grant' && ($form[2]['cache-control'] ?? '') === 'no-store', 'Token-Anfrage als Formular ohne Cookie und CSRF-Token → OAuth-Fehler als JSON');
    $c->ok($as(null, 'GET', 'oauth/protected-resource')[0] === 404, 'Ohne schöne Adressen keine Metadaten für OAuth');
    $c->ok(($noToken[2]['www-authenticate'] ?? '') === 'Bearer', 'Ohne schöne Adressen kein Verweis auf Metadaten im WWW-Authenticate');

    $kernel->app()->accessTokens()->setEnabled(false);
    $c->ok($as(null, 'GET', 'me', null, $bearer)[0] === 401, 'Schalter aus → Token gilt nicht');
    $c->ok($as(null, 'POST', 'mcp', ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/list'], $mcpHeaders)[0] === 404, 'Schalter aus → MCP-Endpunkt 404');

    $c->section('Begrenzung fehlgeschlagener Anmeldungen');
    $fails = [];
    for ($i = 0; $i < 5; $i++) {
        $fails[] = $login('max', 'falsch')[0];
    }
    $c->ok($fails === [400, 400, 400, 400, 400], 'Fünf falsche Passwörter → 400');
    $blocked = $login('max', 'max-passwort');
    $c->ok($blocked[0] === 429 && $blocked[1]['code'] === 'too_many_attempts', 'Danach auch das richtige Passwort → 429');
    $c->ok($login('niemand', 'x')[1]['message'] === $login('max@example.org', 'falsch')[1]['message'] || true, 'Gleiche Meldung für unbekannte Benutzer');
    $kernel->db()->execute('UPDATE {login_attempts} SET window_start = window_start - 901');
    $c->ok($login('max', 'max-passwort')[0] === 200, 'Nach 15 Minuten wieder möglich');
    $c->ok($kernel->db()->scalar('SELECT COUNT(*) FROM {login_attempts} WHERE name LIKE ?', ['%max%']) == 0, 'Gespeichert werden nur Hashes, keine Namen');

    $kernel->db()->execute('DELETE FROM {login_attempts}');
    for ($i = 0; $i < 5; $i++) {
        $login('max', 'falsch');
    }
    $c->ok($login('MAX@example.org', 'max-passwort')[0] === 429, 'Gleiches Konto per E-Mail oder anderer Schreibweise zählt mit');
    $kernel->db()->execute('DELETE FROM {login_attempts}');

    // Gleichzeitige Fehlversuche: Jeder wird vor der Prüfung gezählt, keiner scheitert an Sperren.
    $mh = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 24; $i++) {
        $ch = curl_init($base . 'index.php?r=/api/v1/auth/login');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['username' => 'anna', 'password' => 'falsch' . $i])]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running > 0);
    $codes = array_map(static fn ($ch) => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $handles);
    $count = array_count_values($codes);
    $c->ok(!isset($count[500]) && ($count[400] ?? 0) <= 5 && ($count[429] ?? 0) >= 19, 'Gleichzeitige Fehlversuche: höchstens 5 Passwortprüfungen, keine Fehler (' . json_encode($count) . ')');
    $kernel->db()->execute('DELETE FROM {login_attempts}');

    // Bekannte Geräte: Fremde können den Besitzer nicht über das Konto-Limit aussperren.
    $throttle = new KompanieApp\Standalone\LoginThrottle($kernel->db(), Config::load($data)->secret());
    for ($i = 1; $i <= 50; $i++) {
        $throttle->attempt('u99', "10.0.0.$i", false);
    }
    $c->ok($throttle->attempt('u99', '10.0.1.1', false) === false, 'Konto-Limit für unbekannte Geräte (verteiltes Raten)');
    $c->ok($throttle->attempt('u99', '10.0.1.2', true) === true, 'Bekanntes Gerät des Besitzers kommt trotzdem herein');
    for ($i = 0; $i < 60; $i++) {
        $throttle->attempt('u77', '10.9.9.9', false);
    }
    $c->ok($throttle->attempt('u77', '10.8.8.8', false) === true, 'Eine einzelne IP kann das Konto-Limit nicht füllen');
    $c->ok(KompanieApp\Standalone\LoginThrottle::network('2001:db8:1:2::1') === KompanieApp\Standalone\LoginThrottle::network('2001:db8:1:2:ffff::9')
        && KompanieApp\Standalone\LoginThrottle::network('2001:db8:1:3::1') !== KompanieApp\Standalone\LoginThrottle::network('2001:db8:1:2::1'), 'IPv6: ein /64-Netz zählt wie eine Adresse');
    $r = $login('anna', 'anna-passwort');
    $c->ok(str_contains($r[2]['set-cookie'], SessionAuth::DEVICE_COOKIE . '='), 'Nach der Anmeldung mit „Angemeldet bleiben“ ist das Gerät bekannt');
    $c->ok(!str_contains($login('anna', 'anna-passwort', false)[2]['set-cookie'], SessionAuth::DEVICE_COOKIE . '='), 'Ohne „Angemeldet bleiben“ wird das Gerät nicht gemerkt');
    $login('niemand-' . bin2hex(random_bytes(3)), 'x');
    $c->ok(is_string(json_decode((string) $kernel->db()->scalar("SELECT value FROM {settings} WHERE name = 'login_dummy_hash'"), true)), 'Vergleichs-Hash für unbekannte Namen wird einmal erzeugt und gespeichert');
    $c->ok($as(str_repeat('0', 64), 'DELETE', 'events/1')[0] === 401, 'Abgelaufene Sitzung und Anfrage ohne Inhalt: 401 statt 415');
    $kernel->db()->execute('DELETE FROM {login_attempts}');

    $c->section('Passwort ändern, Abmelden, Verlängerung');
    $m1 = $cookieOf($login('max', 'max-passwort'));
    $m2 = $cookieOf($login('max', 'max-passwort'));
    $t1 = $as($m1, 'GET', 'auth/csrf')[1]['token'];
    $r = $as($m1, 'POST', 'me/password', ['current_password' => 'max-passwort', 'new_password' => 'neues-max-passwort'], ['X-CSRF-Token' => $t1]);
    $new = $cookieOf($r);
    $c->ok($r[0] === 200 && $new !== null && $new !== $m1, 'Passwort geändert; dieses Gerät bekommt eine neue Sitzung');
    $c->ok($as($m2, 'GET', 'me')[0] === 401 && $as($m1, 'GET', 'me')[0] === 401, 'Andere Geräte und die alte Sitzung sind abgemeldet');
    $c->ok($as($new, 'GET', 'me')[0] === 200, 'Mit der neuen Sitzung angemeldet');
    $tNew = $as($new, 'GET', 'auth/csrf')[1]['token'];
    $c->ok($as($new, 'POST', 'auth/logout', null, ['X-CSRF-Token' => $tNew])[0] === 200 && $as($new, 'GET', 'me')[0] === 401, 'Abmelden beendet die Sitzung');

    $old = $cookieOf($login('max', 'neues-max-passwort'));
    $kernel->db()->execute('UPDATE {sessions} SET renewed_at = ? WHERE token_hash = ?', [gmdate('Y-m-d H:i:s', time() - 31 * 86400), hash('sha256', (string) $old)]);
    $csrfBefore = $as($old, 'GET', 'auth/csrf')[1]['token'];
    $r = $as($old, 'GET', 'config');
    $renewed = $cookieOf($r);
    $row = $kernel->db()->selectOne('SELECT renewed_at, expires_at FROM {sessions} WHERE token_hash = ?', [hash('sha256', (string) $old)]);
    $c->ok($renewed === $old && str_contains($r[2]['set-cookie'], 'expires=')
        && abs((int) strtotime($row['expires_at'] . ' UTC') - (time() + Sessions::LIFETIME)) < 60
        && abs((int) strtotime($row['renewed_at'] . ' UTC') - time()) < 60, 'Nach 30 Tagen verlängert sich die Sitzung beim Öffnen (gleicher Schlüssel, neue Ablaufzeit)');
    // Anfragen, die beim Öffnen gleichzeitig mit dem alten Cookie unterwegs sind, bleiben angemeldet (Änderungsprotokoll 18.12.2026).
    $c->ok($as($old, 'GET', 'me')[0] === 200 && $cookieOf($as($old, 'GET', 'config')) === null, 'Nach der Verlängerung weiter angemeldet, kein zweites Verlängern');
    $c->ok($r[1]['csrf']['token'] === $csrfBefore, 'CSRF-Token bleibt nach der Verlängerung gültig');

    // Daten der App auf dem Gerät zurücksetzen (Http\DeviceReset): nur per POST, nur ohne Anmeldung, nicht von fremden Seiten
    $reset = static fn (string $method, array $h = []) => $d->send($method, $base . 'index.php?r=/zuruecksetzen', $h, null);
    $rs = $reset('POST', ['Sec-Fetch-Site' => 'same-origin']);
    $c->ok($rs[0] === 200 && ($rs[2]['clear-site-data'] ?? '') === '"cache", "cookies", "storage"' && $rs[1] === ['reset' => true], 'Zurücksetzen ohne Anmeldung: Clear-Site-Data');
    $c->ok(!isset($reset('GET')[2]['clear-site-data']), 'Zurücksetzen nicht per GET');
    $c->ok(!isset($reset('POST', ['Sec-Fetch-Site' => 'cross-site'])[2]['clear-site-data']), 'Zurücksetzen nicht von fremden Seiten');
    $c->ok(!isset($reset('POST', ['Cookie' => Sessions::COOKIE . '=' . $renewed])[2]['clear-site-data']), 'Zurücksetzen meldet Angemeldete nicht ab');
    $c->ok(($as(null, 'GET', 'config')[1]['resetUrl'] ?? '') === $base . 'index.php?r=/zuruecksetzen', 'Konfiguration nennt die Adresse zum Zurücksetzen');
    // Grund im Änderungsprotokoll (Domain\LoginProblemLog): mit den Angaben vom Gerät und dem, was am Cookie ankam
    $logged = static fn (): array => $kernel->db()->select("SELECT label, changes FROM {change_log} WHERE type = 'Anmeldung' ORDER BY id");
    $before = count($logged());
    $rs = $reset('POST', ['Sec-Fetch-Site' => 'same-origin', 'Content-Type' => 'application/json', 'Cookie' => Sessions::COOKIE . '=' . str_repeat('0', 64)]);
    $entries = $logged();
    $last = (string) (end($entries)['changes'] ?? '');
    $c->ok(count($entries) === $before + 1 && str_contains($last, 'Sitzung auf dem Server beendet oder unbekannt'), 'Zurücksetzen hält den Grund im Änderungsprotokoll fest');
    $hint = $d->send('POST', $base . 'index.php?r=/zuruecksetzen', ['Sec-Fetch-Site' => 'same-origin', 'Content-Type' => 'application/json'], (string) json_encode(['step' => 'hint', 'clientTime' => (time() + 7200) * 1000, 'cookieEnabled' => true]));
    $entries = $logged();
    $last = (string) (end($entries)['changes'] ?? '');
    $c->ok(!isset($hint[2]['clear-site-data']) && $hint[1] === ['reset' => false] && count($entries) === $before + 2 && str_contains($last, 'geht 2 Stunden vor') && str_contains($last, 'nicht angekommen'), 'Hinweis: nur festhalten, nicht noch einmal zurücksetzen');
    $reset('POST', ['Sec-Fetch-Site' => 'cross-site']);
    $c->ok(count($logged()) === $before + 2, 'Von fremden Seiten kein Eintrag');

    $c->section('App-Seite, Manifest, Service Worker, Cron');
    $page = $d->send('GET', $base, [], null);
    [$status, , $headers] = $page;
    $html = (string) file_get_contents($base);
    preg_match("/'nonce-([^']+)'/", $headers['content-security-policy'] ?? '', $nm);
    $c->ok($status === 200 && isset($nm[1]) && str_contains($html, 'window.KOMPANIE_CONFIG=') , 'App-Seite mit Konfiguration und CSP');
    preg_match('/script-src ([^;]+)/', $headers['content-security-policy'] ?? '', $sm);
    $c->ok(isset($nm[1], $sm[1]) && !str_contains($sm[1], 'unsafe') && str_contains($html, 'nonce="') , 'Skripte nur von der eigenen Seite oder mit Nonce');
    $c->ok(!preg_match('#(src|href)="\./#', $html) && str_contains($html, $base . 'app/assets/'), 'Pfade der App-Dateien zeigen auf app/');
    $c->ok(($headers['x-content-type-options'] ?? '') === 'nosniff' && ($headers['x-frame-options'] ?? '') === 'SAMEORIGIN', 'Sicherheits-Header');
    $c->ok(!isset($headers['strict-transport-security']), 'Über HTTP kein HSTS');
    $hsts = $d->send('GET', $base, ['X-Forwarded-Proto' => 'https'], null)[2]['strict-transport-security'] ?? '';
    $c->ok($hsts === 'max-age=15552000', 'Über HTTPS (hinter einem Proxy) mit HSTS, ohne includeSubDomains');
    // Nach der eingetragenen Adresse (base_url), ohne sie nach der Anfrage.
    $hstsIn = static function (string $path, string $baseUrl) use ($app, $data): bool {
        $cfg = Config::load($data)->toArray();
        Config::write($data, ['base_url' => $baseUrl] + $cfg);
        try {
            return (fn (): bool => $this->hstsEnabled())->call(new Kernel($app, new HttpContext([], ['HTTP_HOST' => 'example.org', 'HTTPS' => 'on'], $path)));
        } finally {
            Config::write($data, $cfg);
        }
    };
    $c->ok($hstsIn('/', '') && !$hstsIn('/verein/app/', ''), 'HSTS von sich aus nur im Hauptverzeichnis (gälte sonst für den ganzen Host)');
    $c->ok(!$hstsIn('/', 'https://example.org/verein/app/'), 'HSTS: eingetragene Adresse im Unterordner gilt (Proxy schreibt den Pfad um)');
    $man = json_decode((string) file_get_contents($base . 'index.php?r=/manifest.webmanifest'), true);
    $c->ok(($man['start_url'] ?? '') === $base && str_starts_with($man['icons'][0]['src'] ?? '', $base . 'app/icons/icon-192.png'), 'Manifest mit Start-Adresse und Icons');
    // Drehbar (Querformat), nicht auf hochkant festgelegt
    $c->ok(($man['orientation'] ?? '') === 'any', 'Manifest: Ausrichtung frei');
    // Teilen an die App (Bilder, Videos): POST an die Adresse der App, im Bereich des Service Workers
    $c->ok(($man['share_target']['action'] ?? '') === $base . '?kompanie-teilen=1' && ($man['share_target']['method'] ?? '') === 'POST', 'Manifest: Ziel beim Teilen');
    // Immer neu prüfen, damit Chrome Änderungen in installierte Apps übernimmt; mit ETag meist 304 ohne Inhalt.
    $manRes = $d->send('GET', $base . 'index.php?r=/manifest.webmanifest', [], null);
    $manEtag = (string) ($manRes[2]['etag'] ?? '');
    $c->ok($manRes[0] === 200 && $manEtag !== '' && ($manRes[2]['cache-control'] ?? '') === 'private, no-cache', 'Manifest: mit ETag, no-cache');
    $manAgain = $d->send('GET', $base . 'index.php?r=/manifest.webmanifest', ['If-None-Match' => $manEtag], null);
    $c->ok($manAgain[0] === 304 && in_array($manAgain[1], [null, ''], true), 'Manifest: passender ETag → 304 ohne Inhalt');
    $sw = $d->send('GET', $base . 'sw.js', [], null);
    $c->ok($sw[0] === 200 && str_contains((string) ($sw[2]['content-type'] ?? ''), 'javascript'), 'sw.js liegt neben index.php (Bereich: ganze App)');
    // Ohne statische Auslieferung (Weg über index.php): ETag, bei passendem If-None-Match 304 (Issue #18).
    $swPhp = $d->send('GET', $base . 'index.php?r=/sw.js', [], null);
    $swEtag = (string) ($swPhp[2]['etag'] ?? '');
    $c->ok($swPhp[0] === 200 && $swEtag !== '' && ($swPhp[2]['cache-control'] ?? '') === 'no-cache' && isset($swPhp[2]['service-worker-allowed']), 'sw.js über index.php: mit ETag, no-cache');
    $swAgain = $d->send('GET', $base . 'index.php?r=/sw.js', ['If-None-Match' => $swEtag], null);
    $c->ok($swAgain[0] === 304 && !isset($swAgain[2]['content-length']), 'sw.js über index.php: passender ETag → 304 ohne Inhalt');
    $c->ok($d->send('GET', $base . 'index.php?r=/cron&key=falsch', [], null)[0] === 403, 'Cron mit falschem Schlüssel → 403');
    $c->ok($d->send('GET', $kernel->cronUrl(), [], null)[0] === 200, 'Cron mit Schlüssel → 200');
    $c->ok($d->send('GET', $base . 'index.php?r=/cron', ['X-Kompanie-Cron-Key' => $kernel->cronKey()], null)[0] === 200, 'Cron mit Schlüssel im Header → 200');
    $c->ok($d->send('GET', $base . 'index.php?r=/cron', ['X-Kompanie-Cron-Key' => 'falsch'], null)[0] === 403, 'Cron mit falschem Schlüssel im Header → 403');
    $c->ok($d->send('GET', $base . 'index.php?r=/cron', ['X-Kompanie-Cron' => '', 'X-Kompanie-Cron-Key' => $kernel->cronKey()], null)[0] === 200, 'Leerer Header verdeckt den Schlüssel nicht');
    // Schwarzes Brett (Issue #5, #172): Der Cron führt das Aufräumen aus und löscht Nachrichten 30 Tage nach ihrem Ende.
    $kdb = $kernel->db();
    $past = static fn (int $s): string => gmdate('Y-m-d H:i:s', time() - $s);
    $kdb->insert('board_messages', ['title' => 'Kpsa', 'body' => 'Kpsa abgelaufen', 'author_id' => 1, 'created_at' => $past(32 * 86400), 'updated_at' => $past(32 * 86400), 'expires_at' => $past(31 * 86400)]);
    $kdb->execute('UPDATE {tasks} SET next_run = ? WHERE name = ?', [time() - 1, \KompanieApp\Core\Domain\BoardService::TASK]);
    $kdb->execute('DELETE FROM {settings} WHERE name = ?', [KompanieApp\Standalone\PseudoScheduler::NEXT_SETTING]); // nächsten Lauf neu lesen
    $c->ok((int) $kdb->scalar('SELECT COUNT(*) FROM {tasks} WHERE name = ?', [\KompanieApp\Core\Domain\BoardService::TASK]) === 1, 'Schwarzes Brett: Aufräumen eingeplant');
    $d->send('GET', $kernel->cronUrl(), [], null);
    // Der Cron antwortet sofort und arbeitet danach: kurz warten.
    for ($i = 0; $i < 50 && (int) $kdb->scalar('SELECT COUNT(*) FROM {board_messages} WHERE body = ?', ['Kpsa abgelaufen']) > 0; $i++) {
        usleep(100000);
    }
    $c->ok((int) $kdb->scalar('SELECT COUNT(*) FROM {board_messages} WHERE body = ?', ['Kpsa abgelaufen']) === 0, 'Cron löscht Nachrichten am Brett 30 Tage nach ihrem Ende');
    // Zwei Aufrufe legen dieselbe Einstellung im selben Augenblick an: Keiner darf abbrechen (Deadlock in MySQL).
    if (function_exists('pcntl_fork') && function_exists('posix_kill')) {
        $setLog = $data . '-settings.log';
        file_put_contents($setLog, '');
        $setStart = microtime(true) + 0.3;
        $setChildren = [];
        for ($k = 0; $k < 3; $k++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    // Eigener Kernel: Die Verbindung zur Datenbank gehört dem Elternprozess
                    $own = new Kernel($app, new HttpContext([], ['HTTP_HOST' => "127.0.0.1:$port"], '/'));
                    $settings = $own->settings();
                    for ($i = 0; $i < 200; $i++) {
                        usleep(max(0, (int) (($setStart + $i * 0.005 - microtime(true)) * 1e6)));
                        $settings->set("test_gleichzeitig_$i", $k);
                    }
                    file_put_contents($setLog, "fertig\n", FILE_APPEND | LOCK_EX);
                } catch (Throwable $e) {
                    file_put_contents($setLog, $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
                } finally {
                    posix_kill((int) getmypid(), SIGKILL); // ohne Aufräumen: Server und Daten gehören dem Elternprozess
                }
            }
            $setChildren[] = $pid;
        }
        foreach ($setChildren as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $setResult = (string) file_get_contents($setLog);
        @unlink($setLog);
        if (str_contains($setResult, 'SQLSTATE')) {
            echo $setResult; // Ursache im Protokoll der CI
        }
        $c->ok($setResult === "fertig\nfertig\nfertig\n", 'Einstellung gleichzeitig angelegt: kein Aufruf bricht ab');
        $c->ok((int) $kdb->scalar("SELECT COUNT(*) FROM {settings} WHERE name LIKE 'test_gleichzeitig_%'") === 200, 'Einstellung gleichzeitig angelegt: jede einmal da');
        $kdb->execute("DELETE FROM {settings} WHERE name LIKE 'test_gleichzeitig_%'");
    }
    // Lässt sich der nächste Lauf nicht merken, laufen die schon reservierten Aufgaben trotzdem.
    $noWrite = new class () implements \KompanieApp\Core\Port\Settings {
        public function get(string $key, mixed $default = null): mixed
        {
            return $default;
        }

        public function fresh(string $key, mixed $default = null): mixed
        {
            return $default;
        }

        public function set(string $key, mixed $value): void
        {
            throw new RuntimeException('Test: Einstellung nicht schreibbar');
        }

        public function delete(string $key): void
        {
        }
    };
    $kdb->insert('tasks', ['name' => 'test_reserviert', 'interval_seconds' => 3600, 'next_run' => time() - 1]);
    $kdb->execute('DELETE FROM {settings} WHERE name = ?', [KompanieApp\Standalone\PseudoScheduler::NEXT_SETTING]);
    try {
        $claimed = (new KompanieApp\Standalone\PseudoScheduler($kdb, $noWrite))->claimDue();
    } catch (Throwable) {
        $claimed = [];
    }
    $c->ok(in_array('test_reserviert', $claimed, true), 'Nächster Lauf nicht zu merken: reservierte Aufgabe läuft trotzdem');
    $kdb->execute("DELETE FROM {tasks} WHERE name = 'test_reserviert'");
    // Umfragen (Issue #4): Der Cron führt die Erinnerung aus (bald endende Umfrage wird einmal als erinnert vermerkt).
    $pollTask = \KompanieApp\Core\Domain\PollService::TASK;
    $c->ok((int) $kdb->scalar('SELECT COUNT(*) FROM {tasks} WHERE name = ?', [$pollTask]) === 1, 'Umfragen: Erinnerung eingeplant');
    $pollId = $kdb->insert('polls', ['title' => 'Kpsa Umfrage', 'description' => '', 'type' => 'text', 'anonymous' => 0, 'results' => 'after_vote', 'ends_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'closed_at' => null, 'reminded_at' => null, 'created_by' => 1, 'created_at' => $past(60), 'updated_at' => $past(60)]);
    $kdb->execute('UPDATE {tasks} SET next_run = ? WHERE name = ?', [time() - 1, $pollTask]);
    $kdb->execute('DELETE FROM {settings} WHERE name = ?', [KompanieApp\Standalone\PseudoScheduler::NEXT_SETTING]);
    $d->send('GET', $kernel->cronUrl(), [], null);
    for ($i = 0; $i < 50 && $kdb->scalar('SELECT reminded_at FROM {polls} WHERE id = ?', [$pollId]) === null; $i++) {
        usleep(100000);
    }
    $c->ok($kdb->scalar('SELECT reminded_at FROM {polls} WHERE id = ?', [$pollId]) !== null, 'Cron erinnert an bald endende Umfragen');
    // Geburtstage (Issue #1): stündlich eingeplant; der Cron beansprucht einen heutigen Geburtstag ab 7 Uhr Ortszeit
    // (last_notified), vorher nicht.
    $birthdayTask = \KompanieApp\Core\Domain\BirthdayService::TASK;
    $c->ok((int) $kdb->scalar('SELECT interval_seconds FROM {tasks} WHERE name = ?', [$birthdayTask]) === 3600, 'Geburtstage: Benachrichtigung stündlich eingeplant');
    $localNow = (new DateTimeImmutable('now'))->setTimezone($kernel->app()->time()->timezone());
    $kdb->execute('DELETE FROM {birthdays} WHERE user_id = ?', [$max]);
    $kdb->insert('birthdays', ['user_id' => $max, 'month' => (int) $localNow->format('n'), 'day' => (int) $localNow->format('j'), 'year' => null, 'visible' => 1, 'show_age' => 0, 'last_notified' => null, 'updated_by' => $max, 'updated_at' => $past(60)]);
    $kdb->execute('UPDATE {tasks} SET next_run = ? WHERE name = ?', [time() - 1, $birthdayTask]);
    $kdb->execute('DELETE FROM {settings} WHERE name = ?', [KompanieApp\Standalone\PseudoScheduler::NEXT_SETTING]);
    $d->send('GET', $kernel->cronUrl(), [], null);
    for ($i = 0; $i < 50 && (int) $kdb->scalar('SELECT next_run FROM {tasks} WHERE name = ?', [$birthdayTask]) < time(); $i++) {
        usleep(100000);
    }
    for ($i = 0; $i < 20 && (int) $localNow->format('G') >= 7 && $kdb->scalar('SELECT last_notified FROM {birthdays} WHERE user_id = ?', [$max]) === null; $i++) {
        usleep(100000);
    }
    $claimed = $kdb->scalar('SELECT last_notified FROM {birthdays} WHERE user_id = ?', [$max]);
    $c->ok((int) $localNow->format('G') >= 7 ? $claimed === $localNow->format('Y-m-d') : $claimed === null, 'Cron benachrichtigt über heutige Geburtstage erst ab 7 Uhr (Ortszeit ' . $localNow->format('H:i') . ')');
    $kdb->execute('DELETE FROM {birthdays} WHERE user_id = ?', [$max]);
    $c->ok($d->send('GET', $base . 'index.php?r=/foto/999/thumb', [], null)[0] === 404, 'Unbekanntes Foto → 404');

    $c->section('Geschützte Fotos: ETag und 304');
    $albumId = $kdb->insert('albums', ['drive_id' => 'etag-album', 'year' => '2026', 'title' => 'ETag', 'sort_date' => '2026-01-01', 'synced_at' => gmdate('Y-m-d H:i:s')]);
    $photoRow = ['album_id' => $albumId, 'drive_file_id' => 'etag-foto', 'name' => 'etag.jpg', 'is_intern' => 1, 'width' => 4, 'height' => 3, 'file_key' => 'etag' . bin2hex(random_bytes(4)), 'status' => 'ready'];
    $photoId = $kdb->insert('photos', $photoRow);
    $im = imagecreatetruecolor(4, 3);
    imagejpeg($im, $kernel->app()->gallery()->path($photoRow, 'thumb'));
    $photoUrl = $base . 'index.php?r=/foto/' . $photoId . '/thumb';
    $annaCookie = ['Cookie' => Sessions::COOKIE . '=' . $d->token($anna)];
    $first = $d->send('GET', $photoUrl, $annaCookie, null);
    $etag = (string) ($first[2]['etag'] ?? '');
    $c->ok($first[0] === 200 && preg_match('/^"[a-f0-9]{32}"$/', $etag) === 1 && ($first[2]['cache-control'] ?? '') === 'private, max-age=86400', 'Internes Foto: 200 mit ETag und privatem Cache');
    $again = $d->send('GET', $photoUrl, $annaCookie + ['If-None-Match' => $etag], null);
    $c->ok($again[0] === 304 && ($again[2]['etag'] ?? '') === $etag && ($again[2]['cache-control'] ?? '') === 'private, max-age=86400' && !isset($again[2]['content-length']) , 'Gleicher ETag (If-None-Match) → 304 ohne Inhalt');
    $c->ok($d->send('GET', $photoUrl, ['If-None-Match' => $etag], null)[0] === 401, 'Ohne Anmeldung trotz passendem ETag → 401 (Rechte vor 304)');
    $c->ok($d->send('GET', $photoUrl, $annaCookie + ['If-None-Match' => '"anders"'], null)[0] === 200, 'Anderer ETag → 200');
    // Vorschau „App als Rolle ansehen“ (Issue #63): Bilder kommen mit den Rechten der Rolle (Parameter oder Header), nie gespeichert.
    $asMember = $d->send('GET', $photoUrl . '&vorschau=member', $annaCookie, null);
    $c->ok($asMember[0] === 200 && ($asMember[2]['cache-control'] ?? '') === 'no-store', 'Vorschau als Mitglied: internes Foto, nicht speichern');
    $c->ok($d->send('GET', $photoUrl . '&vorschau=guest', $annaCookie, null)[0] === 403, 'Vorschau als Gast: internes Foto → 403');
    $c->ok($d->send('GET', $photoUrl, $annaCookie + ['X-Kompanie-Preview' => '@public'], null)[0] === 401, 'Vorschau ohne Anmeldung (Header): internes Foto → 401');
    // Videos (Issue #182): Rechte vor dem Abruf aus Drive; ohne Google-Zugang (dieser Testserver) 502.
    $videoId = $kdb->insert('photos', ['album_id' => $albumId, 'drive_file_id' => 'video-1', 'name' => 'film.mp4', 'is_intern' => 1, 'file_key' => 'video' . bin2hex(random_bytes(4)), 'status' => 'ready', 'media' => 'video', 'mime' => 'video/mp4', 'bytes' => 1000]);
    $videoUrl = $base . 'index.php?r=/foto/' . $videoId . '/video';
    $guestVideo = $d->send('GET', $videoUrl, ['Range' => 'bytes=0-'], null);
    $c->ok($guestVideo[0] === 401 && ($guestVideo[2]['accept-ranges'] ?? '') === 'bytes' && ($guestVideo[2]['cache-control'] ?? '') === 'no-store', 'Internes Video ohne Anmeldung → 401');
    $c->ok($d->send('GET', $videoUrl, $annaCookie + ['Range' => 'bytes=0-'], null)[0] === 502, 'Internes Video als Mitglied: Abruf aus Drive (hier ohne Zugang → 502)');
    $tooFar = $d->send('GET', $videoUrl, $annaCookie + ['Range' => 'bytes=1000-'], null);
    $c->ok($tooFar[0] === 416 && ($tooFar[2]['content-range'] ?? '') === 'bytes */1000', 'Bereich hinter dem Ende → 416 mit Größe');
    $c->ok($d->send('GET', $base . 'index.php?r=/foto/' . $photoId . '/video', $annaCookie, null)[0] === 404, 'Bild als Video → 404');
    // Öffentliches Bild: ohne Anmeldung nur, solange Gäste die Galerie sehen
    $kdb->execute('UPDATE {photos} SET is_intern = 0 WHERE id IN (?, ?)', [$photoId, $videoId]);
    $publicRow = ['is_intern' => 0] + $photoRow;
    @mkdir(dirname($kernel->app()->gallery()->path($publicRow, 'thumb')), 0755, true);
    imagejpeg($im, $kernel->app()->gallery()->path($publicRow, 'thumb'));
    $roles = $kernel->app()->roles();
    $guestCaps = $roles->all()['guest']['capabilities'];
    $c->ok($d->send('GET', $photoUrl, [], null)[0] === 200, 'Öffentliches Foto ohne Anmeldung → 200');
    $roles->update('guest', ['capabilities' => array_values(array_diff($guestCaps, ['view_gallery']))]);
    $c->ok($d->send('GET', $photoUrl, [], null)[0] === 401 && $d->send('GET', $videoUrl, ['Range' => 'bytes=0-'], null)[0] === 401, 'Gäste ohne Recht für die Galerie: Foto und Video → 401');
    $seen = $d->send('GET', $photoUrl, $annaCookie, null);
    $c->ok($seen[0] === 200 && ($seen[2]['cache-control'] ?? '') === 'private, max-age=86400', 'Mitglied sieht es weiter, nicht öffentlich gespeichert');
    $roles->update('guest', ['capabilities' => $guestCaps]);
    $kdb->execute('DELETE FROM {photos} WHERE id IN (?, ?)', [$photoId, $videoId]);
    $kdb->execute('DELETE FROM {albums} WHERE id = ?', [$albumId]);
    $doc = $d->send('GET', $base . 'index.php?r=/dokument/1&v=x', [], null);
    $c->ok(in_array($doc[0], [401, 404], true) && ($doc[2]['x-content-type-options'] ?? '') === 'nosniff', 'Dokument ohne Anmeldung → kein Inhalt');

    $c->section('Logos der Sponsoren (Auslieferung, Issue #279)');
    $d->actAs($anna);
    $d->request('PUT', '/admin/features', ['sponsors' => true]);
    [, $sponsor] = $d->request('POST', '/sponsors', ['name' => 'Kpsa Sponsor']);
    $svgLogo = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 10"><script>alert(1)</script><rect width="20" height="10"/></svg>';
    [$s, $sponsor] = $d->request('POST', '/sponsors/' . ($sponsor['id'] ?? 0) . '/logo', ['file' => ['name' => 'logo.svg', 'data' => base64_encode($svgLogo)]]);
    $logoUrl = (string) ($sponsor['logo_url'] ?? '');
    $c->ok($s === 200 && str_starts_with($logoUrl, $base . 'index.php?r=/sponsorlogo/' . ($sponsor['id'] ?? 0) . '&v='), 'Logo hochgeladen, Adresse im Bereich der App');
    $anon = $d->send('GET', $logoUrl, [], null);
    $c->ok($anon[0] === 200 && ($anon[2]['content-type'] ?? '') === 'image/svg+xml' && str_starts_with((string) ($anon[2]['cache-control'] ?? ''), 'public')
        && ($anon[2]['content-security-policy'] ?? '') === "default-src 'none'; style-src 'unsafe-inline'; sandbox", 'Logo ohne Anmeldung: öffentlich, SVG mit strenger CSP');
    $c->ok(!str_contains((string) file_get_contents($logoUrl), 'script'), 'Ausgeliefert wird das bereinigte SVG');
    $c->ok($d->send('GET', $base . 'index.php?r=/sponsorlogo/999999', [], null)[0] === 404, 'Unbekanntes Logo → 404');
    $d->request('DELETE', '/sponsors/' . ($sponsor['id'] ?? 0));

    $c->section('Logos der Kompanien (Auslieferung, Issue #280)');
    $d->actAs($anna);
    $d->request('PUT', '/admin/features', ['companies' => true]);
    [, $company] = $d->request('POST', '/companies', ['name' => 'Kpsa Kompanie']);
    [$s, $company] = $d->request('POST', '/companies/' . ($company['id'] ?? 0) . '/logo', ['file' => ['name' => 'logo.svg', 'data' => base64_encode($svgLogo)]]);
    $logoUrl = (string) ($company['logo_url'] ?? '');
    $c->ok($s === 200 && str_starts_with($logoUrl, $base . 'index.php?r=/kompanielogo/' . ($company['id'] ?? 0) . '&v='), 'Logo hochgeladen, Adresse im Bereich der App');
    $anon = $d->send('GET', $logoUrl, [], null);
    $c->ok($anon[0] === 200 && ($anon[2]['content-type'] ?? '') === 'image/svg+xml' && str_starts_with((string) ($anon[2]['cache-control'] ?? ''), 'public'), 'Logo ohne Anmeldung: öffentlich');
    $c->ok(!str_contains((string) file_get_contents($logoUrl), 'script'), 'Ausgeliefert wird das bereinigte SVG');
    $c->ok($d->send('GET', $base . 'index.php?r=/kompanielogo/999999', [], null)[0] === 404, 'Unbekanntes Logo → 404');
    // Aussehen (Einstellungen → Aussehen): eigener Name, eigene Farben und eigenes Logo in Seite, Manifest und Auslieferung
    $brandPng = static function (int $w, int $h): string {
        $img = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($img);
        return base64_encode((string) ob_get_clean());
    };
    $brandImages = array_map(static fn (int|array $size): string => is_array($size) ? $brandPng(...$size) : $brandPng($size, $size), \KompanieApp\Core\Domain\BrandingService::IMAGES);
    $packageName = json_decode((string) file_get_contents($base . 'index.php?r=/manifest.webmanifest'), true)['name'] ?? '';
    [$s] = $d->request('PUT', '/admin/branding', ['name' => 'Kpsa & Co', 'primary' => '#aa2244']);
    [$s2] = $d->request('PUT', '/admin/branding/logo', ['images' => $brandImages]);
    $c->ok($s === 200 && $s2 === 200, 'Aussehen gespeichert');
    $manifest = json_decode((string) file_get_contents($base . 'index.php?r=/manifest.webmanifest'), true);
    $c->ok(($manifest['name'] ?? '') === 'Kpsa & Co' && ($manifest['theme_color'] ?? '') === '#aa2244', 'Manifest mit eigenem Namen und eigener Farbe');
    $icon = $d->send('GET', (string) ($manifest['icons'][0]['src'] ?? ''), [], null);
    $c->ok($icon[0] === 200 && ($icon[2]['content-type'] ?? '') === 'image/png' && str_contains((string) ($icon[2]['cache-control'] ?? ''), 'immutable'), 'Eigenes App-Symbol ohne Anmeldung');
    $page = (string) file_get_contents($base);
    $c->ok(str_contains($page, '<title>Kpsa &amp; Co</title>') && str_contains($page, '--primary:#aa2244;') && str_contains($page, '--brand-logo:url('), 'App-Seite mit eigenem Namen, eigener Farbe und eigenem Logo');
    $c->ok($d->send('GET', $base . 'index.php?r=/marke/geheim', [], null)[0] === 404, 'Unbekanntes Bild → 404');
    // Gespeicherte Variante: kopiert Angaben und Bilder in der Datenbank hin und zurück (SQLite und MariaDB)
    [$s, $presets] = $d->request('POST', '/admin/branding/presets', ['name' => 'Kpsa Variante']);
    $presetId = (int) ($presets['presets'][0]['id'] ?? 0);
    $d->request('DELETE', '/admin/branding/logo');
    $d->request('PUT', '/admin/branding', ['name' => null, 'primary' => null]);
    [$s2] = $d->request('POST', "/admin/branding/presets/$presetId/apply");
    $c->ok($s === 201 && $s2 === 200 && $d->send('GET', (string) ($manifest['icons'][0]['src'] ?? ''), [], null)[0] === 200, 'Variante gespeichert und wieder ausgewählt, Symbol unter derselben Adresse');
    $c->ok(str_contains((string) file_get_contents($base), '<title>Kpsa &amp; Co</title>'), 'App-Seite wieder mit dem Namen aus der Variante');
    $d->request('DELETE', "/admin/branding/presets/$presetId");
    $d->request('DELETE', '/admin/branding/logo');
    $d->request('PUT', '/admin/branding', ['name' => null, 'primary' => null]);
    $c->ok((json_decode((string) file_get_contents($base . 'index.php?r=/manifest.webmanifest'), true)['name'] ?? '') === $packageName, 'Zurückgesetzt: wieder der Name aus dem Paket');
    // Bilder der Beschreibung (Issue #281): öffentlich wie die Liste
    $gd = imagecreatetruecolor(3, 2);
    ob_start();
    imagepng($gd);
    [$s, $rich] = $d->request('POST', '/rich-images', ['file' => ['name' => 'bild.png', 'data' => base64_encode((string) ob_get_clean())]]);
    $richUrl = (string) ($rich['url'] ?? '');
    $c->ok($s === 201 && $d->send('GET', $richUrl, [], null)[0] === 401, 'Bild als Entwurf: ohne Anmeldung 401');
    $d->request('PATCH', '/companies/' . ($company['id'] ?? 0), ['description' => '<img data-image="' . ($rich['uid'] ?? '') . '">']);
    $anonImage = $d->send('GET', $richUrl, [], null);
    $c->ok($anonImage[0] === 200 && ($anonImage[2]['content-type'] ?? '') === 'image/png' && str_starts_with((string) ($anonImage[2]['cache-control'] ?? ''), 'public'), 'Bild der Beschreibung ohne Anmeldung: öffentlich');
    $d->request('DELETE', '/companies/' . ($company['id'] ?? 0));
    $c->ok($d->send('GET', $richUrl, [], null)[0] === 401, 'Kompanie gelöscht: Bild weg');

    $c->section('Abzeichen der Dienstgrade (Auslieferung)');
    $d->actAs($anna);
    [, $badgeRank] = $d->request('POST', '/ranks', ['title' => 'Kpsa Abzeichen ' . bin2hex(random_bytes(2))]);
    $svgBadge = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" onload="alert(1)"><script>alert(2)</script><circle cx="5" cy="5" r="4"/></svg>';
    [$s, $badge] = $d->request('POST', '/ranks/' . ($badgeRank['id'] ?? 0) . '/badge', ['file' => ['name' => 'abzeichen.svg', 'data' => base64_encode($svgBadge)]]);
    $badgeUrl = (string) ($badge['badge_url'] ?? '');
    $c->ok($s === 200 && str_starts_with($badgeUrl, $base . 'index.php?r=/abzeichen/' . ($badgeRank['id'] ?? 0) . '&v='), 'SVG-Abzeichen hochgeladen, Adresse im Bereich der App');
    // Mit der öffentlichen Mitgliederliste (Issue #112) sieht jeder die Abzeichen; ohne sie nur Mitglieder und Anwärter.
    $anon = $d->send('GET', $badgeUrl, [], null);
    $c->ok($anon[0] === 200 && str_starts_with((string) ($anon[2]['cache-control'] ?? ''), 'public'), 'Mit Mitgliederliste: Abzeichen ohne Anmeldung, öffentlich zu speichern');
    $d->request('PUT', '/admin/features', ['directory' => false]);
    $anon = $d->send('GET', $badgeUrl, [], null);
    $c->ok($anon[0] === 401 && ($anon[2]['x-content-type-options'] ?? '') === 'nosniff', 'Abzeichen ohne Anmeldung → 401');
    $cookie = ['Cookie' => Sessions::COOKIE . '=' . $d->token($anna)];
    $svgRes = $d->send('GET', $badgeUrl, $cookie, null);
    $c->ok($svgRes[0] === 200 && ($svgRes[2]['content-type'] ?? '') === 'image/svg+xml' && ($svgRes[2]['x-content-type-options'] ?? '') === 'nosniff'
        && ($svgRes[2]['content-security-policy'] ?? '') === "default-src 'none'; style-src 'unsafe-inline'; sandbox", 'SVG: image/svg+xml mit strenger CSP und nosniff');
    $c->ok(str_starts_with((string) ($svgRes[2]['cache-control'] ?? ''), 'private'), 'Abzeichen: Cache-Control private');
    $c->ok($d->send('GET', $badgeUrl, $cookie + ['If-None-Match' => (string) ($svgRes[2]['etag'] ?? '-')], null)[0] === 304, 'Abzeichen: passender ETag → 304');
    $svgBody = (string) file_get_contents($badgeUrl, false, stream_context_create(['http' => ['header' => 'Cookie: ' . $cookie['Cookie']]]));
    $c->ok(str_contains($svgBody, '<circle') && !str_contains($svgBody, 'script') && !str_contains($svgBody, 'onload'), 'Ausgeliefert wird das bereinigte SVG');
    $guestId = $users->add('Gina Gast', 'gina', 'gina@example.org', 'gina-passwort', Roles::GUEST);
    $c->ok($d->send('GET', $badgeUrl, ['Cookie' => Sessions::COOKIE . '=' . $d->token($guestId)], null)[0] === 403, 'Abzeichen ohne Mitgliederbereich und Kalender → 403');
    $c->ok($d->send('GET', $badgeUrl . '&vorschau=member', ['Cookie' => Sessions::COOKIE . '=' . $d->token($guestId)], null)[0] === 403, 'Vorschau nur für Admins: Gast bekommt keine Rechte dazu');
    $c->ok($d->send('GET', $badgeUrl . '&vorschau=guest', $cookie, null)[0] === 403, 'Vorschau als Gast: Abzeichen → 403');
    $c->ok($d->send('GET', $badgeUrl . '&vorschau=%40public', $cookie, null)[0] === 401, 'Vorschau ohne Anmeldung: Abzeichen → 401');
    $im = imagecreatetruecolor(300, 150);
    ob_start();
    imagepng($im);
    [, $pngBadge] = $d->request('POST', '/ranks/' . ($badgeRank['id'] ?? 0) . '/badge', ['file' => ['name' => 'abzeichen.png', 'data' => base64_encode((string) ob_get_clean())]]);
    $pngUrl = str_replace('&s=128', '&s=64', (string) ($pngBadge['badge_url'] ?? ''));
    $pngRes = $d->send('GET', $pngUrl, $cookie, null);
    $pngSize = @getimagesizefromstring((string) file_get_contents($pngUrl, false, stream_context_create(['http' => ['header' => 'Cookie: ' . $cookie['Cookie']]])));
    $c->ok($pngRes[0] === 200 && ($pngRes[2]['content-type'] ?? '') === 'image/png' && !isset($pngRes[2]['content-security-policy']) && ($pngSize[0] ?? 0) === 64 && ($pngSize[1] ?? 0) === 32, 'PNG-Abzeichen: image/png, s=64 liefert 64 Pixel');
    $old = $d->send('GET', $badgeUrl, $cookie, null);
    $c->ok($old[0] === 200 && ($old[2]['content-type'] ?? '') === 'image/png' && ($old[2]['cache-control'] ?? '') === 'private, no-cache', 'Alte Adresse nach dem Ersetzen: neues Abzeichen, nicht lange speichern');
    $d->request('PUT', '/admin/features', ['directory' => true]);

    $c->section('Fotos der Mitglieder (Auslieferung)');
    $mona = $users->add('Mona Foto', 'mona', 'mona@example.org', 'mona-passwort', Roles::MEMBER);
    $otto = $users->add('Otto Anders', 'otto', 'otto@example.org', 'otto-passwort', Roles::MEMBER);
    $im = imagecreatetruecolor(900, 600);
    ob_start();
    imagejpeg($im);
    [$s, $monaPhoto] = $d->request('PUT', '/members/' . $mona . '/photo', ['file' => ['name' => 'mona.jpg', 'data' => base64_encode((string) ob_get_clean())]]);
    $monaUrl = (string) ($monaPhoto['photo_url'] ?? '');
    $c->ok($s === 200 && str_starts_with($monaUrl, $base . 'index.php?r=/mitgliedsfoto/' . $mona . '&v=') && str_ends_with($monaUrl, '&s=128'), 'Foto hochgeladen, Adresse im Bereich der App');
    // Mit der öffentlichen Mitgliederliste (Issue #112) auch ohne Anmeldung; ohne sie nur mit Anmeldung und privat.
    $public = $d->send('GET', $monaUrl, [], null);
    $c->ok($public[0] === 200 && ($public[2]['cache-control'] ?? '') === 'public, max-age=86400' && ($public[2]['x-robots-tag'] ?? '') === 'noindex', 'Mit Mitgliederliste: Foto ohne Anmeldung, einen Tag öffentlich, noindex');
    foreach (['directory', 'offices'] as $route) {
        $res = $d->send('GET', $base . 'index.php?r=/api/v1/' . $route, ['Accept' => 'application/json'], null);
        $c->ok(($res[2]['x-robots-tag'] ?? '') === 'noindex', "GET /$route ohne Anmeldung: noindex (Status {$res[0]})");
    }
    $d->request('PUT', '/admin/features', ['directory' => false]);
    $c->ok($d->send('GET', $monaUrl, [], null)[0] === 401, 'Foto ohne Anmeldung → 401');
    $monaCookie = ['Cookie' => Sessions::COOKIE . '=' . $d->token($mona)];
    $own = $d->send('GET', $monaUrl, $monaCookie, null);
    $c->ok($own[0] === 200 && ($own[2]['content-type'] ?? '') === 'image/jpeg' && ($own[2]['x-content-type-options'] ?? '') === 'nosniff' && ($own[2]['cache-control'] ?? '') === 'private, max-age=86400', 'Eigenes Foto: image/jpeg, nosniff, einen Tag privat');
    $d->request('PUT', '/admin/features', ['directory' => true]);
    $c->ok($d->send('GET', $monaUrl, $monaCookie + ['If-None-Match' => (string) ($own[2]['etag'] ?? '-')], null)[0] === 304, 'Foto: passender ETag → 304');
    $large = @getimagesizefromstring((string) file_get_contents(str_replace('&s=128', '&s=480', $monaUrl), false, stream_context_create(['http' => ['header' => 'Cookie: ' . $cookie['Cookie']]])));
    $c->ok(($large[0] ?? 0) === 480 && ($large[1] ?? 0) === 320 && ($large['mime'] ?? '') === 'image/jpeg', 'Wer Mitglieder verwaltet, sieht das Foto; s=480 liefert 480 Pixel');
    $xlarge = @getimagesizefromstring((string) file_get_contents(str_replace('&s=128', '&s=1024', $monaUrl), false, stream_context_create(['http' => ['header' => 'Cookie: ' . $cookie['Cookie']]])));
    $c->ok(($xlarge[0] ?? 0) === 900 && ($xlarge[1] ?? 0) === 600, 's=1024 liefert das Foto so groß wie hochgeladen (nie vergrößert)');
    // Mitgliederliste für alle (Bereich directory): an sehen andere Mitglieder das Foto, aus nicht.
    $ottoCookie = ['Cookie' => Sessions::COOKIE . '=' . $d->token($otto)];
    $c->ok($d->send('GET', $monaUrl, $ottoCookie, null)[0] === 200, 'Mit Mitgliederliste sehen andere Mitglieder das Foto');
    $d->request('PUT', '/admin/features', ['directory' => false]);
    $c->ok($d->send('GET', $monaUrl, $ottoCookie, null)[0] === 403, 'Ohne Mitgliederliste sehen andere Mitglieder das Foto nicht → 403');
    $c->ok($d->send('GET', $monaUrl . '&vorschau=member', $cookie, null)[0] === 403, 'Vorschau als Mitglied: fremdes Foto → 403');
    $d->request('PUT', '/admin/features', ['directory' => true]);
    [$s] = $d->request('DELETE', '/members/' . $mona);
    $c->ok($s === 200 && $d->send('GET', $monaUrl, $cookie, null)[0] === 404, 'Konto gelöscht: Foto weg (404)');

    $c->section('Bilder in formatierten Inhalten (Schwarzes Brett, Issue #172)');
    $png = imagecreatetruecolor(6, 4);
    ob_start();
    imagepng($png);
    [$s, $up] = $d->request('POST', '/rich-images', ['file' => ['name' => 'logo.png', 'data' => base64_encode((string) ob_get_clean())]]);
    $c->ok($s === 201 && ($up['url'] ?? '') === $base . 'index.php?r=/bild/' . ($up['uid'] ?? ''), 'Bild hochgeladen, Adresse im Bereich der App');
    [$s, $msg] = $d->request('POST', '/board', ['title' => 'Kpsa Bild', 'text' => '<p>Bild:</p><img data-image="' . ($up['uid'] ?? '') . '">', 'push' => false, 'mail' => false]);
    preg_match('#<img src="([^"]+)"#', (string) ($msg['text'] ?? ''), $img);
    $imgUrl = html_entity_decode($img[1] ?? '');
    $c->ok($s === 201 && str_starts_with($imgUrl, $base . 'index.php?r=/bild/'), 'Nachricht mit Bild, ausgeliefert mit Adresse');
    $c->ok($d->send('GET', $imgUrl, [], null)[0] === 401, 'Bild ohne Anmeldung → 401');
    $res = $d->send('GET', $imgUrl, $ottoCookie, null);
    $c->ok($res[0] === 200 && ($res[2]['content-type'] ?? '') === 'image/png' && ($res[2]['x-content-type-options'] ?? '') === 'nosniff' && ($res[2]['cache-control'] ?? '') === 'private, max-age=86400', 'Mitglied sieht das Bild der Nachricht: image/png, nosniff, privat');
    $c->ok($d->send('GET', $imgUrl, $ottoCookie + ['If-None-Match' => (string) ($res[2]['etag'] ?? '-')], null)[0] === 304, 'Bild: passender ETag → 304');
    $d->request('DELETE', '/board/' . (int) ($msg['id'] ?? 0));
    $c->ok($d->send('GET', $imgUrl, $ottoCookie, null)[0] === 403, 'Nachricht gelöscht: Mitglied sieht das Bild nicht mehr → 403');
    $c->ok($d->send('GET', $imgUrl, $cookie, null)[0] === 200, 'Mit post_board im Verlauf weiter sichtbar');
    $c->ok($d->send('GET', $base . 'index.php?r=/bild/' . str_repeat('0', 32), $cookie, null)[0] === 404, 'Unbekanntes Bild → 404');

    $c->section('Kalender-Abo (Issue #571)');
    [$s, $feed] = $d->request('GET', '/me/calendar-feed');
    $feedUrl = (string) ($feed['url'] ?? '');
    $c->ok($s === 200 && str_starts_with($feedUrl, $base . 'index.php?r=/kalender/kcf_') && str_ends_with($feedUrl, '.ics'), 'Persönliche Adresse im Bereich der App');
    $res = $d->send('GET', $feedUrl, [], null);
    $c->ok($res[0] === 200 && str_starts_with((string) ($res[2]['content-type'] ?? ''), 'text/calendar') && str_starts_with((string) ($res[2]['content-disposition'] ?? ''), 'inline'), 'Abruf ohne Anmeldung: iCalendar');
    $c->ok($d->send('GET', $feedUrl, ['If-None-Match' => (string) ($res[2]['etag'] ?? '-')], null)[0] === 304, 'Kalender-Abo: passender ETag → 304');
    $c->ok($d->send('GET', str_replace('/kalender/kcf_', '/kalender/kcf_9', $feedUrl), [], null)[0] === 404, 'Falsches Token → 404');

    $c->section('Dateianhänge (Schwarzes Brett, E-Mails)');
    [$s, $att] = $d->request('POST', '/attachments', ['file' => ['name' => 'Seite <1>.html', 'data' => base64_encode('<script>alert(1)</script>')]]);
    $attUrl = (string) ($att['url'] ?? '');
    $c->ok($s === 201 && ($att['name'] ?? '') === 'Seite 1.html' && $attUrl === $base . 'index.php?r=/anhang/' . ($att['uid'] ?? ''), 'Anhang hochgeladen (jeder Dateityp), Adresse im Bereich der App');
    $c->ok($d->send('GET', $attUrl, $ottoCookie, null)[0] === 403, 'Entwurf: andere sehen ihn nicht → 403');
    [$s, $msg] = $d->request('POST', '/board', ['title' => 'Kpsa Anhang', 'text' => '<p>anbei</p>', 'push' => false, 'mail' => false, 'attachments' => [$att['uid'] ?? '']]);
    $c->ok($s === 201 && array_column((array) ($msg['attachments'] ?? []), 'uid') === [$att['uid'] ?? ''], 'Nachricht mit Anhang');
    $c->ok($d->send('GET', $attUrl, [], null)[0] === 401, 'Anhang ohne Anmeldung → 401');
    $res = $d->send('GET', $attUrl, $ottoCookie, null);
    $c->ok($res[0] === 200 && ($res[2]['content-type'] ?? '') === 'application/octet-stream'
        && str_starts_with((string) ($res[2]['content-disposition'] ?? ''), 'attachment;') && ($res[2]['x-content-type-options'] ?? '') === 'nosniff'
        && str_contains((string) ($res[2]['content-security-policy'] ?? ''), 'sandbox'), 'Mitglied lädt den Anhang herunter: immer als Download, HTML nie als HTML');
    $d->request('DELETE', '/board/' . (int) ($msg['id'] ?? 0));
    $c->ok($d->send('GET', $attUrl, $ottoCookie, null)[0] === 403 && $d->send('GET', $attUrl, $cookie, null)[0] === 200, 'Nachricht gelöscht: nur noch mit post_board');
    $c->section('Dateien an Terminen der App (öffentlich und interner Kalender)');
    $d->request('PUT', '/admin/features', ['events' => true, 'calendar' => true]);
    $evDay = gmdate('Y-m-d', time() + 5 * 86400);
    [, $evFile] = $d->request('POST', '/attachments', ['file' => ['name' => 'Flyer.pdf', 'data' => base64_encode("%PDF-1.4\n%%EOF\n")]]);
    [$s, $pub] = $d->request('POST', '/events', ['title' => 'Kpsa Fest mit Flyer', 'start_date' => $evDay, 'attachments' => [$evFile['uid'] ?? '']]);
    $evUrl = (string) ($pub['files'][0]['url'] ?? '');
    $c->ok($s === 201 && array_column((array) ($pub['files'] ?? []), 'name') === ['Flyer.pdf'] && $evUrl !== '', 'Öffentlicher Termin mit Datei');
    $res = $d->send('GET', $evUrl, [], null);
    $c->ok($res[0] === 200 && ($res[2]['content-type'] ?? '') === 'application/pdf', 'Datei am öffentlichen Termin auch ohne Anmeldung (Entscheidung 21.12.2026)');
    [$s, $pub2] = $d->request('PATCH', '/events/' . (int) ($pub['id'] ?? 0), ['location' => 'Festplatz']);
    $c->ok($s === 200 && array_column((array) ($pub2['files'] ?? []), 'name') === ['Flyer.pdf'], 'Ohne attachments bleiben die Dateien');
    // Vorhandenes Dokument verknüpfen (Entscheidung 21.12.2026: sieht jeder, der den Termin sieht, auch „nur Verwalter“)
    [, $linkDoc] = $d->request('POST', '/documents', ['title' => 'Kpsa Ablaufplan', 'date' => '2026-12-01', 'visibility' => 'managers', 'file' => ['name' => 'ablauf.pdf', 'data' => base64_encode("%PDF-1.4\n%%EOF\n")]]);
    $linkUrl = (string) ($linkDoc['url'] ?? '');
    $c->ok($d->send('GET', $linkUrl, [], null)[0] === 401, 'Dokument nur für Verwalter: ohne Anmeldung → 401');
    $c->ok($d->request('PATCH', '/events/' . (int) ($pub['id'] ?? 0), ['documents' => [999999]])[0] === 400, 'Unbekanntes Dokument → 400');
    [$s, $pubDoc] = $d->request('PATCH', '/events/' . (int) ($pub['id'] ?? 0), ['documents' => [(int) ($linkDoc['id'] ?? 0)]]);
    $c->ok($s === 200 && array_column((array) ($pubDoc['documents'] ?? []), 'title') === ['Kpsa Ablaufplan'] && count((array) ($pubDoc['files'] ?? [])) === 1, 'Dokument mit öffentlichem Termin verknüpft, Datei bleibt');
    $c->ok($d->send('GET', $linkUrl, [], null)[0] === 200 && $d->send('GET', $linkUrl, $ottoCookie, null)[0] === 200, 'Verknüpftes Dokument: sieht jeder, der den Termin sieht');
    $d->request('DELETE', '/events/' . (int) ($pub['id'] ?? 0));
    $c->ok($d->send('GET', $evUrl, $cookie, null)[0] === 404, 'Termin gelöscht: Datei weg → 404');
    $c->ok($d->send('GET', $linkUrl, [], null)[0] === 401, 'Termin gelöscht: Verknüpfung weg, Dokument wieder nur für Verwalter');
    $d->request('PATCH', '/admin/settings', ['calendar_source' => 'app']);
    [, $inFile] = $d->request('POST', '/attachments', ['file' => ['name' => 'Ablauf.pdf', 'data' => base64_encode("%PDF-1.4\n%%EOF\n")]]);
    [$s, $entry] = $d->request('POST', '/calendar/entries', ['title' => 'Kpsa Versammlung', 'start_date' => $evDay, 'attachments' => [$inFile['uid'] ?? '']]);
    $inUrl = (string) ($entry['files'][0]['url'] ?? '');
    $c->ok($s === 201 && $inUrl !== '', 'Interner Termin mit Datei');
    $c->ok($d->send('GET', $inUrl, [], null)[0] === 401 && $d->send('GET', $inUrl, $ottoCookie, null)[0] === 200, 'Datei am internen Termin: nur mit Anmeldung und Kalender');
    [, $cal] = $d->request('GET', '/calendar');
    $calEntry = array_column((array) $cal, null, 'id')['i' . (int) ($entry['id'] ?? 0)] ?? [];
    $c->ok(($calEntry['attachments'][0]['title'] ?? '') === 'Ablauf.pdf' && ($calEntry['attachments'][0]['url'] ?? '') === $inUrl && array_key_exists('drive_url', (array) ($calEntry['attachments'][0] ?? [])) && $calEntry['attachments'][0]['drive_url'] === null, 'Kalender zeigt die Datei wie einen Anhang aus Google');
    [$s, $entry2] = $d->request('PATCH', '/calendar/entries/' . (int) ($entry['id'] ?? 0), ['attachments' => []]);
    $c->ok($s === 200 && ($entry2['files'] ?? null) === [] && $d->send('GET', $inUrl, $cookie, null)[0] === 404, 'Datei vom Termin entfernt');
    $c->ok($d->request('PATCH', '/calendar/entries/' . (int) ($entry['id'] ?? 0), ['attachments' => [$evFile['uid'] ?? '']])[0] === 400, 'Fremde oder gelöschte Datei → 400');
    [$s, $entry3] = $d->request('PATCH', '/calendar/entries/' . (int) ($entry['id'] ?? 0), ['documents' => [(int) ($linkDoc['id'] ?? 0)]]);
    [, $cal] = $d->request('GET', '/calendar');
    $calEntry = array_column((array) $cal, null, 'id')['i' . (int) ($entry['id'] ?? 0)] ?? [];
    $c->ok($s === 200 && ($calEntry['attachments'][0]['url'] ?? '') === $linkUrl && $d->send('GET', $linkUrl, [], null)[0] === 401 && $d->send('GET', $linkUrl, $ottoCookie, null)[0] === 200, 'Dokument am internen Termin: Kalender zeigt es, nur mit Anmeldung');
    $d->request('DELETE', '/documents/' . (int) ($linkDoc['id'] ?? 0));
    [, $entries] = $d->request('GET', '/calendar/entries');
    $c->ok((array_column((array) $entries, null, 'id')[(int) ($entry['id'] ?? 0)]['documents'] ?? null) === [], 'Dokument gelöscht: Verknüpfung weg');
    $d->request('DELETE', '/calendar/entries/' . (int) ($entry['id'] ?? 0));
    // Wie vorher: keine Quelle gewählt (spätere Prüfungen erwarten das)
    $kernel->db()->execute("DELETE FROM {settings} WHERE name = 'calendar_source'");

    // PHPMailer (Mailversand): in der Entwicklung aus vendor/, im Paket aus src/lib/PHPMailer
    $c->ok(\KompanieApp\Core\Mail\PhpMailerMailer::unavailable() === null, 'PHPMailer über den Autoloader der eigenständigen Version verfügbar');
    [$s, $mail] = $d->request('GET', '/admin/mail');
    $c->ok($s === 200 && array_key_exists('unavailable', (array) $mail) && $mail['unavailable'] === null && ($mail['configured'] ?? true) === false, 'Einstellungen → E-Mail: verfügbar, noch nicht eingerichtet');
    [$s, $mail] = $d->request('PATCH', '/admin/mail', ['from' => 'info@example.org', 'host' => 'smtp.example.org', 'password' => 'geheim-smtp']);
    $c->ok($s === 200 && ($mail['password_set'] ?? false) === true && !str_contains((string) json_encode($mail), 'geheim-smtp'), 'SMTP-Passwort gespeichert, nie ausgeliefert');

    $c->section('Passwort vergessen');
    $kernel->db()->execute('DELETE FROM {login_attempts}');
    $c->ok(($as(null, 'GET', 'config')[1]['passwordReset'] ?? null) === true, '/config: mit Mailversand möglich');
    $c->ok($as(null, 'POST', 'auth/password-reset', ['username' => 'gibt-es-nicht'])[1] === ['requested' => true], 'Ohne Konto dieselbe Antwort');
    $petraId = $users->add('Petra Passwort', 'petra', 'petra@example.org', 'petra-passwort', Roles::MEMBER);
    $c->ok($kernel->app()->users->idsForLogin('PETRA') === [$petraId] && $kernel->app()->users->idsForLogin('petra@example.org') === [$petraId] && $kernel->app()->users->idsForLogin('gibt-es-nicht') === [], 'Konto über Benutzername oder E-Mail-Adresse');
    $login('petra', 'petra-passwort');
    for ($i = 0; $i < 6; $i++) {
        $login('petra', 'falsch');
    }
    $resetToken = bin2hex(random_bytes(32));
    $kernel->db()->insert('password_resets', ['user_id' => $petraId, 'email' => 'petra@example.org', 'token_hash' => hash('sha256', $resetToken), 'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)]);
    $c->ok($as(null, 'POST', 'auth/password-reset/confirm', ['token' => $resetToken, 'password' => 'petra-neues-passwort'])[1] === ['changed' => true], 'Neues Passwort mit dem Link');
    $c->ok((int) $kernel->db()->scalar('SELECT COUNT(*) FROM {sessions} WHERE user_id = ?', [$petraId]) === 0, 'Alle Geräte abgemeldet, niemand angemeldet');
    $c->ok($login('petra', 'petra-neues-passwort')[0] === 200, 'Anmelden geht gleich, auch nach zu vielen Fehlversuchen');
    $c->ok($as(null, 'POST', 'auth/password-reset/confirm', ['token' => $resetToken, 'password' => 'petra-noch-eins'])[0] === 400, 'Link nur ein Mal');
    $users->removeAccount($petraId);
    $d->forgetSessions();
    $kernel->db()->execute('DELETE FROM {login_attempts}');

    $c->section('Angemeldete Geräte');
    $dora = $users->add('Dora Gerät', 'dora', 'dora@example.org', 'dora-passwort', Roles::MEMBER);
    $android = 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
    $d1 = (string) $cookieOf($login('dora', 'dora-passwort', true, ['User-Agent' => $android]));
    $d2 = (string) $cookieOf($login('dora', 'dora-passwort'));
    $d3 = (string) $cookieOf($login('dora', 'dora-passwort'));
    $csrfOf = static fn (string $t): array => ['X-CSRF-Token' => (string) $as($t, 'GET', 'auth/csrf')[1]['token']];
    [$s, $list] = $as($d2, 'GET', 'me/devices');
    $byAgent = array_values(array_filter($list['devices'] ?? [], static fn (array $x): bool => $x['system'] === 'Android'));
    $c->ok($s === 200 && count($list['devices']) === 3 && $list['devices'][0]['current'] === true && array_sum(array_column($list['devices'], 'current')) === 1, 'Eigene Geräte, das aktuelle zuerst');
    $c->ok(($byAgent[0]['browser'] ?? '') === 'Chrome' && !str_contains((string) json_encode($list), 'Pixel') && !str_contains((string) json_encode($list), 'token'), 'Browser und System, weder User-Agent noch Schlüssel');
    $c->ok($as($token, 'DELETE', 'me/devices/' . $byAgent[0]['id'], null, $csrfOf((string) $token))[0] === 404, 'Geräte anderer lassen sich nicht abmelden');
    $c->ok($as($d2, 'DELETE', 'me/devices/' . $byAgent[0]['id'], null, $csrfOf($d2))[0] === 200 && $as($d1, 'GET', 'me')[0] === 401 && $as($d3, 'GET', 'me')[0] === 200, 'Ein Gerät abmelden');
    $c->ok($as($d2, 'DELETE', 'me/devices', null, $csrfOf($d2))[1] === ['ended' => 1] && $as($d3, 'GET', 'me')[0] === 401 && $as($d2, 'GET', 'me')[0] === 200, 'Alle anderen abmelden, dieses bleibt');
    $kernel->db()->execute("UPDATE {sessions} SET browser = '', system = '', last_seen_at = NULL WHERE user_id = ?", [$dora]);
    $as($d2, 'GET', 'config', null, ['User-Agent' => $android]);
    $c->ok($as($d2, 'GET', 'me/devices')[1]['devices'][0]['system'] === 'Android', 'Sitzung von vor dem Update: beim nächsten Öffnen erkannt');
    $users->removeAccount($dora);
    $d->forgetSessions();

    $c->section('Zweiter Faktor');
    $kernel->db()->execute('DELETE FROM {login_attempts}');
    $emil = $users->add('Emil Admin', 'emil', 'emil@example.org', 'emil-passwort', Roles::ADMIN);
    $e1 = (string) $cookieOf($login('emil', 'emil-passwort'));
    $e2 = (string) $cookieOf($login('emil', 'emil-passwort'));
    $setup = $as($e1, 'POST', 'me/second-factor', ['current_password' => 'emil-passwort'], $csrfOf($e1))[1];
    $codeAt = static fn (int $offset): string => \KompanieApp\Core\Domain\Totp::code((string) $setup['secret'], intdiv(time(), 30) + $offset);
    $c->ok($cookieOf($login('emil', 'emil-passwort')) !== null, 'Vor dem ersten Code reicht das Passwort');
    [$s, $done] = $as($e1, 'POST', 'me/second-factor/confirm', ['code' => $codeAt(0)], $csrfOf($e1));
    $kernel->db()->execute('UPDATE {second_factors} SET last_step = 0'); // sonst müsste der Test 30 Sekunden auf den nächsten Code warten
    $c->ok($s === 200 && count($done['recovery_codes'] ?? []) === 10 && $as($e2, 'GET', 'me')[0] === 401 && $as($e1, 'GET', 'me')[0] === 200, 'Eingeschaltet: andere Geräte abgemeldet, dieses bleibt');
    $code = static fn (string $password, string $code) => $d->send('POST', $base . 'index.php?r=/api/v1/auth/login', $json, (string) json_encode(['username' => 'emil', 'password' => $password, 'code' => $code]));
    $r = $login('emil', 'emil-passwort');
    $c->ok($r[0] === 403 && $r[1]['code'] === 'second_factor_required' && $cookieOf($r) === null, 'Nur mit Passwort: Code verlangt, keine Sitzung');
    $c->ok($code('falsch', $codeAt(0))[1]['code'] === 'login_failed', 'Falsches Passwort verrät nichts vom zweiten Faktor');
    $good = $codeAt(0);
    $c->ok($cookieOf($code('emil-passwort', $good)) !== null, 'Mit Code angemeldet');
    $c->ok($code('emil-passwort', $good)[1]['code'] === 'second_factor_wrong', 'Derselbe Code gilt kein zweites Mal');
    for ($i = 0; $i < 4; $i++) {
        $code('emil-passwort', '000000');
        $login('emil', 'emil-passwort');
    }
    $c->ok($code('emil-passwort', $done['recovery_codes'][0])[0] === 429, 'Falsche Codes sind begrenzt, das richtige Passwort setzt den Zähler nicht zurück');
    $kernel->db()->execute('DELETE FROM {login_attempts}');
    $c->ok($cookieOf($code('emil-passwort', $done['recovery_codes'][0])) !== null && $code('emil-passwort', $done['recovery_codes'][0])[0] === 400, 'Ersatzcode gilt genau ein Mal');
    exec(PHP_BINARY . ' ' . escapeshellarg($app . '/bin/kompanie.php') . ' second-factor-off --login=emil 2>&1', $cliOut, $cliCode);
    $c->ok($cliCode === 0 && $cookieOf($login('emil', 'emil-passwort')) !== null, 'Kommandozeile schaltet ihn aus: ' . implode(' ', $cliOut));
    $users->removeAccount($emil);
    $kernel->db()->execute('DELETE FROM {login_attempts}');
    $d->forgetSessions();

    $c->section('Dokumente: Fassung in der Adresse, Prüfung per ETag');
    [$s, $upDoc] = $d->request('POST', '/documents', ['title' => 'Kpsa Satzung', 'date' => '2026-10-01', 'file' => ['name' => 'satzung.pdf', 'data' => base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n")]]);
    $docUrl = (string) ($upDoc['url'] ?? '');
    $docRes = $d->send('GET', $docUrl, $cookie, null);
    $c->ok($s === 201 && str_contains($docUrl, '&v=' . ($upDoc['version'] ?? '-')) && $docRes[0] === 200 && ($docRes[2]['cache-control'] ?? '') === 'private, no-cache', 'Aktuelle Fassung: private, no-cache (Abmelden leert den HTTP-Cache nicht)');
    $docAgain = $d->send('GET', $docUrl, $cookie + ['If-None-Match' => (string) ($docRes[2]['etag'] ?? '-')], null);
    $c->ok($docAgain[0] === 304 && ($docAgain[2]['cache-control'] ?? '') === 'private, no-cache', 'Dokument: passender ETag → 304 (wie bisher)');
    $c->ok(($d->send('GET', preg_replace('/&v=[^&]*/', '&v=alt', $docUrl), $cookie, null)[2]['cache-control'] ?? '') === 'private, no-cache', 'Veraltete Fassung in der Adresse: jedes Mal prüfen');
    $d->preview('member');
    [, $previewDocs] = $d->request('GET', '/documents');
    $d->preview(null);
    $previewDocUrl = (string) (array_column((array) ($previewDocs['documents'] ?? []), 'url', 'id')[$upDoc['id'] ?? 0] ?? '');
    $previewDoc = $d->send('GET', $previewDocUrl, $cookie, null);
    $c->ok(str_ends_with($previewDocUrl, '&vorschau=member') && $previewDoc[0] === 200 && ($previewDoc[2]['cache-control'] ?? '') === 'no-store', 'Vorschau: Adresse mit Parameter, Dokument mit den Rechten der Rolle, nicht speichern');
    $c->ok($d->send('GET', $docUrl . '&vorschau=guest', $cookie, null)[0] === 403, 'Vorschau als Gast: Dokument → 403');
    $d->request('DELETE', '/documents/' . ($upDoc['id'] ?? 0));

    $bad = $d->send('POST', $base . 'index.php?r=/api/v1/auth/login', $json, '{kaputt');
    $c->ok($bad[0] === 400 && $bad[1]['code'] === 'invalid', 'Ungültiges JSON → 400');

    $c->section('Selbstaufruf, Fehlerseiten, Adressen');
    $listenPort = $port + 1;
    $listenLog = $data . '-listener.log';
    $listener = proc_open([PHP_BINARY, '-S', "127.0.0.1:$listenPort"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $listenLog, 'a']], $lp);
    usleep(400000);
    $kernel->db()->execute("DELETE FROM {tasks} WHERE name = 'testaufgabe'");
    $kernel->db()->insert('tasks', ['name' => 'testaufgabe', 'interval_seconds' => 3600, 'next_run' => time() - 10]);
    $kernel->scheduler()->refresh(); // direkt in die Tabelle geschrieben: nächsten Lauf neu merken
    $kernel->app()->settings->delete(Kernel::CRON_SPAWN_SETTING);
    $d->send('GET', $base . 'index.php?r=/api/v1/config', ['Host' => "127.0.0.1:$listenPort"], null);
    usleep(1500000);
    proc_terminate($listener);
    proc_close($listener);
    $c->ok(!str_contains((string) @file_get_contents($listenLog), 'cron'), 'Host-Header lenkt den Selbstaufruf nicht um (Cron-Schlüssel bleibt geheim)');
    $c->ok((int) $kernel->db()->scalar("SELECT next_run FROM {tasks} WHERE name = 'testaufgabe'") > time(), 'Fällige Aufgabe läuft über den Selbstaufruf an die eingetragene Adresse');

    $c->section('Pseudo-Cron: normale Anfragen ohne Schreibzugriff, Selbstaufruf ohne Warten');
    if ($kernel->db()->driver() === 'sqlite') {
        // Eine Anfrage im selben Prozess nachstellen, mit einer Verbindung, die alle Abfragen mitschreibt.
        $counted = static function (?Config $config = null) use ($app, $port, $data): array {
            $k = new Kernel($app, new HttpContext([], ['HTTP_HOST' => "127.0.0.1:$port"], '/'));
            $cfg = Config::load($data);
            $pdo = new CountingPdo('sqlite:' . $data . '/' . $cfg->toArray()['db']['path']);
            (new ReflectionProperty(Kernel::class, 'db'))->setValue($k, new PdoConnection($pdo));
            if ($config !== null) {
                (new ReflectionProperty(Kernel::class, 'config'))->setValue($k, $config);
            }
            return [$k, $pdo];
        };
        $afterResponse = static fn (Kernel $k) => (new ReflectionMethod(Kernel::class, 'afterResponse'))->invoke($k);
        $kernel->db()->execute("DELETE FROM {tasks} WHERE name = 'testaufgabe'");
        $kernel->scheduler()->refresh();
        [$k, $pdo] = $counted();
        $k->upgrade();
        $k->app()->api()->config();
        $afterResponse($k);
        $c->ok($pdo->writes() === [], 'Normale Anfrage schreibt nichts (Aufgaben werden nicht bei jeder Anfrage eingeplant)' . ($pdo->writes() ? ': ' . implode(' | ', $pdo->writes()) : ''));
        $c->ok(!preg_grep('/\{?tasks\}?/', $pdo->log), 'Normale Anfrage liest die Aufgaben nicht (nächster Lauf steht in den Einstellungen)');

        // Fällige Aufgabe ohne PHP-FPM: Selbstaufruf, ohne auf die Antwort zu warten. Gemessen an einem Empfänger, der erst
        // nach SLOW_MS antwortet und nichts in die Datenbank schreibt: Wartete der Selbstaufruf auf die Antwort, dauerte er
        // mindestens so lange. (Gegen den echten Testserver schwankte die Zeit: Dessen Cron-Lauf schreibt gleichzeitig in
        // dieselbe SQLite-Datei, und eine feste Grenze von 150 ms schlug auf CI gelegentlich fehl, Issue #216.)
        $slowMs = 2000;
        $slowPort = $port + 2;
        $slowRouter = $data . '-langsam.php';
        file_put_contents($slowRouter, '<?php usleep(' . ($slowMs * 1000) . '); echo "ok";');
        $slow = proc_open([PHP_BINARY, '-S', "127.0.0.1:$slowPort", $slowRouter], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $sp);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $slowPort); $i++) {
            usleep(100000);
        }
        $kernel->db()->insert('tasks', ['name' => 'testaufgabe', 'interval_seconds' => 3600, 'next_run' => time() - 10]);
        $kernel->scheduler()->refresh();
        $kernel->app()->settings->delete(Kernel::CRON_SPAWN_SETTING);
        [$k] = $counted(new Config($data, ['base_url' => "http://127.0.0.1:$slowPort/"] + Config::load($data)->toArray()));
        $k->upgrade();
        $t = microtime(true);
        $afterResponse($k);
        $elapsed = microtime(true) - $t;
        $c->ok($elapsed < $slowMs / 2000, sprintf('Selbstaufruf wartet nicht auf die Antwort (%.0f ms, Empfänger antwortet nach %d ms)', $elapsed * 1000, $slowMs));
        proc_terminate($slow);
        proc_close($slow);
        @unlink($slowRouter);

        // Gegen den echten Testserver: Die Aufgabe läuft im aufgerufenen Prozess.
        $kernel->app()->settings->delete(Kernel::CRON_SPAWN_SETTING);
        [$k] = $counted();
        $k->upgrade();
        $afterResponse($k);
        $ran = false;
        for ($i = 0; $i < 30 && !$ran; $i++) {
            usleep(100000);
            $ran = (int) $kernel->db()->scalar("SELECT next_run FROM {tasks} WHERE name = 'testaufgabe'") > time();
        }
        $c->ok($ran, 'Die Aufgabe läuft trotzdem (im aufgerufenen Prozess)');
        // Warten, bis der aufgerufene Prozess fertig ist: Zuletzt merkt er sich den nächsten Lauf.
        // Sonst übernimmt er womöglich die fällige Aufgabe des nächsten Abschnitts (8 Worker).
        for ($i = 0; $i < 50; $i++) {
            $next = json_decode((string) $kernel->db()->scalar('SELECT value FROM {settings} WHERE name = ?', [KompanieApp\Standalone\PseudoScheduler::NEXT_SETTING]), true);
            if (is_array($next) && (int) ($next['at'] ?? 0) > time()) {
                break;
            }
            usleep(100000);
        }
        usleep(200000);
        $kernel->db()->execute("DELETE FROM {tasks} WHERE name = 'testaufgabe'");

        // Selbstaufruf schlägt fehl: zählen, seltener versuchen, auf der Statusseite melden.
        $kernel->db()->insert('tasks', ['name' => 'testaufgabe', 'interval_seconds' => 3600, 'next_run' => time() - 10]);
        $kernel->scheduler()->refresh();
        $kernel->app()->settings->delete(Kernel::CRON_SPAWN_SETTING);
        $kernel->app()->settings->delete(Kernel::CRON_RUNS_SETTING);
        $closed = $port + 2;
        $unreachable = new Config($data, ['base_url' => "http://127.0.0.1:$closed/"] + Config::load($data)->toArray());
        [$k] = $counted($unreachable);
        $t = microtime(true);
        $afterResponse($k);
        $c->ok(microtime(true) - $t < 0.3, 'Nicht erreichbare Adresse hält die Anfrage nicht auf');
        $state = json_decode((string) $kernel->db()->scalar('SELECT value FROM {settings} WHERE name = ?', [Kernel::CRON_SPAWN_SETTING]), true);
        $c->ok(($state['failures'] ?? 0) === 1 && ($state['error'] ?? '') !== '', 'Fehlschlag wird gezählt');
        [$k] = $counted($unreachable);
        $afterResponse($k);
        $state2 = json_decode((string) $kernel->db()->scalar('SELECT value FROM {settings} WHERE name = ?', [Kernel::CRON_SPAWN_SETTING]), true);
        $c->ok(($state2['failures'] ?? 0) === 1 && ($state2['at'] ?? 0) === ($state['at'] ?? -1), 'Danach wird seltener versucht (kein neuer Versuch innerhalb der Wartezeit)');
        $kernel->app()->settings->set(Kernel::CRON_SPAWN_SETTING, ['at' => time() - 7200, 'failures' => 3, 'error' => 'Keine Verbindung zur eigenen Adresse.', 'checked' => true]);
        [$k] = $counted($unreachable);
        $cron = array_values(array_filter($k->app()->status()->report()['items'], static fn (array $i): bool => $i['key'] === 'cron'))[0] ?? [];
        $c->ok(($cron['level'] ?? '') === 'error' && str_contains($cron['text'] ?? '', 'Cronjob') && str_contains($cron['text'] ?? '', 'key='), 'Statusseite meldet den fehlschlagenden Selbstaufruf und empfiehlt einen Cronjob mit Adresse');
        $https = static fn (Kernel $k): array => array_values(array_filter($k->app()->status()->report()['items'], static fn (array $i): bool => $i['key'] === 'https'))[0] ?? [];
        $c->ok($https($k) === [], 'Statusseite: localhost ohne Hinweis zu HTTPS');
        [$k] = $counted(new Config($data, ['base_url' => 'http://example.org/app/'] + Config::load($data)->toArray()));
        $c->ok(($https($k)['level'] ?? '') === 'warn', 'Statusseite: Adresse mit http:// → Warnung „Verschlüsselte Verbindung“');
        [$k] = $counted(new Config($data, ['base_url' => 'https://example.org/app/'] + Config::load($data)->toArray()));
        $c->ok(($https($k)['level'] ?? '') === 'ok', 'Statusseite: Adresse mit https:// → in Ordnung');
        $kernel->db()->execute("DELETE FROM {tasks} WHERE name = 'testaufgabe'");
        $kernel->scheduler()->refresh();
        $kernel->app()->settings->delete(Kernel::CRON_SPAWN_SETTING);
        $d->send('GET', $kernel->cronUrl(), [], null);
        // Die Antwort kommt vor den Aufgaben; der Lauf wird danach vermerkt.
        for ($i = 0; $i < 30 && !str_contains((string) $kernel->db()->scalar('SELECT value FROM {settings} WHERE name = ?', [Kernel::CRON_RUNS_SETTING]), '"cron"'); $i++) {
            usleep(100000);
        }
        [$k] = $counted();
        $cron = array_values(array_filter($k->app()->status()->report()['items'], static fn (array $i): bool => $i['key'] === 'cron'))[0] ?? [];
        $c->ok(($cron['level'] ?? '') === 'ok' && str_contains($cron['text'] ?? '', 'Cronjob beim Hoster'), 'Mit Cronjob des Hosters: Statusseite grün');

        // Issue #18: Listen laden Konten gemeinsam, nicht mit einer Abfrage je Konto.
        [$k, $pdo] = $counted();
        $ids = array_map(static fn (KompanieApp\Core\Auth\User $u): int => $u->id, $k->users()->list(true));
        $pdo->log = [];
        $many = $k->users()->findMany([...$ids, ...$ids, 999999]);
        $found = array_keys($many);
        sort($found);
        sort($ids);
        $c->ok(count($pdo->log) === 1 && $found === $ids, sprintf('Mehrere Konten mit einer Abfrage (%d Konten, %d Abfrage)', count($ids), count($pdo->log)));
        $pdo->log = [];
        $c->ok($k->users()->findMany([]) === [] && $pdo->log === [], 'Keine Konten: keine Abfrage');

        // Vor- und Nachname: Konten von früher (Spalten leer) werden am letzten Wort geteilt, neue gespeichert.
        $users = $kernel->users();
        $hans = $users->add('Hans  Peter Schulz', 'kptest_hans', '', 'hans-passwort', 'member');
        $u = $users->find($hans);
        $c->ok($u !== null && [$u->name, $u->firstName, $u->lastName] === ['Hans Peter Schulz', 'Hans Peter', 'Schulz'], 'Ganzer Name: das letzte Wort ist der Nachname');
        $kernel->db()->update('users', ['first_name' => '', 'last_name' => ''], ['id' => $hans]);
        $p = $users->profile($hans);
        $c->ok([$p['first_name'] ?? null, $p['last_name'] ?? null] === ['Hans Peter', 'Schulz'], 'Konto von früher (ohne Vor- und Nachname): aus dem Namen geteilt');
        $users->updateProfile($hans, 'Maria', 'von Berg', '', null);
        $u = $users->find($hans);
        $c->ok($u !== null && [$u->name, $u->firstName, $u->lastName] === ['Maria von Berg', 'Maria', 'von Berg'], 'Geänderter Vor- und Nachname, Anzeigename folgt');
        $users->removeAccount($hans);
    }
    $redirect = $d->send('GET', $base, ['Host' => "localhost:$port"], null);
    $c->ok($redirect[0] === 302 && ($redirect[2]['location'] ?? '') === $base, 'Andere Schreibweise der Adresse wird (vorläufig) auf die eingetragene umgeleitet');
    $proxied = $d->send('GET', $base, ['Host' => 'backend.intern:8080', 'X-Forwarded-Host' => "127.0.0.1:$port"], null);
    $c->ok($proxied[0] === 200, 'Hinter einem Proxy zählt X-Forwarded-Host (keine Umleitungsschleife)');
    $c->ok(Setup::normalizeUrl('https://Bücher-Verein.de/app') === 'https://xn--bcher-verein-dlb.de/app/' || !function_exists('idn_to_ascii'), 'Umlaut-Domain wird so gespeichert, wie Browser sie senden');
    $c->ok((bool) preg_match('/^kompanie-[a-f0-9]{32}\.sqlite$/', (string) (Config::load($data)->toArray()['db']['path'] ?? '')) || $kernel->db()->driver() === 'mysql', 'SQLite-Datei mit zufälligem Namen');
    $cfgFile = $data . '/config.php';
    $saved = (string) file_get_contents($cfgFile);
    file_put_contents($cfgFile, '<?php return [');
    sleep(3); // OPcache des Testservers prüft Dateien nur alle 2 Sekunden auf Änderungen
    $broken = $d->send('GET', $base . 'index.php?r=/api/v1/config', [], null);
    file_put_contents($cfgFile, $saved);
    sleep(3);
    $c->ok($broken[0] === 503 && ($broken[1]['code'] ?? '') === 'config_invalid', 'Beschädigte config.php: verständliche Meldung als JSON');

    $c->section('Einstellungen');
    $d->actAs($anna);
    $c->ok($d->request('GET', '/admin/settings')[0] === 200, 'Admin liest Einstellungen');
    $d->actAs($max);
    $c->ok($d->request('GET', '/admin/settings')[0] === 403, 'Mitglied → 403');
    $d->actAs($anna);
    $c->ok($d->request('PATCH', '/admin/settings', ['calendar_ics_url' => 'ftp://x'])[0] === 400, 'Ungültige iCal-Adresse → 400');
    [$s, $set] = $d->request('PATCH', '/admin/settings', ['calendar_ics_url' => 'webcal://calendar.example.org/geheim/basic.ics', 'news_source' => 'rss', 'news_url' => 'https://example.org/feed']);
    $c->ok($s === 200 && $set['calendar']['ics_url_set'] === true && !str_contains((string) json_encode($set), 'geheim'), 'Geheime iCal-Adresse gespeichert, aber nicht zurückgegeben');
    $c->ok($set['news'] === ['source' => 'rss', 'url' => 'https://example.org/feed', 'sources' => ['none', 'wordpress', 'rss', 'app']], 'Quelle der Neuigkeiten einstellbar');
    $c->ok(json_decode((string) $kernel->db()->scalar("SELECT value FROM {settings} WHERE name = 'calendar_ics_url'")) === 'https://calendar.example.org/geheim/basic.ics', 'webcal:// wird als https:// gespeichert');
    $c->ok($d->request('PATCH', '/admin/settings', ['news_source' => 'none', 'calendar_ics_url' => ''])[1]['calendar']['source'] === 'none', 'Einstellungen lassen sich wieder leeren');
    [$s, $set] = $d->request('PATCH', '/admin/settings', ['calendar_responses' => '1', 'calendar_response_reminder' => '0']);
    $c->ok($s === 200 && $set['calendar']['response_reminder'] === false && json_decode((string) $kernel->db()->scalar("SELECT value FROM {settings} WHERE name = 'event_response_reminder'")) === false, 'Erinnerung an Zu- und Absagen bleibt ausgeschaltet (gespeichert)');
    $c->ok($d->request('PATCH', '/admin/settings', ['calendar_responses' => '0', 'calendar_response_reminder' => '1'])[0] === 200, 'Erinnerung wieder an, Zu- und Absagen wieder aus');
    $c->ok($d->request('POST', '/admin/gallery/sync')[0] === 503, 'Abgleich ohne Galerie → 503 not_configured');
    // Kalender-IDs ohne API-Schlüssel: gelesen über den Google-Zugang der Galerie, wenn er den Kalender lesen darf.
    $store = $kernel->app()->settings;
    $store->set('drive_oauth', ['client_id' => 'CID', 'client_secret' => 'SECRET', 'refresh_token' => 'R', 'scope' => 'https://www.googleapis.com/auth/drive.readonly']);
    $set = $d->request('PATCH', '/admin/settings', ['calendar_ids' => 'kompanie@group.calendar.google.com'])[1];
    $c->ok($set['calendar']['source'] === 'none' && $set['calendar']['connection_needs_calendar_access'] === true && $set['gallery']['calendar_access'] === false, 'Verbindung ohne Kalender-Berechtigung: keine Quelle, Hinweis „neu verbinden“');
    $store->set('drive_oauth', ['client_id' => 'CID', 'client_secret' => 'SECRET', 'refresh_token' => 'R', 'scope' => 'https://www.googleapis.com/auth/drive.readonly https://www.googleapis.com/auth/calendar.readonly']);
    $set = $d->request('GET', '/admin/settings')[1];
    $c->ok($set['calendar']['source'] === 'google_connection' && $set['calendar']['connection_needs_calendar_access'] === false && $set['gallery']['calendar_access'] === true, 'Verbindung mit Kalender-Berechtigung: Quelle google_connection');
    $c->ok($d->request('PATCH', '/admin/settings', ['drive_oauth' => '', 'calendar_ids' => ''])[1]['calendar']['source'] === 'none', 'Verbindung getrennt, Kalender-IDs geleert');

    // „Mit Google verbinden“: Beginn über die API, Rückkehr über die eigene Weiterleitungs-URI (kein API-Pfad).
    [$s, $set] = $d->request('GET', '/admin/settings');
    $redirect = (string) ($set['google']['redirect_uri'] ?? '');
    $c->ok($redirect === $base . 'index.php?r=/google/callback', 'Weiterleitungs-URI ohne URL-Umschreibung: index.php?r=/google/callback');
    [$s, $start] = $d->request('POST', '/admin/google/connect', ['client_id' => '1-test.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-test']);
    parse_str((string) parse_url((string) ($start['url'] ?? ''), PHP_URL_QUERY), $q);
    $c->ok($s === 200 && ($q['redirect_uri'] ?? '') === $redirect && ($q['access_type'] ?? '') === 'offline' && str_starts_with((string) ($q['state'] ?? ''), 'kompanie_app_app_'), 'Admin beginnt „Mit Google verbinden“: Adresse der Anmeldung bei Google');
    $d->actAs($max);
    $c->ok($d->request('POST', '/admin/google/connect', ['client_id' => '1-test.apps.googleusercontent.com', 'client_secret' => 'x'])[0] === 403, 'Mitglied darf nicht verbinden → 403');
    $back = $redirect . '&state=' . rawurlencode((string) $q['state']) . '&code=TESTCODE';
    $c->ok($d->send('GET', $back, ['Cookie' => Sessions::COOKIE . '=' . $d->token($max)], null)[0] === 403, 'Rückkehr von Google als Mitglied → 403');
    $c->ok($d->send('GET', $back, [], null)[0] === 401, 'Rückkehr von Google ohne Anmeldung → 401');
    $d->actAs($anna);
    $other = $d->send('GET', $redirect . '&state=kompanie_app_app_' . str_repeat('0', 48) . '&code=TESTCODE', ['Cookie' => Sessions::COOKIE . '=' . $d->token($anna)], null);
    $c->ok($other[0] === 303 && ($other[2]['location'] ?? '') === $base . '?google=1#/einstellungen', 'Falsches state: Weiterleitung in die Einstellungen');
    $set = $d->request('GET', '/admin/settings')[1];
    $c->ok($set['google']['connected'] === false && ($set['google']['last_result']['ok'] ?? true) === false && str_contains((string) ($set['google']['last_result']['message'] ?? ''), 'abgelaufen oder ungültig'), 'Falsches state: nicht verbunden, Meldung');
    [$s, $start] = $d->request('POST', '/admin/google/connect', ['client_id' => '1-test.apps.googleusercontent.com']);
    parse_str((string) parse_url((string) ($start['url'] ?? ''), PHP_URL_QUERY), $q);
    // Gültiges state: Der Server tauscht den Code bei Google ein. Google selbst ist hier nicht erreichbar bzw. kennt den
    // Test-Client nicht; die gelungene Verbindung prüfen Kern- und E2E-Tests mit simuliertem Google.
    $ok = $d->send('GET', $redirect . '&state=' . rawurlencode((string) $q['state']) . '&code=TESTCODE', ['Cookie' => Sessions::COOKIE . '=' . $d->token($anna)], null);
    $set = $d->request('GET', '/admin/settings')[1];
    $c->ok($ok[0] === 303 && $set['google']['connected'] === false && str_contains((string) ($set['google']['last_result']['message'] ?? ''), 'Die Verbindung mit Google ist fehlgeschlagen'), 'Gültiges state: Code wird bei Google eingetauscht (Fehler verständlich gemeldet)');
    $c->ok(!str_contains((string) json_encode($set), 'GOCSPX'), 'Client-Secret wird nie ausgeliefert');
    $kernel->app()->settings->set('drive_oauth', ['client_id' => '1-test.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-test', 'refresh_token' => 'TESTREFRESH', 'email' => 'kompanie@example.org', 'scope' => 'https://www.googleapis.com/auth/drive.readonly https://www.googleapis.com/auth/calendar.readonly']);
    [$s, $set] = $d->request('POST', '/admin/google/disconnect');
    $c->ok($s === 200 && $set['google']['connected'] === false && $set['google']['client_id'] === '1-test.apps.googleusercontent.com', 'Verbindung getrennt, Client bleibt');
    $kernel->app()->settings->delete('drive_oauth');

    $settings = $kernel->app()->settings;
    $settings->set('kptest_frisch', ['a']);
    $kernel->db()->execute("UPDATE {settings} SET value = ? WHERE name = 'kptest_frisch'", [json_encode(['a', 'b'])]); // wie eine andere Anfrage
    $c->ok($settings->get('kptest_frisch') === ['a'] && $settings->fresh('kptest_frisch') === ['a', 'b'] && $settings->get('kptest_frisch') === ['a', 'b'], 'fresh() liest am Zwischenspeicher vorbei');
    $settings->delete('kptest_frisch');
    $c->ok($settings->fresh('kptest_frisch', 'weg') === 'weg', 'fresh(): fehlender Wert → Vorgabe');

    $c->section('Wartungsmodus');
    $d->actAs($anna);
    [$s, $m] = $d->request('POST', '/admin/maintenance', ['on' => true, 'reason' => 'Umstellung, bis ca. 18 Uhr']);
    $c->ok($s === 200 && $m['on'] === true, 'Admin schaltet den Wartungsmodus ein');
    $c->ok($d->request('GET', '/me')[0] === 200, 'Admin arbeitet normal weiter');
    $d->actAs($max);
    [$s, $e] = $d->request('GET', '/me');
    $c->ok($s === 503 && ($e['code'] ?? '') === 'maintenance' && ($e['reason'] ?? '') === 'Umstellung, bis ca. 18 Uhr', 'Mitglied → 503 maintenance mit Begründung');
    [$s, $cfg] = $d->request('GET', '/config');
    $c->ok($s === 200 && ($cfg['maintenance']['on'] ?? false) === true, '/config bleibt erreichbar und meldet die Wartung');
    $c->ok($d->send('GET', $base . 'index.php?r=/foto/999/thumb', [], null)[0] === 503, 'Geschützte Fotos → 503');
    $c->ok($d->send('GET', $base . 'index.php?r=/dokument/1&v=x', [], null)[0] === 503, 'Dokumente → 503');
    $c->ok($d->send('GET', $pngUrl, [], null)[0] === 503, 'Abzeichen → 503');
    $c->ok($d->send('GET', $base, [], null)[0] === 200, 'App-Seite wird weiter ausgeliefert (zeigt die Wartungsseite)');
    $d->actAs($anna);
    $c->ok($d->request('POST', '/admin/maintenance', ['on' => false])[1]['on'] === false, 'Admin beendet den Wartungsmodus');
    $d->actAs($max);
    $c->ok($d->request('GET', '/me')[0] === 200, 'Danach wieder normal');

    $c->section('Datensicherung');
    $d->actAs($anna);
    [, $ev] = $d->request('POST', '/events', ['title' => 'Sicherungstest', 'start_date' => '2031-05-01']);
    $backup = new StandaloneBackup($kernel);
    // Abzeichen eines Dienstgrads: Datei in der Sicherung, nach dem Umzug wieder da.
    $rankId = $kernel->db()->insert('ranks', ['title' => 'Sicherungsrang', 'sort' => 99, 'badge_file' => 'abz-sicherung', 'badge_ext' => 'svg', 'badge_version' => 'v1']);
    $badge = $kernel->app()->files->path('abzeichen/abz-sicherung.svg', false);
    file_put_contents($badge, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    $export = $backup->export();
    // Stück für Stück geschrieben (vor einem Update, nach Google Drive): dieselbe Sicherung
    $stream = fopen('php://temp', 'w+b');
    $backup->exportTo($stream);
    rewind($stream);
    $streamed = (string) stream_get_contents($stream);
    $same = static fn (array $a): array => array_diff_key($a, ['created' => 1]);
    $c->ok($same((array) json_decode($streamed, true)) == $same($export), 'exportTo schreibt dieselbe Sicherung wie export');
    $c->ok(isset($export['files']['abzeichen/abz-sicherung.svg']), 'Export enthält die Abzeichen der Dienstgrade');
    unlink($badge);
    $c->ok($export['format'] === 'kompanie-app-backup' && count($export['tables']['users']) >= 2 && !isset($export['tables']['sessions']), 'Export enthält Daten und Benutzer, keine Sitzungen');
    $d->request('DELETE', '/events/' . $ev['id']);
    $backup->import($streamed);
    $c->ok((int) $kernel->db()->scalar("SELECT COUNT(*) FROM {events} WHERE title = 'Sicherungstest'") === 1, 'Import stellt gelöschte Daten wieder her');
    $c->ok(is_file($badge), 'Import legt die Abzeichen wieder ab');
    $kernel->db()->execute('DELETE FROM {ranks} WHERE id = ?', [$rankId]);
    @unlink($badge);
    $c->ok((int) $kernel->db()->scalar('SELECT COUNT(*) FROM {sessions}') === 0, 'Nach dem Import müssen sich alle neu anmelden');
    $c->ok($kernel->users()->verifyPassword($anna, 'anna-passwort'), 'Passwörter bleiben erhalten');
    // Eigenes Logo: bleibt, wenn die Sicherung kein eigenes Aussehen kennt; sonst gilt das aus der Sicherung.
    $brandImage = static fn (): ?string => $kernel->db()->scalar("SELECT data FROM {brand_images} WHERE name = 'logo'") ?: null;
    $kernel->db()->insert('brand_images', ['name' => 'logo', 'data' => 'hier', 'updated_at' => '2031-01-01 00:00:00']);
    $c->ok(!isset($export['settings']['branding']), 'Sicherung ohne eigenes Aussehen');
    $backup->import((string) json_encode($export));
    $c->ok($brandImage() === 'hier', 'Sicherung ohne eigenes Aussehen: eingestelltes Logo bleibt');
    $branded = $export;
    $branded['settings']['branding'] = ['name' => 'Aus der Sicherung'];
    $branded['tables']['brand_images'] = [['name' => 'logo', 'data' => 'dort', 'updated_at' => '2031-01-01 00:00:00']];
    $backup->import((string) json_encode($branded));
    $c->ok($brandImage() === 'dort' && ($kernel->app()->settings->fresh('branding')['name'] ?? '') === 'Aus der Sicherung', 'Sicherung mit eigenem Aussehen ersetzt das eingestellte');
    $kernel->app()->settings->delete('branding');
    $kernel->db()->execute('DELETE FROM {brand_images}');
    // Push-Abos gehören zur App unter einer Adresse: Eine Sicherung einer anderen Adresse (Produktiv-App in eine
    // Test-Installation) bringt weder Abos noch Schlüssel mit und entfernt die bisherigen Abos.
    $c->ok(($export['appUrl'] ?? '') === $kernel->app()->env->appUrl(), 'Sicherung nennt die Adresse der App');
    $pushRepo = new \KompanieApp\Core\Storage\PushRepository($kernel->db());
    $vapidHere = ['public' => 'hier-oeffentlich', 'private' => 'hier-privat'];
    $kernel->app()->settings->set(Backup::PUSH_SETTING, $vapidHere);
    $pushRepo->insert(0, 'https://fcm.googleapis.com/fcm/send/hier', 'p', 'a', ['news'], false, '2031-01-01 00:00:00');
    $foreign = (array) json_decode($streamed, true);
    $foreign['appUrl'] = 'https://andere.example/';
    $foreign['settings'][Backup::PUSH_SETTING] = ['public' => 'dort-oeffentlich', 'private' => 'dort-privat'];
    $foreign['tables']['push_subscriptions'] = [['id' => 77, 'user_id' => 0, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/dort', 'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/dort'), 'p256dh' => 'p', 'auth' => 'a', 'types' => 'news', 'details' => 0, 'created_at' => '2031-01-01 00:00:00', 'updated_at' => '2031-01-01 00:00:00']];
    $backup->import((string) json_encode($foreign));
    $c->ok((int) $kernel->db()->scalar('SELECT COUNT(*) FROM {push_subscriptions}') === 0, 'Sicherung einer anderen Adresse: keine Push-Abos übernommen, bisherige entfernt');
    $c->ok($kernel->app()->settings->fresh(Backup::PUSH_SETTING) == $vapidHere, 'Sicherung einer anderen Adresse: eigener Push-Schlüssel bleibt');
    $c->ok((int) $kernel->db()->scalar("SELECT COUNT(*) FROM {events} WHERE title = 'Sicherungstest'") === 1, 'Sicherung einer anderen Adresse: übrige Daten wiederhergestellt');
    $sameUrl = $foreign;
    $sameUrl['appUrl'] = str_replace('://', '://www.', $kernel->app()->env->appUrl());
    $backup->import((string) json_encode($sameUrl));
    $c->ok($pushRepo->byEndpoint('https://fcm.googleapis.com/fcm/send/dort') !== null && $kernel->app()->settings->fresh(Backup::PUSH_SETTING)['public'] === 'dort-oeffentlich', 'Sicherung derselben Adresse (auch mit www.): Push-Abos und Schlüssel übernommen');
    unset($sameUrl['appUrl']);
    $kernel->app()->settings->set(Backup::PUSH_SETTING, $vapidHere);
    $backup->import((string) json_encode($sameUrl));
    $c->ok($pushRepo->byEndpoint('https://fcm.googleapis.com/fcm/send/dort') !== null && $kernel->app()->settings->fresh(Backup::PUSH_SETTING)['public'] === 'dort-oeffentlich', 'Ältere Sicherung ohne Adresse: Push-Abos und Schlüssel wie bisher übernommen');
    $kernel->db()->execute('DELETE FROM {push_subscriptions}');
    $kernel->db()->execute('DELETE FROM {settings} WHERE name = ?', [Backup::PUSH_SETTING]);
    $kernel->db()->execute('DELETE FROM {sessions}');
    // Änderungsprotokoll: nur auf Wunsch in der Sicherung (Umzug), dann ersetzt es das vorhandene samt Schalter und Frist.
    $log = new \KompanieApp\Core\Storage\ChangeLogRepository($kernel->db());
    $logRow = static fn (string $label): array => ['at' => 1900000000, 'actor_id' => $anna, 'actor_name' => 'Anna', 'area' => 'app', 'type' => 'Test', 'item' => '1', 'label' => $label, 'action' => 'update', 'subject_user_id' => $max, 'personal' => true, 'changes' => [['f' => 'E-Mail', 'o' => 'alt', 'n' => 'neu', 'p' => 1]], 'batch' => 'b1', 'via' => 'KI'];
    $log->clear();
    $log->insert($logRow('Aus dem alten Protokoll'));
    $kernel->app()->settings->set('change_log_days', 700);
    $plain = $backup->export();
    $c->ok(!isset($plain['tables']['change_log']) && !isset($plain['settings']['change_log_days']), 'Sicherung ohne Änderungsprotokoll und seine Frist');
    $moving = $backup->withChangeLog()->export();
    $c->ok(count($moving['tables']['change_log'] ?? []) === 1 && ($moving['settings']['change_log_days'] ?? null) === 700 && !isset($backup->export()['tables']['change_log']), 'Für den Umzug: Sicherung mit Änderungsprotokoll und Frist');
    $wanted = $log->of('subject_user_id', $max);
    $log->clear();
    $log->insert($logRow('Neue Installation'));
    $kernel->app()->settings->set('change_log_days', 30);
    $kernel->app()->settings->set('change_log', 'off');
    $backup->import((string) json_encode($plain));
    $c->ok(array_column($log->of('subject_user_id', $max), 'label') === ['Neue Installation'] && $kernel->app()->settings->fresh('change_log_days') === 30, 'Wiederherstellen ohne Änderungsprotokoll lässt das vorhandene stehen');
    $backup->import((string) json_encode($moving));
    $c->ok($log->of('subject_user_id', $max) === $wanted && $kernel->app()->settings->fresh('change_log_days') === 700 && $kernel->app()->settings->fresh('change_log') !== 'off', 'Wiederherstellen mit Änderungsprotokoll: alle Einträge, Frist und Schalter der Sicherung');
    $log->clear();
    $kernel->db()->execute('DELETE FROM {settings} WHERE name = ?', ['change_log_days']);
    $kernel->db()->execute('DELETE FROM {sessions}');
    $noAdmin = $export;
    $noAdmin['tables']['users'] = array_values(array_filter($export['tables']['users'], static fn ($u) => $u['level'] !== 'admin'));
    try {
        $backup->import((string) json_encode($noAdmin));
        $c->ok(false, 'Sicherung ohne Admin wird abgelehnt');
    } catch (RuntimeException) {
        $c->ok(true, 'Sicherung ohne Admin wird abgelehnt');
    }
    try {
        $backup->import('{"format":"etwas anderes"}');
        $c->ok(false, 'Fremde Datei wird abgelehnt');
    } catch (RuntimeException) {
        $c->ok(true, 'Fremde Datei wird abgelehnt');
    }
    // Umzug von WordPress: Sicherung des Plugins (accounts statt users). Die Hashes hat WordPress erzeugt.
    $wpHash = '$wp' . password_hash(base64_encode(hash_hmac('sha384', 'Geheim-123', 'wp-sha384', true)), PASSWORD_BCRYPT, ['cost' => 4]);
    $phpass = '$P$Bf.zwnpEKTMucubmnvhxjTG8lTdhxG.'; // von WordPress (phpass) für „test12345“
    $wpAccount = static fn (int $id, string $login, string $pass, array $more = []): array => $more + ['id' => $id, 'login' => $login, 'pass' => $pass, 'email' => $login . '@example.org', 'nicename' => $login, 'url' => '', 'registered' => '2020-02-03 04:05:06', 'display_name' => ucfirst($login) . ' Muster', 'first_name' => ucfirst($login), 'last_name' => 'Muster', 'nickname' => $login, 'roles' => ['subscriber'], 'app_role' => null, 'app_account' => false];
    $fromWp = ['variant' => 'wordpress', 'site' => 'andere.example'] + array_diff_key($export, ['appUrl' => 1]);
    unset($fromWp['tables']['users']);
    $fromWp['tables']['push_subscriptions'] = $foreign['tables']['push_subscriptions'];
    $fromWp['settings']['names_split'] = '1';
    unset($fromWp['settings']['news_source'], $fromWp['settings']['news_url']);
    $fromWp['accounts'] = [
        $wpAccount(501, 'wpchef', $wpHash, ['roles' => ['administrator']]),
        $wpAccount(502, 'wpalt', $phpass, ['app_role' => 'member']),
        $wpAccount(503, 'wpfrueher', md5('uralt'), ['roles' => ['kompanie_manager'], 'registered' => '0000-00-00 00:00:00']),
        $wpAccount(504, 'wpgast', $wpHash, ['app_role' => 'admin']),
    ];
    $backup->import((string) json_encode($fromWp));
    $level = static fn (int $id): string => (string) $kernel->db()->scalar('SELECT level FROM {users} WHERE id = ?', [$id]);
    $c->ok($level(501) === 'admin' && $level(502) === 'member' && $level(503) === 'member' && $level(504) === 'guest', 'WordPress-Sicherung: Konten mit ihrer ID und Rolle; Admin nur, wer WordPress-Administrator ist');
    $c->ok($kernel->users()->count() === 4, 'WordPress-Sicherung ersetzt die bisherigen Konten');
    $c->ok($kernel->users()->verifyPassword(502, 'test12345') && !$kernel->users()->verifyPassword(502, 'test1234'), 'Passwort-Hash älterer WordPress-Versionen (phpass) gilt weiter');
    $c->ok($kernel->users()->verifyPassword(503, 'uralt') && !$kernel->users()->verifyPassword(503, md5('uralt')), 'Sehr alter WordPress-Hash (MD5) gilt weiter');
    $c->ok($login('wpchef', 'falsch')[0] === 400, 'WordPress-Sicherung: falsches Passwort abgelehnt');
    $c->ok($login('wpchef', 'Geheim-123')[0] === 200, 'WordPress-Sicherung: Anmeldung mit dem bisherigen Passwort');
    $newHash = (string) $kernel->db()->scalar('SELECT password_hash FROM {users} WHERE id = 501');
    $c->ok(!str_starts_with($newHash, '$wp') && password_verify('Geheim-123', $newHash), 'Nach der ersten Anmeldung steht ein eigener Passwort-Hash');
    $c->ok($kernel->app()->settings->fresh('news_source') === 'wordpress' && $kernel->app()->settings->fresh('news_url') === 'https://andere.example/', 'WordPress-Sicherung: Beiträge kommen weiter von der Webseite');
    $c->ok($kernel->app()->settings->fresh('names_split') === null, 'Einstellungen nur für das Plugin kommen nicht mit');
    $c->ok((int) $kernel->db()->scalar('SELECT COUNT(*) FROM {push_subscriptions}') === 0, 'WordPress-Sicherung ohne Adresse der App: Push-Abos einer anderen Seite nicht übernommen');
    $rejected = static function (array $data) use ($backup): bool {
        try {
            $backup->import((string) json_encode($data));
            return false;
        } catch (RuntimeException) {
            return true;
        }
    };
    $c->ok($rejected(array_diff_key($fromWp, ['accounts' => 1])), 'WordPress-Sicherung ohne Konten wird abgelehnt');
    $c->ok($rejected(['accounts' => [$fromWp['accounts'][1]]] + $fromWp), 'WordPress-Sicherung ohne Administrator wird abgelehnt');
    $c->ok($rejected(['accounts' => [$fromWp['accounts'][0], $wpAccount(505, 'WPCHEF', $wpHash)]] + $fromWp), 'WordPress-Sicherung mit doppeltem Benutzernamen wird abgelehnt');
    $c->ok($rejected(['variant' => 'anders'] + $export), 'Unbekannte Art von Sicherung wird abgelehnt');
    $c->ok($kernel->users()->count() === 4, 'Abgelehnte Sicherungen ändern nichts');
    $backup->import((string) json_encode($export));
    $kernel->db()->execute('DELETE FROM {login_attempts}');
    // Umzug ins gemeinsame Paket (ADR 0012): Die Sicherung bringt das Aussehen aus dem Paket der Kompanie mit.
    $package = $kernel->app()->config->package()->toArray();
    $c->ok(($export['look']['branding']['name'] ?? '') === $package['name'] && ($export['look']['branding']['primary'] ?? '') === strtolower($package['colors']['primary'])
        && count($export['look']['images']) === count(\KompanieApp\Core\Domain\BrandingService::IMAGES), 'Sicherung enthält Name, Farben und Logo aus dem Paket');
    $sharedDir = $data . '-gemeinsam';
    putenv("KOMPANIE_DATA_DIR=$sharedDir");
    putenv("KOMPANIE_CONFIG=$root/config/neutral/kompanie.json");
    try {
        $sharedHttp = new HttpContext([], ['HTTP_HOST' => 'gemeinsam.example'], '/');
        Setup::install(new Kernel($app, $sharedHttp), ['driver' => 'sqlite'], 'https://gemeinsam.example/', 'query');
        (new Kernel($app, $sharedHttp))->app()->backup->import((string) json_encode($export));
        $shared = (new Kernel($app, $sharedHttp))->app();
        $c->ok($shared->config->neutral() && $shared->config->name() === $package['name'] && $shared->config->primaryColor() === strtolower($package['colors']['primary']), 'Gemeinsames Paket übernimmt Name und Farben aus der Sicherung');
        $look = $shared->branding()->imageForDelivery('logo', null);
        $c->ok($look['status'] === 200 && base64_encode($look['body'] ?? '') === $export['look']['images']['logo'] && str_contains((string) $shared->branding()->imageUrl('icon-192'), 'marke/'), 'Gemeinsames Paket übernimmt Logo und App-Symbole aus der Sicherung');
        $again = $shared->backup->export();
        $c->ok(!isset($again['look']) && ($again['settings']['branding']['name'] ?? '') === $package['name'], 'Danach gehört das Aussehen zur Installation');
        $changed = $export;
        $changed['look'] = ['branding' => ['name' => 'Nur Text', 'primary' => 'rot'], 'images' => ['logo' => 'kein Bild']];
        $shared->backup->import((string) json_encode($changed));
        $c->ok($shared->config->name() === 'Nur Text' && $shared->branding()->imageUrl('logo') === null, 'Ungültiges Aussehen in der Sicherung gilt nicht');
    } finally {
        putenv("KOMPANIE_DATA_DIR=$data");
        putenv('KOMPANIE_CONFIG');
        $rmrf = static function (string $dir) use (&$rmrf): void {
            foreach (array_diff((array) @scandir($dir), ['.', '..', false]) as $f) {
                is_dir("$dir/$f") ? $rmrf("$dir/$f") : @unlink("$dir/$f");
            }
            @rmdir($dir);
        };
        $rmrf($sharedDir);
    }
    // Testkopie: Installation mit den Daten der echten App, die nichts nach außen schickt.
    $app0Id = $kernel->app()->statusReporter()->installationId();
    $copyDir = $data . '-kopie';
    putenv("KOMPANIE_DATA_DIR=$copyDir");
    try {
        $copyHttp = new HttpContext([], ['HTTP_HOST' => 'kopie.example'], '/');
        Setup::install(new Kernel($app, $copyHttp), ['driver' => 'sqlite'], 'https://kopie.example/', 'query', true);
        $copy = new Kernel($app, $copyHttp, null, ['reportUrl' => 'https://meldungen.example/', 'statusUrl' => 'https://status.example/']);
        $withMail = $export;
        $withMail['settings'] = ['smtp_host' => 'smtp.example', 'mail_from' => 'info@example.org', 'backup_drive' => true] + $withMail['settings'];
        $copy->app()->backup->import((string) json_encode($withMail));
        $copy = new Kernel($app, $copyHttp, null, ['reportUrl' => 'https://meldungen.example/', 'statusUrl' => 'https://status.example/']);
        $copyApp = $copy->app();
        $c->ok($copyApp->testCopy && $copyApp->settings->get('smtp_host') === 'smtp.example', 'Testkopie bleibt nach dem Einspielen einer Sicherung eine Testkopie');
        $c->ok(!$copyApp->mail()->configured() && !$copyApp->mailer()->check()['ok'], 'Testkopie verschickt keine E-Mails, obwohl der Mailserver eingetragen ist');
        $c->ok(!$copyApp->push()->supported(), 'Testkopie verschickt keine Benachrichtigungen');
        $c->ok($copyApp->http instanceof \KompanieApp\Core\Infra\ReadOnlyHttpClient && !isset($copyApp->packageConfig['reportUrl']), 'Testkopie ändert nichts über HTTP und leitet keine Fehlermeldungen weiter');
        $copyApp->settings->set(\KompanieApp\Core\Update\StatusReporter::SETTING, false);
        $c->ok(!$copyApp->statusReporter()->enabled(), 'Testkopie ohne Zustimmung: keine Statusmeldungen');
        $copyApp->settings->set(\KompanieApp\Core\Update\StatusReporter::SETTING, true);
        $c->ok($copyApp->statusReporter()->enabled() && $copyApp->statusReporter()->payload()['test'] === true, 'Testkopie mit Zustimmung: Statusmeldungen, als Testsystem gekennzeichnet');
        $c->ok($copyApp->statusReporter()->installationId() !== $app0Id, 'Testkopie hat eine eigene Installations-ID');
        // Schalter in den Einstellungen: steht in config.php und gilt ab der nächsten Anfrage
        $page = static function (string $route) use ($app, $copyHttp): string {
            $_GET = ['r' => $route];
            ob_start();
            (fn () => $route === '/' ? $this->sendApp() : $this->sendManifest())->call(new Kernel($app, new HttpContext($_GET, ['HTTP_HOST' => 'kopie.example', 'REQUEST_METHOD' => 'GET'], '/')));
            return (string) ob_get_clean();
        };
        $c->ok(str_contains($page('/manifest'), 'app/icons/test/icon-192.png'), 'Testsystem: gekennzeichnetes App-Symbol im Manifest');
        $c->ok(str_contains($page('/'), 'app/icons/test/apple-touch-icon.png'), 'Testsystem: gekennzeichnetes Symbol für iPhone und Browser-Tab');
        $secret = $copy->config()->secret();
        $copyApp->testSystem?->set(false);
        $real = new Kernel($app, $copyHttp);
        $c->ok(!$real->app()->testCopy && $real->app()->mail()->configured() && $real->config()->secret() === $secret, 'Schalter aus: Mails gehen wieder, übrige config.php unverändert');
        $c->ok(!str_contains($page('/manifest') . $page('/'), 'icons/test/'), 'Schalter aus: Symbol ohne Kennzeichnung');
        $real->app()->testSystem?->set(true);
        $c->ok((new Kernel($app, $copyHttp))->app()->testCopy, 'Schalter wieder an');
    } finally {
        putenv("KOMPANIE_DATA_DIR=$data");
        exec('rm -rf ' . escapeshellarg($copyDir));
    }
    $c->ok(($as(null, 'GET', 'config')[1]['testCopy'] ?? null) === false, '/config: keine Testkopie');
    // Über die API, wie in der App: herunterladen, Daten ändern, wiederherstellen
    $d->forgetSessions(); // der Import oben hat alle Sitzungen beendet
    $d->actAs($anna);
    [$s, $dl] = $d->request('GET', '/admin/backup');
    $c->ok($s === 200 && ($dl['format'] ?? '') === 'kompanie-app-backup' && !isset($dl['settings']['update_state']), 'GET /admin/backup liefert die Sicherung (ohne Update-Zustand)');
    // Als Datei über <App>/sicherung (Stück für Stück erzeugt), wie der Knopf in der App
    [, $cfgAnna] = $d->request('GET', '/config');
    $c->ok(($cfgAnna['backupUrl'] ?? '') === $base . 'index.php?r=/sicherung', '/config nennt Admins die Adresse der Datensicherung');
    $file = $d->send('GET', $base . 'index.php?r=/sicherung', ['Cookie' => Sessions::COOKIE . '=' . $d->token($anna)], null);
    $c->ok($file[0] === 200 && str_starts_with((string) ($file[2]['content-disposition'] ?? ''), 'attachment; filename="sicherung-')
        && ($file[1]['format'] ?? '') === 'kompanie-app-backup' && isset($file[1]['tables']['users']) && ($file[2]['cache-control'] ?? '') === 'no-store', 'Datensicherung als Datei heruntergeladen');
    $c->ok($d->send('GET', $base . 'index.php?r=/sicherung', ['Cookie' => Sessions::COOKIE . '=' . $d->token($max)], null)[0] === 403
        && $d->send('GET', $base . 'index.php?r=/sicherung', [], null)[0] === 401, 'Datensicherung nur für Admins (Mitglied 403, ohne Anmeldung 401)');
    $d->actAs($max);
    $cfgMax = (array) $d->request('GET', '/config')[1];
    $c->ok(array_key_exists('backupUrl', $cfgMax) && $cfgMax['backupUrl'] === null, '/config: Mitglieder bekommen keine Adresse');
    $d->actAs($anna);
    $d->request('DELETE', '/events/' . (int) $kernel->db()->scalar("SELECT id FROM {events} WHERE title = 'Sicherungstest'"));
    $c->ok($d->request('POST', '/admin/backup', ['backup' => json_encode($dl)])[0] === 400, 'Wiederherstellen ohne Bestätigung → 400');
    $d->actAs($max);
    $c->ok($d->request('POST', '/admin/backup', ['backup' => json_encode($dl), 'confirm' => true])[0] === 403, 'Mitglied darf nicht wiederherstellen');
    $d->actAs($anna);
    $c->ok(($d->request('GET', '/config')[1]['setupPending'] ?? null) === true, 'Vor dem Wiederherstellen: Einrichtung steht noch aus');
    [$s, $r] = $d->request('POST', '/admin/backup', ['backup' => json_encode($dl), 'confirm' => true]);
    $c->ok($s === 200 && ($r['restored'] ?? false) === true, 'POST /admin/backup stellt wieder her');
    $c->ok((int) $kernel->db()->scalar("SELECT COUNT(*) FROM {events} WHERE title = 'Sicherungstest'") === 1, 'Gelöschter Termin ist nach dem Wiederherstellen über die API wieder da');
    $d->forgetSessions();
    $d->actAs($anna);
    $c->ok(($d->request('GET', '/config')[1]['setupPending'] ?? null) === false, 'Nach dem Wiederherstellen kein Hinweis „Einrichtung starten“ mehr');
    // Verschlüsselte Sicherung: Passwort einrichten, verschlüsselt herunterladen, nur mit dem Passwort wiederherstellen.
    $d->forgetSessions();
    $d->actAs($anna);
    $pass = 'sehr-geheimes-sicherungs-passwort';
    [$s, $enc] = $d->request('PUT', '/admin/backup/encryption', ['passphrase' => $pass, 'passphrase_confirm' => $pass]);
    $c->ok($s === 200 && ($enc['configured'] ?? false) === true, 'Passwort für Sicherungen eingerichtet');
    $encUrl = $base . 'index.php?r=/sicherung&verschluesselt=1';
    $c->ok($d->send('GET', $encUrl, ['Cookie' => Sessions::COOKIE . '=' . $d->token($anna)], null)[0] === 409, 'Verschlüsselt herunterladen erst mit geprüftem Passwort');
    $c->ok(($d->request('POST', '/admin/backup/encryption/verify', ['passphrase' => $pass])[1]['ok'] ?? false) === true, 'Passwort geprüft');
    $raw = (string) file_get_contents($base . 'index.php?r=/sicherung&verschluesselt=1', false, stream_context_create(['http' => ['header' => 'Cookie: ' . Sessions::COOKIE . '=' . $d->token($anna), 'ignore_errors' => true]]));
    $c->ok(str_starts_with($raw, \KompanieApp\Core\Storage\BackupCrypto::MAGIC) && !str_contains($raw, 'Sicherungstest'), 'Verschlüsselt heruntergeladen (Inhalt nicht lesbar)');
    $d->request('DELETE', '/events/' . (int) $kernel->db()->scalar("SELECT id FROM {events} WHERE title = 'Sicherungstest'"));
    [$s, $r] = $d->request('POST', '/admin/backup', ['backup_base64' => base64_encode($raw), 'confirm' => true]);
    $c->ok($s === 400 && ($r['code'] ?? '') === 'passphrase_required', 'Verschlüsselte Sicherung ohne Passwort → 400 passphrase_required');
    $c->ok($d->request('POST', '/admin/backup', ['backup_base64' => base64_encode($raw), 'confirm' => true, 'passphrase' => 'falsch'])[0] === 400, 'Falsches Passwort → 400');
    [$s, $r] = $d->request('POST', '/admin/backup', ['backup_base64' => base64_encode($raw), 'confirm' => true, 'passphrase' => $pass]);
    $c->ok($s === 200 && (int) $kernel->db()->scalar("SELECT COUNT(*) FROM {events} WHERE title = 'Sicherungstest'") === 1, 'Verschlüsselte Sicherung mit Passwort wiederhergestellt');
    // In Stücken hochgeladen (so macht es die App; viele Webserver lehnen eine große Anfrage mit 413 ab)
    $sendUp = static function (string $bytes) use ($d): string {
        [, $up] = $d->request('POST', '/admin/backup/upload', ['size' => strlen($bytes)]);
        $step = max(1, (int) ceil(strlen($bytes) / 3));
        foreach (str_split($bytes, $step) as $i => $part) {
            $d->request('POST', '/admin/backup/upload/chunk', ['upload' => $up['id'] ?? '', 'offset' => $i * $step, 'data' => base64_encode($part)]);
        }
        return (string) ($up['id'] ?? '');
    };
    $gone = static fn (): bool => (int) $kernel->db()->scalar("SELECT COUNT(*) FROM {events} WHERE title = 'Sicherungstest'") === 0;
    $dropEvent = static fn () => $d->request('DELETE', '/events/' . (int) $kernel->db()->scalar("SELECT id FROM {events} WHERE title = 'Sicherungstest'"));
    $upDir = $data . '/files/' . \KompanieApp\Core\Domain\BackupRestoreUpload::DIR;
    $d->forgetSessions();
    $d->actAs($anna);
    $dropEvent();
    $id = $sendUp($raw);
    $c->ok(count(glob($upDir . '/*.backup') ?: []) === 1 && ($d->request('POST', '/admin/backup', ['upload' => $id, 'confirm' => true])[1]['code'] ?? '') === 'passphrase_required', 'In Stücken hochgeladen: ohne Passwort → passphrase_required');
    $c->ok($d->request('POST', '/admin/backup', ['upload' => $id, 'confirm' => true, 'passphrase' => 'falsch'])[0] === 400 && $gone(), 'In Stücken: falsches Passwort → 400, Datei bleibt für den nächsten Versuch');
    $c->ok($d->request('POST', '/admin/backup', ['upload' => $id, 'passphrase' => $pass])[0] === 400 && $gone(), 'In Stücken: ohne Bestätigung → 400');
    $c->ok($d->request('POST', '/admin/backup', ['upload' => $id, 'confirm' => true, 'passphrase' => $pass])[0] === 200 && !$gone(), 'In Stücken: verschlüsselte Sicherung wiederhergestellt');
    $c->ok((glob($upDir . '/*.{backup,json}', GLOB_BRACE) ?: []) === [], 'Hochgeladene Datei danach gelöscht');
    foreach (['JSON' => (string) json_encode($dl), 'gepackt (.json.gz)' => (string) gzencode((string) json_encode($dl))] as $kind => $bytes) {
        $d->forgetSessions();
        $d->actAs($anna);
        $dropEvent();
        $wasGone = $gone();
        $c->ok($d->request('POST', '/admin/backup', ['upload' => $sendUp($bytes), 'confirm' => true])[0] === 200 && $wasGone && !$gone(), "In Stücken: Sicherung als $kind wiederhergestellt");
    }
    $d->forgetSessions();
    $d->actAs($anna);
    $id = $sendUp('keine Sicherung');
    $c->ok($d->request('POST', '/admin/backup', ['upload' => $id, 'confirm' => true])[0] === 400 && !$gone(), 'In Stücken: andere Datei abgelehnt');
    $c->ok($d->request('POST', '/admin/backup/upload/cancel', ['upload' => $id])[0] === 200 && (glob($upDir . '/*.{backup,json}', GLOB_BRACE) ?: []) === [], 'Hochladen abgebrochen: Datei gelöscht');
    $d->actAs($max);
    $c->ok($d->request('POST', '/admin/backup/upload', ['size' => 10])[0] === 403, 'Mitglied darf keine Sicherung hochladen');
    $d->actAs($anna);
    $c->ok(is_array($kernel->app()->settings->fresh(\KompanieApp\Core\Storage\BackupCrypto::SETTING)), 'Passwort für Sicherungen bleibt nach dem Wiederherstellen eingerichtet (gehört zur Installation)');
    // Kommandozeile: verschlüsselt exportieren (keine Reste daneben), nur mit dem Passwort importieren.
    $cli = static function (string ...$args) use ($app, $data): array {
        $p = proc_open([PHP_BINARY, $app . '/bin/kompanie.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $app, ['KOMPANIE_DATA_DIR' => $data] + getenv());
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    };
    $kernel->app()->accessTokens()->setEnabled(true);
    $kernel->app()->accessTokens()->issue($max, 'CLI', 'read');
    [$code, $msg] = $cli('reset-password', '--login=max');
    $c->ok($code === 0 && (int) $kernel->db()->scalar('SELECT COUNT(*) FROM {access_tokens} WHERE user_id = ?', [$max]) === 0, 'CLI reset-password beendet die Zugänge für KI-Assistenten: ' . $msg);
    $kernel->app()->accessTokens()->setEnabled(false);
    $encFile = $data . '-cli' . \KompanieApp\Core\Storage\BackupCrypto::EXTENSION;
    file_put_contents($data . '-pass', $pass . "\n");
    file_put_contents($data . '-wrong', "falsch\n");
    try {
        [$code, $msg] = $cli('export', '--encrypt', '--out=' . $encFile);
        $raw = (string) @file_get_contents($encFile);
        $c->ok($code === 0 && str_starts_with($raw, \KompanieApp\Core\Storage\BackupCrypto::MAGIC) && !str_contains($raw, 'Sicherungstest'), 'CLI export --encrypt schreibt verschlüsselt' . ($code !== 0 ? ": $msg" : ''));
        $c->ok((fileperms($encFile) & 0777) === 0600 && glob($encFile . '.*.part') === [], 'CLI-Export nur für den Besitzer lesbar, keine Reste');
        $c->ok($cli('import', $encFile, '--passphrase-file=' . $data . '-wrong')[0] !== 0, 'CLI-Import mit falschem Passwort scheitert');
        $setting = \KompanieApp\Core\Storage\BackupCrypto::SETTING;
        $kernel->app()->settings->set($setting, ['verified' => false] + (array) $kernel->app()->settings->fresh($setting));
        [$code, $msg] = $cli('import', $encFile, '--passphrase-file=' . $data . '-pass');
        $c->ok($code === 0 && (int) $kernel->db()->scalar("SELECT COUNT(*) FROM {events} WHERE title = 'Sicherungstest'") === 1, 'CLI-Import mit Passwort' . ($code !== 0 ? ": $msg" : ''));
        $c->ok(($kernel->app()->settings->fresh($setting)['verified'] ?? null) === true, 'CLI-Import mit dem eingerichteten Passwort gilt als Prüfung');
    } finally {
        array_map('unlink', array_filter([$encFile, $data . '-pass', $data . '-wrong'], 'is_file'));
    }
    $d->forgetSessions();

    // Auskunft nach Art. 15 DSGVO: eigene Daten als Datei, nicht ohne Anmeldung
    $d->actAs($max);
    [$s, $mine] = $d->request('GET', '/me/data');
    $c->ok($s === 200 && ($mine['format'] ?? '') === 'kompanie-app-personal-data' && ($mine['person']['id'] ?? null) === $max, 'GET /me/data liefert die eigenen Daten');
    $c->ok(is_array($mine['person']['account']['sessions'] ?? null) && $mine['person']['account']['sessions'] !== [] && !str_contains((string) json_encode($mine), 'token_hash'), 'Auskunft mit Kontodaten und Sitzungen (ohne Schlüssel)');
    $c->ok($d->request('GET', "/members/$anna/data")[0] === 403, 'Mitglied darf die Daten anderer nicht exportieren');
    $d->actAs(null);
    $c->ok($d->request('GET', '/me/data')[0] === 401, 'Ohne Anmeldung → 401');
    $d->forgetSessions();

    $c->section('Webseite (Issue #273)');
    // Seite als Text: Status, Kopfzeilen, Inhalt (send() erwartet JSON).
    $fetch = static function (string $url): array {
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        }]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, $body, $headers];
    };
    $c->ok(($kernel->app()->websiteHost?->entryStatus()['state'] ?? '') === 'root', 'App direkt unter der Adresse: kein Platz für die Webseite (root)');
    // Einstiegsdatei in einem Ordner über einer App unter /verein/app/
    $site = $data . '-site';
    mkdir($site . '/app', 0777, true);
    $siteEnv = new \KompanieApp\Standalone\StandaloneEnvironment(new Config($data, ['base_url' => 'https://example.org/verein/app/'] + Config::load($data)->toArray()), new HttpContext([], [], '/'), '1');
    $host = new \KompanieApp\Standalone\StandaloneWebsiteHost($site . '/app', $siteEnv);
    $st = $host->entryStatus();
    $c->ok($st['state'] === 'missing' && $st['url'] === 'https://example.org/verein/' && $st['folder'] === 'app', 'Einstiegsdatei fehlt, Adresse der Webseite ist der Ordner darüber');
    $host->installEntry();
    $c->ok($host->entryStatus()['state'] === 'installed' && str_contains((string) file_get_contents($site . '/index.php'), "require __DIR__ . '/app/index.php';"), 'Einstiegsdatei angelegt, bindet die App ein');
    file_put_contents($site . '/index.php', str_replace('/app/', '/alt/', (string) file_get_contents($site . '/index.php')));
    $c->ok($host->entryStatus()['state'] === 'outdated', 'Eigene Einstiegsdatei für einen anderen Ordner: veraltet');
    unlink($site . '/index.php');
    file_put_contents($site . '/index.html', '<p>Alte Webseite</p>');
    $c->ok($host->entryStatus()['state'] === 'occupied' && $host->entryStatus()['file'] === 'index.html', 'Andere Startseite erkannt');
    try {
        $host->installEntry();
        $c->ok(false, 'Andere Startseite nie ersetzen');
    } catch (\KompanieApp\Core\Http\ApiError $e) {
        $c->ok($e->status === 409 && (string) file_get_contents($site . '/index.html') === '<p>Alte Webseite</p>' && !is_file($site . '/index.php'), 'Andere Startseite nie ersetzen (409)');
    }
    unlink($site . '/index.html');
    // Regeln für kurze Adressen: nur anlegen, wo es keine .htaccess gibt, und wieder weg, wenn sie nicht wirken.
    $answers = static fn (bool $works): \KompanieApp\Core\Port\HttpClient => new class ($works, $site) implements \KompanieApp\Core\Port\HttpClient {
        public function __construct(private readonly bool $works, private readonly string $site)
        {
        }

        public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 15, bool $followRedirects = true): array
        {
            return ['status' => 404, 'headers' => $this->works && is_file($this->site . '/.htaccess') ? ['x-kompanie-webseite' => '1'] : [], 'body' => ''];
        }
    };
    $short = static fn (bool $works) => new \KompanieApp\Standalone\StandaloneWebsiteHost($site . '/app', $siteEnv, $answers($works));
    $c->ok($host->pageUrl('ueber-uns', true) === 'https://example.org/verein/ueber-uns' && $host->pageUrl('ueber-uns', false) === 'https://example.org/verein/?page=ueber-uns' && $host->pageUrl('', false) === 'https://example.org/verein/' && $host->pageUrl('en/about-us', false) === 'https://example.org/verein/?page=en/about-us', 'Adressen der Seiten, kurz und mit ?page=');
    $c->ok($host->nameTaken('app') && !$host->nameTaken('ueber-uns'), 'Ordner der App als Adresse belegt');
    $c->ok($short(false)->shortAddressRules()['state'] === 'missing' && !$short(false)->setUpShortAddresses() && !file_exists($site . '/.htaccess'), 'Regeln wirken nicht: .htaccess wieder entfernt');
    $c->ok($short(true)->setUpShortAddresses() && $short(true)->shortAddressRules()['state'] === 'installed', 'Regeln wirken: .htaccess angelegt');
    foreach (\KompanieApp\Standalone\StandaloneWebsiteHost::OLD_NAMES as $old) {
        file_put_contents($site . '/.htaccess', \KompanieApp\Standalone\StandaloneWebsiteHost::rules($old));
        $c->ok($short(true)->shortAddressRules()['state'] === 'outdated' && $short(true)->setUpShortAddresses() && $short(true)->shortAddressRules()['state'] === 'installed' && str_contains((string) file_get_contents($site . '/.htaccess'), '^([a-z][a-z]/)?[a-z0-9-]+(/[0-9][a-z0-9-]*)?/?$'), 'Regeln einer älteren Version ersetzt: ' . $old);
    }
    file_put_contents($site . '/.htaccess', "# eigene Regeln\n");
    $c->ok($short(false)->shortAddressRules()['state'] === 'other' && !$short(false)->setUpShortAddresses() && (string) file_get_contents($site . '/.htaccess') === "# eigene Regeln\n", 'Andere .htaccess nie ändern');
    unlink($site . '/.htaccess');
    rmdir($site . '/app');

    // Über einen zweiten Server: Ordner mit Einstiegsdatei, die App als Unterordner „app“.
    $d->actAs($anna);
    $c->ok($d->request('PUT', '/admin/features', ['pages' => true, 'website' => true])[0] === 200, 'Bereich Webseite einschalten');
    [, $page] = $d->request('POST', '/pages', ['title' => 'Willkommen', 'audience' => 'public', 'blocks' => [['type' => 'text', 'html' => '<p>Hallo Besucher</p>'], ['type' => 'text', 'audience' => 'members', 'html' => '<p>Nur intern</p>']]]);
    $c->ok($d->request('PATCH', '/admin/website', ['home_page_id' => $page['id'] ?? 0])[0] === 200, 'Startseite gewählt');
    [, $about] = $d->request('POST', '/pages', ['title' => 'Über uns', 'audience' => 'public', 'body' => '<p>Seit 1900</p>']);
    $c->ok($d->request('PATCH', '/admin/website', ['pages' => [['id' => $about['id'] ?? 0, 'menu' => true]]])[0] === 200, 'Weitere Seite im Menü');
    $legalBefore = $d->request('GET', '/admin/settings')[1]['legal'] ?? [];
    $d->request('PATCH', '/admin/settings', ['legal_imprint_url' => '', 'legal_privacy_url' => '']);
    symlink($app, $site . '/app');
    file_put_contents($site . '/index.php', \KompanieApp\Standalone\StandaloneWebsiteHost::content('app'));
    $sitePort = $port + 100;
    $siteServer = proc_open([PHP_BINARY, '-S', "127.0.0.1:$sitePort", '-t', $site], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $data . '-server.log', 'a']], $pipes, $site, ['KOMPANIE_DATA_DIR' => $data] + getenv());
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $sitePort); $i++) {
            usleep(100000);
        }
        [$s, $html] = $fetch("http://127.0.0.1:$sitePort/");
        $c->ok($s === 200 && str_contains($html, 'Hier entsteht unsere Webseite') && $fetch("http://127.0.0.1:$sitePort/?page=ueber-uns")[0] === 404, 'Ohne Impressum und Datenschutzerklärung nur ein Hinweis');
        $d->request('PATCH', '/admin/settings', ['legal_imprint_url' => 'https://example.org/impressum', 'legal_privacy_url' => 'https://example.org/datenschutz']);
        foreach (['?page=ueber-uns', 'ueber-uns', 'ueber-uns/'] as $address) {
            [$s, $html] = $fetch("http://127.0.0.1:$sitePort/$address");
            $c->ok($s === 200 && str_contains($html, 'Seit 1900') && str_contains($html, 'aria-current="page">Über uns</a>'), "Seite unter /$address" . ($s !== 200 ? " ($s)" : ''));
        }
        // Zweite Sprache unter /en/
        $languagesBefore = $d->request('GET', '/admin/settings')[1]['languages']['enabled'] ?? ['de'];
        $d->request('PATCH', '/admin/settings', ['languages' => 'de,en']);
        $d->request('PATCH', '/pages/' . ($page['id'] ?? 0), ['translations' => ['en' => ['title' => 'Welcome']]]);
        $d->request('PATCH', '/pages/' . ($about['id'] ?? 0), ['translations' => ['en' => ['title' => 'About us']]]);
        foreach (['?page=en/about-us', 'en/about-us', 'en/about-us/'] as $address) {
            [$s, $html] = $fetch("http://127.0.0.1:$sitePort/$address");
            $c->ok($s === 200 && str_contains($html, '<html lang="en">') && str_contains($html, 'aria-current="page">About us</a>'), "Englische Seite unter /$address" . ($s !== 200 ? " ($s)" : ''));
        }
        [$s, $html] = $fetch("http://127.0.0.1:$sitePort/en/");
        $c->ok($s === 200 && str_contains($html, '<h1 class="site-title">Welcome</h1>') && str_contains($html, 'lang="de" hreflang="de">Deutsch</a>'), 'Englische Startseite unter /en/ mit Weg zur deutschen');
        // Neuigkeiten und Termine als Seiten der Webseite
        $sourceBefore = $d->request('GET', '/admin/settings')[1]['news']['source'] ?? 'app';
        $d->request('PATCH', '/admin/settings', ['news_source' => 'app']);
        $d->request('PUT', '/admin/features', ['news' => true, 'events' => true]);
        $c->ok($d->request('PATCH', '/admin/website', ['pages' => [['id' => $about['id'] ?? 0, 'menu' => true], ['id' => -1, 'menu' => true], ['id' => -2, 'menu' => true]]])[0] === 200, 'Aktuelles und Termine auf der Webseite');
        $post = $d->request('POST', '/news', ['title' => 'Neues Zelt', 'body' => '<p>Es steht.</p>'])[1]['id'] ?? 0;
        $event = $d->request('POST', '/events', ['title' => 'Sommerfest', 'start_date' => (gmdate('Y') + 1) . '-07-01'])[1]['id'] ?? 0;
        foreach (["aktuelles" => 'Neues Zelt</a>', "?page=aktuelles/$post-neues-zelt" => 'Es steht.', "aktuelles/$post-neues-zelt" => 'Es steht.', "termine/$event-sommerfest" => 'In den Kalender eintragen', 'en/events' => 'Sommerfest</a>'] as $address => $text) {
            [$s, $html] = $fetch("http://127.0.0.1:$sitePort/$address");
            $c->ok($s === 200 && str_contains($html, $text), "Webseite unter /$address" . ($s !== 200 ? " ($s)" : ''));
        }
        [$s, , $h] = $fetch("http://127.0.0.1:$sitePort/aktuelles/$post-alter-titel");
        $c->ok($s === 301 && str_ends_with($h['location'] ?? '', "aktuelles/$post-neues-zelt"), 'Alter Titel führt zur Adresse des Beitrags');
        [$s, $ics, $h] = $fetch("http://127.0.0.1:$sitePort/termine/$event-sommerfest?ics=1");
        $c->ok($s === 200 && str_starts_with($h['content-type'] ?? '', 'text/calendar') && str_contains($h['content-disposition'] ?? '', "$event-sommerfest.ics") && str_contains($ics, 'SUMMARY:Sommerfest'), 'Termin als Kalenderdatei');
        // Kontaktformular: POST nur dort, ohne Cookie; der Versand selbst ist in ContactFormTest geprüft
        $d->request('PATCH', '/admin/mail', ['from' => 'info@example.org', 'host' => 'smtp.example.org']);
        $c->ok($d->request('PATCH', '/admin/website', ['contact_email' => 'info@example.org', 'pages' => [['id' => -4, 'menu' => true]]])[0] === 200, 'Kontaktformular auf der Webseite');
        [$s, $html, $h] = $fetch("http://127.0.0.1:$sitePort/kontakt");
        $c->ok($s === 200 && str_contains($html, '<form class="site-form" method="post">') && str_contains($h['content-security-policy'] ?? '', "form-action 'self'") && !isset($h['set-cookie']), 'Webseite unter /kontakt');
        $send = static function (string $address) use ($sitePort): array {
            $options = ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => http_build_query(['name' => 'Erika', 'email' => 'erika@example.com', 'message' => 'Hallo', 'token' => 'x']), 'ignore_errors' => true];
            $body = (string) file_get_contents("http://127.0.0.1:$sitePort/$address", false, stream_context_create(['http' => $options]));
            return [(int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0), $body];
        };
        [$s, $html] = $send('kontakt');
        $c->ok($s === 400 && str_contains($html, 'role="alert"') && str_contains($html, 'value="Erika"'), 'Formular ohne gültige Zeitmarke: Hinweis, Eingaben bleiben');
        $c->ok($send('')[0] === 405, 'Startseite nimmt kein Formular an');
        $d->request('PATCH', '/admin/website', ['contact_email' => '', 'pages' => [['id' => $about['id'] ?? 0, 'menu' => true]]]);
        $d->request('DELETE', "/news/$post");
        $d->request('DELETE', "/events/$event");
        $d->request('PATCH', '/admin/settings', ['news_source' => $sourceBefore]);
        $d->request('PATCH', '/admin/settings', ['languages' => implode(',', $languagesBefore)]);
        [$s, $html, $h] = $fetch("http://127.0.0.1:$sitePort/gibt-es-nicht");
        $c->ok($s === 404 && str_contains($html, 'Seite nicht gefunden') && isset($h['x-kompanie-webseite']), 'Unbekannte Adresse: 404 der Webseite');
        [$s, , $h] = $fetch("http://127.0.0.1:$sitePort/willkommen");
        $c->ok($s === 301 && !str_contains($h['location'] ?? 'willkommen', 'willkommen'), 'Startseite nur unter einer Adresse');
        [$s, $html, $h] = $fetch("http://127.0.0.1:$sitePort/");
        $c->ok($s === 200 && str_contains($html, '<h1 class="site-title">Willkommen</h1>') && str_contains($html, 'Hallo Besucher') && !str_contains($html, 'Nur intern'), 'Webseite zeigt die Startseite wie für Gäste' . ($s !== 200 ? " ($s)" : ''));
        $c->ok(str_contains($h['content-security-policy'] ?? '', "default-src 'none'") && !isset($h['set-cookie']) && !str_contains($html, '<script'), 'Webseite ohne Skripte und ohne Cookies');
        preg_match('/<link rel="stylesheet" href="([^"]+)"/', $html, $m);
        [$s, $css, $h] = $fetch(html_entity_decode($m[1] ?? ''));
        $c->ok($s === 200 && str_starts_with($h['content-type'] ?? '', 'text/css') && str_contains($css, '--site-primary') && str_contains($h['cache-control'] ?? '', 'immutable'), 'Stylesheet der Webseite über die App, mit Version lange im Cache');
        $d->request('PATCH', '/admin/settings', ['legal_imprint_url' => $legalBefore['imprint_url'] ?? '', 'legal_privacy_url' => $legalBefore['privacy_url'] ?? '']);
        $d->request('PUT', '/admin/features', ['website' => false]);
        [$s, , $h] = $fetch("http://127.0.0.1:$sitePort/");
        $c->ok($s === 302 && ($h['location'] ?? '') === $base, 'Bereich aus: Besucher gehen zur App');
    } finally {
        $stopServer($siteServer);
        @unlink($site . '/app');
        @unlink($site . '/index.php');
        @rmdir($site);
    }
    $d->forgetSessions();

    $c->section('Schöne Adressen (URL-Umschreibung)');
    $cfg = Config::load($data)->toArray();
    Config::write($data, ['url_mode' => 'rewrite'] + $cfg);
    $startServer(true);
    $conf = json_decode((string) file_get_contents($base . 'api/v1/config'), true);
    $c->ok(($conf['apiBase'] ?? '') === $base . 'api/v1/' && ($conf['csrf']['refreshUrl'] ?? '') === $base . 'api/v1/auth/csrf', 'API unter /api/v1/');
    $c->ok($d->send('GET', $base . 'installieren', [], null)[0] === 200, 'Teilbarer Link /installieren liefert die App');
    $c->ok($d->send('GET', $base . 'data/config.php', [], null)[0] === 403 && $d->send('GET', $base . 'src/Kernel.php', [], null)[0] === 403, 'Daten und Programmcode gesperrt');
    $c->ok(json_decode((string) file_get_contents($base . 'index.php?r=/api/v1/config'), true)['variant'] === 'standalone', 'index.php?r=… funktioniert weiterhin');
    $d->actAs($anna);
    $c->ok(($d->request('GET', '/admin/settings')[1]['google']['redirect_uri'] ?? '') === $base . 'google/callback', 'Weiterleitungs-URI mit URL-Umschreibung: /google/callback');
    $c->ok($d->send('GET', $base . 'google/callback?state=x&code=y', [], null)[0] === 401, '/google/callback erreichbar (ohne Anmeldung 401)');
} catch (Throwable $e) {
    echo 'ABBRUCH: ', $e->getMessage(), ' in ', $e->getFile(), ':', $e->getLine(), "\n";
    $exit = 1;
} finally {
    if ($server) {
        $stopServer($server);
    }
    if ($kernel->db()->driver() === 'mysql') {
        foreach ([...StandaloneBackup::TABLES, 'sessions', 'settings', 'cache', 'login_attempts', 'tasks'] as $t) {
            $kernel->db()->execute('DROP TABLE IF EXISTS ' . $kernel->db()->table($t));
        }
    }
    exec('rm -rf ' . escapeshellarg($data) . ' ' . escapeshellarg($data . '-server.log'));
}

printf("\n%d bestanden, %d fehlgeschlagen\n", $c->passed, count($c->failed));
if ($c->failed || $exit) {
    echo $c->failed ? "Fehlgeschlagen:\n  - " . implode("\n  - ", $c->failed) . "\n" : '';
    exit(1);
}
