<?php

declare(strict_types=1);

namespace KompanieApp\Core\Website;

/** What surrounds every page of the website (Issue #273): address of the home page, menu, legal links, own addresses, languages. */
final class SiteFrame
{
    /**
     * @param list<array{title: string, url: string, current: bool}> $menu
     * @param list<array{title: string, url: string}> $legal imprint and privacy policy, as far as there are any
     * @param array<int, string> $pageUrls addresses of the App's own pages that are on the website (page ID => address)
     * @param string|null $canonical the one address of this page for search engines
     * @param array{url: string, width: int, height: int}|null $image header image (home page only)
     * @param list<array{locale: string, url: string, current: bool, same: bool}> $languages languages of the website, the
     *     base language first (empty while there is only one); same: the address is this page and not the home page
     * @param string|null $albumsUrl address in front of the single albums (SiteAreas); null: not on the website
     */
    public function __construct(
        public readonly string $homeUrl,
        public readonly array $menu = [],
        public readonly array $legal = [],
        public readonly array $pageUrls = [],
        public readonly ?string $canonical = null,
        public readonly ?array $image = null,
        public readonly array $languages = [],
        public readonly ?string $albumsUrl = null,
    ) {
    }
}
