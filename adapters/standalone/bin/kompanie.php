<?php
/**
 * Kommandozeile der eigenständigen Version (für Hoster mit SSH oder Cronjob).
 *
 *   php bin/kompanie.php install --url=https://example.org/app/ [--rewrite] [--test-copy]
 *                                [--mysql --db-host=… --db-name=… --db-user=… --db-pass=… --db-prefix=…]
 *   php bin/kompanie.php create-admin --name="Vorname Nachname" --login=name [--email=…] [--password=…]
 *   php bin/kompanie.php reset-password --login=name
 *   php bin/kompanie.php cron           fällige Aufgaben ausführen (z. B. stündlich als Cronjob)
 *   php bin/kompanie.php export [--out=datei.json] [--encrypt]   --encrypt: mit dem Passwort für Sicherungen verschlüsselt
 *   php bin/kompanie.php import datei.json [--passphrase-file=…]   verschlüsselte Sicherungen fragen nach dem Passwort
 *   php bin/kompanie.php status
 *   php bin/kompanie.php wordpress-code        Code zum Verbinden mit dem WordPress-Plugin „Kompanie-Verbindung“
 *   php bin/kompanie.php wordpress-disconnect  Verbindung mit WordPress lösen, die App meldet wieder selbst an
 *   php bin/kompanie.php update-check   Update-Liste prüfen und anzeigen
 *   php bin/kompanie.php update [--version=…] [--major] [--without-drive]   neueste (oder angegebene) Version einspielen
 *   php bin/kompanie.php rollback --version=… [--without-drive]   auf eine ältere Version zurück
 *
 * Vor jedem Update wird gesichert, mit eingeschalteten Sicherungen in Google Drive auch dort. Scheitert nur Google
 * Drive, bricht das Update ab; --without-drive spielt es trotzdem ein (die Sicherung auf dem Server ist da).
 *
 * Updates bitte als derselbe Benutzer ausführen, unter dem PHP auf dem Webspace läuft;
 * sonst gehören die neuen Dateien einem anderen Benutzer.
 */

declare(strict_types=1);

use KompanieApp\Core\Domain\BackupEncryptionService;
use KompanieApp\Core\Domain\ChangeLogService;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Storage\BackupCrypto;
use KompanieApp\Core\Update\UpdateService;
use KompanieApp\Standalone\HttpContext;
use KompanieApp\Standalone\Kernel;
use KompanieApp\Standalone\Setup;
use KompanieApp\Standalone\StandaloneBackup;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/autoload.php';

/** @return array{0: string, 1: array<string, string|true>, 2: string[]} */
function kompanie_args(array $argv): array
{
    $cmd = $argv[1] ?? 'help';
    $opts = [];
    $rest = [];
    foreach (array_slice($argv, 2) as $a) {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) {
            $opts[$m[1]] = $m[2] ?? true;
        } else {
            $rest[] = $a;
        }
    }
    return [$cmd, $opts, $rest];
}

[$cmd, $opt, $rest] = kompanie_args($argv);
$str = static fn (string $k, string $d = ''): string => is_string($opt[$k] ?? null) ? $opt[$k] : $d;

$url = $str('url');
$path = $url !== '' ? (string) (parse_url($url, PHP_URL_PATH) ?: '/') : '/';
$server = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => $url !== '' ? (string) parse_url($url, PHP_URL_HOST) : 'localhost', 'HTTPS' => str_starts_with($url, 'https') ? 'on' : ''];
$kernel = new Kernel(dirname(__DIR__), new HttpContext([], $server, rtrim($path, '/') . '/'));

try {
    switch ($cmd) {
        case 'install':
            $db = isset($opt['mysql'])
                ? ['driver' => 'mysql', 'host' => $str('db-host', 'localhost'), 'port' => (int) $str('db-port', '3306'), 'name' => $str('db-name'), 'user' => $str('db-user'), 'password' => $str('db-pass'), 'prefix' => $str('db-prefix', 'kompanie_')]
                : ['driver' => 'sqlite'];
            Setup::install($kernel, $db, $url, isset($opt['rewrite']) ? 'rewrite' : 'query', isset($opt['test-copy']));
            echo "Eingerichtet. Als Nächstes einen Admin anlegen:\n  php bin/kompanie.php create-admin --name=\"…\" --login=…\n";
            break;

        case 'create-admin':
            $kernel->upgrade();
            // Ins Änderungsprotokoll wie ein neues Konto in der App, mit der Kommandozeile als Urheber
            $r = $kernel->app()->api()->track('POST /users', ChangeLogService::CLI, static fn (): array => Setup::createAdmin($kernel, $str('name'), $str('login'), $str('email'), isset($opt['password']) ? $str('password') : null));
            echo "Admin angelegt.\n  Benutzername: {$r['login']}\n";
            if (!isset($opt['password'])) {
                echo "  Startpasswort: {$r['password']}\n  (Bitte nach der ersten Anmeldung unter Konto ändern.)\n";
            }
            break;

        case 'wordpress-code':
            $kernel->upgrade();
            echo $kernel->app()->siteLink?->createCode()['code'], "\n";
            fwrite(STDERR, "Diesen Code in WordPress unter Einstellungen → Kompanie-Verbindung einfügen. Er gilt 30 Minuten.\n");
            break;

        case 'wordpress-disconnect':
            $kernel->upgrade();
            $kernel->wordPressLink()->disconnect();
            echo "Die Verbindung ist gelöst. Anmelden geht jetzt mit den Passwörtern der App (reset-password).\n";
            break;

        case 'reset-password':
            $kernel->upgrade();
            $users = $kernel->users();
            $row = $users->findForLogin($str('login'));
            if (!$row) {
                throw new RuntimeException('Diesen Benutzer gibt es nicht.');
            }
            $password = KompanieApp\Core\Domain\Passwords::readable(12);
            $request = new Request('POST', '/members/' . (int) $row['id'] . '/password');
            $request->params = ['id' => (string) (int) $row['id']];
            $kernel->app()->api()->track('POST /members/{id}/password', ChangeLogService::CLI, static fn () => $users->setPassword((int) $row['id'], $password), $request);
            $kernel->app()->passwordChanged((int) $row['id']);
            echo "Neues Startpasswort für {$row['login']}: $password\n";
            break;

        case 'second-factor-off':
            // Handy und Ersatzcodes verloren und kein (anderer) Admin da, der den zweiten Faktor zurücksetzen könnte
            $kernel->upgrade();
            $row = $kernel->users()->findForLogin($str('login'));
            if (!$row) {
                throw new RuntimeException('Diesen Benutzer gibt es nicht.');
            }
            $factor = $kernel->app()->secondFactor();
            if (!$factor->required((int) $row['id'])) {
                echo "{$row['login']} hat keinen zweiten Faktor eingerichtet.\n";
                break;
            }
            $factor->remove((int) $row['id']);
            $kernel->app()->changeLog()->event(ChangeLogService::CLI, 'Zweiter Faktor zurückgesetzt: ' . $row['name'], subject: (int) $row['id']);
            echo "Zweiter Faktor von {$row['login']} ausgeschaltet.\n";
            break;

        case 'cron':
            $kernel->upgrade();
            $kernel->runDueTasks();
            break;

        case 'export':
            $kernel->upgrade();
            if (isset($opt['encrypt'])) {
                $out = $str('out');
                if ($out === '') {
                    throw new RuntimeException('Verschlüsselt nur in eine Datei: bitte --out=datei' . BackupCrypto::EXTENSION . ' angeben.');
                }
                if (!$kernel->app()->backupEncryption()->configured()) {
                    throw new RuntimeException('Es ist kein Passwort für Sicherungen eingerichtet (Einstellungen → Datensicherung).');
                }
                if (!$kernel->app()->backupEncryption()->verified()) {
                    // Ein vertipptes Passwort machte die Sicherung unbrauchbar.
                    throw new RuntimeException('Das Passwort für Sicherungen ist noch nicht geprüft: bitte erst unter Einstellungen → Datensicherung „Passwort prüfen“.');
                }
                // Verschlüsselt direkt in eine neue Datei daneben schreiben (nie Klartext auf der Platte), erst danach
                // umbenennen: Scheitert etwas, bleibt eine vorhandene Datei unter --out unverändert, und es entsteht keine halbe.
                $part = $out . '.' . bin2hex(random_bytes(4)) . '.part';
                $kernel->app()->backupEncryption()->exportToFile(new StandaloneBackup($kernel), $part);
                if (!@rename($part, $out)) {
                    @unlink($part);
                    throw new RuntimeException("$out lässt sich nicht schreiben (Ordner vorhanden, Schreibrechte?).");
                }
                fwrite(STDERR, "Verschlüsselt gesichert in $out (wiederherstellen nur mit dem Passwort für Sicherungen).\n");
                break;
            }
            $json = json_encode((new StandaloneBackup($kernel))->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $out = $str('out');
            if ($out === '') {
                echo $json, "\n";
            } else {
                file_put_contents($out, $json);
                @chmod($out, 0600);
                fwrite(STDERR, "Gesichert in $out (enthält Passwort-Hashes und Zugangsschlüssel – sicher aufbewahren).\n");
            }
            break;

        case 'import':
            $file = $rest[0] ?? '';
            if ($file === '' || !is_readable($file)) {
                throw new RuntimeException('Bitte die Datei der Sicherung angeben.');
            }
            $kernel->upgrade();
            $backup = new StandaloneBackup($kernel);
            // Erst entschlüsseln: Ein falsches Passwort soll nichts anlegen.
            $head = (string) file_get_contents($file, false, null, 0, strlen(BackupCrypto::MAGIC));
            if (BackupCrypto::isEncrypted($head)) {
                $passFile = $str('passphrase-file');
                if ($passFile !== '') {
                    $read = @file_get_contents($passFile);
                    if ($read === false) {
                        throw new RuntimeException("Die Datei mit dem Passwort ($passFile) lässt sich nicht lesen.");
                    }
                    $pass = rtrim($read, "\r\n");
                } else {
                    fwrite(STDERR, 'Passwort für Sicherungen: ');
                    // shell_exec ist bei manchen Hostern gesperrt: dann ohne Verdecken lesen.
                    if (function_exists('posix_isatty') && posix_isatty(STDIN) && function_exists('shell_exec')) {
                        // Eingabe verdeckt; die Shell stellt die Anzeige auch bei Strg-C wieder her (trap), ohne pcntl.
                        $line = shell_exec("sh -c 'trap \"stty echo; exit 130\" INT TERM; stty -echo; IFS= read -r p; stty echo; printf \"%s\" \"\$p\"'");
                        $pass = is_string($line) ? $line : '';
                    } else {
                        $line = fgets(STDIN);
                        $pass = $line === false ? '' : rtrim($line, "\r\n");
                    }
                    fwrite(STDERR, "\n");
                }
                if ($pass === '') {
                    throw new RuntimeException('Kein Passwort für Sicherungen angegeben.');
                }
                // Direkt aus der Datei in den Arbeitsspeicher entschlüsseln: Der Klartext liegt nie als Datei vor.
                $in = @fopen($file, 'rb');
                if ($in === false) {
                    throw new RuntimeException('Die Sicherung ließ sich nicht lesen.');
                }
                try {
                    $data = BackupCrypto::decrypt($in, $pass);
                } finally {
                    fclose($in);
                }
                // Wie beim Wiederherstellen in der App: Mit dem eingerichteten Passwort gilt es als geprüft.
                $kernel->app()->backupEncryption()->restoredWith($pass);
            } else {
                $data = (string) file_get_contents($file);
            }
            // Sicherungen aus Google Drive sind gepackt (gzip; .json.gz oder in der verschlüsselten Datei).
            $data = BackupEncryptionService::unpack($data);
            // Vorher den jetzigen Stand sichern, damit ein falscher Import rückgängig zu machen ist.
            $before = $kernel->dataDir() . '/vor-import-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.json';
            $out = fopen($before, 'wb');
            @chmod($before, 0600);
            try {
                $backup->exportTo($out); // Stück für Stück, auch bei großen Sicherungen
            } finally {
                fclose($out);
            }
            echo "Bisheriger Stand gesichert: $before\n";
            $backup->import($data);
            $kernel->app()->changeLog()->event(ChangeLogService::CLI, 'Sicherung aus einer Datei wiederhergestellt');
            echo "Sicherung wiederhergestellt. Alle Geräte müssen sich neu anmelden; die Galeriebilder werden neu aufbereitet.\n";
            break;

        case 'status':
            echo 'Version: ', $kernel->version(), "\n";
            echo 'Eingerichtet: ', $kernel->installed() ? 'ja' : 'nein', "\n";
            if ($kernel->installed()) {
                $kernel->upgrade();
                echo 'Datenbank: ', $kernel->db()->driver(), "\n";
                echo 'Benutzer: ', $kernel->users()->count(), "\n";
                foreach ($kernel->scheduler()->overview() as $task => $next) {
                    echo "Aufgabe $task: nächster Lauf ", date('Y-m-d H:i', $next), "\n";
                }
                echo 'Cron-Adresse: ', $kernel->cronUrl(), "\n";
            }
            break;

        case 'update-check':
            $kernel->upgrade();
            $updates = $kernel->app()->updates();
            $updates->check();
            $st = $updates->status();
            echo 'Installiert: ', $st['current'], " (Kanal {$st['channel']}, automatisch: ", $st['auto'] ? 'ja' : 'nein', ")\n";
            if ($st['withdrawn']) {
                echo $st['fallback'] !== null
                    ? "Diese Version wurde zurückgezogen; Wechsel auf {$st['fallback']} mit: update (oder beim nächsten Cron-Lauf).\n"
                    : "Diese Version wurde zurückgezogen; es gibt noch keine freigegebene Version zum Wechseln.\n";
            }
            echo $st['available'] ? "Neue Version: {$st['latest']}" . ($st['skipped'] ? ' (nach dem Zurückrollen nur von Hand)' : '') . "\n" : "Keine neuere Version derselben Hauptversion.\n";
            if ($st['major']) {
                echo "Neue Hauptversion verfügbar: {$st['majorVersion']} (nur mit: update --version={$st['majorVersion']} --major)\n";
            }
            foreach ($st['problems'] as $p) {
                echo "Hinweis: $p\n";
            }
            if ($st['versions']) {
                echo 'Verfügbare Versionen: ', implode(', ', array_column($st['versions'], 'version')), "\n";
            }
            break;

        case 'update':
        case 'rollback':
            $kernel->upgrade();
            $updates = $kernel->app()->updates();
            $updates->check();
            $version = $str('version');
            if ($cmd === 'rollback') {
                if ($version === '') {
                    throw new RuntimeException('Bitte die Version angeben: rollback --version=…');
                }
                $updates->rollback($version, isset($opt['without-drive']));
                $kernel->app()->changeLog()->event(ChangeLogService::CLI, 'Zurück auf Version ' . $version);
            } else {
                $st = $updates->status();
                $version = $version !== '' ? $version : (string) ($st['available'] ? $st['latest'] : ($st['withdrawn'] ? $st['fallback'] : ''));
                if ($version === '' && $st['withdrawn']) {
                    throw new RuntimeException('Diese Version wurde zurückgezogen, aber es gibt noch keine freigegebene Version zum Wechseln.');
                }
                if ($version === '') {
                    echo "Schon aktuell.\n";
                    break;
                }
                $updates->install($version, 'manual', isset($opt['major']), isset($opt['without-drive']));
                $kernel->app()->changeLog()->event(ChangeLogService::CLI, 'Update auf Version ' . $version . ' eingespielt');
            }
            echo "Version $version eingespielt.\n";
            break;

        default:
            $doc = (string) file_get_contents(__FILE__);
            preg_match('#/\*\*(.*?)\*/#s', $doc, $m);
            echo preg_replace('/^\s*\* ?/m', '', trim($m[1] ?? '')), "\n";
            exit($cmd === 'help' ? 0 : 1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n");
    if ($e instanceof ApiError && $e->errorCode === UpdateService::DRIVE_FAILED) {
        fwrite(STDERR, "Trotzdem einspielen: denselben Befehl mit --without-drive.\n");
    }
    exit(1);
}
