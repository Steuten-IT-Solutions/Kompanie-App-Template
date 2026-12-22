<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

/** Einmalcodes einer Authenticator-App (TOTP, RFC 6238): SHA-1, 6 Ziffern, 30 Sekunden – was alle gängigen Apps können. */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    /** So viele Zeitschritte davor und danach gelten auch (Uhr am Handy geht etwas falsch, langsames Tippen) */
    public const DRIFT = 1;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Neuer Schlüssel: 160 Bit (RFC 4226, 4) in Base32. */
    public static function secret(): string
    {
        $out = '';
        foreach (str_split(random_bytes(20), 5) as $chunk) {
            $bits = '';
            foreach (str_split($chunk) as $byte) {
                $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
            }
            foreach (str_split($bits, 5) as $five) {
                $out .= self::ALPHABET[(int) bindec($five)];
            }
        }
        return $out;
    }

    /** Code zu einem Zeitschritt (Unix-Zeit durch PERIOD). */
    public static function code(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        /** @var array{1: int} $n */
        $n = unpack('N', substr($hash, $offset, 4));
        return str_pad((string) (($n[1] & 0x7FFFFFFF) % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** Zeitschritt, zu dem der Code passt, oder null. */
    public static function match(string $secret, string $code, int $now): ?int
    {
        $step = intdiv($now, self::PERIOD);
        $found = null;
        for ($i = -self::DRIFT; $i <= self::DRIFT; $i++) {
            if (hash_equals(self::code($secret, $step + $i), $code)) {
                $found = $step + $i;
            }
        }
        return $found;
    }

    /** Adresse für den QR-Code der Authenticator-App. */
    public static function uri(string $secret, string $issuer, string $account): string
    {
        // Ein Doppelpunkt trennt Aussteller und Konto und darf im Namen nicht vorkommen.
        $issuer = str_replace(':', ' ', $issuer);
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    private static function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $byte) {
            $out .= chr((int) bindec($byte));
        }
        return $out;
    }
}
