<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Domain\ContentTranslations;
use KompanieApp\Core\Domain\Text;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Infra\RemoteNewsSource;
use KompanieApp\Core\Port\Cache;
use KompanieApp\Core\Port\Settings;
use KompanieApp\Core\Port\SiteNews;
use KompanieApp\Core\I18n\I18n;

/**
 * Beiträge der verbundenen WordPress-Seite (WordPressLink), auch in weiteren Sprachen aus Polylang. Geschrieben werden sie
 * im Editor von WordPress; das Plugin gibt dort allen das Recht dazu, die in der App die News pflegen dürfen.
 *
 * Antworten werden zwischengespeichert, bis das Plugin eine Änderung meldet (changed), höchstens CACHE_SECONDS.
 */
final class LinkedNews implements SiteNews
{
    private const CACHE_SECONDS = 600;
    private const ERROR_SECONDS = 60;
    private const STAND = 'site_news_stand';

    /** @param \Closure(): ?string $locale weitere eingeschaltete Sprache der Anfrage, null = Deutsch */
    public function __construct(
        private readonly WordPressLink $link,
        private readonly Cache $cache,
        private readonly \Closure $locale,
    ) {
    }

    public function available(): bool
    {
        return $this->link->active();
    }

    public function page(int $page, int $perPage): array
    {
        $answer = $this->ask('news_page', ['page' => max(1, $page), 'per_page' => $perPage]);
        return [
            'items' => array_map([$this, 'entry'], array_values(array_filter(is_array($answer['items'] ?? null) ? $answer['items'] : [], 'is_array'))),
            'totalPages' => (int) ($answer['total_pages'] ?? 0),
        ];
    }

    public function item(string $id): ?array
    {
        $item = ctype_digit($id) ? $this->ask('news_item', ['id' => (int) $id])['item'] ?? null : null;
        return is_array($item) ? $this->entry($item) + ['content' => (string) ($item['content'] ?? '')] : null;
    }

    public function newUrl(): string
    {
        return $this->link->editorUrl();
    }

    public function editUrl(string $id): ?string
    {
        return ctype_digit($id) ? $this->link->editorUrl((int) $id) : null;
    }

    /** Auf der Webseite hat sich ein Beitrag geändert: nichts Gemerktes mehr zeigen. */
    public function changed(): void
    {
        $this->cache->set(self::STAND, bin2hex(random_bytes(8)), 2 * self::CACHE_SECONDS);
    }

    /**
     * Quelle nach dem Verbinden: Ohne eigene Wahl gelten wie im früheren Plugin die Beiträge der Webseite, auch wenn die App
     * sie bisher nur von außen gelesen hat (so stellt es das Einlesen einer WordPress-Sicherung ein).
     */
    public static function onPair(Settings $settings, string $site): bool
    {
        $source = (string) $settings->get('news_source', 'none');
        $same = strcasecmp((string) parse_url((string) $settings->get('news_url', ''), PHP_URL_HOST), (string) parse_url($site, PHP_URL_HOST)) === 0;
        if ($source === 'none' || $source === '' || ($source === 'wordpress' && $same)) {
            $settings->set('news_source', RemoteNewsSource::SITE);
            return true;
        }
        return false;
    }

    /** Nach dem Lösen liest die App die Beiträge weiter, dann wie jede fremde Seite. */
    public static function onDisconnect(Settings $settings, string $site): void
    {
        if ($settings->get('news_source') === RemoteNewsSource::SITE) {
            $settings->set('news_url', $site);
            $settings->set('news_source', 'wordpress');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<mixed>
     */
    private function ask(string $action, array $data): array
    {
        $data['locale'] = ($this->locale)();
        $key = 'site_news_' . md5($this->cache->get(self::STAND) . '|' . $action . '|' . json_encode($data));
        $cached = $this->cache->get($key);
        if (!is_array($cached)) {
            try {
                $cached = ['data' => $this->link->call($action, $data)];
                $this->cache->set($key, $cached, self::CACHE_SECONDS);
            } catch (\DomainException) {
                $cached = ['error' => true];
                $this->cache->set($key, $cached, self::ERROR_SECONDS);
            }
        }
        return is_array($cached['data'] ?? null) ? $cached['data'] : throw ApiError::upstream(I18n::t('Die Beiträge sind gerade nicht erreichbar. Bitte später erneut versuchen.'));
    }

    /**
     * @param array<mixed> $item
     * @return array<string, mixed>
     */
    private function entry(array $item): array
    {
        $url = static fn (mixed $u): ?string => is_string($u) && preg_match('#^https?://#i', $u) === 1 ? $u : null;
        return [
            'id' => (string) (int) ($item['id'] ?? 0),
            'title' => Text::line((string) ($item['title'] ?? ''), 300),
            'date' => (string) ($item['date'] ?? ''),
            'excerpt' => Text::line((string) ($item['excerpt'] ?? '')),
            'image' => $url($item['image'] ?? null),
            'link' => $url($item['link'] ?? null) ?? '',
        ] + (($item['untranslated'] ?? false) === true ? ['untranslated' => ContentTranslations::NONE] : []);
    }
}
