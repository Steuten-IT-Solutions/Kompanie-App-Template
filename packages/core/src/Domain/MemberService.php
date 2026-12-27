<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\Authenticator;
use KompanieApp\Core\Port\Cache;
use KompanieApp\Core\Port\UserDirectory;
use KompanieApp\Core\Storage\MemberContactRepository;
use KompanieApp\Core\Storage\UserSettings;

/**
 * Mitglieder, Rollen und Passwörter.
 *
 * Mitglieder ohne Zugang: Wer Konten anlegt, kann ein Mitglied ohne Zugang anlegen (no_access), z. B. für Chroniken und
 * Ämter, wenn die Person sich (noch) nicht anmeldet. Es ist ein gewöhnliches Konto mit einem zufälligen Passwort, das
 * niemand erfährt (wie beim Import der Ehemaligen), gemerkt in user_settings (NO_ACCESS). Den Zugang bekommt es später mit
 * „Zugang einrichten“ (resetPassword: Startpasswort) oder beim Freigeben einer Selbstregistrierung (linkRegistration:
 * Benutzername, E-Mail-Adresse und Passwort aus dem Antrag, kein zweites Konto). Meldet sich die Person an (z. B. über
 * „Passwort vergessen“ in WordPress), fällt die Markierung von selbst weg (me).
 */
final class MemberService
{
    /** WordPress speichert höchstens 100 Zeichen (user_email); vorab prüfen, damit Mehrere-Anlegen nicht mittendrin scheitert. */
    public const EMAIL_MAX = 100;
    /** Handynummer: so lang wie die Spalte in member_contacts */
    public const PHONE_MAX = 30;
    /** Eintrag in user_settings: Mitglied ohne Zugang (Wert 1) */
    public const NO_ACCESS = 'no_access';

    public function __construct(
        private readonly UserDirectory $users,
        private readonly ScoreService $scores,
        private readonly Authenticator $auth,
        private readonly ?Cache $cache = null,
        private readonly ?RoleService $roles = null,
        /** @var (\Closure(User): ?string)|null Grundrolle vor dem Ausscheiden, wenn die Person ehemalig ist (FormerMemberService) */
        private readonly ?\Closure $formerRole = null,
        private readonly ?MemberContactRepository $contacts = null,
        private readonly ?Time $time = null,
        private readonly ?UserSettings $settings = null,
        /** @var (\Closure(int, string, string): void)|null Grundrolle gesetzt (ID, vorher, nachher; AdmissionService „Anwärter seit“) */
        private readonly ?\Closure $baseRoleSet = null,
        /** @var (\Closure(int, string): void)|null E-Mail-Adresse geändert (ID, bisherige Adresse; EmailChangeNotice) */
        private readonly ?\Closure $emailChanged = null,
    ) {
    }

    /** Hat dieses Konto (noch) keinen Zugang? */
    public function hasNoAccess(int $id): bool
    {
        return $this->settings?->get($id, self::NO_ACCESS) === '1';
    }

    /** @return array<int, true> IDs der Konten ohne Zugang */
    public function noAccessIds(): array
    {
        if ($this->settings === null) {
            return [];
        }
        return array_map(static fn (): bool => true, array_filter($this->settings->all(self::NO_ACCESS), static fn (string $v): bool => $v === '1'));
    }

    /** Anmeldung vergessen (eigenes Konto gelöscht): Nach „Wieder aufnehmen“ richtet die Verwaltung den Zugang neu ein. */
    public function withdrawAccess(int $id): void
    {
        $this->settings?->set($id, self::NO_ACCESS, '1');
    }

    private function grantAccess(int $id): void
    {
        $this->settings?->delete($id, self::NO_ACCESS);
    }

    /** Hat die Person ein Konto zum Anmelden (kein Mitglied ohne Zugang)? Ehemalige behalten ihres und melden sich als Gast an. */
    public function canSignIn(User $user): bool
    {
        return !$this->hasNoAccess($user->id);
    }

    /** Grundrolle vor dem Ausscheiden, wenn die Person ehemalig ist; sonst null. */
    private function formerRole(User $user): ?string
    {
        return $this->formerRole !== null ? ($this->formerRole)($user) : null;
    }

    private function baseRoleSet(int $id, string $old, string $new): void
    {
        if ($this->baseRoleSet !== null) {
            ($this->baseRoleSet)($id, $old, $new);
        }
    }

    private function denyFormer(User $user): void
    {
        if ($this->formerRole($user) !== null) {
            throw ApiError::invalid(I18n::t('Diese Person ist ehemalig. Bitte zuerst wieder aufnehmen.'));
        }
    }

    /** Versuche beim Passwortwechsel (Prüfung des aktuellen Passworts): höchstens so viele in 15 Minuten. */
    public const PASSWORD_ATTEMPTS = 5;

    /** @return array<string, mixed> */
    public function me(User $user): array
    {
        if ($this->hasNoAccess($user->id)) {
            // Angemeldet, also hat die Person inzwischen einen Zugang (z. B. Passwort über WordPress zurückgesetzt).
            $this->grantAccess($user->id);
        }
        return [
            'id' => $user->id,
            'name' => $user->name,
            'level' => $user->role,
            'extra_roles' => $this->roles?->extraRolesOf($user) ?? [],
            'points' => $this->scores->pointsTotal($user->id),
            'open_cents' => $this->scores->openCents($user->id),
        ];
    }

    /**
     * Mitglieder mit Summen; mit $includeCandidates auch Anwärter (nur interner Kalender), mit $includeGuests
     * alle Konten. $alsoIds: Konten, die zusätzlich dazugehören, auch wenn sie keine Mitglieder (mehr) sind, z. B. weil
     * sie noch einen Dienstgrad oder Titel haben, der sich nur bei ihnen entfernen lässt.
     *
     * @param list<int> $alsoIds
     * @return array<int, array<string, mixed>>
     */
    public function list(bool $includeGuests, ?User $viewer = null, bool $includeCandidates = false, array $alsoIds = []): array
    {
        $totals = $this->scores->totalsByUser();
        [$points, $penalties] = self::visibleParts($viewer);
        $noAccess = $viewer === null || $viewer->can(Capability::ViewAccounts) ? $this->noAccessIds() : null;
        $out = [];
        // Anwärter haben immer eine Rolle in der App: list(false) enthält sie schon (bei WordPress nicht alle Konten laden).
        $users = $this->users->list($includeGuests);
        $seen = array_map(static fn (User $u): int => $u->id, $users);
        $extra = $this->users->findMany(array_values(array_diff(array_unique($alsoIds), $seen)));
        if ($extra !== []) {
            array_push($users, ...array_values($extra));
            usort($users, static fn (User $a, User $b): int => strcasecmp($a->name, $b->name));
        }
        foreach ($users as $u) {
            if (!$includeGuests && !$u->isMember() && !($includeCandidates && self::calendarOnly($u)) && !in_array($u->id, $alsoIds, true)) {
                continue;
            }
            $out[] = [
                'id' => $u->id,
                'name' => $u->name,
                'first_name' => $u->firstName,
                'last_name' => $u->lastName,
                'level' => $u->role,
                // Zusatzrollen (Issue #66); level bleibt die Grundrolle
                'extra_roles' => $this->roles?->extraRolesOf($u) ?? [],
                // Mit Mitgliederbereich (Punkte und Strafen möglich); sonst nur Kalender oder Gast.
                'member' => $u->isMember(),
                'points' => $points ? ($totals[$u->id]['points'] ?? 0) : null,
                'open_cents' => $penalties ? ($totals[$u->id]['open_cents'] ?? 0) : null,
            ] + ($noAccess !== null ? ['no_access' => isset($noAccess[$u->id])] : []);
        }
        return $out;
    }

    /**
     * Mitgliederliste für Mitglieder und Anwärter (Bereich directory): alle mit Mitgliederbereich oder internem
     * Kalender, ohne Gäste und ohne Punkte oder Strafen. Von der Rolle nur ihr Name, solange die Person noch als Mitglied
     * aufzunehmen ist (candidate_role, Rolle mit „Als Mitglied aufnehmen“, z. B. Anwärter), sonst null.
     * Foto, Dienstgrad und Titel ergänzt die API.
     * Mit $membersOnly nur Mitglieder, ohne Anwärter (Shortcode [kompanie_mitglieder] der Webseite).
     *
     * @return list<array{id: int, name: string, first_name: string, last_name: string, candidate_role: string|null}>
     */
    public function directory(bool $membersOnly = false): array
    {
        $out = [];
        foreach ($this->users->list(false) as $u) {
            if ($membersOnly ? $u->isMember() : self::inDirectory($u)) {
                $role = $this->roles?->find($u->role);
                $out[] = [
                    'id' => $u->id,
                    'name' => $u->name,
                    'first_name' => $u->firstName,
                    'last_name' => $u->lastName,
                    'candidate_role' => ($role['promotable'] ?? false) ? $role['label'] : null,
                ];
            }
        }
        return $out;
    }

    /**
     * Zähler über der Mitgliederliste für Mitglieder und Anwärter: Anzahl je Gruppe wie in der Anwesenheit
     * (Einstellungen → Rollen), nur die Summen, keine Rolle je Person.
     *
     * @param array<string, string> $groups Rolle => Gruppe (AttendanceService::groupMap)
     * @param array<int, true> $hidden IDs, die nicht mitzählen (für Gäste ausgeblendet)
     * @return list<array{group: string, count: int}>
     */
    public function directoryCounts(array $groups, array $hidden = []): array
    {
        $n = [];
        foreach ($this->users->list(false) as $u) {
            $group = $groups[$u->role] ?? null;
            if ($group !== null && self::inDirectory($u) && !isset($hidden[$u->id])) {
                $n[$group] = ($n[$group] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($n as $group => $count) {
            $out[] = ['group' => (string) $group, 'count' => $count];
        }
        return $out;
    }

    /** Steht in der Mitgliederliste für Mitglieder und Anwärter (und darf sie sehen): Mitglied oder nur Kalender. */
    public static function inDirectory(User $u): bool
    {
        return $u->isMember() || self::calendarOnly($u);
    }

    /** @return array<string, mixed> */
    public function detail(int $id, ?User $viewer = null): array
    {
        $u = $this->users->find($id);
        if (!$u) {
            throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        }
        [$points, $penalties] = self::visibleParts($viewer);
        return [
            'id' => $u->id,
            'name' => $u->name,
            'first_name' => $u->firstName,
            'last_name' => $u->lastName,
            'level' => $u->role,
            // Zusatzrollen nur für die, die Konten sehen (Issue #349, view_accounts); die Grundrolle braucht die App auch sonst.
            'extra_roles' => $viewer === null || $viewer->can(Capability::ViewAccounts) ? ($this->roles?->extraRolesOf($u) ?? []) : [],
            'member' => $u->isMember(),
            'points' => $points ? $this->scores->pointsTotal($u->id) : null,
            'open_cents' => $penalties ? $this->scores->openCents($u->id) : null,
            'point_list' => $points ? $this->scores->pointsFor($u->id) : [],
            'penalties' => $penalties ? $this->scores->penaltiesFor($u->id) : [],
            // Ausnahmen bei den Rechten: nur für die, die Konten sehen (ändern nur mit promote_users).
            'rights' => $viewer !== null ? $this->roles?->overridesView($viewer, $u) : null,
        ] + ($viewer === null || $viewer->can(Capability::ViewAccounts) ? ['no_access' => $this->hasNoAccess($u->id)] : []);
    }

    /** Interner Kalender ohne Mitgliederbereich: Anwärter oder eine eigene Rolle nur mit dem Kalender. */
    private static function calendarOnly(User $u): bool
    {
        return $u->can(Capability::Calendar) && !$u->isMember();
    }

    /**
     * Wer nur Punkte (bzw. nur Strafen) vergibt, sieht in der Verwaltung nur diese Daten der Mitglieder.
     * Ohne Betrachter (intern): alles.
     *
     * @return array{0: bool, 1: bool} Punkte, Strafen
     */
    private static function visibleParts(?User $viewer): array
    {
        return $viewer === null ? [true, true] : [$viewer->can(Capability::ViewPoints), $viewer->can(Capability::ViewPenalties)];
    }

    /**
     * Grundrolle (level) und/oder Zusatzrollen (extra_roles, Issue #66) ändern. Beides wird erst vollständig geprüft,
     * dann geschrieben. Zusatzrollen gelten dieselben Regeln wie der Grundrolle: Wer kein Admin ist, vergibt und
     * entfernt nur Rollen, deren Rechte er selbst hat und die weder Konten anlegen noch Rollen vergeben dürfen, und nur
     * bei Personen, die nicht mehr Rechte haben als er (RoleService::canHandle/canHandleUser).
     *
     * @param mixed $extraRoles Liste von Schlüsseln; null = unverändert
     * @return array{id: int, level: string, extra_roles: list<string>}
     */
    public function setLevel(User $actor, int $id, mixed $level, mixed $extraRoles = null): array
    {
        if ($actor->id === $id) {
            throw ApiError::invalid(I18n::t('Die eigene Rolle kann man nicht selbst ändern.'));
        }
        $target = $this->users->find($id);
        if (!$target) {
            throw ApiError::notFound(I18n::t('Benutzer nicht gefunden.'));
        }
        $this->denyFormer($target);
        if ($level === null && $extraRoles === null) {
            throw ApiError::invalid(I18n::t('Bitte eine Rolle angeben.'));
        }
        $new = $level === null ? $target->role : (is_string($level) ? $level : '');
        if ($level !== null) {
            $known = $this->roles !== null ? $this->roles->exists($new) : isset(Roles::TEMPLATES[$new]);
            if (!$known) {
                throw ApiError::invalid(I18n::t('Ungültige Rolle.'));
            }
            if (($new === Roles::ADMIN || $target->isAdmin()) && !$this->users->canAssignAdmin()) {
                throw ApiError::invalid(I18n::t('Administratoren werden im WordPress-Backend verwaltet.'));
            }
            // Keine Rechte weitergeben, die man selbst nicht hat (nur Admins vergeben jede Rolle).
            if ($this->roles !== null && (!$this->roles->canHandle($actor, $new) || !$this->roles->canHandleUser($actor, $target))) {
                throw ApiError::forbidden(I18n::t('Diese Rolle darfst du nicht vergeben bzw. ändern.'));
            }
            if ($target->isAdmin() && $new !== Roles::ADMIN && $this->users->countAdmins() <= 1) {
                throw ApiError::invalid(I18n::t('Der letzte Admin kann nicht herabgestuft werden.'));
            }
        }
        $extra = $this->roles !== null ? $this->roles->extraRolesOf($target) : [];
        $nextExtra = $extra;
        if ($extraRoles !== null) {
            $nextExtra = $this->checkExtraRoles($actor, $target, $new, $extraRoles, $extra);
        } elseif ($this->roles !== null && !$this->roles->allowsExtraRoles($new)) {
            // Neue Grundrolle ohne Mitgliederbereich (z. B. Anwärter, Gast) oder Admin: Zusatzrollen fallen weg.
            $nextExtra = [];
        }
        if ($level !== null) {
            try {
                $this->users->setRole($id, $new);
            } catch (\DomainException $e) {
                throw ApiError::invalid($e->getMessage());
            }
            $this->baseRoleSet($id, $target->role, $new);
        }
        if ($this->roles !== null && $nextExtra !== $extra) {
            $this->roles->setExtraRoles($id, $nextExtra);
        }
        $this->roles?->roleChanged($id, $new);
        $after = $this->users->find($id);
        return ['id' => $id, 'level' => $after?->role ?? $new, 'extra_roles' => $after !== null && $this->roles !== null ? $this->roles->extraRolesOf($after) : []];
    }

    /**
     * Gewünschte Zusatzrollen prüfen (Issue #66): nur eigene Rollen, nur zu einer Grundrolle mit Mitgliederbereich, nicht
     * für Admins; wer kein Admin ist, nur mit Rollen, die er auch als Grundrolle vergeben dürfte (hinzufügen wie
     * entfernen). Die Grundrolle selbst als Zusatzrolle fällt still weg.
     *
     * @param list<string> $current wirksame Zusatzrollen bisher
     * @return list<string> künftige Zusatzrollen, in der Reihenfolge der Rollen
     */
    private function checkExtraRoles(User $actor, User $target, string $base, mixed $raw, array $current): array
    {
        if ($this->roles === null) {
            throw ApiError::invalid(I18n::t('Zusatzrollen gibt es hier nicht.'));
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw ApiError::invalid(I18n::t('Zusatzrollen als Liste angeben.'));
        }
        $wanted = [];
        foreach ($raw as $key) {
            if (!is_string($key) || !$this->roles->exists($key)) {
                throw ApiError::invalid(I18n::t('Ungültige Zusatzrolle.'));
            }
            if (!RoleService::canBeExtra($key)) {
                throw ApiError::invalid(I18n::t('„{role}“ ist nur als Grundrolle möglich, nicht als Zusatzrolle.', ['role' => $this->roles->label($key)]));
            }
            if ($key !== $base) {
                $wanted[$key] = true;
            }
        }
        if ($wanted !== [] && ($target->isAdmin() || $base === Roles::ADMIN)) {
            throw ApiError::invalid(I18n::t('Admins haben schon alle Rechte und bekommen keine Zusatzrollen.'));
        }
        if ($wanted !== [] && !$this->roles->allowsExtraRoles($base)) {
            throw ApiError::invalid(I18n::t('Zusatzrollen gibt es nur zu einer Grundrolle, die zur Kompanie gehört, nicht zu „{role}“.', ['role' => $this->roles->label($base)]));
        }
        $changed = array_merge(array_diff(array_keys($wanted), $current), array_diff($current, array_keys($wanted)));
        if ($changed !== [] && !$this->roles->canHandleUser($actor, $target)) {
            throw ApiError::forbidden(I18n::t('Die Rollen dieser Person darfst du nicht ändern.'));
        }
        foreach ($changed as $key) {
            if (!$this->roles->canHandle($actor, $key)) {
                throw ApiError::forbidden(I18n::t('Die Rolle „{role}“ darfst du nicht vergeben bzw. entfernen.', ['role' => $this->roles->label($key)]));
            }
        }
        return array_values(array_filter(array_keys($this->roles->all()), static fn (string $k): bool => isset($wanted[$k])));
    }

    /**
     * Zum Mitglied machen (Issue #23, z. B. Anwärter): wer Konten anlegen darf, aber nur aus einer Rolle, die der Admin
     * dafür freigegeben hat (RoleService::promotable). Andere Rollenwechsel bleiben bei „Rollen vergeben“.
     *
     * @param bool $candidate Aufnahme aus einer Anwärter-Rolle (geprüft hat AdmissionService)
     * @return array{id: int, level: string}
     */
    public function promote(User $actor, int $id, bool $candidate = false): array
    {
        $target = $this->users->find($id);
        if (!$target) {
            throw ApiError::notFound(I18n::t('Benutzer nicht gefunden.'));
        }
        if ($actor->id === $id) {
            throw ApiError::invalid(I18n::t('Die eigene Rolle kann man nicht selbst ändern.'));
        }
        $this->denyFormer($target);
        // $candidate: Aufnahme aus einer Anwärter-Rolle (AdmissionService::admit, auch mit „Gehört zur Kompanie“)
        if (!$candidate && !($this->roles?->promotable($target->role) ?? false)) {
            throw ApiError::invalid(I18n::t('Aus der Rolle „{role}“ lässt sich niemand so zum Mitglied machen.', ['role' => $this->roles?->label($target->role) ?? $target->role]));
        }
        try {
            $this->users->setRole($id, Roles::MEMBER);
        } catch (\DomainException $e) {
            throw ApiError::invalid($e->getMessage());
        }
        $this->roles?->roleChanged($id, Roles::MEMBER);
        return ['id' => $id, 'level' => $this->users->find($id)?->role ?? Roles::MEMBER];
    }

    /**
     * Legt ein Konto mit zufälligem Startpasswort an, als Mitglied oder mit einer Rolle für neue Konten (z. B. Anwärter).
     * Das Passwort steht nur in dieser Antwort; es wird keine E-Mail verschickt. Mit no_access ohne Zugang: kein
     * Startpasswort (siehe oben).
     *
     * @param array<string, mixed> $in first_name, last_name (oder name), username, email, level (Rolle), extra_roles, no_access
     * @param User|null $actor wer anlegt (null: intern, z. B. Einrichtung)
     * @return array<string, mixed>
     */
    public function create(array $in, ?User $actor = null): array
    {
        $taken = [];
        return $this->insert($this->prepare($in, $taken, $actor), Input::bool($in['no_access'] ?? null));
    }

    /**
     * Angaben eines neuen Kontos prüfen; $taken sammelt Benutzernamen und E-Mail-Adressen, die schon für andere
     * Einträge derselben Anfrage vorgesehen sind (mehrere anlegen).
     *
     * Beim Anlegen lassen sich alle persönlichen Angaben eintragen (phone, address), auch ohne view_personal: Eingeben ist
     * nicht Sehen, danach zeigt sie nur noch view_personal.
     *
     * @param array<string, mixed> $in first_name, last_name (oder name), username, email, phone, address, level, extra_roles
     * @param array<string, true> $taken
     * @param User|null $actor wer anlegt (null: intern); bestimmt, welche Rollen neue Konten bekommen dürfen
     * @return array{name: string, first_name: string, last_name: string, login: string, email: string, level: string, phone: string, address: array<string, string>|null, extra_roles: list<string>}
     */
    public function prepare(array $in, array &$taken, ?User $actor = null): array
    {
        [$first, $last] = self::names($in, ['', '']);
        $name = self::checkNames($first, $last);
        $level = $in['level'] ?? Roles::MEMBER;
        if ($level !== Roles::MEMBER) {
            $role = is_string($level) ? $this->roles?->find($level) : null;
            if ($role === null) {
                throw ApiError::invalid(I18n::t('Diese Rolle gibt es nicht.'));
            }
            // Ohne $actor (intern) nur die Rollen für neue Konten; sonst, was $actor vergeben darf (RoleService::canCreateAs).
            if ($actor === null && !$role['new_accounts']) {
                throw ApiError::invalid(I18n::t('Diese Rolle lässt sich beim Anlegen nicht wählen; andere Rollen danach vergeben.'));
            }
            if ($actor !== null && !$this->roles?->canCreateAs($actor, $level)) {
                throw ApiError::forbidden(I18n::t('Konten mit der Rolle „{role}“ darfst du nicht anlegen.', ['role' => $role['label']]));
            }
        }

        $extraRoles = $this->newExtraRoles($actor, (string) $level, $in['extra_roles'] ?? null);

        $email = trim(is_string($in['email'] ?? null) ? $in['email'] : '');
        $login = trim(is_string($in['username'] ?? null) ? $in['username'] : '');
        $isTaken = fn (string $l): bool => isset($taken['login:' . mb_strtolower($l)]) || $this->users->loginExists($l);
        if ($login === '') {
            $base = Passwords::loginBase($name);
            $login = $base;
            for ($i = 2; $isTaken($login); $i++) {
                $login = $base . $i;
            }
        } else {
            if (!Passwords::validLogin($login)) {
                throw ApiError::invalid(I18n::t('Der Benutzername darf nur Buchstaben (a–z), Ziffern sowie . _ - @ enthalten.'));
            }
            if ($isTaken($login) || $this->isEmailOfOther($login, $email) || (mb_strtolower($login) !== mb_strtolower($email) && isset($taken['email:' . mb_strtolower($login)]))) {
                throw ApiError::invalid(I18n::t('Dieser Benutzername ist schon vergeben.'));
            }
        }

        if ($email !== '') {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > self::EMAIL_MAX) {
                throw ApiError::invalid(I18n::t('Die E-Mail-Adresse ist ungültig.'));
            }
            if (isset($taken['email:' . mb_strtolower($email)]) || $this->users->emailExists($email)
                || (mb_strtolower($email) !== mb_strtolower($login) && $isTaken($email))) {
                throw ApiError::invalid(I18n::t('Diese E-Mail-Adresse wird schon verwendet.'));
            }
            $taken['email:' . mb_strtolower($email)] = true;
        }
        $phone = self::phoneInput($in['phone'] ?? null);
        $address = Address::parse($in['address'] ?? null);
        $taken['login:' . mb_strtolower($login)] = true;
        return ['name' => $name, 'first_name' => $first, 'last_name' => $last, 'login' => $login, 'email' => $email, 'level' => (string) $level, 'phone' => $phone, 'address' => $address, 'extra_roles' => $extraRoles];
    }

    /**
     * Zusatzrollen eines neuen Kontos (Issue #66) prüfen: wie bei „Rollen vergeben“ (checkExtraRoles) nur eigene Rollen,
     * nur zu einer Grundrolle, die zur Kompanie gehört, und nur Rollen, die $actor vergeben darf (promote_users und
     * RoleService::canHandle). Ohne $actor (intern) keine.
     *
     * @param mixed $raw Liste von Schlüsseln; null oder leer = keine
     * @return list<string> in der Reihenfolge der Rollen
     */
    private function newExtraRoles(?User $actor, string $base, mixed $raw): array
    {
        if ($raw === null || $raw === [] || $raw === '') {
            return [];
        }
        if ($this->roles === null || $actor === null) {
            throw ApiError::invalid(I18n::t('Zusatzrollen lassen sich hier beim Anlegen nicht vergeben.'));
        }
        if (!is_array($raw)) {
            throw ApiError::invalid(I18n::t('Zusatzrollen bitte als Liste angeben.'));
        }
        $wanted = [];
        foreach ($raw as $key) {
            if (!is_string($key) || !$this->roles->exists($key)) {
                throw ApiError::invalid(I18n::t('Unbekannte Zusatzrolle.'));
            }
            if (!RoleService::canBeExtra($key)) {
                throw ApiError::invalid(I18n::t('„{role}“ ist nur als Grundrolle möglich, nicht als Zusatzrolle.', ['role' => $this->roles->label($key)]));
            }
            $wanted[$key] = true;
        }
        unset($wanted[$base]);
        if ($wanted === []) {
            return [];
        }
        if (!$this->roles->allowsExtraRoles($base)) {
            throw ApiError::invalid(I18n::t('Zusatzrollen gibt es nur zu einer Grundrolle, die zur Kompanie gehört, nicht zu „{role}“.', ['role' => $this->roles->label($base)]));
        }
        foreach (array_keys($wanted) as $key) {
            if (!$actor->can(Capability::PromoteUsers) || !$this->roles->canHandle($actor, $key)) {
                throw ApiError::forbidden(I18n::t('Die Zusatzrolle „{role}“ darfst du nicht vergeben.', ['role' => $this->roles->label($key)]));
            }
        }
        return array_values(array_filter(array_keys($this->roles->all()), static fn (string $k): bool => isset($wanted[$k])));
    }

    /**
     * Vor- und Nachname aus der Anfrage: first_name/last_name, sonst name (ein Feld wie früher, z. B. eine noch nicht
     * aktualisierte App; das letzte Wort ist der Nachname). Was fehlt, kommt aus $current.
     *
     * @param array<string, mixed> $in
     * @param array{0: string, 1: string} $current Vor- und Nachname bisher
     * @return array{0: string, 1: string}
     */
    private static function names(array $in, array $current): array
    {
        if (array_key_exists('first_name', $in) || array_key_exists('last_name', $in)) {
            return [
                array_key_exists('first_name', $in) ? Text::line($in['first_name'], PersonName::MAX) : $current[0],
                array_key_exists('last_name', $in) ? Text::line($in['last_name'], PersonName::MAX) : $current[1],
            ];
        }
        return array_key_exists('name', $in) ? PersonName::split(Text::line($in['name'], PersonName::MAX)) : $current;
    }

    /** Vorname ist Pflicht, der Nachname nicht. Gibt den Anzeigenamen zurück. */
    private static function checkNames(string $first, string $last): string
    {
        if ($first === '') {
            throw ApiError::invalid(I18n::t('Bitte einen Vornamen angeben.'));
        }
        $name = PersonName::join($first, $last);
        if (mb_strlen($name) > PersonName::MAX) {
            throw ApiError::invalid(I18n::t('Vor- und Nachname sind zusammen zu lang (höchstens {max} Zeichen).', ['max' => PersonName::MAX]));
        }
        return $name;
    }

    /**
     * Konto mit zufälligem Startpasswort anlegen (geprüft mit prepare()), danach Handynummer und Adresse. Scheitern die,
     * ist das Konto trotzdem angelegt; dann steht ein Hinweis in warning. Mit $noAccess ohne Zugang: Das Passwort erfährt
     * niemand, die Antwort hat no_access statt password.
     *
     * @param array{name: string, first_name: string, last_name: string, login: string, email: string, level: string, phone?: string, address?: array<string, string>|null, extra_roles?: list<string>} $p
     * @return array<string, mixed>
     */
    public function insert(array $p, bool $noAccess = false): array
    {
        ['name' => $name, 'first_name' => $first, 'last_name' => $last, 'login' => $login, 'email' => $email, 'level' => $level] = $p;
        if ($noAccess && $this->settings === null) {
            throw new \LogicException('Mitglieder ohne Zugang brauchen UserSettings.');
        }
        $password = $noAccess ? bin2hex(random_bytes(24)) : Passwords::readable(12);
        try {
            $id = $this->users->create($first, $last, $login, $email, $password, $level);
        } catch (\DomainException $e) {
            throw ApiError::invalid($e->getMessage());
        }
        $this->baseRoleSet($id, '', $level);
        $out = ['id' => $id, 'name' => $name, 'first_name' => $first, 'last_name' => $last, 'username' => $login, 'email' => $email, 'level' => $level];
        $extra = $p['extra_roles'] ?? [];
        if ($extra !== [] && $this->roles !== null) {
            try {
                $this->roles->setExtraRoles($id, $extra);
                $out['extra_roles'] = $extra;
            } catch (\Throwable $e) {
                error_log('Kompanie-App: Zusatzrollen nicht übernommen: ' . $e->getMessage());
                $out['warning'] = I18n::t('Angelegt, aber die Zusatzrollen fehlen noch. Bitte unter „Konto und Rolle“ nachtragen.');
            }
        }
        if ($noAccess) {
            $this->settings?->set($id, self::NO_ACCESS, '1');
            $out['no_access'] = true;
        } else {
            $out['password'] = $password;
        }
        $phone = $p['phone'] ?? '';
        $address = $p['address'] ?? null;
        if ($phone !== '' || $address !== null) {
            try {
                $this->storeContacts($id, $phone !== '' ? $phone : null, $address ?? false);
            } catch (\Throwable $e) {
                error_log('Kompanie-App: Handynummer bzw. Adresse nicht übernommen: ' . $e->getMessage());
                $out['warning'] = trim(($out['warning'] ?? '') . ' ' . I18n::t('Angelegt, aber Handynummer bzw. Adresse fehlen noch. Bitte in den Mitgliedsdetails nachtragen.'));
            }
        }
        return $out;
    }

    /**
     * Konto aus einem freigegebenen Antrag (Selbstregistrierung, Issue #314) anlegen: geprüft mit prepare(), das Passwort hat
     * die Person im Antrag festgelegt (hier nur der Hash). Ohne Startpasswort in der Antwort.
     *
     * @param array{name: string, first_name: string, last_name: string, login: string, email: string, level: string} $p
     * @return array{id: int, name: string, first_name: string, last_name: string, username: string, email: string, level: string}
     */
    public function insertWithPasswordHash(array $p, string $passwordHash): array
    {
        try {
            $id = $this->users->createWithPasswordHash($p['first_name'], $p['last_name'], $p['login'], $p['email'], $passwordHash, $p['level']);
        } catch (\DomainException $e) {
            throw ApiError::invalid($e->getMessage());
        }
        $this->baseRoleSet($id, '', $p['level']);
        return ['id' => $id, 'name' => $p['name'], 'first_name' => $p['first_name'], 'last_name' => $p['last_name'], 'username' => $p['login'], 'email' => $p['email'], 'level' => $p['level']];
    }

    /**
     * Neues Startpasswort für ein Mitglied; meldet alle seine Geräte ab. Bei einem Mitglied ohne Zugang: „Zugang
     * einrichten“ (danach hat es einen). Mit dem Benutzernamen, damit die Person beides bekommt.
     *
     * @return array{password: string, username: string}
     */
    public function resetPassword(User $actor, int $id): array
    {
        if ($actor->id === $id) {
            throw ApiError::invalid(I18n::t('Das eigene Passwort änderst du unter Meins → Konto → Passwort ändern.'));
        }
        $target = $this->users->find($id);
        if (!$target) {
            throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        }
        $this->guardAccount($actor, $target, I18n::t('Das Passwort dieser Person darfst du nicht zurücksetzen.'));
        $password = Passwords::readable(12);
        try {
            $this->users->setPassword($id, $password);
        } catch (\DomainException $e) {
            throw ApiError::forbidden($e->getMessage());
        }
        $this->grantAccess($id);
        return ['password' => $password, 'username' => (string) ($this->users->profile($id)['login'] ?? '')];
    }

    /**
     * Mitglied ohne Zugang mit einer freigegebenen Selbstregistrierung verbinden: Es bekommt Benutzername, E-Mail-Adresse
     * und Passwort aus dem Antrag; Name, Rolle und alle Daten (Ämter, Kompanien, Punkte …) bleiben. Geprüft wie beim
     * Ändern der Angaben (updateProfile). Lässt sich der Benutzername nicht ändern (WordPress ohne Recht), bleibt der alte.
     *
     * @return array{id: int, name: string, first_name: string, last_name: string, username: string, email: string, level: string}
     */
    public function linkRegistration(User $actor, int $id, string $login, string $email, string $passwordHash): array
    {
        $target = $this->users->find($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        if (!$this->hasNoAccess($id)) {
            throw ApiError::invalid(I18n::t('Dieses Mitglied hat schon einen Zugang. Verbinden lässt sich nur ein Mitglied ohne Zugang.'));
        }
        $this->denyFormer($target);
        $this->guardAccount($actor, $target, I18n::t('Dieses Mitglied darfst du nicht mit der Anfrage verbinden.'));
        $in = ['email' => $email] + ($this->users->canChangeLogin() ? ['username' => $login] : []);
        $profile = $this->updateProfile($actor, $id, $in);
        try {
            $this->users->setPasswordHash($id, $passwordHash);
        } catch (\DomainException $e) {
            throw ApiError::forbidden($e->getMessage());
        }
        $this->grantAccess($id);
        return ['id' => $id, 'name' => $target->name, 'first_name' => $target->firstName, 'last_name' => $target->lastName, 'username' => $profile['login'], 'email' => $profile['email'], 'level' => $target->role];
    }

    /**
     * Mitglieder ohne Zugang (ohne Ehemalige), die zu einer Anfrage passen könnten, die besten zuerst: gleiche E-Mail-Adresse,
     * gleicher Name (ohne Unterschied bei Groß- und Kleinschreibung, Leerzeichen, Bindestrichen, ä/ae, ö/oe, ü/ue und ß/ss)
     * oder gleicher Nachname und ein Vorname beginnt mit dem anderen („Chris“/„Christian“). Nur Vorschläge: Verbunden wird
     * erst, wenn jemand es bestätigt.
     *
     * @return list<array{id: int, name: string, match: string}> match: email, name oder similar
     */
    public function noAccessMatches(string $first, string $last, string $email): array
    {
        $users = $this->noAccessMembers();
        if ($users === []) {
            return [];
        }
        $emails = $email !== '' ? $this->users->emails(array_keys($users)) : [];
        $out = [];
        foreach ($users as $id => $u) {
            $match = $email !== '' && isset($emails[$id]) && $emails[$id] !== '' && mb_strtolower($emails[$id]) === mb_strtolower($email)
                ? 'email'
                : self::nameMatch($first, $last, $u);
            if ($match !== null) {
                $out[] = ['id' => $id, 'name' => $u->name, 'match' => $match];
            }
        }
        return self::sortMatches($out);
    }

    /**
     * Passt der Name zu diesem Konto? name: gleich (ohne Unterschied bei Groß- und Kleinschreibung, Leerzeichen,
     * Bindestrichen, ä/ae, ö/oe, ü/ue und ß/ss), similar: gleicher Nachname und ein Vorname beginnt mit dem anderen; sonst
     * null. Auch für freie Namen in Amtszeiten (OfficeService::linkSuggestions).
     */
    public static function nameMatch(string $first, string $last, User $u): ?string
    {
        [$f, $l] = [self::nameKey($first), self::nameKey($last)];
        [$uf, $ul] = [self::nameKey($u->firstName), self::nameKey($u->lastName)];
        return match (true) {
            $uf . $ul === $f . $l && $uf . $ul !== '' => 'name',
            $ul !== '' && $ul === $l && $uf !== '' && $f !== '' && (str_starts_with($uf, $f) || str_starts_with($f, $uf)) => 'similar',
            default => null,
        };
    }

    /**
     * Vorschläge, die besten zuerst (email, name, similar), dann nach Namen.
     *
     * @template T of array{name: string, match: string}
     * @param list<T> $matches
     * @return list<T>
     */
    public static function sortMatches(array $matches): array
    {
        $rank = ['email' => 0, 'name' => 1, 'similar' => 2];
        usort($matches, static fn (array $a, array $b): int => [$rank[$a['match']] ?? 3, mb_strtolower($a['name'])] <=> [$rank[$b['match']] ?? 3, mb_strtolower($b['name'])]);
        return $matches;
    }

    /**
     * Alle Mitglieder ohne Zugang (ohne Ehemalige), nach Namen; zum Auswählen, wenn kein Vorschlag passt.
     *
     * @return array<int, User>
     */
    public function noAccessMembers(): array
    {
        $ids = array_keys($this->noAccessIds());
        if ($ids === []) {
            return [];
        }
        $users = array_filter($this->users->findMany($ids), fn (User $u): bool => $this->formerRole($u) === null);
        uasort($users, static fn (User $a, User $b): int => strcasecmp($a->name, $b->name));
        return $users;
    }

    /** Name zum Vergleichen: klein, Umlaute ausgeschrieben, nur Buchstaben und Ziffern. */
    private static function nameKey(string $name): string
    {
        $s = strtr(mb_strtolower(trim($name)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'ó' => 'o', 'ç' => 'c']);
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
    }

    /**
     * Wer Konten verwalten darf (Passwort zurücksetzen, Angaben ändern, löschen): Admins alle; sonst nur Konten mit
     * Mitgliederbereich bzw. nur Kalender und ohne mehr Rechte als man selbst. Sonst könnte, wer Konten anlegen darf,
     * das Konto einer Person mit mehr Rechten übernehmen, oder (bei WordPress) das Konto einer Person, die gar nicht zur
     * Kompanie gehört (Gast). Personen nur mit dem Kalender (z. B. Anwärter) legt an, wer Konten anlegen darf; ihr Konto
     * darf er deshalb auch verwalten.
     * Gilt auch für das Foto (MemberPhotoService). Ehemalige (Rolle Gast) gelten mit ihrer Grundrolle von vorher: Wer sie
     * als ehemalig eingetragen durfte, darf ihr Konto weiter verwalten.
     */
    public function guardAccount(User $actor, User $target, string $message): void
    {
        $previous = $this->formerRole($target);
        if ($previous !== null) {
            if (!$actor->isAdmin() && ($previous === Roles::ADMIN || $this->roles === null || !$this->roles->canHandle($actor, $previous))) {
                throw ApiError::forbidden($previous === Roles::ADMIN ? I18n::t('Konten von Admins verwalten nur Admins.') : $message);
            }
            return;
        }
        if ($target->isAdmin() && !$actor->isAdmin()) {
            throw ApiError::forbidden(I18n::t('Konten von Admins verwalten nur Admins.'));
        }
        if (!$actor->isAdmin() && !$target->isMember() && !self::calendarOnly($target)) {
            throw ApiError::forbidden(I18n::t('Konten von Personen, die nicht zur Kompanie gehören, verwalten nur Admins.'));
        }
        if ($this->roles !== null && !$this->roles->canHandleUser($actor, $target)) {
            throw ApiError::forbidden($message);
        }
    }

    /**
     * Angaben eines Kontos zum Bearbeiten (für wer Konten anlegt): Name, Benutzername, E-Mail-Adresse. Die Handynummer
     * nur für die Person selbst, intern (ohne $actor) und wer persönliche Angaben sieht (view_personal); sonst ''.
     *
     * @return array{name: string, first_name: string, last_name: string, login: string, email: string, phone: string, can_change_login: bool, can_export: bool}
     */
    public function profile(int $id, ?User $actor = null): array
    {
        $target = $this->users->find($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        if ($actor !== null && $actor->id !== $id) {
            $this->guardAccount($actor, $target, I18n::t('Die Angaben dieser Person darfst du nicht sehen.'));
        }
        $p = $this->users->profile($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        $phone = $actor === null || $actor->id === $id || $actor->can(Capability::ViewPersonal) ? ($this->contacts?->phone($id) ?? '') : '';
        // Auskunft (GET /members/{id}/data): für sich selbst immer, für andere wie PersonalDataExport prüft.
        $canExport = $actor !== null && PersonalDataExport::mayExport($actor, $id);
        return $p + ['phone' => $phone, 'can_change_login' => $this->users->canChangeLogin(), 'can_export' => $canExport];
    }

    /**
     * Persönliche Angaben einer Person (view_personal): E-Mail-Adresse, Handynummer, Adresse. Für alle Konten, ohne die
     * Grenzen von guardAccount (auch die Adresse eines Admins pflegt etwa eine Schriftführerin).
     *
     * @return array{email: string, phone: string, address: array<string, string>|null}
     */
    public function personal(int $id): array
    {
        $p = $this->users->profile($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        $c = $this->contacts?->contact($id) ?? ['phone' => '', 'address' => null];
        return ['email' => $p['email'], 'phone' => $c['phone'], 'address' => $c['address']];
    }

    /**
     * Persönliche Angaben einer Person ändern (manage_personal): email, phone, address; was fehlt, bleibt. Eine andere
     * E-Mail-Adresse nur mit den Grenzen von guardAccount und, wenn die Person sich anmelden kann, nur mit create_users wie
     * ein neues Startpasswort: Über sie lässt sich das Passwort zurücksetzen („Passwort vergessen“). Die eigene nur mit
     * current_password (wie updateProfile).
     *
     * @param array<string, mixed> $in
     * @return array{email: string, phone: string, address: array<string, string>|null}
     */
    public function updatePersonal(User $actor, int $id, array $in): array
    {
        $target = $this->users->find($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        $current = $this->users->profile($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        $phone = array_key_exists('phone', $in) ? self::phoneInput($in['phone']) : null;
        $address = array_key_exists('address', $in) ? Address::parse($in['address']) : false;
        if (array_key_exists('email', $in)) {
            $email = trim(is_string($in['email']) ? $in['email'] : '');
            if (mb_strtolower($email) !== mb_strtolower($current['email'])) {
                if ($actor->id !== $id) {
                    $this->guardEmail($actor, $target);
                }
                $this->updateProfile($actor, $id, ['email' => $email, 'current_password' => $in['current_password'] ?? null]);
            }
        }
        $this->storeContacts($id, $phone, $address);
        return $this->personal($id);
    }

    /** Grenzen für die E-Mail-Adresse einer anderen Person, siehe updatePersonal. */
    private function guardEmail(User $actor, User $target): void
    {
        $this->guardAccount($actor, $target, I18n::t('Die E-Mail-Adresse dieser Person darfst du nicht ändern.'));
        if (!$actor->can(Capability::CreateUsers) && $this->canSignIn($target)) {
            throw ApiError::forbidden(I18n::t('Die E-Mail-Adresse von Personen mit Zugang ändert nur, wer Mitglieder anlegen darf.'));
        }
    }

    /** Darf $actor mit updatePersonal die E-Mail-Adresse dieser Person ändern (für das Formular in der App)? */
    public function canEditEmail(User $actor, int $id): bool
    {
        // Ohne Recht nie, Admins und die Person selbst immer: ohne weitere Abfragen (die Seite einer Person ruft das auf).
        if (!$actor->can(Capability::ManagePersonal)) {
            return false;
        }
        if ($actor->isAdmin() || $actor->id === $id) {
            return true;
        }
        $target = $this->users->find($id);
        if ($target === null) {
            return false;
        }
        try {
            $this->guardEmail($actor, $target);
            return true;
        } catch (ApiError) {
            return false;
        }
    }

    /**
     * Handynummer und Adresse speichern (geprüft mit phoneInput bzw. Address::parse).
     *
     * @param string|null $phone null: unverändert
     * @param array<string, string>|null|false $address false: unverändert, null: entfernen
     */
    public function storeContacts(int $id, ?string $phone, array|null|false $address): void
    {
        if ($this->contacts === null) {
            return;
        }
        $now = $this->time?->nowUtc() ?? gmdate('Y-m-d H:i:s');
        if ($phone !== null) {
            $this->contacts->setPhone($id, $phone, $now);
        }
        if ($address !== false) {
            $this->contacts->setAddress($id, $address, $now);
        }
    }

    /**
     * Vor- und Nachname, E-Mail und Benutzername ändern (Issue #24). Ein neuer Benutzername beendet alle Sitzungen des
     * Kontos; ändert jemand den eigenen, bleibt dieses Gerät angemeldet. Die eigene E-Mail-Adresse nur mit current_password.
     *
     * @param array<string, mixed> $in first_name, last_name (oder name), email, phone, username, current_password
     * @return array{name: string, first_name: string, last_name: string, login: string, email: string, phone: string, can_change_login: bool, can_export: bool}
     */
    public function updateProfile(User $actor, int $id, array $in): array
    {
        $target = $this->users->find($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        if ($actor->id !== $id) {
            $this->guardAccount($actor, $target, I18n::t('Die Angaben dieser Person darfst du nicht ändern.'));
        }
        $current = $this->users->profile($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        [$first, $last] = self::names($in, [$current['first_name'], $current['last_name']]);
        self::checkNames($first, $last);
        $email = array_key_exists('email', $in) ? trim(is_string($in['email']) ? $in['email'] : '') : $current['email'];
        $emailChanged = mb_strtolower($email) !== mb_strtolower($current['email']);
        // Die eigene E-Mail-Adresse nur mit dem aktuellen Passwort, auch in der Verwaltung (siehe updateOwnAccount).
        if ($emailChanged && $actor->id === $id) {
            $this->checkPassword($actor, $in['current_password'] ?? null);
        }
        // Nur Groß-/Kleinschreibung geändert: nicht gegen sich selbst als „schon verwendet“ prüfen.
        if ($emailChanged && $email !== '') {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > self::EMAIL_MAX) {
                throw ApiError::invalid(I18n::t('Die E-Mail-Adresse ist ungültig.'));
            }
            // Auch nicht der Benutzername einer anderen Person: Mit ihm meldet sich die an (siehe isEmailOfOther).
            if ($this->users->emailExists($email) || (mb_strtolower($email) !== mb_strtolower($current['login']) && $this->users->loginExists($email))) {
                throw ApiError::invalid(I18n::t('Diese E-Mail-Adresse wird schon verwendet.'));
            }
        }
        $phone = array_key_exists('phone', $in) ? self::phoneInput($in['phone']) : null;
        if ($phone !== null && $actor->id !== $id && !$actor->can(Capability::ManagePersonal)) {
            throw ApiError::forbidden(I18n::t('Die Handynummer anderer ändert nur, wer persönliche Angaben pflegen darf.'));
        }
        $login = null;
        if (array_key_exists('username', $in)) {
            $wanted = trim(is_string($in['username']) ? $in['username'] : '');
            if ($wanted !== $current['login']) {
                if (!$this->users->canChangeLogin()) {
                    throw ApiError::invalid(I18n::t('Benutzernamen lassen sich hier nicht ändern.'));
                }
                if (!Passwords::validLogin($wanted)) {
                    throw ApiError::invalid(I18n::t('Der Benutzername darf nur Buchstaben (a–z), Ziffern sowie . _ - @ enthalten.'));
                }
                if (mb_strtolower($wanted) !== mb_strtolower($current['login'])
                    && ($this->users->loginExists($wanted) || $this->isEmailOfOther($wanted, $email, $current['email']))) {
                    throw ApiError::invalid(I18n::t('Dieser Benutzername ist schon vergeben.'));
                }
                $login = $wanted;
            }
        }
        try {
            $this->users->updateProfile($id, $first, $last, $email, $login);
        } catch (\DomainException $e) {
            throw ApiError::forbidden($e->getMessage());
        }
        if ($emailChanged && $current['email'] !== '' && $this->emailChanged !== null && $this->canSignIn($target)) {
            ($this->emailChanged)($id, $current['email']);
        }
        $this->storeContacts($id, $phone, false);
        if ($login !== null && $actor->id === $id) {
            $this->auth->afterPasswordChange($id);
        }
        return $this->profile($id, $actor);
    }

    /**
     * Eigene E-Mail-Adresse, Handynummer und Adresse (Meins → Konto).
     *
     * @return array{email: string, phone: string, address: array<string, string>|null}
     */
    public function ownAccount(User $user): array
    {
        return $this->personal($user->id);
    }

    /**
     * Eigene E-Mail-Adresse, Handynummer und Adresse ändern. Eine neue E-Mail-Adresse nur mit dem aktuellen Passwort:
     * Über sie lässt sich (bei WordPress) das Passwort zurücksetzen, eine fremde Sitzung soll so nicht das Konto
     * übernehmen. Die Adresse ohne Passwort.
     *
     * @param array<string, mixed> $in email, phone, address, current_password
     * @return array{email: string, phone: string, address: array<string, string>|null}
     */
    public function updateOwnAccount(User $user, array $in): array
    {
        // Erst alles prüfen, dann schreiben; das Passwort prüft updateProfile. Name und Benutzername ändert hier niemand.
        $address = array_key_exists('address', $in) ? Address::parse($in['address']) : false;
        $this->updateProfile($user, $user->id, array_intersect_key($in, ['email' => true, 'phone' => true, 'current_password' => true]));
        $this->storeContacts($user->id, null, $address);
        return $this->ownAccount($user);
    }

    /**
     * Ist der gewünschte Benutzername die E-Mail-Adresse einer anderen Person? Anmelden geht mit beidem, der Benutzername
     * hat Vorrang: Die andere Person käme mit ihrer Adresse nicht mehr hinein. $own: die eigenen Adressen, die sind erlaubt.
     */
    public function isEmailOfOther(string $login, string ...$own): bool
    {
        return str_contains($login, '@')
            && !in_array(mb_strtolower($login), array_map(mb_strtolower(...), $own), true)
            && $this->users->emailExists($login);
    }

    /** Handynummer prüfen und vereinheitlichen; leer heißt „keine“. */
    public static function phoneInput(mixed $raw): string
    {
        $phone = Text::line(is_string($raw) ? $raw : '');
        if ($phone === '') {
            return '';
        }
        $digits = strlen((string) preg_replace('/\D/', '', $phone));
        if (mb_strlen($phone) > self::PHONE_MAX || preg_match('#^\+?[0-9 ()/-]+$#', $phone) !== 1 || $digits < 5 || $digits > 20) {
            throw ApiError::invalid(I18n::t('Die Handynummer ist ungültig. Erlaubt sind Ziffern, Leerzeichen und + ( ) / -, z. B. +49 171 1234567.'));
        }
        return $phone;
    }

    /**
     * Konto aus der App entfernen (Issue #24): Standalone wird es gelöscht, bei WordPress verliert es seine Rolle in der
     * App. Die eigenen Daten löscht danach App::userDeleted().
     */
    public function removeAccount(User $actor, int $id): void
    {
        if ($actor->id === $id) {
            throw ApiError::invalid(I18n::t('Das eigene Konto kannst du hier nicht löschen.'));
        }
        $target = $this->users->find($id) ?? throw ApiError::notFound(I18n::t('Mitglied nicht gefunden.'));
        $this->guardAccount($actor, $target, I18n::t('Dieses Konto darfst du nicht löschen.'));
        if ($target->isAdmin() && $this->users->countAdmins() <= 1) {
            throw ApiError::invalid(I18n::t('Der letzte Admin kann nicht gelöscht werden.'));
        }
        try {
            $this->users->removeAccount($id);
        } catch (\DomainException $e) {
            throw ApiError::forbidden($e->getMessage());
        }
    }

    public function changeOwnPassword(User $user, mixed $current, mixed $new): void
    {
        $current = is_string($current) ? $current : '';
        $new = is_string($new) ? $new : '';
        $this->checkPassword($user, $current);
        if (mb_strlen($new) < Passwords::MIN_LENGTH) {
            throw ApiError::invalid(I18n::t('Das neue Passwort muss mindestens {min} Zeichen lang sein.', ['min' => Passwords::MIN_LENGTH]));
        }
        if ($new !== trim($new)) {
            throw ApiError::invalid(I18n::t('Das neue Passwort darf nicht mit Leerzeichen beginnen oder enden.'));
        }
        if ($new === $current) {
            throw ApiError::invalid(I18n::t('Das neue Passwort muss sich vom aktuellen unterscheiden.'));
        }
        try {
            $this->users->setPassword($user->id, $new);
        } catch (\DomainException $e) {
            throw ApiError::forbidden($e->getMessage());
        }
        $this->auth->afterPasswordChange($user->id);
    }

    /**
     * Aktuelles Passwort prüfen (Passwort oder E-Mail-Adresse ändern). Wer nur eine fremde Sitzung hat (z. B. ein nicht
     * abgemeldetes Gerät), soll das Passwort nicht unbegrenzt raten und so das Konto übernehmen können. Jeder Versuch
     * wird vor der Prüfung atomar gezählt (auch bei gleichzeitigen Anfragen).
     */
    public function checkPassword(User $user, mixed $current): void
    {
        $current = is_string($current) ? $current : '';
        if ($this->cache !== null && $this->cache->increment('pwchange_' . $user->id, 900) > self::PASSWORD_ATTEMPTS) {
            throw new ApiError(429, 'too_many_attempts', I18n::t('Zu viele Versuche. Bitte in 15 Minuten erneut versuchen.'));
        }
        if ($current === '' || !$this->users->verifyPassword($user->id, $current)) {
            throw ApiError::invalid(I18n::t('Das aktuelle Passwort ist falsch.'));
        }
    }
}
