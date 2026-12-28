<?php
/**
 * Gebuchtes Angebot der Kompanien: nur die App, nur die Webseite oder beides.
 *
 *   php scripts/angebot.php --offer=Organisation/Name
 *       gibt das Angebot dieser Kompanie aus, wie es in Paket und Update-Liste steht (app, website oder both), ohne
 *       Eintrag nichts
 *   php scripts/angebot.php --check
 *       prüft nur den Aufbau
 *
 * Die Angaben stehen in der Umgebungsvariable ANGEBOT (Variable KOMPANIE_ANGEBOT des Kern-Repos), eine Kompanie je Zeile:
 * Name des Kompanie-Repos (mit oder ohne Organisation), dann „app“, „webseite“ oder „kombi“. Leere Zeilen und Zeilen mit #
 * am Anfang zählen nicht. Ohne Eintrag bleibt alles möglich. Ein Fehler im Aufbau bricht ab (Exit 1).
 */

declare(strict_types=1);

const ANGEBOTE = ['app' => 'app', 'webseite' => 'website', 'kombi' => 'both'];

function angebot_name(string $repo): string
{
    return strtolower(str_contains($repo, '/') ? substr($repo, strrpos($repo, '/') + 1) : $repo);
}

$opts = getopt('', ['offer:', 'check']);
$list = [];
$errors = [];
foreach (preg_split('/\R/', (string) getenv('ANGEBOT')) ?: [] as $i => $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) {
        continue;
    }
    $n = $i + 1;
    $parts = preg_split('/\s+/', $line) ?: [];
    $name = angebot_name($parts[0]);
    $offer = ANGEBOTE[strtolower($parts[1] ?? '')] ?? null;
    if (count($parts) !== 2 || $offer === null) {
        $errors[] = "Zeile $n: erwartet „Repo app|webseite|kombi“, gefunden „{$line}“.";
    } elseif (!preg_match('/^[a-z0-9._-]+$/', $name)) {
        $errors[] = "Zeile $n: ungültiger Name des Repos „{$parts[0]}“.";
    } elseif (isset($list[$name])) {
        $errors[] = "Zeile $n: {$name} steht mehrfach in der Liste.";
    } else {
        $list[$name] = $offer;
    }
}
if ($errors !== []) {
    foreach ($errors as $e) {
        fwrite(STDERR, "::error::Variable KOMPANIE_ANGEBOT: $e\n");
    }
    exit(1);
}
if (isset($opts['offer'])) {
    echo $list[angebot_name((string) $opts['offer'])] ?? '';
    exit(0);
}
if (isset($opts['check'])) {
    fwrite(STDERR, count($list) . " Kompanien in KOMPANIE_ANGEBOT.\n");
    exit(0);
}
fwrite(STDERR, "Aufruf: php scripts/angebot.php --offer=Repo|--check\n");
exit(2);
