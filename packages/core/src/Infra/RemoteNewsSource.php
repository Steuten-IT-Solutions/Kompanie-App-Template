<?php

declare(strict_types=1);

namespace KompanieApp\Core\Infra;

use KompanieApp\Core\Domain\Text;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\Cache;
use KompanieApp\Core\Port\HttpClient;
use KompanieApp\Core\Port\NewsSource;
use KompanieApp\Core\Port\Settings;
use KompanieApp\Core\Port\SiteNews;

/**
 * Neuigkeiten von einer vorhandenen Webseite der Kompanie:
 * - 'wordpress': Beiträge einer WordPress-Seite über die REST-API (?rest_route=/wp/v2/posts,
 *   funktioniert mit und ohne schöne Permalinks),
 * - 'rss': ein Feed im Format RSS 2.0, RSS 1.0 (RDF) oder Atom.
 * Eingestellt über news_source und news_url. Antworten werden 10 Minuten zwischengespeichert,
 * Fehler 1 Minute (damit eine ausgefallene Seite nicht jeden Aufruf aufhält).
 * Öffentliche Fehlermeldungen sind allgemein gehalten; Einzelheiten nur im Test für Admins.
 * Den HTML-Inhalt bereinigt die App vor dem Anzeigen (DOMPurify).
 */
final class RemoteNewsSource implements NewsSource
{
    public const SOURCES = ['none', 'wordpress', 'rss'];
    /** Beiträge der verbundenen Webseite (Port\SiteNews), nur solange es die Verbindung gibt */
    public const SITE = 'site';
    private const CACHE_SECONDS = 600;
    private const MAX_FEED_ITEMS = 100;
    private const ERROR_SECONDS = 60;

    private bool $bypassCache = false;

    public function __construct(
        private readonly Settings $settings,
        private readonly HttpClient $http,
        private readonly Cache $cache,
        private readonly ?SiteNews $site = null,
    ) {
    }

    public function type(): string
    {
        $t = (string) $this->settings->get('news_source', 'none');
        if ($t === self::SITE && $this->linkedSite() !== null) {
            return self::SITE;
        }
        return in_array($t, self::SOURCES, true) && $this->url() !== '' ? $t : 'none';
    }

    /** Die verbundene Webseite, ob gerade als Quelle gewählt oder nicht. */
    public function linkedSite(): ?SiteNews
    {
        return $this->site?->available() === true ? $this->site : null;
    }

    /** Die verbundene Webseite, wenn sie die Quelle ist. */
    public function site(): ?SiteNews
    {
        return $this->type() === self::SITE ? $this->site : null;
    }

    public function url(): string
    {
        return trim((string) $this->settings->get('news_url', ''));
    }

    public function available(): bool
    {
        return $this->type() !== 'none';
    }

    public function page(int $page, int $perPage): array
    {
        if (($site = $this->site()) !== null) {
            return $site->page($page, $perPage);
        }
        if ($this->type() === 'wordpress') {
            $res = $this->fetch($this->wpUrl('posts', ['per_page' => $perPage, 'page' => max(1, $page), '_embed' => 'wp:featuredmedia']));
            if ($res['status'] === 400) {
                return ['items' => [], 'totalPages' => (int) ($res['headers']['x-wp-totalpages'] ?? 0)]; // Seite hinter dem Ende
            }
            $posts = $this->json($res);
            return [
                'items' => array_map([$this, 'wpItem'], array_values(array_filter($posts, 'is_array'))),
                'totalPages' => (int) ($res['headers']['x-wp-totalpages'] ?? 1),
            ];
        }
        if ($this->type() === 'rss') {
            $all = $this->feed();
            $items = array_map(static function (array $i): array {
                unset($i['content']);
                return $i;
            }, array_slice($all, ($page - 1) * $perPage, $perPage));
            return ['items' => $items, 'totalPages' => (int) ceil(count($all) / max(1, $perPage))];
        }
        return ['items' => [], 'totalPages' => 0];
    }

    public function item(string $id): ?array
    {
        if (($site = $this->site()) !== null) {
            return $site->item($id);
        }
        if ($this->type() === 'wordpress') {
            if (!ctype_digit($id)) {
                return null;
            }
            $res = $this->fetch($this->wpUrl('posts/' . $id, ['_embed' => 'wp:featuredmedia']));
            if ($res['status'] === 404 || $res['status'] === 401 || $res['status'] === 403) {
                return null;
            }
            $post = $this->json($res);
            return $this->wpItem($post) + ['content' => (string) ($post['content']['rendered'] ?? '')];
        }
        if ($this->type() === 'rss') {
            foreach ($this->feed() as $i) {
                if ($i['id'] === $id) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * Prüft die Einstellung ohne Zwischenspeicher, z. B. im Einrichtungsassistenten.
     *
     * @return int Anzahl der Beiträge auf der ersten Seite
     * @throws ApiError mit verständlicher Meldung
     */
    public function test(): int
    {
        $this->bypassCache = true;
        try {
            return count($this->page(1, 10)['items']);
        } finally {
            $this->bypassCache = false;
        }
    }

    /** Fehler: im Test für Admins mit Einzelheiten, sonst allgemein (keine Details zu internen Adressen). */
    private function upstream(string $detail): ApiError
    {
        return ApiError::upstream($this->bypassCache ? $detail : I18n::t('Die Beiträge sind gerade nicht erreichbar. Bitte später erneut versuchen.'));
    }

    /**
     * Adresse der REST-API. Akzeptiert die Startseite (auch mit Unterordner oder Parametern wie
     * ?lang=de) und Adressen, die schon auf /wp-json zeigen.
     *
     * @param array<string, int|string> $query
     */
    private function wpUrl(string $route, array $query): string
    {
        $parts = parse_url($this->url());
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $path = (string) preg_replace('#/wp-json(/.*)?$#', '', $path);
        parse_str((string) ($parts['query'] ?? ''), $params);
        unset($params['rest_route']);
        $params = ['rest_route' => '/wp/v2/' . $route] + $params + $query;
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . $port . $path . '/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function fetch(string $url): array
    {
        $key = $this->cacheKey($url);
        $cached = $this->bypassCache ? null : $this->cache->get($key);
        if (is_array($cached) && isset($cached['error'])) {
            throw $this->upstream((string) $cached['error']);
        }
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $res = $this->http->request('GET', $url, ['Accept' => 'application/json, application/rss+xml, application/atom+xml, application/xml;q=0.9, */*;q=0.5'], null, 10);
        } catch (\RuntimeException $e) {
            $detail = I18n::t('Die Webseite mit den Neuigkeiten ist nicht erreichbar: {error}', ['error' => $e->getMessage()]);
            $this->cache->set($key, ['error' => $detail], self::ERROR_SECONDS);
            throw $this->upstream($detail);
        }
        $res['headers'] = array_change_key_case($res['headers']);
        $ok = $res['status'] === 200 || $res['status'] === 400 || $res['status'] === 404;
        $this->cache->set($key, $res, $ok ? self::CACHE_SECONDS : self::ERROR_SECONDS);
        return $res;
    }

    private function cacheKey(string $url): string
    {
        return 'news_' . md5($url);
    }

    /** @return array<mixed> */
    private function json(array $res): array
    {
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($data)) {
            throw $this->upstream(I18n::t('Die Webseite lieferte keine Beiträge (HTTP {status}). Ist die Adresse richtig und die REST-API erreichbar?', ['status' => $res['status']]));
        }
        return $data;
    }

    /** @return array<string, mixed> */
    private function wpItem(array $p): array
    {
        $media = $p['_embedded']['wp:featuredmedia'][0] ?? null;
        $image = is_array($media) ? ($media['media_details']['sizes']['medium_large']['source_url'] ?? $media['source_url'] ?? null) : null;
        return [
            'id' => (string) (int) ($p['id'] ?? 0),
            'title' => Text::line(Text::fromHtml((string) ($p['title']['rendered'] ?? '')), 300),
            'date' => self::isoDate((string) ($p['date_gmt'] ?? ''), true) ?? self::isoDate((string) ($p['date'] ?? ''), false) ?? '',
            'excerpt' => self::excerpt((string) ($p['excerpt']['rendered'] ?? '')),
            'image' => self::httpUrl($image),
            'link' => self::httpUrl($p['link'] ?? null) ?? '',
        ];
    }

    private const NS_ATOM = 'http://www.w3.org/2005/Atom';
    private const NS_RSS1 = 'http://purl.org/rss/1.0/';
    private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';
    private const NS_DC = 'http://purl.org/dc/elements/1.1/';

    /** @return array<int, array<string, mixed>> */
    private function feed(): array
    {
        $res = $this->fetch($this->url());
        if ($res['status'] !== 200) {
            throw $this->upstream(I18n::t('Der Feed lieferte HTTP {status}.', ['status' => $res['status']]));
        }
        $previous = libxml_use_internal_errors(true);
        // Ohne externe Entitäten und Netzwerkzugriff (XXE). Leerraum vor <?xml kommt bei
        // manchen WordPress-Plugins vor und wäre sonst ein Fehler.
        $xml = simplexml_load_string(ltrim($res['body']), \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw $this->upstream(I18n::t('Unter der Adresse liegt kein gültiger RSS- oder Atom-Feed.'));
        }
        $root = $xml->getName();
        $items = [];
        if ($root === 'rss') { // RSS 2.0 (und 0.9x)
            foreach ($xml->channel->item ?? [] as $it) {
                $content = $it->children(self::NS_CONTENT);
                $dc = $it->children(self::NS_DC);
                $html = (string) ($content->encoded ?? '') ?: (string) $it->description;
                $date = (string) $it->pubDate ?: (string) ($dc->date ?? '');
                $items[] = $this->feedItem((string) $it->link, (string) $it->title, $date, (string) $it->description, $html, self::rssImage($it));
            }
        } elseif ($root === 'RDF') { // RSS 1.0
            foreach ($xml->children(self::NS_RSS1)->item ?? [] as $it) {
                $dc = $it->children(self::NS_DC);
                $content = $it->children(self::NS_CONTENT);
                $html = (string) ($content->encoded ?? '') ?: (string) $it->description;
                $items[] = $this->feedItem((string) $it->link, (string) $it->title, (string) ($dc->date ?? ''), (string) $it->description, $html, null);
            }
        } elseif ($root === 'feed' && in_array(self::NS_ATOM, $xml->getNamespaces(), true)) { // Atom, auch mit Präfix
            foreach ($xml->children(self::NS_ATOM)->entry ?? [] as $e) {
                $a = $e->children(self::NS_ATOM);
                $link = '';
                foreach ($a->link as $l) {
                    $rel = (string) $l->attributes()['rel'];
                    if ($rel === '' || $rel === 'alternate') {
                        $link = (string) $l->attributes()['href'];
                        break;
                    }
                }
                $html = self::atomText($a->content) ?: self::atomText($a->summary);
                $items[] = $this->feedItem($link, (string) $a->title, (string) ($a->published ?: $a->updated), self::atomText($a->summary), $html, null);
            }
        } else {
            throw $this->upstream(I18n::t('Unter der Adresse liegt kein RSS- oder Atom-Feed.'));
        }
        $items = array_values(array_filter($items, static fn (array $i): bool => $i['link'] !== '' || $i['title'] !== ''));
        // Neueste zuerst; Beiträge ohne Datum ans Ende.
        usort($items, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));
        return array_slice($items, 0, self::MAX_FEED_ITEMS);
    }

    /** Text- oder HTML-Inhalt eines Atom-Elements; type="xhtml" steckt in einem div. */
    private static function atomText(?\SimpleXMLElement $el): string
    {
        if ($el === null || $el->getName() === '') {
            return '';
        }
        if ((string) $el->attributes()['type'] === 'xhtml') {
            $html = '';
            foreach ($el->children('http://www.w3.org/1999/xhtml') as $div) {
                foreach ($div->children('http://www.w3.org/1999/xhtml') as $child) {
                    $html .= (string) $child->asXML();
                }
            }
            return $html;
        }
        return (string) $el;
    }

    /** @return array<string, mixed> */
    private function feedItem(string $link, string $title, string $date, string $summary, string $html, ?string $image): array
    {
        $link = self::httpUrl(trim($link)) ?? '';
        return [
            // Feste, URL-sichere ID aus dem Link (passt zum Muster der API).
            'id' => substr(hash('sha256', $link !== '' ? $link : $title . $date), 0, 16),
            'title' => Text::line(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 300),
            'date' => self::isoDate($date, false) ?? '',
            'excerpt' => self::excerpt($summary !== '' ? $summary : $html),
            'image' => $image,
            'link' => $link,
            'content' => $html,
        ];
    }

    private static function rssImage(\SimpleXMLElement $it): ?string
    {
        if (isset($it->enclosure) && str_starts_with((string) $it->enclosure['type'], 'image/')) {
            return self::httpUrl((string) $it->enclosure['url']);
        }
        $media = $it->children('http://search.yahoo.com/mrss/');
        if (isset($media->content)) {
            return self::httpUrl((string) $media->content->attributes()['url']);
        }
        if (isset($media->thumbnail)) {
            return self::httpUrl((string) $media->thumbnail->attributes()['url']);
        }
        return null;
    }

    private static function excerpt(string $html): string
    {
        $text = Text::line(Text::fromHtml($html));
        $text = (string) preg_replace('/\s*\[(…|&hellip;|\.\.\.)\]\s*$/u', ' …', $text);
        return mb_strlen($text) > 280 ? rtrim(mb_substr($text, 0, 277)) . ' …' : $text;
    }

    /** Datum als ISO 8601 in UTC (vergleichbar und sortierbar); null, wenn nicht lesbar. */
    private static function isoDate(string $value, bool $utc): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        try {
            $dt = $utc ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : new \DateTimeImmutable($value);
            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
        } catch (\Exception) {
            return null;
        }
    }

    private static function httpUrl(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^https?://[^\s"<>]+$#i', $url) ? $url : null;
    }
}
