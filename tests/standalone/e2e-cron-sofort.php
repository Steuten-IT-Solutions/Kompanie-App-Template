<?php
/**
 * E2E-Tests der eigenständigen Version: Der nächste Selbstaufruf der Hintergrundaufgaben darf sofort starten. Sonst wartet ein
 * Test bis zu einer Minute, weil die App sich höchstens einmal pro Minute selbst aufruft (Kernel::spawnCron).
 *   KOMPANIE_DATA_DIR=/tmp/… php tests/standalone/e2e-cron-sofort.php
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/adapters/standalone';
require $root . '/autoload.php';

use KompanieApp\Standalone\HttpContext;
use KompanieApp\Standalone\Kernel;

$data = (string) getenv('KOMPANIE_DATA_DIR');
if ($data === '' || !str_starts_with($data, sys_get_temp_dir())) {
    fwrite(STDERR, 'KOMPANIE_DATA_DIR (unter ' . sys_get_temp_dir() . ") angeben.\n");
    exit(1);
}
(new Kernel($root, new HttpContext([], [], '/app/')))->app()->settings->set(Kernel::CRON_SPAWN_SETTING, []);
