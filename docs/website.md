# Website

Website for visitors (Issue #273). Developer docs for the website are in English; the interface and the manual stay
German.

## Decisions (13.11.2026)

- The website builds on the existing own pages (`app_pages`, `PageService`) and blocks (`Domain/Blocks`). There is no
  separate page model or block catalogue. The data model is to be prepared for two languages; the first steps are German
  only.
- The standalone version comes first. WordPress keeps managing its own pages; Gutenberg blocks follow later.
- PHP stays at 8.1 or newer.
- Steps: (1) area switch, right, entry file, home page; then drafts and publishing, more pages with addresses, a menu and
  the rule that nothing goes online before imprint and privacy policy.

## What exists

- **Area `website`** (`Features::DEFINITIONS`, requires `pages`). It needs a place for the website: `App::$websiteHost`
  (`Port\WebsiteHost`). Without one (WordPress) the area is missing from the list and always off (`Features::HOSTED`).
- **Right `manage_website`** (needs `member`); switching the area on creates the role „Webseite verwalten“.
- **Settings** `website` = `{home_page_id, imprint_page_id, privacy_page_id, pages: [{id, slug, menu, index}],
  header_image, short}`. All are own pages, published and with audience `public` (drafts and `in_app`: see `PageService`);
  `pages` is in the order of the menu and always contains the other three. Slugs are stored, so a new title does not
  change an address. `WebsiteService::content()` renders blocks with
  `Blocks::forViewer($blocks, null, false, false)`: always as a guest, also for someone logged in to the App, so blocks
  for members never reach the website.
- **Rendering** in the core (`Website/WebsiteRenderer`, `Website/BlockHtml`, `Website/website.css`): plain HTML, one
  stylesheet from the own server, no scripts, no cookies, nothing from other servers. Links into the App (`#/…`) point to
  the App's address. Pages with people (block `contacts`) get `noindex` unless `index` says otherwise (null: decided this way,
  true, false). `header_image` (`rich_images`, owner `website`) is shown on the home page only. Without a home page a short
  placeholder with the way to the App (`noindex`).
- **Imprint and privacy policy first**: each is a page (`imprint_page_id`, `privacy_page_id`) or the link from the settings.
  Until both are there, `WebsiteService::render()` answers only these pages; the home page is the placeholder, everything
  else 404.
- **Links between pages**: `#/seiten/<id>` in a button leads to the page's address on the website if it is there (`BlockHtml`).
- **Routes** `GET`/`PATCH /admin/website`, `POST /admin/website/entry`, `POST /admin/website/addresses` (tag `Webseite` in `api/openapi.yaml`).
- **Status page**: `WebsiteService::statusItem()` while the area is on.

## Standalone version

The program stays in its folder (usually `/app/`); the website is served from the folder above it.

- `StandaloneWebsiteHost` checks and writes the entry file `index.php` there. Its content only defines
  `KOMPANIE_WEBSITE` and includes `<program folder>/index.php`, so it never changes with an update (updates replace only
  `StandaloneUpdateTarget::PROGRAM`). It carries the marker `kompanie-app-website`.
- States: `installed`, `missing`, `outdated` (ours, for another folder name), `occupied` (another `index.php`,
  `index.html` …: never replaced), `not_writable` (the Verwaltung shows the content for uploading by hand), `root` (the
  App is at the top of the address, so there is no folder above it).
- `Kernel::handleHttp()` answers through `handleWebsite()` when `KOMPANIE_WEBSITE` is defined: the home page with a
  strict CSP (`default-src 'none'; style-src 'self'; img-src 'self' data:`), `Cache-Control: no-cache`, no session. With
  the area off it redirects to the App. The stylesheet is the App route `webseite.css?v=<hash>`.
- **Addresses**: `/?page=ueber-uns` works everywhere; `/ueber-uns` needs rules (`StandaloneWebsiteHost::rules()`, or
  `try_files … /index.php` on nginx). `setUpShortAddresses()` creates `.htaccess` only where there is none, then requests an
  unknown address and looks for the header `X-Kompanie-Webseite`; if it is missing, the file is removed again. An existing
  `.htaccess` is never changed. `short` decides which form links and `rel="canonical"` use; both forms always answer. The
  status page checks it again once a day. The rules match only names with one part that are neither file nor folder, so other
  folders next to the App are not affected.

## Next

- Pages in further languages (`/en/…`, hreflang): slugs per language can go next to `slug`.
- Gutenberg blocks for WordPress.
