<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Gespeicherte Varianten des Aussehens (Tabellen brand_presets und brand_preset_images, Domain\BrandingPresetService). Die
 * Bilder kopiert die Datenbank selbst zwischen brand_images und der Variante.
 *
 * @phpstan-type Preset array{id: int, name: string, data: array<array-key, mixed>, created_at: string, updated_at: string}
 */
final class BrandPresetRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<Preset> nach Namen */
    public function all(): array
    {
        $presets = array_map(self::preset(...), $this->db->select('SELECT * FROM {brand_presets}'));
        usort($presets, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);
        return $presets;
    }

    /** @return Preset|null */
    public function find(int $id): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {brand_presets} WHERE id = ?', [$id]);
        return $row === null ? null : self::preset($row);
    }

    /**
     * Ein Bild je Variante, z. B. das App-Symbol für die Liste.
     *
     * @return array<int, string> ID der Variante => PNG als Base64
     */
    public function images(string $name): array
    {
        $out = [];
        foreach ($this->db->select('SELECT preset_id, data FROM {brand_preset_images} WHERE name = ?', [$name]) as $row) {
            $out[(int) $row['preset_id']] = (string) $row['data'];
        }
        return $out;
    }

    /**
     * Neue Variante aus den Angaben und den jetzigen Bildern der Installation.
     *
     * @param array<string, mixed> $data
     */
    public function create(string $name, array $data, string $now): int
    {
        return $this->db->transaction(function () use ($name, $data, $now): int {
            $id = $this->db->insert('brand_presets', ['name' => $name, 'data' => self::json($data), 'created_at' => $now, 'updated_at' => $now]);
            $this->copyImages($id);
            return $id;
        });
    }

    public function rename(int $id, string $name): void
    {
        $this->db->update('brand_presets', ['name' => $name], ['id' => $id]);
    }

    /** @param array<string, mixed> $data */
    public function overwrite(int $id, array $data, string $now): void
    {
        $this->db->transaction(function () use ($id, $data, $now): void {
            $this->db->update('brand_presets', ['data' => self::json($data), 'updated_at' => $now], ['id' => $id]);
            $this->copyImages($id);
        });
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $this->db->execute('DELETE FROM {brand_preset_images} WHERE preset_id = ?', [$id]);
            $this->db->execute('DELETE FROM {brand_presets} WHERE id = ?', [$id]);
        });
    }

    public function countImages(int $id): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM {brand_preset_images} WHERE preset_id = ?', [$id]);
    }

    /** Bilder der Variante zu denen der Installation machen; hat die Variante keine, hat danach auch die Installation keine. */
    public function restoreImages(int $id, string $now): void
    {
        $this->db->transaction(function () use ($id, $now): void {
            $this->db->execute('DELETE FROM {brand_images}');
            $this->db->execute('INSERT INTO {brand_images} (name, data, updated_at) SELECT name, data, ? FROM {brand_preset_images} WHERE preset_id = ?', [$now, $id]);
        });
    }

    /**
     * Angaben einer Variante ergänzen; ihre Bilder nur, wenn welche angegeben sind.
     *
     * @param array<string, mixed> $data
     * @param array<string, string>|null $images Name => PNG
     */
    public function complete(int $id, array $data, ?array $images): void
    {
        $this->db->transaction(function () use ($id, $data, $images): void {
            $this->db->update('brand_presets', ['data' => self::json($data)], ['id' => $id]);
            if ($images !== null) {
                $this->db->execute('DELETE FROM {brand_preset_images} WHERE preset_id = ?', [$id]);
                foreach ($images as $name => $png) {
                    $this->db->insert('brand_preset_images', ['preset_id' => $id, 'name' => $name, 'data' => base64_encode($png)]);
                }
            }
        });
    }

    private function copyImages(int $id): void
    {
        $this->db->execute('DELETE FROM {brand_preset_images} WHERE preset_id = ?', [$id]);
        $this->db->execute('INSERT INTO {brand_preset_images} (preset_id, name, data) SELECT ' . $id . ', name, data FROM {brand_images}');
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $row
     * @return Preset
     */
    private static function preset(array $row): array
    {
        $data = json_decode((string) $row['data'], true);
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'data' => is_array($data) ? $data : [], 'created_at' => (string) $row['created_at'], 'updated_at' => (string) $row['updated_at']];
    }
}
