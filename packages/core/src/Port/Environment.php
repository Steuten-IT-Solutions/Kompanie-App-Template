<?php

declare(strict_types=1);

namespace KompanieApp\Core\Port;

/** Adressen und Eckdaten der Installation. */
interface Environment
{
    /** 'wordpress' oder 'standalone' */
    public function variant(): string;

    /** Version der Installation, z. B. 1.4.0.3 */
    public function version(): string;

    /** Basisadresse der API mit abschließendem /, z. B. https://example.org/wp-json/kompanie-app/v1/ */
    public function apiBase(): string;

    /** Adresse der App mit abschließendem / */
    public function appUrl(): string;

    /**
     * Adresse des Service Workers. Sein Bereich ist appUrl(); er muss deshalb unter dieser
     * Adresse liegen oder mit dem Header Service-Worker-Allowed ausgeliefert werden.
     */
    public function serviceWorkerUrl(): string;

    /**
     * Weiterleitungs-URI für „Mit Google verbinden“: Dorthin schickt Google den Admin nach der Anmeldung zurück. Sie muss
     * fest sein, weil der Admin sie genau so im OAuth-Client bei Google einträgt.
     */
    public function googleRedirectUri(): string;

    /** Startseite der Webseite, falls es eine gibt. */
    public function siteUrl(): ?string;

    /** Adresse, über die ein geschütztes oder noch nicht erzeugtes Galeriebild ausgeliefert wird. */
    public function photoUrl(int $id, string $size): string;

    /**
     * Adresse, über die ein Dokument nach Prüfung der Anmeldung ausgeliefert wird (Issue #2). Liegt im Bereich des
     * Service Workers; die Fassung (?v=…) gehört dazu, damit eine neue Fassung eine neue Adresse hat.
     */
    public function documentUrl(int $id, string $version): string;

    /**
     * Adresse eines Abzeichens (Issue #17), ausgeliefert nach Prüfung der Anmeldung: <App>/abzeichen/<id>?v=…&s=…
     * Liegt im Bereich des Service Workers; die Fassung (v) wechselt mit jedem Hochladen, s ist die Größe
     * (64, 128 oder 256 Pixel; bei SVG dieselbe Datei).
     */
    public function badgeUrl(int $rankId, string $version, int $size): string;

    /**
     * Adresse des Fotos eines Mitglieds, ausgeliefert nach Prüfung der Anmeldung: <App>/mitgliedsfoto/<id>?v=…&s=…
     * Die Fassung (v) wechselt mit jedem Hochladen, s ist die Größe (128 oder 480 Pixel).
     */
    public function memberPhotoUrl(int $userId, string $version, int $size): string;

    /**
     * Adresse eines Bilds in formatiertem Inhalt (Issue #172: Signaturen, Schwarzes Brett), ausgeliefert nach Prüfung
     * der Anmeldung und der Rechte: <App>/bild/<Kennung>. Eine Kennung hat immer denselben Inhalt.
     */
    public function richImageUrl(string $uid): string;

    /**
     * Adresse eines Dateianhangs (Schwarzes Brett, E-Mails aus der Verwaltung), ausgeliefert nach Prüfung der Anmeldung
     * und der Rechte, immer als Download: <App>/anhang/<Kennung>. Eine Kennung hat immer denselben Inhalt.
     */
    public function attachmentUrl(string $uid): string;

    /**
     * Adresse eines Anhangs an einem Termin des internen Kalenders (Datei aus Google Drive, EventAttachmentService),
     * ausgeliefert nach Prüfung der Anmeldung und des Rechts calendar: <App>/terminanhang/<Termin>/<Datei>.
     */
    public function eventAttachmentUrl(string $eventId, string $fileId): string;

    /**
     * Adresse des Logos eines Sponsors (Issue #279), ausgeliefert nach Prüfung der Rechte (view_sponsors, ohne Anmeldung
     * die von Gast): <App>/sponsorlogo/<id>?v=<Fassung>. Die Adresse wechselt mit jedem Logo.
     */
    public function sponsorLogoUrl(int $id, string $version): string;

    /**
     * Adresse des Logos einer Kompanie (Issue #280), ausgeliefert nach Prüfung der Rechte (view_companies, ohne Anmeldung
     * die von Gast): <App>/kompanielogo/<id>?v=<Fassung>. Die Adresse wechselt mit jedem Logo.
     */
    public function companyLogoUrl(int $id, string $version): string;

    /**
     * Adresse eines Bildes aus dem eigenen Logo der Installation (Domain\BrandingService): <App>/marke/<Name>?v=<Fassung>.
     * Für alle erreichbar, auch ohne Anmeldung.
     */
    public function brandImageUrl(string $name, string $version): string;

    /** Adresse zum Herunterladen der Datensicherung (nur Admins, Domain\BackupDownload): <App>/sicherung. */
    public function backupUrl(): string;

    /**
     * Adresse, unter der der Browser die Daten der App auf dem Gerät zurücksetzt (Cookies, Speicher, Service Worker):
     * <App>/zuruecksetzen. Die App ruft sie, wenn die Anmeldung auf dem Gerät nicht ankommt (loginRepair.ts).
     */
    public function resetUrl(): string;

    /**
     * Adresse des persönlichen Kalender-Abos (Domain\CalendarFeedService), abrufbar ohne Anmeldung, nur mit dem geheimen
     * Token: <App>/kalender/<Token>.ics. Kalender-Apps (Google, Apple, Outlook) holen sie regelmäßig neu.
     */
    public function calendarFeedUrl(string $token): string;
}
