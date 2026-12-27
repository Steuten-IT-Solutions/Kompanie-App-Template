<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Für Gäste ausgeblendete Personen (Tabelle guest_hidden): Ein Eintrag je Konto heißt ausgeblendet, ohne Eintrag ist die
 * Person sichtbar. updated_at in UTC ('Y-m-d H:i:s').
 */
final class GuestHiddenRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<int, true> Benutzer-ID => true, alle ausgeblendeten */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT user_id FROM {guest_hidden}') as $r) {
            $out[(int) $r['user_id']] = true;
        }
        return $out;
    }

    public function add(int $userId, int $by, string $now): void
    {
        try {
            $this->db->insert('guest_hidden', ['user_id' => $userId, 'updated_by' => $by, 'updated_at' => $now]);
        } catch (\RuntimeException $e) {
            // Gleichzeitig angelegt: dann ist die Person schon ausgeblendet.
            if ($this->db->selectOne('SELECT user_id FROM {guest_hidden} WHERE user_id = ?', [$userId]) === null) {
                throw $e;
            }
        }
    }

    public function remove(int $userId): void
    {
        $this->db->execute('DELETE FROM {guest_hidden} WHERE user_id = ?', [$userId]);
    }
}
