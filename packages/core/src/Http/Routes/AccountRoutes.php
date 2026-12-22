<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (App, Anmeldung, eigenes Konto und KI-Zugang), Teil von Http\Api. */
trait AccountRoutes
{
    /** @return list<Route> */
    private function accountRoutes(): array
    {
        $a = $this->app;
        $P = Route::PUBLIC;
        $L = Route::LOGIN;
        $denyMember = static fn (): string => I18n::t('Dieser Bereich ist nur für Mitglieder.');
        $denyBirthdays = static fn (): string => I18n::t('Geburtstage sind nur für Mitglieder.');

        return [
            // App und Anmeldung
            new Route('GET', '/config', $P, fn () => $this->config()),
            new Route('GET', '/auth/csrf', $L, fn () => ['token' => $a->authenticator->csrfToken(), 'expiresAt' => $a->authenticator->csrfExpiresAt()]),
            new Route('POST', '/auth/login', $P, function (Request $r) use ($a) {
                $username = is_string($r->input('username')) ? trim($r->input('username')) : '';
                $password = is_string($r->input('password')) ? $r->input('password') : '';
                try {
                    $user = $a->authenticator->login($username, $password, $r->input('remember') === null ? true : Input::bool($r->input('remember')), is_string($r->input('code')) ? $r->input('code') : '');
                } catch (ApiError $e) {
                    // Selbstregistrierung (Issue #314): Wer noch auf die Freigabe wartet, erfährt das hier (nur mit dem
                    // Passwort aus der Anfrage).
                    if ($e->errorCode === 'login_failed') {
                        throw $a->registrations()->loginHint($username, $password) ?? $e;
                    }
                    throw $e;
                }
                $a->activity()->record($user, 'login', 'login');
                return $this->config();
            }),
            // „Passwort vergessen“ per E-Mail (eigenständige Version mit eingerichtetem Mailversand)
            new Route('POST', '/auth/password-reset', $P, fn (Request $r) => $a->passwordResets()->request($r->input('username'), $r->client)),
            new Route('POST', '/auth/password-reset/confirm', $P, fn (Request $r) => $a->passwordResets()->confirm($r->input('token'), $r->input('password'))),
            new Route('POST', '/auth/logout', $L, function () use ($a) {
                $a->authenticator->logout();
                return ['logged_out' => true];
            }),

            // Eigene Daten
            // Punkte und offene Strafen einmal (me()); vom Dienstgrad nur die Bezeichnung, ohne die Buchungen für den
            // Fortschritt erneut zu lesen (der steht unter /me/rank).
            new Route('GET', '/me/data', $L, fn () => $this->personalData($this->user()->id)),
            new Route('GET', '/me', $L, fn () => $a->members()->me($this->user())
                + ($a->features()->enabled('ranks') && $this->user()->isMember() && $this->can(Cap::ViewOwnRank) ? ['rank' => $a->ranks()->current($this->user()->id)] : [])
                + ($a->features()->enabled('titles') && $this->user()->isMember() && $this->can(Cap::ViewOwnRank) ? ['titles' => $a->titles()->of($this->user()->id)] : []), token: true),
            // Dienstgrade (Issue #9): eigener Stand und Verlauf, die Liste mit Schwellen (mit Punkten)
            new Route('GET', '/me/rank', Cap::ViewOwnRank, fn () => $a->ranks()->status($this->user()->id)
                + ['ranks' => $a->ranks()->list(false), 'history' => $a->ranks()->history($this->user()->id)], 'ranks', $denyMember),
            // Aufnahme: eigener Stand als Anwärter (Regel und was fehlt), null für alle anderen; nie der Stand anderer
            new Route('GET', '/me/admission', $L, fn () => ['admission' => $a->features()->enabled('attendance') ? $a->admissions()->statusOf($this->user()->id) : null]),
            // Meine Ausrüstung (Issue #575): nur lesen, auch ohne Recht für das Inventar
            new Route('GET', '/me/equipment', $L, fn () => $a->inventory()->issues($this->user()->id), 'inventory'),
            // Für mich vorgemerkt: nur, was noch abzuholen ist, nur lesen
            new Route('GET', '/me/inventory-reservations', $L, fn () => $a->inventoryReservations()->list($this->user()->id, true), 'inventory'),
            new Route('GET', '/me/attendance', Cap::ViewOwnAttendance, fn () => $a->attendance()->mine($this->user()->id), 'attendance', $denyMember),
            new Route('GET', '/me/points', Cap::ViewOwnPoints, fn () => $a->scores()->pointsFor($this->user()->id), 'points', $denyMember),
            // Meins → Meine Passiven: die Passiven, die die Person betreut, mit allen Angaben (bewusst auch ohne view_personal,
            // nur lesen; Entscheidung vom 16.11.2026)
            new Route('GET', '/me/passive-members', Cap::Member, fn () => $a->passives()->mine($this->user()), 'passive', $denyMember),
            new Route('GET', '/me/penalties', Cap::ViewOwnPenalties, fn () => $a->scores()->penaltiesFor($this->user()->id), 'penalties', $denyMember),
            // Geburtstage (Issue #1): eigener mit Jahr und Schaltern
            new Route('GET', '/me/birthday', Cap::Member, fn () => ['birthday' => $a->birthdays()->of($this->user()->id)], 'birthdays', $denyBirthdays),
            new Route('PUT', '/me/birthday', Cap::Member, fn (Request $r) => ['birthday' => $a->birthdays()->saveOwn($this->user(), $r->body)], 'birthdays', $denyBirthdays),
            new Route('DELETE', '/me/birthday', Cap::Member, function () use ($a) {
                $a->birthdays()->remove($this->user()->id);
                return ['birthday' => null];
            }, 'birthdays', $denyBirthdays),
            // Eigene E-Mail-Adresse und Handynummer (Meins → Konto); eine neue E-Mail-Adresse nur mit dem aktuellen Passwort.
            new Route('GET', '/me/account', $L, fn () => $a->members()->ownAccount($this->user())),
            // Sprache am Konto (Plan „Mehrsprachigkeit“): gilt auf allen Geräten, für Mails und Push; null löscht die Wahl
            new Route('PUT', '/me/locale', $L, fn (Request $r) => ['locale' => $a->languages()->saveForUser($this->user(), $r->input('locale'))]),
            new Route('PATCH', '/me/account', $L, fn (Request $r) => $a->members()->updateOwnAccount($this->user(), $r->body)),
            // Eintrittsjahr mit der Anzeige auf der eigenen Seite in der Mitgliederliste
            new Route('GET', '/me/join-year', Cap::Member, fn () => ['join_year' => $a->joinYears()->of($this->user()->id)], null, $denyMember),
            new Route('PUT', '/me/join-year', Cap::Member, fn (Request $r) => ['join_year' => $a->joinYears()->saveOwn($this->user(), $r->body)], null, $denyMember),
            new Route('DELETE', '/me/join-year', Cap::Member, function () use ($a) {
                $a->joinYears()->remove($this->user()->id);
                return ['join_year' => null];
            }, null, $denyMember),
            // Persönliche Anordnung der Kacheln (Verwaltung, Einrichtungen, Untermenüs, Einstellungen): je Seite und Spaltenzahl;
            // die App bekommt alle mit /config (tile_layouts). Zurücksetzen löscht alle Spaltenzahlen der Seite.
            new Route('PUT', '/me/tiles', $L, fn (Request $r) => ['page' => $r->input('page'), 'layouts' => self::jsonObject($a->tileLayouts()->save($this->user()->id, $r->body))]),
            new Route('DELETE', '/me/tiles', $L, function (Request $r) use ($a) {
                $a->tileLayouts()->reset($this->user()->id, $r->query['page'] ?? null);
                return ['page' => $r->query['page'], 'layouts' => new \stdClass()];
            }),
            new Route('POST', '/me/password', $L, function (Request $r) use ($a) {
                $a->members()->changeOwnPassword($this->user(), $r->input('current_password'), $r->input('new_password'));
                // Ein neues Passwort beendet auch die Zugänge für KI-Assistenten (wie die anderen Sitzungen) und die Adresse des
                // Kalender-Abos.
                $a->accessTokens()->revokeAllFor($this->user()->id);
                $a->calendarFeed()->revokeAll($this->user()->id);
                $a->passwordResets()->forget($this->user()->id);
                return ['changed' => true];
            }),
            // Kalender-Abo (Issue #571): eigene Adresse ansehen und durch eine neue ersetzen (die alte gilt danach nicht mehr)
            new Route('GET', '/me/calendar-feed', $L, fn () => $a->calendarFeed()->mine($this->user())),
            new Route('POST', '/me/calendar-feed', $L, fn () => $a->calendarFeed()->renew($this->user())),
            // Angemeldete Geräte (eigenständige Version): eigene ansehen, eines oder alle anderen abmelden
            new Route('GET', '/me/devices', $L, fn () => ['devices' => $this->devices()->of($this->user()->id)]),
            new Route('DELETE', '/me/devices', $L, fn () => ['ended' => $this->devices()->endOthers($this->user()->id)]),
            new Route('DELETE', '/me/devices/{id}', $L, function (Request $r) {
                if (!$this->devices()->end($this->user()->id, $r->id())) {
                    throw ApiError::notFound(I18n::t('Dieses Gerät ist nicht mehr angemeldet.'));
                }
                return ['deleted' => true];
            }),
            // Zweiter Faktor (Admins, eigenständige Version): Stand, einrichten, mit dem ersten Code einschalten, ausschalten
            new Route('GET', '/me/second-factor', $L, fn () => $a->secondFactor()->status($this->user())),
            new Route('POST', '/me/second-factor', $L, fn (Request $r) => $a->secondFactor()->begin($this->user(), $r->input('current_password'))),
            new Route('POST', '/me/second-factor/confirm', $L, fn (Request $r) => $a->secondFactor()->confirm($this->user(), $r->input('code'))),
            new Route('POST', '/me/second-factor/disable', $L, function (Request $r) use ($a) {
                $a->secondFactor()->disable($this->user(), $r->input('current_password'), $r->input('code'));
                return ['enabled' => false];
            }),
            // Zugänge für KI-Assistenten (Plan „MCP-Server“): eigene ansehen und widerrufen
            new Route('GET', '/me/ai-access', $L, fn () => $this->aiAccess($this->user()->id)),
            new Route('DELETE', '/me/ai-access/{id}', $L, function (Request $r) use ($a) {
                $a->accessTokens()->revoke($r->id(), $this->user()->id);
                return ['deleted' => true];
            }),
            // MCP-Endpunkt für KI-Assistenten (Mcp\McpServer): nur mit Zugriffstoken; ohne → 401 mit WWW-Authenticate
            new Route('POST', self::MCP_PATH, $P, function (Request $r) use ($a) {
                if (!$a->accessTokens()->enabled()) {
                    throw ApiError::notFound(I18n::t('Unbekannte Adresse.'));
                }
                // Header Origin: keine Ablehnung fremder Seiten. Der Endpunkt gilt nur mit Zugriffstoken (nie mit Cookie), den
                // ein Browser nicht von selbst mitschickt, und KI-Assistenten können ihre eigene Herkunft mitschicken.
                if (!$a->tokenContext()->active()) {
                    $e = new ApiError(401, self::INVALID_TOKEN, I18n::t('Bitte mit einem Zugang für KI-Assistenten verbinden.'));
                    return new Response(Response::error($e)->data, 401, ['WWW-Authenticate' => $a->oauth()->challenge(false)]);
                }
                return $a->mcp()->handle($r);
            }, null, null, true),
            // Anmeldung per OAuth für KI-Assistenten (Domain\OAuthService): Metadaten (auch unter .well-known an der Adresse der
            // API, wo Programme danach suchen), Weiterleitung zur Zustimmung, Tokens, Registrierung; Zustimmen in der App
            new Route('GET', '/oauth/protected-resource', $P, fn () => $a->oauth()->protectedResource()),
            new Route('GET', '/.well-known/oauth-protected-resource', $P, fn () => $a->oauth()->protectedResource()),
            new Route('GET', '/.well-known/oauth-authorization-server', $P, fn () => $a->oauth()->serverMetadata()),
            new Route('GET', '/.well-known/openid-configuration', $P, fn () => $a->oauth()->serverMetadata()),
            new Route('GET', '/oauth/authorize', $P, fn (Request $r) => $a->oauth()->authorize($r->query)),
            new Route('POST', '/oauth/token', $P, fn (Request $r) => $a->oauth()->token($r->body)),
            new Route('POST', '/oauth/register', $P, fn (Request $r) => $a->oauth()->register($r->body, $r->client)),
            new Route('GET', '/oauth/requests/{key}', $L, fn (Request $r) => $a->oauth()->pending((string) $r->params['key'], $this->user())),
            new Route('POST', '/oauth/requests/{key}', $L, fn (Request $r) => $a->oauth()->decide((string) $r->params['key'], $this->user(), $r->input('approve'), $r->input('scope'), $r->input('areas'))),
        ];
    }
}
