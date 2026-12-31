<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Domain\ServerLimits;
use KompanieApp\Core\Domain\StatusService;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\BackupCrypto;
use KompanieApp\Core\Update\StatusReporter;
use KompanieApp\Core\Update\UpdateService;

/** Routen der API (Zustand, Updates und Datensicherung), Teil von Http\Api. */
trait MaintenanceRoutes
{
    /** @return list<Route> */
    private function maintenanceRoutes(): array
    {
        $a = $this->app;
        $denySettings = static fn (): string => I18n::t('Nur Administratoren dürfen Einstellungen ändern.');

        return [
            // Status, Updates, Datensicherung, Einrichtung (Admins)
            new Route('GET', '/admin/status', Cap::ManageSettings, fn () => $a->status()->report() + [
                'updates' => $a->updates()->status(),
                'statusReports' => ['enabled' => (bool) $a->settings->get(StatusReporter::SETTING, false), 'available' => (string) ($a->packageConfig['statusUrl'] ?? '') !== '', 'payload' => $a->statusReporter()->payload(), 'last' => $a->statusReporter()->last()],
                'setupDone' => (bool) $a->settings->get(self::SETUP_SETTING, false),
                // Fehlerprotokoll: bleibt auf dem Server, auch ohne Zustimmung zu den Statusmeldungen
                'errorLog' => $a->telemetry()->log(),
                // Genaue Versionen (PHP, Datenbank, WordPress mit Theme und Plugins) für die Sicherheitsprüfung; nur hier,
                // nicht in items und nicht in statusReports.payload (SoftwareVersions)
                'versions' => $a->softwareVersions()->report(),
            ], null, $denySettings),
            // Anfragen-Protokoll: welche PHP-Anfragen beim Webspace ankommen (RequestLogService)
            new Route('GET', '/admin/request-log', Cap::ManageSettings, fn () => $a->requestLog()->summary(), null, $denySettings),
            new Route('PUT', '/admin/request-log', Cap::ManageSettings, fn (Request $r) => $a->requestLog()->set(Input::bool($r->input('on'))), null, $denySettings),
            new Route('DELETE', '/admin/request-log', Cap::ManageSettings, function () use ($a) {
                $a->requestLog()->clear();
                return $a->requestLog()->summary();
            }, null, $denySettings),
            new Route('DELETE', '/admin/error-log', Cap::ManageSettings, function () use ($a) {
                $a->telemetry()->clearLog();
                return ['errorLog' => []];
            }, null, $denySettings),
            new Route('POST', '/admin/update/check', Cap::ManageSettings, function () use ($a) {
                $a->updates()->check();
                return $a->updates()->status();
            }, null, $denySettings),
            new Route('POST', '/admin/update/install', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updates()->install(is_string($r->input('version')) ? $r->input('version') : '', 'manual', Input::bool($r->input('major')), Input::bool($r->input('without_drive')));
                return ['installed' => $r->input('version')];
            }, null, $denySettings),
            // Update-Paket hochladen statt herunterladen: in Stücken, dann erkennen (muss in der signierten Liste stehen) und einspielen.
            new Route('POST', '/admin/update/upload', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updates()->configured() || throw ApiError::invalid(I18n::t('Diese Installation bekommt keine Updates über die App.'));
                return Response::created($a->updateUploads()->start($r->input('size')));
            }, null, $denySettings),
            new Route('POST', '/admin/update/upload/chunk', Cap::ManageSettings, fn (Request $r) => $a->updateUploads()->chunk($r->input('upload'), $r->input('offset'), $r->input('data')), null, $denySettings),
            new Route('POST', '/admin/update/upload/check', Cap::ManageSettings, function (Request $r) use ($a) {
                $uploads = $a->updateUploads();
                try {
                    return $a->updates()->identifyUpload($uploads->file($r->input('upload')));
                } catch (ApiError $e) {
                    $uploads->remove($r->input('upload'));
                    throw $e;
                }
            }, null, $denySettings),
            new Route('POST', '/admin/update/upload/install', Cap::ManageSettings, function (Request $r) use ($a) {
                $uploads = $a->updateUploads();
                $upload = $r->input('upload');
                try {
                    $version = $a->updates()->installUpload($uploads->file($upload), Input::bool($r->input('major')), Input::bool($r->input('without_drive')));
                } catch (ApiError $e) {
                    // Nach „Trotzdem aktualisieren?“ (Sicherung in Google Drive gescheitert) noch einmal mit derselben Datei
                    if ($e->errorCode !== UpdateService::DRIVE_FAILED) {
                        $uploads->remove($upload);
                    }
                    throw $e;
                }
                $uploads->remove($upload);
                return ['installed' => $version];
            }, null, $denySettings),
            new Route('POST', '/admin/update/upload/cancel', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updateUploads()->remove($r->input('upload'));
                return ['cancelled' => true];
            }, null, $denySettings),
            // Automatisches Update, zurückgestellt, weil die Sicherung in Google Drive scheiterte: trotzdem einspielen oder verwerfen.
            new Route('POST', '/admin/update/held', Cap::ManageSettings, function () use ($a) {
                $version = (string) ($a->updates()->status()['held']['version'] ?? '');
                $a->updates()->installHeld();
                return ['installed' => $version];
            }, null, $denySettings),
            new Route('DELETE', '/admin/update/held', Cap::ManageSettings, function () use ($a) {
                $a->updates()->dismissHeld();
                return $a->updates()->status();
            }, null, $denySettings),
            new Route('POST', '/admin/update/rollback', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updates()->rollback(is_string($r->input('version')) ? $r->input('version') : '', Input::bool($r->input('without_drive')));
                return ['installed' => $r->input('version')];
            }, null, $denySettings),
            // Leichter Abruf für die Fortschrittsanzeige während eines Updates (running, progress).
            new Route('GET', '/admin/update', Cap::ManageSettings, fn () => $a->updates()->status(), null, $denySettings),
            // „Was ist neu“: Änderungen, die hier noch nicht installiert sind.
            new Route('GET', '/admin/update/changelog', Cap::ManageSettings, fn () => $a->updates()->newerChanges(), null, $denySettings),
            new Route('PATCH', '/admin/update', Cap::ManageSettings, function (Request $r) use ($a) {
                if ($r->has('auto')) {
                    $a->updates()->setAuto(Input::bool($r->input('auto')));
                }
                if ($r->has('channel')) {
                    $a->updates()->setChannel(is_string($r->input('channel')) ? $r->input('channel') : '');
                }
                if ($r->has('status_reports')) {
                    $on = Input::bool($r->input('status_reports'));
                    $a->settings->set(StatusReporter::SETTING, $on);
                    if (!$on) {
                        // Ohne Zustimmung auch keine Fehlerzähler mehr aufheben.
                        $a->telemetry()->forget();
                    }
                }
                $a->scheduleTasks();
                return $a->updates()->status();
            }, null, $denySettings),
            // Update-Schlüssel der Kompanie (nur gemeinsames Paket, ADR 0013)
            new Route('PUT', '/admin/update/key', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updates()->setKey(is_string($r->input('key')) ? $r->input('key') : '');
                return $a->updates()->status();
            }, null, $denySettings),
            new Route('GET', '/admin/backup', Cap::ManageSettings, function (Request $r) use ($a) {
                $backup = $a->backup ?? throw new ApiError(404, 'not_available', I18n::t('Die Datensicherung gibt es in dieser Installation nicht.'));
                $data = ($r->queryFlag('change_log') ? $backup->withChangeLog() : $backup)->export();
                $a->settings->set(StatusService::BACKUP_SETTING, $a->time()->timestamp());
                $name = 'sicherung-' . $a->time()->format($a->time()->timestamp(), 'Y-m-d') . '.json';
                return Response::attachment($data, $name);
            }, null, $denySettings),
            new Route('POST', '/admin/backup', Cap::ManageSettings, function (Request $r) use ($a) {
                $backup = $a->backup ?? throw new ApiError(404, 'not_available', I18n::t('Die Datensicherung gibt es in dieser Installation nicht.'));
                if (!$backup->canImport()) {
                    throw new ApiError(404, 'not_available', I18n::t('Eine Sicherung lässt sich hier nicht wiederherstellen.'));
                }
                // In Stücken hochgeladen (/admin/backup/upload, so macht es die App), als Text (JSON) oder als Base64
                // (verschlüsselte Sicherung, mit passphrase).
                $upload = $r->input('upload');
                $base64 = $r->input('backup_base64');
                $data = is_string($base64) ? $base64 : $r->input('backup');
                if (!Input::bool($r->input('confirm')) || (!is_string($data) && !is_string($upload))) {
                    throw ApiError::invalid(I18n::t('Bitte die Sicherung auswählen und das Ersetzen aller Daten bestätigen.'));
                }
                if (is_string($upload)) {
                    $path = $a->backupRestoreUploads()->file($upload);
                    if (function_exists('set_time_limit')) {
                        @set_time_limit(300);
                    }
                    ServerLimits::raiseMemoryForBackup((int) @filesize($path));
                    // Bei einem Fehler hier (z. B. falsches Passwort) bleibt die Datei für den nächsten Versuch.
                    $data = $a->backupEncryption()->readFile($path, $r->input('passphrase'));
                    $a->backupRestoreUploads()->remove($upload);
                } elseif (is_string($base64)) {
                    $data = $a->backupEncryption()->readUpload($base64, $r->input('passphrase'));
                } elseif (BackupCrypto::isEncrypted($data)) {
                    // Als Text gelesen ist eine verschlüsselte Datei nicht mehr lesbar (Zeichensatz); die App sendet sie als Base64.
                    throw ApiError::invalid(I18n::t('Verschlüsselte Sicherungen bitte als Datei hochladen (backup_base64).'));
                }
                // Hintergrundaufgaben (abhängig von den wiederhergestellten Einstellungen, z. B. Mail oder Updates) plant der
                // nächste Aufruf neu: Der Import löscht tasks_planned (App::upgrade). Nicht hier: Die Einstellungen dieser
                // Anfrage sind noch die alten. Die Aufbewahrungsfrist kommt nie aus einer Sicherung (Backup::LOCAL_SETTINGS).
                try {
                    $backup->import($data);
                } catch (\RuntimeException $e) {
                    throw $e instanceof ApiError ? $e : ApiError::invalid($e->getMessage());
                }
                // Die Einrichtung gehört zur Installation und kommt nicht aus der Sicherung (Backup::LOCAL_SETTINGS). Mit den
                // Daten sind aber Bereiche und ihre Verbindungen zurück: Der Hinweis „Einrichtung starten“ soll nicht bleiben.
                $a->settings->set(self::SETUP_SETTING, true);
                return ['restored' => true];
            }, null, $denySettings),
            // Sicherung zum Wiederherstellen in Stücken hochladen (der Webserver nimmt oft nur kleine Anfragen an), danach
            // POST /admin/backup mit upload.
            new Route('POST', '/admin/backup/upload', Cap::ManageSettings, function (Request $r) use ($a) {
                if (!($a->backup?->canImport() ?? false)) {
                    throw new ApiError(404, 'not_available', I18n::t('Eine Sicherung lässt sich hier nicht wiederherstellen.'));
                }
                return Response::created($a->backupRestoreUploads()->start($r->input('size')));
            }, null, $denySettings),
            new Route('POST', '/admin/backup/upload/chunk', Cap::ManageSettings, fn (Request $r) => $a->backupRestoreUploads()->chunk($r->input('upload'), $r->input('offset'), $r->input('data')), null, $denySettings),
            new Route('POST', '/admin/backup/upload/cancel', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->backupRestoreUploads()->remove($r->input('upload'));
                return ['cancelled' => true];
            }, null, $denySettings),
            // Passwort für Sicherungen (verschlüsselte Sicherungen, auch in Google Drive)
            new Route('GET', '/admin/backup/encryption', Cap::ManageSettings, fn () => $a->backupEncryption()->status(), null, $denySettings),
            new Route('PUT', '/admin/backup/encryption', Cap::ManageSettings, fn (Request $r) => $a->backupEncryption()->set($r->input('passphrase'), $r->input('passphrase_confirm')), null, $denySettings),
            new Route('DELETE', '/admin/backup/encryption', Cap::ManageSettings, fn () => $a->backupEncryption()->remove(), null, $denySettings),
            new Route('POST', '/admin/backup/encryption/verify', Cap::ManageSettings, fn (Request $r) => ['ok' => $a->backupEncryption()->verify($r->input('passphrase'))], null, $denySettings),
            // Aufbewahrungsfrist für Ehemalige (Standard aus): Stand mit Vorschau, einstellen
            // Zugang für KI-Assistenten (Plan „MCP-Server“): Schalter (Vorgabe aus), alle Zugänge mit Person, widerrufen
            new Route('GET', '/admin/ai-access', Cap::ManageSettings, fn () => $this->aiAccess(null), null, $denySettings),
            new Route('PUT', '/admin/ai-access', Cap::ManageSettings, fn (Request $r) => ['enabled' => $a->accessTokens()->setEnabled($r->input('enabled'))], null, $denySettings),
            new Route('DELETE', '/admin/ai-access/{id}', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->accessTokens()->revoke($r->id());
                return ['deleted' => true];
            }, null, $denySettings),
            // Verbindung mit einer WordPress-Webseite (Port\SiteLink): Stand, Code zum Verbinden, lösen
            new Route('GET', '/admin/wordpress', Cap::ManageSettings, fn () => $this->siteLink()->status(), null, $denySettings),
            new Route('POST', '/admin/wordpress/code', Cap::ManageSettings, function () {
                $this->requireAdminForSiteLink();
                try {
                    return $this->siteLink()->createCode();
                } catch (\DomainException $e) {
                    throw ApiError::invalid($e->getMessage());
                }
            }, null, $denySettings),
            new Route('DELETE', '/admin/wordpress', Cap::ManageSettings, function () {
                $this->requireAdminForSiteLink();
                $this->siteLink()->disconnect();
                return $this->siteLink()->status();
            }, null, $denySettings),
            // Schalter „Testsystem“ (Port\TestSystem): sperrt Mails und Push, kennzeichnet das App-Symbol
            new Route('GET', '/admin/test-system', Cap::ManageSettings, fn () => $a->testSystemSwitch()->status(), null, $denySettings),
            new Route('PUT', '/admin/test-system', Cap::ManageSettings, fn (Request $r) => $a->testSystemSwitch()->set($r->input('enabled')), null, $denySettings),
            // Name, Texte, Farben und Logo der Installation (Domain\BrandingService), nur in der eigenständigen Version
            new Route('GET', '/admin/branding', Cap::ManageSettings, fn () => $a->branding()->describe(), null, $denySettings),
            new Route('PUT', '/admin/branding', Cap::ManageSettings, fn (Request $r) => $a->branding()->save($r->body), null, $denySettings),
            new Route('PUT', '/admin/branding/logo', Cap::ManageSettings, fn (Request $r) => $a->branding()->saveImages($r->input('images')), null, $denySettings),
            new Route('DELETE', '/admin/branding/logo', Cap::ManageSettings, fn () => $a->branding()->removeImages(), null, $denySettings),
            // Gespeicherte Varianten des Aussehens (Domain\BrandingPresetService)
            new Route('GET', '/admin/branding/presets', Cap::ManageSettings, fn () => $a->brandingPresets()->list(), null, $denySettings),
            new Route('POST', '/admin/branding/presets', Cap::ManageSettings, fn (Request $r) => Response::created($a->brandingPresets()->create($r->input('name'))), null, $denySettings),
            new Route('PATCH', '/admin/branding/presets/{id}', Cap::ManageSettings, fn (Request $r) => $a->brandingPresets()->rename($r->id(), $r->input('name')), null, $denySettings),
            new Route('PUT', '/admin/branding/presets/{id}', Cap::ManageSettings, fn (Request $r) => $a->brandingPresets()->overwrite($r->id()), null, $denySettings),
            new Route('DELETE', '/admin/branding/presets/{id}', Cap::ManageSettings, fn (Request $r) => $a->brandingPresets()->delete($r->id()), null, $denySettings),
            new Route('POST', '/admin/branding/presets/{id}/apply', Cap::ManageSettings, fn (Request $r) => $a->brandingPresets()->apply($r->id()), null, $denySettings),
            new Route('GET', '/admin/former/retention', Cap::ManageSettings, fn () => $a->formerMembers()->retentionStatus(), null, $denySettings),
            new Route('PUT', '/admin/former/retention', Cap::ManageSettings, fn (Request $r) => $a->formerMembers()->setRetention($r->body, Input::bool($r->input('preview'))), null, $denySettings),
            new Route('GET', '/admin/backup/drive', Cap::ManageSettings, fn () => $a->backupUpload()->status(), null, $denySettings),
            new Route('PUT', '/admin/backup/drive', Cap::ManageSettings, function (Request $r) use ($a) {
                $status = $a->backupUpload()->setEnabled(Input::bool($r->input('enabled')));
                $a->scheduleTasks();
                return $status;
            }, null, $denySettings),
            new Route('POST', '/admin/backup/drive/upload', Cap::ManageSettings, function () use ($a) {
                try {
                    return $a->backupUpload()->upload();
                } catch (\RuntimeException $e) {
                    throw $e instanceof ApiError ? $e : new ApiError(502, 'upload_failed', $e->getMessage());
                }
            }, null, $denySettings),
            // Sicherungen auf dem eigenen Server: wöchentlich (Schalter), Liste mit Herunterladen (<App>/sicherung?datei=…),
            // Wiederherstellen und Löschen
            new Route('GET', '/admin/backup/server', Cap::ManageSettings, fn () => $a->serverBackup()->status(), null, $denySettings),
            new Route('PUT', '/admin/backup/server', Cap::ManageSettings, function (Request $r) use ($a) {
                $status = $a->serverBackup()->setEnabled(Input::bool($r->input('enabled')));
                $a->scheduleTasks();
                return $status;
            }, null, $denySettings),
            new Route('POST', '/admin/backup/server/create', Cap::ManageSettings, function () use ($a) {
                try {
                    return $a->serverBackup()->create();
                } catch (\RuntimeException $e) {
                    throw $e instanceof ApiError ? $e : new ApiError(500, 'backup_failed', $e->getMessage());
                }
            }, null, $denySettings),
            new Route('POST', '/admin/backup/server/restore', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->serverBackup()->restore($r->input('id'), Input::bool($r->input('confirm')));
                // wie POST /admin/backup: Bereiche und Verbindungen kommen aus der Sicherung
                $a->settings->set(self::SETUP_SETTING, true);
                return ['restored' => true];
            }, null, $denySettings),
            new Route('POST', '/admin/backup/server/delete', Cap::ManageSettings, fn (Request $r) => $a->serverBackup()->delete($r->input('id')), null, $denySettings),
            // Erster Schritt der Einrichtung beim neutralen Paket (ADR 0012); nach dem Abschluss ist die Basissprache fest
            new Route('PUT', '/admin/setup/language', Cap::ManageSettings, function (Request $r) use ($a) {
                if (!$a->setupBranding()) {
                    throw ApiError::invalid(I18n::t('Die Sprache lässt sich nur während der Einrichtung festlegen.'));
                }
                $a->languages()->chooseBase($r->input('language'), $a->config);
                return ['language' => I18n::base()];
            }, null, $denySettings),
            new Route('POST', '/admin/setup/done', Cap::ManageSettings, function () use ($a) {
                $a->settings->set(self::SETUP_SETTING, true);
                return ['done' => true];
            }, null, $denySettings),
        ];
    }

    private function siteLink(): \KompanieApp\Core\Port\SiteLink
    {
        return $this->app->siteLink ?? throw ApiError::notFound(I18n::t('Verbinden mit WordPress geht nur in der eigenständigen Version.'));
    }

    /** Wer die Webseite verbindet, bestimmt, wer sich als wer anmeldet: nur Admins, nicht jeder mit „Einstellungen“ (das Recht kann auch von der Webseite kommen). */
    private function requireAdminForSiteLink(): void
    {
        if (!$this->user()->isAdmin()) {
            throw ApiError::forbidden(I18n::t('Nur Admins können die App mit WordPress verbinden.'));
        }
    }
}
