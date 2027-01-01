<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/** Eigenes Logo der Installation und die App-Symbole daraus (Tabelle brand_images, Domain\BrandingService), PNG als Base64. */
final class BrandImageRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function find(string $name): ?string
    {
        $row = $this->db->selectOne('SELECT data FROM {brand_images} WHERE name = ?', [$name]);
        $bytes = $row === null ? false : base64_decode((string) $row['data'], true);
        return $bytes === false || $bytes === '' ? null : $bytes;
    }

    /**
     * Alle Bilder ersetzen; leer entfernt sie.
     *
     * @param array<string, string> $images Name => PNG
     */
    public function replace(array $images, string $now): void
    {
        $this->db->transaction(function () use ($images, $now): void {
            $this->db->execute('DELETE FROM {brand_images}');
            foreach ($images as $name => $png) {
                $this->db->insert('brand_images', ['name' => $name, 'data' => base64_encode($png), 'updated_at' => $now]);
            }
        });
    }
}
