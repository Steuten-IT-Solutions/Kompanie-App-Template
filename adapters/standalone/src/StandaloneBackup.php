<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\App;
use KompanieApp\Core\Domain\BrandingService;
use KompanieApp\Core\Domain\NewsService;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\BackupProvider;
use KompanieApp\Core\Storage\Backup;
use KompanieApp\Core\Storage\GalleryRepository;
use KompanieApp\Core\Storage\Sql\Migrator;

/**
 * Datensicherung der eigenständigen Version: Daten des Kerns mit den Dateien der Dokumente und Abzeichen
 * (Backup::dumpFiles), Benutzer (mit Passwort-Hashes) und Einstellungen. Sitzungen, Zwischenspeicher und
 * Anmeldeversuche gehören nicht dazu; nach dem Wiederherstellen melden sich alle neu an.
 *
 * Eine Sicherung des WordPress-Plugins lässt sich ebenfalls einspielen (Umzug von WordPress, fromWordPress()): Die Konten
 * der Webseite werden zu Konten der App, mit derselben ID, demselben Passwort und derselben Rolle.
 */
final class StandaloneBackup implements BackupProvider
{
    public const TABLES = [...Backup::CORE_TABLES, 'users'];
    /** Gehören zur Installation, nicht zu den Daten. */
    private const SKIP_SETTINGS = [...Backup::LOCAL_SETTINGS, Migrations::SETTING, PseudoScheduler::NEXT_SETTING, Kernel::CRON_RUNS_SETTING, Kernel::CRON_SPAWN_SETTING, WordPressLink::SETTING, WordPressLink::PENDING_SETTING];

    /** Einstellungen des WordPress-Plugins ohne Bedeutung für die eigenständige Version. */
    private const WORDPRESS_SETTINGS = ['roles_version', 'names_split'];

    /** Mit Änderungsprotokoll (withChangeLog()) */
    private bool $changeLog = false;

    public function __construct(private readonly Kernel $kernel)
    {
    }

    public function withChangeLog(): static
    {
        $copy = clone $this;
        $copy->changeLog = true;
        return $copy;
    }

    /** @return list<string> */
    private function tables(): array
    {
        return $this->changeLog ? [...self::TABLES, ...Backup::MOVE_TABLES] : self::TABLES;
    }

    /** @return array<string, mixed> */
    public function export(): array
    {
        $app = $this->kernel->app();
        $tables = (new Backup($this->kernel->db()))->dump($this->tables());
        return [...$this->head(), 'tables' => $tables, 'files' => Backup::dumpFiles($app->files, $tables), ...$this->tail()];
    }

    public function exportTo($out): void
    {
        (new Backup($this->kernel->db()))->write($out, $this->tables(), $this->kernel->app()->files, $this->head(), $this->tail());
    }

    /** @return array<string, mixed> Felder vor tables */
    private function head(): array
    {
        $app = $this->kernel->app();
        return [
            'format' => Backup::FORMAT,
            'formatVersion' => Backup::FORMAT_VERSION,
            'created' => gmdate('c'),
            'variant' => 'standalone',
            'version' => $this->kernel->version(),
            'kompanie' => $app->config->name(),
            // Adresse der App: Push-Abos gehören zu ihr (Backup::pushBelongsHere()).
            'appUrl' => $app->env->appUrl(),
            'schema' => [
                'core' => (int) $app->settings->get(Migrator::SETTING, 0),
                'standalone' => (int) $app->settings->get(Migrations::SETTING, 0),
            ],
        ];
    }

    /** @return array<string, mixed> Felder nach files */
    private function tail(): array
    {
        $settings = [];
        $skip = Backup::skipSettings(self::SKIP_SETTINGS, $this->changeLog);
        foreach ($this->kernel->db()->select('SELECT name, value FROM {settings} ORDER BY name') as $r) {
            if (!in_array($r['name'], $skip, true)) {
                $settings[(string) $r['name']] = json_decode((string) $r['value'], true);
            }
        }
        $look = (new PackageLook($this->kernel))->export();
        return ['settings' => $settings] + ($look === null ? [] : ['look' => $look]);
    }

    public function canImport(): bool
    {
        return true;
    }

    /** Ersetzt alle Daten durch die Sicherung. */
    public function import(string $json): void
    {
        $data = Backup::parse($json);
        $variant = $data['variant'] ?? '';
        if ($variant === 'wordpress') {
            $data = self::fromWordPress($data);
        } elseif ($variant !== 'standalone') {
            throw new \RuntimeException(I18n::t('Das ist keine Datensicherung der Kompanie-App.'));
        }
        if (empty($data['tables']['users']) || !in_array('admin', array_column($data['tables']['users'], 'level'), true)) {
            throw new \RuntimeException(I18n::t('Die Sicherung enthält keinen Admin; danach könnte sich niemand mehr anmelden.'));
        }
        $files = Backup::parseFiles($data['files'] ?? null);
        $db = $this->kernel->db();
        $pushHere = Backup::pushBelongsHere($data['appUrl'] ?? null, $this->kernel->app()->env->appUrl());
        $db->transaction(function () use ($db, $data, $pushHere): void {
            $backup = new Backup($db);
            $tables = (array) $data['tables'];
            if (!$pushHere) {
                $tables = $backup->dropForeignPush($tables);
            }
            $allowed = [...self::TABLES, ...Backup::MOVE_TABLES];
            if (!isset($data['settings'][BrandingService::SETTING])) {
                // Sicherung ohne eigenes Aussehen: Das eingestellte bleibt wie jede Einstellung, die in der Sicherung fehlt,
                // also auch sein Logo. Sonst verwiese es auf Bilder, die es nicht mehr gibt.
                $allowed = array_values(array_diff($allowed, ['brand_images']));
            }
            $backup->restore($tables, $allowed);
            $skip = Backup::skipSettings(self::SKIP_SETTINGS, isset($tables['change_log']));
            if (isset($tables['change_log'])) {
                // Fehlen Schalter und Frist in der Sicherung, galt dort die Vorgabe: Die Werte von hier gehen nicht weiter.
                $db->execute('DELETE FROM {settings} WHERE name IN (?, ?)', Backup::MOVE_SETTINGS);
            }
            foreach ((array) ($data['settings'] ?? []) as $name => $value) {
                if (is_string($name) && !in_array($name, $skip, true) && ($pushHere || $name !== Backup::PUSH_SETTING)) {
                    $db->execute('DELETE FROM {settings} WHERE name = ?', [$name]);
                    $db->insert('settings', ['name' => $name, 'value' => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
            }
            // Bilddateien sind nicht in der Sicherung: alle neu aufbereiten.
            $db->execute('UPDATE {photos} SET status = ?', [GalleryRepository::PENDING]);
            $db->execute('DELETE FROM {sessions}');
            $db->execute('DELETE FROM {cache}');
            // Andere Bereiche oder eine andere Galerie: beim nächsten Aufruf neu einplanen (App::upgrade).
            $db->execute('DELETE FROM {settings} WHERE name = ?', [App::PLAN_SETTING]);
            (new PackageLook($this->kernel))->import($data['look'] ?? null);
        });
        Backup::restoreFiles($this->kernel->app()->files, $files);
    }

    /**
     * Sicherung des WordPress-Plugins in die Form der eigenständigen Version bringen.
     *
     * @param array<string, mixed> $data geprüfte Sicherung (Backup::parse)
     * @return array<string, mixed>
     */
    private static function fromWordPress(array $data): array
    {
        $data['tables']['users'] = WordPressAccounts::toUsers($data);
        $site = is_string($data['site'] ?? null) ? $data['site'] : '';
        $settings = array_diff_key((array) ($data['settings'] ?? []), array_flip(self::WORDPRESS_SETTINGS));
        if ($site !== '') {
            // Ältere Sicherungen nennen die Adresse der App nicht; im Plugin liegt sie unter <Webseite>/app/. Ohne sie
            // übernähme eine Test-App die Push-Abos der echten App (Backup::pushBelongsHere()).
            $data['appUrl'] ??= 'https://' . $site . '/app/';
            // Beiträge kamen im Plugin direkt aus WordPress; jetzt holt die App sie von der Webseite (außer sie stehen in der App).
            if (($settings[NewsService::SOURCE_SETTING] ?? '') !== NewsService::SOURCE_APP) {
                $settings[NewsService::SOURCE_SETTING] = 'wordpress';
                $settings['news_url'] = is_string($data['siteUrl'] ?? null) && $data['siteUrl'] !== '' ? $data['siteUrl'] : 'https://' . $site . '/';
            }
        }
        return ['settings' => $settings] + $data;
    }
}
