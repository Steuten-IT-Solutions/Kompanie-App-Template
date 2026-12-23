<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\Push\PushService;

/** Routen der API (Push, Fehlermeldungen und Zugang beantragen), Teil von Http\Api. */
trait ContactRoutes
{
    /** @return list<Route> */
    private function contactRoutes(): array
    {
        $a = $this->app;
        $P = Route::PUBLIC;
        $L = Route::LOGIN;

        return [
            // Web Push (Issue #19): Konten über /me/push, Gäste über /push (Ändern und Löschen nur mit dem auth-Geheimnis).
            // Fehlermeldungen (Issue #64): auch ohne Anmeldung; Zeitfalle, Honeypot und Begrenzung im Dienst
            new Route('GET', '/reports/form', $P, fn () => $a->bugReports()->form($a->authContext->currentUser())),
            new Route('POST', '/reports', $P, fn (Request $r) => Response::created($a->bugReports()->submit($a->authContext->currentUser(), $r->body, $r->client))),
            // Eigene Meldungen mit Stand; Eingang der Admins: schließen mit Begründung oder an die Betreuer weiterleiten
            new Route('GET', '/reports/mine', $L, fn () => $a->bugReports()->mine($this->user())),
            new Route('GET', '/reports/review', Cap::ViewReports, fn () => $a->bugReports()->review()),
            new Route('GET', '/reports/review/{id}/screenshot', Cap::ViewReports, fn (Request $r) => $a->bugReports()->screenshotOf($r->id())),
            new Route('POST', '/reports/review/{id}/close', Cap::ReviewReports, fn (Request $r) => $a->bugReports()->close($this->user(), $r->id(), $r->input('reason'))),
            new Route('POST', '/reports/review/{id}/forward', Cap::ReviewReports, fn (Request $r) => $a->bugReports()->forward($this->user(), $r->id())),
            // Selbstregistrierung (Issue #314): Zugang beantragen (auch ohne Anmeldung; Zeitfalle, Honeypot und Begrenzung
            // im Dienst), E-Mail-Adresse bestätigen, Stand der Anfrage
            new Route('GET', '/registration/form', $P, fn () => $a->registrations()->form()),
            new Route('POST', '/registration', $P, fn (Request $r) => Response::created($a->registrations()->submit($a->authContext->currentUser(), $r->body, $r->client))),
            new Route('POST', '/registration/confirm', $P, fn (Request $r) => $a->registrations()->confirm($r->input('token'))),
            new Route('POST', '/registration/status', $P, fn (Request $r) => $a->registrations()->status($r->input('username'), $r->input('password'), $r->client)),
            new Route('POST', '/me/push/status', $L, fn (Request $r) => $this->pushStatus($r, $this->user())),
            new Route('POST', '/push/status', $P, fn (Request $r) => $this->pushStatus($r, null)),
            new Route('POST', '/me/push', $L, fn (Request $r) => PushService::formatSubscription($a->push()->subscribe(
                $this->user(), $r->input('endpoint'), $r->input('keys'), $r->input('types'), $r->input('details'), $r->client,
            ))),
            new Route('POST', '/push', $P, fn (Request $r) => PushService::formatSubscription($a->push()->subscribe(
                null, $r->input('endpoint'), $r->input('keys'), $r->input('types'), $r->input('details'), $r->client,
            ))),
            new Route('PUT', '/me/push', $L, fn (Request $r) => PushService::formatSubscription($a->push()->update($this->user(), $r->input('endpoint'), null, $r->input('types'), $r->input('details')))),
            new Route('PUT', '/push', $P, fn (Request $r) => PushService::formatSubscription($a->push()->update(null, $r->input('endpoint'), $r->input('auth'), $r->input('types'), null))),
            new Route('DELETE', '/me/push', $L, fn (Request $r) => ['deleted' => $a->push()->unsubscribe($this->user(), $r->input('endpoint'), null, $r->input('logout') === true)]),
            new Route('DELETE', '/push', $P, fn (Request $r) => ['deleted' => $a->push()->unsubscribe(null, $r->input('endpoint'), $r->input('auth'))]),
            new Route('POST', '/me/push/test', $L, function (Request $r) use ($a) {
                $a->push()->sendTest($a->push()->own($this->user(), $r->input('endpoint'), null));
                return ['sent' => true];
            }),
            new Route('POST', '/push/test', $P, function (Request $r) use ($a) {
                $a->push()->sendTest($a->push()->own(null, $r->input('endpoint'), $r->input('auth')));
                return ['sent' => true];
            }),
        ];
    }
}
