<?php
/**
 * Handbuch (Issue #12): eine Quelle in docs/handbuch/*.md, zwei Ausgaben.
 *
 *   php scripts/handbuch.php --check
 *       prüft Kopfbereich, Platzhalter, Verweise und ob jeder Bereich mit eigenen Rechten eine Seite hat
 *   php scripts/handbuch.php --app=packages/frontend/src/generated/handbuch.json
 *       Seiten für die Hilfe in der App (offline, passend zur Version); gefiltert wird in der App. Daneben
 *       handbuch.en.json mit den englischen Fassungen (Titel und Text je Seite), die die App nur auf Englisch lädt
 *   php scripts/handbuch.php --site=ordner [--brand=ordner mit brand.json und theme.css] [--bilder=ordner]
 *       statische Seiten für GitHub Pages der Kompanie (unter /handbuch/), mit ihren Bezeichnungen
 *
 * Seitenaufbau:
 *   ---
 *   titel: Punkte vergeben
 *   reihenfolge: 40
 *   rechte: [manage_points]       wer die Seite in der App sieht ([] = alle, auch Gäste; [member] = Mitglieder)
 *   einrecht: [create_users, …]   nur, wer mindestens eines dieser Rechte hat (optional; für Bildschirme, die
 *                                 Personen mit verschiedenen Aufgaben sehen, z. B. die Mitgliederliste der Verwaltung)
 *   bereiche: [points]            nur, wenn diese Bereiche eingeschaltet sind (optional)
 *   variante: wordpress           nur in dieser Variante (optional: wordpress oder standalone)
 *   ---
 *   Markdown: ## und ### Überschriften, Absätze, Listen (- oder 1.), **fett**, *kursiv*, `Code`,
 *   [Text](https://…), [Text](seite:name) für eine andere Handbuchseite, > Hinweis,
 *   ![Beschreibung](bild:name) als eigene Zeile für ein Bildschirmfoto (erzeugt von scripts/handbuch-bilder.sh).
 *   Platzhalter: {kompanie.name}, {bereich.events|calendar|news|gallery|points|catalog|penalties|ranks|titles|attendance|documents|board|polls|birthdays|inventory|directory|offices|lists|mail|sponsors|companies|pages|intern}, {begriff.rank},
 *   {rolle.guest|member|admin}; App und Webseite setzen die Bezeichnungen der Kompanie ein.
 *
 * Englisch (Plan „Mehrsprachigkeit“): docs/handbuch/en/<name>.md mit demselben Namen wie die deutsche Seite, im
 * Kopfbereich nur titel (Rechte, Reihenfolge, Bereiche und Variante gelten wie auf Deutsch), Text wie oben; Verweise
 * seite:… nennen die deutschen Namen. Fehlt eine Seite, zeigt die App auf Englisch die deutsche mit dem Hinweis „Nur auf
 * Deutsch verfügbar“.
 */

declare(strict_types=1);

require __DIR__ . '/markdown.php';

const CAPABILITIES = ['member', 'calendar', 'respond_calendar', 'view_intern', 'view_events', 'view_news', 'view_gallery', 'view_companies', 'view_sponsors', 'view_gallery_internal', 'view_own_points', 'view_own_penalties', 'view_own_rank', 'view_own_attendance', 'view_birthdays', 'vote_polls', 'view_directory', 'view_offices', 'view_former', 'view_documents', 'view_board', 'view_ranks', 'view_catalog', 'view_points', 'manage_points', 'view_penalties', 'manage_penalties', 'view_promotions', 'manage_ranks', 'view_titles', 'manage_titles', 'view_attendance', 'manage_attendance', 'manage_events', 'view_responses', 'manage_calendar', 'view_restricted_documents', 'manage_documents', 'view_board_history', 'post_board', 'view_poll_results', 'manage_polls', 'view_inventory', 'manage_inventory', 'view_jubilees', 'manage_jubilees', 'view_work_duties', 'manage_work_duties', 'manage_offices', 'view_lists', 'manage_lists', 'view_mail', 'send_mail', 'manage_sponsors', 'view_company_members', 'manage_companies', 'submit_gallery', 'view_submissions', 'review_gallery', 'manage_gallery', 'manage_pages', 'manage_website', 'manage_news', 'view_personal', 'manage_personal', 'view_accounts', 'create_users', 'manage_former', 'view_passive', 'manage_passive', 'promote_users', 'view_reports', 'review_reports', 'view_activity', 'view_changes', 'manage_settings'];
/** Schreibrecht => Leserecht, das es voraussetzt (wie Capability::READ_OF im Kern): Wer schreibt, sieht auch. */
const READ_OF = ['manage_personal' => 'view_personal', 'manage_points' => 'view_points', 'manage_penalties' => 'view_penalties', 'manage_ranks' => 'view_promotions', 'manage_titles' => 'view_titles', 'manage_attendance' => 'view_attendance', 'manage_calendar' => 'view_responses', 'manage_inventory' => 'view_inventory', 'manage_jubilees' => 'view_jubilees', 'manage_work_duties' => 'view_work_duties', 'manage_lists' => 'view_lists', 'send_mail' => 'view_mail', 'manage_passive' => 'view_passive', 'review_gallery' => 'view_submissions', 'review_reports' => 'view_reports', 'create_users' => 'view_accounts', 'promote_users' => 'view_accounts', 'manage_documents' => 'view_restricted_documents', 'manage_polls' => 'view_poll_results', 'post_board' => 'view_board_history', 'manage_companies' => 'view_company_members'];
/** Wie Roles::PUBLIC_DEFAULTS mit ADDED_VIEW, CANDIDATE_DEFAULTS und MEMBER_DEFAULTS im Kern (Gast, Anwärter, Mitglied anfangs). */
const PUBLIC_DEFAULTS = ['view_events', 'view_news', 'view_gallery', 'view_directory', 'view_offices', 'view_former', 'view_companies', 'view_sponsors'];
const CANDIDATE_DEFAULTS = ['calendar', 'respond_calendar', 'view_board'];
const MEMBER_DEFAULTS = ['member', 'calendar', 'respond_calendar', 'view_intern', 'view_gallery_internal', 'view_own_points', 'view_own_penalties', 'view_own_rank', 'view_own_attendance', 'view_birthdays', 'vote_polls', 'view_documents', 'view_board', 'view_ranks', 'view_catalog'];
const FEATURES = ['events', 'calendar', 'news', 'gallery', 'points', 'penalties', 'ranks', 'titles', 'attendance', 'documents', 'board', 'polls', 'birthdays', 'inventory', 'directory', 'offices', 'lists', 'mail', 'sponsors', 'companies', 'pages', 'website', 'passive', 'work_duties'];
/** Bereiche mit eigenen Rechten: Jeder braucht eine Handbuchseite (siehe Domain\Features, Feld role). */
const FEATURES_WITH_ROLE = ['events' => 'manage_events', 'calendar' => 'manage_calendar', 'points' => 'manage_points', 'penalties' => 'manage_penalties', 'ranks' => 'manage_ranks', 'titles' => 'manage_titles', 'attendance' => 'manage_attendance', 'documents' => 'manage_documents', 'board' => 'post_board', 'polls' => 'manage_polls', 'inventory' => 'manage_inventory', 'offices' => 'manage_offices', 'lists' => 'manage_lists', 'mail' => 'send_mail', 'sponsors' => 'manage_sponsors', 'companies' => 'manage_companies', 'gallery' => 'review_gallery', 'pages' => 'manage_pages', 'website' => 'manage_website', 'passive' => 'manage_passive', 'work_duties' => 'manage_work_duties'];
/** Bereiche, die andere voraussetzen (wie Domain\Features, Feld requires): Ist der erste an, sind es auch diese. */
const FEATURE_REQUIRES = ['polls' => ['board'], 'website' => ['pages']];
/** Rechte ohne eigenen Bereich, die eine Rolle bekommen kann: Auch dafür braucht es eine Seite. */
const RIGHTS_WITH_PAGE = ['create_users', 'manage_former', 'promote_users', 'review_reports', 'view_changes'];
const PLACEHOLDERS = ['kompanie.name', 'bereich.events', 'bereich.calendar', 'bereich.news', 'bereich.gallery', 'bereich.points', 'bereich.penalties', 'bereich.ranks', 'bereich.titles', 'bereich.attendance', 'bereich.documents', 'bereich.board', 'bereich.polls', 'bereich.birthdays', 'bereich.inventory', 'bereich.directory', 'bereich.offices', 'bereich.lists', 'bereich.mail', 'bereich.sponsors', 'bereich.companies', 'bereich.pages', 'bereich.catalog', 'bereich.intern', 'begriff.rank', 'rolle.guest', 'rolle.member', 'rolle.admin'];
const DEFAULT_LABELS = [
    'kompanie.name' => 'Kompanie',
    'bereich.events' => 'Termine', 'bereich.calendar' => 'Kalender', 'bereich.news' => 'News', 'bereich.gallery' => 'Galerie',
    'bereich.points' => 'Punkte', 'bereich.penalties' => 'Strafen', 'bereich.ranks' => 'Dienstgrade', 'bereich.titles' => 'Titel', 'bereich.attendance' => 'Anwesenheit', 'bereich.documents' => 'Dokumente', 'bereich.board' => 'Schwarzes Brett', 'bereich.polls' => 'Umfragen', 'bereich.birthdays' => 'Geburtstage', 'bereich.inventory' => 'Inventar', 'bereich.directory' => 'Mitglieder', 'bereich.offices' => 'Ämter', 'bereich.lists' => 'Listen', 'bereich.mail' => 'E-Mails', 'bereich.sponsors' => 'Sponsoren', 'bereich.companies' => 'Kompanien', 'bereich.pages' => 'Seiten', 'bereich.catalog' => 'Punktekatalog', 'bereich.intern' => 'Intern', 'begriff.rank' => 'Dienstgrad',
    'rolle.guest' => 'Gast', 'rolle.member' => 'Mitglied', 'rolle.admin' => 'Admin',
];

$root = dirname(__DIR__);
$opt = getopt('', ['check', 'app:', 'site:', 'brand::', 'bilder::', 'src::']);
$src = (string) ($opt['src'] ?? $root . '/docs/handbuch');

/** @return array{0: array<string, mixed>, 1: string[]} Seiten nach Name, Fehler */
function load(string $dir): array
{
    $pages = [];
    $errors = [];
    foreach (glob($dir . '/*.md') ?: [] as $file) {
        $slug = basename($file, '.md');
        if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
            $errors[] = "$slug.md: Dateiname nur mit a–z, 0–9 und -";
            continue;
        }
        $text = str_replace("\r\n", "\n", (string) file_get_contents($file));
        if (!preg_match('/^---\n(.*?)\n---\n(.*)$/s', $text, $m)) {
            $errors[] = "$slug.md: Kopfbereich (--- … ---) fehlt";
            continue;
        }
        $meta = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^([a-z]+):\s*(.*)$/', $line, $kv)) {
                $errors[] = "$slug.md: unlesbare Zeile im Kopfbereich: $line";
                continue;
            }
            $v = trim($kv[2]);
            // "…" erlaubt Titel, die mit { beginnen
            if (preg_match('/^"(.*)"$/', $v, $q)) {
                $v = $q[1];
            }
            $meta[$kv[1]] = preg_match('/^\[(.*)\]$/', $v, $l) ? array_values(array_filter(array_map('trim', explode(',', $l[1])), 'strlen')) : $v;
        }
        foreach (['titel', 'reihenfolge', 'rechte'] as $required) {
            if (!array_key_exists($required, $meta)) {
                $errors[] = "$slug.md: „{$required}“ fehlt im Kopfbereich";
            }
        }
        // Ohne [ ] wäre es ein Text und die Seite stünde für alle offen: lieber als Fehler melden.
        foreach (['rechte', 'einrecht', 'bereiche'] as $listKey) {
            if (array_key_exists($listKey, $meta) && !is_array($meta[$listKey])) {
                $errors[] = "$slug.md: „{$listKey}“ muss eine Liste in [ ] sein, z. B. {$listKey}: [member]";
            }
        }
        $rechte = is_array($meta['rechte'] ?? null) ? $meta['rechte'] : [];
        $einrecht = is_array($meta['einrecht'] ?? null) ? $meta['einrecht'] : [];
        $bereiche = is_array($meta['bereiche'] ?? null) ? $meta['bereiche'] : [];
        foreach (array_unique(array_diff([...$rechte, ...$einrecht], CAPABILITIES)) as $c) {
            $errors[] = "$slug.md: unbekanntes Recht „{$c}“";
        }
        foreach (array_diff($bereiche, FEATURES) as $f) {
            $errors[] = "$slug.md: unbekannter Bereich „{$f}“";
        }
        $variante = (string) ($meta['variante'] ?? '');
        if ($variante !== '' && !in_array($variante, ['wordpress', 'standalone'], true)) {
            $errors[] = "$slug.md: variante nur wordpress oder standalone";
        }
        // Bilder nur als eigene Zeile mit Beschreibung und gültigem Namen (sonst stünde der Verweis als Text da).
        preg_match_all('/bild:/', $m[2], $refs);
        preg_match_all('/^!\[[^\]]+\]\(bild:[a-z0-9-]+\)$/m', $m[2], $okImages);
        if (count($refs[0]) !== count($okImages[0])) {
            $errors[] = "$slug.md: Bild nur als eigene Zeile ![Beschreibung](bild:name), Name nur mit a–z, 0–9 und -";
        }
        preg_match_all('/\{([a-z]+\.[a-z]+)\}/', $m[2] . ' ' . (string) ($meta['titel'] ?? ''), $ph);
        foreach (array_diff(array_unique($ph[1]), PLACEHOLDERS) as $p) {
            $errors[] = "$slug.md: unbekannter Platzhalter {{$p}}";
        }
        $pages[$slug] = [
            'slug' => $slug,
            'titel' => (string) ($meta['titel'] ?? $slug),
            'reihenfolge' => (int) ($meta['reihenfolge'] ?? 0),
            'rechte' => $rechte,
            'einrecht' => $einrecht,
            'bereiche' => $bereiche,
            'variante' => $variante,
            'markdown' => $m[2],
        ];
    }
    uasort($pages, static fn (array $a, array $b): int => [$a['reihenfolge'], $a['slug']] <=> [$b['reihenfolge'], $b['slug']]);
    foreach ($pages as $slug => $p) {
        // Jeder Verweis seite:… muss ein gültiger Seitenname sein (sonst entstünde ein toter oder fremder Link).
        preg_match_all('/\]\(seite:([^)]*)\)/', $p['markdown'], $all);
        foreach ($all[1] as $target) {
            if (!preg_match('/^[a-z0-9-]+$/', $target)) {
                $errors[] = "$slug.md: ungültiger Verweis seite:{$target}";
            }
        }
        preg_match_all('/\]\(seite:([a-z0-9-]+)\)/', $p['markdown'], $links);
        foreach ($links[1] as $target) {
            if (!isset($pages[$target])) {
                $errors[] = "$slug.md: Verweis auf fehlende Seite „{$target}“";
            } elseif (!reachable($p, $pages[$target])) {
                $errors[] = "$slug.md: Verweis auf „{$target}“, die nicht jeder sieht, der diese Seite sieht (Rechte, Bereiche oder Variante)";
            }
        }
    }
    foreach (RIGHTS_WITH_PAGE as $cap) {
        if (!array_filter($pages, static fn (array $p): bool => $p['rechte'] === [$cap] || ($p['rechte'] === [] && in_array($cap, $p['einrecht'], true)))) {
            $errors[] = "Für das Recht „{$cap}“ fehlt eine eigene Handbuchseite (rechte: [{$cap}] oder einrecht mit {$cap})";
        }
    }
    foreach (FEATURES_WITH_ROLE as $feature => $cap) {
        if (!array_filter($pages, static fn (array $p): bool => in_array($feature, $p['bereiche'], true) && (in_array($cap, $p['rechte'], true) || in_array($cap, $p['einrecht'], true)))) {
            $errors[] = "Bereich „{$feature}“ hat eigene Rechte ($cap), aber keine Handbuchseite dafür";
        }
    }
    return [$pages, $errors];
}

/**
 * Englische Fassungen (docs/handbuch/en): nur Seiten, die es auf Deutsch gibt, Kopfbereich nur mit titel; Verweise,
 * Platzhalter und Bilder wie auf Deutsch geprüft. Verweise gelten zwischen den Seiten wie auf Deutsch (gleiche Rechte).
 *
 * @param array<string, array<string, mixed>> $pages deutsche Seiten
 * @return array{0: array<string, array{titel: string, markdown: string}>, 1: string[]}
 */
function loadTranslations(string $dir, array $pages): array
{
    $out = [];
    $errors = [];
    foreach (glob($dir . '/*.md') ?: [] as $file) {
        $slug = basename($file, '.md');
        $name = 'en/' . $slug . '.md';
        if (!isset($pages[$slug])) {
            $errors[] = "$name: Eine deutsche Seite „{$slug}“ gibt es nicht (gleicher Dateiname wie auf Deutsch)";
            continue;
        }
        $text = str_replace("\r\n", "\n", (string) file_get_contents($file));
        if (!preg_match('/^---\ntitel:[ \t]*([^\n]*)\n---\n(.*)$/s', $text, $m)) {
            $errors[] = "$name: Kopfbereich nur mit titel (--- titel: … ---)";
            continue;
        }
        $titel = trim($m[1]);
        if (preg_match('/^"(.*)"$/', $titel, $q)) {
            $titel = $q[1];
        }
        if ($titel === '') {
            $errors[] = "$name: „titel“ ist leer";
        }
        preg_match_all('/bild:/', $m[2], $refs);
        preg_match_all('/^!\[[^\]]+\]\(bild:[a-z0-9-]+\)$/m', $m[2], $okImages);
        if (count($refs[0]) !== count($okImages[0])) {
            $errors[] = "$name: Bild nur als eigene Zeile ![Beschreibung](bild:name), Name nur mit a–z, 0–9 und -";
        }
        preg_match_all('/\{([a-z]+\.[a-z]+)\}/', $m[2] . ' ' . $titel, $ph);
        foreach (array_diff(array_unique($ph[1]), PLACEHOLDERS) as $p) {
            $errors[] = "$name: unbekannter Platzhalter {{$p}}";
        }
        preg_match_all('/\]\(seite:([^)]*)\)/', $m[2], $all);
        foreach ($all[1] as $target) {
            if (!preg_match('/^[a-z0-9-]+$/', $target)) {
                $errors[] = "$name: ungültiger Verweis seite:{$target}";
            } elseif (!isset($pages[$target])) {
                $errors[] = "$name: Verweis auf fehlende Seite „{$target}“";
            } elseif (!reachable($pages[$slug], $pages[$target])) {
                $errors[] = "$name: Verweis auf „{$target}“, die nicht jeder sieht, der diese Seite sieht (Rechte, Bereiche oder Variante)";
            }
        }
        $out[$slug] = ['titel' => $titel, 'markdown' => $m[2]];
    }
    return [$out, $errors];
}

/**
 * Sieht jeder, der $from sieht, auch $to? Admins (manage_settings) haben alle Rechte. Bereiche und
 * Variante des Ziels dürfen nicht enger sein; vorausgesetzte Bereiche (FEATURE_REQUIRES) zählen als eingeschaltet.
 * Von „einrecht“ der Quelle hat die Person nur irgendeines: Das Ziel braucht dann eines davon in seinem „einrecht“.
 */
function reachable(array $from, array $to): bool
{
    $admin = in_array('manage_settings', $from['rechte'], true);
    $held = $admin ? CAPABILITIES : $from['rechte'];
    foreach ($held as $c) {
        if (isset(READ_OF[$c])) {
            $held[] = READ_OF[$c];
        }
    }
    // Wer die Seite sieht, wie anfangs eingerichtet (Roles im Kern; jede Rolle lässt sich enger stellen, für Verweise
    // zählt der Anfang): Das Öffentliche sieht jeder, Anwärter dazu Kalender und Brett, wer mehr braucht, ist Mitglied.
    if (array_diff($held, [...PUBLIC_DEFAULTS, ...CANDIDATE_DEFAULTS]) !== []) {
        $held = [...$held, ...MEMBER_DEFAULTS];
    } elseif (array_intersect($held, CANDIDATE_DEFAULTS) !== []) {
        $held = [...$held, ...CANDIDATE_DEFAULTS];
    }
    $held = [...$held, ...PUBLIC_DEFAULTS];
    $features = $from['bereiche'];
    foreach ($from['bereiche'] as $f) {
        $features = [...$features, ...(FEATURE_REQUIRES[$f] ?? [])];
    }
    $oneOf = $to['einrecht'] === [] || $admin || array_intersect($to['einrecht'], $held) !== []
        || ($from['einrecht'] !== [] && array_diff($from['einrecht'], $to['einrecht']) === []);
    return array_diff($to['rechte'], $held) === []
        && $oneOf
        && array_diff($to['bereiche'], $features) === []
        && ($to['variante'] === '' || $to['variante'] === $from['variante']);
}

/** Gruppe für die Übersicht. */
function group(array $page): string
{
    $r = $page['rechte'];
    // Rechte zum Sehen: wie anfangs eingerichtet für alle (das Öffentliche) bzw. für Mitglieder.
    $public = static fn (array $caps): bool => array_diff($caps, PUBLIC_DEFAULTS) === [];
    $view = static fn (array $caps): bool => array_diff($caps, [...PUBLIC_DEFAULTS, ...CANDIDATE_DEFAULTS, ...MEMBER_DEFAULTS]) === [];
    return match (true) {
        $r === [] && $page['einrecht'] !== [] && !$view($page['einrecht']) => 'Für Aufgaben in der Verwaltung',
        $public($r) => 'Für alle',
        in_array('manage_settings', $r, true) => 'Für Admins',
        $view($r) => 'Für Mitglieder',
        default => 'Für Aufgaben in der Verwaltung',
    };
}

[$pages, $errors] = load($src);
[$english, $enErrors] = loadTranslations($src . '/en', $pages);
$errors = [...$errors, ...$enErrors];

if (isset($opt['check'])) {
    if ($errors) {
        fwrite(STDERR, "Handbuch:\n  - " . implode("\n  - ", $errors) . "\n");
        exit(1);
    }
    echo 'Handbuch: ' . count($pages) . ' Seiten (auf Englisch ' . count($english) . "), keine Fehler.\n";
    exit(0);
}
if ($errors) {
    fwrite(STDERR, "Handbuch fehlerhaft (php scripts/handbuch.php --check):\n  - " . implode("\n  - ", $errors) . "\n");
    exit(1);
}

if (isset($opt['app'])) {
    $out = [];
    foreach ($pages as $p) {
        $out[] = [
            'slug' => $p['slug'],
            'titel' => $p['titel'],
            'gruppe' => group($p),
            'rechte' => $p['rechte'],
            'einrecht' => $p['einrecht'],
            'bereiche' => $p['bereiche'],
            'variante' => $p['variante'] === '' ? null : $p['variante'],
            // Bilder: Die App setzt die Adresse ihres Ordners ein (src="bild:name", views/Hilfe.tsx).
            'html' => kompanie_markdown($p['markdown'], static fn (string $s): string => '#/hilfe/' . $s, static fn (string $n): string => 'bild:' . $n),
        ];
    }
    $file = (string) $opt['app'];
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, json_encode(['seiten' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    echo 'Handbuch für die App: ' . count($out) . " Seiten → $file\n";
    // Englische Fassungen daneben (handbuch.en.json): Name der Seite => Titel und Text; die App lädt sie nur auf Englisch.
    $en = [];
    foreach ($english as $slug => $p) {
        $en[$slug] = [
            'titel' => $p['titel'],
            'html' => kompanie_markdown($p['markdown'], static fn (string $s): string => '#/hilfe/' . $s, static fn (string $n): string => 'bild:' . $n),
        ];
    }
    $enFile = (string) preg_replace('/\.json$/', '', $file) . '.en.json';
    file_put_contents($enFile, json_encode(['seiten' => (object) $en], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    echo 'Handbuch auf Englisch: ' . count($en) . " Seiten → $enFile\n";
}

if (isset($opt['site'])) {
    $dir = rtrim((string) $opt['site'], '/');
    $brandDir = (string) ($opt['brand'] ?? '');
    $labels = DEFAULT_LABELS;
    $theme = '';
    if ($brandDir !== '' && is_file($brandDir . '/brand.json')) {
        $brand = json_decode((string) file_get_contents($brandDir . '/brand.json'), true);
        if (is_array($brand)) {
            $labels['kompanie.name'] = (string) ($brand['name'] ?? $labels['kompanie.name']);
            foreach ((array) ($brand['labels']['sections'] ?? []) as $k => $v) {
                if (isset($labels['bereich.' . $k]) && is_string($v)) {
                    $labels['bereich.' . $k] = $v;
                }
            }
            if (is_string($brand['labels']['rank'] ?? null)) {
                $labels['begriff.rank'] = $brand['labels']['rank'];
            }
            foreach ((array) ($brand['labels']['roles'] ?? []) as $k => $v) {
                if (isset($labels['rolle.' . $k]) && is_string($v)) {
                    $labels['rolle.' . $k] = $v;
                }
            }
        }
        // theme.css hat download-page.php schon streng geprüft; hier nur die gleichen Zeilen übernehmen.
        $theme = is_file($brandDir . '/theme.css') ? (string) file_get_contents($brandDir . '/theme.css') : '';
        foreach (explode("\n", $theme) as $line) {
            if (!preg_match('~^\s*(|/\*[^*<>]*\*/|:root \{|@media \(prefers-color-scheme: dark\) \{|\}|color-scheme: (light|dark);|--[a-z0-9-]{1,40}: (#[0-9a-fA-F]{3,8}|[A-Za-z0-9 ,\'-]{1,200});)\s*$~', $line)) {
                fwrite(STDERR, "Fehler: theme.css enthält Unerwartetes.\n");
                exit(1);
            }
        }
    }
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Bezeichnungen nach dem Maskieren einsetzen (selbst maskiert).
    $fill = static function (string $html) use ($labels, $h): string {
        return (string) preg_replace_callback('/\{([a-z]+\.[a-z]+)\}/', static fn (array $m): string => isset($labels[$m[1]]) ? $h($labels[$m[1]]) : $m[0], $html);
    };
    $name = $h($labels['kompanie.name']);
    $layout = static function (string $title, string $body) use ($theme, $name, $h): string {
        $t = $h($title);
        return <<<HTML
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$t} – Handbuch der App der {$name}</title>
<link rel="icon" type="image/png" href="../favicon.png">
<style>
{$theme}
* { box-sizing: border-box; }
body { margin: 0; font: 17px/1.6 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: var(--bg, #f4f5f2); color: var(--ink, #1c2321); }
header { background: var(--primary, #2f5d8a); color: var(--on-primary, #fff); border-bottom: 4px solid var(--accent, #d9a441); }
header .wrap { display: flex; gap: 14px; align-items: center; padding-top: 16px; padding-bottom: 16px; }
header img { width: 48px; height: 48px; object-fit: contain; }
header a { color: inherit; text-decoration: none; font-weight: 700; }
.wrap { max-width: 760px; margin: 0 auto; padding: 0 16px; }
main { padding: 24px 0 40px; }
h1 { font-family: var(--font-head, inherit); font-size: 1.7rem; line-height: 1.2; margin: 0 0 14px; }
h2 { font-family: var(--font-head, inherit); font-size: 1.25rem; margin: 26px 0 8px; color: var(--primary-text, inherit); }
h3 { font-size: 1.05rem; margin: 20px 0 6px; }
a { color: var(--primary-text, #2f5d8a); }
code { background: var(--line, #e3e6e1); padding: 1px 6px; border-radius: 5px; font-size: 0.9em; overflow-wrap: anywhere; }
.hinweis { background: var(--card, #fff); border-left: 4px solid var(--accent, #d9a441); padding: 10px 14px; border-radius: 6px; }
.gruppe { margin-top: 26px; }
.hilfe-bild { margin: 16px 0; text-align: center; }
.hilfe-bild img { max-width: min(100%, 360px); height: auto; border: 1px solid var(--line, #e3e6e1); border-radius: 12px; box-shadow: 0 2px 10px rgba(0, 0, 0, 0.12); }
.hilfe-bild figcaption { color: var(--muted, #5b6560); font-size: 0.85rem; margin-top: 6px; }
.gruppe ul { padding-left: 1.2em; }
.wenn { color: var(--muted, #5b6560); font-size: 0.9rem; }
footer { color: var(--muted, #5b6560); font-size: 0.85rem; padding-bottom: 32px; }
</style>
</head>
<body>
<header><div class="wrap"><img src="../logo.png" alt=""><a href="index.html">Handbuch der App der {$name}</a></div></header>
<main class="wrap">
{$body}
</main>
<footer class="wrap">Dieses Handbuch beschreibt alle Bereiche der App. Welche eure Kompanie nutzt, legt ihr Admin fest. <a href="../index.html">Zur Download-Seite</a></footer>
</body>
</html>
HTML;
    };
    @mkdir($dir, 0775, true);
    foreach (glob($dir . '/*.html') ?: [] as $old) {
        unlink($old);
    }
    // Bildschirmfotos (scripts/handbuch-bilder.sh) nach bilder/; ohne --bilder bleiben die vorhandenen (z. B. beim
    // Freigeben einer Version). Ohne Foto entfällt das Bild auf der Seite.
    @mkdir($dir . '/bilder', 0775, true);
    $imageDir = (string) ($opt['bilder'] ?? '');
    if ($imageDir !== '') {
        foreach (glob($dir . '/bilder/*.jpg') ?: [] as $old) {
            unlink($old);
        }
        foreach (glob($imageDir . '/*.jpg') ?: [] as $file) {
            if (preg_match('/^[a-z0-9-]+\.jpg$/', basename($file)) && !is_link($file)) {
                copy($file, $dir . '/bilder/' . basename($file));
            }
        }
    }
    $siteImage = static fn (string $n): ?string => is_file("$dir/bilder/$n.jpg") ? "bilder/$n.jpg" : null;
    $featureNames = static fn (array $b): string => implode(', ', array_map(static fn (string $f): string => $labels['bereich.' . $f] ?? $f, $b));
    $groups = [];
    foreach ($pages as $p) {
        $note = [];
        if ($p['bereiche']) {
            $note[] = 'nur, wenn ' . $featureNames($p['bereiche']) . ' eingeschaltet ' . (count($p['bereiche']) > 1 ? 'sind' : 'ist');
        }
        if ($p['variante'] !== '') {
            $note[] = $p['variante'] === 'wordpress' ? 'nur mit WordPress' : 'nur ohne WordPress';
        }
        $wenn = $note ? '<p class="wenn">' . $h(ucfirst(implode('; ', $note))) . '.</p>' : '';
        $body = '<h1>' . $fill($h($p['titel'])) . '</h1>' . $wenn . $fill(kompanie_markdown($p['markdown'], static fn (string $s): string => $s . '.html', $siteImage));
        $title = strtr($p['titel'], array_combine(array_map(static fn (string $k): string => '{' . $k . '}', array_keys($labels)), $labels));
        file_put_contents("$dir/{$p['slug']}.html", $layout($title, $body));
        $groups[group($p)][] = '<li><a href="' . $h($p['slug']) . '.html">' . $fill($h($p['titel'])) . '</a>' . ($note ? ' <span class="wenn">(' . $h(implode('; ', $note)) . ')</span>' : '') . '</li>';
    }
    $index = '<h1>Handbuch</h1><p>Hilfe zur App der ' . $name . ': für alle, für Mitglieder, für Aufgaben in der Verwaltung und für Admins. In der App findest du dieselben Seiten hinter dem „?“ oben rechts, passend zu deinen Rechten.</p>';
    foreach (['Für alle', 'Für Mitglieder', 'Für Aufgaben in der Verwaltung', 'Für Admins'] as $g) {
        if (isset($groups[$g])) {
            $index .= '<section class="gruppe"><h2>' . $h($g) . '</h2><ul>' . implode('', $groups[$g]) . '</ul></section>';
        }
    }
    file_put_contents("$dir/index.html", $layout('Übersicht', $index));
    echo 'Handbuch-Webseite: ' . count($pages) . " Seiten → $dir/\n";
}
