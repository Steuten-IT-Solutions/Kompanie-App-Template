<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\Blocks\Blocks;
use KompanieApp\Core\Domain\Blocks\ContactsBlock;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Website\SiteFrame;
use KompanieApp\Core\Website\Slug;
use KompanieApp\Core\Website\WebsiteRenderer;

/**
 * Website for visitors (Issue #273, area website): pages of the App that the server renders as plain HTML at the
 * address of the association, without the App and without login.
 *
 * The website consists of own pages (PageService), published and with audience public. One is the home page, the others have an address
 * of their own (slug) and may be in the menu. The website shows their blocks as a guest sees them, so nothing for members
 * only ever reaches it. Visitors get no cookies and nothing is loaded from other servers.
 *
 * Nothing goes online before imprint and privacy policy do: each is one of the pages or the link from the settings
 * (Impressum und Datenschutz). Until both are there, only these two pages answer; the home page shows a placeholder.
 *
 * Setting website: home_page_id, imprint_page_id, privacy_page_id, pages (list of id, slug, menu, index in the order of
 * the menu; index: may search engines list the page, null = not while it shows people), header_image (rich_images, home
 * page only), short (do short addresses work on this server?). Only what is published reaches the website (PageService).
 *
 * @phpstan-type SitePage array{id: int, slug: string, menu: bool, index: bool|null, title: string, public: bool, published: bool}
 */
final class WebsiteService
{
    public const FEATURE = 'website';
    public const SETTING = 'website';
    public const PAGES_MAX = 100;
    /** Cache entry: short addresses were checked recently */
    private const SHORT_CHECKED = 'website_short_checked';

    public function __construct(private readonly App $app)
    {
    }

    /** Is there a place for the website at all? (Not on WordPress, which manages its own pages.) */
    public function available(): bool
    {
        return $this->app->websiteHost !== null;
    }

    /** Area switched on (and available)? */
    public function enabled(): bool
    {
        return $this->available() && $this->app->features()->enabled(self::FEATURE);
    }

    public static function canManage(?User $viewer): bool
    {
        return $viewer !== null && $viewer->id > 0 && $viewer->can(Capability::ManageWebsite);
    }

    /** @return array<string, mixed> */
    private function saved(): array
    {
        $saved = $this->app->settings->get(self::SETTING);
        return is_array($saved) ? $saved : [];
    }

    private function savedPageId(string $key): ?int
    {
        $id = Input::integer($this->saved()[$key] ?? null);
        return $id !== null && $id > 0 ? $id : null;
    }

    public function homePageId(): ?int
    {
        return $this->savedPageId('home_page_id');
    }

    private function short(): bool
    {
        return ($this->saved()['short'] ?? false) === true;
    }

    /**
     * Pages of the website in the order of the menu; deleted ones are left out, those that are no longer public are
     * marked (published false: a draft). The home page is one of them, wherever it is in the list.
     *
     * @return list<SitePage>
     */
    private function sitePages(): array
    {
        $rows = [];
        foreach ($this->app->db->select('SELECT id, title, audience, published FROM {app_pages}') as $p) {
            $rows[(int) $p['id']] = $p;
        }
        $state = static fn (array $p): array => ['public' => self::isPublic($p), 'published' => (int) $p['published'] === 1];
        $out = [];
        foreach ((array) ($this->saved()['pages'] ?? []) as $entry) {
            $id = is_array($entry) ? (int) ($entry['id'] ?? 0) : 0;
            if (isset($rows[$id])) {
                $out[] = ['id' => $id, 'slug' => (string) ($entry['slug'] ?? ''), 'menu' => ($entry['menu'] ?? false) === true, 'index' => is_bool($entry['index'] ?? null) ? $entry['index'] : null, 'title' => (string) $rows[$id]['title']] + $state($rows[$id]);
            }
        }
        // Chosen before there were further pages: only home_page_id is saved.
        $home = $this->homePageId();
        if ($home !== null && isset($rows[$home]) && !in_array($home, array_column($out, 'id'), true)) {
            $title = (string) $rows[$home]['title'];
            array_unshift($out, ['id' => $home, 'slug' => $this->freeSlug($title, array_column($out, 'slug')), 'menu' => false, 'index' => null, 'title' => $title] + $state($rows[$home]));
        }
        return $out;
    }

    /**
     * May the website show this page?
     *
     * @param array<string, mixed> $page audience, published
     */
    private static function isPublic(array $page): bool
    {
        return $page['audience'] === 'public' && (int) $page['published'] === 1;
    }

    /** @param array{id: int, slug: string, ...} $page */
    private function urlOf(array $page): string
    {
        return $this->host()->pageUrl($page['id'] === $this->homePageId() ? '' : $page['slug'], $this->short());
    }

    /**
     * Imprint and privacy policy: one of the pages of the website, otherwise the link from the settings.
     *
     * @param list<SitePage> $pages
     * @return array{imprint: array{page_id: int|null, url: string|null}, privacy: array{page_id: int|null, url: string|null}}
     */
    private function legal(array $pages): array
    {
        $links = $this->app->settingsService()->legal();
        $find = function (string $key, string $link) use ($pages): array {
            $id = $this->savedPageId($key);
            foreach ($pages as $p) {
                if ($p['id'] === $id && $p['public']) {
                    return ['page_id' => $id, 'url' => $this->urlOf($p)];
                }
            }
            return ['page_id' => null, 'url' => $link !== '' ? $link : null];
        };
        return ['imprint' => $find('imprint_page_id', $links['imprint_url']), 'privacy' => $find('privacy_page_id', $links['privacy_url'])];
    }

    /** What is missing before the website may go online; null when nothing is. */
    private function legalMissing(): ?string
    {
        $legal = $this->legal($this->sitePages());
        $missing = match (true) {
            $legal['imprint']['url'] === null && $legal['privacy']['url'] === null => I18n::t('Es fehlen Impressum und Datenschutzerklärung.'),
            $legal['imprint']['url'] === null => I18n::t('Es fehlt das Impressum.'),
            $legal['privacy']['url'] === null => I18n::t('Es fehlt die Datenschutzerklärung.'),
            default => null,
        };
        return $missing === null ? null : $missing . ' ' . I18n::t('Bis beides da ist, zeigt die Webseite nur einen kurzen Hinweis.');
    }

    /**
     * For the Verwaltung: the pages of the website, which can be added (audience public), imprint and privacy policy,
     * entry file and short addresses, each with what to do.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $host = $this->host();
        $entry = $host->entryStatus();
        $rules = $host->shortAddressRules();
        $pages = [];
        $people = [];
        foreach ($this->app->db->select('SELECT id, title, audience, published, body, blocks FROM {app_pages} ORDER BY sort ASC, id ASC') as $p) {
            $people[(int) $p['id']] = self::showsPeople($p);
            if (self::isPublic($p)) {
                $pages[] = ['id' => (int) $p['id'], 'title' => (string) $p['title'], 'indexed' => !$people[(int) $p['id']]];
            }
        }
        $home = $this->homePageId();
        $site = $this->sitePages();
        $titles = array_column($site, 'title', 'id');
        $legal = $this->legal($site);
        $missing = $this->legalMissing();
        return [
            'home_page_id' => $home,
            'home_page_title' => $home !== null ? ($titles[$home] ?? null) : null,
            // Home page set, but deleted or no longer public: the website shows a placeholder.
            'home_page_missing' => $home !== null && !in_array($home, array_column($pages, 'id'), true),
            'pages' => $pages,
            'pages_enabled' => $this->app->features()->enabled(PageService::FEATURE),
            'site_pages' => array_map(fn (array $p): array => $p + ['indexed' => $p['index'] ?? !$people[$p['id']], 'home' => $p['id'] === $home, 'url' => $this->urlOf($p)], $site),
            'header_image' => $this->headerImage(),
            'imprint_page_id' => $legal['imprint']['page_id'],
            'privacy_page_id' => $legal['privacy']['page_id'],
            'legal' => ['imprint_url' => $legal['imprint']['url'], 'privacy_url' => $legal['privacy']['url'], 'online' => $missing === null, 'message' => $missing],
            'url' => $entry['url'],
            'addresses' => ['short' => $this->short(), 'state' => $rules['state'], 'content' => $rules['content']],
            'entry' => [
                'state' => $entry['state'],
                'file' => $entry['file'],
                'folder' => $entry['folder'],
                'content' => $entry['content'],
                'message' => $this->entryMessage($entry),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $in each optional: home_page_id, imprint_page_id, privacy_page_id (id of a page with
     *     audience public or null), pages (all pages of the website in the order of the menu: id, slug, menu, index; without
     *     slug it comes from the title), header_image (uid of an uploaded image or null)
     * @return array<string, mixed> like describe()
     */
    public function update(array $in, User $actor): array
    {
        $new = [];
        foreach (['home_page_id' => I18n::t('Ungültige Startseite.'), 'imprint_page_id' => I18n::t('Ungültige Seite.'), 'privacy_page_id' => I18n::t('Ungültige Seite.')] as $key => $invalid) {
            if (array_key_exists($key, $in)) {
                $id = $in[$key] === null ? null : Input::integer($in[$key]);
                if ($in[$key] !== null && ($id === null || $id <= 0)) {
                    throw ApiError::invalid($invalid);
                }
                if ($id !== null) {
                    $this->requirePublic($id, $key === 'home_page_id');
                }
                $new[$key] = $id;
            }
        }
        $pages = array_key_exists('pages', $in) ? $this->validPages($in['pages']) : array_map(static fn (array $p): array => ['id' => $p['id'], 'slug' => $p['slug'], 'menu' => $p['menu'], 'index' => $p['index']], $this->sitePages());
        if (array_key_exists('header_image', $in)) {
            $new['header_image'] = $this->claimHeaderImage($in['header_image'], $actor);
        }
        // Home page, imprint and privacy policy are always part of the website.
        $all = $new + $this->saved();
        foreach (['home_page_id', 'imprint_page_id', 'privacy_page_id'] as $key) {
            $id = Input::integer($all[$key] ?? null);
            if ($id !== null && $id > 0 && !in_array($id, array_column($pages, 'id'), true)) {
                $title = $this->app->db->scalar('SELECT title FROM {app_pages} WHERE id = ?', [$id]);
                if (is_string($title)) {
                    $pages[] = ['id' => $id, 'slug' => $this->freeSlug($title, array_column($pages, 'slug')), 'menu' => false, 'index' => null];
                }
            }
        }
        $this->app->settings->set(self::SETTING, ['pages' => $pages] + $all);
        return $this->describe();
    }

    /** The image belongs to the website from now on; the previous one is deleted. */
    private function claimHeaderImage(mixed $uid, User $actor): ?string
    {
        $claimed = null;
        if ($uid !== null && $uid !== '') {
            $html = is_string($uid) && preg_match(RichText::IMAGE_UID, $uid) === 1 ? '<img data-image="' . $uid . '">' : '';
            $claimed = RichText::imageUids($this->app->richImages()->claim($actor, $html, RichImageService::OWNER_WEBSITE, 0))[0]
                ?? throw ApiError::invalid(I18n::t('Das Bild wurde nicht gefunden. Bitte noch einmal hochladen.'));
        }
        $this->app->richImages()->prune(RichImageService::OWNER_WEBSITE, 0, $claimed !== null ? [$claimed] : []);
        return $claimed;
    }

    /** @return array{uid: string, url: string, width: int, height: int}|null */
    private function headerImage(): ?array
    {
        $uid = $this->saved()['header_image'] ?? null;
        $img = is_string($uid) ? $this->app->richImages()->repository()->find($uid) : null;
        return $img === null ? null : ['uid' => (string) $uid, 'url' => $this->app->env->richImageUrl((string) $uid), 'width' => $img['width'], 'height' => $img['height']];
    }

    /**
     * Does the page show people to everyone (block contacts)? Then search engines do not list it unless wanted
     * (decision in Issue #273).
     *
     * @param array<string, mixed> $page body, blocks
     */
    private static function showsPeople(array $page): bool
    {
        foreach (Blocks::decode($page['blocks'] ?? null, (string) ($page['body'] ?? '')) as $b) {
            if (($b['type'] ?? '') === ContactsBlock::TYPE && ($b['audience'] ?? 'all') !== 'members') {
                return true;
            }
        }
        return false;
    }

    private function requirePublic(int $id, bool $home = false): string
    {
        $page = $this->app->db->selectOne('SELECT title, audience, published FROM {app_pages} WHERE id = ?', [$id]);
        if ($page === null) {
            throw ApiError::invalid(I18n::t('Diese Seite gibt es nicht.'));
        }
        if ((int) $page['published'] !== 1) {
            throw ApiError::invalid(I18n::t('„{title}“ ist noch ein Entwurf. Bitte die Seite zuerst veröffentlichen.', ['title' => (string) $page['title']]));
        }
        if ($page['audience'] !== 'public') {
            throw ApiError::invalid($home
                ? I18n::t('Die Startseite muss für alle sichtbar sein. Bitte die Seite unter Verwaltung → Seiten auf „Für alle“ stellen.')
                : I18n::t('„{title}“ ist nur für Mitglieder. Auf die Webseite können nur Seiten, die für alle sichtbar sind.', ['title' => (string) $page['title']]));
        }
        return (string) $page['title'];
    }

    /** @return list<array{id: int, slug: string, menu: bool, index: bool|null}> */
    private function validPages(mixed $in): array
    {
        if (!is_array($in) || !array_is_list($in) || count($in) > self::PAGES_MAX) {
            throw ApiError::invalid(I18n::t('Ungültige Seiten.'));
        }
        // Pages that are already on the website may stay while they are not public (they are just not shown).
        $known = array_column($this->sitePages(), 'title', 'id');
        $out = [];
        $titles = [];
        foreach ($in as $entry) {
            $id = is_array($entry) ? Input::integer($entry['id'] ?? null) : null;
            if (!is_array($entry) || $id === null || $id <= 0 || isset($titles[$id])) {
                throw ApiError::invalid(I18n::t('Ungültige Seiten.'));
            }
            $titles[$id] = $known[$id] ?? $this->requirePublic($id);
            $slug = is_string($entry['slug'] ?? null) ? mb_strtolower(trim($entry['slug'], " /\t\n")) : '';
            if ($slug !== '' && !Slug::valid($slug)) {
                throw ApiError::invalid(I18n::t('Die Adresse „{slug}“ geht nicht. Erlaubt sind Kleinbuchstaben a–z, Ziffern und Bindestriche, höchstens {max} Zeichen.', ['slug' => $slug, 'max' => Slug::MAX]));
            }
            if ($slug !== '' && $this->host()->nameTaken($slug)) {
                throw ApiError::invalid(I18n::t('Die Adresse „{slug}“ ist schon belegt: Auf dem Server gibt es einen Ordner oder eine Datei mit diesem Namen.', ['slug' => $slug]));
            }
            if ($slug !== '' && in_array($slug, array_column($out, 'slug'), true)) {
                throw ApiError::invalid(I18n::t('Die Adresse „{slug}“ ist doppelt. Jede Seite braucht eine eigene.', ['slug' => $slug]));
            }
            $out[] = ['id' => $id, 'slug' => $slug, 'menu' => ($entry['menu'] ?? false) === true, 'index' => is_bool($entry['index'] ?? null) ? $entry['index'] : null];
        }
        // Last, so that no generated address takes one that was entered.
        foreach ($out as $i => $p) {
            if ($p['slug'] === '') {
                $out[$i]['slug'] = $this->freeSlug($titles[$p['id']], array_column($out, 'slug'));
            }
        }
        return $out;
    }

    /** @param list<string> $used */
    private function freeSlug(string $title, array $used): string
    {
        $base = Slug::from($title);
        $base = $base === '' ? 'seite' : $base;
        for ($slug = $base, $n = 2; in_array($slug, $used, true) || $this->host()->nameTaken($slug); $n++) {
            $slug = rtrim(substr($base, 0, Slug::MAX - 4), '-') . '-' . $n;
        }
        return $slug;
    }

    /** @return array<string, mixed> like describe() */
    public function installEntry(): array
    {
        $this->host()->installEntry();
        return $this->setUpShortAddresses();
    }

    /**
     * Short addresses (…/ueber-uns instead of …/?page=ueber-uns), as far as the server can do it.
     *
     * @return array<string, mixed> like describe()
     */
    public function setUpShortAddresses(): array
    {
        $installed = $this->host()->entryStatus()['state'] === 'installed';
        $this->saveShort($installed && $this->host()->setUpShortAddresses());
        return $this->describe();
    }

    private function saveShort(bool $short): void
    {
        if ($short !== $this->short()) {
            $this->app->settings->set(self::SETTING, ['short' => $short] + $this->saved());
        }
        $this->app->cache->set(self::SHORT_CHECKED, true, 86400);
    }

    /**
     * The home page as a guest sees it: title and blocks; null without a home page, when it is gone or no longer public,
     * or while the area Seiten is off.
     *
     * @return array{title: string, blocks: list<array<string, mixed>>, people: bool}|null
     */
    public function homePage(): ?array
    {
        $id = $this->homePageId();
        return $id === null ? null : $this->content($id);
    }

    /** @return array{title: string, blocks: list<array<string, mixed>>, people: bool}|null */
    private function content(int $id): ?array
    {
        if (!$this->app->features()->enabled(PageService::FEATURE)) {
            return null;
        }
        $p = $this->app->db->selectOne('SELECT * FROM {app_pages} WHERE id = ?', [$id]);
        if ($p === null || !self::isPublic($p)) {
            return null;
        }
        $blocks = Blocks::decode($p['blocks'] ?? null, (string) ($p['body'] ?? ''));
        // Always as a guest, also for someone who is logged in to the App: the website is the same for everyone.
        return ['title' => (string) $p['title'], 'blocks' => $this->app->blocks()->forViewer($blocks, null, false, false), 'people' => self::showsPeople($p)];
    }

    /**
     * The website's answer for an address: status and HTML, or location for a permanent redirect. $slug is empty for the
     * home page. While no home page is set (or it is gone), and before imprint and privacy policy are online, the home
     * page is a short note that points to the App, not indexed.
     *
     * @return array{status: int, html: string, location: string|null}
     */
    public function render(string $slug = ''): array
    {
        $pages = $this->sitePages();
        $legal = $this->legal($pages);
        $online = $legal['imprint']['url'] !== null && $legal['privacy']['url'] !== null;
        $home = $this->homePageId();
        $current = null;
        foreach ($pages as $p) {
            // The legal pages answer first: they have to be online before the others.
            $allowed = $p['public'] && ($online || in_array($p['id'], [$legal['imprint']['page_id'], $legal['privacy']['page_id']], true));
            if ($allowed && ($slug === '' ? $p['id'] === $home : $p['slug'] === $slug)) {
                $current = $p;
            }
        }
        if ($current !== null && $slug !== '' && $current['id'] === $home) {
            return ['status' => 301, 'html' => '', 'location' => $this->urlOf($current)];
        }
        $content = $current !== null ? $this->content($current['id']) : null;
        $renderer = new WebsiteRenderer($this->app, $this->host(), $this->frame($pages, $legal, $online, $current));
        if ($content !== null && $current !== null) {
            return ['status' => 200, 'html' => $renderer->page($content['title'], $content['blocks'], $current['index'] ?? !$content['people']), 'location' => null];
        }
        return $slug === ''
            ? ['status' => 200, 'html' => $renderer->placeholder(), 'location' => null]
            : ['status' => 404, 'html' => $renderer->notFound(), 'location' => null];
    }

    /**
     * @param list<SitePage> $pages
     * @param array{imprint: array{page_id: int|null, url: string|null}, privacy: array{page_id: int|null, url: string|null}} $legal
     * @param SitePage|null $current
     */
    private function frame(array $pages, array $legal, bool $online, ?array $current): SiteFrame
    {
        $menu = [];
        $urls = [];
        // The area Seiten can be off while the website is still set up: then no page answers.
        if ($online && $this->app->features()->enabled(PageService::FEATURE)) {
            foreach ($pages as $p) {
                if ($p['public']) {
                    $urls[$p['id']] = $this->urlOf($p);
                    if ($p['menu']) {
                        $menu[] = ['title' => $p['title'], 'url' => $urls[$p['id']], 'current' => $current !== null && $current['id'] === $p['id']];
                    }
                }
            }
        }
        $links = [];
        foreach ([I18n::t('Impressum') => $legal['imprint']['url'], I18n::t('Datenschutz') => $legal['privacy']['url']] as $title => $url) {
            if ($url !== null) {
                $links[] = ['title' => $title, 'url' => $url];
            }
        }
        return new SiteFrame($this->host()->pageUrl('', $this->short()), $menu, $links, $urls, $current !== null ? $this->urlOf($current) : null, $current !== null && $current['id'] === $this->homePageId() ? $this->headerImage() : null);
    }

    /** Stylesheet of the website (served by the adapter, see WebsiteHost::stylesheetUrl()). */
    public function stylesheet(): string
    {
        return WebsiteRenderer::stylesheet($this->app);
    }

    /**
     * For the status page while the area is on: is the entry file there, and is there a home page?
     *
     * @return array{key: string, label: string, level: string, text: string}|null
     */
    public function statusItem(): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $item = static fn (string $level, string $text): array => ['key' => 'website', 'label' => I18n::t('Webseite'), 'level' => $level, 'text' => $text];
        $entry = $this->host()->entryStatus();
        if ($entry['state'] !== 'installed') {
            return $item($entry['state'] === 'root' ? 'error' : 'warn', $this->entryMessage($entry));
        }
        // Rules or server may have changed (moved, restored): check once a day whether short addresses still arrive.
        if ($this->app->cache->get(self::SHORT_CHECKED) === null) {
            $this->saveShort($this->host()->shortAddressesWork());
        }
        $missing = $this->legalMissing();
        if ($missing !== null) {
            return $item('warn', $missing . ' ' . I18n::t('Bitte unter Verwaltung → Webseite auswählen oder unter Einstellungen → Impressum und Datenschutz eintragen.'));
        }
        if ($this->homePage() === null) {
            return $item('warn', I18n::t('Die Webseite ist unter {url} erreichbar, hat aber noch keine Startseite. Bitte unter Verwaltung → Webseite eine Seite auswählen, die für alle sichtbar ist.', ['url' => (string) $entry['url']]));
        }
        return $item('ok', I18n::t('Die Webseite ist unter {url} erreichbar.', ['url' => (string) $entry['url']]));
    }

    /** @param array{state: string, url: string|null, file: string|null, folder: string, content: string} $entry */
    private function entryMessage(array $entry): string
    {
        return match ($entry['state']) {
            'installed' => I18n::t('Die Einstiegsdatei ist da. Die Webseite ist unter {url} erreichbar.', ['url' => (string) $entry['url']]),
            'missing' => I18n::t('Die Einstiegsdatei fehlt noch. Mit „Einstiegsdatei anlegen“ legt die App sie im Ordner über „{folder}“ an; danach ist die Webseite unter {url} erreichbar.', ['folder' => $entry['folder'], 'url' => (string) $entry['url']]),
            'outdated' => I18n::t('Die Einstiegsdatei gehört zu einem anderen Ordnernamen der App. Mit „Einstiegsdatei anlegen“ schreibt die App sie neu.'),
            'occupied' => I18n::t('Im Ordner über „{folder}“ liegt schon eine andere Startseite ({file}), zum Beispiel eine bisherige Webseite. Die App ersetzt sie nicht. Wenn die neue Webseite sie ablösen soll, bitte die Datei beim Hoster umbenennen oder sichern und löschen und danach die Einstiegsdatei anlegen.', ['folder' => $entry['folder'], 'file' => (string) $entry['file']]),
            'not_writable' => I18n::t('PHP darf im Ordner über „{folder}“ keine Dateien anlegen. Bitte die Einstiegsdatei von Hand als index.php dort hochladen (Inhalt unten) oder beim Hoster die Schreibrechte des Ordners prüfen.', ['folder' => $entry['folder']]),
            default => I18n::t('Die App liegt direkt unter der Adresse des Webspace und nicht in einem eigenen Ordner wie „app“. Die Webseite braucht diesen Ordner, weil sie selbst unter der Adresse des Webspace liegt; hier geht sie deshalb nicht.'),
        };
    }

    private function host(): \KompanieApp\Core\Port\WebsiteHost
    {
        return $this->app->websiteHost ?? throw new ApiError(403, 'feature_disabled', I18n::t('Die Webseite gibt es nur in der eigenständigen Version.'));
    }
}
