<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Auth\User;

/**
 * Benutzerkonten. WordPress: WP-Benutzer und -Rollen. Standalone: eigene Tabelle.
 *
 * Fehler, die die App anzeigen soll (z. B. Admin in WordPress nicht änderbar),
 * werden als \DomainException mit einer für Menschen lesbaren Meldung geworfen.
 */
interface UserDirectory
{
    public function find(int $id): ?User;

    /**
     * Mehrere Konten auf einmal, für Listen (Namen, Empfänger, Prüfung ausgewählter Mitglieder): eine feste Zahl von
     * Abfragen statt einer je Konto. Gleiche Regeln wie find(); unbekannte IDs fehlen im Ergebnis.
     *
     * @param array<int> $ids
     * @return array<int, User> ID => Benutzer
     */
    public function findMany(array $ids): array;

    /**
     * Nach Anzeigename sortiert.
     *
     * @param bool $includeGuests auch Konten ohne Rolle in der App
     * @return User[]
     */
    public function list(bool $includeGuests): array;

    /**
     * Hinterlegte Mailadressen (Issue #172, Mailversand); Konten ohne Adresse fehlen oder haben ''.
     *
     * @param int[] $ids
     * @return array<int, string> ID => Adresse
     */
    public function emails(array $ids): array;

    /**
     * Legt ein Konto als Mitglied oder als Anwärter (Auth\Roles) an und gibt seine ID zurück. Anzeigename ist
     * „Vorname Nachname“ (Domain\PersonName::join).
     */
    public function create(string $firstName, string $lastName, string $login, string $email, string $password, string $role = Roles::MEMBER): int;

    /**
     * Wie create(), aber mit einem schon berechneten Passwort-Hash (password_hash mit PASSWORD_DEFAULT) statt des
     * Passworts: für die Selbstregistrierung (Domain\RegistrationService), bei der die Person ihr Passwort schon im
     * Antrag festlegt und der Kern nur den Hash aufbewahrt.
     */
    public function createWithPasswordHash(string $firstName, string $lastName, string $login, string $email, string $passwordHash, string $role = Roles::MEMBER): int;

    /** Ob in dieser Umgebung Admins in der App ernannt werden können (nur Standalone). */
    public function canAssignAdmin(): bool;

    /**
     * Rolle setzen (Schlüssel aus Domain\RoleService; geprüft hat der Kern).
     *
     * @throws \DomainException wenn die Rolle so nicht gesetzt werden kann
     */
    public function setRole(int $id, string $role): void;

    public function countAdmins(): int;

    public function verifyPassword(int $id, string $password): bool;

    /** Setzt ein neues Passwort und meldet alle Sitzungen des Benutzers ab. */
    public function setPassword(int $id, string $password): void;

    /**
     * Setzt ein Passwort als fertigen Hash (password_hash, z. B. aus einer freigegebenen Selbstregistrierung) und meldet alle
     * Sitzungen des Benutzers ab.
     *
     * @throws \DomainException wenn es so nicht geht (z. B. fehlende Rechte in WordPress, ungültiger Hash)
     */
    public function setPasswordHash(int $id, string $passwordHash): void;

    /**
     * IDs der Konten zu einer Eingabe wie bei der Anmeldung: das mit diesem Benutzernamen, sonst alle mit dieser
     * E-Mail-Adresse (Groß- und Kleinschreibung egal); ohne stillgelegte Konten (deactivate).
     *
     * @return list<int>
     */
    public function idsForLogin(string $loginOrEmail): array;

    public function loginExists(string $login): bool;

    public function emailExists(string $email): bool;

    /**
     * Angaben zum Bearbeiten (Issue #24).
     *
     * @return array{name: string, first_name: string, last_name: string, login: string, email: string}|null
     */
    public function profile(int $id): ?array;

    /** Ob sich der Benutzername ändern lässt. */
    public function canChangeLogin(): bool;

    /**
     * Vor- und Nachname, E-Mail und (wo möglich) Benutzername ändern; geprüft hat der Kern. Ein neuer Benutzername
     * beendet alle Sitzungen des Kontos (wie setPassword()).
     *
     * @throws \DomainException wenn es so nicht geht
     */
    public function updateProfile(int $id, string $firstName, string $lastName, string $email, ?string $login): void;

    /**
     * Konto aus der App entfernen und alle Sitzungen beenden (Issue #24). Standalone: Das Konto wird gelöscht.
     * WordPress: Der Benutzer der Webseite bleibt, verliert aber seine Rolle in der App (wie ein Gast).
     *
     * @throws \DomainException wenn es so nicht geht
     */
    public function removeAccount(int $id): void;

    /**
     * Konto stilllegen (ehemaliges Mitglied): Rolle Gast in der App, alle Sitzungen beendet. Alle Daten bleiben. Standalone
     * sperrt zusätzlich die Anmeldung. WordPress: Der Benutzer der Webseite bleibt angemeldet und kann sich weiter auf der
     * Webseite anmelden, hat in der App aber keine Rolle mehr (wie ein Gast).
     *
     * @throws \DomainException wenn es so nicht geht (z. B. Administratoren bei WordPress)
     */
    public function deactivate(int $id): void;

    /**
     * Was der Adapter sonst zum Konto speichert, für die Auskunft (Art. 15 DSGVO): z. B. angelegt am, letzte Anmeldung,
     * Sitzungen (ohne Schlüssel). Name, Benutzername und E-Mail stehen schon in profile().
     *
     * @return array<string, mixed>
     */
    public function accountData(int $id): array;

    /**
     * Anmeldedaten eines stillgelegten Kontos vergessen (Aufbewahrungsfrist für Ehemalige): Der Name bleibt (Chronik).
     * Standalone: E-Mail-Adresse leer, Benutzername ersetzt, kein Passwort mehr, letzte Anmeldung vergessen, Sitzungen
     * beendet. WordPress: Der Benutzer der Webseite gehört WordPress (Anmeldung, E-Mail-Adresse) und bleibt; nur die
     * Sitzungen werden beendet.
     */
    public function forgetLogin(int $id): void;

    /**
     * Stillgelegtes Konto wieder aufnehmen: Grundrolle setzen (geprüft hat der Kern) und, wo gesperrt, die Anmeldung wieder
     * erlauben.
     *
     * @throws \DomainException wenn es so nicht geht
     */
    public function reactivate(int $id, string $role): void;
}
