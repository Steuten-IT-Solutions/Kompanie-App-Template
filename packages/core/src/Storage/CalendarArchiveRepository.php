<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Kopie vergangener Termine aus Google oder iCal für das Kalender-Abo (Domain\CalendarFeedService). Je Termin eine Zeile
 * unter seiner stabilen Kennung (response_key, sonst id), im Format der Termine des Kalenders.
 *
 * @phpstan-type ArchivedEvent array{id: string, title: string, start: string, end: string, all_day: bool, location: string, description: string}
 */
final class CalendarArchiveRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Welche dieser Kennungen schon gespeichert sind.
     *
     * @param list<string> $keys
     * @return array<string, true>
     */
    public function existing(array $keys): array
    {
        $out = [];
        foreach (array_chunk($keys, 200) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->select('SELECT event_key FROM {calendar_archive} WHERE event_key IN (' . $marks . ')', $chunk) as $r) {
                $out[(string) $r['event_key']] = true;
            }
        }
        return $out;
    }

    /** @param array{title: string, start: string, end: string, all_day: bool, location: string, description: string} $event */
    public function insert(string $key, array $event, int $now): void
    {
        $this->db->insert('calendar_archive', [
            'event_key' => $key,
            'title' => $event['title'],
            'location' => $event['location'],
            'description' => $event['description'],
            'start_at' => $event['start'],
            'end_at' => $event['end'],
            'all_day' => $event['all_day'] ? 1 : 0,
            'archived_at' => $now,
        ]);
    }

    /**
     * Alle gespeicherten Termine, nach Beginn sortiert.
     *
     * @return list<ArchivedEvent>
     */
    public function all(): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (string) $r['event_key'],
            'title' => (string) $r['title'],
            'start' => (string) $r['start_at'],
            'end' => (string) $r['end_at'],
            'all_day' => (bool) $r['all_day'],
            'location' => (string) $r['location'],
            'description' => (string) $r['description'],
        ], $this->db->select('SELECT event_key, title, location, description, start_at, end_at, all_day FROM {calendar_archive} ORDER BY start_at, event_key'));
    }
}
