<?php

declare(strict_types=1);

namespace KompanieApp\WordPress;

use KompanieApp\Core\App;
use KompanieApp\Core\Config\KompanieConfig;
use KompanieApp\Core\Domain\PollService;
use KompanieApp\Core\Infra\LocalFileStorage;
use KompanieApp\Core\Storage\UserData;

/** Setzt den Kern mit den WordPress-Umsetzungen zusammen und meldet die Hooks an. */
final class Plugin
{
    private static ?App $app = null;

    /** Die App wird erst beim ersten Zugriff erzeugt, also wenn WordPress geladen ist. */
    /** Daten einer Person in den Tabellen einer Seite des Netzwerks löschen (Multisite, Issue #24). */
    private static function purgeOnBlog(int $userId, int $blogId): void
    {
        try {
            global $wpdb;
            // Geheimnis der Umfragen dieser Seite: Damit lassen sich auch anonyme Antworten der Person löschen.
            $secret = get_blog_option($blogId, WpSettings::PREFIX . PollService::SECRET_SETTING);
            UserData::purge(new WpdbConnection($wpdb, $wpdb->get_blog_prefix($blogId) . 'kompanie_'), $userId, is_string($secret) && $secret !== '' ? $secret : null);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Daten des Kontos nicht entfernt: ' . $e->getMessage());
        }
    }

    public static function app(): App
    {
        if (self::$app === null) {
            global $wpdb;
            $env = new WpEnvironment();
            // Rechte je Rolle aus der App (Einstellungen → Rollen), mit den Zusatzrollen und Ausnahmen der Person; erst beim
            // ersten Benutzer abgefragt.
            $users = new WpUsers(
                static fn (string $role, int $id): array => self::app()->roles()->capabilitiesFor($id, $role),
                static fn (string $role): bool => self::app()->roles()->exists($role),
                static fn (string $role): bool => self::app()->roles()->promotable($role),
            );
            $settings = new WpSettings();
            $uploads = wp_upload_dir(null, false);
            $db = new WpdbConnection($wpdb, $wpdb->prefix . 'kompanie_');
            $config = self::config();
            $files = new LocalFileStorage(
                $uploads['basedir'] . '/kompanie-galerie',
                $uploads['baseurl'] . '/kompanie-galerie',
                $uploads['basedir'] . '/kompanie-galerie-intern',
                get_temp_dir(),
            );
            self::$app = new App(
                db: $db,
                settings: $settings,
                cache: new WpCache(),
                http: new WpHttpClient(),
                files: $files,
                images: new WpImageResizer(),
                scheduler: new WpScheduler(),
                news: new WpNewsSource(static fn (): ?string => self::app()->contentTranslations()->current()),
                clock: new \KompanieApp\Core\Infra\SystemClock(wp_timezone()),
                env: $env,
                authContext: $users,
                authenticator: new WpAuthenticator($env),
                users: $users,
                config: $config,
                updateTarget: new WpUpdateTarget(),
                backup: new WpBackup($db, KOMPANIE_APP_VERSION, $config->name(), $files),
                packageConfig: self::packageConfig(),
                platformVersions: new WpPlatformVersions(),
            );
            self::$app->watchFatals();
        }
        return self::$app;
    }

    /** kompanie.json im Plugin; während der Entwicklung das Beispiel aus dem Repo. */
    public static function config(): KompanieConfig
    {
        $file = KOMPANIE_APP_DIR . 'kompanie.json';
        if (!is_file($file)) {
            $file = dirname(KOMPANIE_APP_DIR, 2) . '/config/kompanie.example.json';
        }
        return KompanieConfig::fromFile($file);
    }

    /**
     * update.json des Pakets: Adresse der Update-Liste, vertrauenswürdige Schlüssel, Statusmeldungen.
     * Fehlt sie (Entwicklung), gibt es keine Updates.
     *
     * @return array<string, mixed>
     */
    public static function packageConfig(): array
    {
        $data = json_decode((string) @file_get_contents(KOMPANIE_APP_DIR . 'update.json'), true);
        return is_array($data) ? $data : [];
    }

    private static function passwordChanged(int $userId): void
    {
        try {
            self::app()->passwordChanged($userId);
        } catch (\Throwable $e) {
            // Der Wechsel des Passworts darf daran nicht scheitern.
            error_log('Kompanie-App: Zugänge nach neuem Passwort nicht beendet: ' . $e->getMessage());
        }
    }

    public static function boot(): void
    {
        // Erst auf init: Dann hat auch das Theme seine Filter (z. B. upload_dir) gesetzt.
        add_action('init', [self::class, 'upgrade'], 1);
        add_action('rest_api_init', static fn () => RestBridge::register(self::app()));
        // Anfragen-Protokoll für Admins (Einstellungen → Zustand): nur, wenn eingeschaltet
        WpRequestLog::register(static fn (): ?App => WpUpdateTarget::$installed ? null : self::app());
        // Metadaten für die Anmeldung per OAuth an der Wurzel der Domain (/.well-known/…, Plan „MCP-Server“)
        add_action('parse_request', static fn () => RestBridge::wellKnown(self::app()), 0);
        // Nach einem Update im selben Aufruf keine weiteren Aufgaben: Im Speicher ist noch der alte Code.
        add_filter('cron_schedules', [WpScheduler::class, 'schedules']);
        // News im Editor von WordPress schreiben: Wer in der App „News schreiben“ hat, bekommt die Rechte für Beiträge.
        add_filter('user_has_cap', static function ($allcaps, $caps, $args, $user) {
            // Vor init ist die App noch nicht bereit (Plugin::upgrade); danach erst, wenn ein Recht für Beiträge gefragt ist.
            if (!is_array($allcaps) || !is_array($caps) || !$user instanceof \WP_User || WpUpdateTarget::$installed || !did_action('init')) {
                return $allcaps;
            }
            return WpNewsSource::grant(
                $allcaps,
                array_values(array_filter($caps, 'is_string')),
                (int) $user->ID,
                static fn (int $id): ?\KompanieApp\Core\Auth\User => self::app()->users->find($id),
                static fn (\KompanieApp\Core\Auth\User $u): bool => self::app()->newsService()->canEditSite($u),
            );
        }, 10, 4);
        // Hintergrundaufgaben laufen als System, nicht als die Person, deren Seitenaufruf WP-Cron gerade auslöst
        // (ALTERNATE_WP_CRON, wp cron event run --user=…): Sonst gälten ihre Rechte, z. B. beim Löschen nach Ablauf der
        // Aufbewahrungsfrist (WpUsers::guardAccount).
        add_action(WpScheduler::HOOK, static function (string $task): void {
            if (WpUpdateTarget::$installed) {
                return;
            }
            $user = get_current_user_id();
            wp_set_current_user(0);
            try {
                $run = static fn () => self::app()->runTask($task);
                // Benachrichtigungen und Mails laufen auch nach der Antwort einer Anfrage (WpScheduler::runAfterResponse):
                // nie zweimal gleichzeitig. Läuft die Aufgabe gerade, kommt sie mit dem nächsten Cron-Lauf.
                if (!in_array($task, WpScheduler::AFTER_RESPONSE, true)) {
                    $run();
                } elseif (!WpScheduler::exclusive($task, $run)) {
                    (new WpScheduler())->runSoon($task);
                }
            } finally {
                wp_set_current_user($user);
            }
        });
        // Multisite: aus einer Seite entfernt bzw. im Netzwerk gelöscht – die Daten jeder betroffenen Seite löschen
        // (die Tabellen der App gibt es je Seite).
        add_action('remove_user_from_blog', static fn (int $id, int $blogId) => self::purgeOnBlog($id, $blogId), 10, 2);
        add_action('wpmu_delete_user', static function (int $id): void {
            foreach (array_keys(get_blogs_of_user($id)) as $blogId) {
                self::purgeOnBlog($id, (int) $blogId);
            }
        });
        // Alle eigenen Daten eines gelöschten Kontos entfernen (Issue #24).
        add_action('deleted_user', static function (int $id): void {
            try {
                self::app()->userDeleted($id);
            } catch (\Throwable $e) {
                // Das Löschen des Benutzers darf daran nicht scheitern.
                error_log('Kompanie-App: Daten des gelöschten Kontos nicht entfernt: ' . $e->getMessage());
            }
        });
        // Neues Passwort außerhalb der App (Link „Passwort vergessen“ von WordPress, Benutzerprofil, WP-CLI): Zugänge für
        // KI-Assistenten und Kalender-Abo enden wie beim Wechsel in der App. Nicht über den Haken wp_set_password: Den löst
        // WordPress auch aus, wenn es beim Anmelden nur den Hash erneuert.
        add_action('after_password_reset', static function ($user): void {
            if ($user instanceof \WP_User) {
                self::passwordChanged((int) $user->ID);
            }
        });
        add_action('profile_update', static function (int $id, $old = null): void {
            $user = get_userdata($id);
            if ($user && $old instanceof \WP_User && $user->user_pass !== $old->user_pass) {
                self::passwordChanged($id);
            }
        }, 10, 2);
        // Aufgaben werden nicht bei jedem Seitenaufruf eingeplant, sondern nach einem Update (App::upgrade),
        // beim Aktivieren, beim Speichern von Einstellungen und beim Öffnen der Einstellungsseite.
        Session::init();
        AppPage::init();
        if (is_admin()) {
            SettingsPage::init();
            ProfileField::init();
            UserAdminLog::init();
        }
        add_action('init', static fn () => Shortcodes::init(self::app()));
    }

    /**
     * Läuft bei jedem Seitenaufruf, tut aber nur nach einem Update etwas. Ein Update
     * per ZIP-Upload löst keinen Aktivierungs-Hook aus, deshalb auch Rollen hier.
     */
    public static function upgrade(): void
    {
        $app = self::app();
        $updated = get_option(WpSettings::PREFIX . 'roles_version') !== KOMPANIE_APP_VERSION;
        if ($updated) {
            // Vor dem ersten Lesen: WpSettings::get() kennt nur Einstellungen mit Autoload (sonst z. B. kein Schema-Stand).
            self::autoloadOptions();
        }
        $app->upgrade();
        if ($updated) {
            // Frühere WP-Rollen Verwalter/Leitung nur, wo die App diese Rollen noch hat (ältere Installationen).
            Roles::install(
                ['member' => $app->roles()->label('member'), 'organizer' => $app->roles()->label('organizer'), 'manager' => $app->roles()->label('manager')],
                $app->roles()->exists('organizer'),
                $app->roles()->exists('manager'),
            );
            Roles::migrateUsers(static fn (string $role): bool => $app->roles()->exists($role));
            if (get_option(WpSettings::PREFIX . 'names_split') !== '1') {
                WpUsers::splitLegacyNames();
                update_option(WpSettings::PREFIX . 'names_split', '1', false);
            }
            // Datei für „App schneller laden“ auf den Stand dieser Version bringen (auch nach einem Update über die App).
            FastLoad::install();
            update_option(WpSettings::PREFIX . 'roles_version', KOMPANIE_APP_VERSION, true);
        }
    }

    /**
     * Ältere Versionen haben die Einstellungen ohne Autoload gespeichert. update_option()
     * ändert das nur zusammen mit dem Wert; deshalb einmal je Version direkt umstellen.
     * Große, selten gebrauchte Werte (Galerie-Status, Zugangsschlüssel) werden dabei ausgeschaltet.
     */
    private static function autoloadOptions(): void
    {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(WpSettings::PREFIX) . '%',
        ));
        $off = array_map(static fn (string $k): string => WpSettings::PREFIX . $k, WpSettings::NO_AUTOLOAD);
        $values = [];
        foreach ($names as $name) {
            $values[$name] = !in_array($name, $off, true);
        }
        if ($values === []) {
            return;
        }
        if (function_exists('wp_set_option_autoload_values')) {
            wp_set_option_autoload_values($values);
            return;
        }
        foreach ($values as $name => $autoload) {
            $wpdb->update($wpdb->options, ['autoload' => $autoload ? 'yes' : 'no'], ['option_name' => $name]);
        }
        wp_cache_delete('alloptions', 'options');
    }

    public static function activate(): void
    {
        self::upgrade();
        // Beim Deaktivieren wurden die Aufgaben ausgeplant.
        self::app()->scheduleTasks();
        AppPage::addRewriteRules();
        flush_rewrite_rules();
        FastLoad::install();
    }

    public static function deactivate(): void
    {
        foreach (array_keys(App::TASKS) as $task) {
            (new WpScheduler())->unschedule($task);
        }
        AppPage::removeRewriteRules();
        flush_rewrite_rules();
        FastLoad::remove();
    }
}
