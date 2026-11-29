<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http;

/**
 * Daten der App auf einem Gerät zurücksetzen (<App>/zuruecksetzen, beide Varianten).
 *
 * Wozu: Nach dem Umzug auf ein neues Handy (Daten samt installierter App kopiert) kam es vor, dass die Anmeldung auf
 * dem Gerät nicht ankam: Die Anmeldeseite meldet Erfolg, die App bleibt trotzdem ohne Anmeldung. Die App selbst
 * speichert keine Anmeldung; was sie stören kann, sind mitkopierte Cookies, Speicher und Service Worker, die nicht
 * zusammenpassen. Die App erkennt das (packages/frontend/src/loginRepair.ts) und ruft dann diese Adresse.
 *
 * Die Antwort trägt den Header Clear-Site-Data: Der Browser löscht damit für diese Seite Cookies (auch die, an die
 * JavaScript nicht herankommt), den Speicher und den Service Worker. Ein falsch gehendes Datum am Gerät oder gesperrte
 * Cookies behebt das nicht; dafür zeigt die App beim zweiten Fehlschlag einen Hinweis.
 */
final class DeviceReset
{
    /** Cookies, Zwischenspeicher und Speicher samt Service Worker (Werte in Anführungszeichen, wie gefordert). */
    public const HEADER_VALUE = '"cache", "cookies", "storage"';

    /**
     * Zurücksetzen nur per POST von der eigenen Seite und nur ohne gültige Anmeldung: Wer angemeldet ist, braucht es
     * nicht, und eine fremde Seite kann so niemanden abmelden (der Browser nennt die Herkunft in Sec-Fetch-Site).
     */
    public static function allowed(string $method, ?string $fetchSite, bool $loggedIn): bool
    {
        if (strtoupper($method) !== 'POST' || $loggedIn) {
            return false;
        }
        $site = strtolower(trim((string) $fetchSite));
        return $site === '' || $site === 'same-origin';
    }
}
