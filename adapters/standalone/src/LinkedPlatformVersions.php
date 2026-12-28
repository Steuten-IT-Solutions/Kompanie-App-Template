<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Port\Cache;
use KompanieApp\Core\Port\PlatformVersions;

/** WordPress der verbundenen Webseite mit Theme und Plugins, vom Plugin „Kompanie-Verbindung“ gemeldet. */
final class LinkedPlatformVersions implements PlatformVersions
{
    private const CACHE = 'wordpress_versions';
    private const PARTS = ['version', 'theme', 'plugins', 'mustUsePlugins', 'dropins'];

    public function __construct(private readonly WordPressLink $link, private readonly Cache $cache)
    {
    }

    public function wordpress(): ?array
    {
        $site = $this->link->current()['site'] ?? null;
        if ($site === null) {
            return null;
        }
        $known = $this->cache->get(self::CACHE);
        if (!is_array($known) || ($known['site'] ?? null) !== $site) {
            try {
                $answer = $this->link->call('versions', []);
            } catch (\DomainException) {
                $answer = []; // Nicht erreichbar: Die Seite „Zustand“ soll nicht bei jedem Öffnen darauf warten.
            }
            $known = ['site' => $site];
            foreach (self::PARTS as $part) {
                $known[$part] = $answer[$part] ?? null;
            }
            $this->cache->set(self::CACHE, $known, 300);
        }
        return [
            'version' => is_string($known['version']) ? $known['version'] : null,
            'theme' => is_array($known['theme']) ? $known['theme'] : null,
            'plugins' => is_array($known['plugins']) ? $known['plugins'] : null,
            'mustUsePlugins' => is_array($known['mustUsePlugins']) ? $known['mustUsePlugins'] : null,
            'dropins' => is_array($known['dropins']) ? $known['dropins'] : null,
        ];
    }
}
