<?php

declare(strict_types=1);

namespace KompanieApp\Core\Mcp;

/**
 * Werkzeuge des MCP-Endpunkts (Plan „MCP-Server für die Kompanie-Apps“, Schritt 2, erweitert in Schritt 5). Jedes Werkzeug ruft genau eine
 * bestehende Route der API auf (Http\Api::handle), damit Rechte, Bereiche, Wartung, Änderungsprotokoll und
 * Nutzungsauswertung dieselben bleiben wie in der App. Nur diese Routen nehmen ein Zugriffstoken an (neben denen mit
 * Route::$token).
 *
 * Bewusst nicht dabei (Plan): Löschen, Rollen und Rechte, Konten ändern (außer dem Annehmen einer Zugangsanfrage mit der
 * Standardrolle), E-Mails senden, Einstellungen, Updates und Sicherungen. Lesen darf ein Zugang seit dem 09.12.2026
 * alles, was die Person in der App sieht, auch Konten und versendete E-Mails, in den angehakten Bereichen (Mcp\Areas).
 * Nachrichten ans Brett gehen nie per Mail hinaus (mail ist fest false), damit Text aus der App, der wie eine Anweisung
 * aussieht, niemanden außerhalb der App erreicht.
 *
 * Namen und Beschreibungen sind englisch und neutral; die Daten kommen in der Sprache der Installation.
 *
 * @phpstan-type ToolDef array{name: string, title: string, description: string, method: string, path: string, write: bool, list: bool, input: array<string, mixed>, area: string}
 */
final class Tools
{
    /** Höchstzahl der Einträge einer Liste in einer Antwort, ohne Angabe von limit */
    public const LIMIT = 50;
    public const LIMIT_MAX = 200;

    /** @var list<ToolDef>|null */
    private static ?array $all = null;

    /** @return list<ToolDef> */
    public static function all(): array
    {
        return self::$all ??= self::build();
    }

    /** @return ToolDef|null */
    public static function find(string $name): ?array
    {
        foreach (self::all() as $tool) {
            if ($tool['name'] === $name) {
                return $tool;
            }
        }
        return null;
    }

    /** Nimmt die Route (Methode und Pfad mit Platzhaltern, z. B. „/events/{id}“) ein Zugriffstoken an, weil ein Werkzeug sie aufruft? */
    public static function covers(string $method, string $path): bool
    {
        return self::forRoute($method, $path) !== null;
    }

    /** @return ToolDef|null Werkzeug, das diese Route aufruft */
    public static function forRoute(string $method, string $path): ?array
    {
        foreach (self::all() as $tool) {
            if ($tool['method'] === $method && $tool['path'] === $path) {
                return $tool;
            }
        }
        return null;
    }

    /**
     * Anfrage an die API für einen Aufruf: Methode, Pfad mit eingesetzten Platzhaltern, Abfrage und Inhalt.
     *
     * @param ToolDef $tool
     * @param array<string, mixed> $args geprüft gegen das Schema (McpServer::check)
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>}
     */
    public static function request(array $tool, array $args): array
    {
        $path = $tool['path'];
        foreach (['id', 'key'] as $param) {
            if (str_contains($path, '{' . $param . '}')) {
                $path = str_replace('{' . $param . '}', rawurlencode((string) $args[$param]), $path);
                unset($args[$param]);
            }
        }
        unset($args['limit']);
        if ($tool['name'] === 'post_board_message') {
            $args['mail'] = false;
        }
        // Bei GET werden übrige Argumente zur Abfrage (z. B. page, days, from), wie die App sie schickt.
        return $tool['method'] === 'GET'
            ? [$tool['method'], $path, array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $args), []]
            : [$tool['method'], $path, [], $args];
    }

    /** @return list<ToolDef> */
    private static function build(): array
    {
        $none = self::object([]);
        $limit = ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::LIMIT_MAX, 'description' => 'Maximum number of entries to return (default ' . self::LIMIT . ').']];
        $listOnly = self::object($limit);
        $id = static fn (string $what): array => ['id' => ['type' => 'integer', 'minimum' => 1, 'description' => $what]];
        $event = [
            'title' => ['type' => 'string', 'maxLength' => 191, 'description' => 'Title (one line).'],
            'start_date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Start date YYYY-MM-DD.'],
            'start_time' => ['type' => 'string', 'description' => 'Start time HH:MM, empty for all-day.'],
            'end_date' => ['type' => 'string', 'description' => 'End date YYYY-MM-DD or empty.'],
            'end_time' => ['type' => 'string', 'description' => 'End time HH:MM or empty.'],
            'location' => ['type' => 'string'],
            'description' => ['type' => 'string', 'description' => 'Plain text description.'],
            'url' => ['type' => 'string', 'description' => 'Link with more information (https).'],
        ];
        $calendar = $event + ['respond_until' => ['type' => 'string', 'description' => 'Deadline for replies YYYY-MM-DD (at most the start date) or empty.']];
        return [
            self::tool('whoami', 'Who am I', 'Returns the installation (company app), the signed-in person with roles and permissions, and the scope of this access (read or write). Call this first to know where and as whom you act.', 'GET', '/me', false, false, $none, Areas::GENERAL),
            self::tool('list_public_events', 'List public events', 'Upcoming public events of the company (the ones shown on the website).', 'GET', '/events', false, true, $listOnly),
            self::tool('list_calendar', 'List internal calendar', 'Upcoming entries of the internal calendar with the own reply (accepted/declined), with the permission counts of replies, and files attached in Google Calendar (title, type, links). The key of an entry is used by get_event_responses and record_attendance.', 'GET', '/calendar', false, true, $listOnly),
            self::tool('get_event_responses', 'Get replies to an event', 'Who accepted or declined an entry of the internal calendar.', 'GET', '/calendar/{key}/responses', false, false, self::object(['key' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+$', 'description' => 'Key of the calendar entry (from list_calendar).']], ['key'])),
            self::tool('list_members', 'List members', 'Member directory: ids, names, ranks and titles as far as the person may see them. Ids are used by record_attendance.', 'GET', '/directory', false, true, $listOnly),
            self::tool('list_attendance_lists', 'List attendance lists', 'The latest attendance lists with counts.', 'GET', '/attendance', false, true, $listOnly),
            self::tool('get_attendance_list', 'Get attendance list', 'One attendance list with the status of every person (present, excused, absent).', 'GET', '/attendance/{id}', false, false, self::object($id('Id of the attendance list (from list_attendance_lists).'), ['id'])),
            self::tool('list_board_messages', 'List board messages', 'Current messages of the notice board that the person may read.', 'GET', '/board', false, true, $listOnly),
            self::tool('list_polls', 'List polls', 'Polls with their state; results as far as the person may see them.', 'GET', '/polls', false, true, $listOnly),
            self::tool('get_poll', 'Get poll', 'One poll with its options and, if visible, the results.', 'GET', '/polls/{id}', false, false, self::object($id('Id of the poll (from list_polls).'), ['id'])),
            self::tool('get_app_status', 'Get app status', 'Technical status of the installation (version, updates, tasks, errors) and exact software versions (PHP, database, on WordPress core, theme and all plugins). Admins only.', 'GET', '/admin/status', false, false, $none, Areas::ADMIN),
            // Weitere Bereiche zum Lesen (Schritt 5): je eine Route der App, Rechte wie dort.
            self::tool('list_birthdays', 'List birthdays', 'Visible birthdays of members from today on (never the year of birth). Optional days limits to the next N days.', 'GET', '/birthdays', false, true, self::object($limit + ['days' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 366, 'description' => 'Only the next N days.']])),
            self::tool('list_jubilees', 'List jubilees', 'Membership jubilees of a year (default: current year) with their honors.', 'GET', '/jubilees', false, false, self::object(['year' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => 9999, 'description' => 'Year, default current year.']]), 'directory'),
            self::tool('list_promotions', 'List promotions', 'Members due for promotion to the next rank and those close to it.', 'GET', '/promotions', false, false, $none),
            self::tool('list_ranks', 'List ranks', 'Ranks of the company in their order.', 'GET', '/ranks', false, true, $listOnly),
            self::tool('get_my_rank', 'Get my rank', 'Own rank, points and what is missing for the next rank.', 'GET', '/me/rank', false, false, $none),
            self::tool('list_titles', 'List titles', 'Titles (e.g. functions) and who holds them.', 'GET', '/titles', false, true, $listOnly),
            self::tool('list_offices', 'List offices', 'Offices with their current and former holders.', 'GET', '/offices', false, false, $none),
            self::tool('list_companies', 'List companies', 'Companies of the brotherhood, with members as far as the person may see them.', 'GET', '/companies', false, false, $none),
            self::tool('list_former_members', 'List former members', 'Directory of former members as far as the person may see them.', 'GET', '/directory/former', false, true, $listOnly),
            self::tool('list_passive_members', 'List passive members', 'Passive members with fee payments; address, phone, e-mail and date of birth only with the permission for personal data.', 'GET', '/passive-members', false, false, $none),
            self::tool('get_passive_member', 'Get passive member', 'One passive member with payments.', 'GET', '/passive-members/{id}', false, false, self::object($id('Id of the passive member (from list_passive_members).'), ['id'])),
            self::tool('list_news', 'List news', 'News of the company, newest first, in pages.', 'GET', '/news', false, true, self::object($limit + ['page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page, default 1.']])),
            self::tool('get_news', 'Get news', 'One news item with its full text.', 'GET', '/news/{key}', false, false, self::object(['key' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+$', 'description' => 'Key of the news item (from list_news).']], ['key'])),
            self::tool('list_pages', 'List pages', 'Own pages of the app that the person may see. Persons who manage pages also get drafts (published: false), pages with changes that are not published yet (draft: true) and pages that are only on the website (in_app: false).', 'GET', '/pages', false, false, $none),
            self::tool('get_page', 'Get page', 'One own page with its blocks, as published.', 'GET', '/pages/{id}', false, false, self::object($id('Id of the page (from list_pages).') + ['draft' => ['type' => 'boolean', 'description' => 'The draft instead of the published version, if there is one (only for persons who manage pages).']], ['id'])),
            self::tool('list_documents', 'List documents', 'Documents (names, categories, links) that the person may see.', 'GET', '/documents', false, false, $none),
            self::tool('get_document_texts', 'Get document texts', 'Text of the files of the documents the person may see, to search or quote their content; ids as in list_documents. Empty text: the file has no text (scan, picture); null: not read yet.', 'GET', '/documents/texts', false, false, $none),
            self::tool('list_gallery', 'List gallery', 'Gallery albums by year.', 'GET', '/gallery', false, false, $none),
            self::tool('get_album', 'Get album', 'One gallery album with its pictures and videos.', 'GET', '/gallery/{id}', false, false, self::object($id('Id of the album (from list_gallery).'), ['id'])),
            self::tool('list_lists', 'List lists', 'Lists of the company (e.g. who brings what) with counts.', 'GET', '/lists', false, true, $listOnly),
            self::tool('get_list', 'Get list', 'One list with all entries.', 'GET', '/lists/{id}', false, false, self::object($id('Id of the list (from list_lists).'), ['id'])),
            self::tool('list_my_lists', 'List my lists to fill in', 'Lists the person is asked to fill in.', 'GET', '/fill-lists', false, true, $listOnly),
            self::tool('get_my_list', 'Get list to fill in', 'One list the person fills in, with row and column keys for fill_list_cell.', 'GET', '/fill-lists/{id}', false, false, self::object($id('Id of the list (from list_my_lists).'), ['id'])),
            self::tool('get_my_points', 'Get my points', 'Own points with their entries.', 'GET', '/me/points', false, false, $none),
            self::tool('get_my_penalties', 'Get my penalties', 'Own penalties and what is still open.', 'GET', '/me/penalties', false, false, $none),
            self::tool('get_my_attendance', 'Get my attendance', 'Own attendance (present, excused, absent) per year.', 'GET', '/me/attendance', false, false, $none),
            self::tool('list_point_catalog', 'List point catalog', 'What gives how many points.', 'GET', '/catalog', false, true, $listOnly),
            self::tool('list_open_penalties', 'List open penalties', 'Penalties not paid yet, per person.', 'GET', '/penalties/open', false, true, $listOnly),
            self::tool('list_inventory', 'List inventory', 'Items of the inventory with location and stock.', 'GET', '/inventory', false, true, $listOnly),
            self::tool('list_inventory_issues', 'List issued items', 'Items currently issued to persons.', 'GET', '/inventory/issues', false, true, $listOnly),
            self::tool('list_registrations', 'List access requests', 'Open requests for an access to the app.', 'GET', '/registrations', false, false, $none, Areas::ACCOUNTS),
            self::tool('list_admissions', 'List admissions', 'Candidates and whether they meet the rules for admission as a member.', 'GET', '/admissions', false, false, $none),
            self::tool('list_bug_reports', 'List bug reports', 'Bug reports from the app waiting for review.', 'GET', '/reports/review', false, false, $none, Areas::ADMIN),
            self::tool('get_change_log', 'Get change log', 'Changes in the app with old and new values. Optional period (default: recent changes).', 'GET', '/admin/changes', false, false, self::object([
                'from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'From YYYY-MM-DD.'],
                'to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'To YYYY-MM-DD.'],
            ]), Areas::ADMIN),
            // Alles lesen (Wunsch vom 09.12.2026): die übrigen lesenden Routen der App, Rechte wie dort. Konten und versendete
            // E-Mails mit eigenem Häkchen (Bereiche accounts bzw. mail), Entscheidung von Christian am 09.12.2026.
            self::tool('get_my_account', 'Get my account', 'Own account: name, login, e-mail address and phone.', 'GET', '/me/account', false, false, $none, Areas::GENERAL),
            self::tool('get_my_admission', 'Get my admission status', 'For candidates: whether the own rules for admission as a member are met.', 'GET', '/me/admission', false, false, $none, Areas::GENERAL),
            self::tool('get_my_birthday', 'Get my birthday', 'Own birthday as stored in the app and whether others see it.', 'GET', '/me/birthday', false, false, $none),
            self::tool('get_my_join_year', 'Get my join year', 'Own year of joining.', 'GET', '/me/join-year', false, false, $none, Areas::GENERAL),
            self::tool('get_my_equipment', 'Get my equipment', 'Inventory items currently issued to the person.', 'GET', '/me/equipment', false, true, $listOnly),
            self::tool('list_my_passive_members', 'List my passive members', 'Passive members the person looks after.', 'GET', '/me/passive-members', false, true, $listOnly),
            self::tool('list_my_bug_reports', 'List my bug reports', 'Bug reports the person sent from the app and their state.', 'GET', '/reports/mine', false, true, $listOnly, Areas::GENERAL),
            self::tool('list_members_admin', 'List members (administration)', 'Members as in the administration with role, rank, titles, the join date and whether the person is hidden from guests (guest_hidden). all true adds accounts without member role; candidates true lists candidates. E-mail addresses come with get_member or get_account.', 'GET', '/members', false, true, self::object($limit + [
                'all' => ['type' => 'boolean', 'description' => 'Also accounts without member role (needs the permission to see accounts).'],
                'candidates' => ['type' => 'boolean', 'description' => 'Candidates instead of members.'],
            ]), Areas::ACCOUNTS),
            self::tool('get_member', 'Get member', 'Details of one member as in the administration; e-mail, phone and address only with the permission for personal data.', 'GET', '/members/{id}', false, false, self::object($id('Account id (from list_members_admin).'), ['id']), Areas::ACCOUNTS),
            self::tool('get_members', 'Get several members', 'Details of up to 25 members at once, like get_member.', 'GET', '/members/details', false, false, self::object(['ids' => ['type' => 'string', 'pattern' => '^\d+(,\d+)*$', 'description' => 'Account ids separated by commas, at most 25.']], ['ids']), Areas::ACCOUNTS),
            self::tool('get_account', 'Get account', 'Account of a person: name, login and the e-mail address of the login; phone only with the permission for personal data.', 'GET', '/members/{id}/account', false, false, self::object($id('Account id.'), ['id']), Areas::ACCOUNTS),
            self::tool('list_former_members_admin', 'List former members (administration)', 'Former members with dates and whether they are hidden from guests (guest_hidden), as in the administration.', 'GET', '/members/former', false, true, $listOnly, Areas::ACCOUNTS),
            self::tool('get_jubilee_settings', 'Get jubilee settings', 'Which membership years count as jubilees and their honors.', 'GET', '/jubilees/settings', false, false, $none, 'directory'),
            self::tool('get_directory_counts', 'Get member counts', 'Number of members per group in the member directory.', 'GET', '/directory/counts', false, false, $none),
            self::tool('list_calendar_entries', 'List calendar entries kept in the app', 'Upcoming entries of the internal calendar kept in the app with their numeric ids (for update_calendar_entry).', 'GET', '/calendar/entries', false, true, $listOnly),
            self::tool('list_attendance_events', 'List events for attendance', 'Calendar entries an attendance list can be made for.', 'GET', '/attendance/events', false, true, $listOnly),
            self::tool('list_my_submissions', 'List my gallery submissions', 'Pictures and videos the person submitted to the gallery and their state.', 'GET', '/gallery/submissions', false, false, $none),
            self::tool('list_gallery_review', 'List gallery submissions to review', 'Submitted pictures and videos waiting for review.', 'GET', '/gallery/review', false, false, $none),
            self::tool('list_gallery_albums', 'List gallery albums (administration)', 'All albums with id, title, year and source.', 'GET', '/gallery/albums', false, false, $none),
            self::tool('get_album_admin', 'Get album (administration)', 'One album of the own server with all pictures, also internal ones.', 'GET', '/admin/gallery/albums/{id}', false, false, self::object($id('Id of the album (from list_gallery_albums).'), ['id']), 'gallery'),
            self::tool('list_gallery_failed', 'List failed gallery imports', 'Pictures that could not be taken over from Google Drive.', 'GET', '/admin/gallery/failed', false, false, $none, Areas::ADMIN),
            self::tool('list_sponsors', 'List sponsors', 'Sponsors with link, in their order.', 'GET', '/sponsors', false, true, $listOnly),
            self::tool('list_work_duties', 'List work duties', 'Upcoming work duties with the own assignment.', 'GET', '/work-duties', false, true, $listOnly),
            self::tool('list_work_duties_admin', 'List work duties (administration)', 'All work duties with assigned people and state.', 'GET', '/work-duties/manage', false, false, $none),
            self::tool('get_work_duty', 'Get work duty', 'One work duty with the people assigned.', 'GET', '/work-duties/{id}', false, false, self::object($id('Id of the work duty.'), ['id'])),
            self::tool('get_board_readers', 'Get readers of a board message', 'Who read a message of the notice board (as far as the person may see it).', 'GET', '/board/{id}/reads', false, false, self::object($id('Id of the board message.'), ['id'])),
            self::tool('list_board_history', 'List ended board messages', 'Board messages that are no longer shown.', 'GET', '/board/history', false, true, $listOnly),
            self::tool('get_board_message_history', 'Get versions of a board message', 'Earlier versions of a board message.', 'GET', '/board/{id}/history', false, false, self::object($id('Id of the board message.'), ['id'])),
            self::tool('list_inventory_locations', 'List inventory locations', 'Places where inventory is kept.', 'GET', '/inventory/locations', false, true, $listOnly),
            self::tool('list_inventory_reservations', 'List inventory reservations', 'Reservations of inventory materials for members over whole days, with state (reserved, due = to pick up today, expired, issued, returned, cancelled).', 'GET', '/inventory/reservations', false, true, $listOnly),
            self::tool('check_inventory_availability', 'Check inventory availability', 'How much of a material is free over whole days from–to, counting other reservations and what is issued from reservations.', 'GET', '/inventory/availability', false, false, self::object([
                'material_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Id of the material (from list_inventory_materials).'],
                'from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'First day YYYY-MM-DD.'],
                'to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Last day YYYY-MM-DD.'],
            ], ['material_id', 'from', 'to'])),
            self::tool('get_member_inventory_reservations', 'Get inventory reservations of a member', 'Reservations of inventory materials for a member.', 'GET', '/members/{id}/inventory-reservations', false, true, self::object($limit + $id('Account id.'), ['id'])),
            self::tool('get_my_inventory_reservations', 'Get my inventory reservations', 'Inventory materials reserved for the person that are still to be picked up.', 'GET', '/me/inventory-reservations', false, true, $listOnly),
            self::tool('list_inventory_materials', 'List inventory materials', 'The list of materials (name, unit, category); each item at a location belongs to one material.', 'GET', '/inventory/materials', false, true, $listOnly),
            self::tool('get_inventory_log', 'Get inventory log', 'Recent movements of the whole inventory, newest first; before for older entries.', 'GET', '/inventory/log', false, false, self::object(['before' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only entries older than this log id.']])),
            self::tool('get_inventory_item_log', 'Get log of an inventory item', 'Movements of one item, newest first.', 'GET', '/inventory/{id}/log', false, false, self::object($id('Id of the item (from list_inventory).') + ['before' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only entries older than this log id.']], ['id'])),
            self::tool('get_member_equipment', 'Get equipment of a member', 'Inventory items currently issued to a member.', 'GET', '/members/{id}/equipment', false, true, self::object($limit + $id('Account id.'), ['id'])),
            self::tool('get_passive_settings', 'Get passive member settings', 'Yearly fee and payment methods for passive members.', 'GET', '/passive-members/settings', false, false, $none),
            self::tool('list_mails', 'List sent e-mails', 'E-mails sent from the app, newest first.', 'GET', '/mails', false, true, $listOnly),
            self::tool('get_mail', 'Get sent e-mail', 'One sent e-mail with recipients and content.', 'GET', '/mails/{id}', false, false, self::object($id('Id of the e-mail (from list_mails).'), ['id'])),
            self::tool('get_activity', 'Get activity overview', 'Usage of the app: active people and areas in a period (default: recent days); with per-person tracking each account with last activity, role, extra roles and whether it is a former member or has no access.', 'GET', '/admin/activity', false, false, self::object([
                'from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'From YYYY-MM-DD.'],
                'to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'To YYYY-MM-DD.'],
            ]), Areas::ADMIN),
            self::tool('get_activity_entries', 'Get activity entries', 'Single activity entries in a period, optionally of one person.', 'GET', '/admin/activity/entries', false, false, self::object([
                'from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'From YYYY-MM-DD.'],
                'to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'To YYYY-MM-DD.'],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this account.'],
            ]), Areas::ADMIN),
            self::tool('list_report_sections', 'List report sections', 'Sections the person may put into the report (for get_report).', 'GET', '/admin/report/sections', false, false, $none, Areas::ADMIN),
            self::tool('get_report', 'Get report', 'Report of a period with the chosen sections (the data of the PDF report in the app).', 'GET', '/admin/report', false, false, self::object([
                'from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'From YYYY-MM-DD.'],
                'to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'To YYYY-MM-DD.'],
                'sections' => ['type' => 'string', 'description' => 'Section keys separated by commas (from list_report_sections); default all.'],
            ], ['from', 'to']), Areas::ADMIN),
            self::tool('create_public_event', 'Create public event', 'Creates a public event (shown on the website and in the app). Members may get a notification.', 'POST', '/events', true, false, self::object($event, ['title', 'start_date'])),
            self::tool('update_public_event', 'Update public event', 'Changes fields of a public event; fields not given stay as they are.', 'PATCH', '/events/{id}', true, false, self::object($id('Id of the event (from list_public_events).') + $event, ['id'])),
            self::tool('create_calendar_entry', 'Create calendar entry', 'Creates an entry in the internal calendar of the app (only when the calendar is kept in the app). Members may get a notification.', 'POST', '/calendar/entries', true, false, self::object($calendar, ['title', 'start_date'])),
            self::tool('update_calendar_entry', 'Update calendar entry', 'Changes fields of an entry of the internal calendar kept in the app; fields not given stay as they are.', 'PATCH', '/calendar/entries/{id}', true, false, self::object($id('Numeric id of the entry kept in the app.') + $calendar, ['id'])),
            self::tool('post_board_message', 'Post board message', 'Publishes a message on the notice board. Never sends e-mail. With push true (default) readers get a push notification.', 'POST', '/board', true, false, self::object([
                'title' => ['type' => 'string', 'description' => 'Title, one line (also the notification).'],
                'text' => ['type' => 'string', 'description' => 'Content as simple HTML (paragraphs, lists, links, emphasis) or plain text.'],
                'expires_at' => ['type' => 'string', 'description' => 'Visible until: ISO 8601 with time zone or YYYY-MM-DDTHH:MM in the time zone of the company; must be in the future. Default 24 hours.'],
                'audience' => ['type' => 'string', 'enum' => ['members', 'public', 'company', 'person'], 'description' => 'members (internal, default), public (everyone, also without login), company or person (with audience_ids).'],
                'audience_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Ids of companies (audience company) or accounts (audience person).'],
                'push' => ['type' => 'boolean', 'description' => 'Send a push notification (default true).'],
            ], ['title', 'text'])),
            self::tool('record_attendance', 'Record attendance', 'Creates or changes an attendance list and sets the status per person. With id an existing list; without id a new one: source calendar with event_key, or source free with title and date. In the future only excused is allowed.', 'PUT', '/attendance', true, false, self::object([
                'id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Existing list.'],
                'source' => ['type' => 'string', 'enum' => ['calendar', 'free']],
                'event_key' => ['type' => 'string', 'description' => 'Key of the calendar entry (source calendar).'],
                'title' => ['type' => 'string', 'maxLength' => 191, 'description' => 'Title (source free).'],
                'date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Date YYYY-MM-DD (source free).'],
                'entries' => ['type' => 'object', 'description' => 'Account id → status present, excused or absent; null removes the status.', 'additionalProperties' => ['type' => ['string', 'null'], 'enum' => ['present', 'excused', 'absent', null]]],
            ])),
            self::tool('create_poll', 'Create poll', 'Creates a poll. Members may get a notification.', 'POST', '/polls', true, false, self::object([
                'title' => ['type' => 'string', 'maxLength' => 150, 'description' => 'The question.'],
                'description' => ['type' => 'string', 'maxLength' => 1000],
                'type' => ['type' => 'string', 'enum' => ['single', 'multiple', 'text'], 'description' => 'Single choice, multiple choice or free text.'],
                'options' => ['type' => 'array', 'minItems' => 2, 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 100], 'description' => 'For single and multiple: 2–20 different options.'],
                'anonymous' => ['type' => 'boolean', 'description' => 'Default false.'],
                'results' => ['type' => 'string', 'enum' => ['after_vote', 'after_end', 'managers'], 'description' => 'Who sees results when (default after_vote).'],
                'ends_at' => ['type' => 'string', 'description' => 'End: YYYY-MM-DDTHH:MM in the time zone of the company or ISO 8601 with time zone; in the future.'],
            ], ['title', 'type'])),
            self::tool('respond_to_event', 'Accept or decline an event', 'Own reply to an entry of the internal calendar: yes (accept) or no (decline), with an optional note.', 'PUT', '/calendar/{key}/response', true, false, self::object([
                'key' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+$', 'description' => 'Key of the calendar entry (from list_calendar).'],
                'status' => ['type' => 'string', 'enum' => ['yes', 'no']],
                'note' => ['type' => 'string', 'maxLength' => 191, 'description' => 'Short note, e.g. a reason.'],
                'guests' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Number of guests, if the event allows them.'],
            ], ['key', 'status'])),
            self::tool('vote_poll', 'Vote in a poll', 'Own vote in an open poll: option_ids for single or multiple choice, text for free text. A new vote replaces the old one.', 'PUT', '/polls/{id}/vote', true, false, self::object($id('Id of the poll (from list_polls).') + [
                'option_ids' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer'], 'description' => 'Ids of the chosen options (from get_poll).'],
                'text' => ['type' => 'string', 'description' => 'Answer for a free text poll.'],
            ], ['id'])),
            // Ändernde Werkzeuge (Schritt 5, Teil 2): Verwaltung im Alltag, Rechte wie in der App.
            self::tool('create_news', 'Create news', 'Publishes a news item in the app (only when news are kept in the app). Members may get a notification.', 'POST', '/news', true, false, self::object([
                'title' => ['type' => 'string', 'maxLength' => 150, 'description' => 'Title (one line).'],
                'body' => ['type' => 'string', 'description' => 'Content as simple HTML (paragraphs, lists, links, emphasis) or plain text.'],
            ], ['title', 'body'])),
            self::tool('update_news', 'Update news', 'Changes title or content of a news item kept in the app; fields not given stay as they are.', 'PATCH', '/news/{id}', true, false, self::object($id('Numeric id of the news item.') + [
                'title' => ['type' => 'string', 'maxLength' => 150],
                'body' => ['type' => 'string', 'description' => 'New content as simple HTML or plain text (replaces the old one).'],
            ], ['id'])),
            self::tool('give_points', 'Give points', 'Books points for one or more members, either from the point catalog (catalog_id) or with points and reason. The members may get a notification.', 'POST', '/points', true, false, self::object([
                'user_ids' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer'], 'description' => 'Account ids (from list_members).'],
                'catalog_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Entry of the point catalog (from list_point_catalog).'],
                'points' => ['type' => 'number', 'description' => 'Points (without catalog_id, or to override it).'],
                'reason' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Reason (default: title of the catalog entry).'],
                'date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Date YYYY-MM-DD, default today.'],
            ], ['user_ids'])),
            self::tool('give_penalty', 'Record penalty', 'Records a penalty (amount in cents) for one or more members. The members may get a notification.', 'POST', '/penalties', true, false, self::object([
                'user_ids' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer'], 'description' => 'Account ids (from list_members).'],
                'amount_cents' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Amount in cents, e.g. 500 for 5.00.'],
                'reason' => ['type' => 'string', 'maxLength' => 255],
                'date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Date YYYY-MM-DD, default today.'],
            ], ['user_ids', 'amount_cents', 'reason'])),
            self::tool('set_penalty_status', 'Mark penalty paid or open', 'Marks a penalty as paid or open again.', 'PATCH', '/penalties/{id}', true, false, self::object($id('Id of the penalty (from list_open_penalties).') + [
                'status' => ['type' => 'string', 'enum' => ['open', 'paid']],
            ], ['id', 'status'])),
            self::tool('fill_list_cell', 'Fill in a list', 'Sets one cell of a list the person fills in (empty value clears it). Row and column keys come from get_my_list.', 'PUT', '/lists/{id}/cells', true, false, self::object($id('Id of the list.') + [
                'row' => ['type' => 'string', 'description' => 'Key of the row.'],
                'column' => ['type' => 'string', 'description' => 'Key of the column.'],
                'value' => ['type' => ['string', 'number', 'boolean'], 'description' => 'Value; empty string clears the cell.'],
                'claim' => ['type' => 'boolean', 'description' => 'Take a free row as the own row.'],
            ], ['id', 'row', 'column', 'value'])),
            self::tool('issue_inventory', 'Issue inventory item', 'Issues a quantity of an inventory item to a person.', 'POST', '/inventory/{id}/issue', true, false, self::object($id('Id of the item (from list_inventory).') + [
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Account id of the recipient.'],
                'quantity' => ['type' => 'integer', 'minimum' => 1],
                'date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Date YYYY-MM-DD, default today.'],
                'note' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
            ], ['id', 'user_id', 'quantity'])),
            self::tool('update_inventory_material', 'Change inventory material', 'Changes name, unit or category of a material; applies to all locations.', 'PATCH', '/inventory/materials/{id}', true, false, self::object($id('Id of the material (from list_inventory_materials).') + [
                'title' => ['type' => 'string'],
                'unit' => ['type' => 'string'],
                'category' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
            ], ['id'])),
            self::tool('reserve_inventory', 'Reserve inventory', 'Reserves a quantity of a material (over all places) for a member over whole days; only if enough is free in that period.', 'POST', '/inventory/reservations', true, false, self::object([
                'material_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Id of the material (from list_inventory_materials).'],
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Account id of the member.'],
                'quantity' => ['type' => 'number', 'exclusiveMinimum' => 0],
                'starts_on' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'First day YYYY-MM-DD, today or later.'],
                'ends_on' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Last day YYYY-MM-DD.'],
                'note' => ['type' => 'string'],
            ], ['material_id', 'user_id', 'quantity', 'starts_on', 'ends_on'])),
            self::tool('update_inventory_reservation', 'Change inventory reservation', 'Changes person, quantity, days or note of a reservation that is not issued yet.', 'PATCH', '/inventory/reservations/{id}', true, false, self::object($id('Id of the reservation (from list_inventory_reservations).') + [
                'user_id' => ['type' => 'integer', 'minimum' => 1],
                'quantity' => ['type' => 'number', 'exclusiveMinimum' => 0],
                'starts_on' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
                'ends_on' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
                'note' => ['type' => 'string'],
            ], ['id'])),
            self::tool('cancel_inventory_reservation', 'Cancel inventory reservation', 'Cancels a reservation that is not issued yet.', 'POST', '/inventory/reservations/{id}/cancel', true, false, self::object($id('Id of the reservation (from list_inventory_reservations).'), ['id'])),
            self::tool('issue_inventory_reservation', 'Issue reserved inventory', 'Issues a reservation from the first to the last day: from one or more places, due back on the last day.', 'POST', '/inventory/reservations/{id}/issue', true, false, self::object($id('Id of the reservation (from list_inventory_reservations).') + [
                'parts' => ['type' => 'array', 'minItems' => 1, 'description' => 'From which item (place) how much.', 'items' => self::object([
                    'item_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Id of the item at a place (from list_inventory).'],
                    'quantity' => ['type' => 'number', 'exclusiveMinimum' => 0],
                ], ['item_id', 'quantity'])],
                'note' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
            ], ['id', 'parts'])),
            self::tool('return_inventory', 'Return inventory item', 'Takes back an issued item (all or a quantity).', 'POST', '/inventory/issues/{id}/return', true, false, self::object($id('Id of the issue (from list_inventory_issues).') + [
                'quantity' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Default: everything.'],
                'location' => ['type' => 'string', 'description' => 'Where it goes back to.'],
                'reason' => ['type' => 'string'],
            ], ['id'])),
            self::tool('add_passive_payment', 'Record passive member fee', 'Records the fee payment of a passive member for one year (one per year).', 'POST', '/passive-members/{id}/payments', true, false, self::object($id('Id of the passive member (from list_passive_members).') + [
                'year' => ['type' => 'integer', 'minimum' => 1900, 'maximum' => 9999],
                'amount_cents' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Amount in cents.'],
                'paid_on' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Payment date YYYY-MM-DD.'],
                'method' => ['type' => 'string', 'description' => 'Payment method as set up in the app (e.g. Bar, SEPA).'],
            ], ['id', 'year', 'amount_cents', 'paid_on', 'method'])),
            self::tool('set_member_guest_hidden', 'Hide or show person for guests', 'Hides one person from guests (people without login or without membership) or shows the person to them again. Hidden: missing in the public member lists, companies and birthdays, no photo, and "not public" instead of the name in the offices, also on the website. Members still see the person. Only change it when the person who runs the administration asks for it; showing a person again needs their consent to be public.', 'PUT', '/members/{id}/guest-hidden', true, false, self::object($id('Account id (from list_members_admin or list_former_members_admin).') + [
                'hidden' => ['type' => 'boolean', 'description' => 'true hides the person from guests, false shows the person.'],
            ], ['id', 'hidden']), Areas::ACCOUNTS),
            self::tool('approve_registration', 'Approve access request', 'Approves an open access request with the default role (never admin). With user_id the request is joined to an existing member without access.', 'POST', '/registrations/{id}/approve', true, false, self::object($id('Id of the request (from list_registrations).') + [
                'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Existing member without access to connect.'],
            ], ['id']), Areas::ACCOUNTS),
            self::tool('reject_registration', 'Reject access request', 'Rejects an open access request.', 'POST', '/registrations/{id}/reject', true, false, self::object($id('Id of the request (from list_registrations).') + [
                'reason' => ['type' => 'string', 'description' => 'Reason, shown to the person if mail is set up.'],
            ], ['id']), Areas::ACCOUNTS),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param string $area Bereich für die Häkchen (Mcp\Areas), nur bei Routen ohne eigenen Bereich (Route::$feature)
     * @return ToolDef
     */
    private static function tool(string $name, string $title, string $description, string $method, string $path, bool $write, bool $list, array $input, string $area = ''): array
    {
        return ['name' => $name, 'title' => $title, 'description' => $description, 'method' => $method, 'path' => $path, 'write' => $write, 'list' => $list, 'input' => $input, 'area' => $area];
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties, 'additionalProperties' => false];
        return $required === [] ? $schema : $schema + ['required' => $required];
    }
}
