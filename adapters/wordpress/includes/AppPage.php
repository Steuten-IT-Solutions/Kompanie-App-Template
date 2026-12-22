<?php

declare(strict_types=1);

namespace KompanieApp\WordPress;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Preview;
use KompanieApp\Core\Domain\LoginProblemLog;
use KompanieApp\Core\Http\DeviceReset;
use KompanieApp\Core\Http\FileCache;
use KompanieApp\Core\Http\ManifestIcons;
use KompanieApp\Core\Http\ShareTarget;
use KompanieApp\Core\I18n\I18n;

/**
 * Liefert die PWA unter /app/ aus.
 *
 * /app/                      → App (Gäste sehen die öffentliche Ansicht)
 * /app/manifest.webmanifest  → Web-App-Manifest
 * /app/sw.js                 → Service Worker (Bereich /app/)
 * /app/foto/<id>/<größe>     → Galeriebild (interne nur für Mitglieder)
 * /app/foto/<id>/video       → Galerievideo in Ausschnitten aus Drive oder der eigenen Ablage (Range; interne nur für Mitglieder)
 * /app/foto/<id>/einreichung → Video einer offenen Einreichung zum Prüfen (view_submissions, Issue #350)
 * /app/dokument/<id>?v=…     → Dokument (nur für Mitglieder, die es sehen dürfen)
 * /app/abzeichen/<id>?v=…&s=… → Abzeichen eines Dienstgrads (angemeldet mit Mitgliederbereich oder Kalender)
 * /app/mitgliedsfoto/<id>?v=…&s=… → Foto eines Mitglieds (die Person selbst und wer Mitglieder verwaltet)
 * /app/sponsorlogo/<id>?v=…  → Logo eines Sponsors (wer die Sponsoren sehen darf, anfangs auch ohne Anmeldung)
 * /app/kompanielogo/<id>?v=… → Logo einer Kompanie (wer die Kompanien sehen darf, anfangs auch ohne Anmeldung)
 * /app/bild/<kennung>        → Bild in formatiertem Inhalt (Signatur, Schwarzes Brett; wer den Inhalt sehen darf)
 * /app/anhang/<kennung>      → Dateianhang (Schwarzes Brett, E-Mails; wer den Inhalt sehen darf), immer als Download
 * /app/terminanhang/<termin>/<datei> → Anhang eines Google-Termins aus Drive (wer den internen Kalender sieht)
 * /app/sicherung             → Datensicherung herunterladen (nur Admins), Stück für Stück geschrieben;
 *                              ?datei=<Name>: eine Sicherung, die auf dem Server liegt
 * /app/csrf                  → neues CSRF-Token (REST-Nonce) für angemeldete Benutzer
 * /app/<anderes>             → App (z. B. /app/installieren/ zum Weitergeben)
 *
 * Die gebauten JS/CSS-Dateien liegen in app/ und werden direkt als statische Dateien ausgeliefert.
 */
final class AppPage
{
    public const QUERY_VAR = 'kompanie_app';

    /** Daten der App auf dem Gerät zurücksetzen (Http\DeviceReset) */
    public const RESET_PATH = 'zuruecksetzen';

    public static function init(): void
    {
        add_action('init', [self::class, 'addRewriteRules']);
        add_filter('query_vars', static function (array $vars): array {
            $vars[] = self::QUERY_VAR;
            return $vars;
        });
        add_action('template_redirect', static fn () => self::dispatch(Plugin::app()), 0);
        // Bilder der Galerie früher beantworten (nach dem Update der App auf init mit Priorität 1).
        add_action('init', [self::class, 'earlyPhoto'], 2);
    }

    /**
     * Bilder der Galerie, die über die App kommen (interne und noch nicht aufbereitete), und Videos schon auf init statt
     * erst auf template_redirect: Ein Album zeigt viele Bilder, ein Video kommt in vielen Ausschnitten, und jedes ist ein
     * eigener Aufruf von WordPress. So entfallen je Aufruf die init-Aufgaben der anderen Plugins (Priorität 10), das
     * Auswerten der Adresse und die Abfrage der Beiträge. Anmeldung und Recht prüft der Kern wie sonst (WordPress kennt
     * die Person ab hier über das Anmelde-Cookie). Was hier nicht eindeutig ein Bild oder Video ist (andere Permalinks,
     * z. B. mit index.php oder einer Sprache davor), läuft wie bisher über dispatch.
     */
    public static function earlyPhoto(): void
    {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }
        $path = self::earlyPath();
        if ($path === null || !preg_match('#^foto/(\d+)/(thumb|large|original|video/?|einreichung/?)$#', $path, $m)) {
            return;
        }
        $app = Plugin::app();
        self::beginPreview($app);
        if (str_starts_with($m[2], 'video') || str_starts_with($m[2], 'einreichung')) {
            self::sendVideo($app, (int) $m[1], str_starts_with($m[2], 'einreichung'));
        } else {
            self::sendPhoto($app, (int) $m[1], $m[2]);
        }
        exit;
    }

    /** Pfad in der App aus der Adresse (wie die Regeln in RULES bzw. ?kompanie_app=…), sonst null. */
    public static function earlyPath(): ?string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur lesend
        if (isset($_GET[self::QUERY_VAR]) && is_string($_GET[self::QUERY_VAR])) {
            return sanitize_text_field(wp_unslash($_GET[self::QUERY_VAR]));
        }
        if (!WpEnvironment::prettyPermalinks() || !isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI'])) {
            return null;
        }
        $path = (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH);
        $home = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        $home = $home === '' ? '/' : $home;
        if (!str_starts_with($path, $home)) {
            return null;
        }
        return preg_match('#^app/(.+)$#', substr($path, strlen($home)), $m) ? rawurldecode($m[1]) : null;
    }

    /**
     * Vorschau „App als Rolle ansehen“ (Issue #63): Bilder, Dokumente und Abzeichen lädt der Browser ohne den Header
     * der App, ihre Adressen tragen deshalb ?vorschau=… (der Kern prüft, ob die Person Admin ist).
     */
    private static function beginPreview(App $app): void
    {
        $header = isset($_SERVER['HTTP_X_KOMPANIE_PREVIEW']) && is_string($_SERVER['HTTP_X_KOMPANIE_PREVIEW']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_KOMPANIE_PREVIEW'])) : null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur lesend, schränkt Rechte nur ein
        $query = isset($_GET[Preview::QUERY]) && is_string($_GET[Preview::QUERY]) ? sanitize_text_field(wp_unslash($_GET[Preview::QUERY])) : null;
        $app->preview()->begin(Preview::valueFrom($header, $query));
    }

    public const RULES = ['^app/?$' => 'index', '^app/(.+)$' => '$matches[1]'];

    public static function addRewriteRules(): void
    {
        foreach (self::RULES as $regex => $value) {
            add_rewrite_rule($regex, 'index.php?' . self::QUERY_VAR . '=' . $value, 'top');
        }
    }

    /** Beim Deaktivieren: Regeln entfernen, bevor sie neu geschrieben werden. */
    public static function removeRewriteRules(): void
    {
        global $wp_rewrite;
        foreach (array_keys(self::RULES) as $regex) {
            unset($wp_rewrite->extra_rules_top[$regex]);
        }
    }

    public static function distDir(): string
    {
        return KOMPANIE_APP_DIR . 'app/';
    }

    public static function dispatch(App $app): void
    {
        $path = (string) get_query_var(self::QUERY_VAR);
        if ($path === '') {
            return;
        }
        if (preg_match('#^(foto|dokument|abzeichen|mitgliedsfoto|sponsorlogo|kompanielogo|bild)/#', $path)) {
            self::beginPreview($app);
        }
        if ($path === 'manifest.webmanifest') {
            self::sendManifest($app);
        } elseif ($path === 'sw.js') {
            self::sendServiceWorker($app);
        } elseif ($path === 'csrf') {
            self::sendCsrf($app);
        } elseif ($path === self::RESET_PATH) {
            self::sendReset($app);
        } elseif (preg_match('#^foto/(\d+)/(thumb|large|original)$#', $path, $m)) {
            self::sendPhoto($app, (int) $m[1], $m[2]);
        } elseif (preg_match('#^foto/(\d+)/(video|einreichung)/?$#', $path, $m)) {
            self::sendVideo($app, (int) $m[1], $m[2] === 'einreichung');
        } elseif (preg_match('#^dokument/(\d+)/?$#', $path, $m)) {
            self::sendDocument($app, (int) $m[1]);
        } elseif (preg_match('#^abzeichen/(\d+)/?$#', $path, $m)) {
            self::sendBadge($app, (int) $m[1]);
        } elseif (preg_match('#^mitgliedsfoto/(\d+)/?$#', $path, $m)) {
            self::sendMemberPhoto($app, (int) $m[1]);
        } elseif (preg_match('#^sponsorlogo/(\d+)/?$#', $path, $m)) {
            self::sendBody(self::sponsorLogoResponse($app, (int) $m[1]));
        } elseif (preg_match('#^kompanielogo/(\d+)/?$#', $path, $m)) {
            self::sendBody(self::companyLogoResponse($app, (int) $m[1]));
        } elseif (preg_match('#^bild/([a-f0-9]{32})/?$#', $path, $m)) {
            self::sendBody($app->richImages()->forDelivery($app->authContext->currentUser(), $m[1]));
        } elseif (preg_match('#^kalender/(kcf_[A-Za-z0-9_-]{1,80})\.ics/?$#', $path, $m)) {
            // Kalender-Abo (Issue #571): ohne Anmeldung, das Token in der Adresse ist der Zugang
            self::sendBody($app->calendarFeed()->forDelivery($m[1]));
        } elseif ($path === 'sicherung') {
            self::sendBody($app->backupDownload()->forDelivery($app->authContext->currentUser(), ($_GET['verschluesselt'] ?? '') === '1', is_string($_GET['datei'] ?? null) ? $_GET['datei'] : null));
        } elseif (preg_match('#^anhang/([a-f0-9]{32})/?$#', $path, $m)) {
            self::sendBody($app->attachments()->forDelivery($app->authContext->currentUser(), $m[1]));
        } elseif (preg_match('#^terminanhang/([a-f0-9]{32})/([A-Za-z0-9_-]{1,200})/?$#', $path, $m)) {
            self::sendBody($app->eventAttachments()->forDelivery($app->authContext->currentUser(), $m[1], $m[2]));
        } else {
            self::sendApp($app);
        }
        exit;
    }

    private static function sendManifest(App $app): void
    {
        $c = $app->config;
        $icons = KOMPANIE_APP_URL . 'app/icons/';
        header('Content-Type: application/manifest+json; charset=utf-8');
        // Immer neu prüfen (mit ETag meist 304): Chrome übernimmt Änderungen (Icons, Ausrichtung) in installierte Apps
        // nur, wenn es beim Abgleich das neue Manifest bekommt.
        header('Cache-Control: no-cache');
        $body = (string) wp_json_encode([
            'name' => $c->name(),
            'short_name' => $c->shortName(),
            'description' => $c->description(),
            'lang' => 'de',
            'start_url' => $app->env->appUrl(),
            'scope' => $app->env->appUrl(),
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#ffffff',
            'theme_color' => $c->primaryColor(),
            'icons' => ManifestIcons::entries($icons, self::distDir() . 'icons'),
            'share_target' => ShareTarget::entry($app->env->appUrl()),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (self::notModified(FileCache::contentEtag($body))) {
            return;
        }
        echo $body;
    }

    private static function sendServiceWorker(App $app): void
    {
        $file = self::distDir() . 'sw.js';
        if (!is_readable($file)) {
            status_header(404);
            return;
        }
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-cache');
        header('Service-Worker-Allowed: ' . (string) wp_parse_url($app->env->appUrl(), PHP_URL_PATH));
        // Der Browser prüft sw.js bei jedem Start der App: mit ETag meist nur 304 ohne Inhalt (Issue #18).
        if (self::notModified(FileCache::etag('sw.js', $file))) {
            return;
        }
        header('Content-Length: ' . filesize($file));
        readfile($file);
    }

    private static function sendCsrf(App $app): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        if (!is_user_logged_in()) {
            status_header(401);
            echo wp_json_encode(['code' => 'not_logged_in', 'message' => I18n::t('Bitte melde dich an.')]);
            return;
        }
        echo wp_json_encode(['token' => $app->authenticator->csrfToken(), 'expiresAt' => $app->authenticator->csrfExpiresAt()]);
    }

    /**
     * Daten der App auf dem Gerät zurücksetzen (Http\DeviceReset): Clear-Site-Data, dazu die Anmelde-Cookies von
     * WordPress ausdrücklich ablaufen lassen (für Browser, die den Header nicht kennen). Hier sieht WordPress die
     * Anmeldung am Cookie, anders als in der REST-API ohne Nonce.
     */
    private static function sendReset(App $app): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET';
        $site = isset($_SERVER['HTTP_SEC_FETCH_SITE']) && is_string($_SERVER['HTTP_SEC_FETCH_SITE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_SITE'])) : null;
        $in = DeviceReset::parse((string) file_get_contents('php://input'));
        $loggedIn = is_user_logged_in();
        // Grund festhalten (Domain\LoginProblemLog), bevor das Zurücksetzen die Cookies löscht.
        if (DeviceReset::fromOwnPage($method, $site) && !$loggedIn) {
            [$facts, $userId] = self::loginCookieFacts();
            $agent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
            (new LoginProblemLog($app))->note($in['step'], $in['client'], $facts, $userId, $agent);
        }
        $reset = DeviceReset::allowed($method, $site, $loggedIn, $in['step']);
        if ($reset) {
            header('Clear-Site-Data: ' . DeviceReset::HEADER_VALUE);
            wp_clear_auth_cookie();
        }
        echo wp_json_encode(['reset' => $reset]);
    }

    /**
     * Was am Anmelde-Cookie von WordPress ankam: wie oft mit dem erwarteten Namen (mehrere = ein altes überdeckt evtl. das
     * neue; PHP nimmt nur das erste), wie oft mit ähnlichem Namen (Cookie einer anderen Adresse der Seite), warum WordPress
     * das erste ablehnt (Aktionen auth_cookie_*) und welches Konto darin steht.
     *
     * @return array{0: array{sent: int, other: int, reason: ?string}, 1: ?int}
     */
    private static function loginCookieFacts(): array
    {
        // Nur die Namen der Cookies, nicht ihre Werte
        $raw = isset($_SERVER['HTTP_COOKIE']) && is_string($_SERVER['HTTP_COOKIE']) ? wp_unslash($_SERVER['HTTP_COOKIE']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $sent = 0;
        $other = 0;
        foreach (explode(';', $raw) as $pair) {
            $name = trim(explode('=', $pair, 2)[0]);
            if ($name === LOGGED_IN_COOKIE) {
                $sent++;
            } elseif (str_starts_with($name, 'wordpress_logged_in_')) {
                $other++;
            }
        }
        if ($sent === 0) {
            return [['sent' => 0, 'other' => $other, 'reason' => null], null];
        }
        $reason = 'unknown';
        $listeners = [];
        foreach (['malformed', 'expired', 'bad_username', 'bad_hash', 'bad_session_token'] as $why) {
            $listeners[$why] = static function () use (&$reason, $why): void {
                $reason = $why;
            };
            add_action('auth_cookie_' . $why, $listeners[$why]);
        }
        $valid = wp_validate_auth_cookie('', 'logged_in');
        foreach ($listeners as $why => $listener) {
            remove_action('auth_cookie_' . $why, $listener);
        }
        if ($valid !== false) {
            $reason = 'valid';
        }
        $parsed = wp_parse_auth_cookie('', 'logged_in');
        $user = is_array($parsed) && $parsed['username'] !== '' ? get_user_by('login', $parsed['username']) : false;
        return [['sent' => $sent, 'other' => $other, 'reason' => $reason], $user ? (int) $user->ID : null];
    }

    private static function sendPhoto(App $app, int $id, string $size): void
    {
        // Das Konto nur, wenn nötig (Wartungsmodus, interne Bilder).
        if ($app->maintenance()->active() && $app->maintenance()->blocks($app->authContext->currentUser())) {
            status_header(503);
            nocache_headers();
            return;
        }
        $res = self::photoResponse($app, $id, $size);
        if (isset($res['placeholder'])) {
            // Noch nicht aufbereitet: Platzhalter, nicht speichern, später erneut versuchen.
            status_header($res['status']);
            nocache_headers();
            header('Content-Type: image/svg+xml');
            header('X-Content-Type-Options: nosniff');
            header('Retry-After: ' . (int) ($res['retryAfter'] ?? 30));
            echo $res['placeholder']; // phpcs:ignore WordPress.Security.EscapeOutput -- festes SVG ohne Eingaben
            return;
        }
        if ($res['status'] !== 200) {
            status_header($res['status']);
            return;
        }
        header('X-Content-Type-Options: nosniff');
        // Über diese Adresse kommen auch noch nicht aufbereitete öffentliche Bilder; ein Bild kann
        // später nach „intern“ verschoben werden. Deshalb hier nie dauerhaft öffentlich speichern lassen.
        // In der Vorschau (Issue #63) nie speichern.
        header('Cache-Control: ' . $app->preview()->cacheControl($res['intern'] ? 'private, max-age=86400' : 'public, max-age=3600'));
        if (self::notModified($res['etag'] ?? null)) {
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
    private static function sendVideo(App $app, int $id, bool $submission = false): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if ($app->maintenance()->active() && $app->maintenance()->blocks($app->authContext->currentUser())) {
            status_header(503);
            nocache_headers();
            return;
        }
        // Die Daten aus Drive gleich weitergeben (nicht komprimieren, sonst wartet der Browser).
        @ini_set('zlib.output_compression', '0'); // phpcs:ignore WordPress.PHP.IniSet.Risky, WordPress.PHP.NoSilencedErrors.Discouraged
        $res = self::videoResponse(
            $app,
            $id,
            static function (array $head) use ($app): void {
                status_header(206);
                header('X-Content-Type-Options: nosniff');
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
                echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput -- Videodaten
                flush();
                return connection_aborted() === 0;
            },
            $submission,
        );
        if (!empty($res['sent'])) {
            return;
        }
        status_header($res['status']);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        if (isset($res['contentRange'])) {
            header('Content-Range: ' . $res['contentRange']);
        }
        nocache_headers();
        if (isset($res['retryAfter'])) {
            header('Retry-After: ' . (int) $res['retryAfter']);
        }
    }

    /**
     * Galerievideo: Rechte und Ausschnitt aus dem Kern (Konto nur bei internen Videos). Mit $begin und $write gehen
     * die Daten weiter, während sie aus Drive kommen (siehe GalleryService::deliverVideo), sonst stehen sie in body.
     *
     * @param (\Closure(array): void)|null $begin
     * @param (\Closure(string): bool)|null $write
     * @return array{status: int, body?: string, sent?: bool, length?: int, contentRange?: string, mime?: string, etag?: string, intern?: bool, retryAfter?: int}
     */
    public static function videoResponse(App $app, int $id, ?\Closure $begin = null, ?\Closure $write = null, bool $submission = false): array
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- nur „bytes=a-b“, der Kern prüft das Format
        $range = isset($_SERVER['HTTP_RANGE']) && is_string($_SERVER['HTTP_RANGE']) ? wp_unslash($_SERVER['HTTP_RANGE']) : null;
        $access = static function () use ($app, $submission): array {
            $user = $app->authContext->currentUser();
            $cap = $submission ? \KompanieApp\Core\Auth\Capability::ViewSubmissions : \KompanieApp\Core\Auth\Capability::ViewGalleryInternal;
            return [$app->can($cap), $user !== null];
        };
        if ($submission) {
            return $app->gallerySubmissions()->deliverVideo($id, $range, $access, $begin, $write);
        }
        return $app->gallery()->deliverVideo($id, $range, $access, $begin, $write);
    }

    /**
     * Galeriebild: Rechte, Datei und ETag aus dem Kern (Konto nur bei internen Bildern).
     *
     * @return array{status: int, file?: string, etag?: string|null, intern?: bool, placeholder?: string, retryAfter?: int}
     */
    public static function photoResponse(App $app, int $id, string $size): array
    {
        return $app->gallery()->deliverPhoto($id, $size, static function () use ($app): array {
            $user = $app->authContext->currentUser();
            return [$app->can(\KompanieApp\Core\Auth\Capability::ViewGalleryInternal), $user !== null];
        });
    }

    /** Wert von If-None-Match der laufenden Anfrage oder null. */
    public static function ifNoneMatch(): ?string
    {
        return isset($_SERVER['HTTP_IF_NONE_MATCH']) && is_string($_SERVER['HTTP_IF_NONE_MATCH'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_IF_NONE_MATCH']))
            : null;
    }

    /**
     * Bedingter Abruf: ETag setzen und bei passendem If-None-Match mit 304 ohne Inhalt antworten.
     * Erst aufrufen, wenn die Rechte geprüft sind und Cache-Control gesetzt ist.
     */
    private static function notModified(?string $etag): bool
    {
        if ($etag === null) {
            return false;
        }
        header('ETag: ' . $etag);
        if (!FileCache::matches($etag, self::ifNoneMatch())) {
            return false;
        }
        status_header(304);
        return true;
    }

    /** Dokument (Issue #2): PDFs und Bilder inline, Office-Dateien als Download. */
    private static function sendDocument(App $app, int $id): void
    {
        $res = $app->documents()->forDelivery($app->authContext->currentUser(), $id, is_string($_GET['v'] ?? null) ? wp_unslash($_GET['v']) : null);
        // Nie in einen Seiten-Cache, nicht in Ausgabepuffer (Dateien bis 20 MB).
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        nocache_headers();
        if ($res['status'] !== 200 || !isset($res['path'], $res['mime'], $res['disposition'])) {
            status_header($res['status']);
            return;
        }
        // Privat; die aktuelle Fassung ein Jahr ohne Nachfrage (die Adresse wechselt mit jeder Fassung), sonst jedes Mal
        // prüfen. Offline hält der Service Worker die Datei.
        $cacheControl = $res['cache_control'] ?? 'private, no-cache';
        header('Cache-Control: ' . $cacheControl);
        if ($cacheControl !== 'private, no-cache') {
            // nocache_headers() von oben zurücknehmen (Expires in der Vergangenheit)
            header_remove('Expires');
            header_remove('Pragma');
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        if (self::notModified($res['etag'] ?? null)) {
            return;
        }
        header('Content-Type: ' . $res['mime']);
        header('Content-Length: ' . filesize($res['path']));
        header('Content-Disposition: ' . $res['disposition']);
        readfile($res['path']);
    }

    /**
     * Abzeichen (Issue #17): Status, Header und Datei wie im Kern festgelegt (SVG mit strenger CSP).
     *
     * @return array{status: int, headers: array<string, string>, path?: string}
     */
    public static function badgeResponse(App $app, int $id): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur lesend, Rechte prüft der Kern
        $v = isset($_GET['v']) && is_string($_GET['v']) ? $_GET['v'] : null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $s = isset($_GET['s']) && is_string($_GET['s']) ? $_GET['s'] : null;
        return $app->ranks()->badgeForDelivery($app->authContext->currentUser(), $id, $v, $s);
    }

    private static function sendBadge(App $app, int $id): void
    {
        $res = self::badgeResponse($app, $id);
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header($res['status']);
        foreach ($res['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($res['status'] === 200 && FileCache::matches($res['headers']['ETag'] ?? null, self::ifNoneMatch())) {
            status_header(304);
            return;
        }
        if ($res['status'] === 200 && isset($res['path'])) {
            header('Content-Length: ' . filesize($res['path']));
            readfile($res['path']);
        }
    }

    /**
     * Foto eines Mitglieds: Status, Header und Inhalt wie im Kern festgelegt.
     *
     * @return array{status: int, headers: array<string, string>, body?: string}
     */
    public static function memberPhotoResponse(App $app, int $id): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur lesend, Rechte prüft der Kern
        $v = isset($_GET['v']) && is_string($_GET['v']) ? $_GET['v'] : null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $s = isset($_GET['s']) && is_string($_GET['s']) ? $_GET['s'] : null;
        return $app->memberPhotos()->forDelivery($app->authContext->currentUser(), $id, $v, $s);
    }

    /**
     * Logo eines Sponsors (Issue #279): Status, Header und Inhalt wie im Kern festgelegt (SVG mit strenger CSP).
     *
     * @return array{status: int, headers: array<string, string>, body?: string}
     */
    public static function sponsorLogoResponse(App $app, int $id): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur lesend, Rechte prüft der Kern
        $v = isset($_GET['v']) && is_string($_GET['v']) ? $_GET['v'] : null;
        return $app->sponsors()->logoForDelivery($app->authContext->currentUser(), $id, $v);
    }

    /**
     * Logo einer Kompanie (Issue #280), wie sponsorLogoResponse.
     *
     * @return array{status: int, headers: array<string, string>, body?: string}
     */
    public static function companyLogoResponse(App $app, int $id): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur lesend, Rechte prüft der Kern
        $v = isset($_GET['v']) && is_string($_GET['v']) ? $_GET['v'] : null;
        return $app->companies()->logoForDelivery($app->authContext->currentUser(), $id, $v);
    }

    private static function sendMemberPhoto(App $app, int $id): void
    {
        self::sendBody(self::memberPhotoResponse($app, $id));
    }

    /**
     * Antwort mit Inhalt aus dem Kern (Fotos der Mitglieder, Bilder in formatierten Inhalten): Status, Header, Inhalt.
     *
     * @param array{status: int, headers: array<string, string>, body?: string} $res
     */
    private static function sendBody(array $res): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header($res['status']);
        foreach ($res['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($res['status'] === 200 && FileCache::matches($res['headers']['ETag'] ?? null, self::ifNoneMatch())) {
            status_header(304);
            return;
        }
        if ($res['status'] === 200 && isset($res['body'])) {
            header('Content-Length: ' . strlen($res['body']));
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JPEG, PNG bzw. bereinigtes SVG, vom Kern erzeugt
            echo $res['body'];
        } elseif ($res['status'] === 200 && isset($res['path'])) {
            // Dateianhang: immer als Download (Content-Disposition attachment, nosniff, CSP sandbox; AttachmentService)
            header('Content-Length: ' . filesize($res['path']));
            readfile($res['path']);
        } elseif ($res['status'] === 200 && isset($res['write'])) {
            // Datensicherung Stück für Stück an den Browser (Ausgabepuffer sind oben schon geleert).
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

    private static function sendApp(App $app): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        $file = self::distDir() . 'index.html';
        if (!is_readable($file)) {
            status_header(500);
            echo esc_html(I18n::t('Die App wurde noch nicht gebaut (app/index.html fehlt).'));
            return;
        }
        // Wer die App öffnet, bleibt angemeldet: Anmeldung bei Bedarf verlängern.
        Session::maybeRenew();

        $head = sprintf(
            '<link rel="manifest" href="%s"><script>window.KOMPANIE_CONFIG=%s;</script>',
            esc_url((new WpEnvironment())->appUrl('manifest.webmanifest')),
            wp_json_encode($app->api()->config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES),
        );
        $html = (string) file_get_contents($file);
        // Relative Pfade aus dem Vite-Build (base: './') auf das Plugin-Verzeichnis umbiegen.
        $base = KOMPANIE_APP_URL . 'app/';
        $html = str_replace(['"./', "'./"], ['"' . $base, "'" . $base], $html);
        $pos = strpos($html, '<head>');
        $html = $pos === false ? $head . $html : substr_replace($html, $head, $pos + strlen('<head>'), 0);
        header('Content-Type: text/html; charset=utf-8');
        self::securityHeaders();
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput
    }

    /**
     * Wie die eigenständige Version: nicht in fremde Seiten einbetten (Klickbetrug, „Clickjacking“), Typ nicht raten,
     * Adresse nur gekürzt weitergeben. HSTS bleibt Sache von WordPress bzw. des Hosters (gilt für die ganze Seite).
     */
    private static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        // Ein strengeres DENY der Webseite oder eines Plugins nicht überschreiben, und in der CSP ebenso streng bleiben:
        // Browser richten sich nach frame-ancestors vor X-Frame-Options.
        $frame = array_values(array_filter(headers_list(), static fn (string $h): bool => stripos($h, 'X-Frame-Options:') === 0));
        $deny = $frame !== [] && stripos($frame[0], 'deny') !== false;
        if ($frame === []) {
            header('X-Frame-Options: SAMEORIGIN');
        }
        // Zusätzlich (false): Eine CSP der Webseite oder eines Sicherheits-Plugins bleibt; Browser beachten beide.
        header('Content-Security-Policy: frame-ancestors ' . ($deny ? "'none'" : "'self'"), false);
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }
}
