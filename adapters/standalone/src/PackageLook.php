<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Domain\BrandingService;
use KompanieApp\Core\Domain\LanguageService;
use KompanieApp\Core\Domain\LogoImage;
use KompanieApp\Core\I18n\I18n;

/**
 * Umzug vom Paket einer Kompanie ins gemeinsame Paket (ADR 0012): Name, Farben, Logo und Basissprache stehen bisher zum Teil
 * nur im Paket. Die Sicherung nimmt sie unter „look“ mit; nur das gemeinsame Paket übernimmt sie beim Einspielen. Im Paket
 * einer Kompanie gilt weiter, was dort steht und unter Einstellungen → Aussehen eingetragen ist.
 */
final class PackageLook
{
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
