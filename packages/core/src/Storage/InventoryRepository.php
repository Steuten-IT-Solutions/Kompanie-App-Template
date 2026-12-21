<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Inventar (Issue #6): Einträge (ein Ort je Eintrag) und ihr Verlauf. Mengen in Tausendsteln (milli) als ganze Zahl,
 * damit Summen und Vergleiche auf beiden Datenbanken exakt sind; gespeichert als Dezimalzahl mit drei Nachkommastellen.
 * Zeiten in UTC ('Y-m-d H:i:s').
 *
 * @phpstan-type InventoryItem array{id: int, title: string, category: string, quantity: int, unit: string, location: string,
 *     note: string, created_by: int, created_at: string, updated_by: int, updated_at: string, deleted_at: string|null,
 *     material_id: int|null}
 * @phpstan-type InventoryMaterial array{id: int, title: string, unit: string, category: string, created_by: int, created_at: string,
 *     updated_by: int, updated_at: string, deleted_at: string|null}
 * @phpstan-type InventoryIssue array{id: int, item_id: int, user_id: int|null, name: string, title: string, category: string,
 *     unit: string, location: string, quantity: int, issued_on: string, note: string, created_by: int, created_at: string,
 *     updated_by: int, updated_at: string, material_id: int|null, reservation_id: int|null, due_on: string|null}
 * @phpstan-type InventoryReservation array{id: int, material_id: int, user_id: int|null, name: string, title: string, category: string,
 *     unit: string, quantity: int, starts_on: string, ends_on: string, note: string, status: string, created_by: int,
 *     created_at: string, updated_by: int, updated_at: string, cancelled_by: int|null, cancelled_at: string|null}
 * @phpstan-type InventoryLogRow array{id: int, item_id: int, action: string, changes: array<string, mixed>, reason: string,
 *     title: string, unit: string, location: string, user_id: int, created_at: string}
 */
final class InventoryRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function db(): Connection
    {
        return $this->db;
    }

    /** @return list<InventoryItem> nicht gelöschte Einträge, nach Bezeichnung und Ort */
    public function active(): array
    {
        return array_values(array_map(self::item(...), $this->db->select(
            'SELECT * FROM {inventory_items} WHERE deleted_at IS NULL ORDER BY title ASC, location ASC, id ASC',
        )));
    }

    /**
     * Ein Eintrag, auch gelöschte. Mit $lock bei MySQL gesperrt bis zum Ende der Transaktion (SQLite sperrt die ganze
     * Datenbank schon mit BEGIN IMMEDIATE).
     *
     * @return InventoryItem|null
     */
    public function find(int $id, bool $lock = false): ?array
    {
        $sql = 'SELECT * FROM {inventory_items} WHERE id = ?' . ($lock && $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '');
        $row = $this->db->selectOne($sql, [$id]);
        return $row === null ? null : self::item($row);
    }

    /** @param array<string, mixed> $row Spalten wie in der Tabelle, quantity in Tausendsteln */
    public function insert(array $row): int
    {
        if (isset($row['quantity'])) {
            $row['quantity'] = self::toDecimal((int) $row['quantity']);
        }
        return $this->db->insert('inventory_items', $row);
    }

    /** @param array<string, mixed> $data quantity in Tausendsteln */
    public function update(int $id, array $data): void
    {
        if (array_key_exists('quantity', $data)) {
            $data['quantity'] = self::toDecimal((int) $data['quantity']);
        }
        if ($data !== []) {
            $this->db->update('inventory_items', $data, ['id' => $id]);
        }
    }

    /** @param array<string, mixed> $changes */
    public function log(int $itemId, string $action, array $changes, string $reason, string $title, string $unit, string $location, int $userId, string $now): void
    {
        $this->db->insert('inventory_log', [
            'item_id' => $itemId,
            'action' => $action,
            'changes' => (string) json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'reason' => $reason,
            'title' => $title,
            'unit' => $unit,
            'location' => $location,
            'user_id' => $userId,
            'created_at' => $now,
        ]);
    }

    /**
     * Verlauf, neueste zuerst; mit $itemId nur der eines Eintrags, mit $before nur ältere als diese ID (Blättern).
     *
     * @return list<InventoryLogRow>
     */
    public function history(?int $itemId, int $limit, ?int $before = null): array
    {
        $where = [];
        $params = [];
        if ($itemId !== null) {
            $where[] = 'item_id = ?';
            $params[] = $itemId;
        }
        if ($before !== null) {
            $where[] = 'id < ?';
            $params[] = $before;
        }
        $sql = 'SELECT * FROM {inventory_log}' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY id DESC LIMIT ' . max(1, $limit);
        return array_values(array_map(self::logRow(...), $this->db->select($sql, $params)));
    }

    /**
     * Ausgegebene Ausrüstung (Issue #575), nach Name, Bezeichnung und Datum; mit $userId nur die einer Person.
     *
     * @return list<InventoryIssue>
     */
    public function issues(?int $userId = null): array
    {
        $sql = 'SELECT * FROM {inventory_issues}' . ($userId === null ? '' : ' WHERE user_id = ?') . ' ORDER BY name ASC, title ASC, issued_on ASC, id ASC';
        return array_values(array_map(self::issueRow(...), $this->db->select($sql, $userId === null ? [] : [$userId])));
    }

    /** @return InventoryIssue|null */
    public function findIssue(int $id, bool $lock = false): ?array
    {
        $sql = 'SELECT * FROM {inventory_issues} WHERE id = ?' . ($lock && $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '');
        $row = $this->db->selectOne($sql, [$id]);
        return $row === null ? null : self::issueRow($row);
    }

    /** @param array<string, mixed> $row quantity in Tausendsteln */
    public function insertIssue(array $row): int
    {
        $row['quantity'] = self::toDecimal((int) $row['quantity']);
        return $this->db->insert('inventory_issues', $row);
    }

    /** @param array<string, mixed> $data quantity in Tausendsteln */
    public function updateIssue(int $id, array $data): void
    {
        if (array_key_exists('quantity', $data)) {
            $data['quantity'] = self::toDecimal((int) $data['quantity']);
        }
        $this->db->update('inventory_issues', $data, ['id' => $id]);
    }

    public function deleteIssue(int $id): void
    {
        $this->db->execute('DELETE FROM {inventory_issues} WHERE id = ?', [$id]);
    }

    /** Summe der Mengen, die eine Person noch hat, in Tausendsteln (für den Hinweis beim Eintragen als ehemalig). */
    public function issuedTo(int $userId): int
    {
        $sum = 0;
        foreach ($this->db->select('SELECT quantity FROM {inventory_issues} WHERE user_id = ?', [$userId]) as $r) {
            $sum += self::toMilli($r['quantity']);
        }
        return $sum;
    }

    /** @return list<InventoryMaterial> Materialien; ohne $all nur nicht gelöschte, nach Bezeichnung */
    public function materials(bool $all = false): array
    {
        return array_values(array_map(self::materialRow(...), $this->db->select(
            'SELECT * FROM {inventory_materials}' . ($all ? '' : ' WHERE deleted_at IS NULL') . ' ORDER BY title ASC, unit ASC, id ASC',
        )));
    }

    /** @return InventoryMaterial|null auch gelöschte */
    public function findMaterial(int $id, bool $lock = false): ?array
    {
        $sql = 'SELECT * FROM {inventory_materials} WHERE id = ?' . ($lock && $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '');
        $row = $this->db->selectOne($sql, [$id]);
        return $row === null ? null : self::materialRow($row);
    }

    /** @param array<string, mixed> $row */
    public function insertMaterial(array $row): int
    {
        return $this->db->insert('inventory_materials', $row);
    }

    /** @param array<string, mixed> $data */
    public function updateMaterial(int $id, array $data): void
    {
        if ($data !== []) {
            $this->db->update('inventory_materials', $data, ['id' => $id]);
        }
    }

    /**
     * Einträge (auch gelöschte) und Ausgaben ohne Material: von vor der Materialliste oder von einer älteren Version angelegt.
     *
     * @return array{items: list<array{id: int, title: string, unit: string, category: string, deleted: bool}>, issues: list<array{id: int, title: string, unit: string, category: string}>}
     */
    public function withoutMaterial(): array
    {
        $items = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'unit' => (string) $r['unit'], 'category' => (string) $r['category'],
            'deleted' => $r['deleted_at'] !== null,
        ], $this->db->select('SELECT id, title, unit, category, deleted_at FROM {inventory_items} WHERE material_id IS NULL ORDER BY id ASC'));
        $issues = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'unit' => (string) $r['unit'], 'category' => (string) $r['category'],
        ], $this->db->select('SELECT id, title, unit, category FROM {inventory_issues} WHERE material_id IS NULL ORDER BY id ASC'));
        return ['items' => array_values($items), 'issues' => array_values($issues)];
    }

    /** @param list<int> $ids */
    public function assignMaterial(string $table, array $ids, int $materialId): void
    {
        foreach (array_chunk($ids, 200) as $chunk) {
            $this->db->execute(
                'UPDATE {' . ($table === 'issues' ? 'inventory_issues' : 'inventory_items') . '} SET material_id = ? WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                [$materialId, ...$chunk],
            );
        }
    }

    /**
     * Bezeichnung, Einheit und Kategorie eines Materials in seine Einträge und Ausgaben kopieren (die Spalten bleiben für
     * Verlauf, Suche und ältere Versionen).
     *
     * @param array{title: string, unit: string, category: string} $copy
     */
    public function copyMaterial(int $materialId, array $copy): void
    {
        $this->db->update('inventory_items', $copy, ['material_id' => $materialId]);
        $this->db->update('inventory_issues', $copy, ['material_id' => $materialId]);
        $this->db->update('inventory_reservations', $copy, ['material_id' => $materialId]);
    }

    /** Wie viele Vormerkungen eines Materials noch nicht vorbei sind (vorgemerkt, Ende ab $today). */
    public function openReservationCount(int $materialId, string $today): int
    {
        return (int) ($this->db->selectOne(
            'SELECT COUNT(*) AS n FROM {inventory_reservations} WHERE material_id = ? AND status = ? AND ends_on >= ?',
            [$materialId, 'reserved', $today],
        )['n'] ?? 0);
    }

    /**
     * Vormerkungen (Inventar vormerken), nach Beginn, Name und ID; mit $userId nur die einer Person.
     *
     * @return list<InventoryReservation>
     */
    public function reservations(?int $userId = null): array
    {
        $sql = 'SELECT * FROM {inventory_reservations}' . ($userId === null ? '' : ' WHERE user_id = ?') . ' ORDER BY starts_on ASC, name ASC, id ASC';
        return array_values(array_map(self::reservationRow(...), $this->db->select($sql, $userId === null ? [] : [$userId])));
    }

    /**
     * Vormerkungen, die noch Material binden: vorgemerkt und nicht vor $today zu Ende.
     *
     * @return list<InventoryReservation>
     */
    public function openReservations(string $today): array
    {
        return array_values(array_map(self::reservationRow(...), $this->db->select(
            'SELECT * FROM {inventory_reservations} WHERE status = ? AND ends_on >= ? ORDER BY starts_on ASC, id ASC',
            ['reserved', $today],
        )));
    }

    /** @return InventoryReservation|null */
    public function findReservation(int $id, bool $lock = false): ?array
    {
        $sql = 'SELECT * FROM {inventory_reservations} WHERE id = ?' . ($lock && $this->db->driver() === 'mysql' ? ' FOR UPDATE' : '');
        $row = $this->db->selectOne($sql, [$id]);
        return $row === null ? null : self::reservationRow($row);
    }

    /** @param array<string, mixed> $row quantity in Tausendsteln */
    public function insertReservation(array $row): int
    {
        $row['quantity'] = self::toDecimal((int) $row['quantity']);
        return $this->db->insert('inventory_reservations', $row);
    }

    /** @param array<string, mixed> $data quantity in Tausendsteln */
    public function updateReservation(int $id, array $data): void
    {
        if (array_key_exists('quantity', $data)) {
            $data['quantity'] = self::toDecimal((int) $data['quantity']);
        }
        if ($data !== []) {
            $this->db->update('inventory_reservations', $data, ['id' => $id]);
        }
    }

    /**
     * Ausgaben, die aus einer Vormerkung kamen (reservation_id gesetzt), noch nicht ganz zurück.
     *
     * @return list<InventoryIssue>
     */
    public function reservedIssues(): array
    {
        return array_values(array_map(self::issueRow(...), $this->db->select(
            'SELECT * FROM {inventory_issues} WHERE reservation_id IS NOT NULL ORDER BY id ASC',
        )));
    }

    /** Wie viele Ausgaben eines Materials noch offen sind. */
    public function issueCount(int $materialId): int
    {
        return (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM {inventory_issues} WHERE material_id = ?', [$materialId])['n'] ?? 0);
    }

    /** Tausendstel → Dezimalzahl als Text, z. B. 12500 → '12.500'. */
    public static function toDecimal(int $milli): string
    {
        $sign = $milli < 0 ? '-' : '';
        $abs = abs($milli);
        return $sign . intdiv($abs, 1000) . '.' . str_pad((string) ($abs % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** Wert aus der Datenbank (MySQL: '12.500', SQLite: 12.5 oder 12) → Tausendstel. */
    public static function toMilli(mixed $value): int
    {
        if (is_string($value) && preg_match('/^(-?)(\d+)(?:\.(\d{1,3})\d*)?$/', trim($value), $m)) {
            $milli = (int) $m[2] * 1000 + (int) str_pad($m[3] ?? '', 3, '0');
            return $m[1] === '-' ? -$milli : $milli;
        }
        return (int) round((float) $value * 1000);
    }

    /**
     * @param array<string, mixed> $r
     * @return InventoryItem
     */
    private static function item(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'category' => (string) $r['category'],
            'quantity' => self::toMilli($r['quantity']),
            'unit' => (string) $r['unit'],
            'location' => (string) $r['location'],
            'note' => (string) $r['note'],
            'created_by' => (int) $r['created_by'],
            'created_at' => (string) $r['created_at'],
            'updated_by' => (int) $r['updated_by'],
            'updated_at' => (string) $r['updated_at'],
            'deleted_at' => $r['deleted_at'] === null ? null : (string) $r['deleted_at'],
            'material_id' => ($r['material_id'] ?? null) === null ? null : (int) $r['material_id'],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return InventoryMaterial
     */
    private static function materialRow(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'unit' => (string) $r['unit'],
            'category' => (string) $r['category'],
            'created_by' => (int) $r['created_by'],
            'created_at' => (string) $r['created_at'],
            'updated_by' => (int) $r['updated_by'],
            'updated_at' => (string) $r['updated_at'],
            'deleted_at' => $r['deleted_at'] === null ? null : (string) $r['deleted_at'],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return InventoryIssue
     */
    private static function issueRow(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'item_id' => (int) $r['item_id'],
            'user_id' => $r['user_id'] === null ? null : (int) $r['user_id'],
            'name' => (string) $r['name'],
            'title' => (string) $r['title'],
            'category' => (string) $r['category'],
            'unit' => (string) $r['unit'],
            'location' => (string) $r['location'],
            'quantity' => self::toMilli($r['quantity']),
            'issued_on' => (string) $r['issued_on'],
            'note' => (string) $r['note'],
            'created_by' => (int) $r['created_by'],
            'created_at' => (string) $r['created_at'],
            'updated_by' => (int) $r['updated_by'],
            'updated_at' => (string) $r['updated_at'],
            'material_id' => ($r['material_id'] ?? null) === null ? null : (int) $r['material_id'],
            'reservation_id' => ($r['reservation_id'] ?? null) === null ? null : (int) $r['reservation_id'],
            'due_on' => ($r['due_on'] ?? null) === null || $r['due_on'] === '' ? null : (string) $r['due_on'],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return InventoryReservation
     */
    private static function reservationRow(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'material_id' => (int) $r['material_id'],
            'user_id' => $r['user_id'] === null ? null : (int) $r['user_id'],
            'name' => (string) $r['name'],
            'title' => (string) $r['title'],
            'category' => (string) $r['category'],
            'unit' => (string) $r['unit'],
            'quantity' => self::toMilli($r['quantity']),
            'starts_on' => (string) $r['starts_on'],
            'ends_on' => (string) $r['ends_on'],
            'note' => (string) $r['note'],
            'status' => (string) $r['status'],
            'created_by' => (int) $r['created_by'],
            'created_at' => (string) $r['created_at'],
            'updated_by' => (int) $r['updated_by'],
            'updated_at' => (string) $r['updated_at'],
            'cancelled_by' => $r['cancelled_by'] === null ? null : (int) $r['cancelled_by'],
            'cancelled_at' => $r['cancelled_at'] === null ? null : (string) $r['cancelled_at'],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return InventoryLogRow
     */
    private static function logRow(array $r): array
    {
        $changes = json_decode((string) $r['changes'], true);
        return [
            'id' => (int) $r['id'],
            'item_id' => (int) $r['item_id'],
            'action' => (string) $r['action'],
            'changes' => is_array($changes) ? $changes : [],
            'reason' => (string) $r['reason'],
            'title' => (string) $r['title'],
            'unit' => (string) $r['unit'],
            'location' => (string) $r['location'],
            'user_id' => (int) $r['user_id'],
            'created_at' => (string) $r['created_at'],
        ];
    }
}
