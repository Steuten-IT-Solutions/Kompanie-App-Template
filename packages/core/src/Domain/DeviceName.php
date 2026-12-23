<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

/**
 * Browser und Betriebssystem aus dem User-Agent, grob zum Wiedererkennen eines Geräts („Chrome“, „Android“). Der User-Agent
 * selbst wird nicht gespeichert. iPads geben sich meist als Mac aus; das lässt sich hier nicht unterscheiden.
 */
final class DeviceName
{
    /** Reihenfolge zählt: Edge, Opera und Samsung nennen auch Chrome, Chrome nennt auch Safari. */
    private const BROWSERS = [
        'Edge' => '~\bEdg(?:e|A|iOS)?/~',
        'Opera' => '~\b(?:OPR|OPT)/~',
        'Samsung Internet' => '~\bSamsungBrowser/~',
        'Firefox' => '~\b(?:Firefox|FxiOS)/~',
        'Chrome' => '~\b(?:Chrome|CriOS)/~',
        'Safari' => '~\bSafari/|AppleWebKit/.*Mobile/~',
    ];
    private const SYSTEMS = [
        'iPhone' => '~\biPhone\b~',
        'iPad' => '~\biPad\b~',
        'Android' => '~\bAndroid\b~',
        'Windows' => '~\bWindows\b~',
        'ChromeOS' => '~\bCrOS\b~',
        'Mac' => '~\bMac OS X\b|\bMacintosh\b~',
        'Linux' => '~\bLinux\b~',
    ];

    /** @return array{browser: string, system: string} leer, wenn unbekannt */
    public static function parse(string $userAgent): array
    {
        return ['browser' => self::match(self::BROWSERS, $userAgent), 'system' => self::match(self::SYSTEMS, $userAgent)];
    }

    /** @param array<string, string> $patterns */
    private static function match(array $patterns, string $userAgent): string
    {
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $name;
            }
        }
        return '';
    }
}
