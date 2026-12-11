<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\InventoryRepository;

/**
 * Inventar vormerken: Material aus dem Inventar für ein Mitglied an ganzen Tagen (von–bis) in der Zukunft vormerken.
 *
 * - Eine Vormerkung gilt für ein Material der Materialliste über alle Orte (material_id). Der Ort wird erst beim Ausgeben
 *   gewählt.
 * - Vormerken, ändern, stornieren und ausgeben darf, wer das Inventar pflegt (manage_inventory); sehen, wer es sieht.
 * - Frei im Zeitraum = Bestand an allen Orten + was aus Vormerkungen gerade unterwegs ist − die höchste Summe, die an einem
 *   Tag des Zeitraums vergeben ist. Vergeben sind offene Vormerkungen (an ihren Tagen) und Ausgaben aus einer Vormerkung
 *   von heute bis zu ihrem Rückgabedatum; überfällige, bis sie zurück sind. Ausgaben ohne Vormerkung haben kein
 *   Rückgabedatum und sind schon vom Bestand abgezogen. Reicht es nicht, gibt es keine Vormerkung (Entscheidung 11.12.2026).
 * - „Jetzt ausgeben“ ab dem ersten Tag bis zum letzten: eine oder mehrere Ausgaben (InventoryService::issue) von Orten
 *   nach Wahl, mit reservation_id und due_on = letzter Tag; die Vormerkung wird „issued“.
 * - Zustand für die Anzeige (state): reserved (kommt noch), due (heute abzuholen), expired (nicht abgeholt, Zeitraum
 *   vorbei), issued (ausgegeben, noch nicht ganz zurück), returned (alles zurück), cancelled (storniert). Gespeichert ist
 *   nur status reserved, issued oder cancelled; der Rest ergibt sich aus dem Datum. Keine Benachrichtigungen.
 *
 * @phpstan-import-type InventoryReservation from InventoryRepository
 * @phpstan-import-type InventoryIssue from InventoryRepository
 * @phpstan-import-type InventoryItem from InventoryRepository
 * @phpstan-import-type InventoryMaterial from InventoryRepository
 */
final class InventoryReservationService
{
    public const STATUS_RESERVED = 'reserved';
    public const STATUS_ISSUED = 'issued';
    public const STATUS_CANCELLED = 'cancelled';

    /** Längster Zeitraum einer Vormerkung in Tagen. */
    public const MAX_DAYS = 366;

    /** Ende ohne Datum (überfällige Ausgaben binden das Material, bis sie zurück sind). */
    private const OPEN_END = '9999-12-31';

    public function __construct(private readonly App $app)
    {
    }

    private function repository(): InventoryRepository
    {
        return $this->app->inventory()->repository();
    }

    private function today(): string
    {
        return $this->app->time()->today()->format('Y-m-d');
    }

    /**
     * Alle Vormerkungen (oder die einer Person), nach Beginn. Mit $openOnly nur, was noch abzuholen ist (reserved, due).
     *
     * @return list<array<string, mixed>>
     */
    public function list(?int $userId = null, bool $openOnly = false): array
    {
        $rows = $this->repository()->reservations($userId);
        $issues = $this->issuesByReservation();
        $names = (new UserNames($this->app->users))->prime([...array_filter(array_column($rows, 'user_id')), ...array_column($rows, 'created_by')]);
        $out = [];
        foreach ($rows as $r) {
            $formatted = $this->format($r, $issues[$r['id']] ?? [], $names);
            if (!$openOnly || in_array($formatted['state'], ['reserved', 'due'], true)) {
                $out[] = $formatted;
            }
        }
        return $out;
    }

    /** Wie viele Vormerkungen eine Person hat, die noch abzuholen sind (Menüpunkt „Meine Ausrüstung“). */
    public function openCount(int $userId): int
    {
        $today = $this->today();
        $n = 0;
        foreach ($this->repository()->reservations($userId) as $r) {
            if ($r['status'] === self::STATUS_RESERVED && $r['ends_on'] >= $today) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Was von einem Material im Zeitraum frei ist (für das Formular und den KI-Assistenten).
     *
     * @param array<string, mixed> $in material_id, from, to, exclude (ID einer Vormerkung, die beim Ändern nicht zählt)
     * @return array{material_id: int, title: string, unit: string|null, stock: int|float, free: int|float}
     */
    public function availability(array $in): array
    {
        $material = $this->material($in['material_id'] ?? null);
        $exclude = Input::integer($in['exclude'] ?? null);
        $keep = $exclude === null ? null : ($this->repository()->findReservation($exclude)['starts_on'] ?? null);
        [$from, $to] = $this->period($in['from'] ?? null, $in['to'] ?? null, $keep);
        $free = $this->free($material['id'], $from, $to, $exclude);
        return [
            'material_id' => $material['id'],
            'title' => $material['title'],
            'unit' => $material['unit'] === '' ? null : $material['unit'],
            'stock' => InventoryService::number(array_sum(array_column($this->items($material['id']), 'quantity'))),
            'free' => InventoryService::number(max(0, $free)),
        ];
    }

    /**
     * Vormerken.
     *
     * @param array<string, mixed> $in material_id, user_id, quantity (> 0), starts_on, ends_on (JJJJ-MM-TT), note
     * @return array<string, mixed>
     */
    public function create(User $actor, array $in): array
    {
        $material = $this->material($in['material_id'] ?? null);
        $recipient = $this->app->inventory()->recipient($in['user_id'] ?? null);
        $amount = $this->amount($in['quantity'] ?? null);
        [$from, $to] = $this->period($in['starts_on'] ?? null, $in['ends_on'] ?? null, null);
        $note = InventoryService::note($in['note'] ?? null);
        $repo = $this->repository();
        $id = $repo->db()->transaction(function () use ($repo, $actor, $material, $recipient, $amount, $from, $to, $note): int {
            $this->ensureFree($material['id'], $material['unit'], $from, $to, $amount, null);
            $now = $this->app->time()->nowUtc();
            return $repo->insertReservation([
                'material_id' => $material['id'], 'user_id' => $recipient->id, 'name' => $recipient->name, 'title' => $material['title'],
                'category' => $material['category'], 'unit' => $material['unit'], 'quantity' => $amount, 'starts_on' => $from, 'ends_on' => $to, 'note' => $note,
                'status' => self::STATUS_RESERVED, 'created_by' => $actor->id, 'created_at' => $now, 'updated_by' => $actor->id, 'updated_at' => $now,
            ]);
        });
        return $this->one($id);
    }

    /**
     * Ändern, solange noch nichts ausgegeben ist und der Zeitraum nicht vorbei ist. Ein Beginn in der Vergangenheit darf
     * bleiben (die Vormerkung läuft schon), ein neuer Beginn nicht.
     *
     * @param array<string, mixed> $in user_id, quantity, starts_on, ends_on, note (jeweils optional)
     * @return array<string, mixed>
     */
    public function update(User $actor, int $id, array $in): array
    {
        $repo = $this->repository();
        $repo->db()->transaction(function () use ($repo, $actor, $id, $in): void {
            $r = $this->openReservation($id, true);
            $data = [];
            if (array_key_exists('user_id', $in)) {
                $recipient = $this->app->inventory()->recipient($in['user_id']);
                $data += ['user_id' => $recipient->id, 'name' => $recipient->name];
            }
            $amount = array_key_exists('quantity', $in) ? $this->amount($in['quantity']) : $r['quantity'];
            $from = array_key_exists('starts_on', $in) ? $in['starts_on'] : $r['starts_on'];
            $to = array_key_exists('ends_on', $in) ? $in['ends_on'] : $r['ends_on'];
            [$from, $to] = $this->period($from, $to, $r['starts_on']);
            if (array_key_exists('note', $in)) {
                $data['note'] = InventoryService::note($in['note']);
            }
            $this->ensureFree($r['material_id'], $r['unit'], $from, $to, $amount, $id);
            $data += ['quantity' => $amount, 'starts_on' => $from, 'ends_on' => $to];
            $repo->updateReservation($id, $data + ['updated_by' => $actor->id, 'updated_at' => $this->app->time()->nowUtc()]);
        });
        return $this->one($id);
    }

    /** @return array<string, mixed> */
    public function cancel(User $actor, int $id): array
    {
        $repo = $this->repository();
        $repo->db()->transaction(function () use ($repo, $actor, $id): void {
            $r = $repo->findReservation($id, true) ?? throw ApiError::notFound(I18n::t('Diese Vormerkung gibt es nicht (mehr).'));
            if ($r['status'] !== self::STATUS_RESERVED) {
                throw ApiError::invalid(I18n::t('Diese Vormerkung ist schon ausgegeben oder storniert.'));
            }
            $now = $this->app->time()->nowUtc();
            $repo->updateReservation($id, ['status' => self::STATUS_CANCELLED, 'cancelled_by' => $actor->id, 'cancelled_at' => $now, 'updated_by' => $actor->id, 'updated_at' => $now]);
        });
        return $this->one($id);
    }

    /**
     * Jetzt ausgeben (ab dem ersten bis zum letzten Tag): von einem oder mehreren Orten. Jede Teilmenge wird eine Ausgabe an
     * die Person mit Rückgabedatum = letzter Tag. Zusammen höchstens die vorgemerkte Menge; die Vormerkung behält, was
     * wirklich ausgegeben wurde.
     *
     * @param array<string, mixed> $in parts: [{item_id, quantity}], note (Vorgabe: die Notiz der Vormerkung), reason
     * @return array<string, mixed>
     */
    public function issue(User $actor, int $id, array $in): array
    {
        $parts = $in['parts'] ?? null;
        if (!is_array($parts) || $parts === [] || !array_is_list($parts)) {
            throw ApiError::invalid(I18n::t('Bitte angeben, von welchem Ort wie viel ausgegeben wird.'));
        }
        $reason = InventoryService::reason($in['reason'] ?? null);
        $repo = $this->repository();
        $repo->db()->transaction(function () use ($repo, $actor, $id, $in, $parts, $reason): void {
            $r = $repo->findReservation($id, true) ?? throw ApiError::notFound(I18n::t('Diese Vormerkung gibt es nicht (mehr).'));
            if ($r['status'] !== self::STATUS_RESERVED) {
                throw ApiError::invalid(I18n::t('Diese Vormerkung ist schon ausgegeben oder storniert.'));
            }
            $today = $this->today();
            if ($r['starts_on'] > $today) {
                throw ApiError::invalid(I18n::t('Ausgeben geht ab dem ersten Tag der Vormerkung.'));
            }
            if ($r['ends_on'] < $today) {
                throw ApiError::invalid(I18n::t('Der Zeitraum dieser Vormerkung ist vorbei.'));
            }
            if ($r['user_id'] === null) {
                throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
            }
            $note = array_key_exists('note', $in) ? InventoryService::note($in['note']) : $r['note'];
            $amounts = [];
            foreach ($parts as $part) {
                $itemId = is_array($part) ? Input::integer($part['item_id'] ?? null) : null;
                if ($itemId === null) {
                    throw ApiError::invalid(I18n::t('Bitte angeben, von welchem Ort wie viel ausgegeben wird.'));
                }
                $amount = $this->amount($part['quantity'] ?? null);
                $item = $repo->find($itemId);
                if ($item === null || $item['deleted_at'] !== null || $item['material_id'] !== $r['material_id']) {
                    throw ApiError::invalid(I18n::t('Dieser Eintrag passt nicht zur Vormerkung.'));
                }
                $amounts[$itemId] = ($amounts[$itemId] ?? 0) + $amount;
            }
            $total = array_sum($amounts);
            if ($total > $r['quantity']) {
                throw ApiError::invalid(I18n::t('Vorgemerkt sind nur {quantity}.', ['quantity' => InventoryService::display($r['quantity'], $r['unit'])]));
            }
            foreach ($amounts as $itemId => $amount) {
                $this->app->inventory()->issue($actor, $itemId, [
                    'user_id' => $r['user_id'], 'quantity' => InventoryRepository::toDecimal($amount), 'note' => $note, 'reason' => $reason,
                ], $id, $r['ends_on']);
            }
            $repo->updateReservation($id, ['status' => self::STATUS_ISSUED, 'quantity' => $total, 'updated_by' => $actor->id, 'updated_at' => $this->app->time()->nowUtc()]);
        });
        return $this->one($id);
    }

    /** @return array<string, mixed> */
    private function one(int $id): array
    {
        $r = $this->repository()->findReservation($id) ?? throw ApiError::notFound(I18n::t('Diese Vormerkung gibt es nicht (mehr).'));
        return $this->format($r, $this->issuesByReservation()[$id] ?? [], new UserNames($this->app->users));
    }

    /** @return InventoryReservation */
    private function openReservation(int $id, bool $lock): array
    {
        $r = $this->repository()->findReservation($id, $lock) ?? throw ApiError::notFound(I18n::t('Diese Vormerkung gibt es nicht (mehr).'));
        if ($r['status'] !== self::STATUS_RESERVED) {
            throw ApiError::invalid(I18n::t('Diese Vormerkung ist schon ausgegeben oder storniert.'));
        }
        if ($r['ends_on'] < $this->today()) {
            throw ApiError::invalid(I18n::t('Der Zeitraum dieser Vormerkung ist vorbei.'));
        }
        return $r;
    }

    /** @return array<int, list<InventoryIssue>> offene Ausgaben je Vormerkung */
    private function issuesByReservation(): array
    {
        $out = [];
        foreach ($this->repository()->reservedIssues() as $issue) {
            $out[(int) $issue['reservation_id']][] = $issue;
        }
        return $out;
    }

    /**
     * @param InventoryReservation $r
     * @param list<InventoryIssue> $issues offene Ausgaben aus dieser Vormerkung
     * @return array<string, mixed>
     */
    private function format(array $r, array $issues, UserNames $names): array
    {
        $today = $this->today();
        $state = match (true) {
            $r['status'] === self::STATUS_CANCELLED => 'cancelled',
            $r['status'] === self::STATUS_ISSUED => $issues === [] ? 'returned' : 'issued',
            $r['ends_on'] < $today => 'expired',
            $r['starts_on'] <= $today => 'due',
            default => 'reserved',
        };
        return [
            'id' => $r['id'],
            'material_id' => $r['material_id'],
            'user_id' => $r['user_id'],
            'name' => $r['user_id'] === null ? $r['name'] : ($names->name($r['user_id']) ?? $r['name']),
            'deleted' => $r['user_id'] === null,
            'title' => $r['title'],
            'category' => $r['category'] === '' ? null : $r['category'],
            'unit' => $r['unit'] === '' ? null : $r['unit'],
            'quantity' => InventoryService::number($r['quantity']),
            'starts_on' => $r['starts_on'],
            'ends_on' => $r['ends_on'],
            'note' => $r['note'] === '' ? null : $r['note'],
            'state' => $state,
            'overdue' => $state === 'issued' && $r['ends_on'] < $today,
            'issues' => array_map(static fn (array $i): array => [
                'id' => $i['id'], 'item_id' => $i['item_id'], 'location' => $i['location'], 'quantity' => InventoryService::number($i['quantity']),
            ], $issues),
            'created_by_name' => $names->name($r['created_by']),
            'created_at' => $r['created_at'],
        ];
    }

    /**
     * Nicht gelöschte Einträge eines Materials (alle Orte).
     *
     * @return list<InventoryItem>
     */
    private function items(int $materialId): array
    {
        return array_values(array_filter($this->repository()->active(), static fn (array $i): bool => $i['material_id'] === $materialId));
    }

    /** @return InventoryMaterial nicht gelöscht */
    private function material(mixed $value): array
    {
        $id = Input::integer($value);
        $m = $id === null ? null : $this->repository()->findMaterial($id);
        if ($m === null || $m['deleted_at'] !== null) {
            throw ApiError::notFound(I18n::t('Dieses Material gibt es nicht (mehr).'));
        }
        return $m;
    }

    private function ensureFree(int $materialId, string $unit, string $from, string $to, int $amount, ?int $exclude): void
    {
        $free = $this->free($materialId, $from, $to, $exclude);
        if ($amount > $free) {
            throw ApiError::invalid($free <= 0
                ? I18n::t('Im Zeitraum ist nichts mehr frei.')
                : I18n::t('Im Zeitraum sind nur {quantity} frei.', ['quantity' => InventoryService::display($free, $unit)]));
        }
    }

    /** Frei im Zeitraum, in Tausendsteln (kann negativ sein, wenn der Bestand später kleiner wurde). */
    private function free(int $materialId, string $from, string $to, ?int $exclude): int
    {
        $same = static fn (array $r): bool => $r['material_id'] === $materialId;
        $today = $this->today();
        $stock = array_sum(array_column($this->items($materialId), 'quantity'));
        /** @var list<array{0: string, 1: string, 2: int}> $busy Tage von–bis und Menge */
        $busy = [];
        foreach (array_filter($this->repository()->reservedIssues(), $same) as $issue) {
            // Unterwegs: gehört zum Bestand, ist aber bis zum Rückgabedatum vergeben (überfällig: bis es zurück ist)
            $stock += $issue['quantity'];
            $due = $issue['due_on'] === null || $issue['due_on'] < $today ? self::OPEN_END : $issue['due_on'];
            $busy[] = [$today, $due, $issue['quantity']];
        }
        foreach (array_filter($this->repository()->openReservations($today), $same) as $r) {
            if ($r['id'] !== $exclude) {
                $busy[] = [$r['starts_on'], $r['ends_on'], $r['quantity']];
            }
        }
        return $stock - self::peak($busy, $from, $to);
    }

    /**
     * Höchste Summe der Mengen, die sich an einem Tag von $from bis $to überschneiden. Die Summe ändert sich nur, wenn
     * etwas beginnt; also genügt es, den ersten Tag und jeden Beginn im Zeitraum zu prüfen.
     *
     * @param list<array{0: string, 1: string, 2: int}> $busy
     */
    public static function peak(array $busy, string $from, string $to): int
    {
        $days = [$from];
        foreach ($busy as [$start]) {
            if ($start > $from && $start <= $to) {
                $days[] = $start;
            }
        }
        $max = 0;
        foreach (array_unique($days) as $day) {
            $sum = 0;
            foreach ($busy as [$start, $end, $quantity]) {
                if ($start <= $day && $end >= $day) {
                    $sum += $quantity;
                }
            }
            $max = max($max, $sum);
        }
        return $max;
    }

    private function amount(mixed $value): int
    {
        $amount = InventoryService::quantity($value, I18n::t('Die Menge'));
        if ($amount === 0) {
            throw ApiError::invalid(I18n::t('Bitte eine Menge größer als 0 angeben.'));
        }
        return $amount;
    }

    /**
     * Zeitraum prüfen: gültige Tage, Ende nicht vor dem Beginn, höchstens MAX_DAYS Tage, nichts Vergangenes. Ein Beginn
     * in der Vergangenheit ist nur erlaubt, wenn er gleich $keepStart ist (Ändern einer laufenden Vormerkung).
     *
     * @return array{0: string, 1: string}
     */
    private function period(mixed $from, mixed $to, ?string $keepStart): array
    {
        if (!Input::isDate($from) || !Input::isDate($to)) {
            throw ApiError::invalid(I18n::t('Bitte Beginn und Ende als Datum angeben.'));
        }
        $from = (string) $from;
        $to = (string) $to;
        $today = $this->today();
        if ($from < $today && $from !== $keepStart) {
            throw ApiError::invalid(I18n::t('Der Beginn darf nicht in der Vergangenheit liegen.'));
        }
        if ($to < $from) {
            throw ApiError::invalid(I18n::t('Das Ende darf nicht vor dem Beginn liegen.'));
        }
        if ($to < $today) {
            throw ApiError::invalid(I18n::t('Das Ende darf nicht in der Vergangenheit liegen.'));
        }
        $days = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;
        if ($days === false || $days + 1 > self::MAX_DAYS) {
            throw ApiError::invalid(I18n::t('Eine Vormerkung darf höchstens {max} Tage dauern.', ['max' => self::MAX_DAYS]));
        }
        return [$from, $to];
    }
}
