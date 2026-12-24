<?php

declare(strict_types=1);

namespace KompanieApp\Core\Website;

/** What surrounds every page of the website (Issue #273): address of the home page, menu, legal links, own addresses. */
final class SiteFrame
{
    /**
     * @param list<array{title: string, url: string, current: bool}> $menu
     * @param list<array{title: string, url: string}> $legal imprint and privacy policy, as far as there are any
     * @param array<int, string> $pageUrls addresses of the App's own pages that are on the website (page ID => address)
     * @param string|null $canonical the one address of this page for search engines
     * @param array{url: string, width: int, height: int}|null $image header image (home page only)
     */
    public function __construct(
        public readonly string $homeUrl,
        public readonly array $menu = [],
        public readonly array $legal = [],
        public readonly array $pageUrls = [],
        public readonly ?string $canonical = null,
        public readonly ?array $image = null,
    ) {
    }
}
