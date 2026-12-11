<?php

declare(strict_types=1);

namespace KompanieApp\Core\Auth;

/**
 * Feste Rollen und die Rollen älterer Installationen.
 *
 * Welche Rollen es gibt und welche Rechte sie haben, entscheidet der Admin der Kompanie in der App
 * (Domain\RoleService). Fest sind guest (gilt auch ohne Anmeldung), member (Mitglied, Rolle neuer Konten) und admin
 * (alle Rechte); sie lassen sich umbenennen (Mitglied und Admin bekommen auch einen Punktefaktor), bei Gast und
 * Mitglied auch die Rechte (alle vergebbaren, Gast nie member). Weitere
 * Standardrollen bringen die Bereiche mit, wenn der Admin sie einschaltet (Domain\Features, z. B. „Punkte verwalten“).
 * Anwärter (Issue #23) legt der Admin als eigene Rolle an, z. B. nur mit dem internen Kalender.
 */
final class Roles
{
    public const GUEST = 'guest';
    /** Frühere feste Rolle „Anwärter“; Installationen, die sie hatten, behalten sie als eigene Rolle (RoleService). */
    public const CANDIDATE = 'candidate';
    public const MEMBER = 'member';
    public const ADMIN = 'admin';
    /** Vorlagen bis Issue #28; nur noch in Installationen, die sie schon hatten (LEGACY). */
    public const ORGANIZER = 'organizer';
    public const MANAGER = 'manager';

    /** Längster Schlüssel (Spalte users.level der eigenständigen Version: varchar(10)). */
    public const KEY_MAX = 10;

    /**
     * Was ohne Anmeldung zu sehen war, bevor sich das einstellen ließ: die Vorgabe für Gast (gilt auch ohne Anmeldung)
     * und für jede Rolle beim Update (RoleService::migrateViewRights).
     */
    public const PUBLIC_DEFAULTS = ['view_events', 'view_news', 'view_gallery', 'view_directory', 'view_offices', 'view_former'];

    /**
     * Rechte zum Sehen, die erst später dazukamen (Bereiche Kompanien und Sponsoren, Issue #278): Bei der Ersteinrichtung
     * haben sie Gast, Mitglied und die früheren festen Rollen; beim Update bekommt sie jede Rolle außer Admin einmal
     * (RoleService::migrateAddedViewRights), damit nach dem Einschalten des Bereichs jemand etwas sieht. Der Bereich selbst
     * ist anfangs aus. Ein neues Recht dieser Art kommt hier hinten dazu.
     */
    public const ADDED_VIEW = ['view_companies', 'view_sponsors'];

    /**
     * Was der frühere Mitgliederbereich (Recht member) alles einschloss, dazu das Öffentliche: mit ADDED_VIEW die Vorgabe
     * für Mitglied und die Rollen, die die Bereiche mitbringen; ohne sie, was beim Update für member galt (expandLegacy).
     */
    public const MEMBER_DEFAULTS = [
        'member', 'calendar', 'respond_calendar', 'view_intern', ...self::PUBLIC_DEFAULTS, 'view_gallery_internal', 'view_own_points',
        'view_own_penalties', 'view_own_rank', 'view_own_attendance', 'view_birthdays', 'vote_polls', 'view_documents',
        'view_board', 'view_ranks', 'view_catalog',
    ];

    /**
     * Feste Rollen in der Reihenfolge der Anzeige: Schlüssel => Rechte, wie bei der Ersteinrichtung. Die Bezeichnungen
     * kommen dann aus kompanie.json (labels.roles). Admin hat immer alle Rechte; bei Gast und Mitglied lässt sich jedes
     * vergebbare Recht geben; Mitglied hat immer member, Gast nie (bei ihm entfällt diese Voraussetzung).
     *
     * @var array<string, string[]>
     */
    public const TEMPLATES = [
        self::GUEST => [...self::PUBLIC_DEFAULTS, ...self::ADDED_VIEW],
        self::MEMBER => [...self::MEMBER_DEFAULTS, ...self::ADDED_VIEW],
        self::ADMIN => [],
    ];

    /**
     * Rollen, die Installationen vor Issue #28 fest hatten. Wer auf diese Version wechselt, behält sie
     * (mit ihren Bezeichnungen aus kompanie.json), damit niemand Rechte verliert.
     *
     * @var array<string, string[]>
     */
    public const LEGACY = [
        self::ORGANIZER => [...self::MEMBER_DEFAULTS, ...self::ADDED_VIEW, 'manage_events', 'view_restricted_documents', 'manage_documents'],
        self::MANAGER => [...self::MEMBER_DEFAULTS, ...self::ADDED_VIEW, 'manage_events', 'view_restricted_documents', 'manage_documents', 'view_points', 'manage_points', 'view_penalties', 'manage_penalties'],
    ];

    /** Frühere feste Rolle „Anwärter“: interner Kalender und das Brett (wie damals mit dem Kalender), dazu das Öffentliche. */
    public const CANDIDATE_DEFAULTS = ['calendar', 'respond_calendar', 'view_board', ...self::PUBLIC_DEFAULTS, ...self::ADDED_VIEW];

    /**
     * Rechte, die der Admin einer Rolle geben kann, in der Reihenfolge der Anzeige (Gruppen in capabilities.ts).
     * manage_settings (Einstellungen, Updates, Datensicherung, also auch das Einspielen von Programmcode) bleibt den
     * Admins vorbehalten.
     */
    public const GRANTABLE = [
        // Tabs und Navigation
        Capability::ViewEvents,
        Capability::ViewNews,
        Capability::ViewGallery,
        Capability::ViewCompanies,
        Capability::ViewSponsors,
        Capability::ViewIntern,
        // Mitgliederbereich
        Capability::Member,
        Capability::ViewOwnPoints,
        Capability::ViewOwnPenalties,
        Capability::ViewOwnRank,
        Capability::ViewOwnAttendance,
        Capability::Calendar,
        Capability::RespondCalendar,
        Capability::ViewGalleryInternal,
        Capability::ViewBirthdays,
        Capability::VotePolls,
        // Intern
        Capability::ViewDirectory,
        Capability::ViewOffices,
        Capability::ViewFormer,
        Capability::ViewDocuments,
        Capability::ViewBoard,
        Capability::ViewRanks,
        Capability::ViewCatalog,
        // Inhalte verwalten
        Capability::ManageEvents,
        Capability::ViewResponses,
        Capability::ManageCalendar,
        Capability::ManageNews,
        Capability::ViewRestrictedDocuments,
        Capability::ManageDocuments,
        Capability::ViewBoardHistory,
        Capability::PostBoard,
        Capability::ViewPollResults,
        Capability::ManagePolls,
        Capability::ViewLists,
        Capability::ManageLists,
        Capability::EditListRows,
        Capability::ViewMail,
        Capability::SendMail,
        Capability::ManageSponsors,
        Capability::ViewCompanyMembers,
        Capability::ManageCompanies,
        Capability::SubmitGallery,
        Capability::ViewSubmissions,
        Capability::ReviewGallery,
        Capability::ManageGallery,
        Capability::ManagePages,
        Capability::ManageWebsite,
        // Kompanie verwalten
        Capability::ViewPoints,
        Capability::ManagePoints,
        Capability::ViewPenalties,
        Capability::ManagePenalties,
        Capability::ViewPromotions,
        Capability::ManageRanks,
        Capability::ViewTitles,
        Capability::ManageTitles,
        Capability::ViewAttendance,
        Capability::ManageAttendance,
        Capability::ManageOffices,
        Capability::ViewInventory,
        Capability::ManageInventory,
        Capability::ViewJubilees,
        Capability::ManageJubilees,
        Capability::ViewWorkDuties,
        Capability::ManageWorkDuties,
        // Mitglieder und Rollen
        Capability::ViewPersonal,
        Capability::ManagePersonal,
        Capability::ViewAccounts,
        Capability::CreateUsers,
        Capability::ManageFormer,
        Capability::ViewPassive,
        Capability::ManagePassive,
        Capability::PromoteUsers,
        Capability::ViewReports,
        Capability::ReviewReports,
        Capability::ViewChanges,
    ];

    /**
     * Rechte nach den festen und früheren Rollen (auch Anwärter), ohne die Einstellungen der Installation (für
     * Adapter, solange die App noch nicht steht, und für Tests).
     *
     * @return Capability[]
     */
    public static function templateCapabilities(string $key): array
    {
        if ($key === self::ADMIN) {
            return Capability::cases();
        }
        $caps = self::TEMPLATES[$key] ?? self::LEGACY[$key] ?? ($key === self::CANDIDATE ? self::CANDIDATE_DEFAULTS : []);
        return self::from($caps);
    }

    /**
     * Rechte aus ihren Werten; unbekannte fallen weg, Doppelte auch.
     *
     * @param string[] $values
     * @return Capability[]
     */
    public static function from(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $cap = Capability::tryFrom($v);
            if ($cap !== null && !in_array($cap, $out, true)) {
                $out[] = $cap;
            }
        }
        return $out;
    }

    /**
     * Rechte, wie sie vor dem Aufteilen gemeint waren (für die Migration und ältere Sicherungen): Jeder sah das
     * Öffentliche, der Mitgliederbereich (member) schloss alles ein, was MEMBER_DEFAULTS aufzählt, der Kalender ohne
     * ihn das Brett.
     *
     * @param string[] $values
     * @return string[]
     */
    public static function expandLegacy(array $values): array
    {
        $add = in_array('member', $values, true) ? self::MEMBER_DEFAULTS : (in_array('calendar', $values, true) ? ['view_board'] : []);
        return array_values(array_unique([...$values, ...self::PUBLIC_DEFAULTS, ...$add]));
    }

    /** Fest: nicht löschbar (umbenennen geht; bei Gast und Mitglied lassen sich die Rechte ändern). */
    public static function isSystem(string $key): bool
    {
        return isset(self::TEMPLATES[$key]);
    }
}
