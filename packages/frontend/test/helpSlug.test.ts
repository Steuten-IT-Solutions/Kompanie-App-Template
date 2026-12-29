// Knopf „?“ (src/helpSlug.ts): jede Seite führt zu einer Hilfeseite, die es im Handbuch gibt.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';
import { helpSlug, type HelpContext } from '../src/helpSlug.ts';

const dir = new URL('../../../docs/handbuch/', import.meta.url);
const pages = new Set(readdirSync(dir).map((f) => f.replace(/\.md$/, '')));

const ALL_FEATURES = [
  'events',
  'calendar',
  'news',
  'gallery',
  'points',
  'penalties',
  'ranks',
  'titles',
  'attendance',
  'documents',
  'board',
  'polls',
  'birthdays',
  'inventory',
  'directory',
  'offices',
  'lists',
  'mail',
  'sponsors',
  'companies',
  'passive',
];
/** Admin mit allen Rechten und allen Bereichen. */
const admin: HelpContext = { boardWriter: true, can: () => true, features: Object.fromEntries(ALL_FEATURES.map((f) => [f, true])) };
const withRights = (rights: string[], features: string[] = ALL_FEATURES, extra: Partial<HelpContext> = {}): HelpContext => ({
  boardWriter: false,
  can: (c) => rights.includes(c),
  features: Object.fromEntries(features.map((f) => [f, true])),
  ...extra,
});

/** Rechte und Bereiche einer Handbuchseite aus dem Kopfbereich. */
function meta(slug: string): { rechte: string[]; einrecht: string[]; bereiche: string[] } {
  const head = readFileSync(new URL(`${slug}.md`, dir), 'utf8').split('---')[1] ?? '';
  const list = (key: string) =>
    (head.match(new RegExp(`^${key}:\\s*\\[(.*)\\]`, 'm'))?.[1] ?? '')
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean);
  return { rechte: list('rechte'), einrecht: list('einrecht'), bereiche: list('bereiche') };
}

/** Sieht die Person die Seite (wie visible() in Hilfe.tsx; Mitglieder sehen den internen Kalender)? */
function sees(slug: string, ctx: HelpContext): boolean {
  const { rechte, einrecht, bereiche } = meta(slug);
  const can = (c: string) => ctx.can(c) || (c === 'calendar' && ctx.can('member'));
  return rechte.every(can) && (einrecht.length === 0 || einrecht.some(can)) && bereiche.every((b) => !!ctx.features[b]);
}

const PATHS = [
  ['termine'],
  ['termine', 'verwalten'],
  ['termine', 'kalender'],
  ['news'],
  ['news', 'abc'],
  ['galerie'],
  ['galerie', '3'],
  ['sponsoren'],
  ['kompanien'],
  ['intern'],
  ['menue', '1'],
  ['dokumente'],
  ['dokumente', '5'],
  ['dokumente', 'verwalten'],
  ['dienstgrade'],
  ['punktekatalog'],
  ['mitglieder'],
  ['mitglieder', 'liste'],
  ['mitglieder', 'aemter'],
  ['mitglieder', 'aemter', '7'],
  ['meins'],
  ['meins', 'uebersicht'],
  ['meins', 'punkte'],
  ['meins', 'strafen'],
  ['meins', 'dienstgrad'],
  ['meins', 'anwesenheit'],
  ['meins', 'passive'],
  ['meins', 'konto'],
  ['meins', 'konto', 'signatur'],
  ['meins', 'aemter'],
  ['verwaltung'],
  ['verwaltung', 'einrichtungen'],
  ['verwaltung', 'mitglieder'],
  ['verwaltung', 'punkte'],
  ['verwaltung', 'katalog'],
  ['verwaltung', 'strafe'],
  ['verwaltung', 'dienstgrade'],
  ['verwaltung', 'befoerderungen'],
  ['verwaltung', 'titel'],
  ['verwaltung', 'aemter'],
  ['verwaltung', 'aemter', 'import'],
  ['verwaltung', 'anwesenheit'],
  ['verwaltung', 'anwesenheit', '3'],
  ['verwaltung', 'punkte', 'anwesenheit-3'],
  ['verwaltung', 'strafe', 'anwesenheit-3'],
  ['verwaltung', 'listen'],
  ['verwaltung', 'listen', '3'],
  ['verwaltung', 'mail'],
  ['verwaltung', 'mail', '3'],
  ['verwaltung', 'neu'],
  ['verwaltung', 'neu-mehrere'],
  ['verwaltung', 'import'],
  ['verwaltung', 'ehemalige'],
  ['verwaltung', 'ehemalige', 'import'],
  ['verwaltung', 'ehemalige', 'neu'],
  ['verwaltung', 'anfragen'],
  ['verwaltung', 'passive'],
  ['verwaltung', 'bericht'],
  ...['mitglied', 'ehemalige'].flatMap((base) =>
    ['uebersicht', 'konto', 'punkte', 'strafen', 'dienstgrad', 'titel', 'aemter', 'geburtstag', 'eintritt', 'austritt'].map((s) => [
      'verwaltung',
      base,
      '7',
      s,
    ]),
  ),
  ['brett'],
  ['umfragen'],
  ['umfragen', '4'],
  ['umfragen', 'verwalten'],
  ['inventar'],
  ['inventar', 'verlauf'],
  ['inventar', 'verlauf', '4'],
  ['konto'],
  ['anmelden'],
  ['registrieren'],
  ['registrieren', 'stand'],
  ['benachrichtigungen'],
  ['installieren'],
  ['einrichtung'],
  ['einstellungen'],
  ...[
    'bereiche',
    'navigation',
    'rechtliches',
    'rollen',
    'zugang',
    'aufbewahrung',
    'aenderungsprotokoll',
    'google',
    'kalender',
    'galerie',
    'news',
    'benachrichtigungen',
    'geburtstage',
    'email',
    'zustand',
    'wartung',
    'testsystem',
    'datensicherung',
    'neuerungen',
  ].map((s) => ['einstellungen', s]),
  ['hilfe', 'melden'],
];

test('Jede Seite führt Admins zu einer vorhandenen Hilfeseite, die sie sehen', () => {
  for (const p of PATHS) {
    const slug = helpSlug(p, admin);
    assert.ok(slug && pages.has(slug), `${p.join('/')} → ${slug}`);
    assert.ok(sees(slug, admin), `${p.join('/')} → ${slug} (nicht sichtbar)`);
  }
});

test('Termine: passend zu Kalender, öffentlichen Terminen und Geburtstagen', () => {
  assert.equal(helpSlug(['termine'], withRights([], ['events'])), 'termine-und-kalender');
  assert.equal(helpSlug(['termine'], withRights(['member'], ['events', 'calendar'])), 'termine-und-kalender');
  assert.equal(helpSlug(['termine'], withRights(['calendar'], ['events', 'calendar'])), 'kalender');
  assert.equal(helpSlug(['termine'], withRights(['member', 'calendar'], ['calendar'])), 'kalender');
  assert.equal(helpSlug(['termine'], withRights(['member'], ['birthdays'])), 'geburtstage');
});

test('Passive: Verwaltung und Meins → Meine Passiven', () => {
  assert.equal(helpSlug(['verwaltung', 'passive'], admin), 'passive-verwalten');
  const caretaker = withRights(['member'], ['passive']);
  assert.equal(helpSlug(['meins', 'passive'], caretaker), 'meine-passiven');
  assert.ok(sees('meine-passiven', caretaker));
  assert.ok(!sees('passive-verwalten', caretaker));
});

test('Meins: ohne Unterseite die Übersicht, sonst die Seite zur Unterseite', () => {
  const member = withRights(['member'], ['titles']);
  assert.equal(helpSlug(['meins'], member), 'meins-uebersicht');
  assert.ok(sees('meins-uebersicht', member));
  assert.equal(helpSlug(['meins', 'strafen'], withRights(['member'])), 'meine-strafen');
  // Konto unter „Meins“; ohne eigene Daten (z. B. Anwärter) ist es die einzige Unterseite.
  assert.equal(helpSlug(['meins', 'konto'], member), 'anmelden-und-konto');
  assert.equal(helpSlug(['meins', 'konto', 'signatur'], member), 'signatur', 'Sprung zur Signatur vom Brett (Issue #172)');
  assert.equal(helpSlug(['meins'], withRights(['calendar'])), 'anmelden-und-konto');
});

test('Eine eigene Seite je Bildschirm', () => {
  const cases: [string[], string][] = [
    [['news', 'abc'], 'neuigkeiten-beitrag'],
    [['galerie', '3'], 'galerie-album'],
    [['galerie', 'verwalten'], 'galerie-verwalten'],
    [['sponsoren'], 'sponsoren'],
    [['verwaltung', 'sponsoren'], 'sponsoren-verwalten'],
    [['kompanien'], 'kompanien'],
    [['verwaltung', 'kompanien'], 'kompanien-verwalten'],
    [['intern'], 'intern'],
    [['dienstgrade'], 'dienstgrade'],
    [['punktekatalog'], 'punktekatalog-ansehen'],
    [['dokumente', '5'], 'dokument-ansehen'],
    [['umfragen', '4'], 'umfrage-beantworten'],
    [['inventar', 'verlauf', '4'], 'inventar-verlauf'],
    [['anmelden'], 'anmelden'],
    [['hilfe', 'melden'], 'fehler-melden'],
    [['verwaltung'], 'verwaltung'],
    [['verwaltung', 'einrichtungen'], 'verwaltung'],
    [['verwaltung', 'mitglieder'], 'mitgliederliste'],
    [['verwaltung', 'katalog'], 'punktekatalog'],
    [['verwaltung', 'befoerderungen'], 'befoerderungen'],
    [['verwaltung', 'neu-mehrere'], 'mitglieder-mehrere-anlegen'],
    [['verwaltung', 'import'], 'mitglieder-import'],
    [['verwaltung', 'anwesenheit', '3'], 'anwesenheitsliste'],
    [['verwaltung', 'listen', '3'], 'liste-bearbeiten'],
    [['verwaltung', 'mail', '3'], 'emails'],
    [['verwaltung', 'punkte', 'anwesenheit-3'], 'punkte-vergeben'],
    [['verwaltung', 'strafe', 'anwesenheit-3'], 'strafen-verwalten'],
    [['verwaltung', 'mitglied', '7'], 'mitglied-uebersicht'],
    [['verwaltung', 'mitglied', '7', 'konto'], 'rollen-vergeben'],
    [['verwaltung', 'mitglied', '7', 'punkte'], 'mitglied-punkte'],
    [['verwaltung', 'ehemalige', '7', 'titel'], 'mitglied-titel'],
    [['verwaltung', 'ehemalige', '7'], 'ehemalige-mitglieder'],
    [['verwaltung', 'ehemalige', 'neu'], 'ehemalige-anlegen'],
    [['einstellungen', 'kalender'], 'admin-kalender'],
    [['einstellungen', 'neuerungen'], 'admin-neuerungen'],
    [['einstellungen', 'rechtliches'], 'admin-rechtliches'],
    [['einstellungen', 'zugang'], 'admin-zugang'],
    [['einstellungen', 'aufbewahrung'], 'admin-aufbewahrung'],
    [['verwaltung', 'anfragen'], 'anfragen-freigeben'],
    [['registrieren', 'bestaetigen', 'abc'], 'zugang-beantragen'],
  ];
  for (const [p, expected] of cases) assert.equal(helpSlug(p, admin), expected, p.join('/'));
});

test('Mitgliederliste und Seite eines Mitglieds: für jede Aufgabe, die sie öffnet, sichtbar', () => {
  const cases: [string, string][] = [
    ['create_users', ''],
    ['manage_former', ''],
    ['promote_users', ''],
    ['manage_points', 'points'],
    ['manage_penalties', 'penalties'],
    ['manage_ranks', 'ranks'],
    ['manage_titles', 'titles'],
    ['manage_attendance', 'attendance'],
  ];
  for (const [right, feature] of cases) {
    const ctx = withRights(['member', right], feature ? [feature] : []);
    for (const p of [
      ['verwaltung', 'mitglieder'],
      ['verwaltung', 'mitglied', '7'],
      ['verwaltung', 'mitglied', '7', 'konto'],
    ]) {
      const slug = helpSlug(p, ctx);
      assert.ok(slug && sees(slug, ctx), `${right} ${p.join('/')} → ${slug} nicht sichtbar`);
    }
  }
  // Geburtstag eines Mitglieds: Pflegeseite nur mit dem Recht dazu, sonst die Seite des Mitglieds
  assert.equal(helpSlug(['verwaltung', 'mitglied', '7', 'geburtstag'], withRights(['manage_personal'])), 'geburtstage-pflegen');
  assert.equal(
    helpSlug(['verwaltung', 'mitglied', '7', 'geburtstag'], withRights(['manage_points'], ['points', 'birthdays'])),
    'mitglied-uebersicht',
  );
  assert.equal(helpSlug(['verwaltung', 'ehemalige'], withRights(['manage_former'])), 'ehemalige-mitglieder');
  assert.equal(helpSlug(['verwaltung', 'ehemalige', 'import'], withRights(['manage_former'])), 'ehemalige-mitglieder');
  assert.equal(helpSlug(['verwaltung', 'ehemalige', 'neu'], withRights(['manage_former'])), 'ehemalige-anlegen');
});

test('Schwarzes Brett: lesen oder schreiben', () => {
  assert.equal(helpSlug(['brett'], withRights(['member'])), 'schwarzes-brett');
  assert.equal(helpSlug(['brett'], { ...withRights(['post_board']), boardWriter: true }), 'schwarzes-brett-schreiben');
});

test('Ohne passende Seite das Verzeichnis', () => {
  assert.equal(helpSlug(['hilfe'], admin), null);
  assert.equal(helpSlug(['hilfe', 'punkte-vergeben'], admin), null);
  assert.equal(helpSlug(['unbekannt'], admin), null);
});
