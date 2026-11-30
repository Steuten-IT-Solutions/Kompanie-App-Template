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
     * Zurücksetzen nur per POST von der eigenen Seite, nur ohne gültige Anmeldung und nur im Schritt „reset“ (beim
     * Schritt „hint“ hält die Adresse nur den Grund fest): Wer angemeldet ist, braucht es nicht, und eine fremde Seite kann
     * so niemanden abmelden (der Browser nennt die Herkunft in Sec-Fetch-Site).
     */
    public static function allowed(string $method, ?string $fetchSite, bool $loggedIn, string $step = 'reset'): bool
    {
        return $step === 'reset' && !$loggedIn && self::fromOwnPage($method, $fetchSite);
    }

    /** POST von der eigenen Seite (ältere Browser ohne Sec-Fetch-Site zählen dazu): Nur dann zählt die Meldung. */
    public static function fromOwnPage(string $method, ?string $fetchSite): bool
    {
        if (strtoupper($method) !== 'POST') {
            return false;
        }
        $site = strtolower(trim((string) $fetchSite));
        return $site === '' || $site === 'same-origin';
    }

    /**
     * Inhalt der Anfrage (JSON der App): Schritt (Domain\LoginProblemLog::STEPS, ohne Angabe „reset“ wie bei der ersten
     * Fassung der App) und die Angaben vom Gerät, nur bekannte Felder mit passendem Typ.
     *
     * @return array{step: string, client: array<string, int|float|bool>}
     */
    public static function parse(string $raw): array
    {
        $in = json_decode($raw, true);
        $in = is_array($in) ? $in : [];
        $step = is_string($in['step'] ?? null) && in_array($in['step'], ['reset', 'hint'], true) ? $in['step'] : 'reset';
        $client = [];
        if (is_int($in['clientTime'] ?? null) || is_float($in['clientTime'] ?? null)) {
            $client['clientTime'] = $in['clientTime'];
        }
        foreach (['cookieEnabled', 'standalone', 'controlled'] as $key) {
            if (is_bool($in[$key] ?? null)) {
                $client[$key] = $in[$key];
            }
        }
        return ['step' => $step, 'client' => $client];
    }
}
