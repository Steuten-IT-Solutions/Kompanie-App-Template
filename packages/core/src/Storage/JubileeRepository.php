<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * „Geehrt am“ je Mitglied und Jubiläum (Tabelle jubilee_honors, Domain\JubileeService): einer je Konto und Zahl der Jahre.
 * honored_on JJJJ-MM-TT, created_at in UTC ('Y-m-d H:i:s').
 */
final class JubileeRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Abhaken oder das Datum ändern.
     *
     * @return int ID der Zeile
     */
    public function save(int $userId, int $years, string $date, int $by, string $now): int
    {
        return (int) $this->db->transaction(function () use ($userId, $years, $date, $by, $now): int {
            $id = $this->db->scalar('SELECT id FROM {jubilee_honors} WHERE user_id = ? AND years = ?', [$userId, $years]);
            if (is_scalar($id)) {
                $this->db->update('jubilee_honors', ['honored_on' => $date], ['id' => (int) $id]);
                return (int) $id;
            }
            return $this->db->insert('jubilee_honors', ['user_id' => $userId, 'years' => $years, 'honored_on' => $date, 'created_by' => $by, 'created_at' => $now]);
        });
    }

    public function delete(int $id): bool
    {
        return $this->db->execute('DELETE FROM {jubilee_honors} WHERE id = ?', [$id]) > 0;
    }

    /** @return array<int, array<int, array{id: int, honored_on: string}>> Benutzer-ID => Jahre => Haken */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT id, user_id, years, honored_on FROM {jubilee_honors}') as $r) {
            $out[(int) $r['user_id']][(int) $r['years']] = ['id' => (int) $r['id'], 'honored_on' => (string) $r['honored_on']];
        }
        return $out;
    }
}
