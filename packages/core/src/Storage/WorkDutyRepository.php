<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Arbeitsdienste (Tabellen work_duties und work_duty_people, Domain\WorkDutyService).
 *
 * - work_duties: ein Dienst; duty_date JJJJ-MM-TT, start_time/end_time HH:MM (oder null) in der Zeitzone der Kompanie,
 *   needed null = beliebig viele, event_key/event_title: verknüpfter Termin des internen Kalenders (Titel als Momentaufnahme).
 * - work_duty_people: wer auf einem Dienst steht, je Person höchstens einmal; source assigned (eingeteilt) oder signup
 *   (selbst gemeldet), status null/present/excused/absent, Absage mit Grund (cancel_note, cancelled_at in UTC).
 *
 * @phpstan-type Duty array{id: int, title: string, description: string, duty_date: string, start_time: string|null, end_time: string|null, location: string, needed: int|null, self_signup: bool, event_key: string|null, event_title: string|null, points: int|null, penalty_cents: int|null, created_by: int, created_at: string, updated_at: string}
 * @phpstan-type Person array{id: int, duty_id: int, user_id: int, source: string, status: string|null, cancel_note: string|null, cancelled_at: string|null, created_by: int, created_at: string}
 */
final class WorkDutyRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return Duty|null */
    public function find(int $id): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {work_duties} WHERE id = ?', [$id]);
        return $row === null ? null : self::duty($row);
    }

    /**
     * Dienste ab einem Tag (einschließlich), früheste zuerst.
     *
     * @return list<Duty>
     */
    public function from(string $date): array
    {
        return array_map(self::duty(...), $this->db->select('SELECT * FROM {work_duties} WHERE duty_date >= ? ORDER BY duty_date, start_time, id', [$date]));
    }

    /**
     * Die letzten Dienste vor einem Tag, späteste zuerst.
     *
     * @return list<Duty>
     */
    public function before(string $date, int $limit): array
    {
        return array_map(self::duty(...), $this->db->select('SELECT * FROM {work_duties} WHERE duty_date < ? ORDER BY duty_date DESC, start_time DESC, id DESC LIMIT ' . max(1, $limit), [$date]));
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        return $this->db->insert('work_duties', $values);
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $this->db->update('work_duties', $values, ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $this->db->execute('DELETE FROM {work_duty_people} WHERE duty_id = ?', [$id]);
            $this->db->execute('DELETE FROM {work_duties} WHERE id = ?', [$id]);
        });
    }

    /**
     * Wer auf den Diensten steht, je Dienst in der Reihenfolge des Eintragens.
     *
     * @param int[] $dutyIds
     * @return array<int, list<Person>> Dienst-ID => Personen
     */
    public function people(array $dutyIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($dutyIds)), 200) as $chunk) {
            $rows = $this->db->select('SELECT * FROM {work_duty_people} WHERE duty_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') ORDER BY id', $chunk);
            foreach ($rows as $r) {
                $p = self::personRow($r);
                $out[$p['duty_id']][] = $p;
            }
        }
        return $out;
    }

    /** @return Person|null */
    public function person(int $dutyId, int $userId): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {work_duty_people} WHERE duty_id = ? AND user_id = ?', [$dutyId, $userId]);
        return $row === null ? null : self::personRow($row);
    }

    public function addPerson(int $dutyId, int $userId, string $source, int $by, string $now): void
    {
        $this->db->insert('work_duty_people', ['duty_id' => $dutyId, 'user_id' => $userId, 'source' => $source, 'created_by' => $by, 'created_at' => $now]);
    }

    public function removePerson(int $dutyId, int $userId): void
    {
        $this->db->execute('DELETE FROM {work_duty_people} WHERE duty_id = ? AND user_id = ?', [$dutyId, $userId]);
    }

    /** @param array<string, mixed> $values */
    public function updatePerson(int $dutyId, int $userId, array $values): void
    {
        $this->db->update('work_duty_people', $values, ['duty_id' => $dutyId, 'user_id' => $userId]);
    }

    /**
     * Alle Dienste, auf denen die Person steht und nicht abgesagt hat (Kalender-Abo), nach Datum.
     *
     * @return list<Duty>
     */
    public function ofUser(int $userId): array
    {
        return array_map(self::duty(...), $this->db->select('SELECT d.* FROM {work_duties} d JOIN {work_duty_people} p ON p.duty_id = d.id WHERE p.user_id = ? AND p.cancelled_at IS NULL ORDER BY d.duty_date, d.start_time, d.id', [$userId]));
    }

    /**
     * Wer aus diesen Diensten schon Punkte (table points) bzw. Strafen (penalties) hat, ohne stornierte.
     *
     * @param int[] $dutyIds
     * @return array<int, array<int, true>> Dienst-ID => Benutzer-ID => true
     */
    public function booked(string $table, array $dutyIds): array
    {
        if (!in_array($table, ['points', 'penalties'], true)) {
            throw new \InvalidArgumentException($table);
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($dutyIds)), 200) as $chunk) {
            $rows = $this->db->select('SELECT work_duty_id, user_id FROM {' . $table . '} WHERE deleted_at IS NULL AND work_duty_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk);
            foreach ($rows as $r) {
                $out[(int) $r['work_duty_id']][(int) $r['user_id']] = true;
            }
        }
        return $out;
    }

    /** Wie viele kommende Dienste (ab dem Tag) die Person hat, ohne abgesagte. */
    public function countFor(int $userId, string $from): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM {work_duty_people} p JOIN {work_duties} d ON d.id = p.duty_id WHERE p.user_id = ? AND p.cancelled_at IS NULL AND d.duty_date >= ?', [$userId, $from]);
    }

    /** @param array<string, mixed> $r @return Duty */
    private static function duty(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'description' => (string) $r['description'],
            'duty_date' => substr((string) $r['duty_date'], 0, 10),
            'start_time' => self::time($r['start_time'] ?? null),
            'end_time' => self::time($r['end_time'] ?? null),
            'location' => (string) $r['location'],
            'needed' => $r['needed'] === null ? null : (int) $r['needed'],
            'self_signup' => (bool) (int) $r['self_signup'],
            'event_key' => $r['event_key'] === null || $r['event_key'] === '' ? null : (string) $r['event_key'],
            'event_title' => $r['event_title'] === null || $r['event_title'] === '' ? null : (string) $r['event_title'],
            'points' => ($r['points'] ?? null) === null ? null : (int) $r['points'],
            'penalty_cents' => ($r['penalty_cents'] ?? null) === null ? null : (int) $r['penalty_cents'],
            'created_by' => (int) $r['created_by'],
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
        ];
    }

    /** @param array<string, mixed> $r @return Person */
    private static function personRow(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'duty_id' => (int) $r['duty_id'],
            'user_id' => (int) $r['user_id'],
            'source' => (string) $r['source'],
            'status' => $r['status'] === null || $r['status'] === '' ? null : (string) $r['status'],
            'cancel_note' => $r['cancel_note'] === null ? null : (string) $r['cancel_note'],
            'cancelled_at' => $r['cancelled_at'] === null || $r['cancelled_at'] === '' ? null : (string) $r['cancelled_at'],
            'created_by' => (int) $r['created_by'],
            'created_at' => (string) $r['created_at'],
        ];
    }

    private static function time(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? substr($v, 0, 5) : null;
    }
}
