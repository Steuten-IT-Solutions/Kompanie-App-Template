<?php

declare(strict_types=1);

namespace KompanieApp\WordPress;

use KompanieApp\Core\Port\PlatformVersions;

/**
 * WordPress-Version, aktives Theme und alle installierten Plugins mit Versionen für Admins (Domain\SoftwareVersions).
 * Jeder Teil für sich: Was sich nicht ermitteln lässt, ist null, die übrigen Angaben bleiben.
 */
final class WpPlatformVersions implements PlatformVersions
{
    public function wordpress(): array
    {
        return [
            'version' => self::attempt(static function (): ?string {
                $version = (string) get_bloginfo('version');
                return $version !== '' ? $version : null;
            }),
            'theme' => self::attempt(static fn (): ?array => self::theme()),
            'plugins' => self::attempt(static fn (): array => self::plugins()),
            'mustUsePlugins' => self::attempt(static function (): array {
                self::loadPluginFunctions();
                return self::list(get_mu_plugins(), static fn (): bool => true);
            }),
            // Ersatzdateien in wp-content (z. B. object-cache.php, db.php): laufen wie Plugins, stehen aber in keiner Liste
            'dropins' => self::attempt(static function (): array {
                self::loadPluginFunctions();
                return self::list(get_dropins(), static fn (): bool => true);
            }),
        ];
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T|null
     */
    private static function attempt(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function loadPluginFunctions(): void
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
    }

    /** @return array{slug: string, name: ?string, version: ?string, parent: ?array{slug: string, name: ?string, version: ?string}}|null */
    private static function theme(): ?array
    {
        $theme = wp_get_theme();
        if (!$theme->exists()) {
            return null;
        }
        $parent = $theme->parent();
        return self::themeInfo($theme) + ['parent' => $parent instanceof \WP_Theme ? self::themeInfo($parent) : null];
    }

    /** @return array{slug: string, name: ?string, version: ?string} */
    private static function themeInfo(\WP_Theme $theme): array
    {
        return ['slug' => $theme->get_stylesheet(), 'name' => self::text($theme->get('Name')), 'version' => self::text($theme->get('Version'))];
    }

    /** @return list<array{slug: string, file: string, name: ?string, version: ?string, active: bool}> */
    private static function plugins(): array
    {
        self::loadPluginFunctions();
        // Aktiv laut Datenbank, nicht laut get_option: Bei Aufrufen der App lässt „App schneller laden“ (FastLoad) andere
        // Plugins aus, indem es die Option active_plugins filtert. Aktiv sind sie trotzdem.
        $active = self::storedList(self::rawOption('active_plugins'));
        if (is_multisite()) {
            $active = array_merge($active, array_keys(self::storedMap(self::rawNetworkOption('active_sitewide_plugins'))));
        }
        return self::list(get_plugins(), static fn (string $file): bool => in_array($file, $active, true));
    }

    /**
     * @param array<string, array<string, mixed>> $plugins Datei => Kopfzeilen, wie get_plugins() sie liefert
     * @param callable(string): bool $active
     * @return list<array{slug: string, file: string, name: ?string, version: ?string, active: bool}>
     */
    private static function list(array $plugins, callable $active): array
    {
        $out = [];
        foreach ($plugins as $file => $data) {
            $file = (string) $file;
            $dir = dirname($file);
            $out[] = [
                // Slug wie auf wordpress.org: Ordner des Plugins, bei einer einzelnen Datei ihr Name ohne .php
                'slug' => $dir !== '.' ? $dir : basename($file, '.php'),
                'file' => $file,
                'name' => self::text($data['Name'] ?? null),
                'version' => self::text($data['Version'] ?? null),
                'active' => $active($file),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['file'], $b['file']));
        return $out;
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private static function rawOption(string $name): mixed
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name));
    }

    private static function rawNetworkOption(string $name): mixed
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d LIMIT 1", $name, get_current_network_id()));
    }

    /** @return list<string> */
    private static function storedList(mixed $raw): array
    {
        $value = is_string($raw) ? maybe_unserialize($raw) : null;
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /** @return array<string, mixed> */
    private static function storedMap(mixed $raw): array
    {
        $value = is_string($raw) ? maybe_unserialize($raw) : null;
        return is_array($value) ? $value : [];
    }
}
