<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Anfragen an die App im Namen des angemeldeten Benutzers (Einstellungsseite, Benutzerprofil). Die App prüft dessen Rechte
 * und trägt Änderungen unter seinem Namen ins Änderungsprotokoll ein; welche Adressen erlaubt sind, legt sie fest.
 */
final class Api
{
    /**
     * @param array<string, mixed> $body
     * @param int|null $target Benutzer, den die Anfrage betrifft ({target} im Pfad)
     * @return array<mixed>
     * @throws \RuntimeException mit der Meldung der App
     */
    public static function call(string $method, string $path, array $body = [], ?int $target = null, int $timeout = 15): array
    {
        $answer = Link::call('api', ['account' => get_current_user_id(), 'method' => $method, 'path' => $path, 'body' => (object) $body, 'target' => $target], $timeout);
        $data = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        if ((int) ($answer['status'] ?? 500) >= 400) {
            throw new \RuntimeException(is_string($data['message'] ?? null) ? $data['message'] : 'Die App hat die Änderung abgelehnt.');
        }
        return $data;
    }
}
