<?php
/**
 * Nur für PHPStan (phpstan.neon): Konstanten, die WordPress und die Plugin-Datei zur Laufzeit setzen. Wird von der App
 * nie geladen.
 */

declare(strict_types=1);

define('KOMPANIE_APP_VERSION', '0.0.0');
define('KOMPANIE_APP_FILE', '/kompanie-app/kompanie-app.php');
define('KOMPANIE_APP_DIR', '/kompanie-app/');
define('KOMPANIE_APP_URL', 'https://example.org/kompanie-app/');
define('LOGGED_IN_COOKIE', 'wordpress_logged_in');
define('WPINC', 'wp-includes');
