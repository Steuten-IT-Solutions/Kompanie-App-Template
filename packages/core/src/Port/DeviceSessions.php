<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

/** Geräte, auf denen eine Person angemeldet ist (Meins → Konto → Angemeldete Geräte). Nur mit eigener Sitzungsverwaltung. */
interface DeviceSessions
{
    /**
     * Gültige Anmeldungen, zuletzt benutzte zuerst. browser und system sind leer, solange sie unbekannt sind; Zeiten als
     * Unix-Zeit. Keine IP-Adressen und nie der Schlüssel der Sitzung.
     *
     * @return list<array{id: int, current: bool, browser: string, system: string, remember: bool, created_at: int, last_seen_at: int}>
     */
    public function of(int $userId): array;

    /** Ein Gerät abmelden; false, wenn es diese Anmeldung der Person nicht (mehr) gibt. */
    public function end(int $userId, int $sessionId): bool;

    /** Alle Geräte der Person außer dem aktuellen abmelden. @return int Anzahl */
    public function endOthers(int $userId): int;
}
