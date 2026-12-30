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
use KompanieApp\Core\Website\ContactForm;
use KompanieApp\Core\Website\SiteAreas;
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
 * page only), contact_email (where messages from the contact form go), short (do short addresses work on this server?). Only what is published reaches the website (PageService).
 *
 * Further languages (those switched on in the App, besides the base language): a page has a version there as soon as its
 * title is translated (ContentTranslations, Einstellungen → Sprachen). It is at /en/<slug>, the slug stored per language
 * in slugs of the page. A language goes online by itself once home page, imprint and privacy policy have a version (or
 * the link from the settings); pages without one are just missing there.
 *
 * News, events and the gallery of the App and a contact form can be pages of the website as well (SiteAreas): in pages with a fixed negative id.
 *
 * @phpstan-type Entry array{id: int, slug: string, menu: bool, index: bool|null, slugs: array<string, string>}
 * @phpstan-type SitePage array{id: int, slug: string, menu: bool, index: bool|null, slugs: array<string, string>, title: string, versions: array<string, array{title: string, slug: string}>, public: bool, published: bool, implicit?: bool}
 * @phpstan-type Legal array{imprint: array{page_id: int|null, url: string|null}, privacy: array{page_id: int|null, url: string|null}}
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

    /** Address for messages from the contact form; empty: there is none, then the form is not on the website. */
    public function contactEmail(): string
    {
        $email = $this->saved()['contact_email'] ?? '';
        return is_string($email) ? $email : '';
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
        $areas = new SiteAreas($this->app);
        foreach (array_keys(SiteAreas::IDS) as $id) {
            $rows[$id] = ['id' => $id, 'title' => self::areaTitle($id, I18n::base()), 'audience' => $areas->visible($id) ? 'public' : 'members', 'published' => 1];
        }
        $entries = [];
        foreach ((array) ($this->saved()['pages'] ?? []) as $entry) {
            $id = is_array($entry) ? (int) ($entry['id'] ?? 0) : 0;
            if (isset($rows[$id])) {
                $slugs = array_filter(is_array($entry['slugs'] ?? null) ? $entry['slugs'] : [], 'is_string');
                $entries[] = ['id' => $id, 'slug' => (string) ($entry['slug'] ?? ''), 'menu' => ($entry['menu'] ?? false) === true, 'index' => is_bool($entry['index'] ?? null) ? $entry['index'] : null, 'slugs' => $slugs];
            }
        }
        // Chosen before there were further pages: only home_page_id is saved.
        $home = $this->homePageId();
        if ($home !== null && isset($rows[$home]) && !in_array($home, array_column($entries, 'id'), true)) {
            array_unshift($entries, ['id' => $home, 'slug' => $this->freeSlug((string) $rows[$home]['title'], array_column($entries, 'slug')), 'menu' => false, 'index' => null, 'slugs' => []]);
        }
        $titles = $this->translatedTitles(array_column($entries, 'id'));
        $out = [];
        foreach ($this->withSlugs($entries, $titles) as $e) {
            $versions = [];
            foreach ($titles[$e['id']] ?? [] as $locale => $title) {
                $versions[$locale] = ['title' => $title, 'slug' => $e['slugs'][$locale] ?? ''];
            }
            $row = $rows[$e['id']];
            $out[] = $e + ['title' => (string) $row['title'], 'versions' => $versions, 'public' => self::isPublic($row), 'published' => (int) $row['published'] === 1];
        }
        return $out;
    }

    /**
     * Titles in the further languages; a page has a version in a language as soon as its title has one.
     *
     * @param list<int> $ids
     * @return array<int, array<string, string>> page ID => language => title
     */
    private function translatedTitles(array $ids): array
    {
        $out = [];
        $content = $this->app->contentTranslations();
        if ($ids !== [] && $content->locales() !== []) {
            foreach (array_filter($ids, SiteAreas::isArea(...)) as $id) {
                foreach ($content->locales() as $locale) {
                    $out[$id][$locale] = self::areaTitle($id, $locale);
                }
            }
            foreach ($content->ofMany(PageService::KIND, array_values(array_filter($ids, static fn (int $id): bool => $id > 0))) as $id => $byLocale) {
                foreach ($byLocale as $locale => $fields) {
                    if (($fields['title'] ?? '') !== '') {
                        $out[$id][$locale] = $fields['title'];
                    }
                }
            }
        }
        return $out;
    }

    private static function areaTitle(int $id, string $locale): string
    {
        return I18n::in($locale, static fn (): string => SiteAreas::title($id));
    }

    /**
     * Fills in the missing addresses in the further languages from the translated titles.
     *
     * @param list<Entry> $entries
     * @param array<int, array<string, string>> $titles as translatedTitles() returns them
     * @return list<Entry>
     */
    private function withSlugs(array $entries, array $titles): array
    {
        foreach ($entries as $i => $e) {
            foreach ($titles[$e['id']] ?? [] as $locale => $title) {
                if (($e['slugs'][$locale] ?? '') === '') {
                    $used = array_map(static fn (array $x): string => $x['slugs'][$locale] ?? '', $entries);
                    $entries[$i]['slugs'][$locale] = $this->freeSlug($title, array_values($used), $locale);
                }
            }
        }
        return $entries;
    }

    /**
     * After a page was translated: stores its address in that language, so that a later change of the title does not
     * change it (PageService).
     */
    public function keepAddresses(int $pageId): void
    {
        if (!$this->available()) {
            return;
        }
        $pages = $this->sitePages();
        if (in_array($pageId, array_column($pages, 'id'), true)) {
            $this->app->settings->set(self::SETTING, ['pages' => self::entries($pages)] + $this->saved());
        }
    }

    /**
     * What is saved of the pages.
     *
     * @param list<SitePage> $pages
     * @return list<Entry>
     */
    private static function entries(array $pages): array
    {
        return array_map(static fn (array $p): array => ['id' => $p['id'], 'slug' => $p['slug'], 'menu' => $p['menu'], 'index' => $p['index'], 'slugs' => $p['slugs']], $pages);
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

    /**
     * Address of a page, in a further language only for pages with a version there.
     *
     * @param SitePage $page
     * @param string $path last part of the address of a post or event (SiteAreas)
     */
    private function urlOf(array $page, ?string $locale = null, string $path = ''): string
    {
        if ($path !== '') {
            $slug = $locale === null ? $page['slug'] : ($page['versions'][$locale]['slug'] ?? '');
            return $locale === null ? $this->host()->pageUrl($slug . '/' . $path, $this->currentRules()) : $this->localeUrl($locale, $slug . '/' . $path);
        }
        $home = $page['id'] === $this->homePageId();
        if ($locale === null) {
            return $this->host()->pageUrl($home ? '' : $page['slug'], $this->short());
        }
        return $this->localeUrl($locale, $home ? '' : ($page['versions'][$locale]['slug'] ?? ''));
    }

    /**
     * Short addresses with a language in front or an entry behind: rules of an older version do not know them yet
     * (statusItem() replaces them once a day).
     */
    private function currentRules(): bool
    {
        return $this->short() && $this->host()->shortAddressRules()['state'] !== 'outdated';
    }

    private function localeUrl(string $locale, string $slug = ''): string
    {
        // A folder of that name next to the App (e.g. /en/ of another website) would answer instead of the website.
        $short = $this->currentRules() && !$this->host()->nameTaken($locale);
        return $this->host()->pageUrl($locale . ($slug === '' ? '' : '/' . $slug), $short);
    }

    /**
     * Imprint and privacy policy: one of the pages of the website (in $locale, if it has a version there), otherwise the
     * link from the settings.
     *
     * @param list<SitePage> $pages
     * @return Legal
     */
    private function legal(array $pages, ?string $locale = null): array
    {
        $links = $this->app->settingsService()->legal();
        $find = function (string $key, string $link) use ($pages, $locale): array {
            $id = $this->savedPageId($key);
            foreach ($pages as $p) {
                if ($p['id'] === $id && $p['public']) {
                    return ['page_id' => $id, 'url' => $this->urlOf($p, isset($p['versions'][$locale ?? '']) ? $locale : null)];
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
     * What has no version in this language yet, but needs one before the language goes online (decision in Issue #273:
     * imprint and privacy policy in every language). The link from the settings counts for every language.
     *
     * @param list<SitePage> $pages
     * @param Legal $legal
     * @return list<'home'|'imprint'|'privacy'>
     */
    private function missingIn(string $locale, array $pages, array $legal): array
    {
        $ready = [];
        foreach ($pages as $p) {
            if ($p['public'] && isset($p['versions'][$locale])) {
                $ready[] = $p['id'];
            }
        }
        $missing = in_array($this->homePageId(), $ready, true) ? [] : ['home'];
        foreach (['imprint', 'privacy'] as $key) {
            if ($legal[$key]['url'] === null || ($legal[$key]['page_id'] !== null && !in_array($legal[$key]['page_id'], $ready, true))) {
                $missing[] = $key;
            }
        }
        return $missing;
    }

    /**
     * Further languages in which the website is online.
     *
     * @param list<SitePage> $pages
     * @param Legal $legal
     * @return list<string>
     */
    private function onlineLocales(array $pages, array $legal): array
    {
        if (!$this->app->features()->enabled(PageService::FEATURE)) {
            return [];
        }
        return array_values(array_filter($this->app->contentTranslations()->locales(), fn (string $l): bool => $this->missingIn($l, $pages, $legal) === []));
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
        $rows = [];
        foreach ($this->app->db->select('SELECT id, title, audience, published, body, blocks FROM {app_pages} ORDER BY sort ASC, id ASC') as $p) {
            $rows[(int) $p['id']] = $p;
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
        $fields = $this->app->contentTranslations()->ofMany(PageService::KIND, array_values(array_filter(array_column($site, 'id'), static fn (int $id): bool => $id > 0)));
        $versions = function (array $p) use ($rows, $fields): object {
            $out = [];
            foreach ($p['versions'] as $l => $v) {
                $out[$l] = $v + ['url' => $this->urlOf($p, $l), 'partly' => isset($rows[$p['id']]) && self::textsOf($rows[$p['id']], $fields[$p['id']][$l] ?? [])[2]];
            }
            return (object) $out;
        };
        return [
            'home_page_id' => $home,
            'home_page_title' => $home !== null ? ($titles[$home] ?? null) : null,
            // Home page set, but deleted or no longer public: the website shows a placeholder.
            'home_page_missing' => $home !== null && !in_array($home, array_column($pages, 'id'), true),
            'pages' => $pages,
            // News, events and gallery of the App and the contact form: also possible as pages of the website, visible as soon as guests see them
            'areas' => (new SiteAreas($this->app))->describe(),
            'pages_enabled' => $this->app->features()->enabled(PageService::FEATURE),
            'site_pages' => array_map(fn (array $p): array => ['versions' => $versions($p)] + array_diff_key($p, ['slugs' => 1]) + ['kind' => SiteAreas::IDS[$p['id']] ?? 'page', 'indexed' => $p['index'] ?? (SiteAreas::isArea($p['id']) ? SiteAreas::indexed($p['id']) : !($people[$p['id']] ?? false)), 'home' => $p['id'] === $home, 'url' => $this->urlOf($p)], $site),
            'languages' => array_map(function (string $l) use ($site, $legal): array {
                $without = $this->missingIn($l, $site, $legal);
                return ['locale' => $l, 'online' => $without === [], 'missing' => $without, 'url' => $this->localeUrl($l)];
            }, $this->app->contentTranslations()->locales()),
            'header_image' => $this->headerImage(),
            // Without mail the contact form is missing on the website, whatever the address is.
            'contact' => ['email' => $this->contactEmail(), 'mail' => $this->app->mail()->configured()],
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
     *     audience public or null), pages (all pages of the website in the order of the menu: id (or SiteAreas::IDS), slug, menu, index, slugs
     *     (language => slug); without slug it comes from the title), header_image (uid of an uploaded image or null),
     *     contact_email (for messages from the contact form, empty for none)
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
        if (array_key_exists('contact_email', $in)) {
            $email = is_string($in['contact_email']) ? trim($in['contact_email']) : '';
            if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > MemberService::EMAIL_MAX)) {
                throw ApiError::invalid(I18n::t('Bitte eine gültige E-Mail-Adresse für das Kontaktformular angeben.'));
            }
            $new['contact_email'] = $email;
        }
        $pages = array_key_exists('pages', $in) ? $this->validPages($in['pages'], $new['contact_email'] ?? $this->contactEmail()) : self::entries($this->sitePages());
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
                    $pages[] = ['id' => $id, 'slug' => $this->freeSlug($title, array_column($pages, 'slug')), 'menu' => false, 'index' => null, 'slugs' => []];
                }
            }
        }
        $pages = $this->withSlugs($pages, $this->translatedTitles(array_column($pages, 'id')));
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

    private function requireVisible(int $area): string
    {
        if (!(new SiteAreas($this->app))->visible($area)) {
            throw ApiError::invalid(I18n::t('„{title}“ geht noch nicht: Der Bereich ist aus, oder Gäste dürfen ihn nicht sehen.', ['title' => SiteAreas::title($area)]));
        }
        return self::areaTitle($area, I18n::base());
    }

    /**
     * The contact form can be added together with its address, so this looks at the new one.
     */
    private function requireContact(string $email): string
    {
        if (!$this->app->mail()->configured()) {
            throw ApiError::invalid(I18n::t('Das Kontaktformular braucht den Mailversand. Bitte zuerst unter Einstellungen → E-Mail einrichten.'));
        }
        if ($email === '') {
            throw ApiError::invalid(I18n::t('Bitte angeben, an welche E-Mail-Adresse die Nachrichten aus dem Kontaktformular gehen.'));
        }
        return self::areaTitle(SiteAreas::CONTACT, I18n::base());
    }

    /**
     * @param string $contactEmail address of the contact form after this change
     * @return list<Entry>
     */
    private function validPages(mixed $in, string $contactEmail): array
    {
        if (!is_array($in) || !array_is_list($in) || count($in) > self::PAGES_MAX) {
            throw ApiError::invalid(I18n::t('Ungültige Seiten.'));
        }
        // Pages that are already on the website may stay while they are not public (they are just not shown).
        $known = array_column($this->sitePages(), 'title', 'id');
        $slugs = array_column($this->sitePages(), 'slugs', 'id');
        $out = [];
        $titles = [];
        foreach ($in as $entry) {
            $id = is_array($entry) ? Input::integer($entry['id'] ?? null) : null;
            if (!is_array($entry) || $id === null || ($id <= 0 && !SiteAreas::isArea($id)) || isset($titles[$id])) {
                throw ApiError::invalid(I18n::t('Ungültige Seiten.'));
            }
            $titles[$id] = $known[$id] ?? match (true) {
                $id === SiteAreas::CONTACT => $this->requireContact($contactEmail),
                SiteAreas::isArea($id) => $this->requireVisible($id),
                default => $this->requirePublic($id),
            };
            $slug = $this->validSlug($entry['slug'] ?? null, array_column($out, 'slug'));
            if (I18n::isLocale($slug)) {
                throw ApiError::invalid(I18n::t('Die Adresse „{slug}“ geht nicht: Unter ihr steht die Webseite in einer anderen Sprache.', ['slug' => $slug]));
            }
            if ($slug !== '' && $this->host()->nameTaken($slug)) {
                throw ApiError::invalid(I18n::t('Die Adresse „{slug}“ ist schon belegt: Auf dem Server gibt es einen Ordner oder eine Datei mit diesem Namen.', ['slug' => $slug]));
            }
            // Without slugs (or a language in it) they stay, also those of languages that are switched off right now.
            $own = $slugs[$id] ?? [];
            $given = $entry['slugs'] ?? [];
            if (!is_array($given) || array_diff_key($given, array_flip($this->app->contentTranslations()->locales())) !== []) {
                throw ApiError::invalid(I18n::t('Ungültige Seiten.'));
            }
            foreach ($given + $own as $locale => $value) {
                $used = array_map(static fn (array $p): string => $p['slugs'][$locale] ?? '', $out);
                // An address that is only kept gives way to one that was entered.
                $own[$locale] = isset($given[$locale]) ? $this->validSlug($value, $used) : (in_array($value, $used, true) ? '' : $value);
            }
            $out[] = ['id' => $id, 'slug' => $slug, 'menu' => ($entry['menu'] ?? false) === true, 'index' => is_bool($entry['index'] ?? null) ? $entry['index'] : null, 'slugs' => $own];
        }
        // Last, so that no generated address takes one that was entered.
        foreach ($out as $i => $p) {
            if ($p['slug'] === '') {
                $out[$i]['slug'] = $this->freeSlug($titles[$p['id']], array_column($out, 'slug'));
            }
        }
        return $out;
    }

    /**
     * An entered address, '' for none.
     *
     * @param array<string> $used
     */
    private function validSlug(mixed $value, array $used): string
    {
        $slug = is_string($value) ? mb_strtolower(trim($value, " /\t\n")) : '';
        if ($slug !== '' && !Slug::valid($slug)) {
            throw ApiError::invalid(I18n::t('Die Adresse „{slug}“ geht nicht. Erlaubt sind Kleinbuchstaben a–z, Ziffern und Bindestriche, höchstens {max} Zeichen.', ['slug' => $slug, 'max' => Slug::MAX]));
        }
        if ($slug !== '' && in_array($slug, $used, true)) {
            throw ApiError::invalid(I18n::t('Die Adresse „{slug}“ ist doppelt. Jede Seite braucht eine eigene.', ['slug' => $slug]));
        }
        return $slug;
    }

    /**
     * @param array<string> $used
     * @param string|null $locale further language: its addresses are below /en/, so names of folders do not matter
     */
    private function freeSlug(string $title, array $used, ?string $locale = null): string
    {
        $base = Slug::from($title);
        $base = $base === '' ? ($locale === null ? 'seite' : 'page') : $base;
        $taken = fn (string $slug): bool => in_array($slug, $used, true) || ($locale === null && (I18n::isLocale($slug) || $this->host()->nameTaken($slug)));
        for ($slug = $base, $n = 2; $taken($slug); $n++) {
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
     * @return array{title: string, blocks: list<array<string, mixed>>, people: bool, partly: bool}|null
     */
    public function homePage(): ?array
    {
        $id = $this->homePageId();
        return $id === null ? null : $this->content($id);
    }

    /**
     * partly: in $locale some texts are only there in the base language.
     *
     * @return array{title: string, blocks: list<array<string, mixed>>, people: bool, partly: bool}|null
     */
    private function content(int $id, ?string $locale = null): ?array
    {
        if (!$this->app->features()->enabled(PageService::FEATURE)) {
            return null;
        }
        $p = $this->app->db->selectOne('SELECT * FROM {app_pages} WHERE id = ?', [$id]);
        if ($p === null || !self::isPublic($p)) {
            return null;
        }
        [$title, $blocks, $partly] = self::textsOf($p, $locale === null ? null : ($this->app->contentTranslations()->of(PageService::KIND, $id)[$locale] ?? []));
        // Always as a guest, also for someone who is logged in to the App: the website is the same for everyone.
        return ['title' => $title, 'blocks' => $this->app->blocks()->forViewer($blocks, null, false, false), 'people' => self::showsPeople($p), 'partly' => $partly];
    }

    /**
     * Title and blocks of a page, in a further language with $fields, its translation (null: the base language). The third
     * value says whether texts are missing there; blocks for members, which the website never shows, do not count.
     *
     * @param array<string, mixed> $page title, body, blocks
     * @param array<string, string>|null $fields
     * @return array{0: string, 1: list<array<string, mixed>>, 2: bool}
     */
    private static function textsOf(array $page, ?array $fields): array
    {
        $blocks = Blocks::decode($page['blocks'] ?? null, (string) ($page['body'] ?? ''));
        $blocks = array_values(array_filter($blocks, static fn (array $b): bool => ($b['audience'] ?? 'all') !== 'members'));
        if ($fields === null) {
            return [(string) $page['title'], $blocks, false];
        }
        [$title, $blocks, $total, $done] = ContentTranslations::blocksIn((string) $page['title'], $blocks, $fields);
        return [$title, $blocks, $done < $total];
    }

    /**
     * The website's answer for an address: status and HTML (or another type, then with file, the name for downloading), or
     * location for a permanent redirect. $path is empty for the home page, the slug of a page (for news and events with
     * /<id>-<title> behind it for one entry), or in a further language en or en/<slug>. While no home page is set (or it is gone), and before imprint and privacy policy are online, the home
     * page is a short note that points to the App, not indexed; the same while the area is off.
     *
     * @param array<mixed> $query parameters of the address: seite (page of the news), bild (picture of an album), ics (event
     *     as calendar file), gesendet (message of the contact form is on its way)
     * @param array<mixed>|null $form sent contact form (POST), null for reading; every other address answers it with 405
     * @param string $client address of the sender, for the limit of the contact form
     * @return array{status: int, html: string, location: string|null, type?: string, file?: string}
     */
    public function render(string $path = '', array $query = [], ?array $form = null, string $client = ''): array
    {
        if (!$this->enabled()) {
            if ($form !== null) {
                return ['status' => 405, 'html' => '', 'location' => null];
            }
            return ['status' => 200, 'html' => (new WebsiteRenderer($this->app, $this->host()))->placeholder(), 'location' => null];
        }
        [$first, $rest] = explode('/', $path, 2) + [1 => ''];
        $locale = in_array($first, $this->app->contentTranslations()->locales(), true) ? $first : null;
        // Everything below in the language of the page: own texts, dates, names of offices, albums …
        return I18n::in($locale ?? I18n::base(), function () use ($locale, $path, $rest, $query, $form, $client): array {
            $slug = $locale === null ? $path : $rest;
            return $form === null ? $this->answer($slug, $locale, $query) : $this->answer($slug, $locale, [], ['fields' => $form, 'client' => $client]);
        });
    }

    /**
     * @param array<mixed> $query
     * @param array{fields: array<mixed>, client: string}|null $sent contact form
     * @return array{status: int, html: string, location: string|null, type?: string, file?: string}
     */
    private function answer(string $slug, ?string $locale, array $query, ?array $sent = null): array
    {
        [$slug, $path] = explode('/', $slug, 2) + [1 => ''];
        $pages = $this->withAlbums($this->sitePages());
        $legal = $this->legal($pages, $locale);
        $online = $legal['imprint']['url'] !== null && $legal['privacy']['url'] !== null;
        $locales = $online ? $this->onlineLocales($pages, $legal) : [];
        $online = $online && ($locale === null || in_array($locale, $locales, true));
        $home = $this->homePageId();
        $current = null;
        foreach ($pages as $p) {
            // The legal pages answer first: they have to be online before the others.
            $allowed = $p['public'] && ($online || in_array($p['id'], [$legal['imprint']['page_id'], $legal['privacy']['page_id']], true));
            $own = $locale === null ? $p['slug'] : ($p['versions'][$locale]['slug'] ?? null);
            if ($allowed && $own !== null && ($slug === '' ? $p['id'] === $home : $own === $slug)) {
                $current = $p;
            }
        }
        if ($sent !== null && ($current === null || $current['id'] !== SiteAreas::CONTACT || $path !== '')) {
            return ['status' => 405, 'html' => '', 'location' => null];
        }
        if ($current !== null && $current['id'] === SiteAreas::CONTACT && $path === '' && $this->app->features()->enabled(PageService::FEATURE)) {
            $renderer = new WebsiteRenderer($this->app, $this->host(), $this->frame($pages, $legal, $online, $current, $locale, $locales));
            return $this->contactAnswer($renderer, $current, $this->urlOf($current, $locale), $legal['privacy']['url'], isset($query['gesendet']), $sent);
        }
        if ($current !== null && SiteAreas::isArea($current['id'])) {
            $answer = !$this->app->features()->enabled(PageService::FEATURE) ? null : $this->areaAnswer($current, $path, $query, $locale, fn (string $canonical, array $languages): WebsiteRenderer => new WebsiteRenderer(
                $this->app,
                $this->host(),
                $this->frame($pages, $legal, $online, $current, $locale, $locales, $canonical, $languages),
            ), $locales);
            if ($answer !== null) {
                return $answer;
            }
            $current = null;
        } elseif ($path !== '') {
            $current = null;
        }
        if ($current !== null && $slug !== '' && $current['id'] === $home) {
            return ['status' => 301, 'html' => '', 'location' => $this->urlOf($current, $locale)];
        }
        $content = $current !== null ? $this->content($current['id'], $locale) : null;
        $renderer = new WebsiteRenderer($this->app, $this->host(), $this->frame($pages, $legal, $online, $current, $locale, $locales));
        if ($content !== null && $current !== null) {
            return ['status' => 200, 'html' => $renderer->page($content['title'], $content['blocks'], $current['index'] ?? !$content['people'], $content['partly']), 'location' => null];
        }
        return $slug === '' && $path === '' && $locale === null
            ? ['status' => 200, 'html' => $renderer->placeholder(), 'location' => null]
            : ['status' => 404, 'html' => $renderer->notFound(), 'location' => null];
    }

    /**
     * The contact form, or its answer to a sent one. After sending, a redirect leads to the thanks, so that reloading does
     * not send the message again.
     *
     * @param SitePage $page
     * @param array{fields: array<mixed>, client: string}|null $sent
     * @return array{status: int, html: string, location: string|null}
     */
    private function contactAnswer(WebsiteRenderer $renderer, array $page, string $url, ?string $privacyUrl, bool $thanks, ?array $sent): array
    {
        $form = new ContactForm($this->app);
        $status = 200;
        $error = null;
        if ($sent !== null) {
            try {
                $form->submit($sent['fields'], $sent['client']);
                return ['status' => 303, 'html' => '', 'location' => SiteAreas::with($url, 'gesendet=1')];
            } catch (ApiError $e) {
                $status = $e->status;
                $error = $e;
            }
        }
        $html = $thanks ? $form->thanks() : $form->html($privacyUrl, $sent['fields'] ?? [], $error);
        return ['status' => $status, 'html' => $renderer->html(SiteAreas::title(SiteAreas::CONTACT), $html, !$thanks && $error === null && ($page['index'] ?? true)), 'location' => null];
    }

    /**
     * Adds the gallery if it is not one of the pages, so that single albums (block „Album“, buttons) still open on the
     * website. Then only the albums have an address, there is no list of all of them (implicit).
     *
     * @param list<SitePage> $pages
     * @return list<SitePage>
     */
    private function withAlbums(array $pages): array
    {
        $id = SiteAreas::GALLERY;
        if (in_array($id, array_column($pages, 'id'), true) || !(new SiteAreas($this->app))->visible($id)) {
            return $pages;
        }
        $versions = [];
        foreach ($this->translatedTitles([$id])[$id] ?? [] as $locale => $title) {
            $used = array_map(static fn (array $p): string => $p['versions'][$locale]['slug'] ?? '', $pages);
            $versions[$locale] = ['title' => $title, 'slug' => $this->freeSlug($title, $used, $locale)];
        }
        $title = self::areaTitle($id, I18n::base());
        $pages[] = ['id' => $id, 'slug' => $this->freeSlug($title, array_column($pages, 'slug')), 'menu' => false, 'index' => null, 'slugs' => [], 'title' => $title, 'versions' => $versions, 'public' => true, 'published' => true, 'implicit' => true];
        return $pages;
    }

    /**
     * News, events or gallery: the list, one entry, or an entry as calendar file; null when there is nothing at this address.
     *
     * @param SitePage $area
     * @param array<mixed> $query
     * @param \Closure(string, list<array{locale: string, url: string, current: bool, same: bool}>): WebsiteRenderer $renderer with the canonical address and the languages
     * @param list<string> $locales further languages that are online
     * @return array{status: int, html: string, location: string|null, type?: string, file?: string}|null
     */
    private function areaAnswer(array $area, string $path, array $query, ?string $locale, \Closure $renderer, array $locales): ?array
    {
        $areas = new SiteAreas($this->app);
        $list = $this->urlOf($area, $locale);
        $index = $area['index'] ?? SiteAreas::indexed($area['id']);
        $listed = !($area['implicit'] ?? false);
        if ($path === '') {
            if (!$listed) {
                return null;
            }
            $page = isset($query['seite']) ? Input::integer($query['seite']) : 1;
            $html = $page !== null && $page >= 1 && $page <= 10000 ? $areas->listHtml($area['id'], $list, $page) : null;
            if ($page === null || $html === null) {
                return null;
            }
            // Further pages of the list differ per language, so they are not versions of each other.
            $languages = array_map(static fn (array $l): array => ['same' => $l['same'] && $page === 1] + $l, $this->languageLinks($area, $locale, $locales));
            return ['status' => 200, 'html' => $renderer(SiteAreas::pageUrl($list, $page), $languages)->html(SiteAreas::title($area['id']), $html, $index), 'location' => null];
        }
        $entry = $areas->entry($area['id'], $path);
        if ($entry === null) {
            return null;
        }
        $base = $entry['paths'][I18n::base()];
        $right = $entry['paths'][$locale ?? I18n::base()] ?? $base;
        $url = $this->urlOf($area, $locale, $right);
        $photo = $entry['kind'] === 'gallery' && isset($query['bild']) ? Input::integer($query['bild']) ?? 0 : null;
        if ($path !== $right) {
            return ['status' => 301, 'html' => '', 'location' => $photo === null ? $url : SiteAreas::photoUrl($url, $photo)];
        }
        if (isset($query['ics']) && $entry['kind'] === 'events') {
            return ['status' => 200, 'html' => $areas->ics($entry, $url), 'location' => null, 'type' => 'text/calendar; charset=utf-8', 'file' => $right . '.ics'];
        }
        $languages = [];
        foreach ($locales === [] ? [] : [null, ...$locales] as $l) {
            $own = $entry['paths'][$l ?? I18n::base()] ?? null;
            $languages[] = ['locale' => $l ?? I18n::base(), 'url' => $this->urlOf($area, $l, $own ?? $base), 'current' => $l === $locale, 'same' => $own !== null];
        }
        // Without a translation it is the same text as in the base language: that address counts for search engines.
        $canonical = $locale === null || isset($entry['paths'][$locale]) ? $url : $this->urlOf($area, null, $base);
        $site = $renderer($canonical, $languages);
        $untranslated = is_string($entry['data']['untranslated'] ?? null) ? $entry['data']['untranslated'] : null;
        $html = $entry['kind'] === 'gallery' ? $areas->albumHtml($entry, $listed ? $list : null, $url, $photo) : $areas->entryHtml($entry, $site->blockHtml(), $list, $url);
        if ($html === null) {
            return null;
        }
        // Single pictures: search engines get the album only.
        return ['status' => 200, 'html' => $site->html($entry['title'], $html, $index && $entry['index'] && $photo === null, $untranslated), 'location' => null];
    }

    /**
     * @param list<SitePage> $pages
     * @param Legal $legal
     * @param SitePage|null $current
     * @param list<string> $locales further languages that are online
     * @param string|null $canonical address of this page if it is not the one of $current
     * @param list<array{locale: string, url: string, current: bool, same: bool}>|null $languages like languageLinks(), if it is not $current
     */
    private function frame(array $pages, array $legal, bool $online, ?array $current, ?string $locale, array $locales, ?string $canonical = null, ?array $languages = null): SiteFrame
    {
        $menu = [];
        $urls = [];
        $albums = null;
        // The area Seiten can be off while the website is still set up: then no page answers.
        if ($online && $this->app->features()->enabled(PageService::FEATURE)) {
            foreach ($pages as $p) {
                if ($p['public']) {
                    // Links to a page without a version in this language lead to the one in the base language.
                    $version = $locale !== null ? ($p['versions'][$locale] ?? null) : null;
                    $url = $this->urlOf($p, $version !== null ? $locale : null);
                    if ($p['id'] === SiteAreas::GALLERY) {
                        $albums = $url;
                    }
                    if ($p['implicit'] ?? false) {
                        continue;
                    }
                    $urls[$p['id']] = $url;
                    if ($p['menu'] && ($locale === null || $version !== null)) {
                        $menu[] = ['title' => $version['title'] ?? $p['title'], 'url' => $urls[$p['id']], 'current' => $current !== null && $current['id'] === $p['id']];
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
        return new SiteFrame(
            $locale !== null && $online ? $this->localeUrl($locale) : $this->host()->pageUrl('', $this->short()),
            $menu,
            $links,
            $urls,
            $canonical ?? ($current !== null ? $this->urlOf($current, $locale) : null),
            $current !== null && $current['id'] === $this->homePageId() ? $this->headerImage() : null,
            $languages ?? $this->languageLinks($current, $locale, $locales),
            $albums,
        );
    }

    /**
     * Choice of language: this page in every language, or the home page where it has no version. Empty while there is
     * only the base language.
     *
     * @param SitePage|null $current
     * @param list<string> $locales further languages that are online
     * @return list<array{locale: string, url: string, current: bool, same: bool}>
     */
    private function languageLinks(?array $current, ?string $locale, array $locales): array
    {
        if ($locales === []) {
            return [];
        }
        $out = [[
            'locale' => I18n::base(),
            'url' => $current !== null ? $this->urlOf($current) : $this->host()->pageUrl('', $this->short()),
            'current' => $locale === null,
            'same' => $current !== null,
        ]];
        foreach ($locales as $l) {
            $same = $current !== null && isset($current['versions'][$l]);
            $out[] = ['locale' => $l, 'url' => $same ? $this->urlOf($current, $l) : $this->localeUrl($l), 'current' => $l === $locale, 'same' => $same];
        }
        return $out;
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
            // Rules of an older version of the App are replaced by the current ones on that occasion.
            $outdated = $this->host()->shortAddressRules()['state'] === 'outdated';
            $this->saveShort($outdated ? $this->host()->setUpShortAddresses() : $this->host()->shortAddressesWork());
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
