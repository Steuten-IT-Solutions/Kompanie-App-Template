<?php
/**
 * Testserver der App im Unterordner /app/ für tests/verbindung/run-tests.sh. Anders als tests/standalone/e2e-router.php
 * ohne simuliertes Google: Die App soll das WordPress nebenan wirklich über HTTP erreichen.
 */

declare(strict_types=1);

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = dirname(__DIR__, 2) . '/adapters/standalone';
$rel = str_starts_with($path, '/app/') ? substr($path, strlen('/app')) : '';
if ($rel === '' || preg_match('#^/(data|src|core|bin)(/|$)#', $rel)) {
    http_response_code($rel === '' ? 404 : 403);
    return true;
}
if ($rel !== '/' && is_file($root . $rel)) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/app/index.php';
require $root . '/autoload.php';
(new KompanieApp\Standalone\Kernel($root))->handleHttp();
