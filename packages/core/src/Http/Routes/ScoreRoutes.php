<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Punkte und Strafen), Teil von Http\Api. */
trait ScoreRoutes
{
    /** @return list<Route> */
    private function scoreRoutes(): array
    {
        $a = $this->app;
        $denyManage = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');

        return [
            // Punkte und Strafen
            new Route('POST', '/points', Cap::ManagePoints, function (Request $r) use ($a) {
                $body = $r->body;
                // Dieselbe Buchung noch einmal (Warteschlange der App, Antwort ging verloren): Einträge von damals, ohne
                // erneut zu buchen oder zu benachrichtigen.
                $again = $a->scores()->pointsForRequest($body, $this->user()->id);
                if ($again !== null) {
                    return Response::created($again);
                }
                // Aus dem Vorschlag einer Anwesenheitsliste: nur, wer für diese Liste noch keine Punkte hat.
                if (($body['attendance_id'] ?? null) !== null && $body['attendance_id'] !== '') {
                    [$body['attendance_id'], $body['user_ids']] = $a->attendance()->forBooking($body['attendance_id'], $body['user_ids'] ?? null);
                }
                $rows = $a->scores()->givePoints($body, $this->user()->id);
                $this->notify(static fn () => $a->pushTriggers()->pointsAdded($rows));
                return Response::created($rows);
            }, 'points', $denyManage),
            new Route('DELETE', '/points/{id}', Cap::ManagePoints, function (Request $r) use ($a) {
                $a->scores()->cancelPoints($r->id(), $this->user()->id);
                return ['deleted' => true];
            }, 'points', $denyManage),
            new Route('POST', '/penalties', Cap::ManagePenalties, function (Request $r) use ($a) {
                $again = $a->scores()->penaltiesForRequest($r->body, $this->user()->id);
                if ($again !== null) {
                    return Response::created($again);
                }
                $rows = $a->scores()->givePenalty($r->body, $this->user()->id);
                $this->notify(static fn () => $a->pushTriggers()->penaltiesAdded($rows));
                return Response::created($rows);
            }, 'penalties', $denyManage),
            // Alle offenen Strafen (Verwaltung → Strafen: Karte „Offen gesamt“), mit Namen
            new Route('GET', '/penalties/open', Cap::ViewPenalties, fn () => $a->scores()->openPenalties(), 'penalties', $denyManage),
            new Route('PATCH', '/penalties/{id}', Cap::ManagePenalties, fn (Request $r) => $a->scores()->setPenaltyStatus($r->id(), $r->input('status'), $this->user()->id), 'penalties', $denyManage),
            new Route('DELETE', '/penalties/{id}', Cap::ManagePenalties, function (Request $r) use ($a) {
                $a->scores()->cancelPenalty($r->id(), $this->user()->id);
                return ['deleted' => true];
            }, 'penalties', $denyManage),
        ];
    }
}
