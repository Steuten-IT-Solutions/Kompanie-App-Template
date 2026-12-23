<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

use KompanieApp\Core\Auth\User;

/**
 * Anmeldung und Schutz vor Anfragen fremder Seiten (CSRF).
 * WordPress: Anmelde-Cookie und REST-Nonce. Standalone: eigene Sitzung.
 */
interface Authenticator
{
    /** 'form' (Anmeldeformular in der App) oder 'redirect' (Weiterleitung, z. B. wp-login.php). */
    public function mode(): string;

    public function loginUrl(): ?string;

    public function logoutUrl(): ?string;

    /** Name des Headers, in dem die App das CSRF-Token schickt. */
    public function csrfHeader(): string;

    /** Leer für Gäste ohne Anmeldung. */
    public function csrfToken(): string;

    /**
     * Bis wann (Unix-Zeit, Sekunden) das Token von csrfToken() sicher gilt; null, wenn es mit der Sitzung gilt (oder für
     * Gäste). Die App holt danach vorab ein neues, statt mit dem alten abgelehnt zu werden (WordPress: Nonce).
     */
    public function csrfExpiresAt(): ?int;

    /**
     * Kennung der aktuellen Anmeldung (Sitzung), die sich während der Sitzung nicht ändert; leer für Gäste.
     * Bindet z. B. die Anmeldung bei Google („Mit Google verbinden“) an die Sitzung, in der sie begonnen wurde.
     * Nur zum Vergleichen: Sie darf kein Geheimnis preisgeben (z. B. ein Hash des Sitzungsschlüssels).
     */
    public function sessionKey(): string;

    /**
     * Adresse, unter der die App ein neues CSRF-Token holt (GET, Antwort {token}).
     * Sie muss allein mit dem Sitzungs-Cookie funktionieren, auch wenn das alte Token abgelaufen ist.
     */
    public function csrfRefreshUrl(): string;

    /**
     * Meldet an und setzt die Sitzung.
     *
     * @param string $code Einmalcode oder Ersatzcode (SecondFactorService); leer, wenn noch keiner eingegeben ist
     * @throws \KompanieApp\Core\Http\ApiError bei falschen Daten oder zu vielen Versuchen; 403 second_factor_required, wenn
     *                                          das Passwort stimmt und noch der Code fehlt
     */
    public function login(string $username, string $password, bool $remember, string $code = ''): User;

    public function logout(): void;

    /** Nach einer Änderung von Passwort oder eigenem Benutzernamen: andere Sitzungen beenden, diese Sitzung erneuern. */
    public function afterPasswordChange(int $userId): void;

    /**
     * Nach „Passwort vergessen“ (neues Passwort mit dem Link aus der Mail): Die Sperre wegen falscher Versuche dieses Geräts
     * mit diesem Konto aufheben, damit sich die Person gleich anmelden kann. Meldet nicht an.
     */
    public function afterPasswordReset(int $userId): void;

    /** Angemeldete Geräte; null, wenn die Umgebung ihre Sitzungen selbst verwaltet (WordPress). */
    public function devices(): ?DeviceSessions;
}
