<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\EventService;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Interner Kalender und öffentliche Termine), Teil von Http\Api. */
trait EventRoutes
{
    /** @return list<Route> */
    private function eventRoutes(): array
    {
        $a = $this->app;
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyCalendar = static fn (): string => I18n::t('Der interne Kalender ist nur für Mitglieder und Rollen mit dem internen Kalender (z. B. Anwärter).');
        $denyEvents = static fn (): string => I18n::t('Nur Administratoren dürfen öffentliche Termine pflegen.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyRespond = static fn (): string => I18n::t('Bei Terminen zu- oder absagen darfst du nicht.');

        return [
            // Mit Zu- und Absagen je Termin (responses, EventResponseService); Namen dazu nur mit view_responses.
            // Terminart (kind) vor den Rückmeldungen: annotate() der Rückmeldungen entfernt die stabile Kennung.
            // Anhänge aus Google (attachments) mit Adresse über die App (EventAttachmentService).
            new Route('GET', '/calendar', Cap::Calendar, fn () => $a->eventAttachments()->annotate($a->eventResponses()->annotate($a->authContext->currentUser(), $a->eventKinds()->annotate($a->authContext->currentUser(), $a->calendar()->upcoming()))), 'calendar', $denyCalendar),
            new Route('PUT', '/calendar/{key}/kind', Cap::ManageCalendar, fn (Request $r) => $a->eventKinds()->set($this->user(), (string) $r->params['key'], $r->input('kinds') ?? $r->input('kind')), 'calendar', $denyRights),
            new Route('PUT', '/calendar/{key}/response', Cap::RespondCalendar, fn (Request $r) => $a->eventResponses()->respond($this->user(), (string) $r->params['key'], $r->input('status'), $r->input('note'), $r->input('decided_at'), $r->input('guests')), 'calendar', $denyRespond),
            // Begleitung und Plätze je Termin (Issue #573), wer Termine pflegt, bei jeder Quelle des Kalenders
            new Route('PUT', '/calendar/{key}/places', Cap::ManageCalendar, fn (Request $r) => $a->eventResponses()->setPlaces($this->user(), (string) $r->params['key'], $r->input('guests'), $r->input('capacity')), 'calendar', $denyRights),
            new Route('DELETE', '/calendar/{key}/response', Cap::RespondCalendar, fn (Request $r) => $a->eventResponses()->withdraw($this->user(), (string) $r->params['key'], $r->input('decided_at')), 'calendar', $denyRespond),
            new Route('PUT', '/calendar/{key}/responses/{id}', Cap::ManageAttendance, fn (Request $r) => $a->eventResponses()->respondFor($this->user(), (string) $r->params['key'], $r->id(), $r->input('status')), 'calendar', $denyRights),
            new Route('GET', '/calendar/{key}/responses', Cap::ViewResponses, fn (Request $r) => $a->eventResponses()->overview($this->user(), (string) $r->params['key']), 'calendar', $denyRights),
            // Interner Kalender in der App (Quelle „app“): Termine pflegen mit manage_calendar, getrennt von den öffentlichen.
            // Benachrichtigungen wie bei jeder Quelle über PushTriggers::checkCalendar, nach dem Speichern sofort angestoßen.
            // Zum Bearbeiten: deutsch, dazu die Fassungen je Sprache (translations)
            new Route('GET', '/calendar/entries', Cap::ManageCalendar, fn () => $a->eventAttachments()->withFiles($a->calendar()->requireInApp()->upcoming(200, true), true), 'calendar', $denyRights),
            new Route('POST', '/calendar/entries', Cap::ManageCalendar, function (Request $r) use ($a) {
                $entries = $a->calendar()->requireInApp();
                // Dateien (attachments) und Dokumente (documents) vor dem Speichern prüfen, danach übernehmen (EventAttachmentService)
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, true);
                $event = $a->eventAttachments()->save($files, $this->user(), $entries->create(EventService::input($r->body), $this->user()->id), true);
                $this->notify(static fn () => $a->pushTriggers()->checkCalendar());
                return Response::created($event);
            }, 'calendar', $denyRights),
            new Route('PATCH', '/calendar/entries/{id}', Cap::ManageCalendar, function (Request $r) use ($a) {
                $entries = $a->calendar()->requireInApp();
                if ($entries->get($r->id()) === null) {
                    throw ApiError::notFound(I18n::t('Termin nicht gefunden.'));
                }
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, true, $r->id());
                $event = $a->eventAttachments()->save($files, $this->user(), $entries->update($r->id(), EventService::input($r->body), $this->user()->id), true);
                $this->notify(static fn () => $a->pushTriggers()->checkCalendar());
                return $event;
            }, 'calendar', $denyRights),
            new Route('DELETE', '/calendar/entries/{id}', Cap::ManageCalendar, function (Request $r) use ($a) {
                $a->calendar()->requireInApp()->delete($r->id());
                $a->eventAttachments()->deleteFiles($r->id(), true);
                $this->notify(static fn () => $a->pushTriggers()->checkCalendar());
                return ['deleted' => true];
            }, 'calendar', $denyRights),

            // Öffentliche Termine
            // source=1 (nur manage_events): deutsch samt Fassungen je Sprache zum Bearbeiten
            // Mit den Dateien (files) und verknüpften Dokumenten (documents) je Termin, die jeder sieht, der den Termin sieht
            new Route('GET', '/events', Cap::ViewEvents, fn (Request $r) => $a->eventAttachments()->withFiles($a->events()->upcoming(200, $r->queryFlag('source') && ($a->authContext->currentUser()?->can(Cap::ManageEvents) ?? false)), false), 'events', $denyView),
            new Route('POST', '/events', Cap::ManageEvents, function (Request $r) use ($a) {
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, false);
                $event = $a->eventAttachments()->save($files, $this->user(), $a->events()->create(EventService::input($r->body), $this->user()->id), false);
                $this->notify(static fn () => $a->pushTriggers()->publicEventSaved($event));
                return Response::created($event);
            }, 'events', $denyEvents),
            new Route('PATCH', '/events/{id}', Cap::ManageEvents, function (Request $r) use ($a) {
                $before = $a->events()->get($r->id(), true) ?? throw ApiError::notFound(I18n::t('Termin nicht gefunden.'));
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, false, $r->id());
                $event = $a->eventAttachments()->save($files, $this->user(), $a->events()->update($r->id(), EventService::input($r->body), $this->user()->id), false);
                $this->notify(static fn () => $a->pushTriggers()->publicEventSaved($event, $before));
                return $event;
            }, 'events', $denyEvents),
            new Route('DELETE', '/events/{id}', Cap::ManageEvents, function (Request $r) use ($a) {
                $a->events()->delete($r->id());
                $a->eventAttachments()->deleteFiles($r->id(), false);
                return ['deleted' => true];
            }, 'events', $denyEvents),
        ];
    }
}
