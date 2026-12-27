<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\RoleService;
use KompanieApp\Core\I18n\I18n;

/**
 * Konten aus einer Sicherung des WordPress-Plugins (accounts) als Zeilen der Tabelle users.
 *
 * Die IDs bleiben, weil alle Daten der Sicherung auf sie verweisen. Die Rolle in der App ergibt sich wie im Plugin:
 * WordPress-Administrator → Admin, sonst die gespeicherte Rolle in der App, sonst die frühere WordPress-Rolle der App,
 * sonst Gast. Auch Benutzer der Webseite ohne Rolle in der App kommen mit (als Gast), damit sie sich weiter anmelden können.
 */
final class WordPressAccounts
{
    /** Frühere WordPress-Rollen der App (vor den Rollen in der App), die höchste zuerst. */
    private const LEGACY_ROLES = ['kompanie_manager' => Roles::MANAGER, 'kompanie_organizer' => Roles::ORGANIZER, 'kompanie_member' => Roles::MEMBER];
    private const NAME_MAX = 100;

    /**
     * @param array<mixed> $data geprüfte Sicherung (Backup::parse)
     * @return list<array<string, int|string|null>>
     * @throws \RuntimeException wenn die Konten fehlen oder beschädigt sind
     */
    public static function toUsers(array $data): array
    {
        $accounts = $data['accounts'] ?? null;
        if ($accounts === null) {
            throw new \RuntimeException(I18n::t('Die Sicherung enthält keine Konten. Bitte das WordPress-Plugin aktualisieren und dort eine neue Sicherung erstellen.'));
        }
        $broken = new \RuntimeException(I18n::t('Die Sicherung ist beschädigt (Konten).'));
        if (!is_array($accounts)) {
            throw $broken;
        }
        $roles = is_array($data['settings'] ?? null) ? ($data['settings'][RoleService::SETTING] ?? null) : null;
        $now = gmdate('Y-m-d H:i:s');
        $users = [];
        $logins = [];
        foreach ($accounts as $a) {
            if (!is_array($a) || !is_int($a['id'] ?? null) || $a['id'] <= 0 || isset($users[$a['id']])) {
                throw $broken;
            }
            $text = [];
            foreach (['login', 'pass', 'email', 'display_name', 'first_name', 'last_name', 'registered'] as $key) {
                $value = $a[$key] ?? '';
                if (!is_string($value)) {
                    throw $broken;
                }
                $text[$key] = $value;
            }
            $login = mb_strtolower($text['login']);
            if (trim($login) === '' || isset($logins[$login]) || $text['pass'] === '') {
                throw $broken;
            }
            $logins[$login] = true;
            $registered = preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d$/', $text['registered']) === 1 ? $text['registered'] : $now;
            $users[$a['id']] = [
                'id' => $a['id'],
                'login' => $text['login'],
                'email' => $text['email'],
                'name' => mb_substr($text['display_name'] !== '' ? $text['display_name'] : $text['login'], 0, self::NAME_MAX),
                'first_name' => mb_substr(trim($text['first_name']), 0, self::NAME_MAX),
                'last_name' => mb_substr(trim($text['last_name']), 0, self::NAME_MAX),
                'password_hash' => $text['pass'],
                'level' => self::role($a, is_array($roles) ? $roles : []),
                'created_at' => $registered,
                'updated_at' => $now,
                'last_login_at' => null,
                // Für eine spätere Verbindung mit derselben Webseite (WordPressLink)
                'external_id' => $a['id'],
            ];
        }
        return array_values($users);
    }

    /**
     * @param array<mixed> $account
     * @param array<mixed> $roles Rollen der App aus den Einstellungen der Sicherung
     */
    private static function role(array $account, array $roles): string
    {
        $wpRoles = is_array($account['roles'] ?? null) ? $account['roles'] : [];
        if (in_array('administrator', $wpRoles, true)) {
            return Roles::ADMIN;
        }
        $role = $account['app_role'] ?? null;
        // Admin nur über WordPress, nie über die gespeicherte Rolle (wie im Plugin).
        if (is_string($role) && $role !== '' && $role !== Roles::ADMIN && strlen($role) <= Roles::KEY_MAX) {
            return $role;
        }
        foreach (self::LEGACY_ROLES as $wpRole => $legacy) {
            if (in_array($wpRole, $wpRoles, true)) {
                // Gibt es die frühere Rolle hier nicht (mehr), gilt sie als Mitglied statt ganz ohne Rechte.
                return isset($roles[$legacy]) || in_array($legacy, array_column($roles, 'key'), true) ? $legacy : Roles::MEMBER;
            }
        }
        return Roles::GUEST;
    }
}
