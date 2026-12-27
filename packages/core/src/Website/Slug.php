<?php

declare(strict_types=1);

namespace KompanieApp\Core\Website;

/** Name of a page in its address on the website, e.g. „ueber-uns“ for „Über uns“: a–z, 0–9 and single hyphens. */
final class Slug
{
    public const MAX = 60;

    private const LETTERS = [
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'æ' => 'ae', 'ø' => 'o', 'å' => 'a', 'œ' => 'oe',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ý' => 'y', 'ÿ' => 'y', '’' => '', "'" => '',
    ];

    /** From any text; empty when nothing usable is left. */
    public static function from(string $text): string
    {
        $text = strtr(mb_strtolower($text), self::LETTERS);
        $text = trim((string) preg_replace('/[^a-z0-9]+/', '-', $text), '-');
        return rtrim(substr($text, 0, self::MAX), '-');
    }

    public static function valid(string $slug): bool
    {
        return strlen($slug) <= self::MAX && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $slug) === 1;
    }
}
