<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Punktekatalog, Dienstgrade, Titel und Ämter), Teil von Http\Api. */
trait RankRoutes
{
    /** @return list<Route> */
    private function rankRoutes(): array
    {
        $a = $this->app;
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyManage = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');

        return [
            // Punktekatalog
            new Route('GET', '/catalog', [Cap::ViewCatalog, Cap::ManagePoints], fn (Request $r) => $a->scores()->catalog($r->queryFlag('all') && $this->can(Cap::ManagePoints)), 'points', $denyView),
            new Route('POST', '/catalog', Cap::ManagePoints, fn (Request $r) => Response::created($a->scores()->createCatalogItem($r->body)), 'points', $denyManage),
            new Route('PUT', '/catalog/order', Cap::ManagePoints, fn (Request $r) => $a->scores()->reorderCatalog($r->input('ids')), 'points', $denyManage),
            new Route('PATCH', '/catalog/{id}', Cap::ManagePoints, fn (Request $r) => $a->scores()->updateCatalogItem($r->id(), $r->body), 'points', $denyManage),

            // Dienstgrade: Liste für Mitglieder, Pflege, Befördern und Degradieren, Beförderungsübersicht
            new Route('GET', '/ranks', [Cap::ViewRanks, Cap::ManageRanks], fn (Request $r) => $a->ranks()->list($r->queryFlag('all') && $this->can(Cap::ManageRanks)), 'ranks', $denyView),
            new Route('POST', '/ranks', Cap::ManageRanks, fn (Request $r) => Response::created($a->ranks()->create($r->body)), 'ranks', $denyRights),
            new Route('PUT', '/ranks/order', Cap::ManageRanks, fn (Request $r) => $a->ranks()->reorder($r->input('ids')), 'ranks', $denyRights),
            new Route('PATCH', '/ranks/{id}', Cap::ManageRanks, fn (Request $r) => $a->ranks()->update($r->id(), $r->body), 'ranks', $denyRights),
            new Route('DELETE', '/ranks/{id}', Cap::ManageRanks, function (Request $r) use ($a) {
                $a->ranks()->delete($r->id());
                return ['deleted' => true];
            }, 'ranks', $denyRights),
            // Abzeichen (Issue #17): Datei Base64 im JSON, bei SVG optional eine PNG-Fassung (png) für Benachrichtigungen
            new Route('POST', '/ranks/{id}/badge', Cap::ManageRanks, fn (Request $r) => $a->ranks()->uploadBadge($r->id(), $r->input('file'), $r->input('png')), 'ranks', $denyRights),
            new Route('DELETE', '/ranks/{id}/badge', Cap::ManageRanks, fn (Request $r) => $a->ranks()->removeBadge($r->id()), 'ranks', $denyRights),
            new Route('PUT', '/members/{id}/rank', Cap::ManageRanks, fn (Request $r) => $a->ranks()->change($this->user(), $r->id(), $r->input('rank_id'), $r->input('reason'), $r->input('date')), 'ranks', $denyRights),
            new Route('PATCH', '/members/{id}/rank-history/{key}', Cap::ManageRanks, fn (Request $r) => $a->ranks()->changeDate($r->id(), (int) $r->params['key'], $r->input('date')), 'ranks', $denyRights),
            new Route('PUT', '/members/{id}/rank-history/{key}/rank', Cap::ManageRanks, fn (Request $r) => $a->ranks()->changeEntryRank($r->id(), (int) $r->params['key'], $r->input('rank_id')), 'ranks', $denyRights),
            new Route('DELETE', '/members/{id}/rank-history/{key}', Cap::ManageRanks, fn (Request $r) => $a->ranks()->deleteHistoryEntry($r->id(), (int) $r->params['key']), 'ranks', $denyRights),
            new Route('GET', '/promotions', Cap::ViewPromotions, fn () => $a->ranks()->promotions(), 'ranks', $denyRights),

            // Titel (Issue #22): Pflege der Liste und Zuweisung
            new Route('GET', '/titles', Cap::ViewTitles, fn () => $a->titles()->list(), 'titles', $denyRights),
            new Route('POST', '/titles', Cap::ManageTitles, fn (Request $r) => Response::created($a->titles()->create($r->body)), 'titles', $denyRights),
            new Route('PUT', '/titles/order', Cap::ManageTitles, fn (Request $r) => $a->titles()->reorder($r->input('ids')), 'titles', $denyRights),
            new Route('PATCH', '/titles/{id}', Cap::ManageTitles, fn (Request $r) => $a->titles()->update($r->id(), $r->body), 'titles', $denyRights),
            new Route('DELETE', '/titles/{id}', Cap::ManageTitles, function (Request $r) use ($a) {
                $a->titles()->delete($r->id());
                return ['deleted' => true];
            }, 'titles', $denyRights),
            new Route('PUT', '/members/{id}/titles', Cap::ManageTitles, fn (Request $r) => ['titles' => $a->titles()->assign($r->id(), $r->input('title_ids'))], 'titles', $denyRights),

            // Ämter (Issue #112): Zeitstrahl öffentlich, Pflege mit manage_offices
            new Route('GET', '/offices', Cap::ViewOffices, fn () => $a->offices()->overview($a->authContext->currentUser()), 'offices', $denyView),
            new Route('POST', '/office-groups', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createGroup($r->body)), 'offices', $denyRights),
            new Route('PUT', '/office-groups/order', Cap::ManageOffices, fn (Request $r) => $a->offices()->reorderGroups($r->input('ids')), 'offices', $denyRights),
            new Route('PATCH', '/office-groups/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateGroup($r->id(), $r->body), 'offices', $denyRights),
            // Gemeinsame Amtszeiten einer Gruppe (Issue #282)
            new Route('POST', '/office-groups/{id}/terms', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createGroupTerm($r->id(), $r->body, $this->user())), 'offices', $denyRights),
            new Route('PATCH', '/office-group-terms/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateGroupTerm($r->id(), $r->body, $this->user()), 'offices', $denyRights),
            new Route('DELETE', '/office-group-terms/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteGroupTerm($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),
            new Route('DELETE', '/office-groups/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteGroup($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),
            new Route('POST', '/offices', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createOffice($r->body)), 'offices', $denyRights),
            new Route('PUT', '/offices/order', Cap::ManageOffices, fn (Request $r) => $a->offices()->reorderOffices($r->input('ids')), 'offices', $denyRights),
            // Import (Ersterfassung): ohne apply nur die Vorschau
            // Freie Namen in Amtszeiten mit Konten verknüpfen: Vorschläge (tolerant bei Namen) und Verknüpfen eines Namens
            new Route('GET', '/offices/link-suggestions', Cap::ManageOffices, fn () => $a->offices()->linkSuggestions(), 'offices', $denyRights),
            new Route('POST', '/offices/link', Cap::ManageOffices, fn (Request $r) => $a->offices()->linkName($r->input('name'), $r->input('user_id')), 'offices', $denyRights),
            new Route('POST', '/offices/import', Cap::ManageOffices, fn (Request $r) => $a->offices()->import(
                $r->input('csv'),
                $r->input('link') === null ? true : Input::bool($r->input('link')),
                Input::bool($r->input('apply')),
            ), 'offices', $denyRights),
            new Route('PATCH', '/offices/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateOffice($r->id(), $r->body), 'offices', $denyRights),
            new Route('DELETE', '/offices/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteOffice($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),
            new Route('GET', '/offices/{id}/title-preview', Cap::ManageOffices, fn (Request $r) => $a->offices()->linkPreview($r->id(), $r->query['title_id'] ?? null), 'offices', $denyRights),
            new Route('POST', '/offices/{id}/terms', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createTerm($r->id(), $r->body, $this->user())), 'offices', $denyRights),
            new Route('PATCH', '/office-terms/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateTerm($r->id(), $r->body, $this->user()), 'offices', $denyRights),
            new Route('DELETE', '/office-terms/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteTerm($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),
        ];
    }
}
