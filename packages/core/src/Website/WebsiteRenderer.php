<?php

declare(strict_types=1);

namespace KompanieApp\Core\Website;

use KompanieApp\Core\App;
use KompanieApp\Core\Domain\ContentTranslations;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\WebsiteHost;

/**
 * HTML of the website (Issue #273): one page with header, menu, the blocks (BlockHtml) and a footer with imprint and
 * privacy policy (SiteFrame). Plain HTML and one stylesheet from the own server: no scripts, no cookies, nothing from other servers.
 */
final class WebsiteRenderer
{
    /** Name of each language in itself, for those who do not read the current one (like the App, language.tsx) */
    private const LANGUAGES = ['de' => 'Deutsch', 'en' => 'English'];

    private readonly SiteFrame $frame;

    public function __construct(private readonly App $app, private readonly WebsiteHost $host, ?SiteFrame $frame = null)
    {
        $this->frame = $frame ?? new SiteFrame($host->pageUrl('', false));
    }

    /**
     * A page from blocks (as forViewer() returns them for a guest).
     *
     * @param list<array<string, mixed>> $blocks
     * @param bool $index may search engines list it?
     * @param bool $partly in a further language: some texts are only there in the base language
     */
    public function page(string $title, array $blocks, bool $index, bool $partly = false): string
    {
        return $this->html($title, $this->blockHtml()->blocks($blocks), $index, $partly ? ContentTranslations::PARTLY : null);
    }

    /**
     * A page with content that is HTML already (news, events and albums, SiteAreas).
     *
     * @param string|null $untranslated in a further language: what is only there in the base language (ContentTranslations NONE, PARTLY)
     */
    public function html(string $title, string $content, bool $index, ?string $untranslated = null): string
    {
        $base = ['language' => I18n::base() === 'de' ? I18n::t('Deutsch') : I18n::t('Englisch')];
        $note = match ($untranslated) {
            null => '',
            ContentTranslations::NONE => I18n::t('Nur auf {language} verfügbar', $base),
            default => I18n::t('Teilweise nur auf {language} verfügbar', $base),
        };
        $body = '<h1 class="site-title">' . self::e($title) . '</h1>' . ($note !== '' ? '<p class="muted">' . self::e($note) . '</p>' : '') . $content;
        return $this->document($title, $body, !$index);
    }

    public function blockHtml(): BlockHtml
    {
        return new BlockHtml($this->app, $this->frame->pageUrls, $this->frame->albumsUrl);
    }

    /** While there is no home page: a short note with the way to the App (if there is one for visitors), not indexed. */
    public function placeholder(): string
    {
        $name = $this->app->config->name();
        $body = '<h1 class="site-title">' . self::e($name) . '</h1>'
            . '<p>' . self::e(I18n::t('Hier entsteht unsere Webseite.')) . '</p>'
            . ($this->appLink() ? '<p class="block-button"><a class="site-btn" href="' . self::e($this->app->env->appUrl()) . '">' . self::e(I18n::t('Zur App')) . '</a></p>' : '');
        return $this->document('', $body, true);
    }

    /** For addresses without a page, not indexed. */
    public function notFound(): string
    {
        $title = I18n::t('Seite nicht gefunden');
        $body = '<h1 class="site-title">' . self::e($title) . '</h1>'
            . '<p>' . self::e(I18n::t('Unter dieser Adresse gibt es keine Seite.')) . '</p>'
            . '<p class="block-button"><a class="site-btn" href="' . self::e($this->frame->homeUrl) . '">' . self::e(I18n::t('Zur Startseite')) . '</a></p>';
        return $this->document($title, $body, true);
    }

    /** CSS of the website: colours of the association, then the fixed rules (website.css). */
    public static function stylesheet(App $app): string
    {
        $color = static fn (string $c, string $fallback): string => preg_match('/^#[0-9a-fA-F]{6}$/', $c) === 1 ? $c : $fallback;
        return ':root{--site-primary:' . $color($app->config->primaryColor(), '#2e6b3f') . ';--site-accent:' . $color($app->config->accentColor(), '#c9a24a') . "}\n"
            . (string) file_get_contents(__DIR__ . '/website.css');
    }

    /** Version of the stylesheet for its address (changes with colours and rules). */
    public static function stylesheetVersion(App $app): string
    {
        return substr(sha1(self::stylesheet($app)), 0, 12);
    }

    /** Does the website lead visitors to the App? Not if the association has only the website: then the App is just its administration. */
    private function appLink(): bool
    {
        return !$this->app->features()->websiteOnly();
    }

    private function document(string $title, string $body, bool $noindex): string
    {
        $name = $this->app->config->name();
        // The description of the association exists only in the base language.
        $description = I18n::locale() === I18n::base() ? trim($this->app->config->description()) : '';
        $links = '';
        foreach ($this->frame->legal as $link) {
            $links .= '<a href="' . self::e($link['url']) . '">' . self::e($link['title']) . '</a>';
        }
        $links .= $this->appLink() ? '<a href="' . self::e($this->app->env->appUrl()) . '">App</a>' : '';
        $menu = '';
        foreach ($this->frame->menu as $item) {
            $menu .= '<li><a href="' . self::e($item['url']) . '"' . ($item['current'] ? ' aria-current="page"' : '') . '>' . self::e($item['title']) . '</a></li>';
        }
        $image = $this->frame->image;
        $canonical = $noindex ? null : $this->frame->canonical;
        // For search engines: the versions of this page in the other languages; without a suitable one the base language.
        $versions = array_values(array_filter($this->frame->languages, static fn (array $l): bool => $l['same']));
        $alternates = '';
        if ($canonical !== null && count($versions) > 1) {
            foreach ($versions as $l) {
                $alternates .= '<link rel="alternate" hreflang="' . $l['locale'] . '" href="' . self::e($l['url']) . '">';
            }
            $alternates .= '<link rel="alternate" hreflang="x-default" href="' . self::e($versions[0]['url']) . '">';
        }
        $languages = '';
        foreach ($this->frame->languages as $l) {
            if (!$l['current']) {
                $languages .= '<a class="site-lang" href="' . self::e($l['url']) . '" lang="' . $l['locale'] . '" hreflang="' . $l['locale'] . '">' . (self::LANGUAGES[$l['locale']] ?? strtoupper($l['locale'])) . '</a>';
            }
        }
        return '<!doctype html><html lang="' . I18n::locale() . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title === '' || $title === $name ? $name : $title . ' – ' . $name) . '</title>'
            . ($description !== '' ? '<meta name="description" content="' . self::e($description) . '">' : '')
            . ($noindex ? '<meta name="robots" content="noindex">' : '')
            . ($canonical !== null ? '<link rel="canonical" href="' . self::e($canonical) . '">' : '')
            . $alternates
            . '<meta name="theme-color" content="' . self::e($this->app->config->primaryColor()) . '">'
            . '<link rel="stylesheet" href="' . self::e($this->host->stylesheetUrl(self::stylesheetVersion($this->app))) . '">'
            . '<link rel="icon" href="' . self::e($this->iconUrl('favicon-32')) . '" sizes="32x32">'
            . '<link rel="apple-touch-icon" href="' . self::e($this->iconUrl('apple-touch-icon')) . '">'
            . '</head><body>'
            . '<header class="site-header"><div class="site-wrap">'
            . '<a class="site-brand" href="' . self::e($this->frame->homeUrl) . '"><img src="' . self::e($this->iconUrl('icon-192')) . '" alt="" width="40" height="40"><span>' . self::e($name) . '</span></a>'
            . '<span class="site-actions">' . $languages . ($this->appLink() ? '<a class="site-app" href="' . self::e($this->app->env->appUrl()) . '">' . self::e(I18n::t('Zur App')) . '</a>' : '') . '</span>'
            . '</div>'
            . ($menu !== '' ? '<nav class="site-menu" aria-label="' . self::e(I18n::t('Menü')) . '"><ul class="site-wrap">' . $menu . '</ul></nav>' : '')
            . '</header>'
            // Decoration without information of its own, therefore without alternative text
            . ($image !== null ? '<div class="site-hero"><img src="' . self::e($image['url']) . '" alt="" width="' . $image['width'] . '" height="' . $image['height'] . '"></div>' : '')
            . '<main class="site-wrap site-main">' . $body . '</main>'
            . '<footer class="site-footer"><div class="site-wrap"><nav class="site-legal" aria-label="' . self::e(I18n::t('Rechtliches')) . '">' . $links . '</nav>'
            . '<span>© ' . $this->app->time()->format($this->app->time()->timestamp(), 'Y') . ' ' . self::e($name) . '</span></div></footer>'
            . '</body></html>';
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Symbol aus dem eigenen Logo (Einstellungen → Aussehen), sonst das aus dem Paket */
    private function iconUrl(string $name): string
    {
        return $this->app->branding()->imageUrl($name) ?? $this->host->iconUrl($name . '.png');
    }
}
