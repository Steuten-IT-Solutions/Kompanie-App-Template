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

/** Routen der API (Geburtstage, Inventar und Anwesenheit), Teil von Http\Api. */
trait InventoryRoutes
{
    /** @return list<Route> */
    private function inventoryRoutes(): array
    {
        $a = $this->app;
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyPersonal = static fn (): string => I18n::t('Persönliche Angaben anderer pflegt nur, wer das Recht dazu hat.');
        $denySettings = static fn (): string => I18n::t('Nur Administratoren dürfen Einstellungen ändern.');

        return [
            // Geburtstage (Issue #1): sichtbare der Mitglieder ab heute, nie das Geburtsjahr; ?days=7 nur die anstehenden.
            // Das Datum anderer pflegt, wer Mitglieder anlegt (die Schalter der Person bleiben).
            new Route('GET', '/birthdays', Cap::ViewBirthdays, function (Request $r) use ($a) {
                $days = null;
                if (($r->query['days'] ?? null) !== null) {
                    $days = Input::integer($r->query['days']);
                    if ($days === null || $days < 0 || $days > 366) {
                        throw ApiError::invalid(I18n::t('days: Zahl der Tage von 0 bis 366.'));
                    }
                }
                return $a->guestHidden()->filter($a->authContext->currentUser(), $a->birthdays()->list($days), 'user_id');
            }, 'birthdays', $denyView),
            // Geburtsdatum anderer: gehört zu den persönlichen Angaben (manage_personal)
            new Route('PUT', '/members/{id}/birthday', Cap::ManagePersonal, fn (Request $r) => ['birthday' => $a->birthdays()->saveFor($this->user(), $r->id(), $r->body)], 'birthdays', $denyPersonal),
            new Route('DELETE', '/members/{id}/birthday', Cap::ManagePersonal, function (Request $r) use ($a) {
                $a->birthdays()->removeFor($r->id());
                return ['birthday' => null];
            }, 'birthdays', $denyPersonal),
            new Route('PUT', '/members/{id}/join-year', Cap::CreateUsers, fn (Request $r) => ['join_year' => $a->joinYears()->saveFor($this->user(), $r->id(), $r->body)], null, $denyRights),
            new Route('DELETE', '/members/{id}/join-year', Cap::CreateUsers, function (Request $r) use ($a) {
                $a->joinYears()->removeFor($r->id());
                return ['join_year' => null];
            }, null, $denyRights),

            // Inventar (Issue #6): nur mit manage_inventory (Mitglieder ohne das Recht sehen es nicht); optional reason bei
            // allen Änderungen. Genau ein Verlaufseintrag je Änderung und betroffenem Eintrag (InventoryService).
            new Route('GET', '/inventory', Cap::ViewInventory, fn () => $a->inventory()->list(), 'inventory', $denyRights),
            new Route('GET', '/inventory/locations', Cap::ViewInventory, fn () => $a->inventory()->locations(), 'inventory', $denyRights),
            new Route('GET', '/inventory/log', Cap::ViewInventory, fn (Request $r) => $a->inventory()->log($r->query['limit'] ?? null, $r->query['before'] ?? null), 'inventory', $denyRights),
            new Route('POST', '/inventory', Cap::ManageInventory, fn (Request $r) => Response::created($a->inventory()->create($this->user(), $r->body)), 'inventory', $denyRights),
            new Route('PATCH', '/inventory/{id}', Cap::ManageInventory, fn (Request $r) => $a->inventory()->update($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('DELETE', '/inventory/{id}', Cap::ManageInventory, function (Request $r) use ($a) {
                $a->inventory()->delete($this->user(), $r->id(), $r->body['reason'] ?? $r->query['reason'] ?? null);
                return ['deleted' => true];
            }, 'inventory', $denyRights),
            new Route('GET', '/inventory/{id}/log', Cap::ViewInventory, fn (Request $r) => $a->inventory()->itemLog($r->id(), $r->query['limit'] ?? null, $r->query['before'] ?? null), 'inventory', $denyRights),
            new Route('POST', '/inventory/{id}/move', Cap::ManageInventory, fn (Request $r) => $a->inventory()->move($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            // Materialliste: Bezeichnung, Einheit und Kategorie je Material, gelten für alle Orte; Löschen nur ohne Bestand und Ausgaben
            new Route('GET', '/inventory/materials', Cap::ViewInventory, fn () => $a->inventory()->materials(), 'inventory', $denyRights),
            new Route('PATCH', '/inventory/materials/{id}', Cap::ManageInventory, fn (Request $r) => $a->inventory()->updateMaterial($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('DELETE', '/inventory/materials/{id}', Cap::ManageInventory, function (Request $r) use ($a) {
                $a->inventory()->deleteMaterial($this->user(), $r->id(), $r->body['reason'] ?? $r->query['reason'] ?? null);
                return ['deleted' => true];
            }, 'inventory', $denyRights),
            // Ausrüstung je Mitglied (Issue #575): ausgeben und zurücknehmen mit manage_inventory, sehen mit view_inventory
            new Route('GET', '/inventory/issues', Cap::ViewInventory, fn () => $a->inventory()->issues(), 'inventory', $denyRights),
            new Route('GET', '/inventory/recipients', Cap::ManageInventory, fn () => $a->inventory()->recipients(), 'inventory', $denyRights),
            new Route('POST', '/inventory/{id}/issue', Cap::ManageInventory, fn (Request $r) => $a->inventory()->issue($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('POST', '/inventory/issues/{id}/return', Cap::ManageInventory, fn (Request $r) => $a->inventory()->giveBack($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('GET', '/members/{id}/equipment', Cap::ViewInventory, fn (Request $r) => $a->inventory()->issues($r->id()), 'inventory', $denyRights),
            // Inventar vormerken: Material über alle Orte für ein Mitglied an ganzen Tagen; vormerken, ändern, stornieren und
            // ausgeben mit manage_inventory, sehen mit view_inventory (InventoryReservationService)
            new Route('GET', '/inventory/reservations', Cap::ViewInventory, fn () => $a->inventoryReservations()->list(), 'inventory', $denyRights),
            new Route('GET', '/inventory/availability', Cap::ViewInventory, fn (Request $r) => $a->inventoryReservations()->availability($r->query), 'inventory', $denyRights),
            new Route('POST', '/inventory/reservations', Cap::ManageInventory, fn (Request $r) => Response::created($a->inventoryReservations()->create($this->user(), $r->body)), 'inventory', $denyRights),
            new Route('PATCH', '/inventory/reservations/{id}', Cap::ManageInventory, fn (Request $r) => $a->inventoryReservations()->update($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('POST', '/inventory/reservations/{id}/cancel', Cap::ManageInventory, fn (Request $r) => $a->inventoryReservations()->cancel($this->user(), $r->id()), 'inventory', $denyRights),
            new Route('POST', '/inventory/reservations/{id}/issue', Cap::ManageInventory, fn (Request $r) => $a->inventoryReservations()->issue($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('GET', '/members/{id}/inventory-reservations', Cap::ViewInventory, fn (Request $r) => $a->inventoryReservations()->list($r->id()), 'inventory', $denyRights),

            // Anwesenheit (Issue #21): Listen je Termin; Gruppen für den Zähler stellen Admins bei den Rollen ein
            new Route('GET', '/attendance', Cap::ViewAttendance, fn () => $a->attendance()->lists(), 'attendance', $denyRights),
            new Route('PUT', '/attendance', Cap::ManageAttendance, function (Request $r) use ($a) {
                // Wer danach neu die Voraussetzung für die Aufnahme erfüllt (Hinweis nach dem Speichern, nur für create_users)
                $admissions = $this->user()->can(Cap::CreateUsers) && $a->admissions()->enabled() ? $a->admissions() : null;
                $before = $admissions?->fulfilledIds();
                [$list, $created] = $a->attendance()->save($this->user(), $r->body);
                if ($admissions !== null && $before !== null) {
                    $new = array_diff_key($admissions->fulfilledIds(), $before);
                    $list['admissions_new'] = array_map(static fn (int $id, string $name): array => ['user_id' => $id, 'name' => $name], array_keys($new), array_values($new));
                }
                return $created ? Response::created($list) : $list;
            }, 'attendance', $denyRights),
            new Route('GET', '/attendance/events', Cap::ViewAttendance, fn () => $a->attendance()->events(), 'attendance', $denyRights),
            new Route('PUT', '/admin/event-kinds', Cap::ManageSettings, fn (Request $r) => $a->eventKinds()->save($r->input('kinds'), $r->input('hidden')), null, $denySettings),
            new Route('GET', '/attendance/groups', Cap::ManageSettings, fn () => $a->attendance()->groups(), 'attendance', $denySettings),
            new Route('PUT', '/attendance/groups', Cap::ManageSettings, fn (Request $r) => $a->attendance()->setGroups($r->input('groups')), 'attendance', $denySettings),
            new Route('GET', '/attendance/{id}', Cap::ViewAttendance, fn (Request $r) => $a->attendance()->detail($r->id()), 'attendance', $denyRights),
            new Route('DELETE', '/attendance/{id}', Cap::ManageAttendance, function (Request $r) use ($a) {
                $a->attendance()->delete($r->id());
                return ['deleted' => true];
            }, 'attendance', $denyRights),
        ];
    }
}
