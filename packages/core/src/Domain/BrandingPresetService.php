<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\BrandPresetRepository;

/**
 * Einstellungen → Aussehen: gespeicherte Varianten. Eine Variante enthält alles, was die Installation selbst festlegt (Name,
 * Texte, Farben, Schrift, Logo mit Symbolen). Was dabei nicht eingetragen ist, kommt auch später aus dem Paket. Auswählen
 * ersetzt das jetzige Aussehen ganz. Die Fassung des Logos bleibt gleich, darum erkennt active() eine Variante wieder.
 *
 * @phpstan-import-type Preset from BrandPresetRepository
 */
final class BrandingPresetService
{
    private const MAX_PRESETS = 20;
    private const MAX_NAME = 60;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * active: entspricht genau dem jetzigen Aussehen. icon: App-Symbol als data:-Adresse, null ohne eigenes Logo.
     *
     * @return array{presets: list<array<string, mixed>>, max: int}
     */
    public function list(): array
    {
        $this->app->branding()->requireAvailable();
        $current = self::fingerprint($this->app->branding()->own());
        $icons = $this->repository()->images('icon-192');
        return [
            'presets' => array_map(static function (array $preset) use ($current, $icons): array {
                $own = BrandingService::valid($preset['data']);
                return [
                    'id' => $preset['id'],
                    'name' => $preset['name'],
                    'active' => self::fingerprint($own) === $current,
                    'title' => $own['name'] ?? null,
                    'primary' => $own['primary'] ?? null,
                    'accent' => $own['accent'] ?? null,
                    'background' => $own['background'] ?? null,
                    'dark' => $own['dark'] ?? null,
                    'icon' => isset($own['images'], $icons[$preset['id']]) ? 'data:image/png;base64,' . $icons[$preset['id']] : null,
                    'updated_at' => $preset['updated_at'],
                ];
            }, $this->repository()->all()),
            'max' => self::MAX_PRESETS,
        ];
    }

    /** @return array<string, mixed> */
    public function create(mixed $name): array
    {
        $this->app->branding()->requireAvailable();
        $name = $this->cleanName($name);
        if (count($this->repository()->all()) >= self::MAX_PRESETS) {
            throw ApiError::invalid(I18n::t('Es gibt schon {max} Varianten. Bitte zuerst eine löschen.', ['max' => self::MAX_PRESETS]));
        }
        $this->repository()->create($name, $this->app->branding()->own(), $this->app->time()->nowUtc());
        return $this->list();
    }

    /** @return array<string, mixed> */
    public function rename(int $id, mixed $name): array
    {
        $this->preset($id);
        $this->repository()->rename($id, $this->cleanName($name, $id));
        return $this->list();
    }

    /**
     * Mit dem jetzigen Aussehen überschreiben.
     *
     * @return array<string, mixed>
     */
    public function overwrite(int $id): array
    {
        $this->preset($id);
        $this->repository()->overwrite($id, $this->app->branding()->own(), $this->app->time()->nowUtc());
        return $this->list();
    }

    /** @return array<string, mixed> */
    public function delete(int $id): array
    {
        $this->preset($id);
        $this->repository()->delete($id);
        return $this->list();
    }

    /**
     * Variante auswählen: Sie ersetzt alle eigenen Angaben und das Logo.
     *
     * @return array<string, mixed> wie BrandingService::describe()
     */
    public function apply(int $id): array
    {
        $own = BrandingService::valid($this->preset($id)['data']);
        if ($this->repository()->countImages($id) !== count(BrandingService::IMAGES)) {
            // Bilder fehlen (z. B. unvollständige Sicherung): lieber das mitgelieferte Logo als leere Symbole
            unset($own['images']);
        }
        $this->app->db->transaction(function () use ($id, $own): void {
            $this->app->branding()->replaceOwn($own);
            $this->repository()->restoreImages($id, $this->app->time()->nowUtc());
        });
        return $this->app->branding()->describe();
    }

    /** @return Preset */
    private function preset(int $id): array
    {
        $this->app->branding()->requireAvailable();
        return $this->repository()->find($id) ?? throw ApiError::notFound(I18n::t('Diese Variante gibt es nicht mehr.'));
    }

    private function cleanName(mixed $name, ?int $ownId = null): string
    {
        $name = is_string($name) && mb_check_encoding($name, 'UTF-8') ? trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $name)) : '';
        if ($name === '') {
            throw ApiError::invalid(I18n::t('Bitte einen Namen für die Variante angeben.'));
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw ApiError::invalid(I18n::t('Der Text ist zu lang (höchstens {max} Zeichen).', ['max' => self::MAX_NAME]));
        }
        foreach ($this->repository()->all() as $preset) {
            if ($preset['id'] !== $ownId && mb_strtolower($preset['name']) === mb_strtolower($name)) {
                throw ApiError::invalid(I18n::t('Eine Variante mit diesem Namen gibt es schon.'));
            }
        }
        return $name;
    }

    /** @param array<string, mixed> $own */
    private static function fingerprint(array $own): string
    {
        $translations = $own['translations'] ?? null;
        if (is_array($translations)) {
            ksort($translations);
            array_walk($translations, static function (mixed &$texts): void {
                if (is_array($texts)) {
                    ksort($texts);
                }
            });
            $own['translations'] = $translations;
        }
        if (is_array($own['dark'] ?? null)) {
            ksort($own['dark']);
        }
        ksort($own);
        return (string) json_encode($own);
    }

    private function repository(): BrandPresetRepository
    {
        return new BrandPresetRepository($this->app->db);
    }
}
