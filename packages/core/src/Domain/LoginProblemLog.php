<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\ChangeLog\Item;

/**
 * Anmeldung, die auf einem Gerät nicht ankommt (Http\DeviceReset, loginRepair.ts in der App): Grund im
 * Änderungsprotokoll festhalten, damit Admins sehen, woran es lag, ohne das Gerät in der Hand zu haben.
 *
 * Was die App vom Gerät meldet (Uhrzeit des Geräts, Cookies im Browser erlaubt, installierte App oder Browser, Seite vom
 * Service Worker) und was der Server am Anmelde-Cookie sieht (kam keins an, mehrere, für eine andere Adresse, oder war es
 * ungültig und warum), steht als Felder am Eintrag. Ist im Cookie ein bekanntes Konto genannt, gehört der Eintrag zu dieser
 * Person (Name im Text, Auskunft und Löschen wie bei anderen Einträgen über sie).
 *
 * Die Adresse ist ohne Anmeldung erreichbar; damit niemand das Protokoll füllt, entstehen höchstens DAY_MAX Einträge je
 * Tag (Zähler in den Einstellungen).
 */
final class LoginProblemLog
{
    /** reset: nach der Anmeldung nicht angemeldet, Daten zurückgesetzt; hint: auch danach nicht, Hinweis gezeigt */
    public const STEPS = ['reset', 'hint'];
    public const DAY_MAX = 30;
    public const DAY_SETTING = 'login_problem_day';
    /** Abweichung der Uhr am Gerät, die noch als „stimmt“ gilt (Laufzeit der Anfrage, kleine Gangfehler) */
    public const CLOCK_OK = 120;

    /** Gründe, aus denen WordPress ein Anmelde-Cookie ablehnt (Aktionen auth_cookie_*), und der der eigenständigen Version */
    private const REASONS = [
        'malformed' => 'beschädigt (Aufbau stimmt nicht)',
        'expired' => 'abgelaufen',
        'bad_username' => 'Benutzer unbekannt',
        'bad_hash' => 'Prüfsumme falsch (z. B. Passwort inzwischen geändert)',
        'bad_session_token' => 'Sitzung auf dem Server beendet oder unbekannt',
        'unknown_session' => 'Sitzung auf dem Server beendet oder unbekannt',
        'valid' => 'gültig',
    ];

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @param array<string, mixed> $client Angaben der App: clientTime (ms), cookieEnabled, standalone, controlled
     * @param array{sent: int, other: int, reason: ?string} $server Anmelde-Cookies mit dem erwarteten Namen, mit einem
     *        ähnlichen Namen (andere Adresse der Seite), Ergebnis der Prüfung des ersten (null: keins angekommen)
     */
    public function note(string $step, array $client, array $server, ?int $userId, string $userAgent): void
    {
        if (!in_array($step, self::STEPS, true) || !$this->underLimit()) {
            return;
        }
        $name = '';
        if ($userId !== null) {
            try {
                $name = $this->app->users->find($userId)?->name ?? '';
            } catch (\Throwable) {
                $name = '';
            }
        }
        $label = $name === '' ? 'Anmeldung kam auf einem Gerät nicht an' : 'Anmeldung von ' . $name . ' kam auf einem Gerät nicht an';
        $fields = self::fields($step, $client, $server, $this->app->time()->timestamp(), $userAgent);
        $this->app->changeLog()->recordMany(ChangeLogService::SYSTEM, 'app', [
            ['event', null, new Item('Anmeldung', '', mb_substr($label, 0, 191), $fields, [], [], $name === '' ? null : $userId), true],
        ]);
    }

    /**
     * Felder des Eintrags (Anzeigename => Text). Rein, damit sie sich ohne Datenbank testen lassen.
     *
     * @param array<string, mixed> $client
     * @param array{sent: int, other: int, reason: ?string} $server
     * @return array<string, string>
     */
    public static function fields(string $step, array $client, array $server, int $now, string $userAgent): array
    {
        $fields = [
            'Ablauf' => $step === 'hint'
                ? 'Auch nach dem Zurücksetzen nicht angemeldet; die App zeigt den Hinweis zu Uhrzeit und Cookies'
                : 'Nach der Anmeldung nicht angemeldet; die App hat ihre Daten auf dem Gerät zurückgesetzt',
            'Anmelde-Cookie' => self::cookieText($server),
            'Uhr am Gerät' => self::clockText($client['clientTime'] ?? null, $now),
            'Cookies im Browser' => self::flag($client['cookieEnabled'] ?? null, 'erlaubt', 'gesperrt'),
            'Geöffnet als' => self::flag($client['standalone'] ?? null, 'installierte App', 'Seite im Browser'),
            'Seite aus dem Speicher' => self::flag($client['controlled'] ?? null, 'ja (Service Worker)', 'nein'),
        ];
        $agent = trim($userAgent);
        if ($agent !== '') {
            $fields['Browser'] = $agent;
        }
        return $fields;
    }

    /** @param array{sent: int, other: int, reason: ?string} $server */
    private static function cookieText(array $server): string
    {
        $parts = [];
        if ($server['sent'] === 0) {
            $parts[] = 'nicht angekommen (der Browser hat es nicht gespeichert oder schickt es nicht mit)';
        } else {
            $reason = self::REASONS[$server['reason'] ?? ''] ?? 'ungültig';
            $parts[] = 'angekommen, ' . $reason;
            if ($server['sent'] > 1) {
                $parts[] = $server['sent'] . '-mal mit demselben Namen (ein altes überdeckt evtl. das neue)';
            }
        }
        if ($server['other'] > 0) {
            $parts[] = $server['other'] . ' für eine andere Adresse der Seite';
        }
        return implode('; ', $parts);
    }

    private static function clockText(mixed $clientMs, int $now): string
    {
        if (!is_int($clientMs) && !is_float($clientMs)) {
            return 'unbekannt';
        }
        $diff = (int) round($clientMs / 1000) - $now;
        if (abs($diff) <= self::CLOCK_OK) {
            return 'stimmt';
        }
        $abs = abs($diff);
        $amount = match (true) {
            $abs >= 2 * 86400 => (int) round($abs / 86400) . ' Tage',
            $abs >= 2 * 3600 => (int) round($abs / 3600) . ' Stunden',
            default => (int) round($abs / 60) . ' Minuten',
        };
        return 'geht ' . $amount . ($diff > 0 ? ' vor' : ' nach');
    }

    private static function flag(mixed $value, string $yes, string $no): string
    {
        return is_bool($value) ? ($value ? $yes : $no) : 'unbekannt';
    }

    /** Höchstens DAY_MAX Einträge je Tag; zählt den Eintrag mit. */
    private function underLimit(): bool
    {
        try {
            $today = gmdate('Y-m-d', $this->app->time()->timestamp());
            $stored = (string) $this->app->settings->get(self::DAY_SETTING, '');
            [$day, $count] = array_pad(explode('|', $stored, 2), 2, '0');
            $count = $day === $today ? (int) $count : 0;
            if ($count >= self::DAY_MAX) {
                return false;
            }
            $this->app->settings->set(self::DAY_SETTING, $today . '|' . ($count + 1));
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
