<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Begleitung und Plätze je Termin des internen Kalenders (Issue #573, Domain\EventResponseService): eine Zeile je
 * Termin, nur wenn etwas eingestellt ist. event_key ist die stabile Kennung des Termins in seiner Quelle (wie bei den
 * Zu- und Absagen), Titel und Datum sind eine Momentaufnahme (Aufräumen, Änderungsprotokoll).
 *
 * @phpstan-type EventPlaces array{guests: bool, capacity: int|null}
 */
final class EventPlaceRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Einstellungen dieser Termine, in einer Abfrage je 500 Termine.
     *
     * @param list<string> $keys
     * @return array<string, EventPlaces> event_key => Einstellung (nur Termine mit einer)
     */
    public function forKeys(array $keys): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($this->db->select("SELECT event_key, guests, capacity FROM {event_places} WHERE event_key IN ($marks)", $chunk) as $r) {
                $out[(string) $r['event_key']] = [
                    'guests' => (bool) $r['guests'],
                    'capacity' => $r['capacity'] === null || $r['capacity'] === '' ? null : (int) $r['capacity'],
                ];
            }
        }
        return $out;
    }

    /** Einstellung setzen (anlegen oder ändern). */
    public function save(string $key, bool $guests, ?int $capacity, string $title, string $date, int $by, string $now): void
    {
        $values = ['guests' => $guests ? 1 : 0, 'capacity' => $capacity, 'event_title' => $title, 'event_date' => $date, 'updated_by' => $by, 'updated_at' => $now];
        $this->db->transaction(function () use ($key, $values): void {
            if ($this->db->update('event_places', $values, ['event_key' => $key]) === 0
                && $this->idOf($key) === null) {
                $this->db->insert('event_places', $values + ['event_key' => $key]);
            }
        });
    }

    /**
     * $fn ausführen, während kein anderer Aufruf die Plätze dieses Termins vergibt. MySQL sperrt die Zeile des Termins,
     * als erste Abfrage der Transaktion: Erst danach entsteht ihr Lesestand, $fn sieht also, was der vorige Aufruf
     * gespeichert hat. Bei SQLite sperrt schon der Beginn der Transaktion (PdoConnection).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function locked(string $key, callable $fn): mixed
    {
        return $this->db->transaction(function () use ($key, $fn): mixed {
            if ($this->db->driver() === 'mysql') {
                $this->db->select('SELECT id FROM {event_places} WHERE event_key = ? FOR UPDATE', [$key]);
            }
            return $fn();
        });
    }

    public function delete(string $key): void
    {
        $this->db->execute('DELETE FROM {event_places} WHERE event_key = ?', [$key]);
    }

    /** ID der Zeile (für das Änderungsprotokoll), null ohne Einstellung. */
    public function idOf(string $key): ?int
    {
        $id = $this->db->scalar('SELECT id FROM {event_places} WHERE event_key = ?', [$key]);
        return is_scalar($id) ? (int) $id : null;
    }

    /** Einstellungen zu Terminen vor $date löschen (Aufräumen); Anzahl gelöschter Zeilen. */
    public function deleteBefore(string $date): int
    {
        return $this->db->execute('DELETE FROM {event_places} WHERE event_date < ?', [$date]);
    }
}
