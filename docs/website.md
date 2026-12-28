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
- **Settings** `website` = `{home_page_id, imprint_page_id, privacy_page_id, pages: [{id, slug, menu, index, slugs}],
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
- **Further languages**: those switched on in the App (`ContentTranslations::locales()`). A page has a version there as soon as
  its title is translated (table `translations`, kind `page`); missing texts are shown in the base language with a note. The
  address is `/en/<slug>` (`/?page=en/<slug>`), the slug per language is in `slugs` and is stored when the translation is
  saved (`keepAddresses()`), so a new title does not change it. A language is online once home page, imprint and privacy
  policy have a version there; the link from the settings counts for every language (`missingIn()`). Then every page has the
  links to the other languages in the header and `hreflang` (with `x-default`: the base language). The menu shows only pages
  with a version; buttons to other pages lead to the base language. `I18n::in()` renders own texts, dates and names in the
  language of the page. Visitors are never redirected by the language of their browser.
- **News and events** (`Website/SiteAreas`): both can stand among the `pages`, with the fixed IDs -1 (news) and -2 (events); an
  older version of the App skips them. They show what a guest sees: the area is on and guests have `view_news` or
  `view_events`, otherwise the page is missing like one that is only for members. `/<slug>` is the list (news: ten per page,
  `?seite=2`), `/<slug>/<id>-<title>` one entry. Only the ID counts, another title redirects (301) to the current address.
  `?ics=1` at an event answers with a calendar file (`Domain/Ics`). News from another website or a feed are only listed, without
  pictures, and link to the original. The titles are translated by the App; an entry without a translation is shown in the
  base language with a note, and its `rel="canonical"` is the address there. They cannot be home page, imprint or privacy
  policy.
- **Gallery** (`SiteAreas::GALLERY`, -3): the list of all albums with public pictures if it is one of the `pages`; `/<slug>/<id>-<title>`
  is an album, with `?bild=<id>` one picture or video large. Albums have an address even while the gallery is not a page
  (`WebsiteService::withAlbums()`, then under `/galerie/…` without a list), so the block `album` and buttons to `#/galerie/<id>`
  stay on the website. `noindex` unless `index` is true, single pictures always. Videos come through the App
  (`media-src 'self'`).
- **Contact form** (`SiteAreas::CONTACT`, -4, `Website/ContactForm`): name, email address and message go by mail to `contact_email`,
  with the visitor as reply address; nothing is stored. The page is missing while there is no address or mail is not set up.
  `POST` to the same address, without scripts, cookies or a CSRF token (it needs no session); any other address answers `POST`
  with 405. After sending, a redirect (303) to `?gesendet=1` shows the thanks. Against spam: honeypot and signed time
  (`Domain/FormTrap`), at most two links, five messages per sender and hour (only a hash of the IP address, in the cache) and
  100 per day.
- **Links between pages**: `#/news`, `#/news/<id>`, `#/termine` and `#/termine/termin/<id>` lead to these pages if they are there;
  `#/seiten/<id>` in a button leads to the page's address on the website if it is there (`BlockHtml`).
- **Routes** `GET`/`PATCH /admin/website`, `POST /admin/website/entry`, `POST /admin/website/addresses` (tag `Webseite` in `api/openapi.yaml`).
- **Status page**: `WebsiteService::statusItem()` while the area is on.

- **Only the website booked** (`offer: website` in the update list, `Features::websiteOnly()`, `websiteOnly` in `/config`): the
  App is just the administration of the website. The website never links to it (header, footer, placeholder; buttons and
  links to `#/…` that are not on the website are left out, `BlockHtml::href()`), and with the area off its address shows the
  placeholder instead of redirecting. `Features::WEBSITE_AREAS` are the areas that can be switched on; the others are missing
  from the list unless one is still on. In the App they are tiles of the Verwaltung instead of tabs, guests only get the login
  form, and setup skips the members.

## Standalone version

The program stays in its folder (usually `/app/`); the website is served from the folder above it.

- `StandaloneWebsiteHost` checks and writes the entry file `index.php` there. Its content only defines
  `KOMPANIE_WEBSITE` and includes `<program folder>/index.php`, so it never changes with an update (updates replace only
  `StandaloneUpdateTarget::PROGRAM`). It carries the marker `kompanie-app-website`.
- States: `installed`, `missing`, `outdated` (ours, for another folder name), `occupied` (another `index.php`,
  `index.html` …: never replaced), `not_writable` (the Verwaltung shows the content for uploading by hand), `root` (the
  App is at the top of the address, so there is no folder above it).
- `Kernel::handleHttp()` answers through `handleWebsite()` when `KOMPANIE_WEBSITE` is defined: the home page with a
  strict CSP (`default-src 'none'; style-src 'self'; img-src 'self' data:; media-src 'self'`), `Cache-Control: no-cache`, no session. With
  the area off it redirects to the App. The stylesheet is the App route `webseite.css?v=<hash>`.
- **Addresses**: `/?page=ueber-uns` works everywhere; `/ueber-uns` needs rules (`StandaloneWebsiteHost::rules()`, or
  `try_files … /index.php` on nginx). `setUpShortAddresses()` creates `.htaccess` only where there is none, then requests an
  unknown address and looks for the header `X-Kompanie-Webseite`; if it is missing, the file is removed again. An existing
  `.htaccess` is never changed. `short` decides which form links and `rel="canonical"` use; both forms always answer. The
  status page checks it again once a day. The rules match only names with one part (with two letters for the language in
  front and an entry `/<id>-<title>` behind) that are neither file nor folder, so other folders next to the App are not affected. Rules exactly as an older version
  created them (`outdated`, `OLD_NAMES`) are replaced; until then such addresses use the long form. If there is a folder named like a language, its pages use the long
  form.

## Next

- Gutenberg blocks for WordPress.
