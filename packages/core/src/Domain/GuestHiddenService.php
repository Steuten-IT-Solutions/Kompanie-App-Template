<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Storage\GuestHiddenRepository;

/**
 * „Für Gäste ausblenden“ je Person, z. B. wenn jemand der Veröffentlichung nicht zustimmt oder sie widerruft.
 *
 * - Wer ausgeblendet ist, fehlt für Gäste (ohne Anmeldung oder mit einem Konto, das weder Mitglied noch Anwärter ist) in der
 *   Mitgliederliste mit ihren Zahlen, bei den Ehemaligen, den Kompanien und den Geburtstagen; das Foto liefert die App ihnen
 *   nicht aus. Bei den Ämtern bleibt die Amtszeit mit „Nicht öffentlich“ statt des Namens, ebenso beim
 *   Verfasser öffentlicher Nachrichten am Brett und bei Umfragen. Das gilt auch für die Webseite, die immer die Sicht eines Gastes zeigt.
 * - Mitglieder, Anwärter und alle, die Personen verwalten, sehen die Person wie sonst (seesAll).
 * - Den Haken setzt nur die Verwaltung: bei Mitgliedern mit create_users, bei Ehemaligen auch mit manage_former, mit
 *   denselben Grenzen wie beim Foto (MemberPhotoService::canEdit). Ohne Haken ist jede Person sichtbar.
 * - Er bleibt beim Ausscheiden, beim Wiederaufnehmen und nach der Aufbewahrungsfrist (UserData::CHRONICLE): Sonst würde die
 *   Person dadurch wieder öffentlich. Mit dem Konto verschwindet er.
 */
final class GuestHiddenService
{
    /** Höchstzahl Personen je Anfrage */
    public const MAX_IDS = 500;

    /** @var array<int, true>|null ausgeblendete Personen (eine Abfrage je Anfrage) */
    private ?array $ids = null;

    public function __construct(private readonly App $app)
    {
    }

    private function repository(): GuestHiddenRepository
    {
        return new GuestHiddenRepository($this->app->db);
    }

    /** @return array<int, true> Benutzer-ID => true, alle ausgeblendeten */
    public function ids(): array
    {
        return $this->ids ??= $this->repository()->all();
    }

    public function isHidden(int $userId): bool
    {
        return isset($this->ids()[$userId]);
    }

    /** Sieht $viewer auch ausgeblendete Personen? Mitglieder, Anwärter und alle, die Personen verwalten. */
    public static function seesAll(?User $viewer): bool
    {
        return $viewer !== null && (MemberService::inDirectory($viewer) || MemberPhotoService::canSeeOthers($viewer)
            || $viewer->can(Capability::CreateUsers) || $viewer->can(Capability::ManageOffices));
    }

    /** Ist die Person für $viewer (null: ohne Anmeldung) ausgeblendet? */
    public function hiddenFrom(?User $viewer, int $userId): bool
    {
        return !self::seesAll($viewer) && $this->isHidden($userId);
    }

    /** Anzeige statt des Namens einer ausgeblendeten Person */
    public static function label(): string
    {
        return I18n::t('Nicht öffentlich');
    }

    /**
     * Einträge ohne die Personen, die für $viewer ausgeblendet sind.
     *
     * @template T of array<string, mixed>
     * @param list<T> $entries
     * @param string $key Feld mit der ID der Person
     * @return list<T>
     */
    public function filter(?User $viewer, array $entries, string $key = 'id'): array
    {
        if (self::seesAll($viewer) || $this->ids() === []) {
            return $entries;
        }
        return array_values(array_filter($entries, fn (array $e): bool => !$this->isHidden((int) $e[$key])));
    }

    /**
     * Haken bei einer oder mehreren Personen setzen oder entfernen. Erst alle prüfen, dann speichern.
     *
     * @param mixed $ids Liste von Benutzer-IDs
     * @return int Anzahl der Personen
     */
    public function setFor(User $actor, mixed $ids, mixed $hidden): int
    {
        if (!is_bool($hidden)) {
            throw ApiError::invalid(I18n::t('Bitte angeben, ob die Person für Gäste ausgeblendet ist.'));
        }
        $list = [];
        foreach (is_array($ids) ? $ids : [] as $raw) {
            $id = Input::integer($raw);
            if ($id === null || $id <= 0) {
                throw ApiError::invalid(I18n::t('Mitglied nicht gefunden.'));
            }
            $list[$id] = $id;
        }
        if ($list === [] || count($list) > self::MAX_IDS) {
            throw ApiError::invalid(I18n::t('Bitte 1 bis {max} Personen auswählen.', ['max' => self::MAX_IDS]));
        }
        $users = $this->app->users->findMany(array_values($list));
        foreach ($list as $id) {
            $user = $users[$id] ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
            if (!$this->app->memberPhotos()->canEdit($actor, $id)) {
                throw ApiError::forbidden(I18n::t('Bei {name} darfst du „Für Gäste ausblenden“ nicht ändern.', ['name' => $user->name]));
            }
        }
        $this->app->db->transaction(function () use ($list, $actor, $hidden): void {
            foreach ($list as $id) {
                $this->store($actor, $id, $hidden);
            }
        });
        return count($list);
    }

    /** Ohne Prüfung der Rechte: für gerade angelegte Personen (und setFor). */
    public function store(User $actor, int $userId, bool $hidden): void
    {
        if ($hidden) {
            $this->repository()->add($userId, $actor->id, $this->app->time()->nowUtc());
        } else {
            $this->repository()->remove($userId);
        }
        $this->ids = null;
    }
}
