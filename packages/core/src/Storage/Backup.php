<?php

declare(strict_types=1);

namespace KompanieApp\Core\Storage;

use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\FileStorage;
use KompanieApp\Core\Storage\Sql\Connection;
use KompanieApp\Core\Storage\Sql\Schema;

/**
 * Datensicherung im gemeinsamen Export-Format (JSON), für beide Datenbanken und beide Adapter.
 *
 *   {format: "kompanie-app-backup", formatVersion: 1, created, variant, version,
 *    schema: {name: version}, tables: {tabelle: [zeilen]}, files: {pfad: base64}, settings: {name: wert}}
 *
 * Konten: in der eigenständigen Version als Tabelle users, im WordPress-Plugin als accounts (WordPress-Benutzer, s. WpBackup).
 *
 * Wiederherstellen ersetzt den Inhalt der Tabellen. Spalten, die die Datenbank nicht kennt
 * (Sicherung einer neueren Version), werden ausgelassen; fehlende bekommen ihren Standardwert.
 * Galeriebilder sind nicht enthalten; sie werden nach dem Wiederherstellen neu aus Drive erzeugt. In der App hochgeladene
 * Bilder sind enthalten, in der App hochgeladene Videos (Issue #350) wegen ihrer Größe nicht.
 * Die Dateien der Dokumente und die Abzeichen der Dienstgrade stehen unter files (Pfad in der geschützten Dateiablage,
 * Inhalt als Base64; nur Dateien, auf die eine Zeile verweist). Die Fotos der Mitglieder liegen in der Datenbank
 * (member_photos) und sind deshalb enthalten.
 * Die Push-Abos (push_subscriptions) und der Schlüssel dazu (Einstellung push_vapid) sind enthalten, damit Benachrichtigungen
 * nach einem Umzug auf einen anderen Server weiter ankommen; die Warteschlange (push_queue) nicht. Ein Abo gehört zur
 * App unter einer Adresse (der Browser stellt die Nachricht dem Service Worker dieser Adresse zu). Stammt die Sicherung
 * von einer anderen Adresse (z. B. die Produktiv-App, eingespielt in eine Test-Installation), übernimmt das
 * Wiederherstellen weder Abos noch Schlüssel und entfernt die bisherigen Abos (pushBelongsHere()): Sonst schickte die
 * Test-Installation ihre Nachrichten an die Geräte der anderen App, und dort erschienen sie unter deren Namen.
 * Nicht enthalten sind wartende Fehlermeldungen (bug_reports, Issue #64): Sie gehören zur Installation, und Meldungen mit
 * Bildschirmfoto und ggf. Namen sollen nicht in Sicherungsdateien landen.
 * Schwarzes Brett (Issue #172): Nachrichten mit Verlauf, Bilder in formatierten Inhalten (rich_images, in der Datenbank),
 * Signaturen und Einstellungen der Konten sind enthalten; Warteschlange und Protokoll der Mails (board_mails) nicht.
 * E-Mails aus der Verwaltung (mailings) mit Inhalt und Auswahl der Empfänger sind enthalten, ihr Protokoll mit den
 * Adressen (mailing_recipients) nicht.
 * Ebenso wenig die Nutzungsauswertung (activity*, Issue #175): Einträge je Person werden nach 90 Tagen gelöscht und sollen
 * nicht in Sicherungen weiterleben.
 * Auch nicht die Zugänge für KI-Assistenten (access_tokens): Sie gehören zu dieser Installation und werden nach einem
 * Wiederherstellen neu freigegeben.
 * Auch nicht das Änderungsprotokoll (change_log): Es enthält Werte, die beim Löschen eines Kontos und nach der Frist
 * wegfallen. Nur auf ausdrücklichen Wunsch beim Herunterladen, für einen Umzug, kommt es mit (MOVE_TABLES,
 * BackupProvider::withChangeLog()); Wiederherstellen ersetzt dann auch das Protokoll, sonst bleibt das vorhandene.
 * Die Kopie vergangener Termine aus Google/iCal für das Kalender-Abo (calendar_archive, Issue #571) ist enthalten: Google
 * und iCal liefern sie nicht mehr, nach einem Umzug fehlten sie sonst im Abo. Eine ältere Sicherung ohne diese Tabelle
 * lässt die vorhandene Kopie stehen (KEEP_IF_MISSING).
 */
final class Backup
{
    public const FORMAT = 'kompanie-app-backup';
    public const FORMAT_VERSION = 1;
    /**
     * Einstellungen, die zur Installation gehören, nicht zu den Daten: Sie werden weder gesichert noch
     * wiederhergestellt (Schema-Stand, Update-Zustand mit der laufenden Nummer der Liste, übersprungene
     * Version, zurückgestelltes Update, Einrichtung abgeschlossen, Zeitpunkt der letzten Sicherung, Version der Aufgabenplanung,
     * Installations-ID und Geheimnis der Statusmeldungen samt ihrem Zustand, Fehlerzähler, Fehlerprotokoll).
     */
    public const LOCAL_SETTINGS = [
        'schema_version', 'update_state', 'update_changelog', 'update_last', 'update_skip', 'update_held', 'update_notified', 'update_installed_notified', 'setup_done', 'backup_last', 'running_version', 'tasks_planned', 'roles_seq',
        'tasks_last_run', 'installation_id', 'installation_secret', 'telemetry_registered', 'telemetry_last', 'telemetry_heartbeat', 'telemetry_checks',
        'telemetry_errors', 'telemetry_details', 'telemetry_pending', 'telemetry_events', 'error_log',
        // Fehlermeldungen (Issue #64): Bestätigung durch den Empfänger. Die Warteschlange (bug_reports) ist keine Kerntabelle der Sicherung.
        'bug_reports_registered',
        // Wartungsvertrag laut Cockpit (StatusReporter::CONTRACT_SETTING): gilt für diese Installation.
        'maintenance_contract',
        // Update-Schlüssel und was das Cockpit dazu sagt (UpdateKey): gilt für diese Installation.
        'update_key', 'update_access',
        // Zuletzt gelaufene Version des gemeinsamen Pakets (PackageLook::VERSION_SETTING).
        'look_version',
        // Zustand der Sicherungen in Google Drive (BackupUploadService::STATE_SETTING): letzter Lauf, Fehler.
        'backup_drive_state',
        // Sicherungen auf dem eigenen Server (ServerBackupService): Schalter und Zustand gehören zu diesem Server. Eine
        // Sicherung, die von dort wiederhergestellt wird, soll sie nicht ausschalten.
        'backup_server', 'backup_server_state',
        // Öffentlicher Schlüssel für verschlüsselte Sicherungen (BackupCrypto::SETTING): gehört zur Installation. Eine ältere
        // Sicherung soll kein früheres Passwort zurückbringen; nach einem Umzug richtet der Admin es neu ein.
        'backup_encryption',
        // Aufbewahrungsfrist für Ehemalige (FormerMemberService::RETENTION_SETTING): löscht endgültig und wird nur mit
        // Vorschau eingestellt. Eine Sicherung soll sie nicht ungesehen (wieder) einschalten.
        'former_retention',
        // Nutzungsauswertung (Issue #175): Geheimnis des Pseudonyms. Die Tabellen activity* sind keine Kerntabellen der Sicherung.
        'activity_secret',
        // Änderungsprotokoll (ChangeLogService): Schalter und Frist gehören wie die Einträge zu diesem Server. Eine Sicherung
        // soll das Protokoll nicht aus- oder die Frist kürzer stellen (beides löscht Einträge).
        'change_log', 'change_log_days',
        // Web Push: Stand der Abgleiche gehört zu dieser Installation (Schlüssel und Abos sind in der Sicherung).
        // Mailversand (Issue #172): gemerktes Limit des Mailservers und Pause zwischen den Portionen.
        'mail_server_size', 'board_mail_next',
        'push_calendar_seen', 'push_news_seen', 'push_reminder_date', 'push_board_offered', 'push_polls_offered', 'push_birthdays_offered',
        'push_responses_date', 'push_responses_offered', 'push_board_reminder_offered', 'push_waitlist_offered', 'push_lists_offered', 'push_backup_offered', 'backup_reminder',
        // Protokoll der Benachrichtigungen (PushService::LOG_SETTING): Stand dieser Installation.
        'push_log',
        // Zugang für KI-Assistenten (AccessTokenService::SETTING): Eine Sicherung soll ihn nicht ungesehen einschalten.
        'ai_access',
    ];
    /** Tabellen des Kerns, in einer Reihenfolge, die beim Einfügen passt. */
    public const CORE_TABLES = ['point_catalog', 'points', 'penalties', 'events', 'albums', 'photos', 'ranks', 'member_ranks', 'rank_history', 'titles', 'member_titles', 'member_roles', 'attendance_lists', 'attendance_entries', 'doc_categories', 'documents', 'board_messages', 'board_message_revisions', 'board_reads', 'rich_images', 'user_signatures', 'user_settings', 'polls', 'poll_options', 'poll_votes', 'poll_answers', 'birthdays', 'join_years', 'inventory_items', 'inventory_log', 'member_photos', 'member_contacts', 'office_groups', 'offices', 'office_terms', 'office_holders', 'office_group_terms', 'former_members', 'lists', 'list_columns', 'list_rows', 'list_values', 'mailings', 'attachments', 'sponsors', 'companies', 'member_companies', 'gallery_submissions', 'app_pages', 'app_news', 'push_subscriptions', 'internal_events', 'event_responses', 'passive_members', 'passive_payments', 'event_kinds', 'candidate_since', 'translations', 'calendar_archive', 'jubilee_honors', 'work_duties', 'work_duty_people', 'inventory_issues', 'event_places', 'inventory_materials', 'inventory_reservations', 'event_documents', 'guest_hidden', 'brand_images', 'brand_presets', 'brand_preset_images'];
    /**
     * Tabellen, die beim Wiederherstellen nur geleert werden, wenn die Sicherung sie enthält: Push-Abos waren früher nicht
     * in Sicherungen; eine ältere Sicherung soll die Geräte nicht abmelden (der Schlüssel bleibt dann ebenfalls).
     */
    public const KEEP_IF_MISSING = ['push_subscriptions', 'calendar_archive', ...self::MOVE_TABLES];
    /** Nur auf Wunsch in der Sicherung (Umzug): Änderungsprotokoll mit seinem Schalter und seiner Frist (sonst LOCAL_SETTINGS). */
    public const MOVE_TABLES = ['change_log'];
    public const MOVE_SETTINGS = ['change_log', 'change_log_days'];
    /** Tabelle und Einstellung, die nur zu einer Sicherung derselben Adresse passen (pushBelongsHere()). */
    public const PUSH_TABLE = 'push_subscriptions';
    public const PUSH_SETTING = 'push_vapid';
    /** Ordner der geschützten Dateiablage mit Dateien, die zur Sicherung gehören: Dokumente, Abzeichen der Dienstgrade, Anhänge. */
    /** einreichungen: hochgeladene Bilder der Galerie (Issue #285), lassen sich nicht aus Drive neu erzeugen */
    public const FILE_DIRS = ['dokumente', 'abzeichen', 'anhaenge', 'einreichungen'];
    /** JSON-Optionen der Sicherung (wie beim Herunterladen, Hochladen nach Drive und vor einem Update). */
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    /** write(): Zeilen je Abfrage; Tabellen mit großen Zeilen (Fotos und Bilder als Base64) zeilenweise. */
    private const CHUNK_ROWS = 200;
    private const HEAVY_TABLES = ['member_photos', 'rich_images', 'sponsors', 'companies', 'gallery_submissions', 'brand_images', 'brand_preset_images'];
    /** write(): Block einer Datei (Vielfaches von 3, damit die Base64-Teile aneinanderpassen). */
    private const FILE_BLOCK = 3 * 1024 * 1024;

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param string[] $tables
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function dump(array $tables): array
    {
        $out = [];
        foreach ($tables as $t) {
            $out[$t] = $this->db->select('SELECT * FROM {' . $t . '} ORDER BY 1');
        }
        return $out;
    }

    /**
     * Welche Einstellungen eine Sicherung auslässt: mit Änderungsprotokoll (MOVE_TABLES) gehören sein Schalter und seine
     * Frist dazu, sonst löschte die Vorgabe der neuen Installation ältere Einträge.
     *
     * @param list<string> $skip
     * @return list<string>
     */
    public static function skipSettings(array $skip, bool $withChangeLog): array
    {
        return $withChangeLog ? array_values(array_diff($skip, self::MOVE_SETTINGS)) : $skip;
    }

    /**
     * Gehören Push-Abos und Schlüssel einer Sicherung, die unter $from angelegt wurde, zur App unter $here? Verglichen
     * werden Host (ohne „www.“) und Pfad. Ohne bekannte Adresse (ältere Sicherung, Kommandozeile ohne --url und ohne
     * base_url, dann „localhost“) bleibt es beim bisherigen Verhalten: übernehmen.
     */
    public static function pushBelongsHere(mixed $from, string $here): bool
    {
        $key = static function (mixed $url): ?string {
            $parts = is_string($url) && $url !== '' ? parse_url($url) : false;
            $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
            if ($host === '' || $host === 'localhost') {
                return null;
            }
            $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
            return $host . '/' . trim((string) ($parts['path'] ?? ''), '/');
        };
        $a = $key($from);
        $b = $key($here);
        return $a === null || $b === null || $a === $b;
    }

    /**
     * Sicherung einer anderen Adresse (pushBelongsHere()): Abos und Warteschlange leeren, nichts aus der Sicherung
     * übernehmen. Die Geräte dieser App melden sich danach neu an (in der App „Benachrichtigungen“ wieder einschalten).
     *
     * @param array<string, mixed> $tables aus der Sicherung
     * @return array<string, mixed> $tables ohne Abos
     */
    public function dropForeignPush(array $tables): array
    {
        unset($tables[self::PUSH_TABLE]);
        $this->db->execute('DELETE FROM {push_queue}');
        $this->db->execute('DELETE FROM {' . self::PUSH_TABLE . '}');
        return $tables;
    }

    /**
     * Ersetzt den Inhalt der Tabellen in einer Transaktion.
     *
     * @param array<string, mixed> $tables aus dump()
     * @param string[] $allowed Tabellen, die wiederhergestellt werden dürfen
     */
    public function restore(array $tables, array $allowed): void
    {
        $this->db->transaction(function () use ($tables, $allowed): void {
            // Auch Tabellen leeren, die eine ältere Sicherung noch nicht kannte (z. B. Dienstgrade): Zurückspielen ersetzt
            // alle Daten durch den Stand der Sicherung. In der eigenständigen Version gehörten die Zeilen sonst womöglich
            // anderen Personen (gleiche IDs, andere Konten).
            foreach (array_reverse($allowed) as $t) {
                if (!in_array($t, self::KEEP_IF_MISSING, true) || isset($tables[$t])) {
                    $this->db->execute('DELETE FROM {' . $t . '}');
                }
            }
            // Die Warteschlange verweist auf die IDs der Abos.
            if (isset($tables['push_subscriptions']) && in_array('push_subscriptions', $allowed, true)) {
                $this->db->execute('DELETE FROM {push_queue}');
            }
            // Mails vom Brett verweisen auf die IDs der Nachrichten (Issue #172).
            if (in_array('board_messages', $allowed, true)) {
                $this->db->execute('DELETE FROM {board_mails}');
            }
            // Benachrichtigungen per Mail gehören zu Konten dieser Installation (gleiche IDs, womöglich andere Personen).
            if (in_array('user_settings', $allowed, true)) {
                $this->db->execute('DELETE FROM {notification_mails}');
            }
            // Ebenso das Protokoll der E-Mails aus der Verwaltung.
            if (in_array('mailings', $allowed, true)) {
                $this->db->execute('DELETE FROM {mailing_recipients}');
            }
            foreach ($allowed as $t) {
                if (!isset($tables[$t]) || !is_array($tables[$t])) {
                    continue;
                }
                $columns = array_flip($this->columns($t));
                foreach ($tables[$t] as $row) {
                    if (!is_array($row)) {
                        throw new \RuntimeException(I18n::t('Die Sicherung ist beschädigt (Tabelle {table}).', ['table' => $t]));
                    }
                    $row = array_intersect_key(self::olderRow($t, $row), $columns);
                    foreach ($row as $v) {
                        if (!is_scalar($v) && $v !== null) {
                            throw new \RuntimeException(I18n::t('Die Sicherung ist beschädigt (Tabelle {table}).', ['table' => $t]));
                        }
                    }
                    if ($row !== []) {
                        $this->db->insert($t, $row);
                    }
                }
            }
        });
    }

    /**
     * Dateien der Dokumente, Abzeichen und Anhänge, auf die eine Zeile der Sicherung verweist.
     *
     * @param array<string, array<int, array<string, mixed>>> $tables aus dump()
     * @return array<string, string> Pfad => Inhalt als Base64
     */
    public static function dumpFiles(FileStorage $files, array $tables): array
    {
        $out = [];
        foreach (self::fileList($files, $tables) as $path => $file) {
            $data = file_get_contents($file);
            if ($data === false) {
                throw new \RuntimeException(I18n::t('Die Datei {file} ließ sich nicht lesen.', ['file' => $path]));
            }
            $out[$path] = base64_encode($data);
        }
        return $out;
    }

    /**
     * Dateien, auf die eine Zeile der Sicherung verweist (nur die nötigen Spalten: documents.file, ranks.badge_file,
     * attachments.owner_type und file).
     *
     * @param array<string, array<int, array<string, mixed>>> $tables
     * @return array<string, string> Pfad in der Sicherung => Pfad der Datei, sortiert
     */
    public static function fileList(FileStorage $files, array $tables): array
    {
        $wanted = [
            'dokumente' => array_map('strval', array_column($tables['documents'] ?? [], 'file')),
            'abzeichen' => array_values(array_filter(array_map('strval', array_column($tables['ranks'] ?? [], 'badge_file')))),
            // Anhänge gespeicherter Nachrichten und Mails, keine Entwürfe
            'anhaenge' => array_map('strval', array_column(array_filter($tables['attachments'] ?? [], static fn (mixed $r): bool => is_array($r) && ($r['owner_type'] ?? '') !== 'draft'), 'file')),
            // Hochgeladene Bilder der Galerie (Issue #285): photos.drive_file_id „upload:einreichungen/<Datei>“
            // und offene Einreichungen (Issue #286): gallery_submissions.file_key „einreichungen/<Datei>“
            'einreichungen' => array_values(array_filter([
                ...array_map(
                    static fn (mixed $r): string => is_array($r) && str_starts_with((string) ($r['drive_file_id'] ?? ''), 'upload:einreichungen/') ? substr((string) $r['drive_file_id'], strlen('upload:einreichungen/')) : '',
                    $tables['photos'] ?? [],
                ),
                ...array_map(
                    static fn (mixed $r): string => is_array($r) && ($r['status'] ?? '') === 'pending' && str_starts_with((string) ($r['file_key'] ?? ''), 'einreichungen/') ? substr((string) $r['file_key'], strlen('einreichungen/')) : '',
                    $tables['gallery_submissions'] ?? [],
                ),
            ])),
        ];
        $out = [];
        foreach (self::FILE_DIRS as $dir) {
            $base = dirname($files->path($dir . '/x', false));
            foreach (glob($base . '/*') ?: [] as $file) {
                $name = basename($file);
                $referenced = $dir !== 'abzeichen'
                    ? in_array($name, $wanted[$dir], true)
                    : array_filter($wanted['abzeichen'], static fn (string $b): bool => str_starts_with($name, $b . '-') || str_starts_with($name, $b . '.')) !== [];
                // Videos der Galerie (Issue #350, bis 1 GB) nicht: Eine Sicherung wird beim Wiederherstellen als Ganzes gelesen.
                if ($dir === 'einreichungen' && preg_match('/\.(mp4|webm)$/', $name) === 1) {
                    continue;
                }
                if (!$referenced || !is_file($file) || !self::validFileName($name)) {
                    continue;
                }
                $out[$dir . '/' . $name] = $file;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Schreibt die Sicherung Stück für Stück als JSON in $out, im selben Format wie export() der Adapter: erst $head,
     * dann tables (je Tabelle in Portionen gelesen), files (je Datei in Blöcken Base64-kodiert), dann $tail. So braucht
     * eine Sicherung nur so viel Arbeitsspeicher wie die größte Portion bzw. ein Block, nicht die ganze Sicherung
     * (Fotos und Dokumente machen sie schnell größer als memory_limit).
     *
     * @param resource $out
     * @param list<string> $tables
     * @param array<string, mixed> $head Felder vor tables (format, formatVersion, created, …)
     * @param array<string, mixed> $tail Felder nach files (accounts, settings)
     * @throws \RuntimeException wenn sich nicht schreiben oder lesen lässt, \JsonException bei nicht kodierbaren Werten
     */
    public function write($out, array $tables, ?FileStorage $files, array $head, array $tail): void
    {
        $put = static function (string $chunk) use ($out): void {
            $len = strlen($chunk);
            for ($done = 0; $done < $len;) {
                $n = fwrite($out, $done === 0 ? $chunk : substr($chunk, $done));
                if ($n === false || $n === 0) {
                    throw new \RuntimeException(I18n::t('Die Sicherung ließ sich nicht schreiben (Speicherplatz?).'));
                }
                $done += $n;
            }
        };
        $json = static fn (mixed $v): string => json_encode($v, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
        $put('{');
        foreach ($head as $key => $value) {
            $put($json((string) $key) . ':' . $json($value) . ',');
        }
        $put('"tables":{');
        $refs = [];
        foreach (array_values($tables) as $i => $table) {
            $put(($i > 0 ? ',' : '') . $json($table) . ':[');
            $first = true;
            // Portionen brauchen eine eindeutige Reihenfolge: große Tabellen haben eine eindeutige id vorn, die übrigen
            // werden nach allen Spalten sortiert (darin steckt jeder Schlüssel, auch zusammengesetzte wie bei member_roles).
            $heavy = in_array($table, self::HEAVY_TABLES, true);
            $size = $heavy ? 1 : self::CHUNK_ROWS;
            $order = $heavy ? '1' : implode(', ', array_map('strval', array_keys(array_fill(1, max(1, count($this->columns($table))), 1))));
            for ($offset = 0; ; $offset += $size) {
                $rows = $this->db->select(sprintf('SELECT * FROM {%s} ORDER BY %s LIMIT %d OFFSET %d', $table, $order, $size, $offset));
                foreach ($rows as $row) {
                    $put(($first ? '' : ',') . $json($row));
                    $first = false;
                    if ($table === 'documents' || $table === 'ranks' || $table === 'attachments') {
                        $refs[$table][] = array_intersect_key($row, ['file' => 1, 'badge_file' => 1, 'owner_type' => 1]);
                    } elseif ($table === 'photos' && str_starts_with((string) ($row['drive_file_id'] ?? ''), 'upload:')) {
                        $refs[$table][] = ['drive_file_id' => $row['drive_file_id']];
                    } elseif ($table === 'gallery_submissions' && ($row['status'] ?? '') === 'pending') {
                        $refs[$table][] = ['status' => 'pending', 'file_key' => $row['file_key']];
                    }
                }
                if (count($rows) < $size) {
                    break;
                }
            }
            $put(']');
        }
        $put('},"files":{');
        if ($files !== null) {
            $first = true;
            foreach (self::fileList($files, $refs) as $path => $file) {
                $in = @fopen($file, 'rb');
                if ($in === false) {
                    throw new \RuntimeException(I18n::t('Die Datei {file} ließ sich nicht lesen.', ['file' => $path]));
                }
                try {
                    $put(($first ? '' : ',') . $json($path) . ':"');
                    $first = false;
                    // Blöcke mit einem Vielfachen von 3 Bytes: Base64 der Blöcke hintereinander = Base64 der Datei.
                    while (!feof($in)) {
                        $block = fread($in, self::FILE_BLOCK);
                        if ($block === false) {
                            throw new \RuntimeException(I18n::t('Die Datei {file} ließ sich nicht lesen.', ['file' => $path]));
                        }
                        while ($block !== '' && strlen($block) % 3 !== 0 && !feof($in)) {
                            $more = fread($in, 3 - strlen($block) % 3);
                            if ($more === false || $more === '') {
                                break;
                            }
                            $block .= $more;
                        }
                        $put(base64_encode($block));
                    }
                    $put('"');
                } finally {
                    fclose($in);
                }
            }
        }
        $put('}');
        foreach ($tail as $key => $value) {
            $put(',' . $json((string) $key) . ':' . $json($value));
        }
        $put('}');
    }

    /**
     * Prüft die Dateien einer Sicherung (vor dem Wiederherstellen der Tabellen, damit eine beschädigte Sicherung nichts ändert).
     *
     * @return array<string, string> Pfad => Inhalt
     */
    public static function parseFiles(mixed $files): array
    {
        if ($files === null) {
            return [];
        }
        $broken = new \RuntimeException(I18n::t('Die Sicherung ist beschädigt (Dateien).'));
        if (!is_array($files)) {
            throw $broken;
        }
        $out = [];
        foreach ($files as $path => $data) {
            $parts = explode('/', (string) $path);
            if (count($parts) !== 2 || !in_array($parts[0], self::FILE_DIRS, true) || !self::validFileName($parts[1]) || !is_string($data)) {
                throw $broken;
            }
            $bytes = base64_decode($data, true);
            if ($bytes === false) {
                throw $broken;
            }
            $out[$parts[0] . '/' . $parts[1]] = $bytes;
        }
        return $out;
    }

    /**
     * Schreibt die Dateien aus parseFiles() in die geschützte Dateiablage (vorhandene gleichen Namens werden ersetzt).
     *
     * @param array<string, string> $files
     */
    public static function restoreFiles(FileStorage $storage, array $files): void
    {
        foreach ($files as $path => $bytes) {
            $target = $storage->path($path, false);
            $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $target)) {
                @unlink($tmp);
                throw new \RuntimeException(I18n::t('Die Daten sind wiederhergestellt, aber die Datei {file} ließ sich nicht speichern (Speicherplatz, Schreibrechte?). Bitte die Sicherung erneut einspielen.', ['file' => $path]));
            }
        }
    }

    /** Dateiname ohne Pfad, wie ihn die App vergibt (keine versteckten Dateien, kein index.php des Ordnerschutzes). */
    private static function validFileName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}$/', $name) === 1 && !str_starts_with($name, 'index.') && !str_ends_with($name, '.tmp');
    }

    /**
     * Zeile einer älteren Sicherung, der eine später hinzugekommene Spalte fehlt, deren Wert sich aus der Zeile ergibt
     * (sonst gilt die Vorgabe der Spalte): Amtszeiten ohne honor (vor Issue #180) waren als einzelnes Jahr eine Ehrung.
     *
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private static function olderRow(string $table, array $row): array
    {
        if ($table === 'office_terms' && !array_key_exists('honor', $row)) {
            $row['honor'] = ($row['kind'] ?? '') === 'point' ? 1 : 0;
        }
        return $row;
    }

    /** @return string[] Spaltennamen einer Tabelle */
    public function columns(string $table): array
    {
        return Schema::columns($this->db, $table);
    }

    /**
     * Prüft Aufbau und Herkunft einer Sicherung.
     *
     * @return array<string, mixed>
     */
    public static function parse(string $json): array
    {
        $data = json_decode($json, true, 64);
        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT) {
            throw new \RuntimeException(I18n::t('Das ist keine Datensicherung der Kompanie-App.'));
        }
        if ((int) ($data['formatVersion'] ?? 0) > self::FORMAT_VERSION) {
            throw new \RuntimeException(I18n::t('Die Sicherung stammt aus einer neueren Version. Bitte erst die App aktualisieren.'));
        }
        if (!is_array($data['tables'] ?? null)) {
            throw new \RuntimeException(I18n::t('Die Sicherung enthält keine Daten.'));
        }
        return $data;
    }
}
