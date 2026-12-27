<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\AdmissionService;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Domain\ReportService;
use KompanieApp\Core\Domain\TranslationOverview;
use KompanieApp\Core\Domain\TranslationService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Einstellungen, Auswertungen und Verbindungen), Teil von Http\Api. */
trait SettingsRoutes
{
    /** @return list<Route> */
    private function settingsRoutes(): array
    {
        $a = $this->app;
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denySettings = static fn (): string => I18n::t('Nur Administratoren dürfen Einstellungen ändern.');

        return [
            // Einstellungen (Admins)
            // Nutzungsauswertung (Issue #175): nur Admins (view_activity); Erfassung je Person schalten mit den Einstellungen.
            new Route('GET', '/admin/activity', Cap::ViewActivity, fn (Request $r) => $a->activity()->overview($r->query['from'] ?? null, $r->query['to'] ?? null), null, $denySettings),
            new Route('GET', '/admin/activity/entries', Cap::ViewActivity, fn (Request $r) => $a->activity()->entries($r->query['from'] ?? null, $r->query['to'] ?? null, $r->query['user_id'] ?? null), null, $denySettings),
            new Route('PUT', '/admin/activity/settings', Cap::ManageSettings, fn (Request $r) => ['personal' => $a->activity()->setPersonal($r->input('personal'))], null, $denySettings),
            // Änderungsprotokoll (Domain\ChangeLogService): ansehen mit view_changes, ein/aus und Frist mit den Einstellungen
            // Bericht als PDF (Verwaltung → Bericht): Abschnitte, die die Person wählen kann, und die Daten eines Zeitraums. Jeder
            // Abschnitt verlangt sein eigenes Recht (ReportService); das PDF baut die App. Der Abruf steht im Änderungsprotokoll.
            new Route('GET', '/admin/report/sections', ReportService::access(), fn () => $a->reports()->sections($this->user()), null, $denyRights),
            new Route('GET', '/admin/report', ReportService::access(), fn (Request $r) => $a->reports()->build($this->user(), $r->query['from'] ?? null, $r->query['to'] ?? null, $r->query['sections'] ?? null), null, $denyRights),
            new Route('GET', '/admin/changes', Cap::ViewChanges, fn (Request $r) => $a->changeLog()->entries($this->user(), $r->query['from'] ?? null, $r->query['to'] ?? null, $r->query['user_id'] ?? null, $r->query['subject_id'] ?? null, $r->query['area'] ?? null), null, $denyRights),
            new Route('GET', '/admin/changes/settings', Cap::ManageSettings, fn () => $a->changeLog()->settings(), null, $denySettings),
            new Route('PUT', '/admin/changes/settings', Cap::ManageSettings, fn (Request $r) => $a->changeLog()->updateSettings($r->body), null, $denySettings),
            new Route('GET', '/admin/maintenance', Cap::ManageSettings, fn () => $a->maintenance()->state() + ['log' => $a->maintenance()->log()], null, $denySettings),
            new Route('POST', '/admin/maintenance', Cap::ManageSettings, fn (Request $r) => $a->maintenance()->set($r->input('on'), $r->body['reason'] ?? null, $this->user()) + ['log' => $a->maintenance()->log()], null, $denySettings),
            // Vorgabe für die Anordnung der Kacheln (für alle ohne eigene Anordnung), festgelegt beim Anordnen einer Seite
            new Route('GET', '/admin/tiles', Cap::ManageSettings, fn () => ['defaults' => self::jsonObject(array_map(self::jsonObject(...), $a->tileLayouts()->defaults()))], null, $denySettings),
            new Route('PUT', '/admin/tiles', Cap::ManageSettings, fn (Request $r) => ['page' => $r->input('page'), 'layouts' => self::jsonObject($a->tileLayouts()->saveDefault($r->body))], null, $denySettings),
            new Route('DELETE', '/admin/tiles', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->tileLayouts()->resetDefault($r->query['page'] ?? null);
                return ['page' => $r->query['page'], 'layouts' => new \stdClass()];
            }, null, $denySettings),
            // Eigene Namen je weiterer Sprache (Einrichten auf …): jede Art verlangt ihr eigenes Recht (TranslationService::KINDS)
            // Alle Übersetzungen an einer Stelle (Einstellungen → Sprachen): nur Arten, die man pflegen darf
            new Route('GET', '/admin/translations', Cap::ManageSettings, fn (Request $r) => (new TranslationOverview($a))->describe($this->user(), $r->query['locale'] ?? null), null, $denySettings),
            new Route('PUT', '/admin/translations', TranslationService::capabilities(), fn (Request $r) => ['translations' => self::jsonObject($a->translations()->save($this->user(), $r->body['locale'] ?? null, $r->body['items'] ?? null))]),
            new Route('GET', '/admin/navigation', Cap::ManageSettings, fn () => $a->navigation()->describe(), null, $denySettings),
            new Route('PUT', '/admin/navigation', Cap::ManageSettings, fn (Request $r) => $a->navigation()->save((array) $r->body), null, $denySettings),
            new Route('GET', '/admin/settings', Cap::ManageSettings, fn () => $a->settingsService()->get(), null, $denySettings),
            // Zugang beantragen (Issue #314): ein/aus und vorgeschlagene Rolle
            new Route('GET', '/admin/registration', Cap::ManageSettings, fn () => $a->registrations()->settings(), null, $denySettings),
            new Route('PUT', '/admin/registration', Cap::ManageSettings, fn (Request $r) => $a->registrations()->updateSettings($r->body), null, $denySettings),
            // Push (Issue #19): Voraussetzungen, Zahl der Abos, Uhrzeit der Erinnerung; Benachrichtigung am Geburtstag
            new Route('GET', '/admin/push', Cap::ManageSettings, fn () => $a->push()->adminStatus(), null, $denySettings),
            new Route('PATCH', '/admin/push', Cap::ManageSettings, function (Request $r) use ($a) {
                if ($r->has('reminder_hour')) {
                    $a->push()->setReminderHour($r->input('reminder_hour'));
                }
                if ($r->has('birthday_notify') || $r->has('birthday_hour')) {
                    $a->birthdays()->setNotify($r->input('birthday_notify'), $r->input('birthday_hour'));
                }
                return $a->push()->adminStatus();
            }, null, $denySettings),
            // Geburtstage (Issue #1): wie viele Tage im Voraus die Karte „Anstehende Geburtstage“ einen Geburtstag zeigt
            new Route('GET', '/admin/birthdays', Cap::ManageSettings, fn () => $a->birthdays()->settings(), 'birthdays', $denySettings),
            new Route('PATCH', '/admin/birthdays', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->birthdays()->setUpcomingDays($r->input('upcoming_days'));
                return $a->birthdays()->settings();
            }, 'birthdays', $denySettings),
            new Route('PATCH', '/admin/settings', Cap::ManageSettings, fn (Request $r) => $a->settingsService()->update($r->body), null, $denySettings),
            // E-Mail (Issue #172): Kompanieadresse und SMTP, Verbindung prüfen, Testmail
            new Route('GET', '/admin/mail', Cap::ManageSettings, fn () => $a->mail()->describe(), null, $denySettings),
            new Route('PATCH', '/admin/mail', Cap::ManageSettings, fn (Request $r) => $a->mail()->update($r->body), null, $denySettings),
            new Route('POST', '/admin/mail/check', Cap::ManageSettings, fn () => $a->mail()->check() + ['settings' => $a->mail()->describe()], null, $denySettings),
            new Route('POST', '/admin/mail/test', Cap::ManageSettings, fn (Request $r) => $a->mail()->sendTest($this->user(), $r->input('to')), null, $denySettings),
            // Rollen (Issue #28): nur Admins (manage_settings lässt sich keiner anderen Rolle geben)
            new Route('GET', '/admin/roles', Cap::ManageSettings, fn () => $this->roles(), null, $denySettings),
            new Route('POST', '/admin/roles', Cap::ManageSettings, function (Request $r) use ($a) {
                $admission = $a->admissions()->prepareRole(null, $r->body);
                $admission($a->roles()->create($r->body)['key']);
                return Response::created($this->roles());
            }, null, $denySettings),
            // Reihenfolge der eigenen Rollen (Einstellungen → Rollen, per Ziehen)
            new Route('PUT', '/admin/roles/order', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->roles()->reorder($r->input('keys'));
                return $this->roles();
            }, null, $denySettings),
            new Route('PATCH', '/admin/roles/{key}', Cap::ManageSettings, function (Request $r) use ($a) {
                // Aufnahme (Anwärter-Rolle, Voraussetzung): erst alles prüfen, dann speichern.
                $key = (string) $r->params['key'];
                $admission = $a->admissions()->prepareRole($key, $r->body);
                $a->roles()->update($key, array_diff_key($r->body, array_flip(AdmissionService::ROLE_FIELDS)));
                $admission($key);
                return $this->roles();
            }, null, $denySettings),
            new Route('DELETE', '/admin/roles/{key}', Cap::ManageSettings, function (Request $r) use ($a) {
                $replacement = $r->query['replacement'] ?? null;
                $a->roles()->delete((string) $r->params['key'], is_string($replacement) ? $replacement : null);
                $a->translations()->repository()->deleteRef('role', (string) $r->params['key']);
                return $this->roles();
            }, null, $denySettings),
            new Route('GET', '/admin/features', Cap::ManageSettings, fn () => $a->features()->describe(), null, $denySettings),
            new Route('PUT', '/admin/features', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->features()->update($r->body);
                return $a->features()->describe();
            }, null, $denySettings),
            new Route('POST', '/admin/calendar/test', Cap::ManageSettings, fn () => $a->settingsService()->testCalendar(), null, $denySettings),
            new Route('POST', '/admin/news/test', Cap::ManageSettings, fn () => $a->settingsService()->testNews(), null, $denySettings),
            // „Mit Google verbinden“: Client speichern, Adresse der Anmeldung bei Google; Rückkehr über die Weiterleitungs-URI des Adapters
            new Route('POST', '/admin/google/connect', Cap::ManageSettings, fn (Request $r) => ['url' => $a->googleConnect()->start($r->input('client_id'), $r->input('client_secret'))], null, $denySettings),
            new Route('POST', '/admin/google/disconnect', Cap::ManageSettings, function () use ($a) {
                $a->googleConnect()->disconnect();
                return $a->settingsService()->get();
            }, null, $denySettings),
            // Bilder, die sich nicht laden ließen: Liste mit Fehlermeldung, alle erneut versuchen
            new Route('GET', '/admin/gallery/failed', Cap::ManageSettings, fn () => ['photos' => $a->gallery()->failedPhotos(), 'total' => $a->gallery()->countFailed()], null, $denySettings),
            new Route('POST', '/admin/gallery/retry', Cap::ManageSettings, fn () => ['retried' => $a->gallery()->retryFailedNow(), 'pending' => $a->gallery()->countPending()], null, $denySettings),
            new Route('POST', '/admin/gallery/sync', Cap::ManageSettings, fn (Request $r) => $a->settingsService()->syncGallery(Input::bool($r->input('only_process'))), null, $denySettings),
            // Alben der App und hochgeladene Bilder (Issue #285)
            new Route('GET', '/admin/gallery/albums', [Cap::ManageSettings, Cap::ManageGallery], fn () => ['albums' => $a->galleryUploads()->albums()], null, $denyRights),
            new Route('POST', '/admin/gallery/albums', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => Response::created($a->galleryUploads()->createAlbum($r->body, $this->user()->id)), null, $denyRights),
            new Route('GET', '/admin/gallery/albums/{id}', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->album($r->id()), null, $denyRights),
            new Route('PATCH', '/admin/gallery/albums/{id}', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->updateAlbum($r->id(), $r->body, $this->user()->id), null, $denyRights),
            new Route('DELETE', '/admin/gallery/albums/{id}', [Cap::ManageSettings, Cap::ManageGallery], function (Request $r) use ($a) {
                $a->galleryUploads()->deleteAlbum($r->id());
                return ['deleted' => true];
            }, null, $denyRights),
            new Route('POST', '/admin/gallery/albums/{id}/photos', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => Response::created($a->galleryUploads()->upload($r->id(), $r->input('file'), Input::bool($r->input('intern')))), null, $denyRights),
            new Route('DELETE', '/admin/gallery/photos/{id}', [Cap::ManageSettings, Cap::ManageGallery], function (Request $r) use ($a) {
                $a->galleryUploads()->deletePhoto($r->id(), $this->user());
                return ['deleted' => true];
            }, null, $denyRights),
        ];
    }
}
