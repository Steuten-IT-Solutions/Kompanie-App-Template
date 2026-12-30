<?php
/**
 * Pakete des Plugins „Kompanie-Verbindung“ in Version 9.9.9 für tests/verbindung/run-tests.sh, wie scripts/package.php sie
 * baut: php pakete.php ZIELORDNER ORDNER_DES_INSTALLIERTEN_PLUGINS (bekommt die Schlüssel in update-keys.json)
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/adapters/standalone/autoload.php';

use KompanieApp\Core\Update\SignedEnvelope;

[, $out, $installed] = $argv;
$source = $root . '/adapters/wordpress-verbindung';
$pair = sodium_crypto_sign_keypair();
$public = sodium_crypto_sign_publickey($pair);
$keys = (string) json_encode([SignedEnvelope::keyId($public) => base64_encode($public)]);
file_put_contents("$installed/update-keys.json", $keys);

$build = static function (string $file, string $extra) use ($source, $keys): void {
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $f) {
        $text = (string) file_get_contents($f->getPathname());
        $zip->addFromString('kompanie-verbindung/' . substr($f->getPathname(), strlen($source) + 1), (string) preg_replace('/^( \* Version:\s+)\S+/m', '${1}9.9.9', $text, 1));
    }
    $zip->addFromString('kompanie-verbindung/update-keys.json', $keys);
    $zip->addFromString('kompanie-verbindung/hinweis.txt', $extra);
    $zip->close();
};
$sign = static fn (string $file, string $secret): string => SignedEnvelope::sign(['type' => 'kompanie-verbindung', 'version' => '9.9.9', 'sha256' => hash_file('sha256', $file)], $secret, SignedEnvelope::keyId($public));

$build("$out/echt.zip", 'echt');
file_put_contents("$out/echt.json", $sign("$out/echt.zip", sodium_crypto_sign_secretkey($pair)));
copy("$out/echt.zip", "$out/fremd.zip");
file_put_contents("$out/fremd.json", $sign("$out/echt.zip", sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
$build("$out/verfaelscht.zip", 'geändert');
copy("$out/echt.json", "$out/verfaelscht.json");
