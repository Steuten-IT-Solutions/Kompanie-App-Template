<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Nachrichten am Schwarzen Brett (Issue #5, #172). Zeiten in UTC ('Y-m-d H:i:s'); eine Nachricht gilt bis expires_at.
 * Vorzeitig gelöschte Nachrichten bleiben mit deleted_at/deleted_by stehen (expires_at = Zeitpunkt des Löschens), bis
 * BoardService::cleanup sie nach der Aufbewahrung des Verlaufs endgültig entfernt. body ist bereinigter formatierter
 * Inhalt (RichText), title reiner Text (NULL nur bei Nachrichten, die eine ältere Version geschrieben hat). audience:
 * public (alle, auch ohne Anmeldung), members (wer das Brett liest), company (wer davon einer der Kompanien in
 * audience_ids angehört) oder person (die Personen in audience_ids); fehlt die Spalte noch, gilt members.
 * audience_ids: IDs durch Komma getrennt, nur bei company und person.
 * Lesebestätigung (Issue #576): reads_tracked (Nachrichten ab dieser Version; ältere haben keine Lesedaten), wer wann
 * gelesen hat in board_reads, remind_at (Erinnerung an alle, die noch nicht gelesen haben) und reminded_at (verschickt).
 *
 * @phpstan-type BoardMessage array{id: int, title: string, body: string, blocks: string|null, author_id: int, created_at: string, updated_at: string, expires_at: string, deleted_at: string|null, deleted_by: int|null, audience: string, audience_ids: list<int>, reads_tracked: bool, remind_at: string|null, reminded_at: string|null}
 * @phpstan-type BoardRevision array{id: int, message_id: int, user_id: int, created_at: string, action: string, before_value: string|null, after_value: string|null}
 */
final class BoardRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<BoardMessage> noch gültige Nachrichten, neueste zuerst */
    public function active(string $now): array
    {
        return array_values(array_map(self::message(...), $this->db->select(
            'SELECT * FROM {board_messages} WHERE expires_at > ? AND deleted_at IS NULL ORDER BY created_at DESC, id DESC',
            [$now],
        )));
    }

    /** @return BoardMessage|null nur, solange sie gilt */
    public function findActive(int $id, string $now): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {board_messages} WHERE id = ? AND expires_at > ? AND deleted_at IS NULL', [$id, $now]);
        return $row === null ? null : self::message($row);
    }

    /** @return BoardMessage|null auch abgelaufen oder gelöscht (bis zum endgültigen Entfernen) */
    public function find(int $id): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {board_messages} WHERE id = ?', [$id]);
        return $row === null ? null : self::message($row);
    }

    /** @return list<BoardMessage> abgelaufene und gelöschte Nachrichten mit Ende nach $since, zuletzt beendete zuerst */
    public function ended(string $now, string $since): array
    {
        return array_values(array_map(self::message(...), $this->db->select(
            'SELECT * FROM {board_messages} WHERE expires_at <= ? AND expires_at > ? ORDER BY expires_at DESC, id DESC',
            [$now, $since],
        )));
    }

    /** @param list<int> $audienceIds Kompanien oder Personen (nur bei audience company und person) */
    public function insert(string $title, string $body, int $authorId, string $now, string $expires, string $audience = 'members', array $audienceIds = [], ?string $blocks = null, ?string $remindAt = null): int
    {
        return $this->db->insert('board_messages', ['title' => $title, 'body' => $body, 'blocks' => $blocks, 'author_id' => $authorId, 'created_at' => $now, 'updated_at' => $now, 'expires_at' => $expires, 'audience' => $audience, 'audience_ids' => self::ids($audienceIds), 'reads_tracked' => 1, 'remind_at' => $remindAt]);
    }

    /** IDs für die Spalte audience_ids (null ohne). @param list<int> $ids */
    public static function ids(array $ids): ?string
    {
        return $ids === [] ? null : implode(',', $ids);
    }

    /** @param array<string, string|null> $values title, body, blocks, updated_at, expires_at, audience, audience_ids (ids()), remind_at, reminded_at */
    public function update(int $id, array $values): void
    {
        if ($values !== []) {
            $this->db->update('board_messages', $values, ['id' => $id]);
        }
    }

    /** Vorzeitig löschen: bleibt für den Verlauf stehen, gilt aber ab sofort nicht mehr (auch für ältere Versionen). */
    public function markDeleted(int $id, string $now, int $userId): void
    {
        $this->db->update('board_messages', ['deleted_at' => $now, 'deleted_by' => $userId, 'expires_at' => $now], ['id' => $id]);
    }

    /** @return list<int> Nachrichten, die vor $before endeten (abgelaufen oder gelöscht) */
    public function endedBefore(string $before): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $this->db->select('SELECT id FROM {board_messages} WHERE expires_at <= ?', [$before]));
    }

    /** @param list<int> $ids */
    public function deleteMany(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $this->db->execute('DELETE FROM {board_message_revisions} WHERE message_id IN (' . $in . ')', $ids);
        $this->db->execute('DELETE FROM {board_mails} WHERE message_id IN (' . $in . ')', $ids);
        $this->db->execute('DELETE FROM {board_reads} WHERE message_id IN (' . $in . ')', $ids);
        return $this->db->execute('DELETE FROM {board_messages} WHERE id IN (' . $in . ')', $ids);
    }

    /**
     * Verlaufseinträge ohne Nachricht (z. B. von einer älteren Version gelöscht), älter als $before; gibt die
     * Nachrichten zurück, deren Einträge entfernt wurden (für ihre Bilder).
     *
     * @return list<int>
     */
    public function deleteOrphanRevisions(string $before): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['message_id'], $this->db->select(
            'SELECT DISTINCT r.message_id FROM {board_message_revisions} r LEFT JOIN {board_messages} m ON m.id = r.message_id
             WHERE m.id IS NULL GROUP BY r.message_id HAVING MAX(r.created_at) < ?',
            [$before],
        ));
        if ($ids !== []) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $this->db->execute('DELETE FROM {board_message_revisions} WHERE message_id IN (' . $in . ')', $ids);
            $this->db->execute('DELETE FROM {board_mails} WHERE message_id IN (' . $in . ')', $ids);
            $this->db->execute('DELETE FROM {board_reads} WHERE message_id IN (' . $in . ')', $ids);
        }
        return $ids;
    }

    public function addRevision(int $messageId, int $userId, string $now, string $action, ?string $before, ?string $after): void
    {
        $this->db->insert('board_message_revisions', ['message_id' => $messageId, 'user_id' => $userId, 'created_at' => $now, 'action' => $action, 'before_value' => $before, 'after_value' => $after]);
    }

    /**
     * @param list<int> $messageIds
     * @return array<int, list<BoardRevision>> Nachricht => Einträge, älteste zuerst
     */
    public function revisions(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->select(
            'SELECT * FROM {board_message_revisions} WHERE message_id IN (' . implode(',', array_fill(0, count($messageIds), '?')) . ') ORDER BY created_at, id',
            $messageIds,
        );
        foreach ($rows as $r) {
            $out[(int) $r['message_id']][] = [
                'id' => (int) $r['id'],
                'message_id' => (int) $r['message_id'],
                'user_id' => (int) $r['user_id'],
                'created_at' => (string) $r['created_at'],
                'action' => (string) $r['action'],
                'before_value' => $r['before_value'] === null ? null : (string) $r['before_value'],
                'after_value' => $r['after_value'] === null ? null : (string) $r['after_value'],
            ];
        }
        return $out;
    }

    /**
     * Letzte Änderung (nicht Erstellung, nicht Mailversand) je Nachricht.
     *
     * @param list<int> $messageIds
     * @return array<int, array{user_id: int, created_at: string}>
     */
    public function lastEdits(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->select(
            "SELECT message_id, user_id, created_at FROM {board_message_revisions}
             WHERE action IN ('title', 'content', 'expires', 'audience', 'reminder') AND message_id IN (" . implode(',', array_fill(0, count($messageIds), '?')) . ')
             ORDER BY created_at, id',
            $messageIds,
        );
        foreach ($rows as $r) {
            $out[(int) $r['message_id']] = ['user_id' => (int) $r['user_id'], 'created_at' => (string) $r['created_at']];
        }
        return $out;
    }

    /* Lesebestätigung (Issue #576) */

    /**
     * Gelesen vermerken (nur das erste Mal zählt).
     *
     * @param list<int> $messageIds
     */
    public function markRead(array $messageIds, int $userId, string $now): int
    {
        if ($messageIds === []) {
            return 0;
        }
        $known = $this->readBy($messageIds, $userId);
        $count = 0;
        foreach ($messageIds as $id) {
            if (isset($known[$id])) {
                continue;
            }
            try {
                $this->db->insert('board_reads', ['message_id' => $id, 'user_id' => $userId, 'read_at' => $now]);
                $count++;
            } catch (\RuntimeException) {
                // Gleichzeitig von einem anderen Gerät vermerkt (Primärschlüssel): bleibt beim ersten Zeitpunkt.
            }
        }
        return $count;
    }

    /**
     * Welche der Nachrichten hat $userId gelesen?
     *
     * @param list<int> $messageIds
     * @return array<int, string> Nachricht => Zeitpunkt (UTC)
     */
    public function readBy(array $messageIds, int $userId): array
    {
        if ($messageIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT message_id, read_at FROM {board_reads} WHERE user_id = ? AND message_id IN (' . implode(',', array_fill(0, count($messageIds), '?')) . ')',
            [$userId, ...$messageIds],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['message_id']] = (string) $r['read_at'];
        }
        return $out;
    }

    /**
     * Wer die Nachrichten gelesen hat.
     *
     * @param list<int> $messageIds
     * @return array<int, array<int, string>> Nachricht => Konto => Zeitpunkt (UTC)
     */
    public function reads(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT message_id, user_id, read_at FROM {board_reads} WHERE message_id IN (' . implode(',', array_fill(0, count($messageIds), '?')) . ')',
            $messageIds,
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['message_id']][(int) $r['user_id']] = (string) $r['read_at'];
        }
        return $out;
    }

    /** @return list<BoardMessage> gültige Nachrichten, deren Erinnerung fällig und noch nicht verschickt ist */
    public function dueReminders(string $now): array
    {
        return array_values(array_map(self::message(...), $this->db->select(
            'SELECT * FROM {board_messages} WHERE remind_at IS NOT NULL AND remind_at <= ? AND reminded_at IS NULL AND deleted_at IS NULL AND expires_at > ? ORDER BY remind_at, id',
            [$now, $now],
        )));
    }

    /** Erinnerung als verschickt vermerken; false, wenn ein anderer Lauf schneller war. */
    public function claimReminder(int $id, string $now): bool
    {
        return $this->db->execute('UPDATE {board_messages} SET reminded_at = ? WHERE id = ? AND reminded_at IS NULL', [$now, $id]) > 0;
    }

    /**
     * @param array<string, mixed> $r
     * @return BoardMessage
     */
    private static function message(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => (string) ($r['title'] ?? ''),
            'body' => (string) $r['body'],
            'blocks' => isset($r['blocks']) && $r['blocks'] !== '' ? (string) $r['blocks'] : null,
            'author_id' => (int) $r['author_id'],
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
            'expires_at' => (string) $r['expires_at'],
            'deleted_at' => isset($r['deleted_at']) && $r['deleted_at'] !== '' ? (string) $r['deleted_at'] : null,
            'deleted_by' => isset($r['deleted_by']) ? (int) $r['deleted_by'] : null,
            'audience' => in_array($r['audience'] ?? null, ['public', 'company', 'person'], true) ? (string) $r['audience'] : 'members',
            'audience_ids' => array_values(array_map('intval', array_filter(explode(',', (string) ($r['audience_ids'] ?? '')), static fn (string $v): bool => ctype_digit($v)))),
            'reads_tracked' => (int) ($r['reads_tracked'] ?? 0) === 1,
            'remind_at' => isset($r['remind_at']) && $r['remind_at'] !== '' ? (string) $r['remind_at'] : null,
            'reminded_at' => isset($r['reminded_at']) && $r['reminded_at'] !== '' ? (string) $r['reminded_at'] : null,
        ];
    }
}
