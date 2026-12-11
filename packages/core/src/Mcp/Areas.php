<?php

declare(strict_types=1);

namespace KompanieApp\Core\Mcp;

use KompanieApp\Core\App;
use KompanieApp\Core\Domain\Features;
use KompanieApp\Core\I18n\I18n;

/**
 * Bereiche eines Zugangs für KI-Assistenten (Wunsch vom 09.12.2026): Beim Verbinden hakt die Person an, worauf der
 * KI-Assistent zugreifen darf, z. B. Kalender und Galerie, aber keine Passiven.
 *
 * Ein Werkzeug gehört zum Bereich seiner Route (Route::$feature, z. B. „gallery“), damit es keine zweite Liste gibt, die
 * jemand pflegen muss. Werkzeuge auf Routen ohne Bereich nennen ihren eigenen (Tools: area): ACCOUNTS, ADMIN oder
 * GENERAL. GENERAL (z. B. whoami) gilt immer und hat kein Häkchen.
 *
 * Der Server prüft die Bereiche bei jeder Anfrage mit Token (Http\Api), nicht nur in der Liste der Werkzeuge.
 *
 * @phpstan-import-type ToolDef from Tools
 */
final class Areas
{
    /** Gilt immer (wer bin ich), ohne Häkchen */
    public const GENERAL = 'general';
    /** Mitgliederverwaltung: Konten (mit Mailadresse), Zugangsanfragen und persönliche Angaben */
    public const ACCOUNTS = 'accounts';
    /** Verwaltung: Status der App, Änderungsprotokoll, Fehlermeldungen */
    public const ADMIN = 'admin';
    /** Höchstlänge der gespeicherten Liste (Spalte areas) */
    private const MAX = 1000;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Bereich eines Werkzeugs: der Bereich seiner Route, sonst der im Werkzeug genannte.
     *
     * @param ToolDef $tool
     */
    public function of(array $tool): string
    {
        $route = $this->app->api()->routeFor($tool['method'], $tool['path']);
        return $route?->feature ?? ($tool['area'] !== '' ? $tool['area'] : self::GENERAL);
    }

    /** Hat der Zugang der laufenden Anfrage diesen Bereich? Ohne Token oder bei einem Zugang von vor den Häkchen: ja. */
    public function granted(string $area): bool
    {
        if ($area === self::GENERAL) {
            return true;
        }
        $areas = $this->app->tokenContext()->areas();
        return $areas === null || in_array($area, $areas, true);
    }

    /**
     * Bereiche zum Anhaken für die angemeldete Person: nur solche, in denen sie mindestens ein Werkzeug nutzen könnte (Bereich
     * an, Recht vorhanden; lesend oder ändernd), in der Reihenfolge der Bereiche der App, danach Konten und Verwaltung.
     *
     * @return list<array{key: string, label: string}>
     */
    public function offered(): array
    {
        $api = $this->app->api();
        $found = [];
        foreach (Tools::all() as $tool) {
            $route = $api->routeFor($tool['method'], $tool['path']);
            if ($route !== null && $api->permits($route)) {
                $found[$this->of($tool)] = true;
            }
        }
        $out = [];
        foreach (Features::DEFINITIONS as $key => $def) {
            if (isset($found[$key])) {
                $out[] = ['key' => $key, 'label' => $this->app->config->sectionLabel($key, $def['label'])];
            }
        }
        foreach ([self::ACCOUNTS => I18n::t('Konten, Anfragen und persönliche Angaben'), self::ADMIN => I18n::t('Verwaltung und Protokolle')] as $key => $label) {
            if (isset($found[$key])) {
                $out[] = ['key' => $key, 'label' => $label];
            }
        }
        return $out;
    }

    /**
     * Auswahl aus der Zustimmung als gespeicherte Liste: nur angebotene Bereiche, mit Komma getrennt. null, wenn die
     * Auswahl keine Liste ist oder nichts davon angeboten wird.
     *
     * @param list<array{key: string, label: string}> $offered
     */
    public static function normalize(mixed $chosen, array $offered): ?string
    {
        if (!is_array($chosen) || !array_is_list($chosen)) {
            return null;
        }
        $keys = array_column($offered, 'key');
        $picked = array_values(array_filter($keys, static fn (string $k): bool => in_array($k, $chosen, true)));
        $list = implode(',', $picked);
        return $picked === [] || strlen($list) > self::MAX ? null : $list;
    }
}
