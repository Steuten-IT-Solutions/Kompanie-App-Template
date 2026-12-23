<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Listen, Arbeitsdienste und Dokumente), Teil von Http\Api. */
trait DocumentRoutes
{
    /** @return list<Route> */
    private function documentRoutes(): array
    {
        $a = $this->app;
        $L = Route::LOGIN;
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyManage = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');

        return [
            // Listen (Issue #121): nur mit manage_lists; Werte der Mitglieder nur, soweit die Person sie ohnehin sieht
            new Route('GET', '/lists', Cap::ViewLists, fn () => $a->lists()->overview(), 'lists', $denyRights),
            new Route('POST', '/lists', Cap::ManageLists, fn (Request $r) => Response::created($a->lists()->create($this->user(), $r->body)), 'lists', $denyRights),
            new Route('GET', '/lists/{id}', Cap::ViewLists, fn (Request $r) => $a->lists()->detail($this->user(), $r->id()), 'lists', $denyRights),
            new Route('PUT', '/lists/{id}', Cap::ManageLists, fn (Request $r) => $a->lists()->save($this->user(), $r->id(), $r->body), 'lists', $denyRights),
            new Route('DELETE', '/lists/{id}', Cap::ManageLists, function (Request $r) use ($a) {
                $a->lists()->delete($r->id());
                return ['deleted' => true];
            }, 'lists', $denyRights),
            new Route('POST', '/lists/{id}/copy', Cap::ManageLists, fn (Request $r) => Response::created($a->lists()->copy($this->user(), $r->id())), 'lists', $denyRights),
            // „Mitglieder aktualisieren“: ohne apply nur die Übersicht, was sich ändert
            // Listen zum Ausfüllen (Issue #572): angemeldet; wer welche Liste sieht und welche Zeile ändern darf, prüft ListService
            new Route('GET', '/fill-lists', $L, fn () => $a->lists()->fillOverview($this->user()), 'lists'),
            new Route('GET', '/fill-lists/{id}', $L, fn (Request $r) => $a->lists()->fillDetail($this->user(), $r->id()), 'lists'),
            new Route('PUT', '/lists/{id}/cells', $L, fn (Request $r) => $a->lists()->setCell($this->user(), $r->id(), $r->input('row'), $r->input('column'), $r->input('value'), Input::bool($r->input('claim'))), 'lists'),
            new Route('POST', '/lists/{id}/sync-members', Cap::ManageLists, fn (Request $r) => $a->lists()->syncMembers($this->user(), $r->id(), Input::bool($r->input('apply'))), 'lists', $denyRights),

            // Arbeitsdienste: ansehen, melden, austragen und absagen für Mitglieder (was jemand sieht, entscheidet
            // WorkDutyService nach view_work_duties); pflegen mit manage_work_duties
            new Route('GET', '/work-duties', Cap::Member, fn () => $a->workDuties()->upcoming($this->user()), 'work_duties'),
            new Route('GET', '/work-duties/manage', Cap::ViewWorkDuties, fn () => $a->workDuties()->overview($this->user()), 'work_duties', $denyRights),
            new Route('GET', '/work-duties/events', Cap::ManageWorkDuties, fn () => $a->workDuties()->events(), 'work_duties', $denyRights),
            new Route('GET', '/work-duties/{id}', Cap::Member, fn (Request $r) => $a->workDuties()->detail($this->user(), $r->id()), 'work_duties'),
            new Route('POST', '/work-duties', Cap::ManageWorkDuties, fn (Request $r) => Response::created($a->workDuties()->create($this->user(), $r->body)), 'work_duties', $denyRights),
            new Route('PATCH', '/work-duties/{id}', Cap::ManageWorkDuties, fn (Request $r) => $a->workDuties()->update($this->user(), $r->id(), $r->body), 'work_duties', $denyRights),
            new Route('DELETE', '/work-duties/{id}', Cap::ManageWorkDuties, function (Request $r) use ($a) {
                $a->workDuties()->delete($this->user(), $r->id());
                return ['deleted' => true];
            }, 'work_duties', $denyRights),
            new Route('PUT', '/work-duties/{id}/people', Cap::ManageWorkDuties, fn (Request $r) => $a->workDuties()->setPeople($this->user(), $r->id(), $r->input('user_ids')), 'work_duties', $denyRights),
            new Route('PUT', '/work-duties/{id}/status', Cap::ManageWorkDuties, fn (Request $r) => $a->workDuties()->setStatus($this->user(), $r->id(), $r->input('user_id'), $r->input('status')), 'work_duties', $denyRights),
            new Route('POST', '/work-duties/{id}/signup', Cap::Member, fn (Request $r) => $a->workDuties()->signup($this->user(), $r->id()), 'work_duties'),
            new Route('DELETE', '/work-duties/{id}/signup', Cap::Member, fn (Request $r) => $a->workDuties()->withdraw($this->user(), $r->id()), 'work_duties'),
            new Route('PUT', '/work-duties/{id}/cancel', Cap::Member, fn (Request $r) => $a->workDuties()->cancel($this->user(), $r->id(), $r->input('note')), 'work_duties'),
            new Route('DELETE', '/work-duties/{id}/cancel', Cap::Member, fn (Request $r) => $a->workDuties()->uncancel($this->user(), $r->id()), 'work_duties'),
            // Punkte bzw. Strafen aus dem Dienst buchen: Recht und Bereich wie beim Buchen sonst; WorkDutyService::book prüft
            // dazu den Bereich Arbeitsdienste und view_work_duties
            new Route('POST', '/work-duties/{id}/points', Cap::ManagePoints, fn (Request $r) => $a->workDuties()->book($this->user(), $r->id(), 'points'), 'points', $denyManage),
            new Route('POST', '/work-duties/{id}/penalties', Cap::ManagePenalties, fn (Request $r) => $a->workDuties()->book($this->user(), $r->id(), 'penalties'), 'penalties', $denyManage),

            // Dokumente (Issue #2): sichtbare für Mitglieder, Pflege mit manage_documents; Dateien Base64 im JSON
            new Route('GET', '/documents', [Cap::ViewDocuments, Cap::ViewRestrictedDocuments], fn (Request $r) => $a->documents()->list($a->viewer(), $r->queryFlag('source')), 'documents', $denyView),
            // Text der Dateien für die Suche im Browser (docSearch.ts), nur sichtbare Dokumente
            new Route('GET', '/documents/texts', [Cap::ViewDocuments, Cap::ViewRestrictedDocuments], fn () => $a->documents()->texts($a->viewer()), 'documents', $denyView),
            new Route('POST', '/documents', Cap::ManageDocuments, fn (Request $r) => Response::created($a->documents()->create($r->body, $this->user()->id)), 'documents', $denyRights),
            new Route('PATCH', '/documents/{id}', Cap::ManageDocuments, fn (Request $r) => $a->documents()->update($r->id(), $r->body, $this->user()->id), 'documents', $denyRights),
            new Route('POST', '/documents/{id}/file', Cap::ManageDocuments, fn (Request $r) => $a->documents()->replaceFile($r->id(), $r->input('file'), $this->user()->id, $r->input('text')), 'documents', $denyRights),
            new Route('PUT', '/documents/{id}/text', Cap::ManageDocuments, fn (Request $r) => $a->documents()->setText($r->id(), $r->input('text'), $r->input('version')), 'documents', $denyRights),
            new Route('DELETE', '/documents/{id}', Cap::ManageDocuments, function (Request $r) use ($a) {
                $a->documents()->delete($r->id());
                return ['deleted' => true];
            }, 'documents', $denyRights),
            new Route('POST', '/document-categories', Cap::ManageDocuments, fn (Request $r) => Response::created($a->documents()->createCategory($r->input('title'), $r->input('translations'), $this->user()->id)), 'documents', $denyRights),
            new Route('PUT', '/document-categories/order', Cap::ManageDocuments, fn (Request $r) => $a->documents()->reorderCategories($r->input('ids')), 'documents', $denyRights),
            new Route('PATCH', '/document-categories/{id}', Cap::ManageDocuments, fn (Request $r) => $a->documents()->renameCategory($r->id(), $r->input('title'), $r->input('translations'), $this->user()->id), 'documents', $denyRights),
            new Route('DELETE', '/document-categories/{id}', Cap::ManageDocuments, function (Request $r) use ($a) {
                $a->documents()->deleteCategory($r->id());
                return ['deleted' => true];
            }, 'documents', $denyRights),
        ];
    }
}
