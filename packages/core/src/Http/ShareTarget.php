<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http;

/**
 * Eintrag share_target im Web-App-Manifest: Die installierte App erscheint beim Teilen von Bildern und Videos (z. B. aus
 * der Galerie des Handys) als Ziel. Unterstützt Chrome auf Android ab 76 und Samsung Internet ab 12, nicht Safari/iOS
 * und Firefox. Das Teilen schickt die Dateien per POST an die Adresse der App mit dem Parameter PARAM; der Service
 * Worker (sw.js, receiveShare) nimmt sie entgegen, legt sie auf dem Gerät ab und öffnet #/galerie/geteilt: Wer die
 * Galerie verwaltet, lädt sie direkt in ein Album hoch, alle anderen reichen sie ein. Zum Server gehen sie erst dann.
 *
 * Die Adresse liegt immer innerhalb des Bereichs des Service Workers (= Adresse der App, auch in der Form
 * /?kompanie_app=index unter WordPress ohne schöne Permalinks): Der Bereich wird als Anfang der Adresse verglichen.
 */
final class ShareTarget
{
    /** Parameter in der Adresse, an dem der Service Worker eine geteilte Sendung erkennt (gleich in sw.js). */
    public const PARAM = 'kompanie-teilen';
    /** Name des Formularfelds mit den Dateien (gleich in sw.js). */
    public const FIELD = 'media';
    /**
     * Was die Galerie annimmt (Bilder wie beim Einreichen, Videos MP4/WebM): Typ und Endung, weil Betriebssysteme mal das
     * eine, mal das andere vergleichen. Nur dafür bietet das Handy die App beim Teilen an.
     */
    public const ACCEPT = [
        'image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm',
        '.jpg', '.jpeg', '.png', '.webp', '.mp4', '.webm',
    ];

    /** @return array{action: string, method: string, enctype: string, params: array{files: list<array{name: string, accept: list<string>}>}} */
    public static function entry(string $appUrl): array
    {
        return [
            'action' => $appUrl . (str_contains($appUrl, '?') ? '&' : '?') . self::PARAM . '=1',
            'method' => 'POST',
            'enctype' => 'multipart/form-data',
            'params' => ['files' => [['name' => self::FIELD, 'accept' => self::ACCEPT]]],
        ];
    }
}
