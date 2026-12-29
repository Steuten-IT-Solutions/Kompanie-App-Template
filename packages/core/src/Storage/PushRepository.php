<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Abos für Web Push (user_id 0 = Gast) und die Warteschlange für den Versand (Issue #19).
 *
 * @phpstan-type Subscription array{id: int, user_id: int, endpoint: string, p256dh: string, auth: string, types: list<string>, offered: list<string>|null, details: bool, updated_at: string,
 *     created_at: string, last_sent_at: string|null}
 * @phpstan-type QueueItem array{id: int, subscription_id: int, payload: string, urgency: string, ttl: int, attempts: int,
 *     created_at: string, endpoint: ?string, p256dh: ?string, auth: ?string, user_id: ?int, subscribed_at: ?string, last_sent_at: ?string, types: list<string>}
 */
final class PushRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return Subscription|null */
    public function byEndpoint(string $endpoint): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {push_subscriptions} WHERE endpoint_hash = ?', [hash('sha256', $endpoint)]);
        return $row === null ? null : self::format($row);
    }

    /** @return list<Subscription> älteste zuerst */
    public function forUser(int $userId): array
    {
        return array_map(self::format(...), array_values($this->db->select('SELECT * FROM {push_subscriptions} WHERE user_id = ? ORDER BY id ASC', [$userId])));
    }

    /**
     * Abos mehrerer Konten mit einer Abfrage.
     *
     * @param list<int> $userIds
     * @return array<int, list<Subscription>> Benutzer-ID => Abos, älteste zuerst
     */
    public function forUsers(array $userIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 500) as $chunk) {
            $rows = $this->db->select('SELECT * FROM {push_subscriptions} WHERE user_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') ORDER BY id ASC', $chunk);
            foreach ($rows as $row) {
                $sub = self::format($row);
                $out[$sub['user_id']][] = $sub;
            }
        }
        return $out;
    }

    /** @return list<Subscription> */
    public function all(): array
    {
        return array_map(self::format(...), array_values($this->db->select('SELECT * FROM {push_subscriptions} ORDER BY id ASC')));
    }

    public function countGuests(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM {push_subscriptions} WHERE user_id = 0');
    }

    /** @return array{devices: int, accounts: int, guests: int, queued: int} */
    public function counts(): array
    {
        return [
            'devices' => (int) $this->db->scalar('SELECT COUNT(*) FROM {push_subscriptions}'),
            'accounts' => (int) $this->db->scalar('SELECT COUNT(DISTINCT user_id) FROM {push_subscriptions} WHERE user_id > 0'),
            'guests' => $this->countGuests(),
            'queued' => (int) $this->db->scalar('SELECT COUNT(*) FROM {push_queue}'),
        ];
    }

    /**
     * @param list<string> $types
     * @param list<string>|null $offered Arten, die das Gerät angeboten bekam (null = unbekannt)
     */
    public function insert(int $userId, string $endpoint, string $p256dh, string $auth, array $types, bool $details, string $now, ?array $offered = null): int
    {
        return $this->db->insert('push_subscriptions', [
            'user_id' => $userId,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => $p256dh,
            'auth' => $auth,
            'types' => implode(',', $types),
            'offered' => $offered === null ? null : implode(',', $offered),
            'details' => $details ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array{user_id?: int, p256dh?: string, auth?: string, types?: list<string>, offered?: list<string>, details?: bool} $values */
    public function update(int $id, array $values, string $now): void
    {
        $row = ['updated_at' => $now];
        foreach ($values as $key => $value) {
            $row[$key] = match ($key) {
                'types', 'offered' => implode(',', (array) $value),
                'details' => $value ? 1 : 0,
                default => $value,
            };
        }
        $this->db->update('push_subscriptions', $row, ['id' => $id]);
    }

    /**
     * Arten und angebotene Arten ändern, ohne updated_at (das zählt als „zuletzt genutzt“, z. B. für den Verfall der
     * Gast-Abos).
     *
     * @param list<string> $types
     * @param list<string> $offered
     */
    public function setTypes(int $id, array $types, array $offered): void
    {
        $this->db->update('push_subscriptions', ['types' => implode(',', $types), 'offered' => implode(',', $offered)], ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM {push_queue} WHERE subscription_id = ?', [$id]);
        $this->db->execute('DELETE FROM {push_subscriptions} WHERE id = ?', [$id]);
    }

    public function deleteStaleGuests(string $before): int
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->db->select(
            'SELECT id FROM {push_subscriptions} WHERE user_id = 0 AND updated_at < ? AND (last_sent_at IS NULL OR last_sent_at < ?)',
            [$before, $before],
        ));
        foreach ($ids as $id) {
            $this->delete($id);
        }
        return count($ids);
    }

    public function clearQueueFor(int $subscriptionId): void
    {
        $this->db->execute('DELETE FROM {push_queue} WHERE subscription_id = ?', [$subscriptionId]);
    }

    /** @param list<int> $ids Abos, an die gerade zugestellt wurde (eine Abfrage für alle) */
    public function markSentMany(array $ids, string $now): void
    {
        foreach (array_chunk(array_values(array_unique($ids)), 200) as $chunk) {
            $this->db->execute('UPDATE {push_subscriptions} SET last_sent_at = ? WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', [$now, ...$chunk]);
        }
    }

    /**
     * Mehrere Nachrichten auf einmal einreihen (eine Abfrage statt einer je Abo).
     *
     * @param list<array{subscription_id: int, payload: string}> $items
     */
    public function enqueue(array $items, string $urgency, int $ttl, string $now): void
    {
        foreach (array_chunk($items, 200) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $item) {
                $values[] = '(?, ?, ?, ?, 0, ?, ?)';
                array_push($params, $item['subscription_id'], $item['payload'], $urgency, $ttl, $now, $now);
            }
            $this->db->execute(
                'INSERT INTO {push_queue} (subscription_id, payload, urgency, ttl, attempts, next_try, created_at) VALUES ' . implode(', ', $values),
                $params,
            );
        }
    }

    /**
     * Beansprucht fällige Nachrichten für diesen Lauf: Jede Zeile bekommt einzeln einen neuen Zeitpunkt (Sperre bis
     * $leaseUntil) und einen Versuch mehr. Nur Zeilen, bei denen das geklappt hat, gehören diesem Lauf; ein zweiter,
     * gleichzeitiger Lauf sendet sie also nicht noch einmal. Bricht der Lauf ab, sind sie nach der Sperre wieder fällig.
     *
     * @return list<QueueItem> älteste zuerst
     */
    public function claim(string $now, string $leaseUntil, int $limit): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->db->select(
            'SELECT id FROM {push_queue} WHERE next_try <= ? ORDER BY id ASC LIMIT ' . max(1, $limit),
            [$now],
        ));
        $won = [];
        foreach ($ids as $id) {
            if ($this->db->execute('UPDATE {push_queue} SET next_try = ?, attempts = attempts + 1 WHERE id = ? AND next_try <= ?', [$leaseUntil, $id, $now]) === 1) {
                $won[] = $id;
            }
        }
        if ($won === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT q.id, q.subscription_id, q.payload, q.urgency, q.ttl, q.attempts, q.created_at, s.endpoint, s.p256dh, s.auth,
                s.user_id, s.created_at AS subscribed_at, s.last_sent_at, s.types
             FROM {push_queue} q LEFT JOIN {push_subscriptions} s ON s.id = q.subscription_id
             WHERE q.id IN (' . implode(', ', array_fill(0, count($won), '?')) . ') ORDER BY q.id ASC',
            $won,
        );
        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'subscription_id' => (int) $r['subscription_id'],
            'payload' => (string) $r['payload'],
            'urgency' => (string) $r['urgency'],
            'ttl' => (int) $r['ttl'],
            'attempts' => (int) $r['attempts'],
            'created_at' => (string) $r['created_at'],
            'endpoint' => isset($r['endpoint']) ? (string) $r['endpoint'] : null,
            'p256dh' => isset($r['p256dh']) ? (string) $r['p256dh'] : null,
            'auth' => isset($r['auth']) ? (string) $r['auth'] : null,
            'user_id' => isset($r['user_id']) ? (int) $r['user_id'] : null,
            'subscribed_at' => isset($r['subscribed_at']) ? (string) $r['subscribed_at'] : null,
            'last_sent_at' => isset($r['last_sent_at']) ? (string) $r['last_sent_at'] : null,
            'types' => isset($r['types']) && $r['types'] !== '' ? explode(',', (string) $r['types']) : [],
        ], $rows));
    }

    public function clearQueue(): void
    {
        $this->db->execute('DELETE FROM {push_queue}');
    }

    /** @param list<int> $ids */
    public function dequeue(array $ids): void
    {
        foreach (array_chunk($ids, 200) as $chunk) {
            $this->db->execute('DELETE FROM {push_queue} WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk);
        }
    }

    public function retry(int $id, string $nextTry): void
    {
        $this->db->execute('UPDATE {push_queue} SET next_try = ? WHERE id = ?', [$nextTry, $id]);
    }

    public function nextDue(): ?string
    {
        $next = $this->db->scalar('SELECT MIN(next_try) FROM {push_queue}');
        return is_string($next) && $next !== '' ? $next : null;
    }

    /**
     * @param array<string, mixed> $r
     * @return Subscription
     */
    private static function format(array $r): array
    {
        $types = (string) ($r['types'] ?? '');
        $offered = isset($r['offered']) ? (string) $r['offered'] : null;
        return [
            'id' => (int) $r['id'],
            'user_id' => (int) $r['user_id'],
            'endpoint' => (string) $r['endpoint'],
            'p256dh' => (string) $r['p256dh'],
            'auth' => (string) $r['auth'],
            'types' => $types === '' ? [] : explode(',', $types),
            'offered' => $offered === null ? null : ($offered === '' ? [] : explode(',', $offered)),
            'details' => (bool) $r['details'],
            'updated_at' => (string) ($r['updated_at'] ?? ''),
            'created_at' => (string) ($r['created_at'] ?? ''),
            'last_sent_at' => isset($r['last_sent_at']) && $r['last_sent_at'] !== '' ? (string) $r['last_sent_at'] : null,
        ];
    }
}
