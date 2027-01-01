<?php

declare(strict_types=1);

namespace KompanieApp\Core\Update;

use KompanieApp\Core\App;
use KompanieApp\Core\Domain\Time;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\BackupProvider;
use KompanieApp\Core\Port\FileStorage;
use KompanieApp\Core\Port\HttpClient;
use KompanieApp\Core\Port\Settings;
use KompanieApp\Core\Port\UpdateTarget;
use KompanieApp\Core\Telemetry\Code;
use KompanieApp\Core\Telemetry\Detail;
use KompanieApp\Core\Telemetry\Telemetry;

/**
 * Updates der Installation: Update-Liste prüfen, passende Version wählen, Paket laden und
 * prüfen (Signatur der Liste, SHA-256 und Größe des Pakets), vorher sichern, einspielen.
 *
 * Gesichert wird vor jedem Update auf dem Server und, wenn eingeschaltet, zusätzlich in Google Drive (OffsiteBackup).
 * Scheitert nur Google Drive, wird nicht eingespielt, sondern nachgefragt: von Hand mit 409 drive_backup_failed (die App
 * fragt „Trotzdem aktualisieren?“), automatisch zurückgestellt (status()['held']), bis ein Admin entscheidet oder es
 * am nächsten Tag klappt.
 *
 * - Automatisch (täglich): neue Versionen derselben Hauptversion im eingestellten Kanal.
 * - Zurückgezogene Version: automatisch zurück auf die Version des Kanals.
 * - Von Hand: „Jetzt aktualisieren“, eine ältere Version wählen (Zurückrollen; diese Version
 *   wird dann beim automatischen Update übersprungen, bis eine neuere erscheint), neue Hauptversion.
 */
final class UpdateService
{
    public const TASK = 'update_check';
    public const INTERVAL = 86400;
    /** type in changelog.json (scripts/updates.php --changelog) */
    public const CHANGELOG_TYPE = 'changelog';
    private const STATE = 'update_state';
    /** Changelog der neuesten Version, gekürzt auf das, was neuer ist als die installierte: {version, versionen, unveroeffentlicht} */
    private const CHANGELOG = 'update_changelog';
    private const LAST = 'update_last';
    private const AUTO = 'update_auto';
    private const SKIP = 'update_skip';
    private const CHANNEL = 'update_channel';
    /** Zuletzt den Admins gemeldete neue Version (takeNotice) */
    private const NOTICE = 'update_notified';
    /** Zuletzt gemeldetes selbst eingespieltes Update: Zeitpunkt aus LAST (takeInstalledNotice) */
    private const NOTICE_INSTALLED = 'update_installed_notified';
    /** Zurückgestelltes automatisches Update: {version, kind, at, error} */
    public const HELD = 'update_held';
    public const DRIVE_FAILED = 'drive_backup_failed';
    /** Laufendes Update für die Fortschrittsanzeige: {version, step, steps, at, done?, total?, estimate?, file?} */
    private const PROGRESS = 'update_progress';
    private const MAX_BACKUPS = 5;

    /**
     * @param array{kompanie?: string, updatesUrl?: string, trustedKeys?: array<string, string>, updateKey?: bool} $config aus update.json des Pakets
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly HttpClient $http,
        private readonly FileStorage $files,
        private readonly Time $time,
        private readonly string $currentVersion,
        private readonly ?UpdateTarget $target,
        private readonly ?BackupProvider $backup,
        private readonly array $config,
        /** Fehlercodes für die Statusmeldungen (Issue #20), nur mit Zustimmung */
        private readonly ?Telemetry $telemetry = null,
        private readonly ?OffsiteBackup $offsite = null,
        /** Nur beim gemeinsamen Paket: Versionen gibt es mit dem Schlüssel der Kompanie beim Cockpit (ADR 0013) */
        private readonly ?UpdateKey $key = null,
    ) {
    }

    /** Ob Updates hier möglich sind (Paket mit Update-Adresse, Adapter kann einspielen). */
    public function configured(): bool
    {
        return $this->target !== null && $this->updatesUrl() !== '' && Version::valid($this->currentVersion);
    }

    /**
     * Gebuchtes Angebot (UpdateList::OFFERS), null = keine Angabe, dann ist alles möglich. Es steht in der zuletzt geprüften
     * Update-Liste; bis zur ersten Prüfung gilt die Angabe im Paket.
     */
    public function offer(): ?string
    {
        if ($this->key !== null) {
            $offer = $this->key->offer();
            return in_array($offer, UpdateList::OFFERS, true) ? $offer : null;
        }
        $list = $this->state()['list'] ?? null;
        $offer = is_array($list) && $this->configured() ? ($list['offer'] ?? null) : ($this->config['offer'] ?? null);
        return in_array($offer, UpdateList::OFFERS, true) ? $offer : null;
    }

    public function channel(): string
    {
        $c = (string) $this->settings->get(self::CHANNEL, 'stable');
        return in_array($c, UpdateList::CHANNELS, true) ? $c : 'stable';
    }

    /**
     * Kanal wählen: stable (freigegebene Versionen) oder early (jede neue Version von develop, zum Testen). Zurück
     * auf stable bleibt eine schon eingespielte early-Version, bis eine neuere freigegeben ist.
     */
    public function setChannel(string $channel): void
    {
        if (!in_array($channel, UpdateList::CHANNELS, true)) {
            throw ApiError::invalid(I18n::t('Unbekannter Kanal: {channel}', ['channel' => $channel]));
        }
        $this->settings->set(self::CHANNEL, $channel);
    }

    public function auto(): bool
    {
        return (bool) $this->settings->get(self::AUTO, true);
    }

    public function setAuto(bool $auto): void
    {
        $this->settings->set(self::AUTO, $auto);
    }

    /**
     * Stand der letzten Prüfung. Gehört die gemerkte Liste zu einer anderen Quelle (nach dem Umstieg auf das gemeinsame Paket
     * die der Kompanie, ADR 0014), zählt nichts davon: weder ihre Versionen noch ihre laufende Nummer.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $state = $this->settings->get(self::STATE, []);
        $state = is_array($state) ? $state : [];
        $kompanie = (string) ($this->config['kompanie'] ?? '');
        $of = is_array($state['list'] ?? null) ? (string) ($state['list']['kompanie'] ?? '') : '';
        return $kompanie !== '' && $of !== '' && $of !== $kompanie ? [] : $state;
    }

    /**
     * Lädt und prüft die Update-Liste.
     *
     * @throws ApiError 502 mit verständlicher Meldung
     */
    public function check(): UpdateList
    {
        $this->requireConfigured();
        $state = ['checked_at' => $this->time->timestamp(), 'error' => '', 'list' => null];
        // Schritt, an dem es scheitert: Ursache für die Statusmeldungen
        $step = 'network';
        try {
            $answer = $this->key?->check();
            if ($answer !== null) {
                StatusReporter::storeContract($this->settings, $answer['maintenance'], $this->time->timestamp());
                $json = $answer['list'] ?? throw new \RuntimeException(I18n::t('Auf dem Update-Server liegt noch keine Version.'));
            } else {
                $res = $this->http->request('GET', $this->updatesUrl(), ['Accept' => 'application/json', 'Cache-Control' => 'no-cache'], null, 20);
                if ($res['status'] !== 200) {
                    $step = 'http_' . $res['status'];
                    throw new \RuntimeException(I18n::t('Die Update-Liste ist nicht erreichbar (HTTP {status}).', ['status' => $res['status']]));
                }
                $json = $res['body'];
            }
            $step = 'signature';
            $payload = SignedEnvelope::open($json, $this->trustedKeys());
            // Beim gemeinsamen Paket steckt das Changelog in der Liste; gespeichert wird es getrennt.
            $changelog = $payload['changelog'] ?? null;
            unset($payload['changelog']);
            $step = 'invalid_list';
            $list = UpdateList::fromPayload($payload);
            if ($answer !== null) {
                $list = $list->only($answer['allowed']);
            }
            $kompanie = (string) ($this->config['kompanie'] ?? '');
            if ($kompanie !== '' && $list->kompanie() !== $kompanie) {
                $step = 'other_kompanie';
                throw new \RuntimeException(I18n::t('Die Update-Liste gehört zu einer anderen Kompanie und wird nicht verwendet.'));
            }
            // Nie eine ältere Liste als die zuletzt gesehene annehmen (Schutz vor dem Unterschieben
            // einer alten, ebenfalls signierten Liste, z. B. mit einer zurückgezogenen Version).
            $previous = (array) ($this->state()['list'] ?? []);
            if ($list->serial() < (int) ($previous['serial'] ?? 0)) {
                $step = 'older_list';
                throw new \RuntimeException(I18n::t('Die Update-Liste ist älter als die zuletzt geladene und wird nicht verwendet.'));
            }
            $state['list'] = $list->toArray();
        } catch (\RuntimeException $e) {
            $state['error'] = $e->getMessage();
            $state['list'] = $this->state()['list'] ?? null;
            $this->settings->set(self::STATE, $state);
            if ($e instanceof UpdateKeyRefused) {
                $step = $e->reason;
            } elseif ($step === 'network') {
                $step = Detail::of($step, Detail::fromMessage($e->getMessage()));
            }
            $this->telemetry?->record(Code::UpdateCheck, $step, $e->getMessage());
            throw ApiError::upstream($e->getMessage());
        }
        $this->settings->set(self::STATE, $state);
        if ($answer === null) {
            $this->loadChangelog($list);
        } elseif (is_array($changelog)) {
            $this->takeChangelog($changelog, $list);
        }
        return $list;
    }

    /**
     * Update-Schlüssel eintragen und gleich nach Versionen sehen. Angenommen ist er auch, wenn es noch keine Version gibt
     * oder das Prüfen danach scheitert (der Fehler steht dann im Stand).
     *
     * @throws ApiError 400, wenn das Cockpit ihn ablehnt
     */
    public function setKey(string $key): void
    {
        if ($this->key === null) {
            throw ApiError::invalid(I18n::t('Diese App braucht keinen Update-Schlüssel.'));
        }
        try {
            $this->key->set($key);
        } catch (UpdateKeyRefused $e) {
            throw ApiError::invalid($e->getMessage());
        } catch (\RuntimeException $e) {
            throw ApiError::upstream($e->getMessage());
        }
        try {
            $this->configured() && $this->check();
        } catch (ApiError) {
        }
    }

    /**
     * Changelog der neuesten Version laden (changelog.json neben der Update-Liste, genauso signiert), damit „Was ist neu“
     * auch Änderungen zeigt, die hier noch nicht installiert sind. Nur ein Zusatz: Fehlt die Datei oder stimmt etwas
     * nicht, bleibt der letzte Stand, und das Update läuft weiter.
     */
    private function loadChangelog(UpdateList $list): void
    {
        $newest = $list->available()[0]['version'] ?? null;
        $url = (string) preg_replace('#/updates\.json$#', '/changelog.json', $this->updatesUrl(), 1, $replaced);
        if ($newest === null || $replaced !== 1 || Version::compare($newest, $this->currentVersion) <= 0) {
            return;
        }
        try {
            $res = $this->http->request('GET', $url, ['Accept' => 'application/json', 'Cache-Control' => 'no-cache'], null, 10);
            if ($res['status'] !== 200) {
                return;
            }
            $payload = SignedEnvelope::open($res['body'], $this->trustedKeys());
        } catch (\RuntimeException) {
            return;
        }
        $this->takeChangelog($payload, $list);
    }

    /** @param array<string, mixed> $payload signiertes Changelog (scripts/updates.php --changelog) */
    private function takeChangelog(array $payload, UpdateList $list): void
    {
        $version = $payload['version'] ?? null;
        if (($payload['type'] ?? null) !== self::CHANGELOG_TYPE || ($payload['kompanie'] ?? null) !== $list->kompanie()
            || !is_string($version) || !Version::valid($version) || !is_array($payload['versionen'] ?? null)) {
            return;
        }
        $this->settings->set(self::CHANGELOG, [
            'version' => $version,
            'versionen' => array_values(array_filter($payload['versionen'], fn (mixed $v): bool => is_array($v)
                && is_string($v['version'] ?? null) && Version::valid($v['version'])
                && Version::compare($v['version'], Version::core($this->currentVersion)) > 0)),
            'unveroeffentlicht' => is_array($payload['unveroeffentlicht'] ?? null) ? $payload['unveroeffentlicht'] : null,
        ]);
    }

    /**
     * Änderungen, die im eingestellten Kanal schon da, hier aber noch nicht installiert sind („Was ist neu“). Im Kanal
     * stable nur bis zur freigegebenen Version; Einträge einer Vorabversion (vorab) nur im Kanal early.
     *
     * @return array{versionen: list<array<string, mixed>>, vorab: array{version: string, abschnitte: list<mixed>}|null}
     */
    public function newerChanges(): array
    {
        $out = ['versionen' => [], 'vorab' => null];
        $state = $this->state();
        $log = $this->settings->get(self::CHANGELOG);
        if (!$this->configured() || !is_array($state['list'] ?? null) || !is_array($log)) {
            return $out;
        }
        $list = UpdateList::fromPayload($state['list']);
        $head = $list->channel($this->channel());
        if ($head === null || Version::compare($head, $this->currentVersion) <= 0) {
            return $out;
        }
        foreach ((array) $log['versionen'] as $v) {
            if (Version::compare($v['version'], Version::core($this->currentVersion)) > 0 && Version::compare($v['version'], Version::core($head)) <= 0) {
                $out['versionen'][] = $v;
            }
        }
        if ($this->channel() === 'early' && is_array($log['unveroeffentlicht'] ?? null) && !$list->isWithdrawn($log['version'])
            && Version::compare($log['version'], $this->currentVersion) > 0 && Version::compare($log['version'], $head) <= 0) {
            $out['vorab'] = ['version' => $log['version'], 'abschnitte' => array_values($log['unveroeffentlicht'])];
        }
        return $out;
    }

    /** @return array<string, mixed> Stand für die Statusseite und die Einstellungen */
    public function status(): array
    {
        $state = $this->state();
        $out = [
            'configured' => $this->configured(),
            // Update-Schlüssel; null: Dieses Paket braucht keinen.
            'key' => $this->key?->status(),
            'current' => $this->currentVersion,
            'channel' => $this->channel(),
            'auto' => $this->auto(),
            'checked_at' => $state['checked_at'] ?? null,
            'error' => (string) ($state['error'] ?? ''),
            'latest' => null,
            'available' => false,
            'major' => false,
            'withdrawn' => false,
            'fallback' => null,
            'maintenance' => null,
            'maintenanceEnded' => false,
            // Wartungsvertrag laut Cockpit (Antwort auf die Statusmeldung): Verlängerung mit Betrag oder Ablauf.
            'contract' => StatusReporter::contract($this->settings),
            'contractEnded' => false,
            'skipped' => false,
            'autoAllowed' => $this->target?->autoUpdateAllowed() ?? false,
            'problems' => [],
            'versions' => [],
            'last' => $this->settings->get(self::LAST),
            'held' => $this->held(),
            'running' => $this->running(),
            'progress' => null,
        ];
        if ($out['running'] && is_array($p = $this->settings->get(self::PROGRESS))) {
            $out['progress'] = ['version' => (string) ($p['version'] ?? ''), 'step' => (string) ($p['step'] ?? ''), 'steps' => array_values((array) ($p['steps'] ?? [])), 'at' => (int) ($p['at'] ?? 0),
                'done' => isset($p['done']) ? (int) $p['done'] : null, 'total' => !empty($p['total']) ? (int) $p['total'] : null, 'estimate' => (bool) ($p['estimate'] ?? false)];
            // Sicherung: Ihre Größe steht erst am Ende fest; geschrieben ist, was schon in der Datei steht.
            $file = (string) ($p['file'] ?? '');
            if ($file !== '' && $file === basename($file)) {
                $path = dirname($this->lockPath()) . '/' . $file;
                clearstatcache(true, $path);
                $out['progress']['done'] = is_file($path) ? (int) filesize($path) : null;
            }
        }
        $contract = $out['contract'];
        $out['contractEnded'] = $contract !== null && $contract['renewal'] === null
            && strcmp(gmdate('Y-m-d', $this->time->timestamp()), $contract['until']) > 0;
        if (!is_array($state['list'] ?? null) || !$this->configured()) {
            return $out;
        }
        $list = UpdateList::fromPayload($state['list']);
        $out['withdrawn'] = $list->isWithdrawn($this->currentVersion);
        // Wartungsabo laut Liste: danach gibt es keine neuen Versionen mehr (die App läuft weiter).
        $out['maintenance'] = $list->maintenance();
        $out['maintenanceEnded'] = $list->maintenanceEnded(gmdate('Y-m-d', $this->time->timestamp()));
        // Updates innerhalb der eigenen Hauptversion, auch wenn der Kanal schon auf eine neuere zeigt.
        $latest = $list->latestFor(Version::major($this->currentVersion), $this->channel());
        if ($out['withdrawn'] && $latest !== null && $latest !== $this->currentVersion) {
            // Ziel des automatischen Wechsels (kann älter sein); null = keine geprüfte Version da.
            $out['fallback'] = $latest;
        }
        if ($latest !== null && Version::compare($latest, $this->currentVersion) > 0) {
            $out['latest'] = $latest;
            $out['available'] = true;
            $out['problems'] = $this->problems((array) $list->entry($latest));
            // Nach dem Zurückrollen wird diese Version beim automatischen Update übersprungen.
            $out['skipped'] = $this->skipped($latest);
        }
        $head = $list->channel($this->channel());
        if ($head !== null && Version::major($head) > Version::major($this->currentVersion)) {
            $out['major'] = true;
            $out['latest'] ??= $head;
            $out['majorVersion'] = $head;
        }
        foreach ($list->available() as $e) {
            if (Version::major($e['version']) === Version::major($this->currentVersion) && $e['version'] !== $this->currentVersion
                && ($this->channel() === 'early' || $list->wasStable($e['version']))) {
                $out['versions'][] = ['version' => $e['version'], 'published' => $e['published'] ?? ''];
            }
        }
        return $out;
    }

    /**
     * Neue Version, auf die die Admins einmal hingewiesen werden (App: Benachrichtigung „Updates“ nach der täglichen
     * Prüfung): verfügbar, nicht gerade automatisch eingespielt, nicht nach dem Zurückrollen übersprungen und noch
     * nicht gemeldet. Wird sie zurückgegeben, gilt sie als gemeldet; eine spätere, neuere Version wird wieder gemeldet.
     *
     * @return array{version: string, major: bool}|null
     */
    public function takeNotice(): ?array
    {
        $s = $this->status();
        $version = $s['latest'];
        if (!$s['configured'] || $s['running'] || !is_string($version) || (!$s['available'] && !$s['major']) || $s['skipped']) {
            return null;
        }
        // In derselben Anfrage gerade eingespielt: status() kennt noch die bisherige Version.
        $last = $s['last'];
        if (is_array($last) && !empty($last['ok']) && ($last['to'] ?? null) === $version) {
            return null;
        }
        if ($this->settings->get(self::NOTICE) === $version) {
            return null;
        }
        $this->settings->set(self::NOTICE, $version);
        return ['version' => $version, 'major' => !$s['available']];
    }

    /**
     * Update, das die App selbst eingespielt hat (automatisch oder Ersatz einer zurückgezogenen Version) und das den
     * Admins noch nicht gemeldet ist. Fragt erst die neue Version (App::upgrade): Dann läuft sie nachweislich, und die
     * Benachrichtigung baut nicht der alte Code, dessen Dateien gerade ersetzt wurden. Von Hand eingespielte Versionen
     * zählen nicht. Läuft bei jeder Anfrage, liest dabei nur Einstellungen und schreibt einmal je Update.
     *
     * @return array{version: string, from: string, withdrawn: bool}|null
     */
    public function takeInstalledNotice(): ?array
    {
        $last = $this->settings->get(self::LAST);
        if (!is_array($last) || empty($last['ok']) || ($last['to'] ?? null) !== $this->currentVersion
            || !in_array($last['kind'] ?? '', ['auto', 'withdrawn'], true)) {
            return null;
        }
        $at = (int) ($last['at'] ?? 0);
        // fresh(): Direkt nach dem Update kommen oft mehrere Anfragen zugleich; nur eine soll melden.
        if ((int) $this->settings->get(self::NOTICE_INSTALLED, 0) === $at || (int) $this->settings->fresh(self::NOTICE_INSTALLED, 0) === $at) {
            return null;
        }
        $this->settings->set(self::NOTICE_INSTALLED, $at);
        return ['version' => $this->currentVersion, 'from' => (string) ($last['from'] ?? ''), 'withdrawn' => $last['kind'] === 'withdrawn'];
    }

    /** Tägliche Aufgabe: Liste prüfen, bei Bedarf automatisch aktualisieren oder zurückrollen. */
    public function runTask(): void
    {
        // Ohne Schlüssel gibt es nichts zu prüfen; die Einstellungen weisen darauf hin.
        if (!$this->configured() || $this->key?->get() === '') {
            return;
        }
        $list = $this->check();
        $target = $list->latestFor(Version::major($this->currentVersion), $this->channel());
        if ($target === null || $target === $this->currentVersion) {
            return;
        }
        if (!$this->target->autoUpdateAllowed()) {
            return; // z. B. in WordPress gesperrt; die Statusseite zeigt verfügbare Versionen trotzdem an
        }
        if ($list->isWithdrawn($this->currentVersion)) {
            // Zurückgezogen: auf die neueste geprüfte Version derselben Hauptversion, auch wenn sie älter ist.
            $this->install($target, 'withdrawn');
            return;
        }
        if (!$this->auto() || Version::compare($target, $this->currentVersion) <= 0 || $this->skipped($target)
            || $this->problems((array) $list->entry($target)) !== []) {
            return;
        }
        $this->install($target, 'auto');
    }

    /**
     * Spielt eine Version aus der geprüften Liste ein.
     *
     * @param string $kind auto, manual, rollback, withdrawn
     * @param bool $allowMajor neue Hauptversion nur ausdrücklich
     * @param bool $withoutDrive auch einspielen, wenn die Sicherung in Google Drive scheitert (nach Rückfrage)
     * @throws ApiError 409 DRIVE_FAILED, wenn nur die Sicherung in Google Drive scheitert
     */
    public function install(string $version, string $kind = 'manual', bool $allowMajor = false, bool $withoutDrive = false): void
    {
        $this->installVersion($version, $kind, $allowMajor, $withoutDrive, null);
    }

    /**
     * Hochgeladenes Paket (UpdateUpload) erkennen: Es muss genau so (SHA-256 und Größe) für diese Installation in der
     * signierten Update-Liste stehen. Vorher wird die Liste neu geladen, damit auch eine gerade erschienene Version
     * erkannt wird; ist sie nicht erreichbar, gilt die zuletzt geprüfte.
     *
     * @return array{version: string, current: string, major: bool, older: bool, released: bool}
     */
    public function identifyUpload(string $path): array
    {
        $this->requireConfigured();
        try {
            $list = $this->check();
        } catch (ApiError $e) {
            $state = $this->state();
            if (!is_array($state['list'] ?? null)) {
                throw $e;
            }
            $list = UpdateList::fromPayload($state['list']);
        }
        clearstatcache(true, $path);
        $hash = (string) hash_file('sha256', $path);
        $size = (int) filesize($path);
        $variant = $this->target->variant();
        $version = null;
        foreach ($list->toArray()['versions'] as $e) {
            $file = is_array($e) ? ($e['files'][$variant] ?? null) : null;
            if (is_array($file) && hash_equals((string) ($file['sha256'] ?? ''), $hash) && (!isset($file['size']) || (int) $file['size'] === $size)) {
                $version = (string) $e['version'];
                break;
            }
        }
        if ($version === null) {
            throw ApiError::invalid(I18n::t(
                'Diese Datei ist kein Update-Paket für diese Installation: Sie steht nicht in der signierten Update-Liste. Bitte das Paket „{file}“ aus den Releases dieser Kompanie nehmen, unverändert.',
                ['file' => "kompanie-app-$variant.zip"],
            ));
        }
        if ($list->isWithdrawn($version)) {
            throw ApiError::invalid(I18n::t('Version {version} wurde zurückgezogen und wird nicht eingespielt.', ['version' => $version]));
        }
        if ($version === $this->currentVersion) {
            throw ApiError::invalid(I18n::t('Version {version} ist schon installiert.', ['version' => $version]));
        }
        return [
            'version' => $version,
            'current' => $this->currentVersion,
            'major' => Version::major($version) > Version::major($this->currentVersion),
            'older' => Version::compare($version, $this->currentVersion) < 0,
            'released' => $list->wasStable($version),
        ];
    }

    /**
     * Hochgeladenes Paket einspielen (wie install(), auch eine noch nicht freigegebene oder ältere Version). Die Datei
     * bleibt liegen; der Aufrufer löscht sie (bei 409 drive_backup_failed erst nach der Rückfrage).
     *
     * @return string eingespielte Version
     */
    public function installUpload(string $path, bool $allowMajor = false, bool $withoutDrive = false): string
    {
        $info = $this->identifyUpload($path);
        $this->installVersion($info['version'], $info['older'] ? 'rollback' : 'manual', $allowMajor, $withoutDrive, $path);
        return $info['version'];
    }

    /** @param string|null $localZip hochgeladenes, schon erkanntes Paket statt Download (dann jeder Kanal) */
    private function installVersion(string $version, string $kind, bool $allowMajor, bool $withoutDrive, ?string $localZip): void
    {
        $this->requireConfigured();
        $state = $this->state();
        if (!is_array($state['list'] ?? null)) {
            $this->check();
            $state = $this->state();
        }
        $list = UpdateList::fromPayload($state['list']);
        $entry = $list->entry($version);
        if ($entry === null || $list->isWithdrawn($version)) {
            throw ApiError::invalid(I18n::t('Version {version} ist nicht verfügbar.', ['version' => $version]));
        }
        if ($localZip === null && $this->channel() === 'stable' && !$list->wasStable($version)) {
            throw ApiError::invalid(I18n::t('Version {version} ist noch nicht für alle freigegeben.', ['version' => $version]));
        }
        if (Version::major($version) > Version::major($this->currentVersion) && !$allowMajor) {
            throw ApiError::invalid(I18n::t('Eine neue Hauptversion wird nur auf ausdrückliche Bestätigung eingespielt.'));
        }
        if (Version::major($version) < Version::major($this->currentVersion)) {
            throw ApiError::invalid(I18n::t('Über eine Hauptversion zurück geht es nur mit der Sicherung vor dem Update.'));
        }
        if ($problems = $this->problems($entry)) {
            throw ApiError::invalid(implode(' ', $problems));
        }
        $file = $entry['files'][$this->target->variant()] ?? null;
        // Nur https (für Tests auch http auf dem eigenen Rechner).
        if (!is_array($file) || !preg_match('#^(https://|http://(127\.0\.0\.1|localhost)[:/])#', (string) ($file['url'] ?? ''))) {
            throw ApiError::invalid(I18n::t('Für diese Installation gibt es in dieser Version kein Paket.'));
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        // Bricht die Verbindung ab (Zeitlimit des Hosters vor PHP, Handy wechselt das Netz), läuft das Update weiter;
        // die App fragt dann status()['running'] ab, bis es fertig ist.
        ignore_user_abort(true);
        // Nur ein Update zur selben Zeit (täglicher Abgleich, zwei Admins, erneuter Klick nach einer
        // Zeitüberschreitung). flock gibt die Sperre auch frei, wenn der Prozess abbricht.
        // Kann das Dateisystem keine Sperren (manche Netzlaufwerke), geht es ohne weiter.
        $lock = @fopen($this->lockPath(), 'c');
        if ($lock === false) {
            throw new ApiError(500, 'update_lock', I18n::t('Die Sperrdatei für Updates lässt sich nicht anlegen (Schreibrechte im Datenverzeichnis?).'));
        }
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            if ($wouldBlock) {
                throw new ApiError(409, 'update_running', I18n::t('Gerade läuft schon ein Update. Bitte in ein paar Minuten den Zustand neu laden.'));
            }
            $lock = null;
        }
        // Klassen, die nach dem Austausch der Dateien noch gebraucht werden, vorher laden.
        class_exists(ApiError::class);
        class_exists(UpdateKey::class);
        class_exists(Version::class);
        class_exists(Code::class);
        class_exists(Detail::class);
        class_exists(I18n::class); // Meldungen bei einem Fehlschlag
        class_exists(StatusReporter::class); // für Telemetry::record (Zustimmung) nach dem Austausch
        $record = ['from' => $this->currentVersion, 'to' => $version, 'kind' => $kind, 'at' => $this->time->timestamp(), 'ok' => false, 'error' => ''];
        // Schritte für die Fortschrittsanzeige (status()['progress']), solange die Sperre gehalten wird.
        $steps = ['download', ...($this->backup !== null ? ['backup'] : []), ...(!$withoutDrive && $this->backup !== null && $this->offsite?->active() ? ['drive'] : []), 'install'];
        $progress = function (string $step, array $extra = []) use ($version, $steps): void {
            $this->settings->set(self::PROGRESS, $extra + ['version' => $version, 'step' => $step, 'steps' => $steps, 'at' => $this->time->timestamp()]);
        };
        $step = 'download';
        try {
            $progress($step);
            $zip = $localZip ?? $this->download($file);
            try {
                $step = 'backup';
                // Größe der letzten Sicherung als Schätzung; geschrieben ist, was schon in der Datei steht (status()).
                $local = $this->backupBefore(static fn (string $tmp, int $estimate) => $progress('backup', ['file' => basename($tmp), 'total' => $estimate, 'estimate' => true]));
                if ($local !== null && !$withoutDrive && $this->offsite?->active()) {
                    $step = 'drive';
                    $at = $this->time->timestamp();
                    $this->backupOffsite($local, static fn (int $done, int $total) => $progress('drive', ['done' => $done, 'total' => $total, 'at' => $at]));
                }
                $step = 'install';
                $progress($step);
                // Danach neu einplanen (App::upgrade). Auch beim Zurückrollen auf eine ältere Version, die
                // diese Einstellung nicht kennt: Kommt später wieder diese Version, plant sie neu ein.
                $this->settings->delete(App::PLAN_SETTING);
                $this->target->install($zip, $version);
            } finally {
                $localZip === null && @unlink($zip);
            }
        } catch (\RuntimeException $e) {
            $this->settings->delete(self::PROGRESS);
            $lock && flock($lock, LOCK_UN);
            $record['error'] = $e->getMessage();
            $this->settings->set(self::LAST, $record);
            if ($step === 'drive' && ($kind === 'auto' || $kind === 'withdrawn')) {
                // Niemand kann gerade nachfragen: zurückstellen, ein Admin entscheidet (installHeld, dismissHeld).
                $this->settings->set(self::HELD, ['version' => $version, 'kind' => $kind, 'at' => $this->time->timestamp(), 'error' => $e->getMessage()]);
            }
            $this->telemetry?->record(Code::UpdateFailed, Detail::of($step, Detail::fromMessage($e->getMessage())), $this->currentVersion . ' → ' . $version . ': ' . $e->getMessage());
            throw $e instanceof ApiError ? $e : ApiError::upstream(I18n::t('Das Update hat nicht geklappt; die bisherige Version läuft weiter. {error}', ['error' => $e->getMessage()]));
        }
        $this->settings->delete(self::PROGRESS);
        $lock && flock($lock, LOCK_UN);
        $record['ok'] = true;
        $this->settings->set(self::LAST, $record);
        $this->settings->delete(self::HELD);
        if ($kind === 'rollback' || $kind === 'withdrawn') {
            $this->telemetry?->record(Code::Rollback, $kind, $this->currentVersion . ' → ' . $version);
        }
        if ($kind === 'rollback') {
            $this->settings->set(self::SKIP, $this->currentVersion);
        } elseif (Version::compare($version, $this->currentVersion) > 0) {
            $this->settings->delete(self::SKIP);
        }
    }

    /** Ob gerade ein Update läuft (ein anderer Prozess hält die Sperre von install()). */
    public function running(): bool
    {
        $path = $this->lockPath();
        $lock = is_file($path) ? @fopen($path, 'r') : false;
        if ($lock === false) {
            return false;
        }
        $free = flock($lock, LOCK_SH | LOCK_NB, $wouldBlock);
        $free && flock($lock, LOCK_UN);
        fclose($lock);
        return !$free && (bool) $wouldBlock;
    }

    private function lockPath(): string
    {
        return $this->files->path('sicherungen/update.lock', false);
    }

    /** Zurück auf eine ältere Version derselben Hauptversion; die jetzige wird danach übersprungen. */
    public function rollback(string $version, bool $withoutDrive = false): void
    {
        if (!Version::valid($version) || Version::compare($version, $this->currentVersion) >= 0) {
            throw ApiError::invalid(I18n::t('Bitte eine ältere Version wählen.'));
        }
        $this->install($version, 'rollback', false, $withoutDrive);
    }

    /** Zurückgestelltes Update trotz fehlender Sicherung in Google Drive einspielen (die auf dem Server ist da). */
    public function installHeld(): void
    {
        $held = $this->held();
        if ($held === null) {
            throw ApiError::invalid(I18n::t('Es gibt kein zurückgestelltes Update.'));
        }
        $this->install($held['version'], $held['kind'], false, true);
    }

    /** Zurückgestelltes Update nicht einspielen; der nächste tägliche Abgleich versucht es wieder mit Google Drive. */
    public function dismissHeld(): void
    {
        $this->settings->delete(self::HELD);
    }

    /** @return array{version: string, kind: string, at: int, error: string}|null */
    private function held(): ?array
    {
        $h = $this->settings->get(self::HELD);
        // Schon auf dieser Version (z. B. von Hand eingespielt): nichts mehr zurückgestellt.
        if (!is_array($h) || !is_string($h['version'] ?? null) || $h['version'] === $this->currentVersion
            || !in_array($h['kind'] ?? null, ['auto', 'withdrawn'], true)) {
            return null;
        }
        return ['version' => $h['version'], 'kind' => $h['kind'], 'at' => (int) ($h['at'] ?? 0), 'error' => (string) ($h['error'] ?? '')];
    }

    /** @return string[] Gründe, warum eine Version hier nicht läuft (in Alltagssprache) */
    public function problems(array $entry): array
    {
        $problems = [];
        $minPhp = (string) ($entry['minPhp'] ?? '8.1');
        if (version_compare(PHP_VERSION, $minPhp, '<')) {
            $problems[] = I18n::t('Die neue Version braucht PHP {min}; auf dem Server läuft PHP {version}. Die PHP-Version lässt sich meist im Kundenmenü des Hosters umstellen.', ['min' => $minPhp, 'version' => PHP_VERSION]);
        }
        $missing = array_values(array_filter((array) ($entry['extensions'] ?? []), static fn ($ext): bool => is_string($ext) && !extension_loaded($ext)));
        if ($missing) {
            $problems[] = I18n::t('Auf dem Server fehlen PHP-Erweiterungen: {extensions}. Sie lassen sich meist im Kundenmenü des Hosters einschalten.', ['extensions' => implode(', ', $missing)]);
        }
        return [...$problems, ...($this->target?->problems($entry) ?? [])];
    }

    /** @param array<string, mixed> $file url, sha256, size */
    private function download(array $file): string
    {
        try {
            $res = $this->http->request('GET', (string) $file['url'], ['Accept' => 'application/octet-stream'] + ($this->key?->headers((string) $file['url']) ?? []), null, 120, $this->key === null);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(I18n::t('Das Paket ließ sich nicht laden: {error}', ['error' => $e->getMessage()]));
        }
        $reason = $this->key !== null ? UpdateKey::reason($res['status'], $res['body']) : '';
        if ($reason !== '') {
            throw new \RuntimeException(UpdateKey::message($reason));
        }
        if ($res['status'] !== 200) {
            throw new \RuntimeException(I18n::t('Das Paket ließ sich nicht laden (HTTP {status}).', ['status' => $res['status']]));
        }
        if (!hash_equals((string) $file['sha256'], hash('sha256', $res['body'])) || (isset($file['size']) && (int) $file['size'] !== strlen($res['body']))) {
            throw new \RuntimeException(I18n::t('Das geladene Paket stimmt nicht mit der signierten Liste überein und wird nicht verwendet.'));
        }
        $path = $this->files->tempFile();
        if (file_put_contents($path, $res['body']) === false) {
            throw new \RuntimeException(I18n::t('Das Paket kann nicht zwischengespeichert werden (Speicherplatz?).'));
        }
        return $path;
    }

    /**
     * Vor jedem Update automatisch sichern (geschützter Bereich, die letzten 5).
     *
     * @param (callable(string, int): void)|null $started mit der vorläufigen Datei und der Größe der letzten Sicherung (0: keine)
     * @return string|null Pfad der Sicherung (null: keine Datensicherung hier)
     */
    private function backupBefore(?callable $started = null): ?string
    {
        if ($this->backup === null) {
            return null;
        }
        // Fortlaufende Nummer vorn (sortiert richtig, auch bei Versionen wie 1.4.0.10 und 1.4.0.9 und
        // mehreren Updates in derselben Sekunde); zufälliger Teil, weil unter WordPress auf nginx der
        // .htaccess-Schutz des Ordners nicht greift.
        $dir = dirname($this->files->path('sicherungen/x', false));
        $seq = 0;
        // Nur Dateien im Format mit Nummer zählen (ältere Namen ohne Nummer gelten als älter).
        $numbered = glob($dir . '/vor-update-[0-9][0-9][0-9][0-9][0-9][0-9]-*.json') ?: [];
        foreach ($numbered as $f) {
            $seq = max($seq, (int) substr(basename($f), strlen('vor-update-'), 6));
        }
        $name = sprintf('vor-update-%06d-%s-%s-%s.json', $seq + 1, gmdate('Ymd-His', $this->time->timestamp()), $this->currentVersion, bin2hex(random_bytes(16)));
        $path = $dir . '/' . $name;
        if (!is_file(dirname($path) . '/index.html')) {
            @file_put_contents(dirname($path) . '/index.html', '');
        }
        // Stück für Stück in die Datei (BackupProvider::exportTo): Mit Fotos, Dokumenten und Anhängen ist die Sicherung
        // schnell größer, als memory_limit erlaubt, wenn sie erst ganz im Speicher entsteht. Erst unter vorläufigem
        // Namen, damit nie eine halbe Sicherung als fertig gilt.
        $tmp = $path . '.tmp';
        // Reste abgebrochener Läufe (z. B. Abbruch durch PHP) entfernen.
        foreach (glob($dir . '/vor-update-*.json.tmp') ?: [] as $stale) {
            @unlink($stale);
        }
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            throw new \RuntimeException(I18n::t('Die Sicherung vor dem Update ließ sich nicht schreiben (Schreibrechte?). Das Update wurde nicht eingespielt.'));
        }
        @chmod($tmp, 0600);
        if ($started !== null) {
            sort($numbered);
            $started($tmp, $numbered ? (int) @filesize(end($numbered)) : 0);
        }
        try {
            $this->backup->exportTo($out);
            if (!fflush($out)) {
                throw new \RuntimeException(I18n::t('Die Sicherung ließ sich nicht schreiben (Speicherplatz?).'));
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($tmp);
            $reason = $e instanceof \JsonException ? I18n::t('Die Sicherung ließ sich nicht erstellen ({error}).', ['error' => $e->getMessage()]) : rtrim($e->getMessage(), '.') . '.';
            throw new \RuntimeException(I18n::t('Sicherung vor dem Update: {reason} Das Update wurde nicht eingespielt.', ['reason' => $reason]), 0, $e);
        }
        fclose($out);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(I18n::t('Die Sicherung vor dem Update ließ sich nicht schreiben (Speicherplatz?). Das Update wurde nicht eingespielt.'));
        }
        $numbered = glob($dir . '/vor-update-[0-9][0-9][0-9][0-9][0-9][0-9]-*.json') ?: [];
        sort($numbered);
        $all = [...array_values(array_diff(glob($dir . '/vor-update-*.json') ?: [], $numbered)), ...$numbered];
        foreach (array_slice($all, 0, max(0, count($all) - self::MAX_BACKUPS)) as $old) {
            @unlink($old);
        }
        return $path;
    }

    /**
     * Die Sicherung vom Server zusätzlich in Google Drive.
     *
     * @param (callable(int, int): void)|null $onProgress hochgeladene Bytes, Größe
     * @throws ApiError 409 DRIVE_FAILED
     */
    private function backupOffsite(string $path, ?callable $onProgress = null): void
    {
        // Hochladen großer Sicherungen dauert: Zeitlimit neu beginnen.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        try {
            $this->offsite?->storeBeforeUpdate($path, $this->currentVersion, $onProgress);
        } catch (\RuntimeException $e) {
            throw new ApiError(409, self::DRIVE_FAILED, I18n::t(
                'Die Sicherung in Google Drive vor dem Update hat nicht geklappt: {error}. Das Update wurde nicht eingespielt; die Sicherung auf dem Server ist da.',
                ['error' => rtrim($e->getMessage(), '.')],
            ));
        }
    }

    private function skipped(string $version): bool
    {
        $skip = (string) $this->settings->get(self::SKIP, '');
        return $skip !== '' && Version::valid($skip) && Version::compare($version, $skip) <= 0;
    }

    private function updatesUrl(): string
    {
        return trim((string) ($this->config['updatesUrl'] ?? ''));
    }

    /** @return array<string, string> */
    private function trustedKeys(): array
    {
        return TrustedKeys::all() + array_filter((array) ($this->config['trustedKeys'] ?? []), 'is_string');
    }

    private function requireConfigured(): void
    {
        if (!$this->configured()) {
            throw new ApiError(503, 'not_configured', I18n::t('Updates sind für diese Installation nicht eingerichtet.'));
        }
    }
}
