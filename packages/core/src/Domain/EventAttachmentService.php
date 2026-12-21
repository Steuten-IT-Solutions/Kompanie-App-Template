<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;

/**
 * Anhänge an Terminen des internen Kalenders, die in Google Kalender angehängt wurden (Dateien aus Google Drive).
 *
 * - CalendarService liest sie beim Abruf aus Google mit (Feld attachments); sie liegen im Zwischenspeicher des Kalenders.
 * - Sehen darf sie jeder, der den Termin sieht (Recht calendar); ein eigenes Recht gibt es nicht (Entscheidung 14.12.2026).
 * - Geöffnet werden sie über die App (Environment::eventAttachmentUrl): Der Server holt die Datei mit dem Google-Zugang
 *   aus Drive. So brauchen Mitglieder weder ein Google-Konto noch eine Freigabe in Drive. Ausgeliefert wird nur eine
 *   Datei, die gerade an einem Termin hängt, den die Person sieht; sonst ließe sich über die App jede Datei des
 *   verbundenen Drive abrufen.
 * - Google-eigene Dateien (Docs, Tabellen, Präsentationen, Zeichnungen, EXPORT_PDF) haben keine Datei zum Herunterladen;
 *   die App exportiert sie als PDF (Google: höchstens 10 MB) und meldet sie der App als application/pdf.
 * - Ohne Google-Zugang (API-Schlüssel), bei anderen Google-eigenen Dateien (z. B. Formulare), bei Anhängen fremder Dienste
 *   und bei Dateien über MAX_BYTES bleibt nur der Link zu Google (drive_url); dafür braucht es dann eine Freigabe in Drive.
 *
 * Dazu Dateien an Terminen, die in der App gepflegt werden (Wunsch 21.12.2026): an öffentlichen Terminen (manage_events)
 * und an denen des internen Kalenders mit der Quelle „app“ (manage_calendar). Hochgeladen wird wie am Schwarzen Brett
 * (AttachmentService, Besitzer OWNER_EVENT bzw. OWNER_CALENDAR); sehen darf sie, wer den Termin sieht, bei öffentlichen
 * Terminen also auch ohne Anmeldung (Entscheidung 21.12.2026). Die App zeigt sie in derselben Liste wie die aus Google,
 * davor die verknüpften Dokumente aus „Dokumente“ (EventDocumentService).
 */
final class EventAttachmentService
{
    /** Größte Datei, die die App aus Drive holt und ausliefert. */
    public const MAX_BYTES = DocumentService::MAX_BYTES;
    /** Typ Google-eigener Dateien (Docs, Tabellen, Präsentationen …); sie haben keine Datei zum Herunterladen. */
    public const GOOGLE_APPS_PREFIX = 'application/vnd.google-apps.';
    /** Google-eigene Dateien, die Google als PDF exportiert (Entscheidung 14.12.2026: als PDF zeigen). */
    public const EXPORT_PDF = [
        'application/vnd.google-apps.document',
        'application/vnd.google-apps.spreadsheet',
        'application/vnd.google-apps.presentation',
        'application/vnd.google-apps.drawing',
    ];
    /** Typen, die der Browser mit ihrem Typ bekommt; alles andere als Bytes (wie AttachmentService). */
    private const SAFE_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(private readonly App $app)
    {
    }

    /** Besitzer in attachments: öffentlicher Termin bzw. Termin des internen Kalenders in der App */
    public static function ownerType(bool $internal): string
    {
        return $internal ? AttachmentService::OWNER_CALENDAR : AttachmentService::OWNER_EVENT;
    }

    /**
     * Darf $viewer die Dateien dieses Termins der App sehen? Öffentliche: wer öffentliche Termine sieht (ohne Anmeldung
     * die Rechte von Gast); interne: wer den internen Kalender sieht, solange er in der App gepflegt wird.
     */
    public function canSeeAppEvent(?User $viewer, string $ownerType, int $eventId): bool
    {
        if ($ownerType === AttachmentService::OWNER_EVENT) {
            return $this->app->features()->enabled('events') && ($viewer ?? $this->app->anonymous())->can(Capability::ViewEvents)
                && $this->app->events()->get($eventId) !== null;
        }
        return $ownerType === AttachmentService::OWNER_CALENDAR && $viewer !== null && $this->app->features()->enabled('calendar')
            && $viewer->can(Capability::Calendar) && $this->app->calendar()->inApp() && $this->app->internalEvents()->get($eventId) !== null;
    }

    /**
     * Gewünschte Dateien (attachments: Kennungen aus POST /attachments) und Dokumente (documents: IDs aus „Dokumente“,
     * EventDocumentService) eines Termins der App prüfen; fehlt ein Feld, bleibt es, wie es ist (null). Vor dem Speichern
     * des Termins, damit ein ungültiger Eintrag nichts halb speichert.
     *
     * @param array<string, mixed> $body
     * @return array{files: list<array<string, mixed>>|null, documents: list<int>|null}
     */
    public function prepare(User $actor, array $body, bool $internal, ?int $eventId = null): array
    {
        return [
            'files' => array_key_exists('attachments', $body)
                ? $this->app->attachments()->resolve($actor, $body['attachments'] ?? [], self::ownerType($internal), $eventId)
                : null,
            'documents' => $this->app->eventDocuments()->resolve($actor, $body, $internal, $eventId),
        ];
    }

    /**
     * Nach dem Speichern: Dateien und Dokumente übernehmen und das gespeicherte Ergebnis mit ihnen zurückgeben.
     *
     * @param array{files: list<array<string, mixed>>|null, documents: list<int>|null} $prepared aus prepare()
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public function save(array $prepared, User $actor, array $event, bool $internal): array
    {
        if (isset($event['id'])) {
            if ($prepared['files'] !== null) {
                $this->app->attachments()->assign($prepared['files'], self::ownerType($internal), (int) $event['id']);
            }
            if ($prepared['documents'] !== null) {
                $this->app->eventDocuments()->assign($prepared['documents'], $actor, $internal, (int) $event['id']);
            }
        }
        return $this->withFiles([$event], $internal)[0];
    }

    /** Dateien und Verknüpfungen mit Dokumenten eines gelöschten Termins der App löschen. */
    public function deleteFiles(int $eventId, bool $internal): void
    {
        $this->app->attachments()->deleteOwners(self::ownerType($internal), [$eventId]);
        $this->app->eventDocuments()->deleteEvent($internal, $eventId);
    }

    /**
     * Termine der App mit ihren Dateien (files: uid, name, size, mime, url) und verknüpften Dokumenten (documents: wie in
     * „Dokumente“), für die öffentliche Liste und zum Bearbeiten.
     *
     * @param array<int, array<string, mixed>> $events Kennung als Zahl (EventService::format)
     * @return array<int, array<string, mixed>>
     */
    public function withFiles(array $events, bool $internal): array
    {
        $ids = array_values(array_filter(array_map(static fn (array $e): int => (int) ($e['id'] ?? 0), $events)));
        $files = $this->app->attachments()->many(self::ownerType($internal), $ids);
        $docs = $this->app->eventDocuments()->many(self::ownerType($internal), $ids);
        foreach ($events as &$e) {
            $e['files'] = array_map(fn (array $f): array => $this->app->attachments()->format($f), $files[(int) ($e['id'] ?? 0)] ?? []);
            $e['documents'] = $docs[(int) ($e['id'] ?? 0)] ?? [];
        }
        unset($e);
        return $events;
    }

    /** Holt die App Dateien selbst aus Drive? Nur über den Google-Zugang (OAuth oder Dienstkonto). */
    public function viaApp(): bool
    {
        return $this->app->calendar()->source() === 'google_connection';
    }

    /**
     * Anhänge der Termine für die App: title, mime, url (über die App, null = nur über Google) und drive_url.
     *
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    public function annotate(array $events): array
    {
        $events = $this->annotateAppFiles($events);
        $viaApp = null;
        foreach ($events as &$e) {
            if (!empty($e['app_files'])) {
                // Termin der App: Dateien schon fertig (annotateAppFiles)
                $e['attachments'] = $e['app_files'];
                unset($e['app_files']);
                continue;
            }
            unset($e['app_files']);
            if (!is_array($e['attachments'] ?? null) || $e['attachments'] === []) {
                unset($e['attachments']);
                continue;
            }
            $viaApp ??= $this->viaApp();
            $id = (string) $e['id'];
            $e['attachments'] = array_values(array_map(fn (array $a): array => [
                'title' => (string) $a['title'],
                // Als PDF exportierte Google-Dateien zeigt die App wie PDFs an.
                'mime' => $viaApp && self::exported($a) ? 'application/pdf' : (string) $a['mime'],
                'url' => $viaApp && self::fetchable($a) ? $this->app->env->eventAttachmentUrl($id, (string) $a['file_id']) : null,
                'drive_url' => (string) $a['url'],
            ], $e['attachments']));
        }
        unset($e);
        return $events;
    }

    /**
     * Quelle „app“: Dateien der Termine (Kennung APP_ID_PREFIX + Zahl) in der Form der Google-Anhänge (title, mime, url,
     * drive_url null) dazu, mit size.
     *
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    private function annotateAppFiles(array $events): array
    {
        if (!$this->app->calendar()->inApp()) {
            return $events;
        }
        $ids = [];
        foreach ($events as $e) {
            $id = (string) ($e['id'] ?? '');
            if (preg_match('/^' . CalendarService::APP_ID_PREFIX . '(\d+)$/', $id, $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }
        if ($ids === []) {
            return $events;
        }
        $files = $this->app->attachments()->many(AttachmentService::OWNER_CALENDAR, $ids);
        $docs = $this->app->eventDocuments()->many(AttachmentService::OWNER_CALENDAR, $ids);
        foreach ($events as &$e) {
            if (!str_starts_with((string) ($e['id'] ?? ''), CalendarService::APP_ID_PREFIX)) {
                continue;
            }
            $id = (int) substr((string) $e['id'], strlen(CalendarService::APP_ID_PREFIX));
            // Erst die verknüpften Dokumente, dann die hochgeladenen Dateien
            $list = [
                ...array_map(static fn (array $d): array => self::documentAsEventAttachment($d), $docs[$id] ?? []),
                ...array_map(fn (array $f): array => self::asEventAttachment($this->app->attachments()->format($f)), $files[$id] ?? []),
            ];
            if ($list !== []) {
                $e['app_files'] = $list;
            }
        }
        unset($e);
        return $events;
    }

    /**
     * Datei der App in der Form der Anhänge aus Google (die App zeigt beide gleich).
     *
     * @param array{uid: string, name: string, size: int, mime: string, url: string} $f
     * @return array<string, mixed>
     */
    public static function asEventAttachment(array $f): array
    {
        return ['title' => $f['name'], 'mime' => $f['mime'], 'url' => $f['url'], 'drive_url' => null, 'size' => $f['size']];
    }

    /**
     * Verknüpftes Dokument (DocumentService::format) in der Form der Anhänge aus Google.
     *
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    public static function documentAsEventAttachment(array $d): array
    {
        return ['title' => (string) $d['title'], 'mime' => (string) $d['mime'], 'url' => (string) $d['url'], 'drive_url' => null, 'size' => (int) $d['size'], 'document_id' => (int) $d['id']];
    }

    /**
     * Für die Auslieferung über eventAttachmentUrl(): Status, Header und (bei 200) write, das die Datei schreibt und die
     * temporäre Kopie löscht (beide Adapter gleich).
     *
     * @return array{status: int, headers: array<string, string>, write?: \Closure(resource): void}
     */
    public function forDelivery(?User $viewer, string $eventId, string $fileId): array
    {
        $deny = static fn (int $status): array => ['status' => $status, 'headers' => ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']];
        if ($this->app->maintenance()->blocks($viewer)) {
            return $deny(503);
        }
        if ($viewer === null) {
            return $deny(401);
        }
        if (!$this->app->features()->enabled('calendar') || !$viewer->can(Capability::Calendar)) {
            return $deny(403);
        }
        if (!$this->viaApp()) {
            return $deny(404);
        }
        try {
            $attachment = $this->find($eventId, $fileId);
        } catch (ApiError) {
            return $deny(503);
        }
        if ($attachment === null || !self::fetchable($attachment)) {
            return $deny(404);
        }
        $drive = $this->app->drive();
        try {
            $info = $drive->fileInfo($fileId);
            if ($info === null) {
                // Gelöscht oder für den Google-Zugang nicht lesbar: nur über Google
                return $deny(404);
            }
            $export = in_array($info['mime'], self::EXPORT_PDF, true);
            if (!$export && ($info['size'] === null || str_starts_with($info['mime'], self::GOOGLE_APPS_PREFIX))) {
                // Google-eigene Datei, die sich nicht als PDF exportieren lässt (z. B. ein Formular)
                return $deny(404);
            }
            if (!$export && $info['size'] > self::MAX_BYTES) {
                return $deny(413);
            }
            $tmp = $export ? $drive->export($fileId, 'application/pdf') : $drive->download($fileId);
        } catch (ExportTooLargeException) {
            return $deny(413);
        } catch (\RuntimeException $e) {
            error_log('Kompanie-App: Anhang eines Termins nicht aus Drive geholt: ' . $e->getMessage());
            return $deny(502);
        }
        $mime = $export ? 'application/pdf' : ($info['mime'] !== '' ? $info['mime'] : (string) $attachment['mime']);
        $name = (string) $attachment['title'];
        if ($export && !str_ends_with(strtolower($name), '.pdf')) {
            $name .= '.pdf';
        }
        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => in_array($mime, self::SAFE_TYPES, true) ? $mime : 'application/octet-stream',
                'Content-Disposition' => 'attachment; filename="' . AttachmentService::asciiName($name) . '"; filename*=UTF-8\'\'' . rawurlencode($name),
                'Content-Length' => (string) (int) filesize($tmp),
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => 'sandbox; default-src \'none\'',
                // Rechte und Inhalt in Drive können sich ändern: nicht unterwegs aufheben.
                'Cache-Control' => $this->app->preview()->cacheControl('private, no-store'),
                'X-Robots-Tag' => 'noindex',
            ],
            'write' => static function ($out) use ($tmp): void {
                try {
                    $in = fopen($tmp, 'rb');
                    if ($in !== false) {
                        stream_copy_to_stream($in, $out);
                        fclose($in);
                    }
                } finally {
                    @unlink($tmp);
                }
            },
        ];
    }

    /**
     * Der Anhang mit dieser Datei an dem Termin, so wie ihn der Kalender gerade kennt (Zwischenspeicher).
     *
     * @return array<string, mixed>|null
     * @throws ApiError wenn der Kalender nicht erreichbar ist und es keine Kopie gibt
     */
    private function find(string $eventId, string $fileId): ?array
    {
        foreach ($this->app->calendar()->events() as $e) {
            if ((string) ($e['id'] ?? '') !== $eventId) {
                continue;
            }
            foreach (is_array($e['attachments'] ?? null) ? $e['attachments'] : [] as $a) {
                if (is_array($a) && ($a['file_id'] ?? '') === $fileId) {
                    return $a;
                }
            }
        }
        return null;
    }

    /**
     * Über die App zu öffnen: Datei in Drive, keine Google-eigene Datei oder eine, die Google als PDF exportiert.
     *
     * @param array<string, mixed> $a
     */
    private static function fetchable(array $a): bool
    {
        $mime = (string) ($a['mime'] ?? '');
        return ($a['file_id'] ?? '') !== '' && (!str_starts_with($mime, self::GOOGLE_APPS_PREFIX) || self::exported($a));
    }

    /** @param array<string, mixed> $a */
    private static function exported(array $a): bool
    {
        return ($a['file_id'] ?? '') !== '' && in_array((string) ($a['mime'] ?? ''), self::EXPORT_PDF, true);
    }
}
