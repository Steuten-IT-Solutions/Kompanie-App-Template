<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Zu- und Absagen bei Terminen des internen Kalenders (Domain\EventResponseService): eine Zeile je Person und Termin.
 * event_key ist die stabile Kennung des Termins in seiner Quelle (bei iCal response_key, sonst die Kennung des Termins).
 *
 * @phpstan-type EventResponse array{event_key: string, user_id: int, status: string, note: string, event_title: string,
 *     event_date: string, updated_by: int, created_at: string, updated_at: string, decided_at: string|null, guests: int,
 *     waiting_since: string|null}
 */
final class EventResponseRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Alle Rückmeldungen zu diesen Terminen, in einer Abfrage je 500 Termine.
     *
     * @param list<string> $keys
     * @return array<string, list<EventResponse>> event_key => Rückmeldungen
     */
    public function forEvents(array $keys): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($this->db->select("SELECT * FROM {event_responses} WHERE event_key IN ($marks) ORDER BY id", $chunk) as $r) {
                $row = self::row($r);
                $out[$row['event_key']][] = $row;
            }
        }
        return $out;
    }

    /** @return EventResponse|null */
    public function find(string $key, int $userId): ?array
    {
        $r = $this->db->selectOne('SELECT * FROM {event_responses} WHERE event_key = ? AND user_id = ?', [$key, $userId]);
        return $r === null ? null : self::row($r);
    }

    /**
     * Rückmeldung setzen (anlegen oder ändern). $decidedAt: nach der Frist angekommen, aber vorher getippt (UTC), sonst null.
     * $guests: Zahl der Begleitpersonen; $waitingSince: seit wann auf der Warteliste (UTC, nur bei status 'wait').
     */
    public function save(string $key, int $userId, string $status, string $note, string $title, string $date, int $by, string $now, ?string $decidedAt = null, int $guests = 0, ?string $waitingSince = null): void
    {
        $values = ['status' => $status, 'note' => $note, 'event_title' => $title, 'event_date' => $date, 'updated_by' => $by, 'updated_at' => $now, 'decided_at' => $decidedAt,
            'guests' => $guests, 'waiting_since' => $waitingSince];
        $this->db->transaction(function () use ($key, $userId, $values, $now): void {
            // Erst nachsehen, dann schreiben: Ein UPDATE ohne Treffer sperrt bei MySQL die Lücke im Index, auch für andere
            // Termine. Legen zwei so zugleich an, bricht die Datenbank eine Antwort ab (Deadlock).
            if ($this->find($key, $userId) === null) {
                $this->db->insert('event_responses', $values + ['event_key' => $key, 'user_id' => $userId, 'created_at' => $now]);
            } else {
                $this->db->update('event_responses', $values, ['event_key' => $key, 'user_id' => $userId]);
            }
        });
    }

    /** Von der Warteliste nachrücken: nur, wenn die Person noch dort steht (sonst hat sie inzwischen selbst geantwortet). */
    public function promote(string $key, int $userId, string $now): bool
    {
        return $this->db->execute(
            'UPDATE {event_responses} SET status = ?, waiting_since = NULL, updated_at = ? WHERE event_key = ? AND user_id = ? AND status = ?',
            ['yes', $now, $key, $userId, 'wait'],
        ) > 0;
    }

    public function delete(string $key, int $userId): bool
    {
        return $this->db->execute('DELETE FROM {event_responses} WHERE event_key = ? AND user_id = ?', [$key, $userId]) > 0;
    }

    /** Rückmeldungen zu Terminen vor $date löschen (Aufräumen); Anzahl gelöschter Zeilen. */
    public function deleteBefore(string $date): int
    {
        return $this->db->execute('DELETE FROM {event_responses} WHERE event_date < ?', [$date]);
    }

    /**
     * Eigene Rückmeldungen einer Person (Auskunft nach DSGVO), neueste Termine zuerst.
     *
     * @return list<EventResponse>
     */
    public function ofUser(int $userId): array
    {
        return array_values(array_map(self::row(...), $this->db->select('SELECT * FROM {event_responses} WHERE user_id = ? ORDER BY event_date DESC, id DESC', [$userId])));
    }

    /**
     * @param array<string, mixed> $r
     * @return EventResponse
     */
    private static function row(array $r): array
    {
        return [
            'event_key' => (string) $r['event_key'],
            'user_id' => (int) $r['user_id'],
            'status' => (string) $r['status'],
            'note' => (string) $r['note'],
            'event_title' => (string) $r['event_title'],
            'event_date' => (string) $r['event_date'],
            'updated_by' => (int) $r['updated_by'],
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
            'decided_at' => isset($r['decided_at']) && $r['decided_at'] !== '' ? (string) $r['decided_at'] : null,
            'guests' => (int) ($r['guests'] ?? 0),
            'waiting_since' => isset($r['waiting_since']) && $r['waiting_since'] !== '' ? (string) $r['waiting_since'] : null,
        ];
    }
}
