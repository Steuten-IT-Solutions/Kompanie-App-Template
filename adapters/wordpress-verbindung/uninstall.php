<?php
/** Beim Löschen des Plugins: Verbindung und Warteschlange entfernen. Benutzer und ihre Rolle in der App bleiben. */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/includes/RequestLog.php';
KompanieVerbindung\RequestLog::remove();

global $wpdb;
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('kompanie_verbindung_') . '%'));
wp_cache_delete('alloptions', 'options');
wp_cache_delete('notoptions', 'options');
