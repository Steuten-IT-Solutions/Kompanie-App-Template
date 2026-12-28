<?php
/**
 * Plugin Name:       Kompanie-Verbindung
 * Description:       Verbindet diese Webseite mit der eigenständigen Kompanie-App: Anmeldung und Konten bleiben in WordPress.
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Author:            Kompanie-App
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kompanie-verbindung
 * Update URI:        https://kompanie-verbindung.invalid/
 *
 * Eigenständiges Programm (ADR 0010): enthält keinen Code der App und lädt keinen. Beide reden nur über HTTP miteinander.
 */

defined('ABSPATH') || exit;

if (version_compare(PHP_VERSION, '8.1', '<')) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-error"><p>Die Kompanie-Verbindung braucht PHP 8.1 oder neuer. Bitte die PHP-Version im Kundenmenü des Hosters umstellen.</p></div>';
    });
    return;
}

foreach (['Link', 'Updates', 'Accounts', 'Queue', 'RequestLog', 'SiteInfo', 'Login', 'Messages', 'Content', 'News', 'Shortcodes', 'Api', 'AppSettings', 'Settings', 'ProfileField'] as $kompanie_verbindung_class) {
    require_once __DIR__ . '/includes/' . $kompanie_verbindung_class . '.php';
}
unset($kompanie_verbindung_class);

KompanieVerbindung\Queue::init();
KompanieVerbindung\Updates::init();
KompanieVerbindung\RequestLog::init();
KompanieVerbindung\SiteInfo::init();
KompanieVerbindung\Login::init();
KompanieVerbindung\Messages::init();
KompanieVerbindung\News::init();
KompanieVerbindung\Shortcodes::init();
if (is_admin()) {
    KompanieVerbindung\Settings::init();
    KompanieVerbindung\ProfileField::init();
}

register_deactivation_hook(__FILE__, [KompanieVerbindung\Queue::class, 'unschedule']);
