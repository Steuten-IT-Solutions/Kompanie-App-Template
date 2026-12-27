<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\PersonName;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\UserDirectory;

/**
 * Benutzerverzeichnis bei einer Verbindung mit WordPress (WordPressLink): Name, Benutzername, E-Mail-Adresse und Passwort
 * führt die Webseite, die Rolle in der App die App. Gelesen wird aus der Tabelle users (Kopie, die WordPressSync aktuell
 * hält); jede Änderung geht erst an die Webseite und nur nach deren Zusage in die Kopie.
 *
 * Ohne Verbindung ist das Verhalten genau das von PdoUsers.
 */
final class LinkedUsers implements UserDirectory
{
    /** @param \Closure(): ?User $actor wer gerade handelt (angemeldet), sonst null (Hintergrundaufgabe, Kommandozeile) */
    public function __construct(
        private readonly PdoUsers $local,
        private readonly WordPressLink $link,
        private readonly WordPressSync $sync,
        private readonly \Closure $actor,
    ) {
    }

    public function find(int $id): ?User
    {
        return $this->local->find($id);
    }

    public function findMany(array $ids): array
    {
        return $this->local->findMany($ids);
    }

    public function list(bool $includeGuests): array
    {
        return $this->local->list($includeGuests);
    }

    public function emails(array $ids): array
    {
        return $this->local->emails($ids);
    }

    public function create(string $firstName, string $lastName, string $login, string $email, string $password, string $role = Roles::MEMBER): int
    {
        return $this->link->active()
            ? $this->createLinked($firstName, $lastName, $login, $email, ['password' => $password], $role)
            : $this->local->create($firstName, $lastName, $login, $email, $password, $role);
    }

    public function createWithPasswordHash(string $firstName, string $lastName, string $login, string $email, string $passwordHash, string $role = Roles::MEMBER): int
    {
        self::checkHash($passwordHash);
        return $this->link->active()
            ? $this->createLinked($firstName, $lastName, $login, $email, ['password_hash' => $passwordHash], $role)
            : $this->local->createWithPasswordHash($firstName, $lastName, $login, $email, $passwordHash, $role);
    }

    /** @param array{password?: string, password_hash?: string} $secret */
    private function createLinked(string $firstName, string $lastName, string $login, string $email, array $secret, string $role): int
    {
        $answer = $this->link->call('account_create', [
            'login' => $login,
            'email' => $email,
            'name' => PersonName::join($firstName, $lastName),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'role' => $role,
        ] + $secret + $this->context(Capability::CreateUsers));
        $account = is_array($answer['account'] ?? null) ? $answer['account'] : [];
        // Die Rolle hat die App gerade bestimmt; app_role der Webseite gilt nur für Konten, die von dort kommen.
        $id = $this->sync->store(['app_role' => $role] + $account);
        if ($id === null) {
            throw new \DomainException(I18n::t('Das Konto ist auf der Webseite angelegt, ließ sich aber nicht in die App übernehmen. Bitte im Plugin „Kompanie-Verbindung“ die Konten abgleichen.'));
        }
        return $id;
    }

    public function canAssignAdmin(): bool
    {
        // Admin ist bei einer Verbindung, wer Administrator der Webseite ist.
        return !$this->link->active();
    }

    public function setRole(int $id, string $role): void
    {
        $external = $this->external($id);
        if ($external !== null) {
            $this->refuseAdmin($id, $role);
            $this->link->call('account_role', ['id' => $external, 'role' => $role] + $this->context(Capability::PromoteUsers));
        }
        $this->local->setRole($id, $role);
    }

    public function countAdmins(): int
    {
        return $this->local->countAdmins();
    }

    public function verifyPassword(int $id, string $password): bool
    {
        $external = $this->external($id);
        if ($external === null) {
            return $this->local->verifyPassword($id, $password);
        }
        try {
            return ($this->link->call('password_verify', ['id' => $external, 'password' => $password])['valid'] ?? false) === true;
        } catch (\DomainException $e) {
            // Nicht „falsches Passwort“ melden, wenn die Webseite gar nicht prüfen konnte.
            throw new ApiError(503, 'website_unavailable', $e->getMessage());
        }
    }

    public function setPassword(int $id, string $password): void
    {
        $external = $this->external($id);
        if ($external === null) {
            $this->local->setPassword($id, $password);
            return;
        }
        $this->link->call('account_password', ['id' => $external, 'password' => $password] + $this->context(Capability::CreateUsers));
        $this->local->endSessions($id);
    }

    public function setPasswordHash(int $id, string $passwordHash): void
    {
        self::checkHash($passwordHash);
        $external = $this->external($id);
        if ($external === null) {
            $this->local->setPasswordHash($id, $passwordHash);
            return;
        }
        $this->link->call('account_password', ['id' => $external, 'password_hash' => $passwordHash] + $this->context(Capability::CreateUsers));
        $this->local->endSessions($id);
    }

    public function idsForLogin(string $loginOrEmail): array
    {
        return $this->local->idsForLogin($loginOrEmail);
    }

    public function loginExists(string $login): bool
    {
        return $this->local->loginExists($login);
    }

    public function emailExists(string $email): bool
    {
        return $this->local->emailExists($email);
    }

    public function profile(int $id): ?array
    {
        return $this->local->profile($id);
    }

    public function canChangeLogin(): bool
    {
        return true;
    }

    public function updateProfile(int $id, string $firstName, string $lastName, string $email, ?string $login): void
    {
        $external = $this->external($id);
        if ($external !== null) {
            $this->link->call('account_update', [
                'id' => $external,
                'name' => PersonName::join($firstName, $lastName),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'login' => $login,
            ] + $this->context(Capability::CreateUsers));
        }
        $this->local->updateProfile($id, $firstName, $lastName, $email, $login);
    }

    /** Der Benutzer der Webseite bleibt (er kann Beiträge haben); in der App wird daraus ein Gast ohne Daten. */
    public function removeAccount(int $id): void
    {
        $external = $this->external($id);
        if ($external === null) {
            $this->local->removeAccount($id);
            return;
        }
        $this->refuseAdmin($id, Roles::GUEST);
        $this->link->call('account_leave', ['id' => $external, 'remove' => true] + $this->context(Capability::CreateUsers));
        $this->local->deactivate($id);
    }

    public function deactivate(int $id): void
    {
        $external = $this->external($id);
        if ($external !== null) {
            $this->refuseAdmin($id, Roles::GUEST);
            $this->link->call('account_leave', ['id' => $external, 'remove' => false] + $this->context(Capability::CreateUsers, Capability::ManageFormer));
        }
        $this->local->deactivate($id);
    }

    public function accountData(int $id): array
    {
        return $this->local->accountData($id);
    }

    public function forgetLogin(int $id): void
    {
        $external = $this->external($id);
        if ($external === null) {
            $this->local->forgetLogin($id);
            return;
        }
        // Benutzername und E-Mail-Adresse gehören der Webseite: nur überall abmelden.
        try {
            $this->link->call('sessions_end', ['id' => $external]);
        } catch (\DomainException $e) {
            throw new ApiError(503, 'website_unavailable', $e->getMessage());
        }
        $this->local->endSessions($id);
    }

    public function reactivate(int $id, string $role): void
    {
        $external = $this->external($id);
        if ($external !== null) {
            $this->refuseAdmin($id, $role);
            $this->link->call('account_return', ['id' => $external, 'role' => $role] + $this->context(Capability::CreateUsers, Capability::ManageFormer));
        }
        $this->local->reactivate($id, $role);
    }

    /** ID auf der Webseite; null ohne Verbindung oder für ein Konto, das es nur in der App gibt. */
    private function external(int $id): ?int
    {
        return $this->link->active() ? $this->local->externalId($id) : null;
    }

    private function refuseAdmin(int $id, string $role): void
    {
        if ($role === Roles::ADMIN || $this->local->find($id)?->isAdmin() === true) {
            throw new \DomainException(I18n::t('Administratoren werden im WordPress-Backend verwaltet.'));
        }
    }

    /**
     * Wer handelt und ob die Person das Recht in der App hat. Die Webseite prüft damit selbst, ob die Änderung erlaubt ist:
     * Benutzer der Webseite (z. B. Redakteure) ändert nur, wer es auch dort darf.
     *
     * @return array{actor: int|null, system: bool, app_right: bool}
     */
    private function context(Capability ...$rights): array
    {
        $user = ($this->actor)();
        return [
            'actor' => $user !== null ? $this->local->externalId($user->id) : null,
            'system' => $user === null,
            'app_right' => $user !== null && array_filter($rights, static fn (Capability $c): bool => $user->can($c)) !== [],
        ];
    }

    private static function checkHash(string $hash): void
    {
        if (password_get_info($hash)['algo'] === null) {
            throw new \DomainException(I18n::t('Ungültiger Passwort-Hash.'));
        }
    }
}
