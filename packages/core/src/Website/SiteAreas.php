<?php

declare(strict_types=1);

namespace KompanieApp\Core\Website;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\AppNewsSource;
use KompanieApp\Core\Domain\Blocks\ContactsBlock;
use KompanieApp\Core\Domain\EventService;
use KompanieApp\Core\Domain\GalleryUploadService;
use KompanieApp\Core\Domain\Ics;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;

/**
 * Areas of the App as pages of the website (Issue #273): News („Aktuelles“), the public events („Termine“) and the gallery
 * („Galerie“), each a list with one page per post, event or album, and the contact form („Kontakt“, ContactForm). They stand among the own pages in the setting website (address, menu, order),
 * with a fixed negative ID instead of the ID of an own page (IDS), so an older version of the App simply skips them.
 *
 * - Visitors see what a guest without login sees in the App: the area must be on and guests need view_news,
 *   view_events or view_gallery. Otherwise the page is missing on the website, like an own page that is only for members.
 * - Addresses: <slug> is the list, <slug>/<id>-<title> one entry. Only the ID counts; with an old title WebsiteService
 *   redirects to the current address.
 * - News from another website or feed (RemoteNewsSource) are only listed and link to the original: their HTML and pictures
 *   come from other servers, which the website does not load from.
 * - Albums only have their public pictures and videos; an album without any is missing. They can be opened even while the
 *   gallery is not among the pages (WebsiteService::withAlbums()), so that the block „Album“ never leads away from the website.
 * - The contact form is there as soon as the App can send mail and has an address for the messages.
 * - Further languages: the lists exist in every language; an entry without a translation is shown in the base language
 *   with a note, and for search engines its address in the base language counts.
 *
 * @phpstan-type Entry array{kind: 'news'|'events'|'gallery', title: string, paths: array<string, string>, index: bool, data: array<string, mixed>}
 */
final class SiteAreas
{
    public const NEWS = -1;
    public const EVENTS = -2;
    public const GALLERY = -3;
    public const CONTACT = -4;
    public const IDS = [self::NEWS => 'news', self::EVENTS => 'events', self::GALLERY => 'gallery', self::CONTACT => 'contact'];
    /** Posts per page of the list */
    public const PER_PAGE = 10;

    public function __construct(private readonly App $app)
    {
    }

    public static function isArea(int $id): bool
    {
        return isset(self::IDS[$id]);
    }

    /** Title of the page in the current language. */
    public static function title(int $id): string
    {
        return match ($id) {
            self::NEWS => I18n::t('Aktuelles'),
            self::EVENTS => I18n::t('Termine'),
            self::GALLERY => I18n::t('Galerie'),
            default => I18n::t('Kontakt'),
        };
    }

    /** Do visitors see this area (area on, guests may see it)? */
    public function visible(int $id): bool
    {
        $guest = $this->app->anonymous();
        return match ($id) {
            self::NEWS => $this->app->features()->enabled('news') && $guest->can(Capability::ViewNews) && $this->app->newsService()->available(),
            self::EVENTS => $this->app->features()->enabled('events') && $guest->can(Capability::ViewEvents),
            self::GALLERY => $this->app->features()->enabled('gallery') && $guest->can(Capability::ViewGallery) && $this->app->gallery()->isConfigured(),
            self::CONTACT => $this->app->website()->contactEmail() !== '' && $this->app->mail()->configured(),
            default => false,
        };
    }

    /** @return list<array{id: int, kind: string, title: string, visible: bool}> what can be on the website besides the own pages */
    public function describe(): array
    {
        return array_map(fn (int $id): array => ['id' => $id, 'kind' => self::IDS[$id], 'title' => self::title($id), 'visible' => $this->visible($id)], array_keys(self::IDS));
    }

    /** May search engines list the area unless the administration says otherwise? Not the gallery: its pictures show people. */
    public static function indexed(int $id): bool
    {
        return $id !== self::GALLERY;
    }

    /** Last part of the address of an entry: ID and title, e.g. 12-sommerfest. */
    public static function path(int|string $id, string $title): string
    {
        $slug = Slug::from($title);
        return $id . ($slug === '' ? '' : '-' . $slug);
    }

    /**
     * One post, event or album in the current language; null when there is none. paths: last part of its address per language, as
     * far as the title is translated (always in the base language).
     *
     * @return Entry|null
     */
    public function entry(int $area, string $path): ?array
    {
        if ($area === self::CONTACT || preg_match('~^([1-9]\d{0,17})(-[^/]*)?$~D', $path, $m) !== 1 || !$this->visible($area)) {
            return null;
        }
        $id = (int) $m[1];
        if ($area === self::NEWS) {
            if (!$this->app->newsService()->inApp()) {
                return null;
            }
            try {
                $data = $this->app->newsService()->item((string) $id, null);
            } catch (ApiError) {
                return null;
            }
            $base = (string) ($this->app->newsService()->appSource()->row($id)['title'] ?? '');
            $kind = AppNewsSource::KIND;
            // Like own pages: search engines do not list what shows people (block contacts).
            $index = !in_array(ContactsBlock::TYPE, array_column((array) ($data['blocks'] ?? []), 'type'), true);
        } elseif ($area === self::GALLERY) {
            $data = $this->app->gallery()->album($id, false);
            if ($data === null) {
                return null;
            }
            $base = (string) (I18n::in(I18n::base(), fn (): ?array => $this->app->gallery()->album($id, false))['title'] ?? '');
            $kind = GalleryUploadService::KIND;
            $index = true;
        } else {
            $data = $this->app->events()->get($id);
            if ($data === null) {
                return null;
            }
            $data = $this->app->eventAttachments()->withFiles([$data], false)[0];
            $base = (string) ($this->app->events()->get($id, true)['title'] ?? '');
            $kind = EventService::KIND;
            $index = true;
        }
        $paths = [I18n::base() => self::path($id, $base)];
        foreach ($this->app->contentTranslations()->of($kind, $id) as $locale => $fields) {
            if (($fields['title'] ?? '') !== '') {
                $paths[$locale] = self::path($id, $fields['title']);
            }
        }
        return ['kind' => self::IDS[$area], 'title' => (string) $data['title'], 'paths' => $paths, 'index' => $index, 'data' => $data];
    }

    /**
     * The list of an area as HTML; null for a page behind the end.
     *
     * @param string $url address of the list in the current language
     */
    public function listHtml(int $area, string $url, int $page): ?string
    {
        if ($area === self::EVENTS) {
            return $page === 1 ? self::eventList(array_values($this->app->events()->upcoming()), $url) : null;
        }
        if ($area === self::GALLERY) {
            return $page === 1 ? $this->albumList($url) : null;
        }
        try {
            $res = $this->app->newsService()->page($page, self::PER_PAGE);
        } catch (ApiError) {
            return '<p class="muted">' . self::e(I18n::t('Die Beiträge sind gerade nicht erreichbar. Bitte später erneut versuchen.')) . '</p>';
        }
        if ($res['items'] === []) {
            return $page === 1 ? '<p class="muted">' . self::e(I18n::t('Noch keine Beiträge.')) . '</p>' : null;
        }
        $html = $this->newsList(array_values($res['items']), $url);
        $links = '';
        if ($page > 1) {
            $links .= '<a class="site-btn site-btn-secondary" rel="prev" href="' . self::e(self::pageUrl($url, $page - 1)) . '">' . self::e(I18n::t('Neuere Beiträge')) . '</a>';
        }
        if ($page < $res['totalPages']) {
            $links .= '<a class="site-btn site-btn-secondary" rel="next" href="' . self::e(self::pageUrl($url, $page + 1)) . '">' . self::e(I18n::t('Ältere Beiträge')) . '</a>';
        }
        return $html . ($links !== '' ? '<nav class="site-pages" aria-label="' . self::e(I18n::t('Weitere Beiträge')) . '">' . $links . '</nav>' : '');
    }

    /** Address of a further page of the list. */
    public static function pageUrl(string $url, int $page): string
    {
        return $page <= 1 ? $url : self::with($url, 'seite=' . $page);
    }

    /** Address of one picture or video of an album. */
    public static function photoUrl(string $url, int $photo): string
    {
        return self::with($url, 'bild=' . $photo);
    }

    /** Address with one more parameter. */
    public static function with(string $url, string $query): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . $query;
    }

    /**
     * Posts with date, title and beginning, each with the way to its page ($url: address of the list on the website, null:
     * not there, then in the App if visitors have one) or, from another website, to the original.
     *
     * @param list<array<string, mixed>> $items
     */
    public function newsList(array $items, ?string $url): string
    {
        $inApp = $this->app->newsService()->inApp();
        $out = '<ul class="site-news">';
        foreach ($items as $n) {
            $link = (string) ($n['link'] ?? '');
            if ($inApp) {
                $href = $url !== null ? $url . '/' . self::path((string) $n['id'], (string) $n['title'])
                    : ($this->app->features()->websiteOnly() ? null : $this->app->env->appUrl() . '#/news/' . rawurlencode((string) $n['id']));
                $attr = $href !== null ? ' href="' . self::e($href) . '"' : '';
            } else {
                $attr = $link !== '' ? ' href="' . self::e($link) . '" target="_blank" rel="noopener noreferrer"' : '';
            }
            $title = self::e((string) $n['title']);
            // Pictures of another website would be loaded from there; the website stays on the own server.
            $image = $inApp && is_string($n['image'] ?? null) ? '<img src="' . self::e($n['image']) . '" alt="" loading="lazy">' : '';
            $out .= '<li>' . $image . '<div><h2>' . ($attr !== '' ? '<a' . $attr . '>' . $title . '</a>' : $title) . '</h2>'
                . $this->date((string) $n['date'])
                . ((string) $n['excerpt'] !== '' ? '<p>' . self::e((string) $n['excerpt']) . '</p>' : '') . '</div></li>';
        }
        return $out . '</ul>';
    }

    /**
     * Events with date, title and place; with $url (address of the list on the website) each title leads to its page.
     *
     * @param list<array<string, mixed>> $events
     */
    public static function eventList(array $events, ?string $url): string
    {
        if ($events === []) {
            return '<p class="muted">' . self::e(I18n::t('Zurzeit steht nichts an.')) . '</p>';
        }
        $out = '<ul class="block-events-list">';
        foreach ($events as $e) {
            $title = self::e((string) $e['title']);
            $out .= '<li><span class="block-events-when">' . self::e(BlockHtml::eventWhen($e)) . '</span><span><strong>'
                . ($url !== null ? '<a href="' . self::e($url . '/' . self::path((int) $e['id'], (string) $e['title'])) . '">' . $title . '</a>' : $title) . '</strong>'
                . ((string) ($e['location'] ?? '') !== '' ? '<span class="muted"> · ' . self::e((string) $e['location']) . '</span>' : '') . '</span></li>';
        }
        return $out . '</ul>';
    }

    /** Albums with public pictures by year, each with its title picture. $url: address of the list */
    private function albumList(string $url): string
    {
        $out = '';
        foreach ($this->app->gallery()->overview(false) as $year) {
            $out .= '<h2>' . self::e($year['year']) . '</h2><ul class="site-albums">';
            foreach ($year['albums'] as $a) {
                $count = (int) $a['count'];
                $out .= '<li><a href="' . self::e($url . '/' . self::path((int) $a['id'], (string) $a['title'])) . '">'
                    . (is_string($a['cover']) && $a['cover'] !== '' ? '<img src="' . self::e($a['cover']) . '" alt="" loading="lazy">' : self::play())
                    . '<strong>' . self::e((string) $a['title']) . '</strong><span class="muted">' . self::e(self::mediaCount($count, (int) $a['video_count'])) . '</span></a></li>';
            }
            $out .= '</ul>';
        }
        return $out !== '' ? $out : '<p class="muted">' . self::e(I18n::t('Noch keine Bilder in der Galerie.')) . '</p>';
    }

    private static function mediaCount(int $count, int $videos): string
    {
        return match (true) {
            $videos === 0 => I18n::tn('{count} Bild', '{count} Bilder', $count),
            $videos === $count => I18n::tn('{count} Video', '{count} Videos', $count),
            default => I18n::tn('{count} Bild oder Video', '{count} Bilder und Videos', $count),
        };
    }

    /** Tile of a video without a preview picture. */
    private static function play(): string
    {
        return '<span class="site-play" aria-hidden="true">▶</span>';
    }

    /**
     * An album: all its public pictures and videos, or with $photo one of them, large, with the way to the next. Null if the
     * album does not have it (any more).
     *
     * @param Entry $entry
     * @param string|null $listUrl address of the list of all albums, if it is on the website
     * @param string $url address of the album
     */
    public function albumHtml(array $entry, ?string $listUrl, string $url, ?int $photo = null): ?string
    {
        $photos = array_values((array) $entry['data']['photos']);
        $count = count($photos);
        $label = static fn (int $i): string => ($photos[$i]['type'] ?? '') === 'video'
            ? I18n::t('Video {number} von {count}', ['number' => $i + 1, 'count' => $count])
            : I18n::t('Bild {number} von {count}', ['number' => $i + 1, 'count' => $count]);
        $size = static fn (array $p): string => (int) $p['width'] > 0 && (int) $p['height'] > 0 ? ' width="' . (int) $p['width'] . '" height="' . (int) $p['height'] . '"' : '';
        $to = static fn (int $i): string => self::e(self::photoUrl($url, (int) $photos[$i]['id']));
        if ($photo === null) {
            $out = '<div class="block-album-grid">';
            foreach ($photos as $i => $p) {
                $out .= '<a href="' . $to($i) . '" aria-label="' . self::e($label($i)) . '">'
                    . ($p['thumb'] !== '' ? '<img src="' . self::e((string) $p['thumb']) . '" alt="" loading="lazy"' . $size($p) . '>' : self::play())
                    . ($p['type'] === 'video' && $p['thumb'] !== '' ? '<span class="site-play-mark" aria-hidden="true">▶</span>' : '') . '</a>';
            }
            return $out . '</div>' . ($listUrl !== null ? '<p><a href="' . self::e($listUrl) . '">' . self::e(I18n::t('Alle Alben')) . '</a></p>' : '');
        }
        $i = array_search($photo, array_map(static fn (array $p): int => (int) $p['id'], $photos), true);
        if ($i === false) {
            return null;
        }
        $p = $photos[$i];
        $media = $p['type'] === 'video'
            ? '<video controls preload="metadata"' . ($p['large'] !== '' ? ' poster="' . self::e((string) $p['large']) . '"' : '') . $size($p) . '><source src="' . self::e((string) $p['video']) . '" type="' . self::e((string) $p['mime']) . '"></video>'
            : '<img src="' . self::e((string) $p['large']) . '" alt="' . self::e($label($i)) . '"' . $size($p) . '>';
        $nav = $i > 0 ? '<a class="site-btn site-btn-secondary" rel="prev" href="' . $to($i - 1) . '">' . self::e(I18n::t('Zurück')) . '</a>' : '';
        $nav .= $i < $count - 1 ? '<a class="site-btn site-btn-secondary" rel="next" href="' . $to($i + 1) . '">' . self::e(I18n::t('Weiter')) . '</a>' : '';
        return '<figure class="site-photo">' . $media . '<figcaption class="muted">' . self::e($label($i)) . '</figcaption></figure>'
            . ($nav !== '' ? '<nav class="site-pages" aria-label="' . self::e(I18n::t('Weitere Bilder')) . '">' . $nav . '</nav>' : '')
            . '<p><a href="' . self::e($url) . '">' . self::e(I18n::t('Alle Bilder des Albums')) . '</a></p>';
    }

    /**
     * One post or event as HTML, without its title.
     *
     * @param Entry $entry
     * @param string $listUrl address of the list
     * @param string $url address of this page
     */
    public function entryHtml(array $entry, BlockHtml $html, string $listUrl, string $url): string
    {
        $d = $entry['data'];
        $back = static fn (string $label): string => '<p><a href="' . self::e($listUrl) . '">' . self::e($label) . '</a></p>';
        if ($entry['kind'] === 'news') {
            $cover = is_string($d['cover'] ?? null) ? '<div class="block"><div class="block-image"><img src="' . self::e($d['cover']) . '" alt=""></div></div>' : '';
            return $this->date((string) $d['date']) . $cover . $html->blocks(array_values((array) ($d['blocks'] ?? []))) . $back(I18n::t('Alle Beiträge'));
        }
        $place = (string) $d['location'];
        $out = '<p class="site-event-when"><strong>' . self::e(BlockHtml::eventWhen($d)) . '</strong>'
            . ($place !== '' ? '<br>' . self::e($place) . ' · <a href="' . self::e(BlockHtml::mapUrl($place)) . '" target="_blank" rel="noopener noreferrer">' . self::e(I18n::t('Karte')) . '</a>' : '') . '</p>';
        $over = (string) ($d['end_date'] ?? $d['start_date']) < $this->app->time()->today()->format('Y-m-d');
        if ($over) {
            $out .= '<p class="muted">' . self::e(I18n::t('Dieser Termin ist vorbei.')) . '</p>';
        }
        if ((string) $d['description'] !== '') {
            $out .= '<p class="site-event-text">' . self::e((string) $d['description']) . '</p>';
        }
        $files = '';
        foreach ([...array_map(static fn (array $x): array => [$x['title'], $x['url']], (array) $d['documents']), ...array_map(static fn (array $x): array => [$x['name'], $x['url']], (array) $d['files'])] as [$name, $href]) {
            $files .= '<li><a href="' . self::e((string) $href) . '">' . self::e((string) $name) . '</a></li>';
        }
        if ($files !== '') {
            $out .= '<h2>' . self::e(I18n::t('Anhänge')) . '</h2><ul>' . $files . '</ul>';
        }
        $buttons = $over ? '' : '<a class="site-btn" href="' . self::e(self::with($url, 'ics=1')) . '">' . self::e(I18n::t('In den Kalender eintragen')) . '</a>';
        if ((string) $d['url'] !== '') {
            $buttons .= '<a class="site-btn site-btn-secondary" href="' . self::e((string) $d['url']) . '" target="_blank" rel="noopener noreferrer">' . self::e(I18n::t('Mehr Infos')) . '</a>';
        }
        return $out . ($buttons !== '' ? '<p class="site-buttons">' . $buttons . '</p>' : '') . $back(I18n::t('Alle Termine'));
    }

    /**
     * An event as iCalendar file, for the calendar of the visitor.
     *
     * @param Entry $entry
     * @param string $url address of its page
     */
    public function ics(array $entry, string $url): string
    {
        $d = $entry['data'];
        $name = $this->app->config->name();
        $host = (string) (parse_url($this->app->env->appUrl(), PHP_URL_HOST) ?: 'kompanie-app');
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//' . Ics::text($name) . '//Kompanie-App//' . strtoupper(I18n::locale()),
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            // Like in the calendar subscription of the App: imported twice, it stays one event.
            'UID:' . (int) $d['id'] . '@' . $host,
            'DTSTAMP:' . gmdate('Ymd\THis\Z', $this->app->time()->timestamp()),
            ...Ics::times($d, $this->app->time()->timezone()),
            'SUMMARY:' . Ics::text((string) $d['title']),
        ];
        if ((string) $d['location'] !== '') {
            $lines[] = 'LOCATION:' . Ics::text((string) $d['location']);
        }
        if ((string) $d['description'] !== '') {
            $lines[] = 'DESCRIPTION:' . Ics::text((string) $d['description']);
        }
        array_push($lines, 'URL:' . $url, 'END:VEVENT', 'END:VCALENDAR');
        return implode("\r\n", array_map(Ics::fold(...), $lines)) . "\r\n";
    }

    private function date(string $iso): string
    {
        $date = $this->app->time()->local($iso);
        return $date === null ? '' : '<p class="site-date"><time datetime="' . $date->format('Y-m-d') . '">' . self::e(BlockHtml::day($date)) . '</time></p>';
    }

    private static function e(string $s): string
    {
        return WebsiteRenderer::e($s);
    }
}
