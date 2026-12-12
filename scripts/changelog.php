<?php
/**
 * Changelog: eine Quelle in CHANGELOG.md, angezeigt in der App (Einstellungen → Was ist neu, nur für Admins).
 *
 *   php scripts/changelog.php --check
 *       prüft den Aufbau (Abschnitte, Reihenfolge der Versionen, Datum, Unterabschnitte)
 *   php scripts/changelog.php --check --require-version
 *       zusätzlich für ein Release: Die Version aus VERSION hat einen Abschnitt, „Unveröffentlicht“ ist leer
 *   php scripts/changelog.php --app=packages/frontend/src/generated/changelog.json
 *       Versionen für die App (passend zur installierten Version, offline): je Unterabschnitt die Einträge als HTML,
 *       jeder mit einer Kennung, damit man auf ihn verlinken kann (#/einstellungen/neuerungen/<Kennung>)
 *   Für Tests: --src=datei statt CHANGELOG.md, --version=x.y.z statt der Datei VERSION.
 *
 * Aufbau:
 *   # Changelog
 *   Einleitung (beliebiger Text, erscheint nicht in der App)
 *   ## [Unveröffentlicht]
 *   ### Neu
 *   - Eintrag
 *   ## [1.2.0] – 2026-11-03
 *   ### Neu | Geändert | Behoben | Entfernt | Sicherheit
 *   - **Titel**: Eintrag (**fett**, *kursiv*, `Code`, [Text](https://…); Fortsetzung eingerückt)
 *
 * Jeder Eintrag beginnt mit einem fetten Titel und Doppelpunkt; eingeklappt zeigt die App nur ihn.
 *
 * Wege in der App stehen als Verweis dorthin: [Einstellungen → Rollen](app:einstellungen/rollen) wird in der App ein
 * Link auf #/einstellungen/rollen. Ein Weg nur als Text (*Einstellungen → …*, *Verwaltung → …*) ist ein Fehler. Ob es
 * die Seite gibt, prüft packages/frontend/test/changelogLinks.test.ts.
 */

declare(strict_types=1);

require __DIR__ . '/markdown.php';

const KINDS = ['Neu', 'Geändert', 'Behoben', 'Entfernt', 'Sicherheit'];
const UNRELEASED = 'Unveröffentlicht';

$root = dirname(__DIR__);
$opt = getopt('', ['check', 'require-version', 'app:', 'src::', 'version::']);
$src = (string) ($opt['src'] ?? $root . '/CHANGELOG.md');
$coreVersion = (string) ($opt['version'] ?? trim((string) @file_get_contents($root . '/VERSION')));

/**
 * @return array{0: array{markdown: string}|null, 1: list<array{version: string, datum: string, markdown: string}>, 2: string[]}
 *         Unveröffentlicht, Versionen (neueste zuerst), Fehler
 */
function load(string $file, string $coreVersion): array
{
    if (!is_file($file)) {
        return [null, [], [basename($file) . ' fehlt']];
    }
    $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($file)));
    $errors = [];
    $unreleased = null;
    $versions = [];
    $current = null; // Index in $sections
    $sections = [];
    $kind = null;
    $kindHasItems = true;
    // Ein Eintrag samt eingerückter Fortsetzung (ein Weg kann über zwei Zeilen gehen): Zeile, Text
    $entry = null;
    $closeEntry = static function () use (&$entry, &$errors): void {
        if ($entry !== null) {
            $errors = [...$errors, ...appLinkErrors($entry[0], $entry[1])];
        }
        $entry = null;
    };
    $closeKind = static function (int $n) use (&$kind, &$kindHasItems, &$errors, &$sections, &$current, $closeEntry): void {
        $closeEntry();
        if ($kind !== null && !$kindHasItems) {
            $errors[] = "Zeile $n: „### {$kind}“ in [{$sections[$current]['name']}] hat keine Einträge";
        }
        $kind = null;
        $kindHasItems = true;
    };
    if (($lines[0] ?? '') !== '# Changelog') {
        $errors[] = 'Zeile 1: muss „# Changelog“ sein';
    }
    foreach ($lines as $i => $line) {
        $n = $i + 1;
        $t = rtrim($line);
        if (str_starts_with($t, '## ')) {
            $closeKind($n);
            if (preg_match('/^## \[' . UNRELEASED . '\]$/u', $t)) {
                if ($sections) {
                    $errors[] = "Zeile $n: [" . UNRELEASED . '] muss der erste Abschnitt sein und darf nur einmal vorkommen';
                }
                $sections[] = ['name' => UNRELEASED, 'line' => $n, 'body' => []];
            } elseif (preg_match('/^## \[(\d+\.\d+\.\d+)\] [–-] (\d{4})-(\d{2})-(\d{2})$/u', $t, $m)) {
                if (!checkdate((int) $m[3], (int) $m[4], (int) $m[2])) {
                    $errors[] = "Zeile $n: ungültiges Datum $m[2]-$m[3]-$m[4]";
                }
                $sections[] = ['name' => $m[1], 'datum' => "$m[2]-$m[3]-$m[4]", 'line' => $n, 'body' => []];
            } else {
                $errors[] = "Zeile $n: Abschnitt muss „## [" . UNRELEASED . ']“ oder „## [x.y.z] – JJJJ-MM-TT“ sein';
                $sections[] = ['name' => '?', 'line' => $n, 'body' => []];
            }
            $current = count($sections) - 1;
            continue;
        }
        if ($current === null) {
            continue; // Einleitung
        }
        $sections[$current]['body'][] = $t;
        if (trim($t) === '') {
            continue;
        }
        if (str_starts_with($t, '### ')) {
            $closeKind($n);
            $kind = substr($t, 4);
            $kindHasItems = false;
            if (!in_array($kind, KINDS, true)) {
                $errors[] = "Zeile $n: unbekannter Unterabschnitt „{$kind}“ (erlaubt: " . implode(', ', KINDS) . ')';
            }
        } elseif (str_starts_with($t, '#')) {
            $errors[] = "Zeile $n: nur Überschriften mit ## und ### sind erlaubt";
        } elseif ($kind === null) {
            $errors[] = "Zeile $n: Eintrag ohne Unterabschnitt (### " . implode(', ### ', KINDS) . ')';
        } elseif (preg_match('/^- \S/u', $t)) {
            $kindHasItems = true;
            if (entryTitle(substr($t, 2)) === null) {
                $errors[] = "Zeile $n: Eintrag ohne Titel (so: „- **Titel**: Beschreibung“, der Titel sagt allein, was sich ändert)";
            }
            $closeEntry();
            $entry = [$n, $t];
        } elseif (!preg_match('/^\s{2,}\S/u', $t)) {
            $errors[] = "Zeile $n: Einträge als Liste mit „- “ (Fortsetzung eingerückt)";
        } elseif ($entry !== null) {
            $entry[1] .= ' ' . trim($t);
        }
        if (str_contains($t, '](seite:')) {
            $errors[] = "Zeile $n: Verweise auf Handbuchseiten (seite:) gibt es im Changelog nicht";
        }
    }
    $closeKind(count($lines));

    if (!$sections || $sections[0]['name'] !== UNRELEASED) {
        $errors[] = 'Abschnitt [' . UNRELEASED . '] fehlt (als erster Abschnitt, gern leer)';
    }
    $prev = null;
    foreach ($sections as $s) {
        $markdown = trim(implode("\n", $s['body']));
        if ($s['name'] === UNRELEASED) {
            $unreleased = ['markdown' => $markdown];
            continue;
        }
        if ($s['name'] === '?') {
            continue;
        }
        if ($markdown === '') {
            $errors[] = "Zeile {$s['line']}: [{$s['name']}] hat keine Einträge";
        }
        if ($prev !== null && version_compare($s['name'], $prev['name'], '>=')) {
            $errors[] = "Zeile {$s['line']}: [{$s['name']}] muss älter sein als [{$prev['name']}] darüber (neueste Version zuerst, keine doppelt)";
        } elseif ($prev !== null && $s['datum'] > $prev['datum']) {
            $errors[] = "Zeile {$s['line']}: Datum von [{$s['name']}] liegt nach dem der neueren Version [{$prev['name']}]";
        }
        $prev = $s;
        $versions[] = ['version' => $s['name'], 'datum' => $s['datum'], 'markdown' => $markdown];
    }
    if ($versions && preg_match('/^\d+\.\d+\.\d+$/', $coreVersion) && version_compare($versions[0]['version'], $coreVersion, '>')) {
        $errors[] = "[{$versions[0]['version']}] ist neuer als die Kern-Version $coreVersion in VERSION";
    }
    return [$unreleased, $versions, $errors];
}

/**
 * Verweise in die App in einem Eintrag (ab Zeile $n): app:-Adressen müssen gültig sein, und Wege wie
 * *Einstellungen → Rollen* stehen als Verweis [Einstellungen → Rollen](app:einstellungen/rollen), nicht nur als Text.
 *
 * @return string[]
 */
function appLinkErrors(int $n, string $text): array
{
    $errors = [];
    preg_match_all('/\]\((app:[^)\s]*)\)/u', $text, $links);
    foreach ($links[1] as $url) {
        if (!preg_match(KOMPANIE_APP_LINK, $url)) {
            $errors[] = "Eintrag in Zeile $n: ungültiger Verweis „{$url}“ (so: app:einstellungen/rollen, Adresse der Seite ohne #/)";
        }
    }
    $plain = (string) preg_replace('/\[[^\]]+\]\([^)\s]+\)/u', '', $text);
    preg_match_all('/\*((?:Einstellungen|Verwaltung) →[^*]*)\*/u', $plain, $paths);
    foreach ($paths[1] as $path) {
        $errors[] = "Eintrag in Zeile $n: „{$path}“ als Verweis in die App schreiben: [{$path}](app:…) mit der Adresse der Seite, z. B. app:einstellungen/rollen";
    }
    return $errors;
}

/**
 * Einträge eines Abschnitts nach Unterabschnitt (Neu, Behoben …), je Eintrag der Markdown-Text ohne „- “, eingerückte
 * Fortsetzungen angehängt. Der Aufbau ist durch load() schon geprüft.
 *
 * @return list<array{art: string, eintraege: list<string>}>
 */
function entries(string $markdown): array
{
    $out = [];
    foreach (explode("\n", $markdown) as $line) {
        if (preg_match('/^### (.+)$/u', $line, $m)) {
            $out[] = ['art' => trim($m[1]), 'eintraege' => []];
        } elseif ($out && preg_match('/^- (.+)$/u', $line, $m)) {
            $out[count($out) - 1]['eintraege'][] = trim($m[1]);
        } elseif ($out && $out[count($out) - 1]['eintraege'] && preg_match('/^\s{2,}(\S.*)$/u', $line, $m)) {
            $last = count($out) - 1;
            $out[$last]['eintraege'][count($out[$last]['eintraege']) - 1] .= ' ' . trim($m[1]);
        }
    }
    return $out;
}

/**
 * Kennung eines Eintrags für Links (#/einstellungen/neuerungen/<Kennung>): aus dem Text, nicht aus Version und Position.
 * So bleibt der Link gültig, wenn der Eintrag beim Release von „Unveröffentlicht“ in die neue Version wandert oder neue
 * Einträge darüber kommen. Ändert sich der Text, ändert sich die Kennung; die App sagt dann, dass es den Eintrag so
 * nicht mehr gibt. Zeilenumbrüche und Leerzeichen zählen nicht mit.
 */
function entryId(string $text): string
{
    return 'e' . substr(hash('sha256', (string) preg_replace('/\s+/u', ' ', trim($text))), 0, 8);
}

/**
 * Titel eines Eintrags: der fette Anfang vor dem Doppelpunkt („**Titel**: …“), ohne die Sternchen; null ohne Titel.
 * Eingeklappt zeigt die App nur ihn (Neuerungen.tsx).
 */
function entryTitle(string $text): ?string
{
    return preg_match('/^\*\*([^*]+?)\*\*:\s/u', $text . ' ', $m) ? trim($m[1]) : null;
}

/** HTML eines Eintrags (ohne <li>), Wege als Verweise in die App. */
function entryHtml(string $text): string
{
    $html = kompanie_markdown('- ' . $text, static fn (string $s): string => '#', null, true);
    return (string) preg_replace('#^<ul><li>(.*)</li></ul>$#su', '$1', $html);
}

/** HTML des Titels (inline, ohne <p>), Wege als Verweise in die App; null ohne Titel. */
function titleHtml(string $text): ?string
{
    $title = entryTitle($text);
    return $title === null ? null : entryHtml($title);
}

/**
 * Abschnitte für die App mit Kennung je Eintrag. Gleiche Texte (z. B. in zwei Versionen) bekommen -2, -3 …, gezählt
 * von der ältesten Version an: Neue Einträge kommen oben dazu, die Kennungen älterer bleiben so gleich.
 *
 * @param list<string> $sections Markdown je Abschnitt, neueste zuerst
 * @return list<list<array{art: string, eintraege: list<array{id: string, titel: string|null, html: string}>}>>
 */
function appSections(array $sections): array
{
    $parsed = array_map(entries(...), $sections);
    $seen = [];
    $ids = [];
    for ($s = count($parsed) - 1; $s >= 0; $s--) {
        for ($k = count($parsed[$s]) - 1; $k >= 0; $k--) {
            for ($e = count($parsed[$s][$k]['eintraege']) - 1; $e >= 0; $e--) {
                $text = $parsed[$s][$k]['eintraege'][$e];
                $id = entryId($text);
                $seen[$id] = ($seen[$id] ?? 0) + 1;
                $ids[$s][$k][$e] = $seen[$id] > 1 ? $id . '-' . $seen[$id] : $id;
            }
        }
    }
    $out = [];
    foreach ($parsed as $s => $kinds) {
        $out[$s] = [];
        foreach ($kinds as $k => $kind) {
            $items = [];
            foreach ($kind['eintraege'] as $e => $text) {
                $items[] = ['id' => $ids[$s][$k][$e], 'titel' => titleHtml($text), 'html' => entryHtml($text)];
            }
            $out[$s][] = ['art' => $kind['art'], 'eintraege' => $items];
        }
    }
    return $out;
}

[$unreleased, $versions, $errors] = load($src, $coreVersion);

if (isset($opt['require-version'])) {
    if (!preg_match('/^\d+\.\d+\.\d+$/', $coreVersion)) {
        $errors[] = "VERSION enthält keine Kern-Version x.y.z („{$coreVersion}“)";
    } elseif (($versions[0]['version'] ?? null) !== $coreVersion) {
        $errors[] = "Für die Kern-Version $coreVersion (Datei VERSION) fehlt der Abschnitt „## [$coreVersion] – JJJJ-MM-TT“ als neueste Version";
    }
    if ($unreleased !== null && $unreleased['markdown'] !== '') {
        $errors[] = '[' . UNRELEASED . '] ist nicht leer: Einträge vor dem Release in den Abschnitt der neuen Version verschieben';
    }
}

if ($errors) {
    fwrite(STDERR, (isset($opt['check']) ? 'Changelog' : 'Changelog fehlerhaft (php scripts/changelog.php --check)') . ":\n  - " . implode("\n  - ", $errors) . "\n");
    exit(1);
}
if (isset($opt['check'])) {
    echo 'Changelog: ' . count($versions) . ' Versionen' . (isset($opt['require-version']) ? ", Kern-Version $coreVersion eingetragen" : '') . ", keine Fehler.\n";
}

if (isset($opt['app'])) {
    // Unveröffentlicht zuerst mitzählen (leer, wenn es keine Einträge hat), damit gleiche Texte eindeutig bleiben
    $sections = appSections([$unreleased['markdown'] ?? '', ...array_column($versions, 'markdown')]);
    $vorab = array_shift($sections);
    $out = [
        'versionen' => array_map(
            static fn (array $v, array $abschnitte): array => ['version' => $v['version'], 'datum' => $v['datum'], 'abschnitte' => $abschnitte],
            $versions,
            $sections,
        ),
        'unveroeffentlicht' => $vorab ?: null,
    ];
    $file = (string) $opt['app'];
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    echo 'Changelog für die App: ' . count($versions) . " Versionen → $file\n";
}
