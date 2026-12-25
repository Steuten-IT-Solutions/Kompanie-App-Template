<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\GuestHiddenService;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Mitglieder, Passive, Ehemalige und Anfragen), Teil von Http\Api. */
trait MemberRoutes
{
    /** @return list<Route> */
    private function memberRoutes(): array
    {
        $a = $this->app;
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyManage = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyUsers = static fn (): string => I18n::t('Nur Administratoren dürfen Mitglieder anlegen.');
        $denyFormer = static fn (): string => I18n::t('Ehemalige verwaltet nur, wer das Recht dazu hat.');
        $denyRoles = static fn (): string => I18n::t('Nur Administratoren dürfen Rollen ändern.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyPersonal = static fn (): string => I18n::t('Persönliche Angaben anderer pflegt nur, wer das Recht dazu hat.');
        // Mitgliederliste: wer Punkte oder Strafen vergibt, Dienstgrade, Titel oder die Anwesenheit pflegt, Mitglieder anlegt oder Rollen vergibt
        // (Punkte bzw. offene Beträge nur mit dem jeweiligen Recht, siehe MemberService)
        $manage = Cap::memberList();

        return [
            // Mitgliederliste (Bereich directory, Issue #112; mit view_directory, auch ohne Anmeldung, wenn Gast es hat): nur Namen, Fotos, Dienstgrade und
            // Titel, dazu Geburtstag, soweit die Person ihn dem Betrachter zeigt, und Eintritt
            new Route('GET', '/directory', Cap::ViewDirectory, fn () => $this->directory(), 'directory', $denyView),
            new Route('GET', '/directory/counts', Cap::ViewDirectory, fn () => $a->members()->directoryCounts($a->attendance()->groupMap(), GuestHiddenService::seesAll($a->authContext->currentUser()) ? [] : $a->guestHidden()->ids()), 'directory', $denyView),
            // Ehemalige (Tab neben den Ämtern): wie die Liste, dazu nur Gründungsmitglied, Eintritt und Ausscheiden, kein Grund
            new Route('GET', '/directory/former', Cap::ViewFormer, fn () => $this->directory($a->formerMembers()->directory()), 'directory', $denyView),

            // Mitglieder
            new Route('GET', '/members', $manage, function (Request $r) use ($a) {
                // Wer Dienstgrade bzw. Titel verwaltet, sieht auch frühere Mitglieder, die noch welche haben.
                $holders = array_merge(
                    $this->showRanks() ? array_keys($a->ranks()->repository()->assignments()) : [],
                    $this->showTitles() ? array_keys($a->titles()->repository()->assignments()) : [],
                );
                // Ehemalige stehen in ihrer eigenen Liste (GET /members/former), auch wenn sie noch Dienstgrad oder Titel haben.
                $holders = array_values(array_diff($holders, $a->formerMembers()->ids()));
                $list = $a->members()->list($r->queryFlag('all') && $this->can(Cap::ViewAccounts), $this->user(), $r->queryFlag('candidates'), $holders);
                // Gruppe für den Zähler über der Liste, wie in der Anwesenheit (Einstellungen → Rollen); Gäste ohne.
                $groups = $a->attendance()->groupMap();
                $list = array_map(static fn (array $m): array => $m + ['group' => $groups[$m['level']] ?? null], $list);
                $photos = $a->memberPhotos()->urls();
                $list = array_map(static fn (array $m): array => $m + ['photo_url' => $photos[$m['id']] ?? null], $list);
                // Dienstgrad mit Abzeichen sieht jede Person mit Zugang zur Liste, nicht nur wer Dienstgrade verwaltet.
                if ($a->features()->enabled('ranks')) {
                    $ranks = $a->ranks()->assigned();
                    $list = array_map(static fn (array $m): array => $m + [
                        'rank_id' => $ranks[$m['id']]['id'] ?? null,
                        'rank_title' => $ranks[$m['id']]['title'] ?? null,
                        'rank_badge_url' => $ranks[$m['id']]['badge_url'] ?? null,
                    ], $list);
                }
                if ($this->showTitles()) {
                    $titles = $a->titles()->byUser();
                    $list = array_map(static fn (array $m): array => $m + ['titles' => $titles[$m['id']] ?? []], $list);
                }
                // „Für Gäste ausblenden“: für alle, die Konten sehen
                if ($this->can(Cap::ViewAccounts)) {
                    $hidden = $a->guestHidden()->ids();
                    $list = array_map(static fn (array $m): array => $m + ['guest_hidden' => isset($hidden[$m['id']])], $list);
                }
                // Eintritt (zum Sortieren), für alle wie in der Mitgliederliste
                $joined = $a->joinYears()->repository()->all();
                return array_map(static fn (array $m): array => $m + ['joined_on' => $joined[$m['id']]['date'] ?? ''], $list);
            }, null, $denyManage),
            new Route('GET', '/members/{id}', $manage, fn (Request $r) => $this->memberDetail($r->id()), null, $denyManage),
            // Mehrere Personen auf einmal (Vorladen beim Blättern in der App): eine Anfrage statt einer je Person. Ids als
            // Liste mit Kommas, höchstens MEMBER_DETAILS_MAX; unbekannte fehlen in der Antwort.
            new Route('GET', '/members/details', $manage, function (Request $r): array {
                $ids = self::idList($r->query['ids'] ?? null);
                if ($ids === [] || count($ids) > self::MEMBER_DETAILS_MAX) {
                    throw ApiError::invalid(I18n::t('Bitte 1 bis {max} Mitglieder angeben (ids=1,2,3).', ['max' => self::MEMBER_DETAILS_MAX]));
                }
                $out = [];
                foreach ($ids as $id) {
                    try {
                        $out[] = $this->memberDetail($id);
                    } catch (ApiError $e) {
                        if ($e->status !== 404) {
                            throw $e;
                        }
                    }
                }
                return $out;
            }, null, $denyManage),
            // Passive (Bereich passive): eigene Einträge ohne Konto. Liste mit view_passive, Pflege mit manage_passive; Adresse, Telefon,
            // E-Mail und Geburtsdatum nur mit view_personal sehen und mit manage_personal ändern (prüft PassiveMemberService).
            new Route('GET', '/passive-members', Cap::ViewPassive, fn () => $a->passives()->list($this->user()), 'passive', $denyRights),
            new Route('POST', '/passive-members', Cap::ManagePassive, fn (Request $r) => Response::created($a->passives()->create($this->user(), (array) $r->body)), 'passive', $denyRights),
            // Import aus einer Tabelle (CSV oder in der App gelesenes Excel): ohne apply nur die Vorschau
            new Route('POST', '/passive-members/import', Cap::ManagePassive, fn (Request $r) => $a->passiveImport()->import(
                $this->user(),
                $r->input('csv'),
                Input::bool($r->input('apply')),
                $r->input('columns'),
                $r->input('year'),
                $r->input('paid_on'),
                Input::bool($r->input('skip_errors')),
            ), 'passive', $denyRights),
            new Route('GET', '/passive-members/{id}', Cap::ViewPassive, fn (Request $r) => $a->passives()->get($this->user(), $r->id()), 'passive', $denyRights),
            new Route('PATCH', '/passive-members/{id}', Cap::ManagePassive, fn (Request $r) => $a->passives()->update($this->user(), $r->id(), (array) $r->body), 'passive', $denyRights),
            new Route('DELETE', '/passive-members/{id}', Cap::ManagePassive, function (Request $r) use ($a) {
                $a->passives()->delete($r->id());
                return ['deleted' => true];
            }, 'passive', $denyRights),
            // Beitrag: je Passivem und Jahr eine Zahlung (Betrag, Datum, Zahlungsart); Jahresbeitrag und Zahlungsarten einrichten
            new Route('GET', '/passive-members/settings', Cap::ViewPassive, fn () => $a->passives()->settings(), 'passive', $denyRights),
            new Route('PATCH', '/passive-members/settings', Cap::ManagePassive, fn (Request $r) => $a->passives()->setSettings((array) $r->body), 'passive', $denyRights),
            new Route('POST', '/passive-members/{id}/payments', Cap::ManagePassive, fn (Request $r) => Response::created($a->passives()->addPayment($this->user(), $r->id(), (array) $r->body)), 'passive', $denyRights),
            new Route('PATCH', '/passive-payments/{id}', Cap::ManagePassive, fn (Request $r) => $a->passives()->updatePayment($this->user(), $r->id(), (array) $r->body), 'passive', $denyRights),
            new Route('DELETE', '/passive-payments/{id}', Cap::ManagePassive, function (Request $r) use ($a) {
                $a->passives()->deletePayment($r->id());
                return ['deleted' => true];
            }, 'passive', $denyRights),
            // Ehemalige Mitglieder: Liste, eintragen (Konto stilllegen, Daten bleiben), ändern, wieder aufnehmen, Import
            new Route('GET', '/members/former', Cap::ManageFormer, function () use ($a) {
                $photos = $a->memberPhotos()->urls();
                $hidden = $a->guestHidden()->ids();
                return array_map(static fn (array $m): array => $m + ['photo_url' => $photos[$m['id']] ?? null, 'guest_hidden' => isset($hidden[$m['id']])], $a->formerMembers()->list($this->user()));
            }, null, $denyFormer),
            // Eine ehemalige Person neu anlegen (Konto ohne Anmeldung), wie beim Mitglied mit Geburtstag und Foto; den
            // Geburtstag (persönliche Angabe) nur, wer auch Mitglieder anlegt oder persönliche Angaben pflegt
            new Route('POST', '/members/former', Cap::ManageFormer, function (Request $r) use ($a) {
                $birthday = $this->birthdayInput($r->body['birthday'] ?? null);
                if ($birthday !== null && !$this->can(Cap::CreateUsers) && !$this->can(Cap::ManagePersonal)) {
                    throw ApiError::forbidden(I18n::t('Den Geburtstag trägt nur ein, wer persönliche Angaben pflegen darf.'));
                }
                $photo = $this->photoInput($r->body['photo'] ?? null);
                $hidden = Input::bool($r->body['guest_hidden'] ?? null);
                $created = $a->formerMembers()->create($this->user(), $r->body);
                $this->storeGuestHidden($created['id'], $hidden, $created);
                $this->storeBirthday($created['id'], $birthday, $created);
                $this->storePhoto($created['id'], $photo, $created);
                return Response::created($created);
            }, null, $denyFormer),
            // Import (Ersterfassung, z. B. aus einer Chronik): ohne apply nur die Vorschau
            new Route('POST', '/members/former/import', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->import($this->user(), $r->input('csv'), Input::bool($r->input('apply'))), null, $denyFormer),
            // Mitglieder aus einer Tabelle (CSV, in der App auch aus Excel gelesen), mit Anwärtern und Ehemaligen: ohne apply
            // nur die Vorschau; mit apply stehen die Startpasswörter der neuen aktiven Konten in der Antwort
            new Route('POST', '/members/import', Cap::CreateUsers, fn (Request $r) => $a->memberImport()->import($this->user(), $r->input('csv'), Input::bool($r->input('apply'))), null, $denyUsers),
            // Vorschau zu „Als ehemalig eintragen“: laufende Ämter, die mit dem Ausscheiden enden (Issue #181)
            new Route('GET', '/members/{id}/former/offices', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->officesPreview($this->user(), $r->id(), $r->query['left_on'] ?? ''), null, $denyFormer),
            new Route('PUT', '/members/{id}/former', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->mark($this->user(), $r->id(), $r->body), null, $denyFormer),
            new Route('PATCH', '/members/{id}/former', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->update($this->user(), $r->id(), $r->body), null, $denyFormer),
            new Route('DELETE', '/members/{id}/former', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->reactivate($this->user(), $r->id()), null, $denyFormer),
            // Grundrolle (level) und/oder Zusatzrollen (extra_roles, Issue #66)
            new Route('PATCH', '/members/{id}/role', Cap::PromoteUsers, fn (Request $r) => $a->members()->setLevel($this->user(), $r->id(), $r->input('level'), $r->input('extra_roles')), null, $denyRoles),
            // Rechte einzelner Personen zusätzlich zu ihren Rollen geben oder entziehen
            new Route('PUT', '/members/{id}/rights', Cap::PromoteUsers, fn (Request $r) => $a->roles()->setOverrides($this->user(), $r->id(), $r->input('grant'), $r->input('revoke')), null, $denyRoles),
            new Route('POST', '/members/{id}/promote', Cap::CreateUsers, fn (Request $r) => $a->members()->promote($this->user(), $r->id()), null, $denyUsers),
            // Aufnahmen: Anwärter mit Stand der Voraussetzung; aufnehmen (Grundrolle → Mitglied bzw. Anwärter-Zusatzrolle
            // entfernen, Eintritt setzen, wenn leer) und „Anwärter seit“ ändern
            // Jubiläen (Kachel „Jubiläen“, Issue #574): Liste je Jahr, Stufen, als geehrt abhaken
            new Route('GET', '/jubilees', Cap::ViewJubilees, fn (Request $r) => $a->jubilees()->list($r->query['year'] ?? null)),
            new Route('GET', '/jubilees/settings', Cap::ViewJubilees, fn () => $a->jubilees()->settings()),
            new Route('PATCH', '/jubilees/settings', Cap::ManageJubilees, fn (Request $r) => $a->jubilees()->saveSettings($r->body)),
            new Route('PUT', '/jubilees/honors', Cap::ManageJubilees, fn (Request $r) => $a->jubilees()->honor($this->user(), $r->body)),
            new Route('DELETE', '/jubilees/honors/{id}', Cap::ManageJubilees, function (Request $r) use ($a) {
                $a->jubilees()->unhonor($r->id());
                return ['deleted' => true];
            }),
            new Route('GET', '/admissions', Cap::ViewAccounts, fn () => $a->admissions()->list(), 'attendance', $denyUsers),
            new Route('POST', '/members/{id}/admit', Cap::CreateUsers, fn (Request $r) => $a->admissions()->admit($this->user(), $r->id()), null, $denyUsers),
            new Route('PUT', '/members/{id}/candidate-since', Cap::CreateUsers, fn (Request $r) => $a->admissions()->setSince($this->user(), $r->id(), $r->input('since')), null, $denyUsers),
            // Konten verwalten (Issue #24): Angaben ändern, löschen mit allen eigenen Daten
            new Route('GET', '/members/{id}/account', Cap::ViewAccounts, fn (Request $r) => $a->members()->profile($r->id(), $this->user()), null, $denyUsers),
            new Route('PATCH', '/members/{id}/account', Cap::CreateUsers, fn (Request $r) => $a->members()->updateProfile($this->user(), $r->id(), $r->body), null, $denyUsers),
            // Auskunft nach Art. 15 DSGVO (Domain\PersonalDataExport): alle Daten der Person als JSON-Datei
            new Route('GET', '/members/{id}/data', Cap::ViewAccounts, fn (Request $r) => $this->personalData($r->id()), null, $denyUsers),
            // Persönliche Angaben anderer: E-Mail, Handynummer, Adresse (Geburtstag unter /members/{id}/birthday)
            new Route('PUT', '/members/{id}/personal', Cap::ManagePersonal, fn (Request $r) => $a->members()->updatePersonal($this->user(), $r->id(), $r->body), null, $denyPersonal),
            new Route('DELETE', '/members/{id}', Cap::CreateUsers, function (Request $r) use ($a) {
                $a->members()->removeAccount($this->user(), $r->id());
                $a->userDeleted($r->id());
                return ['deleted' => true];
            }, null, $denyUsers),
            // Foto des Mitglieds: hochladen bzw. ersetzen und entfernen
            // Fotos: wer Mitglieder anlegt; bei Ehemaligen auch, wer sie verwaltet (MemberPhotoService::guard)
            new Route('PUT', '/members/{id}/photo', [Cap::CreateUsers, Cap::ManageFormer], fn (Request $r) => $a->memberPhotos()->upload($this->user(), $r->id(), $r->input('file')), null, $denyUsers),
            new Route('DELETE', '/members/{id}/photo', [Cap::CreateUsers, Cap::ManageFormer], fn (Request $r) => $a->memberPhotos()->remove($this->user(), $r->id()), null, $denyUsers),
            // „Für Gäste ausblenden“ (GuestHiddenService): bei einer Person oder mehreren auf einmal, Rechte wie beim Foto
            new Route('PUT', '/members/{id}/guest-hidden', [Cap::CreateUsers, Cap::ManageFormer], function (Request $r) use ($a) {
                $a->guestHidden()->setFor($this->user(), [$r->id()], $r->input('hidden'));
                return ['guest_hidden' => $a->guestHidden()->isHidden($r->id())];
            }, null, $denyUsers),
            new Route('PUT', '/members/guest-hidden', [Cap::CreateUsers, Cap::ManageFormer], fn (Request $r) => [
                'updated' => $a->guestHidden()->setFor($this->user(), $r->input('ids'), $r->input('hidden')),
            ], null, $denyUsers),
            // Zweiten Faktor einer anderen Person zurücksetzen, z. B. nach dem Verlust des Handys (nur Admins, SecondFactorService)
            new Route('DELETE', '/members/{id}/second-factor', Cap::CreateUsers, function (Request $r) use ($a) {
                $a->secondFactor()->reset($this->user(), $r->id());
                return ['deleted' => true];
            }, null, $denyUsers),
            new Route('POST', '/members/{id}/password', Cap::CreateUsers, function (Request $r) use ($a) {
                $result = $a->members()->resetPassword($this->user(), $r->id());
                $a->passwordChanged($r->id());
                return $result;
            }, null, $denyUsers),
            new Route('POST', '/users', Cap::CreateUsers, function (Request $r) use ($a) {
                // Anfangspunkte und Dienstgrad: alles prüfen, bevor das Konto entsteht.
                $initial = $a->ranks()->prepareInitial($this->user(), $r->body);
                if (($initial['points'] > 0 || $initial['rank'] !== null) && ($r->input('level') ?? 'member') !== 'member') {
                    throw ApiError::invalid(I18n::t('Anfangspunkte und Dienstgrad gibt es nur für Mitglieder.'));
                }
                $birthday = $this->birthdayInput($r->body['birthday'] ?? null);
                $photo = $this->photoInput($r->body['photo'] ?? null);
                $hidden = Input::bool($r->body['guest_hidden'] ?? null);
                $created = $a->members()->create($r->body, $this->user());
                $this->storeGuestHidden((int) $created['id'], $hidden, $created);
                try {
                    $a->ranks()->applyInitial($this->user(), (int) $created['id'], $initial);
                } catch (\Throwable $e) {
                    error_log('Kompanie-App: Anfangsstand nicht übernommen: ' . $e->getMessage());
                    $created['warning'] = trim(($created['warning'] ?? '') . ' ' . I18n::t('Anfangspunkte bzw. Dienstgrad konnten nicht übernommen werden. Bitte in den Mitgliedsdetails nachtragen.'));
                }
                $this->storeBirthday((int) $created['id'], $birthday, $created);
                $this->storePhoto((int) $created['id'], $photo, $created);
                return Response::created($created);
            }, null, $denyUsers),
            // Anfragen auf einen Zugang (Issue #314): freigeben legt das Konto an, mit denselben Grenzen wie POST /users
            new Route('GET', '/registrations', Cap::ViewAccounts, fn () => $a->registrations()->pending(), null, $denyUsers),
            new Route('POST', '/registrations/{id}/approve', Cap::CreateUsers, function (Request $r) use ($a) {
                $hidden = Input::bool($r->body['guest_hidden'] ?? null);
                $result = $a->registrations()->approve($this->user(), $r->id(), $r->body);
                // Nur setzen, nie entfernen: Ein verbundenes Mitglied kann schon ausgeblendet sein.
                $this->storeGuestHidden((int) $result['member']['id'], $hidden, $result['member']);
                return $result;
            }, null, $denyUsers),
            new Route('POST', '/registrations/{id}/reject', Cap::CreateUsers, fn (Request $r) => $a->registrations()->reject($r->id(), $r->input('reason')), null, $denyUsers),
            // Mehrere auf einmal (Issue #24): erst alle prüfen; bei einem Fehler wird keiner angelegt.
            new Route('POST', '/users/bulk', Cap::CreateUsers, fn (Request $r) => Response::created($this->createUsers($r->input('level'), $r->input('people'), $r->input('extra_roles'))), null, $denyUsers),
        ];
    }
}
