<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;

/**
 * Dokumente aus dem Bereich „Dokumente“ an Terminen der App (Wunsch 21.12.2026): an öffentlichen Terminen und an denen
 * des internen Kalenders mit der Quelle „app“, neben den dort hochgeladenen Dateien (EventAttachmentService).
 *
 * - Verknüpft wird nur, was die Person selbst in „Dokumente“ sieht; schon verknüpfte bleiben beim Speichern erlaubt.
 * - Sehen darf ein verknüpftes Dokument jeder, der den Termin sieht, auch wenn es in „Dokumente“ nur für Verwalter ist,
 *   bei öffentlichen Terminen also auch ohne Anmeldung (Entscheidung 21.12.2026). DocumentService::forDelivery fragt dafür
 *   sharedWith(); die Adresse bleibt die des Dokuments (offline wie in „Dokumente“).
 * - Der Bereich „Dokumente“ muss eingeschaltet sein; sonst zeigt und liefert die App keine verknüpften Dokumente.
 * - Gelöschtes Dokument oder gelöschter Termin: die Verknüpfung fällt weg.
 */
final class EventDocumentService
{
    /** Höchstens so viele Dokumente an einem Termin */
    public const MAX = 20;

    public function __construct(private readonly App $app)
    {
    }

    private function enabled(): bool
    {
        return $this->app->features()->enabled('documents');
    }

    /**
     * Gewünschte Dokumente eines Termins prüfen (documents im Body: Liste von Kennungen; fehlt das Feld: null, dann bleibt
     * alles, wie es ist). Vor dem Speichern des Termins.
     *
     * @param array<string, mixed> $body
     * @return list<int>|null
     */
    public function resolve(User $actor, array $body, bool $internal, ?int $eventId = null): ?array
    {
        if (!array_key_exists('documents', $body)) {
            return null;
        }
        $in = $body['documents'] ?? [];
        if (!is_array($in) || array_filter($in, static fn (mixed $v): bool => !is_int($v) || $v < 1) !== []) {
            throw ApiError::invalid(I18n::t('documents: Liste von Kennungen erwartet.'));
        }
        $ids = array_values(array_unique($in));
        if ($ids === []) {
            return [];
        }
        if (!$this->enabled()) {
            throw ApiError::invalid(I18n::t('Der Bereich Dokumente ist ausgeschaltet.'));
        }
        if (count($ids) > self::MAX) {
            throw ApiError::invalid(I18n::t('Höchstens {max} Dokumente je Termin.', ['max' => self::MAX]));
        }
        $linked = $eventId === null ? [] : $this->idsOf(EventAttachmentService::ownerType($internal), $eventId);
        $repo = $this->app->documents()->repository();
        foreach ($ids as $id) {
            $doc = $repo->find($id);
            if ($doc === null || (!in_array($id, $linked, true) && !DocumentService::canSee($actor, $doc['visibility']))) {
                throw ApiError::invalid(I18n::t('Ein Dokument gibt es nicht mehr. Bitte die Auswahl prüfen.'));
            }
        }
        return $ids;
    }

    /**
     * Die Dokumente eines Termins auf genau diese setzen (Reihenfolge wie angegeben).
     *
     * @param list<int> $ids aus resolve()
     */
    public function assign(array $ids, User $actor, bool $internal, int $eventId): void
    {
        $owner = EventAttachmentService::ownerType($internal);
        $this->app->db->execute('DELETE FROM {event_documents} WHERE owner_type = ? AND owner_id = ?', [$owner, $eventId]);
        $now = $this->app->time()->nowUtc();
        foreach ($ids as $i => $id) {
            $this->app->db->insert('event_documents', ['owner_type' => $owner, 'owner_id' => $eventId, 'document_id' => $id, 'sort' => $i, 'created_by' => $actor->id, 'created_at' => $now]);
        }
    }

    /** Verknüpfungen eines gelöschten Termins entfernen. */
    public function deleteEvent(bool $internal, int $eventId): void
    {
        $this->app->db->execute('DELETE FROM {event_documents} WHERE owner_type = ? AND owner_id = ?', [EventAttachmentService::ownerType($internal), $eventId]);
    }

    /** Verknüpfungen eines gelöschten Dokuments entfernen. */
    public function deleteDocument(int $documentId): void
    {
        $this->app->db->execute('DELETE FROM {event_documents} WHERE document_id = ?', [$documentId]);
    }

    /** @return list<int> */
    public function idsOf(string $owner, int $eventId): array
    {
        return array_map('intval', array_column($this->app->db->select('SELECT document_id FROM {event_documents} WHERE owner_type = ? AND owner_id = ? ORDER BY sort, id', [$owner, $eventId]), 'document_id'));
    }

    /**
     * Verknüpfte Dokumente mehrerer Termine für die App (wie DocumentService::format: id, title, mime, kind, size, url …),
     * ohne Rücksicht auf die Sichtbarkeit in „Dokumente“: Wer den Termin sieht, sieht sie.
     *
     * @param list<int> $eventIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function many(string $owner, array $eventIds): array
    {
        if ($eventIds === [] || !$this->enabled()) {
            return [];
        }
        $rows = $this->app->db->select(
            'SELECT owner_id, document_id FROM {event_documents} WHERE owner_type = ? AND owner_id IN (' . implode(',', array_fill(0, count($eventIds), '?')) . ') ORDER BY sort, id',
            [$owner, ...$eventIds],
        );
        $out = [];
        foreach ($rows as $r) {
            $doc = $this->app->documents()->formatted((int) $r['document_id']);
            if ($doc !== null) {
                $out[(int) $r['owner_id']][] = $doc;
            }
        }
        return $out;
    }

    /**
     * Darf $viewer das Dokument sehen, weil es an einem Termin hängt, den $viewer sieht? (DocumentService::forDelivery)
     */
    public function sharedWith(?User $viewer, int $documentId): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        foreach ($this->app->db->select('SELECT owner_type, owner_id FROM {event_documents} WHERE document_id = ?', [$documentId]) as $r) {
            if ($this->app->eventAttachments()->canSeeAppEvent($viewer, (string) $r['owner_type'], (int) $r['owner_id'])) {
                return true;
            }
        }
        return false;
    }
}
