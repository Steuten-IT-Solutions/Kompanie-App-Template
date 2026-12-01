<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Listen (Issue #121): Listen mit ihren Spalten und Zeilen. Spalten und Zeilen werden immer als Ganzes ersetzt; ihre
 * festen Kennungen (uid) bleiben dabei, damit die eingetragenen Werte (list_values, Issue #572) zu ihnen gehören.
 *
 * @phpstan-type ListRow array{id: int, title: string, subtitle: string, list_date: string|null, orientation: string, people: string, created_by: int, created_at: string, updated_by: int, updated_at: string, shared: bool, visibility: string, fill_until: string|null, shared_at: string|null, reminded_at: string|null}
 * @phpstan-type Column array{uid: string, kind: string, field: string|null, label: string, width: string, checkbox: bool, input: string, choices: list<string>}
 * @phpstan-type Row array{uid: string, kind: string, user_id: int|null, name: string, owner_id: int|null}
 */
final class ListRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<ListRow> zuletzt geänderte zuerst */
    public function all(): array
    {
        return array_values(array_map(self::list(...), $this->db->select('SELECT * FROM {lists} ORDER BY updated_at DESC, id DESC')));
    }

    /** @return ListRow|null */
    public function find(int $id): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {lists} WHERE id = ?', [$id]);
        return $row === null ? null : self::list($row);
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        return $this->db->insert('lists', $data);
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        if ($data !== []) {
            $this->db->update('lists', $data, ['id' => $id]);
        }
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $this->db->execute('DELETE FROM {list_values} WHERE list_id = ?', [$id]);
            $this->db->execute('DELETE FROM {list_rows} WHERE list_id = ?', [$id]);
            $this->db->execute('DELETE FROM {list_columns} WHERE list_id = ?', [$id]);
            $this->db->execute('DELETE FROM {lists} WHERE id = ?', [$id]);
        });
    }

    /** @return list<Column> nach Reihenfolge */
    public function columns(int $listId): array
    {
        return array_values(array_map(self::column(...), $this->db->select('SELECT * FROM {list_columns} WHERE list_id = ? ORDER BY sort ASC, id ASC', [$listId])));
    }

    /** @return list<Row> nach Reihenfolge */
    public function rows(int $listId): array
    {
        return array_values(array_map(self::row(...), $this->db->select('SELECT * FROM {list_rows} WHERE list_id = ? ORDER BY sort ASC, id ASC', [$listId])));
    }

    /** @return array<int, int> Listen-ID => Zahl der Zeilen, in einer Abfrage für alle */
    public function rowCounts(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT list_id, COUNT(*) AS n FROM {list_rows} GROUP BY list_id') as $r) {
            $out[(int) $r['list_id']] = (int) $r['n'];
        }
        return $out;
    }

    /** @param list<Column> $columns */
    public function replaceColumns(int $listId, array $columns): void
    {
        $this->db->execute('DELETE FROM {list_columns} WHERE list_id = ?', [$listId]);
        foreach (array_values($columns) as $i => $c) {
            $this->db->insert('list_columns', [
                'list_id' => $listId,
                'sort' => ($i + 1) * 10,
                'kind' => $c['kind'],
                'field' => $c['field'],
                'label' => $c['label'],
                'width' => $c['width'],
                'checkbox' => $c['checkbox'] ? 1 : 0,
                'uid' => $c['uid'],
                'input' => $c['input'],
                'choices' => implode("\n", $c['choices']),
            ]);
        }
    }

    /** @param list<Row> $rows */
    public function replaceRows(int $listId, array $rows): void
    {
        $this->db->execute('DELETE FROM {list_rows} WHERE list_id = ?', [$listId]);
        foreach (array_values($rows) as $i => $r) {
            $this->db->insert('list_rows', [
                'list_id' => $listId,
                'sort' => ($i + 1) * 10,
                'kind' => $r['kind'],
                'user_id' => $r['user_id'],
                'name' => $r['name'],
                'uid' => $r['uid'],
                'owner_id' => $r['owner_id'],
            ]);
        }
    }

    /** Alle zum Ausfüllen freigegebenen Listen (Issue #572), neueste zuerst. @return list<ListRow> */
    public function shared(): array
    {
        return array_values(array_map(self::list(...), $this->db->select('SELECT * FROM {lists} WHERE shared = 1 ORDER BY id DESC')));
    }

    /**
     * Eingetragene Werte einer Liste.
     *
     * @return array<string, array<string, string>> Zeile (uid) => Spalte (uid) => Wert (nur nicht leere)
     */
    public function values(int $listId): array
    {
        $out = [];
        foreach ($this->db->select('SELECT row_uid, col_uid, value FROM {list_values} WHERE list_id = ?', [$listId]) as $v) {
            if ((string) $v['value'] !== '') {
                $out[(string) $v['row_uid']][(string) $v['col_uid']] = (string) $v['value'];
            }
        }
        return $out;
    }

    /** Wert einer Zelle setzen; leer löscht ihn. */
    public function setValue(int $listId, string $row, string $col, string $value, int $by, string $now): void
    {
        $this->db->transaction(function () use ($listId, $row, $col, $value, $by, $now): void {
            if ($value === '') {
                $this->db->execute('DELETE FROM {list_values} WHERE list_id = ? AND row_uid = ? AND col_uid = ?', [$listId, $row, $col]);
                return;
            }
            $where = ['list_id' => $listId, 'row_uid' => $row, 'col_uid' => $col];
            if ($this->db->update('list_values', ['value' => $value, 'updated_by' => $by, 'updated_at' => $now], $where) === 0
                && $this->valueId($listId, $row, $col) === null) {
                $this->db->insert('list_values', $where + ['value' => $value, 'updated_by' => $by, 'updated_at' => $now]);
            }
        });
    }

    /** ID der Zeile eines Werts (Änderungsprotokoll), null ohne Wert. */
    public function valueId(int $listId, string $row, string $col): ?int
    {
        $id = $this->db->scalar('SELECT id FROM {list_values} WHERE list_id = ? AND row_uid = ? AND col_uid = ?', [$listId, $row, $col]);
        return is_scalar($id) ? (int) $id : null;
    }

    /**
     * Werte entfernen, die zu keiner Zeile oder Eingabespalte mehr gehören oder nicht mehr passen ($keep: Spalte => ob ein
     * Wert bleiben darf).
     *
     * @param list<string> $rows
     * @param array<string, \Closure(string): bool> $keep
     */
    public function pruneValues(int $listId, array $rows, array $keep): void
    {
        $rowSet = array_flip($rows);
        foreach ($this->db->select('SELECT id, row_uid, col_uid, value FROM {list_values} WHERE list_id = ?', [$listId]) as $v) {
            $col = (string) $v['col_uid'];
            if (!isset($rowSet[(string) $v['row_uid']]) || !isset($keep[$col]) || !$keep[$col]((string) $v['value'])) {
                $this->db->execute('DELETE FROM {list_values} WHERE id = ?', [(int) $v['id']]);
            }
        }
    }

    /** Wem eine freie Zeile gehört (übernommen oder wieder frei mit null). */
    public function setOwner(int $listId, string $row, ?int $owner): void
    {
        $this->db->execute('UPDATE {list_rows} SET owner_id = ? WHERE list_id = ? AND uid = ?', [$owner, $listId, $row]);
    }

    /** Erinnerung vor dem Ausfüllschluss beanspruchen: nur einmal (auch bei zwei Läufen gleichzeitig). */
    public function claimReminder(int $listId, string $now): bool
    {
        return $this->db->execute('UPDATE {lists} SET reminded_at = ? WHERE id = ? AND reminded_at IS NULL', [$now, $listId]) > 0;
    }

    /**
     * @param array<string, mixed> $r
     * @return ListRow
     */
    private static function list(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'subtitle' => (string) $r['subtitle'],
            'list_date' => $r['list_date'] === null || $r['list_date'] === '' ? null : substr((string) $r['list_date'], 0, 10),
            'orientation' => (string) $r['orientation'],
            'people' => (string) ($r['people'] ?? ''),
            'created_by' => (int) $r['created_by'],
            'created_at' => (string) $r['created_at'],
            'updated_by' => (int) $r['updated_by'],
            'updated_at' => (string) $r['updated_at'],
            'shared' => (bool) ($r['shared'] ?? false),
            'visibility' => (string) ($r['visibility'] ?? 'all'),
            'fill_until' => self::dt($r['fill_until'] ?? null),
            'shared_at' => self::dt($r['shared_at'] ?? null),
            'reminded_at' => self::dt($r['reminded_at'] ?? null),
        ];
    }

    private static function dt(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : (string) $v;
    }

    /**
     * @param array<string, mixed> $r
     * @return Column
     */
    private static function column(array $r): array
    {
        $choices = (string) ($r['choices'] ?? '');
        return [
            'uid' => (string) ($r['uid'] ?? ''),
            'kind' => (string) $r['kind'],
            'field' => $r['field'] === null ? null : (string) $r['field'],
            'label' => (string) $r['label'],
            'width' => (string) $r['width'],
            'checkbox' => (bool) $r['checkbox'],
            'input' => (string) ($r['input'] ?? ''),
            'choices' => $choices === '' ? [] : explode("\n", $choices),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return Row
     */
    private static function row(array $r): array
    {
        return [
            'uid' => (string) ($r['uid'] ?? ''),
            'kind' => (string) $r['kind'],
            'user_id' => $r['user_id'] === null ? null : (int) $r['user_id'],
            'name' => (string) $r['name'],
            'owner_id' => ($r['owner_id'] ?? null) === null ? null : (int) $r['owner_id'],
        ];
    }
}
