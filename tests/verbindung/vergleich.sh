#!/usr/bin/env bash
# Vergleicht die WordPress-Seite vor und nach dem Umzug: Ein WordPress mit dem bisherigen Plugin Kompanie-App bekommt
# Beispieldaten, dann zieht die App mit ihrer Sicherung in die eigenständige Version um und das Plugin „Kompanie-Verbindung“
# übernimmt. Alle Shortcodes und die News der App müssen danach für Gäste und Angemeldete dasselbe zeigen.
#
#   scripts/setup-test-wp.sh && tests/verbindung/vergleich.sh [VERZEICHNIS_DES_TEST_WORDPRESS]   (Standard: .wp-test)
set -euo pipefail
source "$(dirname "$0")/lib.sh"

export VERGLEICH="$T/vergleich"
mkdir -p "$VERGLEICH" "$T/wp/wp-content/mu-plugins"
ln -s "$ROOT/adapters/wordpress" "$T/wp/wp-content/plugins/kompanie-app"
ln -s "$ROOT/tests/wordpress/drive-mock.php" "$T/wp/wp-content/mu-plugins/kompanie-drive-mock.php"
cat > "$T/wp/wp-content/mu-plugins/kompanie-polylang.php" <<PHP
<?php // Nachbildung von Polylang; Sprachen der Beiträge aus vergleich-daten.php
\$GLOBALS['kpwp_pll'] = get_option('test_polylang') ?: null;
require '$ROOT/tests/wordpress/polylang-stub.php';
PHP
wp plugin activate kompanie-app --quiet
wp eval-file "$ROOT/tests/verbindung/vergleich-daten.php"
wp eval-file "$ROOT/tests/verbindung/vergleich-seiten.php" vorher

wp plugin deactivate kompanie-app --quiet
start_app
php "$ROOT/adapters/standalone/bin/kompanie.php" import "$VERGLEICH/sicherung.json" > /dev/null
# Bilder aus Google Drive stehen nicht in der Sicherung, die App holt sie neu. Hier ohne Drive: die internen kopieren und als
# fertig eintragen, dazu ein Original in voller Größe.
mkdir -p "$KOMPANIE_DATA_DIR/files"
cp -R "$T/wp/wp-content/uploads/kompanie-galerie-intern/." "$KOMPANIE_DATA_DIR/files/"
for file in "$KOMPANIE_DATA_DIR"/files/*-large.jpg; do cp "$file" "${file%-large.jpg}-original.jpg"; done
php -r '$db = new PDO("sqlite:" . $argv[1]); $db->exec("UPDATE " . $db->query("SELECT name FROM sqlite_master WHERE type = \"table\" AND name LIKE \"%photos\" AND name NOT LIKE \"%member_photos\"")->fetchColumn() . " SET status = \"ready\" WHERE is_intern = 1");' \
  "$KOMPANIE_DATA_DIR"/kompanie-*.sqlite
wp plugin activate kompanie-verbindung --quiet
start_wp
CODE="$(php "$ROOT/adapters/standalone/bin/kompanie.php" wordpress-code 2> /dev/null)"
wp eval "KompanieVerbindung\\Link::pair('$CODE'); exit(KompanieVerbindung\\Queue::syncAll() ? 0 : 1);"
wp eval-file "$ROOT/tests/verbindung/vergleich-seiten.php" nachher
php "$ROOT/tests/verbindung/vergleich.php"

# Die App fällt aus: Gemerktes ist älter als seine Frist, die Seite zeigt es trotzdem weiter.
pkill -P "${SERVERS[0]}" || true
kill "${SERVERS[0]}"
wp eval 'global $wpdb; foreach ($wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \"\_transient\_kompanie\_verbindung\_i\_%\"") as $name) { $kept = get_option($name); $kept["at"] -= 3600; update_option($name, $kept); }'
wp eval-file "$ROOT/tests/verbindung/vergleich-seiten.php" ausfall
php "$ROOT/tests/verbindung/vergleich.php" ausfall
check_logs
