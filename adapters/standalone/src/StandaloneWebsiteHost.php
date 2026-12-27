<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\HttpClient;
use KompanieApp\Core\Port\WebsiteHost;

/**
 * Entry file of the website (Issue #273): index.php in the folder above the program (the program usually lives in
 * /app/, the website then at /). It only defines KOMPANIE_WEBSITE and includes the program's index.php, so it never
 * has to change with an update. The App creates it only where there is no start page yet; another index.php,
 * index.html … (e.g. an older website) is never replaced. Its own entry file it recognises by MARKER.
 *
 * Short addresses (…/ueber-uns) need rules for the web server (.htaccess next to the entry file). The App creates that
 * file only where there is none, and uses short addresses only after a request to the own address has shown that they
 * arrive (HEADER); otherwise pages are at …/?page=ueber-uns.
 */
final class StandaloneWebsiteHost implements WebsiteHost
{
    public const MARKER = 'kompanie-app-website';
    /** Other start pages a web server may serve for the folder. */
    private const OTHER_INDEX = ['index.html', 'index.htm', 'index.shtml', 'index.cgi', 'index.pl', 'default.htm', 'default.html'];

    /** Every answer of the website carries it; shows that a short address has reached the entry file. */
    public const HEADER = 'X-Kompanie-Webseite';

    /** Pattern of the short addresses */
    private const NAMES = '([a-z][a-z]/)?[a-z0-9-]+(/[0-9][a-z0-9-]*)?';
    /** Those of older versions: without languages, without single posts and events */
    public const OLD_NAMES = ['[a-z0-9-]+', '([a-z][a-z]/)?[a-z0-9-]+'];

    public function __construct(
        private readonly string $root,
        private readonly StandaloneEnvironment $env,
        private readonly ?HttpClient $http = null,
    ) {
    }

    public function entryStatus(): array
    {
        $folder = basename($this->root);
        $content = self::content($folder);
        $url = $this->websiteUrl();
        $status = static fn (string $state, ?string $file = null) => ['state' => $state, 'url' => $url, 'file' => $file, 'folder' => $folder, 'content' => $content];
        if ($url === null) {
            return $status('root');
        }
        $dir = dirname($this->root);
        $index = $dir . '/index.php';
        if (is_file($index)) {
            $current = (string) @file_get_contents($index);
            if (!str_contains($current, self::MARKER)) {
                return $status('occupied', 'index.php');
            }
            // Ours, but for another folder name (program folder renamed): may be written again.
            if ($current !== $content) {
                return is_writable($index) ? $status('outdated') : $status('not_writable');
            }
            return $status('installed');
        }
        foreach (self::OTHER_INDEX as $name) {
            if (file_exists($dir . '/' . $name)) {
                return $status('occupied', $name);
            }
        }
        return is_writable($dir) ? $status('missing') : $status('not_writable');
    }

    public function installEntry(): void
    {
        $status = $this->entryStatus();
        if (!in_array($status['state'], ['missing', 'outdated'], true)) {
            throw new ApiError(409, 'conflict', match ($status['state']) {
                'installed' => I18n::t('Die Einstiegsdatei ist schon da.'),
                'occupied' => I18n::t('Dort liegt schon eine andere Startseite ({file}). Die App ersetzt sie nicht.', ['file' => (string) $status['file']]),
                'not_writable' => I18n::t('PHP darf dort keine Dateien anlegen. Bitte die Einstiegsdatei von Hand hochladen.'),
                default => I18n::t('Für die Webseite muss die App in einem eigenen Ordner liegen.'),
            });
        }
        $dir = dirname($this->root);
        $tmp = $dir . '/.index.php.' . bin2hex(random_bytes(4));
        // Written next to it and renamed: the web server never serves a half-written file.
        if (@file_put_contents($tmp, $status['content']) === false || !@rename($tmp, $dir . '/index.php')) {
            @unlink($tmp);
            throw new ApiError(409, 'conflict', I18n::t('Die Einstiegsdatei konnte nicht angelegt werden. Bitte sie von Hand als index.php hochladen.'));
        }
        @chmod($dir . '/index.php', 0644);
    }

    public function pageUrl(string $slug, bool $short): string
    {
        $url = $this->websiteUrl() ?? $this->env->appUrl();
        // The slash between language and page stays readable, also behind ?page=.
        return $url . ($slug === '' ? '' : ($short ? '' : '?page=') . implode('/', array_map(rawurlencode(...), explode('/', $slug))));
    }

    public function shortAddressRules(): array
    {
        $content = self::rules();
        if ($this->websiteUrl() === null) {
            return ['state' => 'root', 'content' => $content];
        }
        $dir = dirname($this->root);
        $file = $dir . '/.htaccess';
        if (file_exists($file)) {
            $current = (string) @file_get_contents($file);
            if (in_array($current, array_map(self::rules(...), self::OLD_NAMES), true) && is_writable($file)) {
                return ['state' => 'outdated', 'content' => $content];
            }
            return ['state' => str_contains($current, self::MARKER) ? 'installed' : 'other', 'content' => $content];
        }
        return ['state' => is_writable($dir) ? 'missing' : 'not_writable', 'content' => $content];
    }

    public function setUpShortAddresses(): bool
    {
        $rules = $this->shortAddressRules();
        if ($rules['state'] === 'outdated') {
            // Only our own rules without languages, nothing added by hand (shortAddressRules()).
            @file_put_contents(dirname($this->root) . '/.htaccess', $rules['content'], LOCK_EX);
        }
        if ($rules['state'] !== 'missing') {
            return $this->shortAddressesWork();
        }
        // Without our rules already (e.g. nginx with try_files): then no file is needed.
        if ($this->shortAddressesWork()) {
            return true;
        }
        $file = dirname($this->root) . '/.htaccess';
        // 'x': never replace a file that appeared in the meantime.
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            return false;
        }
        fwrite($handle, $rules['content']);
        fclose($handle);
        @chmod($file, 0644);
        if ($this->shortAddressesWork()) {
            return true;
        }
        // A server that does not accept the rules would answer everything below with an error, the App included.
        @unlink($file);
        return false;
    }

    public function shortAddressesWork(): bool
    {
        $url = $this->websiteUrl();
        if ($url === null || $this->http === null) {
            return false;
        }
        try {
            // A name that no page has: the website answers 404, but it is the website that answers. With a language in
            // front (en/…) and an entry behind (…/12-…), because rules that let those through also let the others through.
            $res = $this->http->request('GET', $url . 'xx/pruefung-' . bin2hex(random_bytes(6)) . '/1', [], null, 5, false);
        } catch (\RuntimeException) {
            return false;
        }
        return isset($res['headers'][strtolower(self::HEADER)]);
    }

    public function nameTaken(string $slug): bool
    {
        return $this->websiteUrl() !== null && file_exists(dirname($this->root) . '/' . $slug);
    }

    public function stylesheetUrl(string $version): string
    {
        $url = $this->env->route('webseite.css');
        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . rawurlencode($version);
    }

    public function iconUrl(string $file): string
    {
        return $this->env->appUrl() . 'app/icons/' . rawurlencode($file);
    }

    /** Content of the entry file for the program folder $folder. */
    public static function content(string $folder): string
    {
        return "<?php\n"
            . '// ' . self::MARKER . ": Einstieg der Webseite, angelegt von der Kompanie-App.\n"
            . "// Bindet nur die App im Ordner „" . $folder . "“ ein und ändert sich mit Updates nicht.\n"
            . "define('KOMPANIE_WEBSITE', true);\n"
            . 'require __DIR__ . ' . var_export('/' . $folder . '/index.php', true) . ";\n";
    }

    /**
     * Rules for short addresses: only names of pages (no dot, with two letters for the language in front and a post or
     * event, which starts with its number, behind) that are neither file nor folder, so other folders and files next to the
     * App (and the App itself) stay as they are.
     */
    public static function rules(string $names = self::NAMES): string
    {
        return '# ' . self::MARKER . ": kurze Adressen der Webseite, angelegt von der Kompanie-App.\n"
            . "<IfModule mod_rewrite.c>\n"
            . "  RewriteEngine On\n"
            . "  RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "  RewriteCond %{REQUEST_FILENAME} !-d\n"
            . '  RewriteRule ^' . $names . "/?$ index.php [L]\n"
            . "</IfModule>\n";
    }

    /** Address of the folder above the program, e.g. https://example.org/ for https://example.org/app/; null at the top. */
    private function websiteUrl(): ?string
    {
        $app = $this->env->appUrl();
        $parts = parse_url($app);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '/') : '/';
        $path = rtrim($path, '/');
        if ($path === '' || !is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $parent = rtrim(str_replace('\\', '/', dirname($path)), '/') . '/';
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $parent;
    }
}
