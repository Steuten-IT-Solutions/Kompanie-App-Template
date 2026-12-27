<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Was die App über die Webseite wissen muss oder über sie ausliefern lässt: Versionen von WordPress, Theme und Plugins für
 * den „Zustand der App“ und die Anmeldung von KI-Assistenten, die ihre Angaben an der Wurzel der Domain suchen.
 */
final class SiteInfo
{
    /** Angaben für die Anmeldung per OAuth (RFC 8414, RFC 9728); der Pfad der App hängt dahinter. */
    private const WELL_KNOWN = '#^/\.well-known/(oauth-authorization-server|openid-configuration|oauth-protected-resource)(/|$)#';

    public static function init(): void
    {
        add_action('parse_request', [self::class, 'wellKnown'], 0);
    }

    /** Fragt ein KI-Assistent hier nach der App, antwortet sie selbst; andere Adressen unter /.well-known/ bleiben unberührt. */
    public static function wellKnown(): void
    {
        $path = rawurldecode((string) wp_parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH));
        $link = Link::current();
        if (preg_match(self::WELL_KNOWN, $path) !== 1 || $link === null || !str_contains($path, rtrim((string) wp_parse_url($link['app'], PHP_URL_PATH), '/') . '/')) {
            return;
        }
        try {
            $answer = Link::call('well_known', ['path' => $path], 5);
        } catch (\RuntimeException) {
            return;
        }
        if (!is_int($answer['status'] ?? null)) {
            return; // Nicht für die App
        }
        status_header($answer['status']);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Access-Control-Allow-Origin: *');
        echo wp_json_encode($answer['data'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** @return array<string, mixed> */
    public static function versions(): array
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $theme = wp_get_theme();
        $parent = $theme->parent();
        return [
            'version' => self::text(get_bloginfo('version')),
            'theme' => $theme->exists() ? self::theme($theme) + ['parent' => $parent instanceof \WP_Theme ? self::theme($parent) : null] : null,
            'plugins' => self::plugins(get_plugins(), static fn (string $file): bool => is_plugin_active($file)),
            'mustUsePlugins' => self::plugins(get_mu_plugins()),
            // Ersatzdateien in wp-content, z. B. object-cache.php: laufen wie Plugins, stehen aber in keiner Liste
            'dropins' => self::plugins(get_dropins()),
        ];
    }

    /** @return array{slug: string, name: ?string, version: ?string} */
    private static function theme(\WP_Theme $theme): array
    {
        return ['slug' => $theme->get_stylesheet(), 'name' => self::text($theme->get('Name')), 'version' => self::text($theme->get('Version'))];
    }

    /**
     * @param array<string, array<string, mixed>> $list
     * @param (\Closure(string): bool)|null $active
     * @return list<array<string, mixed>>
     */
    private static function plugins(array $list, ?\Closure $active = null): array
    {
        ksort($list);
        $out = [];
        foreach ($list as $file => $head) {
            $out[] = [
                // Name wie auf wordpress.org: der Ordner, bei einer einzelnen Datei ihr Name
                'slug' => dirname($file) !== '.' ? dirname($file) : basename($file, '.php'),
                'file' => $file,
                'name' => self::text($head['Name'] ?? null),
                'version' => self::text($head['Version'] ?? null),
                'active' => $active === null || $active($file),
            ];
        }
        return $out;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
