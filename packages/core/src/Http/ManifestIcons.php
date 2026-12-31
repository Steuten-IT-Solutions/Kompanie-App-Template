<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http;

/**
 * Icons im Web-App-Manifest. Jede Adresse trägt ?v=<Prüfsumme des Inhalts>: Chrome übernimmt bei einer installierten App
 * neue Icons (Startbildschirm, Icon auf dem Handy) nur, wenn sich der Eintrag icons im Manifest ändert, nicht schon, wenn
 * unter derselben Adresse ein anderes Bild liegt (seit Chrome 144). Unveränderte Icons behalten ihre Adresse, damit
 * nicht jedes Update eine Änderung meldet.
 */
final class ManifestIcons
{
    /** Ordner der Icons in der gebauten App, darin der mit den gekennzeichneten für ein Testsystem (packages/branding/brand.mjs) */
    public const DIR = 'icons/';
    public const TEST_DIR = 'test/';

    private const ICONS = [
        ['icon-192.png', '192x192', null],
        ['icon-512.png', '512x512', null],
        ['icon-maskable-512.png', '512x512', 'maskable'],
    ];

    /**
     * Symbole aus dem eigenen Logo der Installation (Domain\BrandingService); die Fassung steht schon in der Adresse.
     *
     * @param \Closure(string): string $url Name des Bildes ohne Endung => Adresse
     * @return list<array<string, string>>
     */
    public static function own(\Closure $url, bool $test = false): array
    {
        $out = [];
        foreach (self::ICONS as [$file, $sizes, $purpose]) {
            $out[] = ['src' => $url(($test ? 'test-' : '') . basename($file, '.png')), 'sizes' => $sizes, 'type' => 'image/png']
                + ($purpose !== null ? ['purpose' => $purpose] : []);
        }
        return $out;
    }

    /** @return list<array<string, string>> */
    public static function entries(string $baseUrl, string $dir, bool $test = false): array
    {
        if ($test) {
            $baseUrl .= self::TEST_DIR;
            $dir .= '/' . rtrim(self::TEST_DIR, '/');
        }
        $out = [];
        foreach (self::ICONS as [$file, $sizes, $purpose]) {
            $hash = @hash_file('sha256', $dir . '/' . $file);
            $icon = ['src' => $baseUrl . $file . ($hash !== false ? '?v=' . substr($hash, 0, 12) : ''), 'sizes' => $sizes, 'type' => 'image/png'];
            if ($purpose !== null) {
                $icon['purpose'] = $purpose;
            }
            $out[] = $icon;
        }
        return $out;
    }
}
