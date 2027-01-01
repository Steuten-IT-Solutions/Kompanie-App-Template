<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Preview;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Config\KompanieConfig;
use KompanieApp\Core\Domain\SecondFactorService;
use KompanieApp\Core\Domain\LoginProblemLog;
use KompanieApp\Core\Http\Api;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\DeviceReset;
use KompanieApp\Core\Http\FileCache;
use KompanieApp\Core\Http\ManifestIcons;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\ShareTarget;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Infra\CurlHttpClient;
use KompanieApp\Core\Infra\GdImageResizer;
use KompanieApp\Core\Infra\LocalFileStorage;
use KompanieApp\Core\Infra\ReadOnlyHttpClient;
use KompanieApp\Core\Infra\RemoteNewsSource;
use KompanieApp\Core\Infra\SystemClock;
use KompanieApp\Core\Port\ExtendedHttpClient;
use KompanieApp\Core\Port\HttpClient;
use KompanieApp\Core\Port\StreamingHttpClient;
use KompanieApp\Core\Storage\Sql\Migrator;
use KompanieApp\Core\Storage\Sql\PdoConnection;
use KompanieApp\Core\Update\StatusReporter;
use KompanieApp\Core\Update\UpdateKey;

/**
 * Setzt die eigenständige Version zusammen und beantwortet HTTP-Anfragen.
 *
 * Verzeichnisse:
 *   <root>/index.php, sw.js, app/ (gebaute App), core/, src/, kompanie.json, VERSION
 *   <root>/media/      öffentliche Galeriebilder (vom Webserver ausgeliefert)
 *   <data>/            config.php, Datenbank, geschützte Dateien; standardmäßig <root>/data,
 *                      außerhalb des Web-Verzeichnisses über <root>/data-dir.php
 *
 * Adressen (in Klammern ohne URL-Umschreibung):
 *   /                        App              (index.php)
 *   /api/v1/…                API              (index.php?r=/api/v1/…)
 *   /manifest.webmanifest    Manifest         (index.php?r=/manifest.webmanifest)
 *   /foto/<id>/<größe>       Galeriebild      (index.php?r=/foto/…)
 *   /foto/<id>/video         Galerievideo in Ausschnitten (Range), aus Drive oder der eigenen Ablage
 *   /foto/<id>/einreichung   Video einer offenen Einreichung zum Prüfen (view_submissions, Issue #350)
 *   /dokument/<id>?v=…       Dokument         (index.php?r=/dokument/…&v=…)
 *   /abzeichen/<id>?v=…&s=…  Abzeichen        (index.php?r=/abzeichen/…&v=…&s=…)
 *   /mitgliedsfoto/<id>?v=…&s=… Foto eines Mitglieds (index.php?r=/mitgliedsfoto/…&v=…&s=…)
 *   /sponsorlogo/<id>?v=…    Logo eines Sponsors (index.php?r=/sponsorlogo/…&v=…)
 *   /kompanielogo/<id>?v=…   Logo einer Kompanie (index.php?r=/kompanielogo/…&v=…)
 *   /marke/<name>?v=…        Eigenes Logo und App-Symbole der Installation (index.php?r=/marke/…&v=…)
 *   /bild/<kennung>          Bild in formatiertem Inhalt (index.php?r=/bild/…)
 *   /anhang/<kennung>        Dateianhang (index.php?r=/anhang/…), immer als Download
 *   /terminanhang/<termin>/<datei>  Anhang eines Google-Termins aus Drive (wer den internen Kalender sieht)
 *   /sicherung               Datensicherung herunterladen, nur Admins (index.php?r=/sicherung);
 *                            ?datei=<Name> eine Sicherung, die auf dem Server liegt
 *   /wordpress/…             Verbindung mit WordPress: anmelden, zurueck, abmelden, nachricht (WordPressLogin), plugin
 *   /cron?key=…              Aufgaben         (index.php?r=/cron&key=…)
 *   /webseite.css?v=…        Stylesheet der Webseite (index.php?r=/webseite.css&v=…)
 *
 * Website (Issue #273): index.php in the folder above <root> (StandaloneWebsiteHost) defines KOMPANIE_WEBSITE and
 * includes <root>/index.php; handleHttp() then answers with the website (handleWebsite()).
 *   /google/callback         Rückkehr von Google („Mit Google verbinden“, index.php?r=/google/callback)
 */
final class Kernel
{
    public const DEV_VERSION = '0.0.0-dev';

    /** Einstellung: letzter Lauf je Art (siehe runDueTasks), Unix-Zeit. */
    public const CRON_RUNS_SETTING = 'cron_runs';
    /** Einstellung: Stand des Selbstaufrufs (letzter Versuch, Fehlschläge in Folge, letzter Fehler). */
    public const CRON_SPAWN_SETTING = 'cron_spawn';

    /** Zeitgrenze (Sekunden) beim Selbstaufruf für den Verbindungsaufbau, bei https auch für TLS. */
    private const SPAWN_TIMEOUT = 0.25;
    /** Längste Pause zwischen zwei Versuchen, wenn der Selbstaufruf fehlschlägt. */
    private const SPAWN_MAX_BACKOFF = 3600;

    private ?App $app = null;
    private ?Config $config = null;
    private ?PdoConnection $db = null;
    private ?Sessions $sessions = null;
    private ?SessionAuth $auth = null;
    private ?PseudoScheduler $scheduler = null;
    private ?SqlSettings $settings = null;
    private ?StandaloneEnvironment $env = null;
    private ?WordPressLink $link = null;
    private ?WordPressSync $sync = null;
    private ?LinkedNews $linkedNews = null;
    private HttpContext $http;

    /**
     * @param HttpClient|null $httpClient für Tests (z. B. simuliertes Google Drive)
     * @param array<string, mixed> $packageOverride für Tests: Werte, die update.json ergänzen (z. B. reportUrl)
     */
    public function __construct(
        public readonly string $root,
        ?HttpContext $http = null,
        private readonly ?HttpClient $httpClient = null,
        private readonly array $packageOverride = [],
    ) {
        // Through the website's entry file (StandaloneWebsiteHost) SCRIPT_NAME is the folder above the program.
        $this->http = $http ?? HttpContext::fromGlobals(self::basePath($_SERVER) . (self::website() ? basename($root) . '/' : ''));
    }

    /** Called through the website's entry file (Issue #273)? */
    public static function website(): bool
    {
        return defined('KOMPANIE_WEBSITE');
    }

    /** Pfad der Installation in der Adresse, z. B. /app/ (aus SCRIPT_NAME von index.php). */
    public static function basePath(array $server): string
    {
        $script = str_replace('\\', '/', (string) ($server['SCRIPT_NAME'] ?? '/index.php'));
        // dirname() liefert unter Windows für „/index.php“ einen Backslash.
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
        return $dir . '/';
    }

    public function dataDir(): string
    {
        // Für Tests und besondere Server: Umgebungsvariable vor data-dir.php vor data/.
        $env = getenv('KOMPANIE_DATA_DIR');
        if (is_string($env) && $env !== '') {
            return rtrim($env, '/');
        }
        $pointer = $this->root . '/data-dir.php';
        if (is_file($pointer)) {
            $dir = require $pointer;
            if (is_string($dir) && $dir !== '') {
                return rtrim($dir, '/');
            }
        }
        return $this->root . '/data';
    }

    /**
     * update.json des Pakets: Adresse der Update-Liste, vertrauenswürdige Schlüssel, Statusmeldungen.
     * Fehlt sie (Entwicklung), gibt es keine Updates.
     *
     * @return array<string, mixed>
     */
    public function packageConfig(): array
    {
        $data = json_decode((string) @file_get_contents($this->root . '/update.json'), true);
        return $this->packageOverride + (is_array($data) ? $data : []);
    }

    public function version(): string
    {
        $v = @file_get_contents($this->root . '/VERSION');
        return is_string($v) && trim($v) !== '' ? trim($v) : self::DEV_VERSION;
    }

    public function installed(): bool
    {
        return Config::exists($this->dataDir());
    }

    public function config(): Config
    {
        return $this->config ??= Config::load($this->dataDir());
    }

    public function db(): PdoConnection
    {
        return $this->db ??= $this->config()->connect();
    }

    public function http(): HttpContext
    {
        return $this->http;
    }

    public function sessions(): Sessions
    {
        return $this->sessions ??= new Sessions($this->db(), $this->http);
    }

    public function auth(): SessionAuth
    {
        $this->app();
        return $this->auth;
    }

    public function scheduler(): PseudoScheduler
    {
        return $this->scheduler ??= new PseudoScheduler($this->db(), $this->settings());
    }

    /** Einstellungen; eine Instanz für App und Pseudo-Cron (alle Einstellungen in einer Abfrage). */
    public function settings(): SqlSettings
    {
        return $this->settings ??= new SqlSettings($this->db());
    }

    public function users(): PdoUsers
    {
        // Rechte je Rolle aus der App (Einstellungen → Rollen), mit den Zusatzrollen und Ausnahmen der Person; erst beim ersten
        // Benutzer abgefragt.
        return new PdoUsers($this->db(), $this->sessions(), fn (string $role, int $id): array => $this->app()->roles()->capabilitiesFor($id, $role));
    }

    /**
     * kompanie.json der Installation. Während der Entwicklung (kein Paket): die Datei aus
     * KOMPANIE_CONFIG wie beim Bauen (z. B. für Bildschirmfotos einer Kompanie), sonst das Beispiel.
     */
    public function kompanieConfig(): KompanieConfig
    {
        $file = $this->root . '/kompanie.json';
        $env = getenv('KOMPANIE_CONFIG');
        if (!is_file($file)) {
            $file = is_string($env) && is_file($env) ? $env : dirname($this->root, 2) . '/config/kompanie.example.json';
        }
        return KompanieConfig::fromFile($file);
    }

    public function app(): App
    {
        if ($this->app !== null) {
            return $this->app;
        }
        $config = $this->config();
        $db = $this->db();
        $settings = $this->settings();
        $cache = new SqlCache($db);
        $httpClient = $this->httpClient ?? new CurlHttpClient('Kompanie-App/' . $this->version());
        $package = $this->packageConfig();
        if ($config->testCopy()) {
            // Die Testkopie arbeitet mit den Zugangsdaten der echten App: nur lesen. Statusmeldungen gehen weiter hinaus (mit
            // Zustimmung, als Testsystem gekennzeichnet), Fehlermeldungen nicht: Darin kann Text echter Mitglieder stehen.
            $httpClient = $httpClient instanceof ExtendedHttpClient && $httpClient instanceof StreamingHttpClient ? new ReadOnlyHttpClient($httpClient, StatusReporter::safeUrl($package['statusUrl'] ?? ''), UpdateKey::needed($package) ? StatusReporter::safeUrl($package['updatesUrl'] ?? '') : '') : throw new \LogicException('HTTP-Client');
            unset($package['reportUrl']);
        }
        $siteUrl = trim((string) $settings->get('site_url', ''));
        $this->env = new StandaloneEnvironment($config, $this->http, $this->version(), $siteUrl !== '' ? $siteUrl : null);
        $users = $this->users();
        $this->auth = new SessionAuth(
            $this->sessions(),
            $users,
            new LoginThrottle($db, $config->secret()),
            $this->http,
            $this->env,
            $config->secret(),
            $settings,
            fn (): SecondFactorService => $this->app()->secondFactor(),
            $this->link = new WordPressLink($settings, $httpClient, $db, $config->testCopy()),
        );
        $this->sync = new WordPressSync($db, fn (string $role): bool => $this->app()->roles()->exists($role));
        $data = $this->dataDir();
        $this->app = new App(
            db: $db,
            settings: $settings,
            cache: $cache,
            http: $httpClient,
            files: new LocalFileStorage($this->root . '/media', $this->env->appUrl() . 'media', $data . '/files', self::tempDir($data)),
            images: new GdImageResizer(),
            scheduler: $this->scheduler(),
            news: new RemoteNewsSource(
                $settings,
                $httpClient,
                $cache,
                $this->linkedNews = new LinkedNews($this->link, $cache, fn (): ?string => $this->app()->contentTranslations()->current()),
            ),
            clock: new SystemClock($config->timezone()),
            env: $this->env,
            authContext: $this->auth,
            authenticator: $this->auth,
            users: new LinkedUsers($users, $this->link, $this->sync, fn (): ?User => $this->auth?->currentUser()),
            config: $this->kompanieConfig(),
            updateTarget: new StandaloneUpdateTarget($this->root, $data),
            backup: new StandaloneBackup($this),
            healthChecks: new StandaloneHealthChecks($config, $httpClient, $cache, $settings, $this),
            packageConfig: $package,
            websiteHost: new StandaloneWebsiteHost($this->root, $this->env, $httpClient),
            platformVersions: new LinkedPlatformVersions($this->link, $cache),
            testCopy: $config->testCopy(),
            siteLink: new StandaloneSiteLink($this->link, $this->env, new PluginPackage($this->root), $config->testCopy()),
            testSystem: new StandaloneTestSystem($data, $this->link),
            ownBranding: true,
        );
        $this->app->watchFatals();
        return $this->app;
    }

    /** Tabellen anlegen bzw. ergänzen: erst die eigenen (darin stehen die Einstellungen), dann die des Kerns. */
    public function upgrade(): void
    {
        $app = $this->app();
        $own = new Migrator($this->db(), $app->settings, Migrations::all(), Migrations::SETTING);
        if ($own->pending()) {
            $own->migrate();
        }
        $before = $app->settings->get(App::VERSION_SETTING);
        $app->upgrade();
        (new PackageLook($this))->takeOver(is_string($before) ? $before : '');
    }

    /**
     * Führt die fälligen Aufgaben aus (jede mit eigenem Zeitbudget, siehe App::runTask).
     * $via: cron (Cron-Adresse, vom Hoster aufgerufen), cli (bin/kompanie.php cron),
     * spawn (Selbstaufruf), request (nach einer Anfrage im selben Prozess); für die Statusseite.
     */
    public function runDueTasks(string $via = 'cli'): void
    {
        $app = $this->app();
        $this->recordCronRun($via);
        $app->scheduleTasks();
        foreach ($this->scheduler()->claimDue() as $task) {
            $app->runTask($task);
        }
    }

    private function recordCronRun(string $via): void
    {
        $runs = $this->settings()->get(self::CRON_RUNS_SETTING);
        $runs = is_array($runs) ? $runs : [];
        $now = time();
        // Ein Cronjob läuft oft minütlich: dann nur alle fünf Minuten schreiben. Selbstaufrufe
        // immer, daran erkennt spawnCron(), ob der letzte Aufruf angekommen ist.
        if ($via === 'spawn' || $now - (int) ($runs[$via] ?? 0) >= 300) {
            $runs[$via] = $now;
            $this->settings()->set(self::CRON_RUNS_SETTING, $runs);
        }
    }

    public function cronKey(): string
    {
        return substr(hash_hmac('sha256', 'cron|key', $this->config()->secret()), 0, 32);
    }

    /** Adresse für einen Cronjob beim Hoster (Alternative zu bin/kompanie.php cron). */
    public function cronUrl(): string
    {
        $this->app();
        $url = $this->env->route('cron');
        return $url . (str_contains($url, '?') ? '&' : '?') . 'key=' . $this->cronKey();
    }

    // ---------------------------------------------------------------- HTTP

    public function handleHttp(): void
    {
        if (self::website()) {
            $this->handleWebsite();
            $this->recordRequest('page');
            return;
        }
        $path = $this->requestPath();
        try {
            $this->route($path);
        } catch (\Throwable $e) {
            // Nie Einzelheiten (Pfade, SQL) an Besucher; sie stehen im Fehlerprotokoll des Servers.
            error_log('Kompanie-App: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            if (!headers_sent()) {
                $this->sendError($path, 500, 'internal_error', I18n::t('Es ist ein Fehler aufgetreten. Bitte später erneut versuchen.'));
            }
        }
    }

    private function route(string $path): void
    {
        if (!$this->ready($path)) {
            return;
        }

        // Metadaten für die Anmeldung per OAuth unter /.well-known/ (nur wenn die App an der Wurzel der Domain liegt;
        // sonst finden Programme sie unter der Adresse der API)
        $wellKnown = str_starts_with($path, '/.well-known/') ? $this->app()->oauth()->wellKnownRoute(rtrim($this->http->basePath, '/') . $path) : null;
        if ($wellKnown !== null) {
            $this->sendApi($wellKnown);
        } elseif (str_starts_with($path, '/api/v1/') || $path === '/api/v1') {
            $this->sendApi(substr($path, strlen('/api/v1')) ?: '/');
        } elseif ($path === '/webseite.css') {
            $this->sendWebsiteCss();
        } elseif ($path === '/manifest.webmanifest') {
            $this->sendManifest();
        } elseif ($path === '/sw.js') {
            $this->sendServiceWorker();
        } elseif ($path === '/zuruecksetzen') {
            $this->sendReset();
        } elseif (preg_match('#^/foto/(\d+)/(thumb|large|original)$#', $path, $m)) {
            $this->useMediaTicket($path);
            $this->beginPreview();
            $this->sendPhoto((int) $m[1], $m[2]);
        } elseif (preg_match('#^/foto/(\d+)/(video|einreichung)$#', $path, $m)) {
            $this->useMediaTicket($path);
            $this->beginPreview();
            $this->sendVideo((int) $m[1], $m[2] === 'einreichung');
        } elseif (preg_match('#^/dokument/(\d+)$#', $path, $m)) {
            $this->beginPreview();
            $this->sendDocument((int) $m[1]);
        } elseif (preg_match('#^/abzeichen/(\d+)$#', $path, $m)) {
            $this->beginPreview();
            $this->sendBadge((int) $m[1]);
        } elseif (preg_match('#^/mitgliedsfoto/(\d+)$#', $path, $m)) {
            $this->useMediaTicket($path);
            $this->beginPreview();
            $this->sendMemberPhoto((int) $m[1]);
        } elseif (preg_match('#^/sponsorlogo/(\d+)$#', $path, $m)) {
            $this->beginPreview();
            $app = $this->app();
            $this->sendBody($app->sponsors()->logoForDelivery($app->authContext->currentUser(), (int) $m[1], is_string($_GET['v'] ?? null) ? $_GET['v'] : null));
        } elseif (preg_match('#^/kompanielogo/(\d+)$#', $path, $m)) {
            $this->beginPreview();
            $app = $this->app();
            $this->sendBody($app->companies()->logoForDelivery($app->authContext->currentUser(), (int) $m[1], is_string($_GET['v'] ?? null) ? $_GET['v'] : null));
        } elseif (preg_match('#^/marke/([a-z0-9-]{1,40})$#', $path, $m)) {
            $this->sendBody($this->app()->branding()->imageForDelivery($m[1], $_GET['v'] ?? null));
        } elseif (preg_match('#^/bild/([a-f0-9]{32})$#', $path, $m)) {
            $this->beginPreview();
            $app = $this->app();
            $this->sendBody($app->richImages()->forDelivery($app->authContext->currentUser(), $m[1]));
        } elseif ($path === '/sicherung') {
            $app = $this->app();
            $this->sendBody($app->backupDownload()->forDelivery($app->authContext->currentUser(), ($_GET['verschluesselt'] ?? '') === '1', is_string($_GET['datei'] ?? null) ? $_GET['datei'] : null, ($_GET['protokoll'] ?? '') === '1'));
        } elseif (preg_match('#^/anhang/([a-f0-9]{32})$#', $path, $m)) {
            $this->beginPreview();
            $app = $this->app();
            $this->sendBody($app->attachments()->forDelivery($app->authContext->currentUser(), $m[1]));
        } elseif (preg_match('#^/terminanhang/([a-f0-9]{32})/([A-Za-z0-9_-]{1,200})$#', $path, $m)) {
            $this->beginPreview();
            $app = $this->app();
            $this->sendBody($app->eventAttachments()->forDelivery($app->authContext->currentUser(), $m[1], $m[2]));
        } elseif (preg_match('#^/kalender/(kcf_[A-Za-z0-9_-]{1,80})\.ics$#', $path, $m)) {
            // Kalender-Abo (Issue #571): ohne Anmeldung, das Token in der Adresse ist der Zugang
            $this->sendBody($this->app()->calendarFeed()->forDelivery($m[1]));
        } elseif ($path === '/google/callback') {
            $this->sendGoogleCallback();
        } elseif (preg_match('#^/wordpress/(anmelden|zurueck|abmelden|nachricht)$#', $path, $m)) {
            $this->sendWordPress($m[1]);
        } elseif ($path === '/wordpress/plugin') {
            $this->sendWordPressPlugin();
        } elseif ($path === '/cron') {
            $this->sendCron();
            return;
        } else {
            $this->sendApp();
        }
        $this->afterResponse();
    }

    /** Eingerichtet, config.php lesbar und die Datenbank auf Stand? Sonst ist die Antwort (503) schon verschickt. */
    private function ready(string $path): bool
    {
        if (!$this->installed()) {
            $this->sendNotInstalled($path);
            return false;
        }
        try {
            $this->config()->secret();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: config.php: ' . $e->getMessage());
            $this->sendError($path, 503, 'config_invalid', I18n::t('Die Einrichtung ist unvollständig oder beschädigt (data/config.php). Bitte install.php erneut hochladen und „Reparieren“ wählen.'));
            return false;
        }
        try {
            $this->upgrade();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Datenbank nicht erreichbar: ' . $e->getMessage());
            $this->sendError($path, 503, 'database_unavailable', I18n::t('Die Datenbank ist gerade nicht erreichbar. Bitte später erneut versuchen.'));
            return false;
        }
        return true;
    }

    /**
     * Website (Issue #273), through the entry file in the folder above the program: the home page and the other pages as
     * plain HTML for everyone, without session or cookies. While the area is off, visitors go to the App (if they have one).
     */
    private function handleWebsite(): void
    {
        header(StandaloneWebsiteHost::HEADER . ': 1');
        try {
            if (!$this->ready('/')) {
                return;
            }
            $site = $this->app()->website();
            // Only the website booked: visitors have no App to go to, they see the note „Hier entsteht unsere Webseite“.
            if (!$site->enabled() && !$this->app()->features()->websiteOnly()) {
                header('Cache-Control: no-store');
                header('Location: ' . $this->env->appUrl(), true, 302);
                return;
            }
            // POST only sends the contact form; it needs no session, so there is nothing for a CSRF token to protect.
            $post = $this->http->method() === 'POST';
            $res = $post || in_array($this->http->method(), ['GET', 'HEAD'], true)
                ? $site->render($this->websiteSlug(), $_GET, $post ? $_POST : null, $this->http->clientIp())
                : ['status' => 405];
            if ($res['status'] === 405) {
                header('Allow: GET, HEAD');
                $this->sendPlain(405, I18n::t('Diese Adresse lässt sich nur aufrufen.'));
                return;
            }
            http_response_code($res['status']);
            if ($res['location'] !== null) {
                header('Cache-Control: no-cache');
                header('Location: ' . $res['location']);
                return;
            }
            header('Content-Type: ' . ($res['type'] ?? 'text/html; charset=utf-8'));
            if (isset($res['file'])) {
                // Only a–z, 0–9 and hyphens (Slug), so no quoting is needed.
                header('Content-Disposition: attachment; filename="' . $res['file'] . '"');
            }
            // Always fresh (upcoming events, countdown), but without personal data: no-cache, not no-store.
            header('Cache-Control: no-cache');
            $this->securityHeaders();
            header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' data:; media-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
            echo $res['html'];
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Webseite: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            if (!headers_sent()) {
                $this->sendPlain(500, I18n::t('Es ist ein Fehler aufgetreten. Bitte später erneut versuchen.'));
            }
            return;
        }
        $this->afterResponse();
    }

    /** Which page of the website: ?page=<name>, or the path below the folder of the entry file; empty for the home page. */
    private function websiteSlug(): string
    {
        if (isset($_GET['page'])) {
            return is_string($_GET['page']) ? $_GET['page'] : '-';
        }
        $path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
        $base = self::basePath($_SERVER);
        $path = str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
        return trim((string) preg_replace('#^index\.php#', '', $path), '/');
    }

    /** Stylesheet of the website; with the version from its address a year in the browser cache. */
    private function sendWebsiteCss(): void
    {
        $app = $this->app();
        $css = $app->website()->stylesheet();
        $current = \KompanieApp\Core\Website\WebsiteRenderer::stylesheetVersion($app);
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: ' . (($_GET['v'] ?? null) === $current ? 'public, max-age=31536000, immutable' : 'public, max-age=300'));
        $this->securityHeaders();
        echo $css;
    }

    /**
     * Vorschau „App als Rolle ansehen“ (Issue #63) für Bilder, Dokumente und Abzeichen: Der Browser lädt sie ohne den
     * Header der App, ihre Adressen tragen deshalb ?vorschau=… (der Kern prüft, ob die Person Admin ist).
     */
    private function beginPreview(): void
    {
        $this->app()->preview()->begin(Preview::valueFrom($this->http->header(Preview::HEADER), $_GET[Preview::QUERY] ?? null));
    }

    /** Pfad der Anfrage, z. B. /api/v1/me – aus ?r= oder aus der umgeschriebenen Adresse. */
    public function requestPath(): string
    {
        if (isset($_GET['r']) && is_string($_GET['r'])) {
            $path = $_GET['r'];
        } else {
            // Erst dekodieren, dann vergleichen: SCRIPT_NAME ist dekodiert (z. B. „/mein verein/“).
            $uri = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
            $base = $this->http->basePath;
            $path = str_starts_with($uri, $base) ? substr($uri, strlen($base)) : $uri;
            $path = (string) preg_replace('#^index\.php#', '', $path);
        }
        $path = '/' . ltrim($path, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /** Anfragen von Programmen bei der Anmeldung per OAuth: ohne Cookie und CSRF-Token, Tokens auch als Formular */
    private const OAUTH_FORM_PATHS = ['/oauth/token', '/oauth/register'];

    private function sendApi(string $path): void
    {
        $method = $this->http->method();
        header('Cache-Control: no-store');
        // Daten der App (auch öffentliche wie Mitgliederliste und Ämter) nicht in Suchmaschinen (Issue #112).
        header('X-Robots-Tag: noindex');
        $this->securityHeaders();
        try {
            // Erst Herkunft, Inhaltstyp und CSRF-Token prüfen, dann den Inhalt lesen. Ausnahme: Tokens holen und Programm
            // eintragen bei der Anmeldung per OAuth (Programme ohne Cookie; Tokens kommen nach OAuth als Formular).
            $oauth = in_array($path, self::OAUTH_FORM_PATHS, true);
            // Der MCP-Endpunkt gilt nur mit Zugriffstoken (nie mit dem Cookie); KI-Assistenten dürfen eine eigene Herkunft
            // (Origin) mitschicken.
            if (!$oauth && $path !== Api::MCP_PATH) {
                $this->auth()->verifyRequest();
            }
            $body = [];
            $raw = (string) file_get_contents('php://input');
            $type = strtolower(trim(explode(';', (string) $this->http->header('Content-Type'))[0]));
            if ($raw !== '' && $oauth && $type === 'application/x-www-form-urlencoded') {
                parse_str($raw, $form);
                $body = array_filter($form, 'is_string');
            } elseif ($raw !== '') {
                $body = json_decode($raw, true);
                if (!is_array($body)) {
                    throw ApiError::invalid(I18n::t('Die Anfrage enthält kein gültiges JSON.'));
                }
            }
            if ($path === '/config') {
                // Vor dem Erzeugen der Antwort, damit das CSRF-Token zur neuen Sitzung passt.
                $this->sessions()->maybeRenew();
                $this->sessions()->seen();
            }
            $query = $_GET;
            unset($query['r']);
            $res = $this->app()->api()->handle(new Request($method, $path, $query, $body, [], $this->http->clientIp(), $this->http->header(Preview::HEADER), $this->http->header(I18n::HEADER), Request::bearerFrom($this->http->header('Authorization')), Request::headersFrom(fn (string $name): ?string => $this->http->header($name))));
        } catch (ApiError $e) {
            $res = Response::error($e);
        }
        http_response_code($res->status);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($res->headers as $k => $v) {
            header($k . ': ' . $v);
        }
        // Ohne Inhalt (z. B. 202 auf eine Benachrichtigung an den MCP-Endpunkt)
        if ($res->status === 202 && $res->data === null) {
            return;
        }
        echo json_encode($res->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function sendManifest(): void
    {
        $app = $this->app();
        $c = $app->config;
        $icons = $app->env->appUrl() . 'app/icons/';
        header('Content-Type: application/manifest+json; charset=utf-8');
        // Adressen hängen ohne fest eingetragene base_url von der Anfrage ab: nicht in fremden Caches speichern.
        // Immer neu prüfen (mit ETag meist 304): Chrome übernimmt Änderungen (Icons, Ausrichtung) in installierte Apps
        // nur, wenn es beim Abgleich das neue Manifest bekommt.
        header('Cache-Control: private, no-cache');
        $this->securityHeaders();
        $body = (string) json_encode([
            'name' => $c->name(),
            'short_name' => $c->shortName(),
            'description' => $c->description(),
            'lang' => I18n::base(),
            'start_url' => $app->env->appUrl(),
            'scope' => $app->env->appUrl(),
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#ffffff',
            'theme_color' => $c->primaryColor(),
            'icons' => $app->branding()->manifestIcons() ?? ManifestIcons::entries($icons, $this->appDir() . '/icons', $app->testCopy),
            'share_target' => ShareTarget::entry($app->env->appUrl()),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($this->notModified(FileCache::contentEtag($body))) {
            return;
        }
        echo $body;
    }

    /** Daten der App auf dem Gerät zurücksetzen (Http\DeviceReset): nur per POST von der eigenen Seite, ohne Anmeldung. */
    private function sendReset(): void
    {
        $app = $this->app();
        $loggedIn = $app->authContext->currentUser() !== null;
        $in = DeviceReset::parse((string) file_get_contents('php://input'));
        // Grund festhalten (Domain\LoginProblemLog), bevor das Zurücksetzen das Cookie löscht. Ein Sitzungs-Cookie ohne
        // Anmeldung gehört zu einer beendeten oder unbekannten Sitzung; welches Konto, weiß der Server dann nicht mehr.
        if (DeviceReset::fromOwnPage($this->http->method(), $this->http->header('Sec-Fetch-Site')) && !$loggedIn) {
            $sent = $this->http->cookie(Sessions::COOKIE) !== null ? 1 : 0;
            $facts = ['sent' => $sent, 'other' => 0, 'reason' => $sent > 0 ? 'unknown_session' : null];
            (new LoginProblemLog($app))->note($in['step'], $in['client'], $facts, null, (string) $this->http->header('User-Agent'));
        }
        $reset = DeviceReset::allowed($this->http->method(), $this->http->header('Sec-Fetch-Site'), $loggedIn, $in['step']);
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        if ($reset) {
            header('Clear-Site-Data: ' . DeviceReset::HEADER_VALUE);
        }
        echo json_encode(['reset' => $reset]);
    }

    /** Normalerweise liefert der Webserver sw.js direkt; das hier ist der Weg über index.php. */
    private function sendServiceWorker(): void
    {
        $file = is_file($this->root . '/sw.js') ? $this->root . '/sw.js' : $this->appDir() . '/sw.js';
        if (!is_file($file)) {
            $this->sendPlain(404, I18n::t('Nicht gefunden.'));
            return;
        }
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-cache');
        header('Service-Worker-Allowed: ' . $this->http->basePath);
        // Der Browser prüft sw.js bei jedem Start der App: mit ETag meist nur 304 ohne Inhalt (Issue #18).
        if ($this->notModified(FileCache::etag('sw.js', $file))) {
            return;
        }
        header('Content-Length: ' . filesize($file));
        readfile($file);
    }

    private function sendPhoto(int $id, string $size): void
    {
        $app = $this->app();
        $this->securityHeaders();
        // Sitzung und Konto nur, wenn nötig (Wartungsmodus, interne Bilder): öffentliche Bilder ohne diese Abfragen.
        if ($app->maintenance()->active() && $app->maintenance()->blocks($app->authContext->currentUser())) {
            http_response_code(503);
            header('Cache-Control: no-store');
            return;
        }
        $res = $app->gallery()->deliverPhoto($id, $size, $app->galleryAccess());
        if (isset($res['placeholder'])) {
            // Noch nicht aufbereitet: Platzhalter, nicht speichern, später erneut versuchen.
            http_response_code($res['status']);
            header('Content-Type: image/svg+xml');
            header('Cache-Control: no-store');
            header('Retry-After: ' . (int) ($res['retryAfter'] ?? 30));
            echo $res['placeholder'];
            return;
        }
        if ($res['status'] !== 200) {
            http_response_code($res['status']);
            return;
        }
        // Siehe WordPress-Adapter: Bilder können später nach „intern“ verschoben werden.
        // In der Vorschau (Issue #63) nie speichern.
        header('Cache-Control: ' . $app->preview()->cacheControl($res['intern'] ? 'private, max-age=86400' : 'public, max-age=3600'));
        if ($this->notModified($res['etag'] ?? null)) {
            return;
        }
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($res['file']));
        readfile($res['file']);
    }

    /**
     * Galerievideo (Issue #182): Ausschnitt aus Drive oder der eigenen Ablage, Status und Bereich wie im Kern
     * festgelegt; mit $submission das Video einer offenen Einreichung (nur für Prüfende, Issue #350).
     */
    private function sendVideo(int $id, bool $submission = false): void
    {
        $app = $this->app();
        $this->securityHeaders();
        if ($app->maintenance()->active() && $app->maintenance()->blocks($app->authContext->currentUser())) {
            http_response_code(503);
            header('Cache-Control: no-store');
            return;
        }
        // Die Daten aus Drive gleich weitergeben (nicht puffern oder komprimieren, sonst wartet der Browser).
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        @ini_set('zlib.output_compression', '0');
        $access = $submission
            ? static fn (): array => [$app->can(\KompanieApp\Core\Auth\Capability::ViewSubmissions), $app->authContext->currentUser() !== null]
            : $app->galleryAccess();
        $deliver = $submission ? $app->gallerySubmissions()->deliverVideo(...) : $app->gallery()->deliverVideo(...);
        $res = $deliver(
            $id,
            $this->http->header('Range'),
            $access,
            static function (array $head) use ($app): void {
                http_response_code(206);
                header('Accept-Ranges: bytes');
                header('Content-Range: ' . $head['contentRange']);
                header('Cache-Control: ' . $app->preview()->cacheControl($head['intern'] ? 'private, max-age=86400' : 'public, max-age=3600'));
                header('ETag: ' . $head['etag']);
                header('Content-Type: ' . $head['mime']);
                header('Content-Length: ' . $head['length']);
                header('X-Accel-Buffering: no');
                flush();
            },
            static function (string $chunk): bool {
                echo $chunk;
                flush();
                return connection_aborted() === 0;
            },
        );
        if (!empty($res['sent'])) {
            return;
        }
        http_response_code($res['status']);
        header('Accept-Ranges: bytes');
        if (isset($res['contentRange'])) {
            header('Content-Range: ' . $res['contentRange']);
        }
        header('Cache-Control: no-store');
        if (isset($res['retryAfter'])) {
            header('Retry-After: ' . (int) $res['retryAfter']);
        }
    }

    /**
     * Bedingter Abruf: ETag setzen und bei passendem If-None-Match mit 304 ohne Inhalt antworten.
     * Erst aufrufen, wenn die Rechte geprüft sind und Cache-Control gesetzt ist.
     */
    private function notModified(?string $etag): bool
    {
        if ($etag === null) {
            return false;
        }
        header('ETag: ' . $etag);
        if (!FileCache::matches($etag, $this->http->header('If-None-Match'))) {
            return false;
        }
        http_response_code(304);
        return true;
    }

    /** Dokument (Issue #2): PDFs und Bilder inline, Office-Dateien als Download. */
    private function sendDocument(int $id): void
    {
        $app = $this->app();
        $res = $app->documents()->forDelivery($app->authContext->currentUser(), $id, is_string($_GET['v'] ?? null) ? $_GET['v'] : null);
        $this->securityHeaders();
        header('Cache-Control: private, no-cache');
        if ($res['status'] !== 200 || !isset($res['path'], $res['mime'], $res['disposition'])) {
            http_response_code($res['status']);
            return;
        }
        // Aktuelle Fassung: ein Jahr (die Adresse wechselt mit jeder neuen Fassung), sonst jedes Mal prüfen.
        header('Cache-Control: ' . ($res['cache_control'] ?? 'private, no-cache'));
        header('X-Robots-Tag: noindex');
        if ($this->notModified($res['etag'] ?? null)) {
            return;
        }
        header('Content-Type: ' . $res['mime']);
        header('Content-Length: ' . filesize($res['path']));
        header('Content-Disposition: ' . $res['disposition']);
        readfile($res['path']);
    }

    /** Abzeichen (Issue #17): Status und Header wie im Kern festgelegt (SVG mit strenger CSP). */
    private function sendBadge(int $id): void
    {
        $app = $this->app();
        $v = is_string($_GET['v'] ?? null) ? $_GET['v'] : null;
        $s = is_string($_GET['s'] ?? null) ? $_GET['s'] : null;
        $res = $app->ranks()->badgeForDelivery($app->authContext->currentUser(), $id, $v, $s);
        $this->securityHeaders();
        http_response_code($res['status']);
        foreach ($res['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($res['status'] === 200 && FileCache::matches($res['headers']['ETag'] ?? null, $this->http->header('If-None-Match'))) {
            http_response_code(304);
            return;
        }
        if ($res['status'] === 200 && isset($res['path'])) {
            header('Content-Length: ' . filesize($res['path']));
            readfile($res['path']);
        }
    }

    /** Foto eines Mitglieds: Status, Header und Inhalt wie im Kern festgelegt. */
    private function sendMemberPhoto(int $id): void
    {
        $app = $this->app();
        $v = is_string($_GET['v'] ?? null) ? $_GET['v'] : null;
        $s = is_string($_GET['s'] ?? null) ? $_GET['s'] : null;
        $this->sendBody($app->memberPhotos()->forDelivery($app->authContext->currentUser(), $id, $v, $s));
    }

    /**
     * Antwort mit Inhalt aus dem Kern (Fotos der Mitglieder, Bilder in formatierten Inhalten): Status, Header, Inhalt.
     *
     * @param array{status: int, headers: array<string, string>, body?: string} $res
     */
    private function sendBody(array $res): void
    {
        $this->securityHeaders();
        http_response_code($res['status']);
        foreach ($res['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($res['status'] === 200 && FileCache::matches($res['headers']['ETag'] ?? null, $this->http->header('If-None-Match'))) {
            http_response_code(304);
            return;
        }
        if ($res['status'] === 200 && isset($res['body'])) {
            header('Content-Length: ' . strlen($res['body']));
            echo $res['body'];
        } elseif ($res['status'] === 200 && isset($res['path'])) {
            header('Content-Length: ' . filesize($res['path']));
            readfile($res['path']);
        } elseif ($res['status'] === 200 && isset($res['write'])) {
            // Stück für Stück an den Browser (Datensicherung): ohne Puffer, mit Zeit für große Sicherungen.
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            $out = fopen('php://output', 'wb');
            try {
                ($res['write'])($out);
            } catch (\Throwable $e) {
                // Kopf ist schon gesendet: Die Datei bleibt unvollständig (ungültiges JSON, das Einspielen lehnt sie ab).
                error_log('Kompanie-App: Sicherung nicht vollständig heruntergeladen: ' . $e->getMessage());
            } finally {
                fclose($out);
            }
        }
    }

    private function sendCron(): void
    {
        // Schlüssel im Header (Selbstaufruf: X-Kompanie-Cron; Cronjob des Hosters: X-Kompanie-Cron-Key, landet nicht
        // im Zugriffsprotokoll des Webservers) oder als Parameter (Cronjob des Hosters, wenn er nur eine Adresse nimmt).
        // Der erste nicht leere: Ein leer mitgeschickter Header verdeckt den Schlüssel nicht.
        $header = $this->http->header('X-Kompanie-Cron'); // gesetzt: Selbstaufruf (runDueTasks unten)
        $key = ($header ?: $this->http->header('X-Kompanie-Cron-Key')) ?: (is_string($_GET['key'] ?? null) ? $_GET['key'] : '');
        header('Cache-Control: no-store');
        if (!hash_equals($this->cronKey(), $key)) {
            $this->sendPlain(403, I18n::t('Falscher Schlüssel.'));
            return;
        }
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        ob_start(); // für flushResponse(): Länge der Antwort
        $this->sendPlain(200, 'OK');
        // Der Aufrufer (Selbstaufruf, wget/curl des Hosters) soll nicht auf die Aufgaben warten.
        if (!$this->finishResponse()) {
            $this->flushResponse();
        }
        $this->runDueTasks($header !== null && $header !== '' ? 'spawn' : 'cron');
    }

    private function sendApp(): void
    {
        header('Cache-Control: no-store');
        // Mit fest eingetragener Adresse: andere Schreibweisen (z. B. mit/ohne www) dorthin umleiten,
        // sonst lehnt die Herkunftsprüfung die Anmeldung als „fremde Seite“ ab. Hinter einem Proxy
        // zählt X-Forwarded-Host; 302 statt 301, damit Browser eine falsche Umleitung nicht dauerhaft merken.
        $base = $this->config()->baseUrl();
        $baseHost = strtolower((string) parse_url($base, PHP_URL_HOST));
        $hosts = array_map(static fn ($h): string => strtolower((string) preg_replace('/:\d+$/', '', trim((string) $h))), array_filter([
            $this->http->host(), ...explode(',', (string) $this->http->header('X-Forwarded-Host')),
        ]));
        if ($base !== '' && $this->http->method() === 'GET' && !in_array($baseHost, $hosts, true)) {
            header('Location: ' . $base, true, 302);
            return;
        }
        $file = $this->appDir() . '/index.html';
        if (!is_readable($file)) {
            $this->sendPlain(500, I18n::t('Die App wurde noch nicht gebaut (app/index.html fehlt).'));
            return;
        }
        $app = $this->app();
        // Wer die App öffnet, bleibt angemeldet: dauerhafte Sitzung bei Bedarf verlängern.
        $this->sessions()->maybeRenew();
        $nonce = base64_encode(random_bytes(16));
        $config = json_encode($app->api()->config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $head = sprintf(
            '<link rel="manifest" href="%s"><script nonce="%s">window.KOMPANIE_CONFIG=%s;</script>',
            htmlspecialchars($this->env->route('manifest.webmanifest'), ENT_QUOTES),
            $nonce,
            $config,
        );
        $html = (string) file_get_contents($file);
        // Basissprache der Kompanie; die Sprache der Person setzt die App beim Start (i18n.ts)
        $html = str_replace('<html lang="de">', '<html lang="' . I18n::base() . '">', $html);
        // Relative Pfade aus dem Vite-Build (base: './') auf das App-Verzeichnis umbiegen.
        $base = htmlspecialchars($app->env->appUrl() . 'app/', ENT_QUOTES);
        // Testsystem: auch das Symbol im Browser-Tab und auf dem iPhone mit Kennzeichnung (wie im Manifest)
        if ($app->testCopy) {
            $html = str_replace('./' . ManifestIcons::DIR, './' . ManifestIcons::DIR . ManifestIcons::TEST_DIR, $html);
        }
        $html = str_replace(['"./', "'./"], ['"' . $base, "'" . $base], $html);
        // Eigener Name, eigene Farben und eigenes Logo (Einstellungen → Aussehen)
        $html = $app->branding()->applyToPage($html);
        $pos = stripos($html, '<head>');
        $html = $pos === false ? $head . $html : substr_replace($html, $head, $pos + 6, 0);

        header('Content-Type: text/html; charset=utf-8');
        $this->securityHeaders();
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$nonce'; style-src 'self' 'unsafe-inline'; "
            // media-src blob: Standbild eines Videos vor dem Hochladen (Issue #350), im Browser aus der gewählten Datei
            . "img-src 'self' data: blob: https:; media-src 'self' blob:; font-src 'self' data:; connect-src 'self'; frame-src https:; worker-src 'self'; "
            . "manifest-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
        echo $html;
    }

    private function sendNotInstalled(string $path): void
    {
        $msg = I18n::t('Die Kompanie-App ist hier noch nicht eingerichtet. Bitte install.php hochladen und im Browser öffnen.');
        if (str_starts_with($path, '/api/')) {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['code' => 'not_installed', 'message' => $msg], JSON_UNESCAPED_UNICODE);
            return;
        }
        $this->sendPlain(503, $msg);
    }

    /** Fehler als JSON (API) oder als Text (alles andere). */
    /**
     * Rückkehr von Google nach „Mit Google verbinden“ (Weiterleitungs-URI, siehe StandaloneEnvironment). Der Kern prüft
     * Admin, Sitzung und state und tauscht den Code ein; danach geht es in die App zu den Einstellungen, die das
     * Ergebnis anzeigen. Ohne angemeldeten Admin nur eine Meldung.
     */
    private function sendGoogleCallback(): void
    {
        $app = $this->app();
        header('Cache-Control: no-store');
        // Code und state nicht als Referrer weitergeben.
        header('Referrer-Policy: no-referrer');
        $query = $_GET;
        unset($query['r']);
        try {
            $app->googleConnect()->callback($query);
        } catch (ApiError $e) {
            $this->sendPlain($e->status, $e->getMessage());
            return;
        }
        header('Location: ' . $app->googleConnect()->appReturnUrl(), true, 303);
    }

    public function wordPressLink(): WordPressLink
    {
        $this->app();
        return $this->link ?? throw new \LogicException('App nicht zusammengesetzt.');
    }

    /** Das Plugin „Kompanie-Verbindung“ zum Herunterladen (Einstellungen → WordPress) */
    private function sendWordPressPlugin(): void
    {
        $file = $this->app()->authContext->currentUser()?->can(Capability::ManageSettings) === true ? (new PluginPackage($this->root))->file() : null;
        $this->sendBody($file === null ? ['status' => 404, 'headers' => ['Cache-Control' => 'no-store']] : ['status' => 200, 'path' => $file, 'headers' => [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . PluginPackage::FILE . '"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]]);
    }

    private function websiteContent(): WebsiteContent
    {
        return new WebsiteContent($this->app(), $this->config()->secret());
    }

    /**
     * Bild oder Video der App auf der verbundenen Webseite: Wer es dort sieht, hat hier keine Sitzung; der Zugang steht in
     * der Adresse und gilt nur für diese Datei. Eine eigene Sitzung geht vor.
     */
    private function useMediaTicket(string $path): void
    {
        $ticket = $_GET[WebsiteContent::TICKET] ?? null;
        if ($ticket === null || !$this->wordPressLink()->active() || $this->app()->authContext->currentUser() !== null) {
            return;
        }
        $id = $this->websiteContent()->ticketHolder($path, $ticket);
        $user = $id !== null ? $this->users()->find($id) : null;
        if ($user !== null) {
            $this->auth()->actAs($user);
        }
    }

    /** Verbindung mit WordPress (WordPressLogin) */
    private function sendWordPress(string $step): void
    {
        $app = $this->app();
        $link = $this->wordPressLink();
        $login = new WordPressLogin($app, $link, $this->sync ?? throw new \LogicException('App nicht zusammengesetzt.'), $this->auth(), $this->sessions(), $this->users(), $this->http, $this->websiteContent(), $this->linkedNews ?? throw new \LogicException('App nicht zusammengesetzt.'), new LinkedApi($app, $this->auth(), $this->users(), $this->sync), new PluginPackage($this->root));
        header('Cache-Control: no-store');
        // Einmalcode und state nicht als Referrer weitergeben.
        header('Referrer-Policy: no-referrer');
        if ($step === 'nachricht') {
            $res = $login->message((string) file_get_contents('php://input'), (string) $this->http->header(WordPressLink::SIGNATURE_HEADER));
            http_response_code($res['status']);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($res['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }
        if ($this->http->method() !== 'GET') {
            header('Allow: GET');
            $this->sendPlain(405, I18n::t('Diese Adresse lässt sich nur aufrufen.'));
            return;
        }
        try {
            $target = match ($step) {
                'anmelden' => $login->begin(),
                'zurueck' => $login->finish($_GET),
                default => $login->logout($_GET),
            };
        } catch (\DomainException $e) {
            $this->sendPlain(502, $e->getMessage());
            return;
        }
        header('Location: ' . $target, true, 303);
    }

    private function sendError(string $path, int $status, string $code, string $message): void
    {
        if (str_starts_with($path, '/api/')) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            $this->securityHeaders();
            echo json_encode(['code' => $code, 'message' => $message], JSON_UNESCAPED_UNICODE);
            return;
        }
        $this->sendPlain($status, $message);
    }

    private function sendPlain(int $status, string $text): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        $this->securityHeaders();
        echo $text;
    }

    private function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-Frame-Options: SAMEORIGIN');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        // HSTS: der Browser ruft danach ein halbes Jahr alles unter diesem Host nur noch über HTTPS auf. Nur über HTTPS
        // (über HTTP ignorieren Browser den Header ohnehin), ohne includeSubDomains (andere Subdomains des Vereins) und
        // von sich aus nur, wenn die App den Host allein hat (liegt im Wurzelverzeichnis): In einem Unterordner gälte
        // es auch für die anderen Seiten des Vereins unter demselben Host. 'hsts' => true/false in config.php
        // schaltet es immer ein bzw. aus.
        if ($this->http->isHttps() && $this->hstsEnabled()) {
            header('Strict-Transport-Security: max-age=15552000');
        }
    }

    private function hstsEnabled(): bool
    {
        try {
            $set = $this->config()->hsts();
        } catch (\Throwable) {
            $set = null; // noch nicht eingerichtet
        }
        // Die eingetragene Adresse gilt vor der Anfrage (hinter einem Proxy, der den Pfad umschreibt, sieht PHP „/“).
        try {
            $base = $this->config()->baseUrl();
        } catch (\Throwable) {
            $base = '';
        }
        return $set ?? (parse_url($base !== '' ? $base : $this->http->baseUrl(), PHP_URL_PATH) ?: '/') === '/';
    }

    public function appDir(): string
    {
        return $this->root . '/app';
    }

    /**
     * Nach der Antwort: fällige Aufgaben (Pseudo-Cron). Ob etwas fällig ist, steht in den
     * Einstellungen (keine eigene Abfrage, siehe PseudoScheduler). Wo der Server die Antwort vorab
     * abschließen kann (PHP-FPM, LiteSpeed), direkt hier; sonst über einen Aufruf der
     * Cron-Adresse im Hintergrund, auf den der Besucher nicht wartet.
     */
    private function afterResponse(): void
    {
        $this->recordRequest(str_starts_with($this->requestPath(), '/api/') ? 'app-api' : 'app');
        try {
            if (!$this->scheduler()->anyDue()) {
                return;
            }
            if ($this->finishResponse()) {
                ignore_user_abort(true);
                $this->runDueTasks('request');
            } else {
                $this->spawnCron();
            }
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Aufgaben: ' . $e->getMessage());
        }
    }

    /** Anfragen-Protokoll (RequestLogService), wenn ein Admin es eingeschaltet hat; vor den Hintergrundaufgaben, damit die Dauer stimmt */
    private function recordRequest(string $kind): void
    {
        try {
            $app = $this->app;
            if ($app === null || !$app->requestLog()->active()) {
                return;
            }
            $text = static fn (string $key): string => is_string($_SERVER[$key] ?? null) ? $_SERVER[$key] : '';
            $start = is_numeric($_SERVER['REQUEST_TIME_FLOAT'] ?? null) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(true);
            $app->requestLog()->record([
                'at' => $start,
                'kind' => $kind,
                'method' => $this->http->method(),
                'uri' => $text('REQUEST_URI'),
                'ms' => (int) round((microtime(true) - $start) * 1000),
                'status' => (int) http_response_code(),
                'auth' => $app->authContext->currentUser() !== null,
                'agent' => $text('HTTP_USER_AGENT'),
                'ip' => $text('REMOTE_ADDR'),
            ]);
        } catch (\Throwable) {
            // Das Protokoll darf keine Anfrage stören.
        }
    }

    /** Kann der Server die Antwort abschließen und danach weiterarbeiten (PHP-FPM, LiteSpeed)? */
    public static function canFinishResponse(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    private function finishResponse(): bool
    {
        if (function_exists('fastcgi_finish_request')) {
            return fastcgi_finish_request();
        }
        if (function_exists('litespeed_finish_request')) {
            return litespeed_finish_request();
        }
        return false;
    }

    /**
     * Ohne PHP-FPM: die Antwort mit Länge und „Connection: close“ vollständig schicken, damit der
     * Aufrufer nicht auf das Ende des Skripts wartet. Wirkt nicht, wenn der Webserver die Ausgabe
     * selbst puffert (z. B. zum Komprimieren); dann wartet der Aufrufer wie bisher.
     */
    private function flushResponse(): void
    {
        if (headers_sent()) {
            return;
        }
        // Innere Puffer in den äußersten übernehmen; dessen Inhalt ist die ganze Antwort.
        while (ob_get_level() > 1) {
            ob_end_flush();
        }
        if (ob_get_level() === 0) {
            return; // ohne Ausgabepuffer ist die Länge nicht bekannt
        }
        header('Content-Length: ' . (int) ob_get_length());
        header('Connection: close');
        ob_end_flush();
        flush();
    }

    /**
     * Ruft die eigene Cron-Adresse im Hintergrund auf, ohne auf die Antwort zu warten: Verbindung
     * aufbauen, Anfrage schreiben, schließen. Nur mit fest eingetragener Adresse (base_url aus
     * config.php), nie mit der Adresse aus der Anfrage (Host-Header). Der Schlüssel geht im Header,
     * nicht in der Adresse.
     *
     * Höchstens einmal pro Minute. Kommt ein Aufruf nicht an (keine Verbindung, vom Hoster gesperrt,
     * die Cron-Adresse meldet sich nicht), zählt das als Fehlschlag; dann wird es seltener versucht
     * (bis einmal pro Stunde), und die Statusseite empfiehlt einen Cronjob.
     */
    private function spawnCron(): void
    {
        $base = $this->config()->baseUrl();
        if ($base === '') {
            return;
        }
        $settings = $this->settings();
        $state = $settings->get(self::CRON_SPAWN_SETTING);
        $state = is_array($state) ? $state : [];
        $at = (int) ($state['at'] ?? 0);
        $failures = (int) ($state['failures'] ?? 0);
        $error = (string) ($state['error'] ?? '');
        $checked = !empty($state['checked']);
        $runs = $settings->get(self::CRON_RUNS_SETTING);
        $arrived = is_array($runs) ? (int) ($runs['spawn'] ?? 0) : 0;
        $now = time();
        if ($at > 0 && !$checked) {
            // Ist der letzte Selbstaufruf angekommen? Er vermerkt sich in CRON_RUNS_SETTING.
            if ($arrived >= $at) {
                $failures = 0;
                $error = '';
            } elseif ($now - $at >= 60) {
                $failures++;
                $error = 'Der Aufruf der eigenen Cron-Adresse kam nicht an.';
            } else {
                return; // vielleicht läuft er noch
            }
            $checked = true;
        }
        if ($now - $at < min(self::SPAWN_MAX_BACKOFF, 60 * 2 ** min($failures, 6))) {
            if ($checked !== !empty($state['checked'])) {
                $settings->set(self::CRON_SPAWN_SETTING, ['at' => $at, 'failures' => $failures, 'error' => $error, 'checked' => true]);
            }
            return;
        }
        $url = $this->config()->urlMode() === 'rewrite' ? $base . 'cron' : $base . 'index.php?r=/cron';
        try {
            $sent = self::fireAndForget($url, ['X-Kompanie-Cron' => $this->cronKey()], self::SPAWN_TIMEOUT);
        } catch (\Throwable $e) {
            // z. B. stream_socket_client vom Hoster abgeschaltet: wie ein Fehlschlag behandeln (seltener versuchen, Statusseite)
            $sent = 'Der Selbstaufruf ist auf diesem Server nicht möglich (' . $e->getMessage() . ').';
        }
        if ($sent !== null) {
            $failures++;
            $error = $sent;
        }
        $settings->set(self::CRON_SPAWN_SETTING, ['at' => $now, 'failures' => $failures, 'error' => $error, 'checked' => $sent !== null]);
    }

    /**
     * Schickt eine GET-Anfrage und schließt die Verbindung, ohne auf die Antwort zu warten.
     *
     * @param array<string, string> $headers
     * @return string|null null, wenn gesendet, sonst die Fehlermeldung
     */
    public static function fireAndForget(string $url, array $headers, float $timeout): ?string
    {
        $u = parse_url($url);
        $scheme = strtolower((string) ($u['scheme'] ?? ''));
        $host = (string) ($u['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'Ungültige Adresse.';
        }
        $port = (int) ($u['port'] ?? ($scheme === 'https' ? 443 : 80));
        // Bei https gilt die Zeit für den Verbindungsaufbau und für TLS. Das Zertifikat wird wie
        // üblich geprüft: Der Cron-Schlüssel geht im Header mit.
        $target = ($scheme === 'https' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($fp === false) {
            return 'Keine Verbindung zur eigenen Adresse' . ($errstr !== '' ? ' (' . $errstr . ')' : '') . '.';
        }
        $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        $request = 'GET ' . $path . " HTTP/1.1\r\nHost: " . $host . (isset($u['port']) ? ':' . $port : '')
            . "\r\nUser-Agent: Kompanie-App\r\nConnection: close\r\n";
        foreach ($headers as $k => $v) {
            $request .= $k . ': ' . $v . "\r\n";
        }
        $request .= "\r\n";
        stream_set_timeout($fp, 0, (int) ($timeout * 1000000));
        $written = @fwrite($fp, $request);
        fclose($fp);
        return $written === strlen($request) ? null : 'Die Anfrage an die eigene Adresse ließ sich nicht senden.';
    }

    private static function tempDir(string $data): string
    {
        $dir = $data . '/tmp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return is_dir($dir) && is_writable($dir) ? $dir : '';
    }
}
