<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

/**
 * Prüft ein Passwort gegen den gespeicherten Hash. Neben den eigenen Hashes (password_hash) kennt sie die Formate, die
 * Konten aus einer WordPress-Sicherung mitbringen (WordPressAccounts):
 *
 * - „$wp$2y$…“ (WordPress ab 6.8): bcrypt über base64(HMAC-SHA384(Passwort, 'wp-sha384')), davor „$wp“,
 * - „$P$…“ (davor): phpass, viele Runden MD5 mit Salz,
 * - 32 Hex-Zeichen (sehr alte Konten): MD5.
 *
 * password_needs_rehash() kennt diese Formate nicht und meldet sie als veraltet: Nach der ersten Anmeldung steht deshalb
 * ein eigener Hash in der Datenbank (PdoUsers::rehashIfNeeded).
 */
final class PasswordCheck
{
    private const ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    /** Längere Passwörter lehnt auch WordPress ab. */
    private const MAX_LENGTH = 4096;

    public static function verify(string $password, string $hash): bool
    {
        if (!self::isWordPress($hash)) {
            return password_verify($password, $hash);
        }
        // WordPress entfernt Leerzeichen am Rand beim Speichern und beim Anmelden.
        $password = trim($password);
        if (strlen($password) > self::MAX_LENGTH) {
            return false;
        }
        if (str_starts_with($hash, '$wp$')) {
            return password_verify(base64_encode(hash_hmac('sha384', $password, 'wp-sha384', true)), substr($hash, 3));
        }
        if (str_starts_with($hash, '$P$')) {
            $expected = self::phpass($password, $hash);
            return $expected !== null && hash_equals($hash, $expected);
        }
        return hash_equals(strtolower($hash), md5($password));
    }

    /** Hash aus WordPress, den password_verify() nicht prüfen kann? */
    public static function isWordPress(string $hash): bool
    {
        return str_starts_with($hash, '$wp$') || str_starts_with($hash, '$P$') || preg_match('/^[a-f0-9]{32}$/i', $hash) === 1;
    }

    /** Hash im Format von phpass („portable hashes“) mit Rundenzahl und Salz aus $setting; null bei ungültigem Aufbau. */
    private static function phpass(string $password, string $setting): ?string
    {
        $log2 = strlen($setting) === 34 ? strpos(self::ITOA64, $setting[3]) : false;
        if ($log2 === false || $log2 < 7 || $log2 > 30) {
            return null;
        }
        $hash = md5(substr($setting, 4, 8) . $password, true);
        for ($i = 1 << $log2; $i > 0; $i--) {
            $hash = md5($hash . $password, true);
        }
        return substr($setting, 0, 12) . self::encode64($hash);
    }

    /** Base64-Variante von phpass: eigenes Alphabet, niedrige Bits zuerst. */
    private static function encode64(string $bytes): string
    {
        $out = '';
        foreach (str_split($bytes, 3) as $chunk) {
            $value = 0;
            foreach (str_split($chunk) as $i => $byte) {
                $value |= ord($byte) << (8 * $i);
            }
            for ($i = 0; $i <= strlen($chunk); $i++) {
                $out .= self::ITOA64[($value >> (6 * $i)) & 0x3f];
            }
        }
        return $out;
    }
}
