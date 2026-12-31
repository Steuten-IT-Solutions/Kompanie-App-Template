<?php

declare(strict_types=1);

namespace KompanieApp\Core\Update;

use KompanieApp\Core\App;
use KompanieApp\Core\Telemetry\Code;

/**
 * Statusmeldungen an uns (Format 3, Issue #20 und #175) – nur mit Zustimmung der Kompanie (Einstellung
 * status_reports). Stündlich ein Lebenszeichen, schwere Fehler sofort (siehe Telemetry\Telemetry).
 *
 * Inhalt abschließend (docs/OFFENE-PUNKTE.md, Abschnitt 4): Installations-ID, Kompanie, Version,
 * Variante, PHP-Version, Datenbank, Ampel je Bereich (nur Schlüssel und Stufe), Fehlercodes der
 * letzten 24 Stunden mit Anzahl und Ursache (Telemetry\Detail, z. B. „ics_http_404“), Art und letzter
 * Lauf der Hintergrundaufgaben, eingeschaltete Bereiche, Ergebnis des letzten Updates und
 * Galerie-Abgleichs, ob es ein Testsystem ist, im Lebenszeichen Nutzungszahlen ohne Personenbezug (usage: Konten, aktive Konten, Personen je
 * Bereich; Domain\ActivityService::usage). Keine Namen, keine Benutzer-IDs, keine Adressen, keine Fehlertexte (die
 * stehen nur im Fehlerprotokoll der Installation).
 *
 * Signiert mit HMAC-SHA256 und einem Geheimnis je Installation (Header X-Kompanie-Signature). Das
 * Cockpit lernt das Geheimnis bei der ersten Meldung einer neuen Installation (Feld key, nur bis
 * es die Installation bestätigt hat); danach lehnt es Meldungen mit falscher Signatur ab.
 */
final class StatusReporter
{
    public const TASK = 'status_report';
    public const SETTING = 'status_reports';
    public const INTERVAL = 3600;
    /** Format 3 = Format 2 mit usage im Lebenszeichen (Issue #175); das Cockpit muss es vor der App annehmen. */
    public const FORMAT = 3;

    /** Diese Einstellungen gehören zur Installation und kommen nicht in Sicherungen (Backup::LOCAL_SETTINGS). */
    public const ID_SETTING = 'installation_id';
    public const SECRET_SETTING = 'installation_secret';
    /** Installations-ID, die das Cockpit bestätigt hat (danach wird das Geheimnis nicht mehr mitgesendet). */
    public const REGISTERED_SETTING = 'telemetry_registered';
    /** Letzte Meldung: ['at' => Zeit, 'ok' => bool, 'kind' => heartbeat|event] */
    public const LAST_SETTING = 'telemetry_last';
    /** Zeitpunkt des letzten angenommenen Lebenszeichens */
    public const HEARTBEAT_SETTING = 'telemetry_heartbeat';
    /** Ampel beim letzten Lebenszeichen (um den Sprung auf Rot zu erkennen) */
    public const CHECKS_SETTING = 'telemetry_checks';

    /**
     * Wartungsvertrag laut Cockpit (Antwort auf eine angenommene Meldung): ['until' => JJJJ-MM-TT, 'renewal' => null oder
     * ['date', 'months', 'amountCents', 'currency'], 'at' => Zeit]. Gehört zur Installation (Backup::LOCAL_SETTINGS).
     */
    public const CONTRACT_SETTING = 'maintenance_contract';

    public const HEADER = 'X-Kompanie-Signature';
    /** Signatur der Antwort des Cockpits, mit demselben Geheimnis (Header in Kleinbuchstaben, wie HttpClient sie liefert) */
    public const ANSWER_HEADER = 'x-cockpit-signature';
    private const TIMEOUT = 5;
    /**
     * Lebenszeichen höchstens so oft: Ein vorgezogener Lauf (wegen eines Ereignisses) kurz nach einem
     * Lebenszeichen sendet keins, sonst gehört es zu jedem Lauf (sonst entstünden Lücken von fast zwei Stunden).
     */
    private const HEARTBEAT_MIN_GAP = 600;
    private const LEVELS = ['ok', 'warn', 'error', 'off'];
    /** Untere Grenze für freien Speicherplatz (wie die Statusseite) */
    private const DISK_LOW = 200 * 1024 * 1024;

    public function __construct(private readonly App $app)
    {
    }

    public function enabled(): bool
    {
        return (bool) $this->app->settings->get(self::SETTING, false) && $this->url() !== ''
            // Gemeinsames Paket: Ohne Update-Schlüssel weiß niemand, zu welcher Kompanie die Meldung gehört.
            && UpdateKey::identified($this->app->settings, $this->app->packageConfig);
    }

    /**
     * Genau das, was als Lebenszeichen gesendet wird (auch zum Anzeigen in der App), ohne das
     * Geheimnis für die erste Meldung.
     *
     * @return array<string, mixed>
     */
    public function payload(string $kind = 'heartbeat', ?Code $event = null, string $detail = ''): array
    {
        $a = $this->app;
        $last = $a->settings->get('update_last');
        $gallery = $a->gallery()->status();
        $data = [
            'format' => self::FORMAT,
            'installation' => $this->installationId(),
            'kompanie' => UpdateKey::kompanie($a->settings, $a->packageConfig),
            'version' => $a->env->version(),
            'variant' => $a->env->variant(),
            'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'database' => $a->db->driver(),
            'kind' => $kind,
            'checks' => $this->checks(),
            'errors' => (object) $a->telemetry()->errors(),
            'details' => (object) array_map(static fn (array $d): object => (object) $d, $a->telemetry()->details()),
            'cron' => ['kind' => $a->scheduler->kind(), 'last' => $this->lastTaskRun()],
            'features' => array_keys(array_filter($a->features()->all())),
            // Nutzungszahlen (Issue #175): nur Summen, nur im Lebenszeichen.
            ...($kind === 'heartbeat' ? ['usage' => $a->activity()->usage()] : []),
            'update' => is_array($last) ? ['ok' => (bool) ($last['ok'] ?? false), 'at' => (int) ($last['at'] ?? 0), 'to' => (string) ($last['to'] ?? '')] : null,
            'updateCheckOk' => (string) (((array) $a->settings->get('update_state', []))['error'] ?? '') === '',
            'gallery' => $a->gallery()->isConfigured() ? ['ok' => ($gallery['error'] ?? '') === '', 'at' => (int) ($gallery['last_sync'] ?? 0)] : null,
            // Wartungsmodus (Issue #42): nur ob, nie die Begründung (Freitext gehört nicht in Statusmeldungen).
            'maintenance' => $a->maintenance()->active(),
            // Testsystem (Einstellungen → Testsystem): Das Cockpit zeigt die Installation gekennzeichnet an.
            'test' => $a->testCopy,
            'sent' => $a->time()->timestamp(),
            'nonce' => bin2hex(random_bytes(8)),
        ];
        if ($event !== null) {
            $data['event'] = $event->value;
            if ($detail !== '') {
                $data['detail'] = $detail;
            }
        }
        return $data;
    }

    /** Zeitpunkt der letzten Meldung und ob sie angenommen wurde (für Einstellungen → Zustand und Updates). */
    public function last(): ?array
    {
        $last = $this->app->settings->get(self::LAST_SETTING);
        return is_array($last) && isset($last['at']) ? ['at' => (int) $last['at'], 'ok' => (bool) ($last['ok'] ?? false), 'kind' => (string) ($last['kind'] ?? 'heartbeat')] : null;
    }

    /**
     * Stündliche Aufgabe, bei schweren Fehlern vorgezogen: erst wartende Ereignisse, dann das Lebenszeichen.
     * Jede Meldung wird einzeln versucht und nicht sofort wiederholt. Ereignisse, die das Cockpit nicht
     * erreicht haben oder später annehmen kann, bleiben bis zum nächsten Lauf liegen; endgültig abgelehnte
     * (z. B. 400) werden verworfen, damit sie nichts blockieren.
     */
    public function runTask(): void
    {
        if (!$this->enabled()) {
            return;
        }
        $t = $this->app->telemetry();
        try {
            $this->watchChecks();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Ampel für die Statusmeldung nicht geprüft: ' . $e->getMessage());
        }
        $failure = null;
        $keep = [];
        $pending = [];
        foreach ($t->pendingDetails(true) as $value => $detail) {
            $code = Code::from($value);
            $pending[] = $code;
            [$ok, $retry, $error] = $this->send($this->payload('event', $code, $detail));
            if (!$ok) {
                $failure ??= $error;
                if ($retry) {
                    $keep[] = $code;
                }
            }
        }
        $t->finishPending($pending, $keep);
        $now = $this->app->time()->timestamp();
        if ($now - (int) $this->app->settings->get(self::HEARTBEAT_SETTING, 0) >= self::HEARTBEAT_MIN_GAP) {
            [$ok, , $error] = $this->send($this->payload());
            if ($ok) {
                $this->app->settings->set(self::HEARTBEAT_SETTING, $now);
            } else {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw new \RuntimeException($failure);
        }
    }

    /** Signatur über den gesendeten Text (für Tests und das Cockpit nachvollziehbar). */
    public static function sign(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: bool, 1: bool, 2: string} angenommen, später erneut versuchen, Fehlermeldung (fürs Protokoll)
     */
    private function send(array $data): array
    {
        $s = $this->app->settings;
        $id = (string) $data['installation'];
        if ($s->get(self::REGISTERED_SETTING) !== $id) {
            $data['key'] = $this->secret();
        }
        $body = (string) json_encode($data, JSON_UNESCAPED_SLASHES);
        $kind = (string) $data['kind'];
        try {
            $res = $this->app->http->request('POST', $this->url(), [
                'Content-Type' => 'application/json',
                self::HEADER => self::sign($body, $this->secret()),
            ], $body, self::TIMEOUT);
        } catch (\Throwable $e) {
            $s->set(self::LAST_SETTING, ['at' => $data['sent'], 'ok' => false, 'kind' => $kind]);
            return [false, true, 'Statusmeldung nicht gesendet: ' . $e->getMessage()];
        }
        $status = (int) $res['status'];
        $ok = $status >= 200 && $status < 300;
        $s->set(self::LAST_SETTING, ['at' => $data['sent'], 'ok' => $ok, 'kind' => $kind]);
        if ($ok) {
            if (isset($data['key'])) {
                $s->set(self::REGISTERED_SETTING, $id);
            }
            $this->takeContract($res, (string) $data['nonce']);
            return [true, false, ''];
        }
        // Das Cockpit kennt die Installation nicht (mehr), z. B. nach einem Neuaufbau: beim nächsten
        // Mal das Geheimnis wieder mitsenden. Eine bekannte Installation mit anderem Geheimnis lehnt es ab.
        $body = json_decode((string) $res['body'], true);
        $code = is_array($body) ? (string) ($body['code'] ?? '') : '';
        if ($status === 409 && $code === 'unknown_installation') {
            $s->delete(self::REGISTERED_SETTING);
        }
        // Später erneut: Server- und Netzfehler, zu viele Meldungen, unbekannte Installation, Signatur.
        $retry = $status >= 500 || $status === 429 || $status === 401 || ($status === 409 && $code === 'unknown_installation');
        return [false, $retry, 'Statusmeldung nicht angenommen (HTTP ' . $status . ($code !== '' ? ', ' . $code : '') . ').'];
    }

    /**
     * Wartungsvertrag aus der Antwort des Cockpits übernehmen (docs/STATUSMELDUNGEN.md, „Wartungsvertrag in der
     * Antwort“): nur mit gültiger Signatur über den Text der Antwort und der Nonce dieser Meldung, damit niemand
     * anderes einen Vertrag unterschieben kann. maintenance null = kein Vertrag (Angabe entfernen), fehlt = unbekannt
     * (bisherige Angabe behalten). Ungültige Angaben ändern nichts.
     *
     * @param array{status: int, headers?: array<string, string>, body: string} $res
     */
    private function takeContract(array $res, string $nonce): void
    {
        $body = (string) $res['body'];
        $signature = (string) (($res['headers'] ?? [])[self::ANSWER_HEADER] ?? '');
        if ($signature === '' || !hash_equals(self::sign($body, $this->secret()), $signature)) {
            return;
        }
        $answer = json_decode($body, true);
        if (!is_array($answer) || ($answer['nonce'] ?? null) !== $nonce || !array_key_exists('maintenance', $answer)) {
            return;
        }
        self::storeContract($this->app->settings, $answer['maintenance'], $this->app->time()->timestamp());
    }

    /** Vertrag laut Cockpit speichern (auch aus der Antwort zum Update-Schlüssel): null entfernt ihn, Ungültiges ändert nichts. */
    public static function storeContract(\KompanieApp\Core\Port\Settings $s, mixed $maintenance, int $now): void
    {
        if ($maintenance === null) {
            if ($s->get(self::CONTRACT_SETTING) !== null) {
                $s->delete(self::CONTRACT_SETTING);
            }
            return;
        }
        $contract = self::validContract($maintenance);
        if ($contract !== null) {
            $s->set(self::CONTRACT_SETTING, $contract + ['at' => $now]);
        }
    }

    /**
     * Gespeicherter Wartungsvertrag für Einstellungen → Zustand und Updates, null = keine Angabe vom Cockpit.
     *
     * @return array{until: string, renewal: ?array{date: string, months: int, amountCents: int, currency: string}}|null
     */
    public static function contract(\KompanieApp\Core\Port\Settings $settings): ?array
    {
        return self::validContract($settings->get(self::CONTRACT_SETTING));
    }

    /** @return array{until: string, renewal: ?array{date: string, months: int, amountCents: int, currency: string}}|null */
    private static function validContract(mixed $c): ?array
    {
        $day = static fn (mixed $v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
        if (!is_array($c) || !$day($c['until'] ?? null)) {
            return null;
        }
        $r = $c['renewal'] ?? null;
        if ($r === null) {
            return ['until' => (string) $c['until'], 'renewal' => null];
        }
        if (!is_array($r) || !$day($r['date'] ?? null) || !is_int($r['months'] ?? null) || $r['months'] < 1 || $r['months'] > 120
            || !is_int($r['amountCents'] ?? null) || $r['amountCents'] < 0 || !is_string($r['currency'] ?? null) || preg_match('/^[A-Z]{3}$/', $r['currency']) !== 1) {
            return null;
        }
        return ['until' => (string) $c['until'], 'renewal' => ['date' => $r['date'], 'months' => $r['months'], 'amountCents' => $r['amountCents'], 'currency' => $r['currency']]];
    }

    /** @return array<string, string> Bereich => Stufe, nur bekannte Stufen und einfache Schlüssel */
    private function checks(): array
    {
        $out = [];
        foreach ($this->app->status()->report()['items'] as $item) {
            $key = (string) ($item['key'] ?? '');
            $level = (string) ($item['level'] ?? '');
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) && in_array($level, self::LEVELS, true)) {
                $out[$key] = $level;
            }
        }
        return $out;
    }

    /** Sprung einer Ampel auf Rot und wenig Speicherplatz als Fehler zählen (schwer: sofort melden). */
    private function watchChecks(): void
    {
        $s = $this->app->settings;
        $before = $s->get(self::CHECKS_SETTING);
        $before = is_array($before) ? $before : [];
        $now = $this->checks();
        foreach ($now as $key => $level) {
            if ($level === 'error' && ($before[$key] ?? '') !== 'error') {
                $this->app->telemetry()->record(Code::CheckError, $key, $this->checkText($key));
                break;
            }
        }
        if ($now !== $before) {
            $s->set(self::CHECKS_SETTING, $now);
        }
        $free = @disk_free_space($this->app->files->path('.', false));
        if (is_float($free) && $free < self::DISK_LOW) {
            $this->app->telemetry()->record(Code::DiskLow, '', 'Freier Speicherplatz: ' . (int) round($free / 1024 / 1024) . ' MB');
        }
    }

    /** Text einer Ampel (nur fürs Fehlerprotokoll der Installation, nicht für die Meldung). */
    private function checkText(string $key): string
    {
        foreach ($this->app->status()->report()['items'] as $item) {
            if (($item['key'] ?? '') === $key) {
                return (string) ($item['label'] ?? $key) . ': ' . (string) ($item['text'] ?? '');
            }
        }
        return '';
    }

    private function lastTaskRun(): int
    {
        $v = $this->app->settings->get(App::TASK_RUN_SETTING);
        return is_numeric($v) ? (int) $v : 0;
    }

    /** Zufällige Kennung der Installation (beim ersten Bedarf erzeugt); auch für Fehlermeldungen (Issue #64). */
    public function installationId(): string
    {
        $id = $this->app->settings->get(self::ID_SETTING);
        if (!is_string($id) || !preg_match('/^[0-9a-f]{32}$/', $id)) {
            $id = bin2hex(random_bytes(16));
            $this->app->settings->set(self::ID_SETTING, $id);
        }
        return $id;
    }

    /** Geheimnis der Installation für die Signatur (beim ersten Bedarf erzeugt); auch für Fehlermeldungen. */
    public function secret(): string
    {
        $secret = $this->app->settings->get(self::SECRET_SETTING);
        if (!is_string($secret) || !preg_match('/^[0-9a-f]{64}$/', $secret)) {
            $secret = bin2hex(random_bytes(32));
            $this->app->settings->set(self::SECRET_SETTING, $secret);
        }
        return $secret;
    }

    private function url(): string
    {
        return self::safeUrl($this->app->packageConfig['statusUrl'] ?? '');
    }

    /** Adresse eines Empfängers im Cockpit, nur https (für Tests auch http auf dem eigenen Rechner); sonst leer. */
    public static function safeUrl(mixed $value): string
    {
        $url = trim(is_string($value) ? $value : '');
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || ($parts['host'] ?? '') === '') {
            return '';
        }
        // Nur https (für Tests auch http auf dem eigenen Rechner, wie bei den Update-Paketen).
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        return $scheme === 'https' || ($scheme === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost'], true)) ? $url : '';
    }
}
