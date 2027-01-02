<?php
/**
 * Prüfungen für tests/verbindung/run-tests.sh (startet die beiden Server und setzt WP_URL, APP_URL, WP_PATH, WP_CLI).
 * Exit-Code 1, wenn ein Test fehlschlägt.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/adapters/standalone/autoload.php';
require $root . '/tests/contract/Checks.php';
require __DIR__ . '/Browser.php';

use KompanieApp\Contract\Checks;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Standalone\Config;
use KompanieApp\Standalone\HttpContext;
use KompanieApp\Standalone\Kernel;
use KompanieApp\Standalone\Setup;
use KompanieApp\Verbindung\Browser;

$c = new Checks(true);
$wpUrl = (string) getenv('WP_URL');
$appUrl = (string) getenv('APP_URL');
$app = $root . '/adapters/standalone';

/** Eigener Prozess mit frischem Zustand, wie eine Anfrage */
$wp = static function (string $php) use ($wpUrl): string {
    $cmd = [PHP_BINARY, (string) getenv('WP_CLI'), '--allow-root', '--path=' . getenv('WP_PATH'), '--url=' . $wpUrl, 'eval', $php];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    if (proc_close($p) !== 0) {
        throw new RuntimeException("wp eval: $out $err");
    }
    return trim($out);
};
$kernel = new Kernel($app, new HttpContext([], ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost'], '/app/'));
$db = $kernel->db();
$row = static fn (string $login): ?array => $db->selectOne('SELECT * FROM {users} WHERE login = ?', [$login]);
$message = static function (string $url, string $key, string $to, string $action, array $data, array $change = []): array {
    $body = (string) json_encode($change + ['to' => $to, 'action' => $action, 'time' => time(), 'nonce' => bin2hex(random_bytes(16)), 'data' => $data]);
    $send = static fn (): array => (new Browser())->open('POST', $url, $body, ['Content-Type: application/json', 'X-Kompanie-Signature: ' . hash_hmac('sha256', $body, $key)]);
    return [$send(), $send];
};

$c->section('Vorbereitung');
Setup::createAdmin($kernel, 'Anna Admin', 'anna', 'anna@example.com', 'anna-passwort');
// Dieselbe Person mit gleichem Benutzernamen und gleicher Adresse: wird zugeordnet, nicht doppelt angelegt.
$kernel->users()->create('Max', 'Muster', 'max', 'max@example.com', 'altes-passwort', Roles::MEMBER);
// Gleicher Benutzername, andere Adresse: eine andere Person, wird nicht überschrieben.
$kernel->users()->create('Otto', 'App', 'otto', 'otto@example.com', 'altes-passwort', Roles::MEMBER);
$wp('foreach ([["max","max@example.com","Max Muster"],["mia","mia@example.com","Mia Musterfrau"],["otto","otto@example.org","Otto Web"],["rita","rita@example.com","Rita Redaktion"]] as [$l,$e,$n]) {
    $id = wp_insert_user(["user_login" => $l, "user_email" => $e, "display_name" => $n, "user_pass" => "$l-passwort", "role" => $l === "rita" ? "editor" : "subscriber"]);
    if ($l === "mia") { update_user_option($id, "kompanie_app_role", "member", false); update_user_option($id, "kompanie_app_account", "1", false); }
}');
$anna = new Browser();
$c->ok($anna->api('POST', '/auth/login', ['username' => 'anna', 'password' => 'anna-passwort'])[0] === 200, 'Vor dem Verbinden meldet die App selbst an');

$c->section('Verbinden');
$code = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$app/bin/kompanie.php") . ' wordpress-code 2>/dev/null'));
$c->ok(str_starts_with($code, 'kompanie1.'), 'Code auf der Kommandozeile');
$old = $code;
$status = $anna->api('GET', '/admin/wordpress')[1];
$c->ok($status['available'] === true && $status['connected'] === false && is_string($status['plugin']), 'Einstellungen der App: noch nicht verbunden, Plugin zum Herunterladen');
$c->ok(str_starts_with($anna->open('GET', $status['plugin'])[1], 'PK') && (new Browser())->open('GET', $status['plugin'])[0] === 404, 'Herunterladen geht nur angemeldet');
$code = (string) ($anna->api('POST', '/admin/wordpress/code', [])[1]['code'] ?? '');
$c->ok(str_starts_with($code, 'kompanie1.') && $code !== $old, 'Code in den Einstellungen der App');
$pair = static fn (string $code): string => $wp('try { KompanieVerbindung\Link::pair(' . var_export($code, true) . '); echo "ok"; } catch (RuntimeException $e) { echo $e->getMessage(); }');
$c->ok(str_contains($pair('unsinn'), 'kein gültiger Code'), 'Unsinn statt Code → verständliche Meldung');
$c->ok(str_contains($pair($old), 'nicht angenommen'), 'Ein neuer Code macht den vorigen ungültig');
$c->ok($pair($code) === 'ok', 'Mit dem Code verbunden');
$c->ok($anna->api('GET', '/admin/wordpress')[1]['site'] === $wpUrl . '/', 'Die App zeigt die verbundene Webseite');
$c->ok(str_contains($pair($code), 'nicht angenommen'), 'Derselbe Code gilt kein zweites Mal');
if ($c->failed !== []) {
    exit(1); // Ohne Verbindung sagen die übrigen Prüfungen nichts.
}
$link = json_decode($wp('echo wp_json_encode(KompanieVerbindung\Link::current());'), true);
$key = (string) ($link['key'] ?? '');
$c->ok(($link['app'] ?? '') === $appUrl, 'Das Plugin kennt die Adresse der App');
$c->ok($wp('echo KompanieVerbindung\Queue::syncAll() ? "ok" : "nein";') === 'ok', 'Alle Konten abgeglichen');
$c->ok(($row('max')['external_id'] ?? null) !== null && $row('max')['level'] === Roles::MEMBER, 'Gleicher Benutzername und gleiche E-Mail → zugeordnet, Rolle der App bleibt');
$c->ok($row('mia') !== null && $row('mia')['level'] === Roles::MEMBER, 'Neues Konto übernommen, Rolle aus dem früheren Plugin');
$c->ok(($row('otto')['external_id'] ?? null) === null && $row('otto')['name'] === 'Otto App', 'Gleicher Benutzername, andere E-Mail → nicht überschrieben');
$c->ok(count(json_decode($wp('echo wp_json_encode(get_option("kompanie_verbindung_stand"));'), true)['skipped'] ?? []) === 1, 'Das Plugin nennt das übersprungene Konto');
$c->ok(($row('admin')['level'] ?? '') === Roles::ADMIN, 'Administrator der Webseite ist Admin der App');
$c->ok(($row('rita')['level'] ?? '') === Roles::GUEST, 'Redakteurin ohne Rolle in der App ist Gast');

$c->section('Anmelden über die Webseite');
$c->ok($anna->api('GET', '/config')[1]['auth']['mode'] === 'redirect', 'Die App leitet zur Webseite weiter');
$c->ok((new Browser())->api('POST', '/auth/login', ['username' => 'max', 'password' => 'altes-passwort'])[0] >= 400, 'Mit einem Passwort der App geht es nicht mehr');
$loginUrl = static fn (Browser $b): string => (string) $b->api('GET', '/config')[1]['auth']['loginUrl'];
$me = static fn (Browser $b): ?string => ($r = $b->api('GET', '/me'))[0] === 200 ? (string) ($r[1]['username'] ?? $r[1]['login'] ?? $r[1]['name'] ?? '?') : null;
$mia = new Browser();
$mia->signIn($loginUrl($mia), 'mia', 'falsch');
$c->ok($me($mia) === null, 'Falsches Passwort → nicht angemeldet');
$mia->signIn($loginUrl($mia), 'mia', 'mia-passwort');
$c->ok($me($mia) !== null && str_starts_with($mia->trail[0], $appUrl), 'Nach der Anmeldung auf der Webseite in der App angemeldet');
$sessions = static fn (string $login): array => $db->select('SELECT s.* FROM {sessions} s JOIN {users} u ON u.id = s.user_id WHERE u.login = ?', [$login]);
$c->ok(count($sessions('mia')) === 1 && strlen((string) $sessions('mia')[0]['external_session']) === 64, 'Sitzung der App gehört zur Sitzung der Webseite');
$again = new Browser();
$again->cookies[$wpUrl] = $mia->cookies[$wpUrl];
$again->open('GET', $loginUrl($again));
$c->ok($me($again) !== null, 'Schon auf der Webseite angemeldet → ohne Eingabe in der App');
// Einmalcode eines anderen Browsers: ohne den passenden Zufallswert im Cookie wertlos
$victim = new Browser();
$attacker = new Browser();
$attacker->cookies[$wpUrl] = $mia->cookies[$wpUrl];
$attacker->open('GET', $loginUrl($attacker), null, [], false);
$state = $attacker->cookies[preg_replace('#^(https?://[^/]+).*$#', '$1', $appUrl)]['kompanie_login_state'] ?? '';
$attacker->open('GET', $wpUrl . '/?kompanie-verbindung=anmelden&state=' . $state, null, [], false);
$stolen = $wp('$id = get_user_by("login", "mia")->ID; echo KompanieVerbindung\Login::issue($id, "x", ' . var_export($state, true) . ', true, ' . var_export($appUrl, true) . ');');
$victim->open('GET', $stolen);
$c->ok($me($victim) === null, 'Fremder Einmalcode meldet niemanden an');
$attacker->open('GET', $stolen);
$c->ok($me($attacker) === null, 'Einmalcode ohne gültige Sitzung auf der Webseite gilt nicht');

$c->section('Zurück in die App');
$late = new Browser();
$late->cookies[$wpUrl] = $mia->cookies[$wpUrl];
$late->open('GET', $wpUrl . '/?kompanie-verbindung=anmelden&state=' . str_repeat('a', 64));
$c->ok(str_ends_with($late->url, '?anmeldung=fehlgeschlagen') && $me($late) === null, 'Zufallswert passt nicht → Hinweis statt still ohne Anmeldung');
$late->open('GET', $loginUrl($late));
$late->open('GET', $appUrl . '?r=/wordpress/zurueck&code=' . str_repeat('b', 64) . '&state=' . str_repeat('a', 64));
$c->ok($late->url === $appUrl && $me($late) !== null, 'Alte Adresse, aber schon angemeldet → kein Hinweis');
/** „Passwort vergessen“ für Rolf: $request fordert an, $open öffnet den Link aus der Mail und meldet sich mit dem neuen Passwort an. */
$wp('wp_insert_user(["user_login" => "rolf", "user_email" => "rolf@example.com", "user_pass" => "rolf-passwort", "role" => "subscriber"]);');
$reset = static function (Browser $request, Browser $open, string $password) use ($wp, $wpUrl): void {
    $html = $request->open('GET', $wpUrl . '/wp-login.php?action=lostpassword')[1];
    $request->submit($html, '//form[@name="lostpasswordform"]', ['user_login' => 'rolf']);
    $key = $wp('echo get_option("test_reset_key");');
    $html = $open->open('GET', $wpUrl . '/wp-login.php?action=rp&login=rolf&key=' . $key)[1];
    $open->submit($html, '//form[@name="resetpassform"]', ['pass1' => $password, 'pass2' => $password]);
    $open->signIn($wpUrl . '/wp-login.php', 'rolf', $password);
};
$mu = getenv('WP_PATH') . '/wp-content/mu-plugins/anmeldung-test.php';
$keep = '<?php add_action("retrieve_password_key", static function ($l, $k) { update_option("test_reset_key", $k); }, 10, 2); add_filter("pre_wp_mail", "__return_true");';
file_put_contents($mu, $keep);
$rolf = new Browser();
$rolf->open('GET', $loginUrl($rolf));
$reset($rolf, $rolf, 'rolf-Neu-1-passwort');
$c->ok($me($rolf) !== null, 'In der App begonnen, Passwort vergessen, neu angemeldet → in der App angemeldet');
[$ios, $mail] = [new Browser(), new Browser()];
$ios->open('GET', $loginUrl($ios));
$reset($ios, $mail, 'rolf-Neu-2-passwort');
$c->ok($me($mail) !== null, 'Link aus der Mail in einem anderen Browser → auch dort in die App');
$web = new Browser();
$reset($web, $web, 'rolf-Neu-3-passwort');
$c->ok(str_starts_with($web->url, $wpUrl) && $me($web) === null, 'Auf der Webseite begonnen → bleibt auf der Webseite');
$news = new Browser();
$news->open('GET', $loginUrl($news));
$news->signIn($wpUrl . '/wp-login.php?redirect_to=' . rawurlencode($wpUrl . '/wp-admin/profile.php'), 'rolf', 'rolf-Neu-3-passwort');
$c->ok(str_ends_with($news->url, '/wp-admin/profile.php'), 'Ausdrücklich verlangtes Ziel auf der Webseite bleibt');
$backend = new Browser();
$backend->open('GET', $loginUrl($backend));
$form = ['log' => 'rolf', 'pwd' => 'rolf-Neu-3-passwort', 'redirect_to' => $wpUrl . '/wp-admin/'];
$backend->open('POST', $wpUrl . '/wp-login.php', $form, ['Referer: ' . $wpUrl . '/wp-login.php?redirect_to=' . rawurlencode($wpUrl . '/wp-admin/')]);
$c->ok(str_starts_with($backend->url, $wpUrl . '/wp-admin/'), 'Auch die Übersicht des Backends, wenn sie in der Adresse steht');
file_put_contents($mu, $keep . ' add_action("plugins_loaded", static fn () => add_filter("login_redirect", static fn () => home_url("/"), PHP_INT_MAX));');
$other = new Browser();
$other->signIn($loginUrl($other), 'rolf', 'rolf-Neu-3-passwort');
$c->ok($me($other) !== null, 'Ein Plugin, das nach der Anmeldung umleitet, lenkt nicht an der App vorbei');
unlink($mu);

$c->section('Änderungen auf der Webseite');
$wp('wp_update_user(["ID" => get_user_by("login", "mia")->ID, "display_name" => "Mia Neu", "user_email" => "mia.neu@example.com"]);');
$c->ok($row('mia')['name'] === 'Mia Neu' && $row('mia')['email'] === 'mia.neu@example.com', 'Name und E-Mail kommen sofort in die App');
$wp('wp_insert_user(["user_login" => "neu", "user_email" => "neu@example.com", "user_pass" => "neu-passwort", "role" => "subscriber"]);');
$c->ok(($row('neu')['level'] ?? '') === Roles::GUEST, 'Neuer Benutzer ist als Gast in der App');
$wp('get_user_by("login", "max")->set_role("administrator");');
$c->ok($row('max')['level'] === Roles::ADMIN, 'Zum Administrator gemacht → Admin der App');
$wp('get_user_by("login", "max")->set_role("subscriber");');
$c->ok($row('max')['level'] === Roles::MEMBER, 'Kein Administrator mehr → wieder die eigene Rolle');
$wp('require_once ABSPATH . "wp-admin/includes/user.php"; wp_delete_user(get_user_by("login", "neu")->ID);');
$c->ok($row('neu') === null, 'Gelöschter Benutzer ist auch in der App weg');
$c->ok($me($mia) !== null, 'Mia ist noch angemeldet');
$wp('reset_password(get_user_by("login", "mia"), "mia-neues-passwort");');
$c->ok($me($mia) === null && $me($again) === null, 'Passwort auf der Webseite geändert → in der App überall abgemeldet');

$c->section('Änderungen in der App');
$admin = new Browser();
$admin->signIn($loginUrl($admin), 'admin', 'admin-pass');
$c->ok($me($admin) !== null, 'Admin angemeldet');
[$s, $created] = $admin->api('POST', '/users', ['name' => 'Karl Kern', 'username' => 'karl', 'email' => 'karl@example.com', 'level' => 'member']);
$c->ok($s < 300 && $row('karl') !== null && $row('karl')['external_id'] !== null, 'In der App angelegt → Konto der Webseite');
$user = static fn (string $login): array => (array) json_decode($wp('$u = get_user_by("login", ' . var_export($login, true) . '); echo $u ? wp_json_encode(["id" => $u->ID, "email" => $u->user_email, "name" => $u->display_name, "roles" => $u->roles, "role" => get_user_option("kompanie_app_role", $u->ID), "account" => get_user_option("kompanie_app_account", $u->ID)]) : "[]";'), true);
$karl = $user('karl');
$c->ok(($karl['roles'] ?? []) === ['kompanie_member'] && ($karl['role'] ?? '') === 'member' && ($karl['account'] ?? '') === '1', 'Auf der Webseite Mitglied wie mit dem früheren Plugin, Rolle der App vermerkt');
$password = (string) ($created['password'] ?? $created['users'][0]['password'] ?? '');
$karlB = new Browser();
$karlB->signIn($loginUrl($karlB), 'karl', $password);
$c->ok($password !== '' && $me($karlB) !== null, 'Das Startpasswort aus der App gilt auf der Webseite');
$c->ok($karlB->api('POST', '/me/password', ['current_password' => 'falsch', 'new_password' => 'karl-neues-passwort'])[0] === 400, 'Falsches bisheriges Passwort → abgelehnt');
$c->ok($karlB->api('POST', '/me/password', ['current_password' => $password, 'new_password' => 'karl-neues-passwort'])[0] === 200, 'Eigenes Passwort in der App geändert');
$c->ok($wp('echo wp_check_password("karl-neues-passwort", get_user_by("login", "karl")->user_pass) ? "ja" : "nein";') === 'ja', 'Es gilt auf der Webseite');
$c->ok($me($karlB) !== null, 'Auf diesem Gerät in der App angemeldet geblieben');

$c->section('Rechte an Konten der Webseite');
$api = $wpUrl . '/?rest_route=/kompanie-verbindung/v1/nachricht';
$rita = $user('rita');
$max = $user('max');
$byRight = ['actor' => $max['id'], 'system' => false, 'app_right' => true];
$answer = static fn (array $r): array => (array) json_decode($r[0][1], true);
$c->ok(($answer($message($api, $key, 'wordpress', 'account_password', ['id' => $rita['id'], 'password' => 'uebernommen'] + $byRight))['ok'] ?? null) === false, 'Passwort einer Redakteurin: nur mit dem Recht auf der Webseite');
$c->ok(($answer($message($api, $key, 'wordpress', 'account_role', ['id' => 1, 'role' => 'guest'] + $byRight))['ok'] ?? null) === false, 'Rolle eines Administrators ist nicht änderbar');
$c->ok(($answer($message($api, $key, 'wordpress', 'account_password', ['id' => $karl['id'], 'password' => 'von-max-gesetzt'] + $byRight))['ok'] ?? null) === true, 'Konto der Kompanie: mit dem Recht in der App');
$c->ok(($answer($message($api, $key, 'wordpress', 'account_password', ['id' => $karl['id'], 'password' => 'x'] + ['app_right' => false] + $byRight))['ok'] ?? null) === false, 'Ohne Recht → abgelehnt');

$c->section('Beiträge der Webseite als News');
$kernel->app()->features()->update(['news' => true]);
$admin = new Browser();
$admin->signIn($loginUrl($admin), 'admin', 'admin-pass');
$c->ok(($admin->api('GET', '/admin/settings')[1]['news']['source'] ?? '') === 'site', 'Nach dem Verbinden kommen die News aus den Beiträgen der Webseite');
$titles = static fn (Browser $b): array => array_column($b->api('GET', '/news')[1], 'title');
$c->ok($titles($karlB) !== [] && !in_array('Neues Zelt & mehr', $titles($karlB), true), 'Karl sieht die Beiträge');
$post = (int) $wp('echo wp_insert_post(["post_title" => "Neues Zelt & mehr", "post_content" => "<p>Es <b>steht</b>.</p>", "post_status" => "publish"]);');
$c->ok(in_array('Neues Zelt & mehr', $titles($karlB), true), 'Ein neuer Beitrag ist sofort da, trotz Zwischenspeicher');
$item = $karlB->api('GET', "/news/$post");
$c->ok($item[0] === 200 && str_contains((string) $item[1]['content'], '<b>steht</b>') && !isset($item[1]['edit_url']), 'Mit Inhalt, ohne Bearbeiten');
$wp("wp_update_post(['ID' => $post, 'post_password' => 'geheim']);");
$c->ok($karlB->api('GET', "/news/$post")[0] === 404, 'Mit Kennwort geschützt → nicht in der App');
$wp("wp_update_post(['ID' => $post, 'post_password' => '']);");
$canWrite = static fn (): string => $wp('$id = get_user_by("login", "karl")->ID; delete_user_option($id, "kompanie_verbindung_news"); echo (user_can($id, "edit_others_posts") ? "Beiträge" : "-") . (user_can($id, "edit_pages") ? " Seiten" : "");');
$c->ok(($karlB->api('GET', '/config')[1]['newsEditorUrl'] ?? null) === null && $canWrite() === '-', 'Ohne das Recht kein Editor');
$editorRole = array_key_first(array_filter($kernel->app()->roles()->all(), static fn (array $r): bool => in_array('manage_news', $r['capabilities'] ?? [], true) && !in_array('manage_settings', $r['capabilities'] ?? [], true)));
$c->ok(is_string($editorRole), 'Die Standardrolle „News verwalten“ gibt es');
$kernel->app()->users->setRole((int) $row('karl')['id'], (string) $editorRole);
$editor = $karlB->api('GET', '/config')[1]['newsEditorUrl'] ?? null;
$c->ok(is_string($editor) && $canWrite() === 'Beiträge', 'Mit dem Recht: Editor in der App, Beiträge auf der Webseite, keine Seiten');
$wp('delete_user_option(get_user_by("login", "karl")->ID, "kompanie_verbindung_news");');
$karlB->signIn($loginUrl($karlB), 'karl', 'von-max-gesetzt');
$c->ok(str_contains($karlB->open('GET', (string) $editor)[1], 'post_title') || str_contains($karlB->open('GET', (string) $editor)[1], 'block-editor'), 'Der Knopf öffnet den Editor von WordPress');
$c->ok(str_contains((string) ($karlB->api('GET', "/news/$post")[1]['edit_url'] ?? ''), "id=$post"), 'Bearbeiten führt zum Beitrag');

$c->section('Einstellungen der App auf der Webseite');
$settingsUrl = $wpUrl . '/wp-admin/options-general.php?page=kompanie-verbindung';
$form = static function (string $do, array $change) use ($admin, $settingsUrl): string {
    return $admin->submit($admin->open('GET', $settingsUrl)[1], "//form[input[@name='do' and @value='$do']]", $change)[1];
};
$html = $admin->open('GET', $settingsUrl)[1];
$c->ok(str_contains($html, 'Die App ist erreichbar, Version') && str_contains($html, 'Wartungsmodus') && str_contains($html, 'Google-Kalender-IDs'), 'Die Seite zeigt die Einstellungen der App');
$html = $form('maintenance', ['reason' => 'Umzug „heute“', 'on' => '1']);
$c->ok(str_contains($html, 'Wartungsmodus ist an.') && $karlB->api('GET', '/news')[0] === 503, 'Wartungsmodus eingeschaltet');
$c->ok(str_contains($html, 'Umzug „heute“'), 'Die Begründung steht dabei');
$form('maintenance', ['off' => '1']);
$c->ok($karlB->api('GET', '/news')[0] === 200, 'Und beendet');
$enabled = array_column(array_filter($admin->api('GET', '/admin/features')[1], static fn (array $f): bool => $f['enabled']), 'key');
$form('features', ['features[]' => array_diff($enabled, ['news'])]);
$c->ok($karlB->api('GET', '/news')[0] === 403, 'Bereich ausgeschaltet');
$form('features', ['features[]' => $enabled]);
$c->ok(array_column(array_filter($admin->api('GET', '/admin/features')[1], static fn (array $f): bool => $f['enabled']), 'key') === $enabled, 'Und wieder ein, die übrigen unverändert');
$html = $form('calendar', ['calendar_ids' => 'ungültig!']);
$c->ok(str_contains($html, 'Ungültige Kalender-ID'), 'Fehler der App erscheinen auf der Seite');
$form('calendar', ['calendar_ics_url' => 'http://localhost:1/kalender.ics', 'calendar_cache_minutes' => '30']);
$cal = $admin->api('GET', '/admin/settings')[1]['calendar'];
$c->ok($cal['ics_url_set'] === true && $cal['cache_minutes'] === 30, 'Kalender gespeichert');
$c->ok(!str_contains($admin->open('GET', $settingsUrl)[1], 'kalender.ics'), 'Die geheime Adresse steht nicht auf der Seite');
$form('calendar', []);
$c->ok($admin->api('GET', '/admin/settings')[1]['calendar']['ics_url_set'] === true, 'Leeres Feld lässt sie stehen');
$form('calendar', ['calendar_ics_url_remove' => '1']);
$c->ok($admin->api('GET', '/admin/settings')[1]['calendar']['ics_url_set'] === false, 'Mit dem Haken entfernt');
$form('gallery', ['gallery_root' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOpQrStUvWxYz012345']);
$c->ok($admin->api('GET', '/admin/settings')[1]['gallery']['root'] === '1AbCdEfGhIjKlMnOpQrStUvWxYz012345', 'Galerie-Ordner gespeichert');
$changes = static fn (): array => array_map(static fn (array $r): string => $r['actor_name'] . '|' . $r['label'] . '|' . $r['changes'], $db->select('SELECT * FROM {change_log} ORDER BY id DESC LIMIT 12'));
$c->ok(str_contains(implode("\n", $changes()), 'admin|') && str_contains(implode("\n", $changes()), 'Galerie'), 'Im Änderungsprotokoll der App unter dem Namen des Administrators');
$c->ok($karlB->open('GET', $settingsUrl)[0] === 403, 'Nur für Administratoren der Webseite');
$c->ok(($answer($message((string) $link['api'], $key, 'app', 'api', ['account' => $karl['id'], 'method' => 'GET', 'path' => '/admin/settings', 'body' => []]))['data']['status'] ?? 0) === 403, 'Die App prüft die Rechte der Person selbst');
$c->ok(($answer($message((string) $link['api'], $key, 'app', 'api', ['account' => 1, 'method' => 'GET', 'path' => '/members/admin', 'body' => []]))['ok'] ?? null) === false, 'Andere Adressen der App nimmt sie nicht an');

$c->section('Benutzerprofil');
$profile = "$wpUrl/wp-admin/user-edit.php?user_id=" . $karl['id'];
$html = $admin->open('GET', $profile)[1];
$c->ok(str_contains($html, 'Rolle in der App') && str_contains($html, '<option value="' . $editorRole . '" selected'), 'Zeigt die Rolle aus der App');
$admin->submit($html, "//form[@id='your-profile']", ['kompanie_verbindung_rolle' => 'member', 'first_name' => 'Karlo', 'display_name' => 'Karlo Kern']);
$c->ok($row('karl')['level'] === 'member' && $row('karl')['first_name'] === 'Karlo', 'Rolle und Name geändert → beides in der App');
$c->ok($wp('echo user_can(get_user_by("login", "karl"), "kompanie_member") ? "ja" : "nein";') === 'ja', 'Mitglied auch für Plugins, die nach der WordPress-Rolle fragen');
$c->ok(count(array_filter($changes(), static fn (string $r): bool => str_starts_with($r, 'admin|') && str_contains($r, 'Karlo'))) >= 1, 'Beides im Änderungsprotokoll');
$c->ok(!str_contains($admin->open('GET', "$wpUrl/wp-admin/profile.php")[1], 'Rolle in der App'), 'Die eigene Rolle lässt sich nicht ändern');

$c->section('Updates des Plugins');
// Signierte Pakete liegen in tests/verbindung/run-tests.sh bereit; wordpress.org antwortet dort ohne Updates.
$offered = static fn (): string => $wp('delete_site_transient("update_plugins"); wp_update_plugins(); echo get_site_transient("update_plugins")->response["kompanie-verbindung/kompanie-verbindung.php"]->new_version ?? "-";');
$install = static fn (): string => $wp('require_once ABSPATH . "wp-admin/includes/class-wp-upgrader.php"; require_once ABSPATH . "wp-admin/includes/plugin.php"; require_once ABSPATH . "wp-admin/includes/file.php"; require_once ABSPATH . "wp-admin/includes/misc.php";
    $u = new Plugin_Upgrader(new Automatic_Upgrader_Skin()); $r = $u->bulk_upgrade(["kompanie-verbindung/kompanie-verbindung.php"])["kompanie-verbindung/kompanie-verbindung.php"] ?? null;
    wp_clean_plugins_cache(false); echo is_array($r) ? "ok" : implode(" ", $u->skin->get_upgrade_messages()), "|", get_plugins()["kompanie-verbindung/kompanie-verbindung.php"]["Version"] ?? "fehlt";');
$package = static function (string $name): void {
    $dir = dirname(__DIR__, 2) . '/adapters/standalone/src/lib/verbindung';
    copy((string) getenv('PAKETE') . "/$name.zip", "$dir/kompanie-verbindung.zip");
    copy((string) getenv('PAKETE') . "/$name.json", "$dir/kompanie-verbindung.json");
};
$package('fremd');
$c->ok($offered() === '-', 'Mit fremdem Schlüssel signiert → kein Update');
$package('verfaelscht');
$c->ok($offered() === '9.9.9' && str_contains($install(), 'beschädigt') && str_ends_with($install(), '|0.1.0'), 'Paket passt nicht zur Signatur → nicht eingespielt');
$package('echt');
$c->ok($install() === 'ok|9.9.9', 'Richtig signiertes Paket eingespielt');
$c->ok($wp('echo KompanieVerbindung\Link::call("ping", [])["version"] ?? "";') !== '' && $offered() === '-', 'Das neue Plugin ist verbunden und aktuell');

$c->section('Zustand der App, Anfragen-Protokoll, KI-Assistenten');
// OAuth braucht Adressen ohne ?r=…; diese Prüfungen rufen die API trotzdem über index.php auf.
$config = Config::load($kernel->dataDir());
Config::write($kernel->dataDir(), ['url_mode' => 'rewrite'] + $config->toArray());
$versions = $anna->api('GET', '/admin/status')[1]['versions']['wordpress'] ?? [];
$c->ok(($versions['version'] ?? null) === $wp('bloginfo("version");') && isset($versions['theme']['slug']), 'Die App kennt die Version von WordPress und das Theme');
$c->ok(in_array(['kompanie-verbindung', true], array_map(static fn (array $p): array => [$p['slug'], $p['active']], $versions['plugins'] ?? []), true), 'und die Plugins');
$visitor = new Browser();
$visitor->open('GET', $wpUrl . '/?s=Geheim');
$requests = static fn (): array => $anna->api('GET', '/admin/request-log')[1];
$c->ok($requests()['total'] === 0, 'Protokoll aus → nichts notiert');
$c->ok($anna->api('PUT', '/admin/request-log', ['on' => true])[0] === 200, 'Eingeschaltet');
$visitor->open('GET', $wpUrl . '/?s=Geheim&token=streng-geheim');
$visitor->open('GET', $wpUrl . '/wp-login.php');
$wp('delete_transient("doing_cron"); wp_schedule_single_event(time() - 5, "kompanie_test_aufgabe");');
$visitor->open('GET', $wpUrl . '/wp-cron.php');
$buffer = $wp('foreach (glob(wp_upload_dir()["basedir"] . "/kompanie-verbindung-*/anfragen.log") as $f) { echo file_get_contents($f); }');
$c->ok(str_contains($buffer, '/?s&token') && !str_contains(strtolower($buffer), 'geheim') && !str_contains($buffer, '127.0.0.1'), 'Notiert ohne Werte der Parameter und ohne volle IP-Adresse');
$summary = (string) json_encode($requests(), JSON_UNESCAPED_SLASHES);
$kinds = array_filter($requests()['kinds'] ?? [], static fn (array $k): bool => $k['count'] > 0);
$c->ok(isset($kinds['page'], $kinds['login'], $kinds['cron'], $kinds['app-api']), 'Übersicht mit Seiten, Anmeldung, Cron und der App: ' . implode(', ', array_keys($kinds)));
$c->ok(str_contains($summary, 'kompanie_test_aufgabe'), 'Aufgaben des Cron-Laufs mit Namen');
$c->ok($wp('echo KompanieVerbindung\RequestLog::take();') === '' || !str_contains($wp('echo KompanieVerbindung\RequestLog::take();'), 'token'), 'Abgeholtes liegt nicht mehr bei WordPress');
$visitor->open('GET', $wpUrl . '/?stuendlich=1');
$wp('KompanieVerbindung\RequestLog::deliver();');
$c->ok(str_contains((string) json_encode($requests(), JSON_UNESCAPED_SLASHES), '/?stuendlich'), 'Stündlich geschickt');
$anna->api('PUT', '/admin/request-log', ['on' => false]);
$before = $requests()['total'];
$visitor->open('GET', $wpUrl . '/');
$c->ok($requests()['total'] === $before, 'Ausgeschaltet → WordPress notiert nichts mehr');

$kernel->app()->accessTokens()->setEnabled(true);
$wellKnown = $wpUrl . '/.well-known/oauth-authorization-server/app/api/v1';
$meta = $visitor->open('GET', $wellKnown);
$direct = $visitor->open('GET', $appUrl . 'index.php?r=/api/v1/.well-known/oauth-authorization-server');
$c->ok($meta[0] === 200 && $meta[1] !== '' && json_decode($meta[1], true) === json_decode($direct[1], true), 'Angaben für KI-Assistenten an der Wurzel der Domain wie in der App');
$c->ok(json_decode($visitor->open('GET', $wpUrl . '/.well-known/oauth-authorization-server/fremd')[1], true) === null, 'Andere Adressen beantwortet WordPress selbst');
$kernel->app()->accessTokens()->setEnabled(false);
$c->ok($visitor->open('GET', $wellKnown)[0] === 404, 'Zugang für KI-Assistenten aus → 404');
Config::write($kernel->dataDir(), $config->toArray());

$c->section('Echtheit der Nachrichten');
$appApi = (string) $link['api'];
$ping = $message($appApi, $key, 'app', 'ping', []);
$c->ok($ping[0][0] === 200, 'Signierte Nachricht angenommen');
$c->ok($ping[1]()[0] === 403, 'Dieselbe noch einmal → abgelehnt');
$c->ok($message($appApi, str_repeat('0', 64), 'app', 'ping', [])[0][0] === 403, 'Falscher Schlüssel → abgelehnt');
$c->ok($message($appApi, $key, 'wordpress', 'ping', [])[0][0] === 403, 'An die andere Seite gerichtet → abgelehnt');
$c->ok($message($appApi, $key, 'app', 'ping', [], ['time' => time() - 400])[0][0] === 403, 'Zu alt → abgelehnt');
$verify = $message($api, $key, 'wordpress', 'password_verify', ['id' => 1, 'password' => 'x']);
$c->ok($verify[0][0] === 200 && $verify[1]()[0] === 403, 'Webseite: angenommen, beim zweiten Mal abgelehnt');
$c->ok($message($api, str_repeat('0', 64), 'wordpress', 'password_verify', ['id' => 1, 'password' => 'x'])[0][0] === 403, 'Webseite: falscher Schlüssel → abgelehnt');

$c->section('Abmelden');
$mia = new Browser();
$mia->signIn($loginUrl($mia), 'mia', 'mia-neues-passwort');
$logout = (string) $mia->api('GET', '/config')[1]['auth']['logoutUrl'];
$mia->open('GET', preg_replace('/([?&]t=)[^&]+/', '$1falsch', $logout));
$c->ok($me($mia) !== null, 'Abmelden mit falschem Token wirkt nicht');
$mia->open('GET', $logout);
$c->ok($me($mia) === null, 'In der App abgemeldet');
$c->ok(!str_contains($mia->open('GET', $wpUrl . '/wp-admin/profile.php')[1], 'mia.neu@example.com'), 'Auf der Webseite auch');
$mia->signIn($loginUrl($mia), 'mia', 'mia-neues-passwort');
$other = new Browser();
$other->signIn($loginUrl($other), 'mia', 'mia-neues-passwort');
[, $html] = $mia->open('GET', $wpUrl . '/wp-admin/profile.php');
preg_match('#href=[\'"]([^\'"]*action=logout[^\'"]*)#', $html, $m);
$mia->open('GET', html_entity_decode($m[1] ?? ''));
$c->ok($me($mia) === null, 'Auf der Webseite abgemeldet → auch in der App');
$c->ok($me($other) !== null, 'Das andere Gerät bleibt angemeldet');

$c->section('App nicht erreichbar');
$wp('$l = get_option("kompanie_verbindung_link"); update_option("test_api", $l["api"]); $l["api"] = "http://localhost:1/"; update_option("kompanie_verbindung_link", $l);
    wp_update_user(["ID" => get_user_by("login", "mia")->ID, "display_name" => "Mia Später"]);');
$c->ok($row('mia')['name'] === 'Mia Neu', 'Änderung kommt noch nicht an');
$wp('$l = get_option("kompanie_verbindung_link"); $l["api"] = get_option("test_api"); update_option("kompanie_verbindung_link", $l);');
$c->ok($wp('echo KompanieVerbindung\Queue::flush() ? "ok" : "nein";') === 'ok' && $row('mia')['name'] === 'Mia Später', 'Beim nächsten Lauf nachgeholt');

$c->section('Lösen');
$wp('KompanieVerbindung\Link::disconnect();');
$c->ok($anna->api('GET', '/admin/wordpress')[1]['connected'] === false, 'Im Plugin gelöst, die App weiß es');
$c->ok($wp('echo count(glob(wp_upload_dir()["basedir"] . "/kompanie-verbindung-*"));') === '0', 'Das Protokoll ist bei WordPress gelöscht');
$c->ok($anna->api('GET', '/config')[1]['auth']['mode'] === 'form', 'Die App meldet wieder selbst an');
$c->ok($user('karl') !== [] && $row('karl') !== null, 'Alle Konten bleiben');
$c->ok($anna->api('GET', '/config')[0] === 200 && ($kernel->app()->settings->fresh('news_source') === 'wordpress'), 'Die Beiträge liest die App weiter, jetzt von außen');

echo "\n", $c->passed, ' ok, ', count($c->failed), " fehlgeschlagen\n";
exit($c->failed === [] ? 0 : 1);
