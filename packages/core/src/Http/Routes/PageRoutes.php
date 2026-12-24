<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Sponsoren, eigene Seiten, Webseite und Kompanien), Teil von Http\Api. */
trait PageRoutes
{
    /** @return list<Route> */
    private function pageRoutes(): array
    {
        $a = $this->app;
        $P = Route::PUBLIC;
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');

        return [
            // Sponsoren (Issue #279): öffentlich mit view_sponsors (anfangs auch Gast), Pflege mit manage_sponsors;
            // Logo als Datei Base64 im JSON
            // Eigene Seiten (Issue #287): lesen nach audience (public für alle, members für Mitglieder), pflegen mit manage_pages
            new Route('GET', '/pages', $P, fn () => ['pages' => $a->pages()->list($a->authContext->currentUser())], 'pages'),
            new Route('GET', '/pages/{id}', $P, fn (Request $r) => $a->pages()->get($r->id(), $a->authContext->currentUser(), $r->queryFlag('source'), $r->queryFlag('draft')), 'pages'),
            new Route('POST', '/pages', Cap::ManagePages, fn (Request $r) => Response::created($a->pages()->create((array) $r->body, $this->user())), 'pages', $denyRights),
            new Route('PUT', '/pages/order', Cap::ManagePages, fn (Request $r) => ['pages' => $a->pages()->reorder($r->input('ids'), $this->user())], 'pages', $denyRights),
            new Route('PATCH', '/pages/{id}', Cap::ManagePages, fn (Request $r) => $a->pages()->update($r->id(), (array) $r->body, $this->user()), 'pages', $denyRights),
            new Route('DELETE', '/pages/{id}', Cap::ManagePages, function (Request $r) use ($a) {
                $a->pages()->delete($r->id());
                return ['deleted' => true];
            }, 'pages', $denyRights),
            // Webseite (Issue #273): Seiten, Menü, Einstiegsdatei und kurze Adressen, pflegen mit manage_website
            new Route('GET', '/admin/website', Cap::ManageWebsite, fn () => $a->website()->describe(), 'website', $denyRights),
            new Route('PATCH', '/admin/website', Cap::ManageWebsite, fn (Request $r) => $a->website()->update((array) $r->body, $this->user()), 'website', $denyRights),
            new Route('POST', '/admin/website/entry', Cap::ManageWebsite, fn () => $a->website()->installEntry(), 'website', $denyRights),
            new Route('POST', '/admin/website/addresses', Cap::ManageWebsite, fn () => $a->website()->setUpShortAddresses(), 'website', $denyRights),
            new Route('GET', '/sponsors', [Cap::ViewSponsors, Cap::ManageSponsors], fn () => $a->sponsors()->list(), 'sponsors', $denyView),
            new Route('POST', '/sponsors', Cap::ManageSponsors, fn (Request $r) => Response::created($a->sponsors()->create($r->body)), 'sponsors', $denyRights),
            new Route('PUT', '/sponsors/order', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->reorder($r->input('ids')), 'sponsors', $denyRights),
            new Route('PATCH', '/sponsors/{id}', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->update($r->id(), $r->body), 'sponsors', $denyRights),
            new Route('DELETE', '/sponsors/{id}', Cap::ManageSponsors, function (Request $r) use ($a) {
                $a->sponsors()->delete($r->id());
                return ['deleted' => true];
            }, 'sponsors', $denyRights),
            new Route('POST', '/sponsors/{id}/logo', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->uploadLogo($r->id(), $r->input('file')), 'sponsors', $denyRights),
            new Route('DELETE', '/sponsors/{id}/logo', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->removeLogo($r->id()), 'sponsors', $denyRights),

            // Kompanien (Issue #280): öffentlich mit view_companies (anfangs auch Gast), Pflege und Zuordnung mit
            // manage_companies; Mitglieder einer Kompanie nur, soweit die Mitgliederliste sichtbar ist
            new Route('GET', '/companies', [Cap::ViewCompanies, Cap::ViewCompanyMembers, Cap::ManageCompanies], fn () => $this->companies(), 'companies', $denyView),
            new Route('POST', '/companies', Cap::ManageCompanies, fn (Request $r) => Response::created($a->companies()->create($r->body, $this->user())), 'companies', $denyRights),
            new Route('PUT', '/companies/order', Cap::ManageCompanies, fn (Request $r) => $a->companies()->reorder($r->input('ids'), $this->user()), 'companies', $denyRights),
            new Route('PATCH', '/companies/{id}', Cap::ManageCompanies, fn (Request $r) => $a->companies()->update($r->id(), $r->body, $this->user()), 'companies', $denyRights),
            new Route('DELETE', '/companies/{id}', Cap::ManageCompanies, function (Request $r) use ($a) {
                $a->companies()->delete($r->id());
                return ['deleted' => true];
            }, 'companies', $denyRights),
            new Route('POST', '/companies/{id}/logo', Cap::ManageCompanies, fn (Request $r) => $a->companies()->uploadLogo($r->id(), $r->input('file'), $this->user()), 'companies', $denyRights),
            new Route('DELETE', '/companies/{id}/logo', Cap::ManageCompanies, fn (Request $r) => $a->companies()->removeLogo($r->id(), $this->user()), 'companies', $denyRights),
            new Route('PUT', '/companies/{id}/members', Cap::ManageCompanies, fn (Request $r) => $a->companies()->assignMembers($r->id(), $r->input('user_ids'), $this->user()), 'companies', $denyRights),
            new Route('PUT', '/members/{id}/companies', Cap::ManageCompanies, fn (Request $r) => ['companies' => $a->companies()->assignToUser($r->id(), $r->input('company_ids'))], 'companies', $denyRights),
        ];
    }
}
