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
 * - Ohne Google-Zugang (API-Schlüssel), bei Google-eigenen Dateien (Docs, Tabellen), bei Anhängen fremder Dienste und bei
 *   Dateien über MAX_BYTES bleibt nur der Link zu Google (drive_url); dafür braucht es dann eine Freigabe in Drive.
 */
final class EventAttachmentService
{
    /** Größte Datei, die die App aus Drive holt und ausliefert. */
    public const MAX_BYTES = DocumentService::MAX_BYTES;
    /** Typ Google-eigener Dateien (Docs, Tabellen, Präsentationen …); sie haben keine Datei zum Herunterladen. */
    public const GOOGLE_APPS_PREFIX = 'application/vnd.google-apps.';
    /** Typen, die der Browser mit ihrem Typ bekommt; alles andere als Bytes (wie AttachmentService). */
    private const SAFE_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(private readonly App $app)
    {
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
        $viaApp = null;
        foreach ($events as &$e) {
            if (!is_array($e['attachments'] ?? null) || $e['attachments'] === []) {
                unset($e['attachments']);
                continue;
            }
            $viaApp ??= $this->viaApp();
            $id = (string) $e['id'];
            $e['attachments'] = array_values(array_map(fn (array $a): array => [
                'title' => (string) $a['title'],
                'mime' => (string) $a['mime'],
                'url' => $viaApp && self::fetchable($a) ? $this->app->env->eventAttachmentUrl($id, (string) $a['file_id']) : null,
                'drive_url' => (string) $a['url'],
            ], $e['attachments']));
        }
        unset($e);
        return $events;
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
            if ($info === null || $info['size'] === null || str_starts_with($info['mime'], self::GOOGLE_APPS_PREFIX)) {
                // Gelöscht, für den Google-Zugang nicht lesbar oder eine Google-eigene Datei: nur über Google
                return $deny(404);
            }
            if ($info['size'] > self::MAX_BYTES) {
                return $deny(413);
            }
            $tmp = $drive->download($fileId);
        } catch (\RuntimeException $e) {
            error_log('Kompanie-App: Anhang eines Termins nicht aus Drive geholt: ' . $e->getMessage());
            return $deny(502);
        }
        $mime = $info['mime'] !== '' ? $info['mime'] : (string) $attachment['mime'];
        $name = (string) $attachment['title'];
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

    /** @param array<string, mixed> $a */
    private static function fetchable(array $a): bool
    {
        return ($a['file_id'] ?? '') !== '' && !str_starts_with((string) ($a['mime'] ?? ''), self::GOOGLE_APPS_PREFIX);
    }
}
