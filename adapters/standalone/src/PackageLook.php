<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Domain\BrandingService;
use KompanieApp\Core\Domain\LanguageService;
use KompanieApp\Core\Domain\LogoImage;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\BrandPresetRepository;

/**
 * Umzug vom Paket einer Kompanie ins gemeinsame Paket (ADR 0012): Name, Farben, Logo und Basissprache stehen bisher zum Teil
 * nur im Paket. Die Sicherung nimmt sie unter „look“ mit; nur das gemeinsame Paket übernimmt sie beim Einspielen. Im Paket
 * einer Kompanie gilt weiter, was dort steht und unter Einstellungen → Aussehen eingetragen ist.
 */
final class PackageLook
{
    /**
     * Nur in der Umstiegsversion (ADR 0014): {kompanie: kompanie.json, iconVersion}. Sie ist schon das gemeinsame Paket,
     * gebaut aber noch mit Logo und Symbolen der Kompanie. Unter src/, weil ältere Versionen beim Update nur die
     * Einträge aus StandaloneUpdateTarget::PROGRAM tauschen.
     */
    public const LOOK_FILE = 'src/lib/look.json';
    /** Zuletzt gelaufene Version des gemeinsamen Pakets */
    public const VERSION_SETTING = 'look_version';
    /** Kennzeichnet Bilder, die unverändert aus dem Paket kommen: danach ist das App-Symbol dasselbe (iconHint.ts) */
    private const SAME_ICON = '0000';

    public function __construct(private readonly Kernel $kernel)
    {
    }

    /** @return array{branding: array<string, mixed>, images: array<string, string>, language: string}|null null beim gemeinsamen Paket */
    public function export(): ?array
    {
        $app = $this->kernel->app();
        if ($app->config->neutral()) {
            return null;
        }
        $branding = $app->branding()->withPackage();
        $own = isset($branding['images']);
        unset($branding['images']);
        $images = [];
        foreach (array_keys(BrandingService::IMAGES) as $name) {
            $bytes = $own ? $app->branding()->repository()->find($name) : $this->fromPackage($name);
            if ($bytes === null) {
                $images = []; // Nur alle zusammen passen zueinander
                break;
            }
            $images[$name] = base64_encode($bytes);
        }
        return ['branding' => $branding, 'images' => $images, 'language' => $app->config->language()];
    }

    /** Innerhalb der Transaktion des Einspielens; geht vor den Einstellungen aus der Sicherung, die nur einen Teil kennen. */
    public function import(mixed $look): void
    {
        $app = $this->kernel->app();
        if (!$app->config->neutral() || !is_array($look) || !is_array($look['branding'] ?? null)) {
            return;
        }
        $branding = BrandingService::valid($look['branding']);
        unset($branding['images']);
        $images = $this->images($look['images'] ?? null);
        if ($images !== null) {
            $app->branding()->repository()->replace($images, $app->time()->nowUtc());
            $branding['images'] = bin2hex(random_bytes(8));
        }
        $settings = [BrandingService::SETTING => $branding];
        if (I18n::isLocale($look['language'] ?? null)) {
            $settings[LanguageService::BASE_SETTING] = $look['language'];
        }
        foreach ($settings as $name => $value) {
            $app->settings->set($name, $value);
        }
    }

    /**
     * Umstiegsversion: Beim ersten Start nach dem Paket der Kompanie (auch nach dem Zurückrollen dorthin) ergänzen, was in
     * der Installation noch nicht steht. Läuft danach nicht mehr, damit ein Admin alles ändern kann. Klappt es nicht,
     * versucht es der nächste Aufruf noch einmal.
     *
     * @param string $before Version, die zuletzt lief; leer bei einer neuen Installation
     */
    public function takeOver(string $before): void
    {
        $app = $this->kernel->app();
        if (!$app->config->neutral()) {
            return;
        }
        $version = $this->kernel->version();
        $last = $app->settings->get(self::VERSION_SETTING);
        if ($last === $version) {
            return;
        }
        try {
            $look = json_decode((string) @file_get_contents($this->kernel->root . '/' . self::LOOK_FILE), true);
            if (is_array($look) && is_array($look['kompanie'] ?? null) && ($last === null || $last !== $before)) {
                $this->kernel->db()->transaction(fn () => $this->fill($look['kompanie'], $look['iconVersion'] ?? null));
            }
            $app->settings->set(self::VERSION_SETTING, $version);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Aussehen aus dem Paket nicht übernommen: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $kompanie kompanie.json der Kompanie */
    private function fill(array $kompanie, mixed $iconVersion): void
    {
        $app = $this->kernel->app();
        $images = $this->packageImages();
        $token = is_string($iconVersion) && preg_match('/^[0-9a-f]{12}$/D', $iconVersion) === 1 ? $iconVersion . self::SAME_ICON : bin2hex(random_bytes(8));
        $complete = static function (array $own) use ($kompanie, $images, $token): array {
            $own = BrandingService::complete($own, $kompanie);
            return isset($own['images']) || $images === null ? $own : $own + ['images' => $token];
        };
        $own = $app->branding()->own();
        if (!isset($own['images']) && $images !== null) {
            $app->branding()->repository()->replace($images, $app->time()->nowUtc());
        }
        $app->settings->set(BrandingService::SETTING, $complete($own));
        if ($app->settings->get(LanguageService::BASE_SETTING) === null && I18n::isLocale($kompanie['language'] ?? null)) {
            $app->settings->set(LanguageService::BASE_SETTING, $kompanie['language']);
        }
        // Auch die Varianten merken sich nur, was vom Paket abweicht.
        $presets = new BrandPresetRepository($this->kernel->db());
        foreach ($presets->all() as $preset) {
            $data = BrandingService::valid($preset['data']);
            $presets->complete($preset['id'], $complete($data), isset($data['images']) ? null : $images);
        }
    }

    /** @return array<string, string>|null alle Bilder aus dem Paket; null, wenn eines fehlt (nur zusammen passen sie) */
    private function packageImages(): ?array
    {
        $images = [];
        foreach (array_keys(BrandingService::IMAGES) as $name) {
            $bytes = $this->fromPackage($name);
            if ($bytes === null) {
                return null;
            }
            $images[$name] = $bytes;
        }
        return $images;
    }

    /** @return array<string, string>|null Name => PNG; null, wenn eines fehlt oder kein PNG ist */
    private function images(mixed $images): ?array
    {
        $out = [];
        foreach (array_keys(BrandingService::IMAGES) as $name) {
            $data = is_array($images) ? $images[$name] ?? null : null;
            $bytes = is_string($data) ? base64_decode($data, true) : false;
            if ($bytes === false || !str_starts_with($bytes, LogoImage::TYPES['png'])) {
                return null;
            }
            $out[$name] = $bytes;
        }
        return $out;
    }

    /** Bild aus dem gebauten Paket (packages/branding/brand.mjs); das kleine Logo liegt dort als WebP. */
    private function fromPackage(string $name): ?string
    {
        $dir = $this->kernel->appDir();
        $file = match (true) {
            $name === 'logo' => (glob("$dir/assets/logo-*.png") ?: [null])[0],
            $name === 'logo-small' => (glob("$dir/assets/logo-small-*.webp") ?: [null])[0],
            str_starts_with($name, 'test-') => "$dir/icons/test/" . substr($name, 5) . '.png',
            default => "$dir/icons/$name.png",
        };
        $bytes = $file !== null && is_file($file) ? file_get_contents($file) : false;
        if ($bytes === false) {
            return null;
        }
        return $name === 'logo-small' ? LogoImage::fromUpload($this->kernel->app(), ['name' => 'logo.webp', 'data' => base64_encode($bytes)])['logo'] : $bytes;
    }
}
