<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

/**
 * Verbindung der App mit einer WordPress-Webseite über das Plugin „Kompanie-Verbindung“ (ADR 0010): Die Webseite führt dann
 * Anmeldung und Konten. Nur die eigenständige Version hat eine; das bisherige WordPress-Plugin ist selbst Teil der Webseite.
 */
interface SiteLink
{
    /**
     * - available: lässt sich die App verbinden? Eine Testkopie nicht.
     * - connected, site, since: verbunden mit welcher Webseite und seit wann (Unix-Zeit)
     * - plugin: Adresse zum Herunterladen des Plugins; null, wenn es im Paket fehlt (Entwicklung)
     *
     * @return array{available: bool, connected: bool, site: string|null, since: int|null, plugin: string|null}
     */
    public function status(): array;

    /**
     * Code, mit dem sich das Plugin verbindet; ein neuer macht den vorigen ungültig.
     *
     * @return array{code: string, expires: int} expires: Unix-Zeit
     * @throws \DomainException mit einer Meldung für Menschen, wenn sich diese App nicht verbinden lässt
     */
    public function createCode(): array;

    /** Verbindung lösen: Die App meldet wieder selbst an, die Konten bleiben. */
    public function disconnect(): void;

    /** Anfragen-Protokoll: Die Webseite soll ihre Anfragen bis $until (Unix-Zeit, 0: nicht mehr) mitschreiben. Ist sie nicht erreichbar, bleibt es dabei. */
    public function recordRequests(int $until): void;

    /**
     * Anfragen, die die Webseite seit dem letzten Abholen notiert hat (leer ohne Verbindung).
     *
     * @return list<array{at: float, kind: string, method: string, uri: string, ms: int, status: int, auth: bool, agent: string, ip: string, hooks: array<string, int>}>
     */
    public function takeRequests(): array;
}
