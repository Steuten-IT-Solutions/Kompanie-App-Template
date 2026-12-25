<?php
/**
 * Setzt die App-Daten der Test-Instanz für einen neuen E2E-Lauf zurück:
 *   php .wp-test/wp-cli.phar --allow-root --path=.wp-test/wp eval-file tests/wordpress/reset-e2e.php
 * Löscht Punkte, Strafen, Katalog, Dienstgrade, öffentliche Termine und in Tests angelegte Konten;
 * setzt Rollen und Passwörter der Testbenutzer zurück. Galerie und Kalender bleiben.
 */

if (!defined('ABSPATH')) {
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/user.php';

$db = KompanieApp\WordPress\Plugin::app()->db;
foreach (['points', 'penalties', 'point_catalog', 'events', 'rank_history', 'member_ranks', 'ranks', 'member_titles', 'titles', 'member_roles', 'attendance_entries', 'attendance_lists', 'documents', 'doc_categories', 'board_messages', 'poll_answers', 'poll_votes', 'poll_options', 'polls', 'birthdays', 'join_years', 'guest_hidden', 'member_photos', 'inventory_log', 'inventory_items', 'inventory_materials', 'inventory_reservations', 'office_holders', 'office_terms', 'office_group_terms', 'offices', 'office_groups', 'former_members', 'list_rows', 'list_columns', 'lists', 'member_contacts', 'mailing_recipients', 'mailings', 'attachments', 'sponsors', 'member_companies', 'companies', 'gallery_submissions', 'app_pages', 'app_news', 'internal_events', 'change_log'] as $table) {
    $db->execute('DELETE FROM {' . $table . '}');
}
foreach (get_users(['search' => 'neue.testperson*', 'search_columns' => ['user_login']]) as $u) {
    wp_delete_user($u->ID);
}
// Rolle „Spieß“ der Testperson verwalter (legt scripts/setup-test-wp.sh an; hier für den Fall, dass ein Test sie gelöscht hat).
$roles = KompanieApp\WordPress\Plugin::app()->roles();
$spiess = array_search('Spieß', array_column($roles->all(), 'label', 'key'), true);
if ($spiess === false) {
    $spiess = $roles->create(['label' => 'Spieß', 'capabilities' => [...KompanieApp\Core\Auth\Roles::expandLegacy(['member', 'view_points', 'manage_points', 'view_penalties', 'manage_penalties', 'manage_events']), ...KompanieApp\Core\Auth\Roles::ADDED_VIEW]])['key'];
}
foreach (['verwalter' => (string) $spiess, 'mitglied1' => 'member', 'mitglied2' => 'member'] as $login => $level) {
    $u = get_user_by('login', $login);
    if ($u) {
        wp_set_password('test1234', $u->ID);
        KompanieApp\WordPress\Plugin::app()->users->setRole($u->ID, $level);
    }
}
// Zähler (z. B. Passwortänderungen je 15 Minuten) und den Einrichtungsassistenten zurücksetzen.
global $wpdb;
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like(KompanieApp\WordPress\WpSettings::PREFIX . KompanieApp\WordPress\WpCache::COUNTER) . '%'));
delete_option(KompanieApp\WordPress\WpSettings::PREFIX . 'setup_done');
// Alle Bereiche wieder an (der Test der Einrichtung schaltet einen aus und wieder ein).
KompanieApp\WordPress\Plugin::app()->features()->update(array_fill_keys(KompanieApp\Core\Domain\Features::keys(), true));
delete_option(KompanieApp\WordPress\WpSettings::PREFIX . 'backup_last'); // Ampel „Datensicherung“ wieder gelb
echo "Testdaten zurückgesetzt.\n";
