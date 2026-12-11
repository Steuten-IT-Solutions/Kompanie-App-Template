<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\JubileeRepository;

/**
 * Jubiläen der Mitgliedschaft (Kachel „Jubiläen“ in der Verwaltung, Issue #574): wer in einem Jahr wie lange Mitglied
 * wird, damit der Vorstand Ehrungen rechtzeitig vorbereitet.
 *
 * Entscheidungen vom 30.11.2026:
 * - Stufen ohne Vorgabe: Die Kompanie trägt sie selbst ein (LEVELS_SETTING, z. B. 25, 40, 50). Ohne Stufen bleibt die
 *   Liste leer, die App zeigt einen Hinweis zum Einrichten.
 * - Nur aktive Mitglieder (Recht member), keine Passiven, keine Ehemaligen. Keine runden Geburtstage.
 * - „Geehrt“ nur abhaken mit Datum (Tabelle jubilee_honors, im Änderungsprotokoll); kein Titel.
 * - Am 1. Januar eine Übersicht an alle, die die Kachel sehen (Benachrichtigungsart jubilees, abschaltbar).
 *
 * Grundlage ist der Eintritt (JoinYearService), unabhängig davon, wem die Person ihn in der Mitgliederliste zeigt: Wer
 * Jubiläen sieht, sieht den Eintritt (wie in der Verwaltung). Ist nur das Jahr eingetragen, zählt der 1. Januar.
 * Rechte: view_jubilees (sehen), manage_jubilees (Stufen einstellen, abhaken).
 */
final class JubileeService
{
    /** Stufen in Jahren, durch Komma getrennt (z. B. „25,40,50“); leer: noch nicht eingerichtet */
    public const LEVELS_SETTING = 'jubilee_levels';
    /** Jahr, für das die Übersicht zum Jahresbeginn schon verschickt ist */
    public const OVERVIEW_SETTING = 'jubilee_overview_year';
    /** Aufgabe: Übersicht zum Jahresbeginn (stündlich geprüft, verschickt einmal im Jahr) */
    public const TASK = 'jubilee_overview';
    /** Höchstens so viele Stufen */
    public const MAX_LEVELS = 20;
    /** Größte Stufe in Jahren */
    public const MAX_YEARS = 100;
    /** Bis zu diesem Tag im Januar wird eine verpasste Übersicht nachgeholt (z. B. wenn am 1. die Aufgaben nicht liefen) */
    private const OVERVIEW_LAST_DAY = 7;

    private ?JubileeRepository $repo = null;

    public function __construct(private readonly App $app)
    {
    }

    public function repository(): JubileeRepository
    {
        return $this->repo ??= new JubileeRepository($this->app->db);
    }

    /** @return list<int> Stufen in Jahren, aufsteigend */
    public function levels(): array
    {
        return self::parseLevels((string) $this->app->settings->get(self::LEVELS_SETTING, ''));
    }

    /** @return array{levels: list<int>} für GET /jubilees/settings */
    public function settings(): array
    {
        return ['levels' => $this->levels()];
    }

    /**
     * Stufen speichern (PATCH /jubilees/settings, manage_jubilees): Liste ganzer Zahlen 1 bis MAX_YEARS oder Text mit
     * Kommas; doppelte fallen weg, sortiert. Beim ersten Einrichten bekommen bestehende Abos die Benachrichtigungsart.
     *
     * @param array<string, mixed> $in
     * @return array{levels: list<int>}
     */
    public function saveSettings(array $in): array
    {
        if (!array_key_exists('levels', $in)) {
            return $this->settings();
        }
        $raw = $in['levels'];
        $parts = is_array($raw) ? $raw : (is_string($raw) ? preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) : null);
        if (!is_array($parts)) {
            throw ApiError::invalid(I18n::t('Bitte die Jubiläen als Jahre angeben, z. B. 25, 40, 50.'));
        }
        $levels = [];
        foreach ($parts as $p) {
            $n = Input::integer($p);
            if ($n === null || $n < 1 || $n > self::MAX_YEARS) {
                throw ApiError::invalid(I18n::t('Bitte nur ganze Jahre von 1 bis {max} angeben.', ['max' => self::MAX_YEARS]));
            }
            $levels[$n] = $n;
        }
        if (count($levels) > self::MAX_LEVELS) {
            throw ApiError::invalid(I18n::t('Höchstens {max} Jubiläen.', ['max' => self::MAX_LEVELS]));
        }
        ksort($levels);
        $before = $this->levels();
        $this->app->settings->set(self::LEVELS_SETTING, implode(',', $levels));
        if ($before === [] && $levels !== []) {
            try {
                $this->app->push()->offerTypeToExisting(PushService::TYPE_JUBILEES);
            } catch (\Throwable $e) {
                error_log('Kompanie-App: Benachrichtigungen „' . PushService::TYPE_JUBILEES . '“ nicht eingeschaltet: ' . $e->getMessage());
            }
        }
        return $this->settings();
    }

    /**
     * Jubiläen eines Jahres: aktive Mitglieder mit Eintritt, deren Mitgliedschaft in diesem Jahr eine der Stufen erreicht,
     * nach Datum (nur Jahr: 1. Januar) und Name.
     *
     * @return array{year: int, levels: list<int>, entries: list<array{user_id: int, name: string, joined: string, years: int, date: string, exact: bool, honor_id: int|null, honored_on: string|null}>}
     */
    public function list(mixed $year = null): array
    {
        $y = $year === null || $year === '' ? $this->currentYear() : Input::integer($year);
        if ($y === null || $y < JoinYearService::MIN_YEAR || $y > $this->currentYear() + 100) {
            throw ApiError::invalid(I18n::t('Bitte ein gültiges Jahr angeben.'));
        }
        return ['year' => $y, 'levels' => $this->levels(), 'entries' => $this->entries($y)];
    }

    /** Offene Jubiläen im laufenden Jahr (Zahl an der Kachel): noch nicht als geehrt abgehakt. */
    public function due(): int
    {
        return count(array_filter($this->entries($this->currentYear()), static fn (array $e): bool => $e['honored_on'] === null));
    }

    /**
     * Als geehrt abhaken (PUT /jubilees/honors, manage_jubilees). Ohne Datum: heute. Gibt es den Haken schon, ändert sich
     * das Datum.
     *
     * @param array<string, mixed> $in user_id, years, date (JJJJ-MM-TT)
     * @return array{id: int, user_id: int, years: int, honored_on: string}
     */
    public function honor(User $actor, array $in): array
    {
        $userId = Input::integer($in['user_id'] ?? null);
        $user = $userId === null ? null : $this->app->users->find($userId);
        if ($user === null || !$user->isMember()) {
            throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        }
        $years = Input::integer($in['years'] ?? null);
        if ($years === null || $years < 1 || $years > self::MAX_YEARS) {
            throw ApiError::invalid(I18n::t('Bitte nur ganze Jahre von 1 bis {max} angeben.', ['max' => self::MAX_YEARS]));
        }
        $today = $this->app->time()->today()->format('Y-m-d');
        $date = $in['date'] ?? null;
        if ($date === null || $date === '') {
            $date = $today;
        }
        if (!Input::isDate($date) || $date > $today || $date < JoinYearService::MIN_YEAR . '-01-01') {
            throw ApiError::invalid(I18n::t('Bitte das Datum der Ehrung angeben (JJJJ-MM-TT, nicht in der Zukunft).'));
        }
        $id = $this->repository()->save($user->id, $years, (string) $date, $actor->id, $this->app->time()->nowUtc());
        return ['id' => $id, 'user_id' => $user->id, 'years' => $years, 'honored_on' => (string) $date];
    }

    /** Haken entfernen (DELETE /jubilees/honors/{id}). */
    public function unhonor(int $id): void
    {
        if (!$this->repository()->delete($id)) {
            throw ApiError::notFound(I18n::t('Eintrag nicht gefunden.'));
        }
    }

    /** Wer Jubiläen sieht (Kachel, Übersicht zum Jahresbeginn). */
    public static function canSee(?User $user): bool
    {
        return $user !== null && $user->can(Capability::ViewJubilees);
    }

    /**
     * Aufgabe jubilee_overview (stündlich): in der ersten Januarwoche ab der Stunde der Geburtstage einmal im Jahr die
     * Übersicht „Dieses Jahr … Jubiläen“ an alle, die Jubiläen sehen. Ohne Stufen oder ohne Jubiläen nichts.
     *
     * @return int Zahl der eingereihten Benachrichtigungen
     */
    public function sendOverview(): int
    {
        if ($this->levels() === []) {
            return 0;
        }
        $time = $this->app->time();
        $now = (new \DateTimeImmutable('@' . $time->timestamp()))->setTimezone($time->timezone());
        $year = (int) $now->format('Y');
        if ((int) $now->format('n') !== 1 || (int) $now->format('j') > self::OVERVIEW_LAST_DAY || (int) $now->format('G') < $this->app->birthdays()->notifyHour()) {
            return 0;
        }
        // Beanspruchen vor dem Versand (nur ein Lauf gewinnt; ein Fehler beim Versand schickt nicht doppelt)
        if ((int) $this->app->settings->fresh(self::OVERVIEW_SETTING) >= $year) {
            return 0;
        }
        $this->app->settings->set(self::OVERVIEW_SETTING, $year);
        $entries = $this->entries($year);
        if ($entries === []) {
            return 0;
        }
        $end = (new \DateTimeImmutable($year . '-01-' . self::OVERVIEW_LAST_DAY . ' 23:59:59', $time->timezone()))->getTimestamp();
        return $this->app->pushTriggers()->jubileeOverview($year, count($entries), $end - $time->timestamp());
    }

    /**
     * Abschnitt im Bericht: Jubiläen, deren Tag im Zeitraum liegt (bei nur Jahr: der 1. Januar).
     *
     * @return list<array{name: string, joined: string, years: int, date: string, exact: bool, honored_on: string|null}>
     */
    public function between(string $from, string $to): array
    {
        $out = [];
        for ($y = (int) substr($from, 0, 4); $y <= (int) substr($to, 0, 4); $y++) {
            foreach ($this->entries($y) as $e) {
                if ($e['date'] >= $from && $e['date'] <= $to) {
                    $out[] = $e;
                }
            }
        }
        return $out;
    }

    /** @return list<int> */
    public static function parseLevels(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $p) {
            $n = (int) trim($p);
            if ($n >= 1 && $n <= self::MAX_YEARS) {
                $out[$n] = $n;
            }
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * @return list<array{user_id: int, name: string, joined: string, years: int, date: string, exact: bool, honor_id: int|null, honored_on: string|null}>
     */
    private function entries(int $year): array
    {
        $levels = $this->levels();
        if ($levels === []) {
            return [];
        }
        $members = [];
        foreach ($this->app->users->list(false) as $u) {
            if ($u->isMember()) {
                $members[$u->id] = $u;
            }
        }
        $honors = $this->repository()->all();
        $out = [];
        foreach ($this->app->joinYears()->repository()->all() as $userId => $joined) {
            $user = $members[$userId] ?? null;
            if ($user === null) {
                continue;
            }
            $years = $year - (int) substr($joined, 0, 4);
            if (!in_array($years, $levels, true)) {
                continue;
            }
            $exact = strlen($joined) === 10;
            // 29. Februar ohne Schaltjahr: 28. Februar
            $date = $exact ? self::sameDay($year, (int) substr($joined, 5, 2), (int) substr($joined, 8, 2)) : $year . '-01-01';
            $honor = $honors[$userId][$years] ?? null;
            $out[] = [
                'user_id' => $userId,
                'name' => $user->name,
                'joined' => $joined,
                'years' => $years,
                'date' => $date,
                'exact' => $exact,
                'honor_id' => $honor['id'] ?? null,
                'honored_on' => $honor['honored_on'] ?? null,
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['date'], mb_strtolower($a['name'])] <=> [$b['date'], mb_strtolower($b['name'])]);
        return $out;
    }

    private static function sameDay(int $year, int $month, int $day): string
    {
        return sprintf('%04d-%02d-%02d', $year, $month, min($day, (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t')));
    }

    private function currentYear(): int
    {
        return (int) $this->app->time()->today()->format('Y');
    }
}
