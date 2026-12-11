<?php

declare(strict_types=1);

/*
 * ADR 0001: Prüft die Architekturentscheidungen in docs/adr/.
 * - Jede Datei NNNN-titel.md (außer der Vorlage 0000) beginnt mit „# ADR NNNN: Titel“ und hat Status, Datum und
 *   Durchsetzung; die Nummern sind eindeutig und lückenlos.
 * - Die Liste in docs/adr/README.md nennt jedes ADR mit Verweis, Titel und Status, und nur diese.
 * - Jedes Skript und jeder Test, den ein ADR unter „Durchsetzung“ nennt (in `…`), existiert.
 */

$root = dirname(__DIR__);
$dir = $root . '/docs/adr';
$errors = [];
$statuses = ['vorgeschlagen', 'angenommen', 'verworfen'];

$files = glob($dir . '/[0-9][0-9][0-9][0-9]-*.md') ?: [];
sort($files);
$adrs = [];
foreach ($files as $file) {
    $name = basename($file);
    $number = substr($name, 0, 4);
    if ($number === '0000') {
        continue;
    }
    $text = (string) file_get_contents($file);
    $lines = preg_split('/\R/', $text) ?: [];
    if (preg_match('/^# ADR ' . $number . ': (.+)$/', $lines[0] ?? '', $m) !== 1) {
        $errors[] = "$name: Die erste Zeile muss „# ADR $number: Titel“ sein.";
        continue;
    }
    $title = trim($m[1]);
    $status = preg_match('/^- Status: (.+)$/m', $text, $s) === 1 ? trim($s[1]) : null;
    if ($status === null) {
        $errors[] = "$name: Zeile „- Status: …“ fehlt.";
    } elseif (!in_array($status, $statuses, true) && preg_match('/^abgelöst durch ADR (\d{4})$/', $status, $by) !== 1) {
        $errors[] = "$name: Status „$status“ unbekannt (vorgeschlagen, angenommen, verworfen oder abgelöst durch ADR NNNN).";
    } elseif (isset($by[1]) && (glob($dir . '/' . $by[1] . '-*.md') ?: []) === []) {
        $errors[] = "$name: ADR {$by[1]}, das dieses ablöst, gibt es nicht.";
    }
    if (preg_match('/^- Datum: (\d{4}-\d{2}-\d{2})$/m', $text, $d) !== 1 || DateTimeImmutable::createFromFormat('!Y-m-d', $d[1]) === false) {
        $errors[] = "$name: Zeile „- Datum: JJJJ-MM-TT“ fehlt oder ist kein Datum.";
    }
    if (preg_match('/^- Durchsetzung: (.+)$/m', $text, $e) !== 1) {
        $errors[] = "$name: Zeile „- Durchsetzung: …“ fehlt.";
    }
    foreach (['## Kontext', '## Entscheidung', '## Folgen', '## Durchsetzung'] as $heading) {
        if (!in_array($heading, $lines, true)) {
            $errors[] = "$name: Abschnitt „$heading“ fehlt.";
        }
    }
    // Genannte Prüfungen müssen existieren: Pfade in `…` unter „Durchsetzung“ (Kopfzeile und Abschnitt)
    $enforcement = ($e[1] ?? '') . "\n" . (explode("\n## Durchsetzung\n", $text, 2)[1] ?? '');
    preg_match_all('/`((?:scripts|tests|packages|adapters|\.github)\/[^`\s]+)`/', $enforcement, $paths);
    foreach (array_unique($paths[1]) as $path) {
        if (!file_exists($root . '/' . $path)) {
            $errors[] = "$name: Die genannte Prüfung $path gibt es nicht.";
        }
    }
    if (isset($adrs[$number])) {
        $errors[] = "$name: Nummer $number ist doppelt vergeben.";
    }
    $adrs[$number] = ['file' => $name, 'title' => $title, 'status' => $status];
}

$expected = 1;
foreach (array_keys($adrs) as $number) {
    if ((int) $number !== $expected) {
        $errors[] = sprintf('Nummern nicht lückenlos: erwartet %04d, gefunden %s.', $expected, $number);
        break;
    }
    $expected++;
}

$index = (string) @file_get_contents($dir . '/README.md');
preg_match_all('/^\| \[(\d{4})\]\(([^)]+)\) \| (.+?) \| (.+?) \| (.+?) \|$/m', $index, $rows, PREG_SET_ORDER);
$listed = [];
foreach ($rows as [, $number, $link, $title, $status]) {
    $listed[$number] = true;
    $adr = $adrs[$number] ?? null;
    if ($adr === null) {
        $errors[] = "README.md: ADR $number steht in der Liste, die Datei fehlt.";
        continue;
    }
    if ($link !== $adr['file']) {
        $errors[] = "README.md: ADR $number verweist auf $link statt auf {$adr['file']}.";
    }
    if (trim($title) !== $adr['title']) {
        $errors[] = "README.md: Titel von ADR $number ist „" . trim($title) . "“, in der Datei „{$adr['title']}“.";
    }
    if (trim($status) !== $adr['status']) {
        $errors[] = "README.md: Status von ADR $number ist „" . trim($status) . "“, in der Datei „{$adr['status']}“.";
    }
}
foreach (array_keys($adrs) as $number) {
    if (!isset($listed[$number])) {
        $errors[] = "README.md: ADR $number fehlt in der Liste.";
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\nFehler: Architekturentscheidungen unvollständig (siehe oben, docs/adr/README.md).\n");
    exit(1);
}
echo 'OK: ' . count($adrs) . " Architekturentscheidungen vollständig und in der Liste.\n";
