<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Config\Theme;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\ManifestIcons;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\BrandImageRepository;

/**
 * Einstellungen → Aussehen (ADR 0011): Name, Texte, Farben, Schrift und Logo der Installation. Sie gehen vor den Angaben aus
 * dem Paket (kompanie.json); was hier fehlt, kommt weiter von dort. Name, Texte und Farben stehen in der Einstellung
 * „branding“, Logo und Symbole in der Tabelle brand_images. Beides gehört zur Sicherung.
 *
 * Die Symbole rechnet der Browser des Admins aus dem Logo (packages/frontend/src/brandIcons.ts), weil GD auf dem Server
 * keine SVG-Dateien lesen kann. Der Server prüft Maße und Format und speichert die Bilder neu kodiert.
 */
final class BrandingService
{
    public const SETTING = 'branding';

    /** Freie Texte: Feld => Höchstlänge (wie config/kompanie.schema.json) */
    private const TEXTS = ['name' => 80, 'short_name' => 30, 'description' => 200, 'greeting' => 100, 'guest_welcome' => 300];
    private const COLORS = ['primary', 'accent', 'background'];
    /** Eigene Farben für die dunkle Darstellung: alle oder keine (dann berechnet) */
    private const DARK_COLORS = ['primary', 'accent', 'background', 'card', 'text'];
    /** Texte, die es je weiterer Sprache gibt */
    private const TRANSLATED = ['greeting', 'guest_welcome'];

    /** Bilder und ihre Maße; quadratisch, wo nur eine Zahl steht, sonst höchstens so groß */
    public const IMAGES = [
        'logo' => [512, 512], 'logo-small' => [432, 144],
        'icon-512' => 512, 'icon-192' => 192, 'icon-maskable-512' => 512, 'apple-touch-icon' => 180, 'favicon-32' => 32,
        'test-icon-512' => 512, 'test-icon-192' => 192, 'test-icon-maskable-512' => 512, 'test-apple-touch-icon' => 180, 'test-favicon-32' => 32,
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function repository(): BrandImageRepository
    {
        return new BrandImageRepository($this->app->db);
    }

    /**
     * Eigene Angaben der Installation, ohne die nicht gesetzten. Nur in der eigenständigen Version.
     *
     * @return array{name?: string, short_name?: string, description?: string, greeting?: string, guest_welcome?: string, primary?: string, accent?: string, background?: string, font?: string, dark?: array{primary: string, accent: string, background: string, card: string, text: string}, images?: string, translations?: array<string, array<string, string>>}
     */
    public function own(): array
    {
        if (!$this->app->ownBranding) {
            return [];
        }
        $stored = $this->app->settings->get(self::SETTING);
        return is_array($stored) ? self::valid($stored) : [];
    }

    /**
     * Das ganze Aussehen: eigene Angaben und, wo keine eingetragen sind, die aus dem Paket der Kompanie. Damit nimmt eine
     * Sicherung das Aussehen in das gemeinsame Paket mit, das keines kennt (ADR 0012).
     *
     * @return array<string, mixed> Felder wie own(), ohne images, wenn das Logo aus dem Paket gilt
     */
    public function withPackage(): array
    {
        return self::complete($this->own(), $this->app->config->package()->toArray());
    }

    /**
     * @param array<string, mixed> $own wie own()
     * @param array<string, mixed> $data kompanie.json der Kompanie
     * @return array<string, mixed>
     */
    public static function complete(array $own, array $data): array
    {
        $out = [];
        foreach (['name' => 'name', 'shortName' => 'short_name', 'description' => 'description', 'greeting' => 'greeting', 'guestWelcome' => 'guest_welcome', 'font' => 'font'] as $from => $to) {
            $out[$to] = $data[$from] ?? null;
        }
        foreach (self::COLORS as $key) {
            $out[$key] = $data['colors'][$key] ?? null;
        }
        foreach (is_array($data['translations'] ?? null) ? $data['translations'] : [] as $locale => $texts) {
            $out['translations'][$locale] = ['greeting' => $texts['greeting'] ?? null, 'guest_welcome' => $texts['guestWelcome'] ?? null];
        }
        $translations = array_replace_recursive($out['translations'] ?? [], $own['translations'] ?? []);
        return self::valid(['translations' => $translations] + $own + $out);
    }

    /**
     * Auch aus einer Sicherung oder einer gespeicherten Variante nur, was gültig ist: Die Werte stehen in der App-Seite.
     *
     * @param array<array-key, mixed> $stored
     * @return array{name?: string, short_name?: string, description?: string, greeting?: string, guest_welcome?: string, primary?: string, accent?: string, background?: string, font?: string, dark?: array{primary: string, accent: string, background: string, card: string, text: string}, images?: string, translations?: array<string, array<string, string>>}
     */
    public static function valid(array $stored): array
    {
        $out = [];
        foreach (array_keys(self::TEXTS) as $key) {
            if (is_string($stored[$key] ?? null) && $stored[$key] !== '') {
                $out[$key] = $stored[$key];
            }
        }
        foreach (self::COLORS as $key) {
            if (Theme::isColor($stored[$key] ?? null)) {
                $out[$key] = $stored[$key];
            }
        }
        if (is_string($stored['font'] ?? null) && isset(Theme::FONTS[$stored['font']])) {
            $out['font'] = $stored['font'];
        }
        $dark = self::dark($stored['dark'] ?? null);
        if ($dark !== null) {
            $out['dark'] = $dark;
        }
        if (is_string($stored['images'] ?? null) && preg_match('/^[0-9a-f]{16}$/D', $stored['images']) === 1) {
            $out['images'] = $stored['images'];
        }
        foreach (is_array($stored['translations'] ?? null) ? $stored['translations'] : [] as $locale => $texts) {
            if (I18n::isLocale($locale) && is_array($texts)) {
                $texts = array_filter(array_intersect_key($texts, array_flip(self::TRANSLATED)), static fn (mixed $v): bool => is_string($v) && $v !== '');
                if ($texts !== []) {
                    $out['translations'][$locale] = $texts;
                }
            }
        }
        return $out;
    }

    /**
     * Für die Seite in den Einstellungen: was eingetragen ist (null = nichts) und was sonst gilt.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $this->requireAvailable();
        $own = $this->own();
        // Kurzname und Beschreibung folgen dem eigenen Namen, solange nichts eingetragen ist
        $defaults = $this->defaults($own['name'] ?? null);
        $values = [];
        foreach (array_keys($defaults) as $key) {
            $values[$key] = $own[$key] ?? null;
        }
        return [
            'values' => $values,
            'defaults' => $defaults,
            'dark' => $own['dark'] ?? null,
            'translations' => self::jsonObject($own['translations'] ?? []),
            'fonts' => array_keys(Theme::FONTS),
            'logo' => ['own' => isset($own['images']), 'version' => $own['images'] ?? null, 'url' => $this->imageUrl('logo'), 'icon_url' => $this->imageUrl('icon-192')],
        ];
    }

    /**
     * Speichert Name, Texte, Farben und Schrift. Was leer (null) oder wie im Paket ist, zählt als nicht gesetzt; Felder, die
     * fehlen, bleiben unverändert. dark: eigene Farben für die dunkle Darstellung, immer alle; null = berechnet.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function save(array $body): array
    {
        $this->requireAvailable();
        $before = $this->own();
        $next = array_intersect_key($before, ['images' => 1]);
        foreach (self::TEXTS as $key => $max) {
            // name steht zuerst: Danach richten sich die Vorgaben für Kurzname und Beschreibung
            $defaults = $this->defaults($next['name'] ?? null);
            $value = array_key_exists($key, $body) ? $this->clean($body[$key] ?? '', $key, $max) : ($before[$key] ?? '');
            if ($value !== '' && $value !== $defaults[$key]) {
                $next[$key] = $value;
            }
        }
        $defaults = $this->defaults();
        foreach (self::COLORS as $key) {
            $value = array_key_exists($key, $body) ? $body[$key] : ($before[$key] ?? null);
            if ($value === null || $value === '') {
                continue;
            }
            if (!Theme::isColor($value)) {
                throw ApiError::invalid(I18n::t('Bitte eine Farbe in der Form #1a2b3c angeben.'));
            }
            $value = strtolower($value);
            if ($value !== $defaults[$key]) {
                $next[$key] = $value;
            }
        }
        $font = array_key_exists('font', $body) ? $body['font'] : ($before['font'] ?? null);
        if ($font !== null && $font !== '') {
            if (!is_string($font) || !isset(Theme::FONTS[$font])) {
                throw ApiError::invalid(I18n::t('Diese Schrift gibt es nicht.'));
            }
            if ($font !== $defaults['font']) {
                $next['font'] = $font;
            }
        }
        $dark = array_key_exists('dark', $body) ? self::dark($body['dark']) : ($before['dark'] ?? null);
        if ($dark === null && ($body['dark'] ?? null) !== null) {
            throw ApiError::invalid(I18n::t('Bitte eine Farbe in der Form #1a2b3c angeben.'));
        }
        if ($dark !== null) {
            $next['dark'] = $dark;
        }
        $translations = $this->translations($body, $before['translations'] ?? []);
        if ($translations !== []) {
            $next['translations'] = $translations;
        }
        $errors = Theme::derive($this->colors($next))['errors'];
        if ($errors !== []) {
            throw ApiError::invalid(implode(' ', $errors));
        }
        $this->store($next);
        return $this->describe();
    }

    /**
     * Eigenes Logo mit allen Symbolen; es müssen alle auf einmal kommen, damit sie zusammenpassen.
     *
     * @param mixed $images Name (IMAGES) => PNG als Base64, auch als data:-Adresse
     * @return array<string, mixed>
     */
    public function saveImages(mixed $images): array
    {
        $this->requireAvailable();
        if (!is_array($images) || array_diff_key(self::IMAGES, $images) !== [] || array_diff_key($images, self::IMAGES) !== []) {
            throw ApiError::invalid(I18n::t('Das Logo ist unvollständig angekommen. Bitte noch einmal hochladen.'));
        }
        $png = [];
        foreach (self::IMAGES as $name => $size) {
            $bytes = LogoImage::fromUpload($this->app, ['name' => $name . '.png', 'data' => $images[$name]])['logo'];
            [$width, $height] = (array) getimagesizefromstring($bytes) + [0, 0];
            if (is_array($size) ? $width > $size[0] || $height > $size[1] : $width !== $size || $height !== $size) {
                throw ApiError::invalid(I18n::t('Das Logo hat nicht die erwartete Größe. Bitte noch einmal hochladen.'));
            }
            $png[$name] = $bytes;
        }
        $this->repository()->replace($png, $this->app->time()->nowUtc());
        $this->store(['images' => bin2hex(random_bytes(8))] + $this->own());
        return $this->describe();
    }

    /** @return array<string, mixed> */
    public function removeImages(): array
    {
        $this->requireAvailable();
        $own = $this->own();
        unset($own['images']);
        $this->store($own);
        $this->repository()->replace([], $this->app->time()->nowUtc());
        return $this->describe();
    }

    /**
     * Alle eigenen Angaben auf einmal ersetzen (gespeicherte Variante, BrandingPresetService). Die Bilder dazu legt der
     * Aufrufer ab.
     *
     * @param array<string, mixed> $own aus valid()
     */
    public function replaceOwn(array $own): void
    {
        $this->requireAvailable();
        // Die Farben im Paket können sich seit dem Speichern der Variante geändert haben
        $errors = Theme::derive($this->colors($own))['errors'];
        if ($errors !== []) {
            throw ApiError::invalid(implode(' ', $errors));
        }
        $this->store($own);
    }

    /** Adresse eines Bildes; null, solange das Logo aus dem Paket gilt. */
    public function imageUrl(string $name): ?string
    {
        $version = $this->own()['images'] ?? null;
        return $version === null || !isset(self::IMAGES[$name]) ? null : $this->app->env->brandImageUrl($name, $version);
    }

    /**
     * Für die Auslieferung über brandImageUrl(): für alle, auch ohne Anmeldung und im Wartungsmodus (steht auf der
     * Anmeldeseite, der Webseite und im Manifest).
     *
     * @return array{status: int, headers: array<string, string>, body?: string}
     */
    public function imageForDelivery(string $name, mixed $requested): array
    {
        $version = $this->own()['images'] ?? null;
        $body = $version === null || !isset(self::IMAGES[$name]) ? null : $this->repository()->find($name);
        if ($version === null || $body === null) {
            return LogoImage::deny(404);
        }
        // Die Fassung gilt für alle Bilder zusammen: Name ins ETag
        return ['status' => 200, 'headers' => ['ETag' => '"' . $name . '-' . $version . '"'] + LogoImage::headers($this->app, 'png', $version, true, $requested), 'body' => $body];
    }

    /**
     * Symbole im Web-App-Manifest, wenn die Installation ein eigenes Logo hat (sonst ManifestIcons::entries).
     *
     * @return list<array<string, string>>|null
     */
    public function manifestIcons(): ?array
    {
        return isset($this->own()['images']) ? ManifestIcons::own(fn (string $name): string => (string) $this->imageUrl($name), $this->app->testCopy) : null;
    }

    /**
     * Für /config (window.KOMPANIE_CONFIG.branding): eigene Angaben, die die App vor denen aus dem Paket nimmt.
     *
     * @return array<string, mixed>|null
     */
    public function forConfig(): ?array
    {
        $own = $this->own();
        if ($own === []) {
            return null;
        }
        $config = $this->app->config;
        return [
            'name' => $config->name(),
            'short_name' => $config->shortName(),
            'description' => $config->description(),
            'greeting' => $own['greeting'] ?? null,
            'guest_welcome' => $own['guest_welcome'] ?? null,
            'translations' => self::jsonObject($own['translations'] ?? []),
            'theme_color' => $config->primaryColor(),
            'logo' => $this->imageUrl('logo'),
            'logo_small' => $this->imageUrl('logo-small'),
        ];
    }

    /**
     * App-Seite (index.html aus dem Build) mit den eigenen Angaben: Titel, Name auf dem iPhone, Symbole, Farben und Schrift.
     * Steht alles schon in der Seite, blitzt beim Start nichts Altes auf.
     */
    public function applyToPage(string $html): string
    {
        $own = $this->own();
        if ($own === []) {
            return $html;
        }
        $config = $this->app->config;
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $html = (string) preg_replace_callback('#<title>.*?</title>#s', static fn (): string => '<title>' . $esc($config->name()) . '</title>', $html, 1);
        foreach (['theme-color' => $config->primaryColor(), 'apple-mobile-web-app-title' => $config->shortName(), 'description' => $config->description()] as $name => $value) {
            $html = (string) preg_replace_callback('#(<meta name="' . $name . '" content=")[^"]*(")#', static fn (array $m): string => $m[1] . $esc($value) . $m[2], $html, 1);
        }
        if (isset($own['images'])) {
            $prefix = $this->app->testCopy ? 'test-' : '';
            foreach (['apple-touch-icon' => 'apple-touch-icon', 'icon' => 'favicon-32'] as $rel => $image) {
                $url = $esc((string) $this->imageUrl($prefix . $image));
                $html = (string) preg_replace_callback('#(<link rel="' . $rel . '"[^>]*href=")[^"]*(")#', static fn (array $m): string => $m[1] . $url . $m[2], $html, 1);
            }
        }
        $css = $this->css($own);
        $pos = $css === '' ? false : stripos($html, '</head>');
        return $pos === false ? $html : substr_replace($html, '<style>' . $css . '</style>', $pos, 0);
    }

    /** @param array<string, mixed> $own */
    private function css(array $own): string
    {
        $css = array_intersect_key($own, array_flip([...self::COLORS, 'dark'])) !== [] ? Theme::css(Theme::derive($this->colors($own))) : '';
        $vars = isset($own['font']) ? '--font-head:' . Theme::FONTS[$own['font']] . ';' : '';
        if (isset($own['images'])) {
            // Adresse der eigenen Seite; Zeichen, die die Angabe beenden könnten, kommen darin nur kodiert vor
            $vars .= '--brand-logo:url("' . str_replace(['"', '\\', '<', "\n"], ['%22', '%5C', '%3C', ''], (string) $this->imageUrl('logo-small')) . '");';
        }
        return $css . ($vars !== '' ? 'html:root{' . $vars . '}' : '');
    }

    /**
     * Farben, die gelten: eigene vor denen aus dem Paket.
     *
     * @param array<string, mixed>|null $own
     * @return array{primary: string, accent: ?string, background: ?string, dark: array{primary: string, accent: string, background: string, card: string, text: string}|null}
     */
    private function colors(?array $own = null): array
    {
        $own ??= $this->own();
        $defaults = $this->defaults();
        return ['primary' => $own['primary'] ?? $defaults['primary'], 'accent' => $own['accent'] ?? $defaults['accent'], 'background' => $own['background'] ?? $defaults['background'], 'dark' => self::dark($own['dark'] ?? null)];
    }

    /**
     * Angaben aus dem Paket; accent und background null, wenn die App sie berechnet. $name: eigener Name, dem Kurzname und
     * Beschreibung folgen, wenn das Paket keine nennt.
     *
     * @return array{name: string, short_name: string, description: string, greeting: string, guest_welcome: string, primary: string, accent: ?string, background: ?string, font: string}
     */
    private function defaults(?string $name = null): array
    {
        $package = $this->app->config->package($name);
        $data = $package->toArray();
        $color = static fn (string $key): ?string => Theme::isColor($data['colors'][$key] ?? null) ? strtolower($data['colors'][$key]) : null;
        $text = static fn (string $key, string $default): string => is_string($data[$key] ?? null) ? $data[$key] : $default;
        return [
            'name' => $this->app->config->package()->name(),
            'short_name' => $package->shortName(),
            'description' => $package->description(),
            'greeting' => $text('greeting', (string) I18n::in(I18n::base(), static fn (): string => I18n::t('Hallo, {name}'))),
            'guest_welcome' => $text('guestWelcome', ''),
            'primary' => strtolower($package->primaryColor()),
            'accent' => $color('accent'),
            'background' => $color('background'),
            'font' => isset(Theme::FONTS[$text('font', '')]) ? $data['font'] : 'System',
        ];
    }

    /** @return array{primary: string, accent: string, background: string, card: string, text: string}|null null, wenn eine Farbe fehlt oder ungültig ist */
    private static function dark(mixed $colors): ?array
    {
        $out = [];
        foreach (self::DARK_COLORS as $key) {
            $value = is_array($colors) ? $colors[$key] ?? null : null;
            if (!Theme::isColor($value)) {
                return null;
            }
            $out[$key] = strtolower($value);
        }
        return $out;
    }

    private function clean(mixed $value, string $key, int $max): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw ApiError::invalid(I18n::t('Bitte einen Text angeben.'));
        }
        // Einzeilig, ohne Steuerzeichen (Name und Texte stehen auch in Betreffzeilen und im Manifest)
        $value = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $value));
        if (mb_strlen($value) > $max) {
            throw ApiError::invalid(I18n::t('Der Text ist zu lang (höchstens {max} Zeichen).', ['max' => $max]));
        }
        if ($key === 'greeting' && $value !== '' && !str_contains($value, '{name}')) {
            throw ApiError::invalid(I18n::t('In der Begrüßung muss {name} stehen; dort setzt die App den Namen der Person ein.', ['name' => '{name}']));
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, array<string, string>> $before
     * @return array<string, array<string, string>>
     */
    private function translations(array $body, array $before): array
    {
        if (!array_key_exists('translations', $body)) {
            return $before;
        }
        $in = $body['translations'] ?? [];
        if (!is_array($in)) {
            throw ApiError::invalid(I18n::t('Bitte einen Text angeben.'));
        }
        foreach ($in as $locale => $texts) {
            if (!I18n::isLocale($locale) || $locale === I18n::base() || !is_array($texts)) {
                throw ApiError::invalid(I18n::t('Diese Sprache gibt es nicht.'));
            }
            $own = [];
            foreach (self::TRANSLATED as $key) {
                $value = isset($texts[$key]) ? $this->clean($texts[$key], $key, self::TEXTS[$key]) : '';
                if ($value !== '') {
                    $own[$key] = $value;
                }
            }
            $before[$locale] = $own;
        }
        return array_filter($before, static fn (array $texts): bool => $texts !== []);
    }

    /** @param array<string, mixed> $own */
    private function store(array $own): void
    {
        if ($own === []) {
            $this->app->settings->delete(self::SETTING);
        } else {
            $this->app->settings->set(self::SETTING, $own);
        }
    }

    public function requireAvailable(): void
    {
        if (!$this->app->ownBranding) {
            throw ApiError::notFound(I18n::t('Das Aussehen lässt sich nur in der eigenständigen Version einstellen.'));
        }
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>|\stdClass
     */
    private static function jsonObject(array $map): array|\stdClass
    {
        return $map === [] ? new \stdClass() : $map;
    }
}
