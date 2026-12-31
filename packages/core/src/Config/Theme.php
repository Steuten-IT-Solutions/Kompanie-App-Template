<?php

declare(strict_types=1);

namespace KompanieApp\Core\Config;

use KompanieApp\Core\I18n\I18n;

/**
 * Farbschema hell und dunkel aus Haupt- und Akzentfarbe, für Farben, die der Admin in der App wählt (Einstellungen →
 * Aussehen). Dieselbe Rechnung wie beim Bauen in packages/branding/theme.mjs und color.mjs: Wer dort etwas ändert, ändert
 * es auch hier. Beide prüfen sich an packages/branding/test/theme-fixtures.json (ThemeTest, branding.test.mjs).
 *
 * @phpstan-type Rgb array{0: float, 1: float, 2: float}
 */
final class Theme
{
    /** Mitgelieferte Schriften für Überschriften (wie FONT_STACK in packages/branding/brand.mjs) */
    public const FONTS = [
        'System' => "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif",
        'Oswald' => "'Oswald', 'Arial Narrow', 'Roboto Condensed', sans-serif",
        'Roboto Slab' => "'Roboto Slab', Georgia, serif",
        'Source Sans 3' => "'Source Sans 3', 'Segoe UI', Roboto, Arial, sans-serif",
    ];

    private const TEXT_MIN = 4.5;

    /**
     * dark: eigene Farben für die dunkle Darstellung, immer alle fünf; ohne sie berechnet.
     *
     * @param array{primary: string, accent?: ?string, background?: ?string, dark?: array{primary: string, accent: string, background: string, card: string, text: string}|null} $colors jeweils #rrggbb
     * @return array{light: array<string, string>, dark: array<string, string>, errors: list<string>}
     */
    public static function derive(array $colors): array
    {
        $errors = [];
        $primary = strtolower($colors['primary']);
        [$ph, $ps] = self::hsl($primary);
        $accent = strtolower($colors['accent'] ?? self::fromHsl($ph + 40, max(0.55, $ps * 0.9), 0.55));
        $bg = strtolower($colors['background'] ?? self::mix('#f8f8f6', $primary, 0.04));
        $card = '#ffffff';
        $ink = self::mix('#16181d', $primary, 0.12);

        $onCard = self::ensureContrast($primary, $card, self::TEXT_MIN);
        $primaryText = $onCard === null ? null : self::ensureContrast($onCard, $bg, self::TEXT_MIN);
        if ($primaryText === null) {
            $errors[] = I18n::t('Die Hauptfarbe lässt sich nicht so abdunkeln, dass Text darin lesbar ist.');
        }
        if (self::contrast($ink, $bg) < self::TEXT_MIN) {
            $errors[] = I18n::t('Die Hintergrundfarbe ist zu dunkel: Text darauf wäre nicht lesbar. Bitte einen hellen Hintergrund wählen.');
        }

        $base = self::surfaces($primary, $accent);
        $warn = '#9c4a14';
        $ink2 = self::mix($ink, $bg, 0.22);
        $hintBg = self::mix($card, $accent, 0.16);

        $light = [
            ...$base,
            'primary-text' => $primaryText ?? $primary,
            'accent-dark' => self::ensureContrast(self::ensureContrast(self::shiftLightness($accent, -0.2), $card, self::TEXT_MIN) ?? $ink, $bg, self::TEXT_MIN) ?? $ink,
            'bg' => $bg,
            'card' => $card,
            'ink' => $ink,
            'ink-2' => $ink2,
            'muted' => self::ensureContrast(self::ensureContrast(self::mix($ink, $bg, 0.45), $card, self::TEXT_MIN) ?? $ink, $bg, self::TEXT_MIN) ?? $ink,
            'line' => self::mix($bg, $primary, 0.1),
            'line-strong' => self::mix($bg, $primary, 0.22),
            'good' => '#1f6b3a',
            'danger' => '#a3301a',
            'warn' => $warn,
            'warn-surface' => $warn,
            'on-warn' => '#ffffff',
            'danger-surface' => '#b3261e',
            'on-danger' => '#ffffff',
            'hint-strong' => self::ensureContrast($base['primary-ink'], $hintBg, self::TEXT_MIN) ?? $ink,
            'hint-text' => self::ensureContrast($ink2, $hintBg, self::TEXT_MIN) ?? $ink,
        ];
        $light['accent-text'] = $light['primary-text'];

        $darkBg = self::fromHsl($ph, min($ps, 0.45), 0.09);
        $darkCard = self::fromHsl($ph, min($ps, 0.4), 0.14);
        $darkInk = '#e9e7e2';
        $accentTextDark = self::ensureContrast(self::shiftLightness($accent, 0.1), $darkCard, self::TEXT_MIN) ?? '#ffffff';
        $dark = [
            'primary-text' => self::ensureContrast(self::shiftLightness($primary, 0.25), $darkCard, self::TEXT_MIN) ?? '#ffffff',
            'accent-text' => $accentTextDark,
            'bg' => $darkBg,
            'card' => $darkCard,
            'ink' => $darkInk,
            'ink-2' => self::mix($darkInk, $darkBg, 0.2),
            'muted' => self::ensureContrast(self::ensureContrast(self::mix($darkInk, $darkBg, 0.4), $darkCard, self::TEXT_MIN) ?? $darkInk, $darkBg, self::TEXT_MIN) ?? $darkInk,
            'line' => self::fromHsl($ph, min($ps, 0.35), 0.22),
            'line-strong' => self::fromHsl($ph, min($ps, 0.35), 0.3),
            'good' => '#6fd08f',
            'danger' => '#f08a73',
            'warn' => '#f0a868',
            'accent-dark' => $accentTextDark,
            'hint-strong' => $accentTextDark,
            'hint-text' => self::mix($darkInk, $darkBg, 0.2),
        ];

        if (isset($colors['dark'])) {
            $own = array_map(strtolower(...), $colors['dark']);
            $dark = self::manualDark($own);
            if (min(self::contrast('#ffffff', $own['background']), self::contrast('#ffffff', $own['card'])) < self::TEXT_MIN) {
                $errors[] = I18n::t('Hintergrund und Karten der dunklen Darstellung sind zu hell. Bitte dunklere Farben wählen.');
            } elseif (min(self::contrast($own['text'], $own['background']), self::contrast($own['text'], $own['card'])) < self::TEXT_MIN) {
                $errors[] = I18n::t('Die Schrift der dunklen Darstellung ist zu dunkel. Bitte eine hellere Farbe wählen.');
            }
        }

        foreach ([[I18n::t('Schrift auf Hauptfarbe'), $base['on-primary'], $primary], [I18n::t('Schrift auf Akzentfarbe'), $base['on-accent'], $accent]] as [$what, $a, $b]) {
            if (self::contrast($a, $b) < 3) {
                $errors[] = I18n::t('{what}: Der Kontrast ist zu gering.', ['what' => $what]);
            }
        }
        return ['light' => $light, 'dark' => $dark, 'errors' => $errors];
    }

    /**
     * Flächen in der Haupt- und Akzentfarbe (Kopfzeile, Knöpfe, Kennzahlen, Leiste) samt Schrift darauf.
     *
     * @return array<string, string>
     */
    private static function surfaces(string $primary, string $accent): array
    {
        $onPrimary = self::readableOn($primary);
        $primaryDeep = self::ensureBackground(self::shiftLightness($primary, -0.1), $onPrimary, min(self::TEXT_MIN, self::contrast($onPrimary, $primary)));
        $primaryInk = self::mix(self::shiftLightness($primary, -0.22), '#000000', 0.1);
        $barTop = self::ensureBackground($primaryDeep, $onPrimary, self::TEXT_MIN);
        $barBottom = self::ensureBackground($primaryInk, $onPrimary, self::TEXT_MIN);
        $accentLight = self::shiftLightness($accent, 0.15);
        return [
            'primary' => $primary,
            'primary-deep' => $primaryDeep,
            'primary-ink' => $primaryInk,
            'on-primary' => $onPrimary,
            'on-primary-soft' => self::softOn($onPrimary, [$primary, $primaryDeep], self::TEXT_MIN, 0.18),
            'accent-on-primary' => self::ensureContrast($accentLight, $primary, self::TEXT_MIN) ?? $onPrimary,
            'bar-top' => $barTop,
            'bar-bottom' => $barBottom,
            'on-bar-muted' => self::softOn($onPrimary, [$barTop, $barBottom], self::TEXT_MIN),
            'accent' => $accent,
            'accent-light' => $accentLight,
            'on-accent' => self::readableOn($accent),
        ];
    }

    /**
     * Dunkle Darstellung aus selbst gewählten Farben: Linien, gedämpfte Schrift und Warnfarben folgen daraus und bleiben auf
     * Karten und Hintergrund lesbar.
     *
     * @param array{primary: string, accent: string, background: string, card: string, text: string} $own
     * @return array<string, string>
     */
    private static function manualDark(array $own): array
    {
        ['primary' => $primary, 'accent' => $accent, 'background' => $bg, 'card' => $card, 'text' => $ink] = $own;
        $onBoth = static fn (string $color): string => self::ensureContrast(self::ensureContrast($color, $card, self::TEXT_MIN) ?? $ink, $bg, self::TEXT_MIN) ?? $ink;
        $accentText = $onBoth(self::shiftLightness($accent, 0.1));
        $hintBg = self::mix($card, $accent, 0.16);
        return [
            ...self::surfaces($primary, $accent),
            'primary-text' => $onBoth(self::shiftLightness($primary, 0.25)),
            'accent-text' => $accentText,
            'bg' => $bg,
            'card' => $card,
            'ink' => $ink,
            'ink-2' => $onBoth(self::mix($ink, $bg, 0.2)),
            'muted' => $onBoth(self::mix($ink, $bg, 0.4)),
            'line' => self::mix($card, $ink, 0.1),
            'line-strong' => self::mix($card, $ink, 0.2),
            'good' => $onBoth('#6fd08f'),
            'danger' => $onBoth('#f08a73'),
            'warn' => $onBoth('#f0a868'),
            'accent-dark' => $accentText,
            'hint-strong' => self::ensureContrast($accentText, $hintBg, self::TEXT_MIN) ?? $ink,
            'hint-text' => self::ensureContrast(self::mix($ink, $bg, 0.2), $hintBg, self::TEXT_MIN) ?? $ink,
        ];
    }

    /**
     * Regeln für die App-Seite, die generated/theme.css überschreiben: html:root ist stärker als :root, die Reihenfolge
     * der Stylesheets zählt also nicht. Dunkel wie dort: nach dem Gerät oder nach der Wahl der Person (data-theme).
     *
     * @param array{light: array<string, string>, dark: array<string, string>, ...} $theme
     */
    public static function css(array $theme): string
    {
        $vars = static function (array $list): string {
            $out = '';
            foreach ($list as $name => $value) {
                $out .= '--' . $name . ':' . $value . ';';
            }
            return $out;
        };
        $dark = $vars($theme['dark']);
        return 'html:root{' . $vars($theme['light']) . 'color-scheme:light}'
            . "@media (prefers-color-scheme:dark){html:root:where(:not([data-theme='light'])){" . $dark . 'color-scheme:dark}}'
            . "html:root:where([data-theme='dark']){" . $dark . 'color-scheme:dark}';
    }

    public static function isColor(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/D', $value) === 1;
    }

    /** @return Rgb */
    private static function rgb(string $hex): array
    {
        $n = (int) hexdec(substr($hex, 1));
        return [(float) (($n >> 16) & 255), (float) (($n >> 8) & 255), (float) ($n & 255)];
    }

    /** @param array<int, float> $rgb */
    private static function hex(array $rgb): string
    {
        $out = '#';
        foreach ($rgb as $v) {
            // floor(x + 0.5) rundet wie Math.round in JavaScript
            $out .= str_pad(dechex((int) floor(min(255.0, max(0.0, $v)) + 0.5)), 2, '0', STR_PAD_LEFT);
        }
        return $out;
    }

    /** @return array{0: float, 1: float, 2: float} Farbton 0–360, Sättigung und Helligkeit 0–1 */
    private static function hsl(string $hex): array
    {
        [$r, $g, $b] = array_map(static fn (float $v): float => $v / 255, self::rgb($hex));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return [0.0, 0.0, $l];
        }
        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        if ($max === $r) {
            $h = ($g - $b) / $d + ($g < $b ? 6 : 0);
        } elseif ($max === $g) {
            $h = ($b - $r) / $d + 2;
        } else {
            $h = ($r - $g) / $d + 4;
        }
        return [$h * 60, $s, $l];
    }

    private static function fromHsl(float $h, float $s, float $l): string
    {
        $s = min(1.0, max(0.0, $s));
        $l = min(1.0, max(0.0, $l));
        $h = fmod(fmod($h, 360) + 360, 360) / 360;
        if ($s === 0.0) {
            return self::hex([$l * 255, $l * 255, $l * 255]);
        }
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $f = static function (float $t) use ($p, $q): float {
            $t += $t < 0 ? 1 : 0;
            $t -= $t > 1 ? 1 : 0;
            return match (true) {
                $t < 1 / 6 => $p + ($q - $p) * 6 * $t,
                $t < 1 / 2 => $q,
                $t < 2 / 3 => $p + ($q - $p) * (2 / 3 - $t) * 6,
                default => $p,
            };
        };
        return self::hex([$f($h + 1 / 3) * 255, $f($h) * 255, $f($h - 1 / 3) * 255]);
    }

    private static function shiftLightness(string $hex, float $delta): string
    {
        [$h, $s, $l] = self::hsl($hex);
        return self::fromHsl($h, $s, $l + $delta);
    }

    /** Mischt $a und $b; $weight = Anteil von $b (0–1). */
    private static function mix(string $a, string $b, float $weight): string
    {
        $x = self::rgb($a);
        $y = self::rgb($b);
        return self::hex([$x[0] + ($y[0] - $x[0]) * $weight, $x[1] + ($y[1] - $x[1]) * $weight, $x[2] + ($y[2] - $x[2]) * $weight]);
    }

    /** Relative Leuchtdichte nach WCAG 2 */
    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(static function (float $v): float {
            $c = $v / 255;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private static function contrast(string $a, string $b): float
    {
        $x = self::luminance($a);
        $y = self::luminance($b);
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private static function readableOn(string $bg): string
    {
        return self::contrast($bg, '#ffffff') >= self::contrast($bg, '#111418') ? '#ffffff' : '#111418';
    }

    /** Helligkeit von $fg verschieben, bis der Kontrast zu $bg reicht; null, wenn es nicht geht. */
    private static function ensureContrast(string $fg, string $bg, float $min): ?string
    {
        if (self::contrast($fg, $bg) >= $min) {
            return $fg;
        }
        [$h, $s, $l] = self::hsl($fg);
        $darker = self::luminance($bg) > 0.5;
        for ($step = 1; $step <= 100; $step++) {
            $candidate = self::fromHsl($h, $s, $darker ? $l - $step * 0.01 : $l + $step * 0.01);
            if (self::contrast($candidate, $bg) >= $min) {
                return $candidate;
            }
        }
        return null;
    }

    /** Helligkeit des Hintergrunds weg von der Schriftfarbe verschieben, bis der Kontrast reicht. */
    private static function ensureBackground(string $bg, string $fg, float $min): string
    {
        if (self::contrast($fg, $bg) >= $min) {
            return $bg;
        }
        [$h, $s, $l] = self::hsl($bg);
        $lighter = self::luminance($fg) < 0.5;
        for ($step = 1; $step <= 100; $step++) {
            $candidate = self::fromHsl($h, $s, $lighter ? $l + $step * 0.01 : $l - $step * 0.01);
            if (self::contrast($fg, $candidate) >= $min) {
                return $candidate;
            }
        }
        return $lighter ? '#ffffff' : '#000000';
    }

    /**
     * Abgeschwächte Schriftfarbe, die auf allen Hintergründen noch genug Kontrast hat.
     *
     * @param non-empty-list<string> $backgrounds
     */
    private static function softOn(string $fg, array $backgrounds, float $min, float $maxWeight = 0.4): string
    {
        $worst = $backgrounds[0];
        foreach ($backgrounds as $b) {
            $worst = self::contrast($fg, $worst) <= self::contrast($fg, $b) ? $worst : $b;
        }
        for ($w = $maxWeight; $w > 0; $w -= 0.02) {
            $c = self::mix($fg, $worst, $w);
            if (min(array_map(static fn (string $b): float => self::contrast($c, $b), $backgrounds)) >= $min) {
                return $c;
            }
        }
        return $fg;
    }
}
