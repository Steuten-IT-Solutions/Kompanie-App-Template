<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\PersonName;
use KompanieApp\Core\Storage\Sql\Connection;

/**
 * Hält die Kopie der Konten der verbundenen Webseite aktuell (Tabelle users, siehe LinkedUsers).
 *
 * Zugeordnet wird über external_id, die ID auf der Webseite; IDs der App und der Webseite müssen nicht gleich sein.
 */
final class WordPressSync
{
    private const NAME_MAX = 100;

    /** @param \Closure(string): bool $roleExists gibt es die Rolle in der App? */
    public function __construct(
        private readonly Connection $db,
        private readonly \Closure $roleExists,
    ) {
    }

    /**
     * Konto anlegen oder angleichen.
     *
     * @param array<mixed> $account id, login, email, name, first_name, last_name, admin, rights, registered; app_role gilt nur
     *        beim ersten Mal (Rolle aus dem früheren Plugin), danach führt die App die Rolle
     * @return int|null ID in der App; null, wenn die Angaben ungültig sind oder zu einem anderen Konto gehören
     */
    public function store(array $account): ?int
    {
        $external = $account['id'] ?? null;
        $login = self::text($account, 'login', 60);
        if (!is_int($external) || $external <= 0 || $login === '') {
            return null;
        }
        return $this->db->transaction(function () use ($account, $external, $login): ?int {
            $email = self::text($account, 'email', 191);
            $row = $this->match($external, $login, $email);
            $other = $this->db->selectOne('SELECT id FROM {users} WHERE LOWER(login) = LOWER(?)', [$login]);
            if ($other !== null && (int) $other['id'] !== (int) ($row['id'] ?? 0)) {
                error_log('Kompanie-App: Konto ' . $external . ' der Webseite nicht übernommen: Der Benutzername gehört in der App zu Konto ' . $other['id'] . '.');
                return null;
            }
            $name = self::text($account, 'name', self::NAME_MAX);
            $first = self::text($account, 'first_name', self::NAME_MAX);
            $last = self::text($account, 'last_name', self::NAME_MAX);
            if ($first === '' && $last === '') {
                [$first, $last] = PersonName::split($name !== '' ? $name : $login);
            }
            $values = [
                'login' => $login,
                'email' => $email,
                'name' => $name !== '' ? $name : $login,
                'first_name' => $first,
                'last_name' => $last,
                'external_id' => $external,
                'external_rights' => self::rights($account['rights'] ?? null),
            ] + $this->level($row, ($account['admin'] ?? false) === true, $account['app_role'] ?? null);
            if ($row !== null) {
                // Nur schreiben, was sich geändert hat: Ein Abgleich aller Konten ändert meist nichts.
                $changed = array_filter($values, static fn (int|string $v, string $k): bool => (string) ($row[$k] ?? '') !== (string) $v, ARRAY_FILTER_USE_BOTH);
                if ($changed !== []) {
                    $this->db->update('users', $changed + ['updated_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $row['id']]);
                }
                return (int) $row['id'];
            }
            $now = gmdate('Y-m-d H:i:s');
            $registered = self::text($account, 'registered', 19);
            return $this->db->insert('users', $values + [
                // Ein Passwort, das niemand kennt: Angemeldet wird auf der Webseite.
                'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'created_at' => preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d$/', $registered) === 1 ? $registered : $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function localId(int $external): ?int
    {
        $id = $this->db->scalar('SELECT id FROM {users} WHERE external_id = ?', [$external]);
        return $id === null || $id === false ? null : (int) $id;
    }

    /** Konto der Webseite endgültig gelöscht: Zeile entfernen (die Daten der Person löscht vorher App::userDeleted()). */
    public function forget(int $id): void
    {
        $this->db->execute('DELETE FROM {sessions} WHERE user_id = ?', [$id]);
        $this->db->execute('DELETE FROM {users} WHERE id = ?', [$id]);
    }

    /**
     * Zeile zum Konto der Webseite: über external_id, sonst ein noch nicht zugeordnetes Konto mit gleichem Benutzernamen und
     * gleicher E-Mail-Adresse. Eines von beiden allein genügt nicht: Es könnte eine andere Person sein.
     *
     * @return array<string, mixed>|null
     */
    private function match(int $external, string $login, string $email): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM {users} WHERE external_id = ?', [$external]);
        if ($row === null && $email !== '') {
            $row = $this->db->selectOne('SELECT * FROM {users} WHERE external_id IS NULL AND LOWER(login) = LOWER(?) AND LOWER(email) = LOWER(?)', [$login, $email]);
        }
        return $row;
    }

    /**
     * Wer Administrator der Webseite ist, ist Admin der App; die eigene Rolle in der App steht solange in external_level und
     * gilt wieder, sobald die Person dort kein Administrator mehr ist.
     *
     * @param array<string, mixed>|null $row
     * @return array{level: string, external_level: string}
     */
    private function level(?array $row, bool $admin, mixed $appRole): array
    {
        $level = $row !== null ? (string) $row['level'] : (is_string($appRole) && $appRole !== Roles::ADMIN && ($this->roleExists)($appRole) ? $appRole : Roles::GUEST);
        $under = $row !== null ? (string) $row['external_level'] : '';
        if ($admin) {
            return ['level' => Roles::ADMIN, 'external_level' => $level === Roles::ADMIN ? $under : $level];
        }
        if ($level === Roles::ADMIN) {
            return ['level' => $under !== '' && $under !== Roles::ADMIN ? $under : Roles::GUEST, 'external_level' => ''];
        }
        return ['level' => $level, 'external_level' => ''];
    }

    private static function rights(mixed $rights): string
    {
        $list = is_array($rights) ? array_values(array_unique(array_filter($rights, static fn (mixed $r): bool => is_string($r) && preg_match('/^[a-z_]{1,40}$/', $r) === 1))) : [];
        sort($list);
        $list = array_slice($list, 0, 10);
        return $list === [] ? '' : (string) json_encode($list);
    }

    /** @param array<mixed> $account */
    private static function text(array $account, string $key, int $max): string
    {
        $v = $account[$key] ?? '';
        return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
    }
}
