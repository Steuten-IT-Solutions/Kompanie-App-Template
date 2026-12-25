<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

/**
 * Where the website is served (Issue #273): the entry file in the folder above the program, which shows the website at
 * the address of the association (e.g. https://example.org/ while the App runs at https://example.org/app/). Only the
 * standalone version has one; WordPress keeps managing its own pages, so there the website area is not available.
 */
interface WebsiteHost
{
    /**
     * State of the entry file.
     *
     * - state: installed (our entry file is there), missing (none yet, it can be created), outdated (ours, but for
     *   another program folder; it can be written again), occupied (another start page
     *   is there, e.g. an older website; it is never overwritten), not_writable (PHP may not create files there),
     *   root (the program itself is at the top of the address, so there is no folder above it for the website)
     * - url: address of the website (null for root)
     * - file: name of the other start page for occupied, otherwise null
     * - folder: name of the program folder, e.g. app
     * - content: what the entry file contains (for uploading it by hand)
     *
     * @return array{state: string, url: string|null, file: string|null, folder: string, content: string}
     */
    public function entryStatus(): array;

    /**
     * Creates the entry file. Only when entryStatus() says missing or outdated; never replaces another file.
     *
     * @throws \KompanieApp\Core\Http\ApiError 409 when the state is neither missing nor outdated
     */
    public function installEntry(): void;

    /**
     * Address of a page. Short (…/ueber-uns) when $short, otherwise with a parameter (…/?page=ueber-uns), which works
     * on every server. Empty slug: the home page. In a further language the slug is en or en/about-us. Without a place for the website (root) the App's address.
     */
    public function pageUrl(string $slug, bool $short): string;

    /**
     * State of the rules (.htaccess) for short addresses in the folder of the entry file.
     *
     * - state: installed (our rules are there), missing (no .htaccess yet, it can be created), outdated (exactly the
     *   rules an older version created; they can be replaced), other (there is one without our rules; it is never
     *   changed), not_writable, root (no folder above the program)
     * - content: the rules (for adding them by hand)
     *
     * @return array{state: string, content: string}
     */
    public function shortAddressRules(): array;

    /**
     * Creates the rules where there is no .htaccess yet (or replaces outdated ones) and checks with a request to the own address whether short
     * addresses reach the website. Rules created here that do not work are removed again.
     */
    public function setUpShortAddresses(): bool;

    /** Do short addresses reach the website right now? Only checks (request to the own address), changes nothing. */
    public function shortAddressesWork(): bool;

    /** Is there already a file or folder of this name next to the entry file, e.g. the program folder? */
    public function nameTaken(string $slug): bool;

    /** Address of the website's stylesheet; $version changes when its content changes (caching). */
    public function stylesheetUrl(string $version): string;

    /** Address of an App icon, e.g. icon-192.png or favicon-32.png (built from the association's logo). */
    public function iconUrl(string $file): string;
}
