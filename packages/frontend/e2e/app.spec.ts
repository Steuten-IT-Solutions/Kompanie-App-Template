import { createHmac } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { devices, expect, test as base, type Browser, type Locator, type Page, type Request } from '@playwright/test';
import { strToU8, zipSync } from 'fflate';
import { askCancel, askOk, autoAsk } from './ask';
import { quietPushHint } from './pushHintQuiet';

// Jeder Test: Fenster „Nichts mehr verpassen“ als iPhone ausblenden (pushHintQuiet.ts).
/** Eigene Seite in einem neuen Browser-Kontext (zweite Person), ebenfalls ohne das Fenster. */
async function quietPage(browser: Browser): Promise<Page> {
  const p = await browser.newPage();
  await quietPushHint(p);
  return p;
}

const test = base.extend({
  context: async ({ context }, use) => {
    await quietPushHint(context);
    await use(context);
  },
});

// E2E-Tests gegen eine Test-Instanz mit der Beispielkonfiguration (config/kompanie.example.json):
// Der Bereich Strafen heißt dort „Kasse“. Die Testdaten legen die eigene Rolle „Spieß“ an (Punkte, Kasse, Termine). Die App liegt unter /app/.
// - WordPress-Plugin (Standard): scripts/setup-test-wp.sh, Anmeldung über wp-login.php
// - eigenständige Version (KOMPANIE_VARIANT=standalone): tests/standalone/e2e-router.php,
//   Anmeldung über das Formular in der App

const PASSWORD = process.env.KOMPANIE_TEST_PASSWORD ?? 'test1234';
const ADMIN_PASSWORD = process.env.KOMPANIE_ADMIN_PASSWORD ?? 'admin';
const SHOTS = process.env.KOMPANIE_SCREENSHOT_DIR;
/** Tab für Punkte und Strafen */
const MANAGER = 'Verwaltung';

/** Bereiche, die unter „Einrichtungen“ stehen, sobald es davon mindestens zwei gibt. */
const SETUP = ['Punktekatalog', 'Dienstgrade', 'Titel', 'Ämter', 'Kompanien', 'Sponsoren', 'Seiten'];

/** Startseite der Verwaltung (Tab unten) öffnen und dort den Knopf eines Bereichs wählen (ggf. über „Einrichtungen“). */
async function adminMenu(page: Page, name: string) {
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  const tiles = page.locator('.admin-tiles');
  const setup = tiles.getByRole('button', { name: 'Einrichtungen', exact: true });
  await tiles.waitFor();
  if (SETUP.includes(name) && (await setup.count()) > 0) await setup.click();
  await tiles.getByRole('button', { name, exact: true }).click();
}

/**
 * Einstellungen → Sprachen → Übersetzungen: einen Namen auf Englisch eintragen ('' löscht ihn) und speichern. Erwartet
 * eine eingeschaltete englische Sprache. $source ist der Name der Basissprache (links in der Zeile).
 */
/** Abschnitt einer Art unter Übersetzungen aufklappen (bleibt offen, wenn er es schon ist). */
async function openTranslationGroup(card: Locator, group: string) {
  const details = card.locator('details.translation-group', {
    has: card.page().locator('summary .row-title').getByText(group, { exact: true }),
  });
  if (!(await details.evaluate((d: HTMLDetailsElement) => d.open))) await details.locator('summary').click();
}

async function translateName(page: Page, group: string, source: string, text: string) {
  await page.goto('/app/#/einstellungen/sprachen');
  const card = page.locator('#einstellungen-uebersetzungen');
  await openTranslationGroup(card, group);
  const field = card.getByLabel(`${source} auf English`, { exact: true });
  await field.fill(text);
  await card.getByRole('button', { name: /^Speichern/ }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  return field;
}

/**
 * Einstellungen → Sprachen → Übersetzungen: Felder von Inhalten auf Englisch eintragen und einmal speichern. $fields:
 * Teil der Beschriftung („Titel von „…““) => Text.
 */
async function translateContent(page: Page, group: string, fields: Record<string, string>) {
  await openLanguages(page);
  const card = page.locator('#einstellungen-uebersetzungen');
  await openTranslationGroup(card, group);
  for (const [label, text] of Object.entries(fields)) await card.getByLabel(label).fill(text);
  await card.getByRole('button', { name: /^Speichern/ }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  return card;
}

/** Einstellungen → Sprachen öffnen; ist sie schon offen, neu laden (dieselbe Adresse noch einmal öffnen hieße „Zurück“). */
async function openLanguages(page: Page) {
  if (page.url().endsWith('#/einstellungen/sprachen')) await page.reload();
  else await page.goto('/app/#/einstellungen/sprachen');
}

/** „Intern“ (Tab unten) öffnen und dort den Knopf eines Bereichs wählen (Mitglieder oder Dokumente). */
async function internMenu(page: Page, name: string) {
  await page.locator('.tabbar').getByRole('button', { name: 'Intern' }).click();
  await page.getByRole('navigation', { name: 'Intern' }).getByRole('button', { name, exact: true }).click();
}

/** Bereich unter „Meins“ wählen (Tabs mit Symbolen). */
async function meinsMenu(page: Page, name: string) {
  const tab = page.locator('.meins-menu').getByRole('button', { name, exact: true });
  await tab.click();
  await expect(tab).toHaveAttribute('aria-current', 'page');
}

/** Konto öffnen: „Meins“ und dort „Konto“ (ohne eigene Daten unter „Meins“ steht das Konto gleich da). */
async function openKonto(page: Page) {
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Meins');
  const menu = page.locator('.meins-menu');
  const logout = page.getByRole('button', { name: 'Abmelden' });
  await expect(menu.or(logout)).toBeVisible();
  if (await menu.count()) await meinsMenu(page, 'Konto');
  await expect(logout).toBeVisible();
}

/** Auf der Konto-Seite einen Bereich aufklappen (alle beginnen eingeklappt); bleibt offen, wenn er es schon ist. */
async function kontoBereich(page: Page, name: string) {
  const toggle = page.locator('.account-fold > h3').getByRole('button', { name, exact: true });
  if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
}

/** Auf der Seite eines Mitglieds in der Verwaltung „Konto und Rolle“ aufklappen (ganz unten). */
async function memberAccount(page: Page) {
  const toggle = page.locator('.member-account .fold-toggle');
  if ((await toggle.getAttribute('aria-expanded')) === 'false') await toggle.click();
}
/** Auf der Seite eines Mitglieds die Kachel „Offen“ antippen: Fenster mit Formular und Einträgen der Kasse. */
async function memberPenalties(page: Page) {
  await page.locator('.member-stats .stat-button', { hasText: 'Offen' }).click();
  await expect(page.getByRole('dialog', { name: 'Kasse' })).toBeVisible();
}
/** Zählt beantwortete Aufrufe zum Speichern einer Reihenfolge (PUT …/order), um vor dem Neuladen darauf zu warten. */
function countOrderSaves(page: Page, path: string) {
  let n = 0;
  page.on('response', (r) => {
    if (r.request().method() === 'PUT' && decodeURIComponent(r.url()).includes(path)) n++;
  });
  return () => n;
}
/**
 * Rechte im Formular einer Rolle (Gruppen zum Ein- und Ausklappen, rightsTree.tsx): alle Gruppen aufklappen und genau die
 * Rechte anhaken, deren Beschriftung zu einem der Muster passt; gesperrte bleiben.
 */
async function chooseRights(scope: Locator, keep: RegExp[]) {
  const open = scope.getByRole('button', { name: 'Alle aufklappen' });
  if (await open.count()) await open.click();
  const labels = scope.locator('.rights-group-body label');
  for (let i = 0; i < (await labels.count()); i++) {
    const label = labels.nth(i);
    const box = label.locator('input');
    if (await box.isDisabled()) continue;
    const text = (await label.innerText()).trim();
    await box.setChecked(keep.some((k) => k.test(text)));
  }
}
/** Anwärter: interner Kalender und das Brett, dazu das Öffentliche (wie Roles::CANDIDATE_DEFAULTS im Kern). */
const CANDIDATE_RIGHTS = [
  /^Öffentliche Termine$/,
  /^News$/,
  /: öffentliche Alben$/,
  /^Interner Kalender$/,
  /^Mitglieder$/,
  /^Ämter$/,
  /^Ehemalige$/,
  /^Schwarzes Brett lesen$/,
];

/** Rolle der Testperson „verwalter“ (tests/standalone/e2e-setup.php, scripts/setup-test-wp.sh) */
const SPIESS = 'Spieß';
const STANDALONE = process.env.KOMPANIE_VARIANT === 'standalone';

/** Anmeldeformular: wp-login.php bzw. das Formular der App. */
async function fillLogin(page: Page, user: string, password: string) {
  if (STANDALONE) {
    await expect(page).toHaveURL(/#\/anmelden$/);
    await page.getByLabel('Benutzername').fill(user);
    await page.getByLabel('Passwort').fill(password);
    await page.locator('form.login').getByRole('button', { name: 'Anmelden' }).click();
  } else {
    await expect(page).toHaveURL(/wp-login\.php/);
    // wp-login.php setzt kurz nach dem Laden den Fokus ins Benutzerfeld; danach prüfen, ob beide Werte stimmen.
    await expect(async () => {
      await page.fill('#user_login', user);
      await page.fill('#user_pass', password);
      await expect(page.locator('#user_login')).toHaveValue(user, { timeout: 500 });
      await expect(page.locator('#user_pass')).toHaveValue(password, { timeout: 500 });
    }).toPass();
    await page.click('#wp-submit');
  }
}

async function login(page: Page, user: string, password = PASSWORD) {
  await page.context().clearCookies();
  await page.goto('/app/');
  // Gäste sehen die öffentliche Ansicht; angemeldet wird über den Knopf in der Kopfleiste.
  await page.locator('.topbar').getByRole('button', { name: 'Login' }).click();
  await fillLogin(page, user, password);
  await expect(page).toHaveURL(/\/app\/?(#.*)?$/);
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
}

/**
 * „+ Block einfügen“ (bzw. „+ Block darunter einfügen“) in `scope` antippen und im Fenster die Blockart `type` wählen.
 * Die Kacheln tragen die Blockart in data-kind, weil der Name (z. B. Sponsoren) aus der Konfiguration kommen kann.
 */
async function insertBlock(scope: Locator, label: string, type: string) {
  await scope.getByRole('button', { name: label, exact: true }).click();
  const dialog = scope.page().getByRole('dialog', { name: 'Block einfügen' });
  await dialog.locator(`.block-kind[data-kind="${type}"]`).click();
  await expect(dialog).toHaveCount(0);
}

/** Einmalcode wie aus einer Authenticator-App (TOTP, RFC 6238) zu einem Base32-Schlüssel. */
function totp(secret: string): string {
  const bits = [...secret].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g)!.map((b) => parseInt(b, 2)));
  const step = Buffer.alloc(8);
  step.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
  const hash = createHmac('sha1', key).update(step).digest();
  const number = hash.readUInt32BE(hash[19] & 0x0f) & 0x7fffffff;
  return String(number % 1_000_000).padStart(6, '0');
}

async function shot(page: Page, name: string) {
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/${name}.png` });
}

/** Senkrechter Abstand zwischen der Unterkante von a und der Oberkante von b (Pixel). */
async function gapBetween(a: Locator, b: Locator): Promise<number> {
  const [ra, rb] = [await a.boundingBox(), await b.boundingBox()];
  return Math.round(rb!.y - (ra!.y + ra!.height));
}

/**
 * Kleinster senkrechter Abstand zwischen zwei untereinander stehenden, sichtbaren Kindern von `scope` (Pixel). Bausteine
 * im normalen Fluss (Liste, Knopf, Feld, Zwischenzeile) dürfen nicht aneinanderkleben; erwartet sind mindestens 12 px.
 */
async function smallestStackGap(scope: Locator): Promise<{ gap: number; between: string }> {
  return scope.evaluate((el) => {
    const name = (e: Element) => `${e.tagName.toLowerCase()}.${[...e.classList].join('.')} „${(e.textContent ?? '').trim().slice(0, 30)}“`;
    const kids = [...el.children].filter((k) => {
      const r = k.getBoundingClientRect();
      return r.height > 0 && getComputedStyle(k).position !== 'absolute';
    });
    let best = { gap: Infinity, between: '' };
    for (let i = 1; i < kids.length; i++) {
      const [a, b] = [kids[i - 1].getBoundingClientRect(), kids[i].getBoundingClientRect()];
      if (b.top < a.bottom - 1) continue; // nebeneinander
      const gap = Math.round(b.top - a.bottom);
      if (gap < best.gap) best = { gap, between: `${name(kids[i - 1])} / ${name(kids[i])}` };
    }
    return best;
  });
}

/** Bildschirmfotos schmal (360 px) und breit, hell und dunkel; danach wieder wie vorher. */
async function shotsNarrowAndWide(page: Page, name: string) {
  if (!SHOTS) return;
  const before = page.viewportSize()!;
  for (const [width, suffix] of [
    [360, 'schmal'],
    [1000, 'breit'],
  ] as const) {
    await page.setViewportSize({ width, height: 900 });
    for (const scheme of ['light', 'dark'] as const) {
      await page.emulateMedia({ colorScheme: scheme });
      await page.screenshot({ path: `${SHOTS}/${name}-${suffix}${scheme === 'dark' ? '-dunkel' : ''}.png`, fullPage: true });
    }
  }
  await page.emulateMedia({ colorScheme: 'light' });
  await page.setViewportSize(before);
}

test.describe.configure({ mode: 'serial' });

test('Gestaltung kommt aus kompanie.json, ohne fremde Motive', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page).toHaveTitle('Termine – Musterkompanie Beispielstadt');
  await expect(page.locator('.topbar-sub')).toHaveText('Musterkompanie Beispielstadt');
  const primary = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--primary').trim());
  expect(primary).toBe('#2e6b3f');
  const manifest = await (await page.request.get('/app/manifest.webmanifest')).json();
  expect(manifest.short_name).toBe('Musterkompanie');
  expect(manifest.theme_color).toBe('#2e6b3f');
  // Drehbar: installierte Apps folgen dem Handy ins Querformat
  expect(manifest.orientation).toBe('any');
  const html = await page.content();
  expect(html).not.toMatch(/marine|anker|ahoi|wappen/i);
  await shot(page, '0-start-gast');
});

test('Mitglied sieht Termine, aber keine Verwaltung', async ({ page }) => {
  await login(page, 'mitglied1');
  await expect(page.locator('.topbar-sub')).toHaveText('Hallo, Mitglied1');
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await page.getByText('Vereinsabend').click();
  await expect(page.getByText('Bitte pünktlich sein!')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Kalender', exact: true })).toBeVisible();
  await page.waitForTimeout(300);
  await shot(page, '1-termine');
  if (SHOTS) {
    await page.emulateMedia({ colorScheme: 'dark' });
    await shot(page, '1-termine-dunkel');
    await page.emulateMedia({ colorScheme: 'light' });
  }
  // Termin darunter aufklappen: Der obere klappt zu, der angetippte bleibt trotzdem an seiner Stelle.
  const size = page.viewportSize();
  await page.setViewportSize({ width: 360, height: 640 });
  try {
    const next = page.locator('.card.event', { hasText: 'Frühlingsfest' }).locator('.event-head');
    // Platz darunter, wie bei einer langen Liste: sonst begrenzt das Seitenende das Scrollen
    await page.addStyleTag({ content: 'body { padding-bottom: 2000px }' });
    // Der aufgeklappte Termin oben angeschnitten, sein Inhalt noch zu sehen: So rutschte der angetippte bisher nach oben
    await page.evaluate(() => window.scrollBy(0, document.querySelector('.card.event.open')!.getBoundingClientRect().top + 150));
    expect(await page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await expect(next).toBeInViewport();
    const before = (await next.boundingBox())!.y;
    await next.click();
    await expect(next).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByText('Bitte pünktlich sein!')).toHaveCount(0);
    expect(Math.abs((await next.boundingBox())!.y - before)).toBeLessThan(2);
  } finally {
    if (size) await page.setViewportSize(size);
  }
  // Direkter Aufruf der Verwaltung fällt auf die erste Ansicht zurück.
  await page.goto('/app/#/verwaltung');
  await expect(page.locator('.topbar-title')).toHaveText('Termine');
});

test('Mehrere Terminarten am Termin ankreuzen (unter „Termin einstellen“), je Art ein Schild', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: string; kinds?: string[] }[] };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/event-kinds', 'PUT', { kinds: ['Versammlung', 'Arbeitsdienst'], hidden: [] })).status).toBe(200);
  try {
    await page.goto('/app/');
    await page.locator('.tabbar').getByRole('button', { name: 'Termine', exact: true }).click();
    await page.getByText('Vereinsabend').click();
    const card = page.locator('.card.event.open');
    const checks = card.getByRole('group', { name: 'Terminarten' });
    const toggle = card.getByRole('button', { name: 'Termin einstellen' });
    // Eingeklappt am Ende der Karte: nur die gewählten Arten (noch keine)
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(checks).toHaveCount(0);
    await expect(card.locator('.event-settings-summary')).toHaveText('keine Terminart');
    await toggle.click();
    await checks.getByLabel('Versammlung').check();
    await expect(card.locator('.badge.event-kind')).toHaveText(['Versammlung']);
    await checks.getByLabel('Arbeitsdienst').check();
    await expect(card.locator('.badge.event-kind')).toHaveText(['Versammlung', 'Arbeitsdienst']);
    await shot(page, 'termin-mehrere-arten');
    await toggle.click();
    await expect(card.locator('.event-settings-summary')).toHaveText('Versammlung, Arbeitsdienst');
    await shot(page, 'termin-mehrere-arten-zu');
    // Gespeichert: nach dem Neuladen beide angehakt; Haken heraus entfernt nur diese Art
    await page.reload();
    await page.getByText('Vereinsabend').click();
    await toggle.click();
    await expect(checks.getByLabel('Arbeitsdienst')).toBeChecked();
    await checks.getByLabel('Versammlung').uncheck();
    await expect(card.locator('.badge.event-kind')).toHaveText(['Arbeitsdienst']);
  } finally {
    for (const e of (await api('calendar', 'GET')).data) {
      if (e.kinds && e.kinds.length > 0) await api(`calendar/${encodeURIComponent(e.id!)}/kind`, 'PUT', { kinds: [] });
    }
    expect((await api('admin/event-kinds', 'PUT', { kinds: [], hidden: [] })).status).toBe(200);
  }
});

test('Verwalter legt Katalog an, vergibt Punkte und Kassen-Einträge', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await shot(page, '5-verwaltung-mitglieder');

  await adminMenu(page, 'Punktekatalog');
  await page.getByPlaceholder('z. B. Teilnahme am Sommerfest').fill('Teilnahme Sommerfest');
  await page.locator('.field.narrow input').fill('5');
  await page.getByRole('button', { name: 'Hinzufügen' }).click();
  await expect(page.locator('.toast')).toHaveText('Vorlage angelegt');

  await adminMenu(page, 'Punkte +');
  await page.locator('select').selectOption({ label: 'Teilnahme Sommerfest (+5)' });
  await page.getByLabel('Mitglied1').check();
  await page.getByLabel('Mitglied2').check();
  await shot(page, '6-verwaltung-punkte');
  await page.getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.toast')).toHaveText('+5 Punkte an 2 Mitglieder vergeben');

  await adminMenu(page, 'Kasse +');
  await page.getByPlaceholder('2,50').fill('2,50');
  await page.getByPlaceholder('z. B. Zu spät gekommen').fill('Zu spät gekommen');
  await page.getByLabel('Mitglied1').check();
  await page.getByRole('button', { name: 'Eintragen' }).click();
  await expect(page.locator('.toast')).toContainText('2,50');

  await page.getByPlaceholder('2,50').fill('5');
  await page.getByPlaceholder('z. B. Zu spät gekommen').fill('Handy klingelt <10 min');
  await page.getByLabel('Mitglied1').check();
  await page.getByRole('button', { name: 'Eintragen' }).click();
  await expect(page.locator('.toast')).toContainText('5,00');
  // Die Summe aller offenen Einträge steht im Bereich zum Eintragen, nicht in der Mitgliederliste.
  await expect(page.locator('.stat', { hasText: 'Offen gesamt' }).locator('.stat-value')).toContainText('7,50');

  await adminMenu(page, 'Mitglieder');
  await expect(page.locator('.row', { hasText: 'Mitglied1' })).toBeVisible();
  await expect(page.locator('.stat', { hasText: 'Offen gesamt' })).toHaveCount(0);
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  // Antippen der Kachel: Formular nur für diese Person und ihre Einträge
  await memberPenalties(page);
  const sheet = page.getByRole('dialog', { name: 'Kasse' });
  await expect(sheet.getByLabel('Mitglied1')).toHaveCount(0);
  await sheet.locator('.row', { hasText: 'Handy klingelt <10 min' }).getByRole('button', { name: 'Bezahlt' }).click();
  await expect(page.locator('.toast')).toHaveText('Als bezahlt markiert');
  await page.keyboard.press('Escape');
  await expect(sheet).toHaveCount(0);
  await expect(page).toHaveURL(/\/mitglied\/\d+$/);
  await expect(page.locator('.member-stats .stat', { hasText: 'Offen' }).locator('.stat-value')).toContainText('2,50');
  await shot(page, '7-verwaltung-mitglied');
});

// Nach dem Test davor: Mitglied1 hat dann Punkte.
test('Benachrichtigung führt zum Eintrag: Termin und Punkte (Issue #190)', async ({ page }) => {
  await login(page, 'mitglied1');
  // Niedriges Fenster: Der letzte Termin steht unterhalb, die Liste muss dorthin scrollen.
  await page.setViewportSize({ width: 390, height: 420 });
  const last = page.locator('li.event', { hasText: 'Sommerfest' });
  await expect(last).toBeAttached();
  await expect(last).not.toBeInViewport();
  const id = await last.getAttribute('data-focus-id');
  expect(id).toMatch(/^[0-9a-f]{32}$/);

  // Offene App (der Service Worker ändert nur die Adresse) und Kaltstart (neues Fenster mit dieser Adresse)
  for (const open of ['offen', 'neu'] as const) {
    if (open === 'offen') await page.goto(`/app/#/termine/termin/${id}`);
    else await page.reload();
    await expect(last).toBeInViewport();
    await expect(last).toHaveClass(/\bopen\b/);
    await expect(last).toHaveClass(/\bfocused\b/);
    await expect(last.getByRole('button', { name: 'Kalender', exact: true })).toBeVisible();
    await expect(last).not.toHaveClass(/\bfocused\b/, { timeout: 5000 }); // Hervorhebung nur kurz
  }

  // Unbekannter Termin (gelöscht oder vorbei): einfach die Liste
  await page.goto('/app/#/termine/termin/gibtesnicht');
  // Erst fertig geladen: Das Gerüst beim Laden hat dieselben Klassen (li.event, li.row), aber keine Kennung.
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  await expect(page.locator('li.event').first()).toBeVisible();
  await expect(page.locator('li.event.focused, li.event.open')).toHaveCount(0);

  // Punkte: meins/punkte/<id>
  await page.setViewportSize(devices['iPhone 13'].viewport);
  await page.goto('/app/#/meins/punkte');
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  const row = page.locator('.card-list > li.row').last();
  await expect(row).toBeVisible();
  const pointId = await row.getAttribute('data-focus-id');
  expect(pointId).toMatch(/^\d+$/);
  await page.goto(`/app/#/meins/punkte/${pointId}`);
  await expect(row).toHaveClass(/\bfocused\b/);
  await expect(row).toBeInViewport();
});

test('Mitglied: Punkte-Kachel vergibt Punkte nur an diese Person, Einträge im selben Fenster', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  // Keine Knöpfe mehr unter den Kacheln und kein Menü unter dem Namen
  await expect(page.getByRole('button', { name: 'Punkte vergeben' })).toHaveCount(0);
  await expect(page.locator('.member-menu')).toHaveCount(0);
  const before = Number(
    (await page.locator('.member-stats .stat', { hasText: 'Punkte' }).locator('.stat-value').textContent())!.replace(/\D/g, ''),
  );
  await page.locator('.member-stats .stat-button', { hasText: 'Punkte' }).click();
  const sheet = page.getByRole('dialog', { name: 'Punkte' });
  await expect(page).toHaveURL(/\/mitglied\/\d+\/punkte$/);
  await expect(sheet.getByLabel('Mitglied2')).toHaveCount(0);
  await sheet.getByLabel('Punkte', { exact: true }).fill('3');
  await sheet.getByLabel('Grund').fill('E2E Kachel');
  await sheet.getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.toast')).toHaveText('+3 Punkte an 1 Mitglied vergeben');
  await expect(sheet.locator('.row', { hasText: 'E2E Kachel' })).toBeVisible();
  await expect(sheet.getByLabel('Grund')).toHaveValue('');
  await expect(page.locator('.member-stats .stat', { hasText: 'Punkte' }).locator('.stat-value')).toHaveText(String(before + 3));
  // Wieder stornieren, damit die Summen anderer Tests stimmen
  await sheet.locator('.row', { hasText: 'E2E Kachel' }).getByRole('button', { name: 'Stornieren' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Storniert');
  await sheet.getByRole('button', { name: 'Schließen' }).click();
  await expect(sheet).toHaveCount(0);
  await expect(page.locator('.member-stats .stat', { hasText: 'Punkte' }).locator('.stat-value')).toHaveText(String(before));
});

test('Punkte offline: Antwort geht verloren, die App sendet später dieselbe Buchung, gebucht wird nur einmal', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await page.locator('.member-stats .stat-button', { hasText: 'Punkte' }).click();
  const sheet = page.getByRole('dialog', { name: 'Punkte' });
  const reason = `E2E verloren ${Date.now().toString(36)}`;
  // Die Buchung kommt beim Server an, die Antwort aber nicht bei der App (Funkloch nach dem Senden).
  let lost = 0;
  const points = (url: URL) => decodeURIComponent(url.href).includes('/points');
  await page.route(points, async (route) => {
    if (route.request().method() !== 'POST') return route.continue();
    lost++;
    await route.fetch();
    await route.abort('internetdisconnected');
  });
  await sheet.getByLabel('Punkte', { exact: true }).fill('2');
  await sheet.getByLabel('Grund').fill(reason);
  await sheet.getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.toast')).toHaveText(/Keine Verbindung – auf dem Gerät gespeichert/);
  await expect(sheet.getByRole('status').filter({ hasText: '1 Buchung noch nicht übertragen' })).toBeVisible();
  await expect(sheet.getByLabel('Grund')).toHaveValue('');
  expect(lost).toBe(1);
  // Wieder online: Die App sendet die Buchung mit derselben Kennung, der Server bucht nicht noch einmal.
  await page.unroute(points);
  await page.evaluate(() => window.dispatchEvent(new Event('online')));
  await expect(page.locator('.toast')).toHaveText('Offline vorgemerkte Punkte und Strafen übertragen');
  await expect(sheet.getByRole('status').filter({ hasText: 'noch nicht übertragen' })).toHaveCount(0);
  await expect(sheet.locator('.row', { hasText: reason })).toHaveCount(1);
  // Wieder stornieren, damit die Summen anderer Tests stimmen
  await sheet.locator('.row', { hasText: reason }).getByRole('button', { name: 'Stornieren' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Storniert');
});

test('Mitgliederliste: Zurück aus einem Mitglied steht wieder an derselben Stelle', async ({ page }) => {
  await login(page, 'verwalter');
  // Niedriges Fenster, damit die wenigen Testmitglieder schon scrollen.
  await page.setViewportSize({ width: 390, height: 360 });
  await adminMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  const row = page.locator('.row', { hasText: 'Mitglied2' });
  await row.scrollIntoViewIfNeeded();
  const y = await page.evaluate(() => window.scrollY);
  expect(y).toBeGreaterThan(0);

  for (const back of [() => page.getByRole('button', { name: '‹ Alle Mitglieder' }).click(), () => page.goBack()]) {
    await row.click();
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await back();
    await expect(page.getByLabel('Mitglied suchen')).toHaveValue('Mitglied');
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
  }

  // Neu geöffnet beginnt die Liste wieder oben.
  await page.locator('.tabbar').getByRole('button', { name: 'Termine', exact: true }).click();
  await adminMenu(page, 'Mitglieder');
  await expect(page.getByLabel('Mitglied suchen')).toHaveValue('');
  expect(await page.evaluate(() => window.scrollY)).toBe(0);
});

test('Galerie: Zurück aus einem Album steht wieder an derselben Stelle, die Leiste unten beginnt oben', async ({ page }) => {
  await login(page, 'mitglied1');
  // Niedriges Fenster, damit die wenigen Testalben schon scrollen.
  await page.setViewportSize({ width: 390, height: 300 });
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  const album = page.locator('.album-card', { hasText: 'Sommerfest' });
  await expect(album).toBeVisible();
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  const y = await page.evaluate(() => window.scrollY);
  expect(y).toBeGreaterThan(0);

  for (const back of [() => page.getByRole('button', { name: '‹ Alle Alben' }).click(), () => page.goBack()]) {
    await album.click();
    await expect(page.locator('.photo').first()).toBeVisible();
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);
    await back();
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
  }
  // „‹ Alle Alben“ ging im Verlauf zurück: Vor dem Album liegt wieder die Seite davor, nicht noch einmal die Galerie.
  await album.click();
  await page.getByRole('button', { name: '‹ Alle Alben' }).click();
  await page.goBack();
  await expect(page).not.toHaveURL(/#\/galerie/);

  // Über die Leiste unten: immer die Startansicht, auch aus einem Album und auf der schon offenen Seite.
  await page.goForward();
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
  await album.click();
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  await expect(page).toHaveURL(/#\/galerie$/);
  await expect(album).toBeVisible();
  expect(await page.evaluate(() => window.scrollY)).toBe(0);
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);

  // Neu geladen: wieder an der Stelle von vorher.
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await page.reload();
  await expect(album).toBeVisible();
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
});

/** Waagerecht über den Namen auf der Seite eines Mitglieds wischen (Touch-Ereignisse über CDP, wie ein Finger). */
async function swipe(page: Page, dx: number) {
  const box = (await page.locator('.member-name').boundingBox())!;
  const cdp = await page.context().newCDPSession(page);
  const { width } = page.viewportSize()!;
  const x = width / 2 - dx / 2;
  const y = box.y + box.height / 2;
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const f of [0.25, 0.5, 0.75, 1]) {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx * f, y }] });
  }
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach();
}

test('Mitglied: Wischen blättert in der Liste, nicht aber in einem offenen Fenster', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await expect(page.getByRole('button', { name: 'Vorheriges Mitglied' })).toBeEnabled();

  // Nach links: nächstes Mitglied.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-step')).toContainText('2 / 2');
  // Karussell: Nach dem letzten kommt wieder das erste.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');

  // Nach rechts vom ersten zum letzten; mit den Pfeilen ebenso im Kreis.
  await swipe(page, 200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await page.getByRole('button', { name: 'Nächstes Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await page.getByRole('button', { name: 'Vorheriges Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');

  // Im offenen Fenster blättert Wischen nicht; „Zurück“ schließt erst das Fenster, dann geht es zur Liste (Wischen legt
  // keine Einträge im Verlauf an).
  await memberPenalties(page);
  await expect(page).toHaveURL(/\/strafen$/);
  // Nach links: Nach rechts ginge Chromium hier manchmal selbst im Verlauf zurück (ohne Aufruf aus der App, trotz
  // overscroll-behavior-x im Fenster), und der Test wäre zufällig rot. Nach links gibt es keinen Eintrag, zu dem er vorgehen
  // könnte; blätterte die App, stünde hier Mitglied1.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.getByRole('dialog', { name: 'Kasse' })).toBeVisible();
  await expect(page).toHaveURL(/\/strafen$/);
  await page.goBack();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page).toHaveURL(/\/mitglied\/\d+$/);
  await page.goBack();
  await expect(page.getByLabel('Mitglied suchen')).toHaveValue('Mitglied');
});

test('Mitglied: Beim Wischen steht der Nachbar schon daneben, gewechselt wird ohne Laden', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  // Erst die eigene Seite fertig laden lassen (z. B. die Ämter), sonst zählt deren „Lädt …“ als Laden beim Wechsel.
  await expect(page.locator('[data-loading]')).toHaveCount(0);
  // Merken, ob irgendwann „Lädt …“ bzw. das Gerüst erscheint.
  await page.evaluate(() => {
    const w = window as unknown as { sawLoading: boolean };
    w.sawLoading = false;
    new MutationObserver(() => {
      if (document.querySelector('[data-loading]')) w.sawLoading = true;
    }).observe(document.body, { subtree: true, childList: true });
  });

  // Finger noch auf dem Bildschirm: Die Karte ist verschoben, rechts daneben steht schon das nächste Mitglied.
  const box = (await page.locator('.member-name').boundingBox())!;
  const x = page.viewportSize()!.width / 2 + 60;
  const y = box.y + box.height / 2;
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const dx of [-20, -60, -120]) {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
  }
  await expect(page.locator('.member-peek-next .member-peek-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-peek-next .member-step')).toContainText('2 / 2');
  // Touch-Bewegungen kommen erst mit dem nächsten Bild an, daher warten statt sofort lesen.
  await expect.poll(() => page.locator('.member-track').evaluate((el) => el.style.transform)).toBe('translateX(-120px)');
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-peek')).toHaveCount(0);
  expect(await page.evaluate(() => (window as unknown as { sawLoading: boolean }).sawLoading)).toBe(false);

  // Nur kurz gezogen: Die Karte schnappt zurück, es bleibt beim selben Mitglied.
  await swipe(page, 30);
  await expect(page.locator('.member-peek')).toHaveCount(0);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  expect(await page.locator('.member-track').evaluate((el) => el.style.transform)).toBe('');
});

test('Wischen auch bei Ehemaligen und ohne vorher geöffnete Liste (Link, Neustart)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const last = `Altwisch${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.evaluate(async (last) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const headers = { [cfg.csrf.header]: cfg.csrf.token, 'Content-Type': 'application/json' };
    const csv = `vorname;nachname;eintritt;ausgeschieden;grund\nAnton;${last};1970;2000;ausgetreten\nBerta;${last};1980;2010;ausgetreten`;
    await fetch(cfg.apiBase + 'members/former/import', {
      method: 'POST',
      headers,
      credentials: 'same-origin',
      body: JSON.stringify({ csv, apply: true }),
    });
  }, last);
  // Gemerkte Sortierung aus anderen Tests weg: nach Nachname, dann Vorname
  await page.evaluate(() => localStorage.removeItem('kompanie_member_sort'));
  await adminMenu(page, 'Ehemalige');
  // Filter und Sortierung sind wie in der Mitgliederliste zunächst eingeklappt; ein gesetzter Filter zeigt „aktiv“.
  const filters = page.getByRole('button', { name: 'Filter und Sortierung' });
  await expect(filters).toHaveAttribute('aria-expanded', 'false');
  await expect(page.getByLabel('Nach Grund filtern')).toBeHidden();
  await filters.click();
  await expect(filters).toHaveAttribute('aria-expanded', 'true');
  await page.getByLabel('Nach Grund filtern').selectOption('left');
  await filters.click();
  await expect(page.getByLabel('Nach Grund filtern')).toBeHidden();
  await expect(filters).toContainText('aktiv');
  await page.getByLabel('Ehemalige suchen').fill(last);
  await page.locator('.row', { hasText: 'Anton' }).click();
  await expect(page.locator('.member-name')).toHaveText(`Anton ${last}`);
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText(`Berta ${last}`);
  await expect(page).toHaveURL(/#\/verwaltung\/ehemalige\/\d+$/);

  // Neu geladen (wie ein Link): ganze Liste der Ehemaligen in der gemerkten Sortierung
  await page.reload();
  await expect(page.locator('.member-name')).toHaveText(`Berta ${last}`);
  await expect(page.locator('.member-step')).toContainText(/\d+ \/ \d+/);
  await page.getByRole('button', { name: 'Vorheriges Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText(`Anton ${last}`);

  // Eintritt und Austritt unten auf der Seite; Antippen öffnet gleich das Formular zum Ändern.
  const dates = page.locator('.member-dates');
  await expect(dates.getByRole('button', { name: /^Eintritt/ })).toContainText('1970');
  await expect(dates.getByRole('button', { name: /^Austritt/ })).toContainText('Ausgetreten 2000');
  await dates.getByRole('button', { name: /^Austritt/ }).click();
  const sheet = page.getByRole('dialog', { name: 'Austritt' });
  await sheet.getByLabel('Ausgeschieden am (optional)').fill('2001');
  await sheet.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await sheet.getByRole('button', { name: 'Schließen' }).click();
  await expect(dates.getByRole('button', { name: /^Austritt/ })).toContainText('Ausgetreten 2001');

  // Ebenso bei Mitgliedern
  await page.goto('/app/#/verwaltung/mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await page.reload();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText(/\d+ \/ \d+/);
  await page.getByRole('button', { name: 'Nächstes Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
});

/**
 * Anfragen nach den Daten von Personen: einzeln (members/<id>, nicht Unterseiten wie members/<id>/points) oder mehrere
 * auf einmal beim Vorladen (members/details?ids=…).
 */
const MEMBER_DETAIL = /members\/(?:\d+(?![\w/])|details(?![\w/]))/;

/** Ids, nach denen eine solche Anfrage fragt. */
function memberIds(url: string): string[] {
  const single = /members\/(\d+)(?![\w/])/.exec(url);
  if (single) return [single[1]];
  if (!MEMBER_DETAIL.test(url)) return [];
  return (new URL(url).searchParams.get('ids') ?? '').split(',').filter(Boolean);
}

test('Mitglied: Alle der Liste werden vorgeladen, nicht nur die Nachbarn', async ({ page }) => {
  await login(page, 'verwalter');
  const requested = new Set<string>();
  page.on('request', (r) => {
    if (r.method() === 'GET') for (const id of memberIds(r.url())) requested.add(id);
  });
  await adminMenu(page, 'Mitglieder');
  await page.locator('.member-row').first().click();
  const step = (await page.locator('.member-step .muted').textContent()) ?? '';
  const total = Number(/\/ (\d+)/.exec(step)?.[1]);
  expect(total).toBeGreaterThan(2);
  // Die Person selbst und alle anderen der Liste (mehrere je Anfrage)
  await expect.poll(() => requested.size, { timeout: 20_000 }).toBe(total);
});

test.describe('ohne Service Worker, Daten zurückgehalten', () => {
  // page.route sieht Anfragen des Service Workers nicht
  test.use({ serviceWorkers: 'block' });

  test('Mitglied: Lädt die Seite noch, steht schon der Name da, und Wischen geht weiter', async ({ page }) => {
    await login(page, 'verwalter');
    await adminMenu(page, 'Mitglieder');
    await page.getByLabel('Mitglied suchen').fill('Mitglied');
    await expect(page.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
    // Daten der Personen zurückhalten, bis der Test sie freigibt
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    await page.route(MEMBER_DETAIL, async (route) => {
      await gate;
      await route.continue();
    });
    await page.locator('.row', { hasText: 'Mitglied1' }).click();
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    await expect(page.locator('.member-name')).toHaveText('Mitglied1');
    await expect(page.locator('.member-step')).toContainText('1 / 2');
    // Kopf schon aus der Mitgliederliste (Kacheln), obwohl die Daten der Person noch zurückgehalten werden. Die Rolle
    // sieht nur, wer Rollen vergibt (Issue #349); der Verwalter darf das nicht.
    await expect(page.locator('.member-level')).toHaveCount(0);
    await expect(page.locator('.member-stats')).toBeVisible();
    await swipe(page, -200);
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await expect(page.locator('.member-step')).toContainText('2 / 2');
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    release();
    await expect(page.locator('[data-loading]')).toHaveCount(0);
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await expect(page.locator('.member-level')).toHaveCount(0);
  });

  test('Mitglied: Lädt die Seite noch, wischt auch die leere Fläche unter dem Gerüst', async ({ page }) => {
    await login(page, 'verwalter');
    await adminMenu(page, 'Mitglieder');
    await page.getByLabel('Mitglied suchen').fill('Mitglied');
    await expect(page.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    await page.route(MEMBER_DETAIL, async (route) => {
      await gate;
      await route.continue();
    });
    await page.locator('.row', { hasText: 'Mitglied1' }).click();
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    // Unten über der Tab-Leiste: dort steht beim Laden nichts mehr von der Seite, nur die leere Fläche darunter.
    const { width, height } = page.viewportSize()!;
    const y = height - 120;
    const card = (await page.locator('.member-detail').boundingBox())!;
    expect(card.y + card.height).toBeLessThan(y);
    const cdp = await page.context().newCDPSession(page);
    const x = width / 2 + 100;
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
    for (const dx of [-50, -100, -150, -200]) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await cdp.detach();
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    release();
    await expect(page.locator('[data-loading]')).toHaveCount(0);
  });

  test('Mitglied: Kommen die Daten mitten im Wischen an, blättert die Geste trotzdem', async ({ page }) => {
    await login(page, 'verwalter');
    await adminMenu(page, 'Mitglieder');
    await page.getByLabel('Mitglied suchen').fill('Mitglied');
    await expect(page.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    await page.route(MEMBER_DETAIL, async (route) => {
      await gate;
      await route.continue();
    });
    await page.locator('.row', { hasText: 'Mitglied1' }).click();
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    // Finger auf den Namen im Gerüst, ein Stück ziehen; dann kommen die Daten, die Seite baut sich auf.
    const box = (await page.locator('.member-name').boundingBox())!;
    const x = page.viewportSize()!.width / 2 + 60;
    const y = box.y + box.height / 2;
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x - 40, y }] });
    release();
    await expect(page.locator('[data-loading]')).toHaveCount(0);
    for (const dx of [-120, -200]) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await cdp.detach();
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  });
});

test('Mitglieder (für alle): Liegt der Finger schon auf, während die Karte noch gleitet, blättert er danach weiter', async ({ page }) => {
  await login(page, 'mitglied1');
  await page.evaluate(() => localStorage.removeItem('kompanie_member_sort'));
  await internMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page
    .locator('.directory .member-row', { hasText: 'Mitglied1' })
    .getByRole('button', { name: /Mitglied1/ })
    .click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  const box = (await page.locator('.member-name').boundingBox())!;
  const x = page.viewportSize()!.width / 2 + 80;
  const y = box.y + box.height / 2;
  const cdp = await page.context().newCDPSession(page);
  const move = async (dx: number) => cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
  // Erster Wisch: Die Karte gleitet zur nächsten Person.
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const dx of [-50, -100, -160]) await move(dx);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  // Gleich wieder aufsetzen, noch während sie gleitet; die Seite der nächsten Person ersetzt die Ansicht unter dem Finger.
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-step')).toContainText('2 / 2');
  // Derselbe Finger zieht weiter: Die Karte folgt ihm und blättert (im Kreis) wieder zur ersten.
  for (const dx of [-20, -60, -120, -180]) await move(dx);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
});

test('Mitglieder (für alle): Wischen und Pfeile blättern in der Liste, „Zurück“ führt zur Liste', async ({ page }) => {
  await login(page, 'mitglied1');
  await page.evaluate(() => localStorage.removeItem('kompanie_member_sort'));
  await internMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page
    .locator('.directory .member-row', { hasText: 'Mitglied1' })
    .getByRole('button', { name: /Mitglied1/ })
    .click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await expect(page.getByRole('button', { name: 'Vorherige Person' })).toBeEnabled();

  // Nach links: nächste Person; nach der letzten wieder die erste (Karussell), nach rechts zurück zur letzten.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-step')).toContainText('2 / 2');
  await expect(page).toHaveURL(/#\/mitglieder\/\d+$/);
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await swipe(page, 200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');

  // Beim Ziehen steht die Nachbarin daneben, mit Namen aus der Liste.
  const box = (await page.locator('.member-name').boundingBox())!;
  const x = page.viewportSize()!.width / 2 - 60;
  const y = box.y + box.height / 2;
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const dx of [20, 60, 120]) {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
  }
  await expect(page.locator('.member-peek-prev .member-peek-name')).toHaveText('Mitglied1');
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await page.getByRole('button', { name: 'Nächste Person' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');

  // Blättern legt keine Einträge im Verlauf an: „Zurück“ führt gleich zur Liste.
  await page.getByRole('button', { name: '‹ Zurück' }).click();
  await expect(page.locator('.directory .card-list')).toBeVisible();

  // Neu geladen (wie ein Link): die ganze Liste in der gemerkten Sortierung
  await page.goto('/app/#/mitglieder/liste');
  await page
    .locator('.directory .member-row', { hasText: 'Mitglied1' })
    .getByRole('button', { name: /Mitglied1/ })
    .click();
  await page.reload();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText(/\d+ \/ \d+/);
});

test('Admin legt ein Mitglied an und setzt sein Passwort zurück', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.getByRole('button', { name: '+ Mitglied anlegen' }).click();
  await page.getByLabel('Vorname').fill('Neue');
  await page.getByLabel('Nachname').fill('Testperson');
  await page.getByRole('button', { name: 'Mitglied anlegen' }).click();
  await expect(page.getByText('Neue Testperson ist angelegt')).toBeVisible();
  const username = (await page.getByTestId('new-username').textContent())!.trim();
  const password = (await page.getByTestId('new-password').textContent())!.trim();
  expect(username).toMatch(/^neue\.testperson\d*$/);
  expect(password).toHaveLength(12);
  await shot(page, '8-mitglied-angelegt');

  await page.getByRole('button', { name: '‹ Zur Mitgliederliste' }).click();
  // Standard-Sortierung nach Nachname: „Nachname, Vorname“.
  await page.locator('.row', { hasText: 'Testperson, Neue' }).first().click();
  await memberAccount(page);
  await page.getByRole('button', { name: /Neues Startpasswort erzeugen/ }).click();
  await askOk(page);
  const fresh = (await page.getByTestId('reset-password').textContent())!.trim();
  expect(fresh).toHaveLength(12);
  expect(fresh).not.toBe(password);

  await login(page, username, fresh);
  await expect(page.locator('.topbar-sub')).toHaveText('Hallo, Neue Testperson');
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
});

test('Konten: aus einer Excel-Datei importieren, mit Ehemaligen', async ({ page }) => {
  const id = Date.now().toString(36);
  // Kleinste .xlsx-Datei wie aus Excel: Texte inline, Geburtstag als Datumszahl mit Datumsformat.
  const cell = (ref: string, v: string) => `<c r="${ref}" t="inlineStr"><is><t>${v}</t></is></c>`;
  const rows = [
    ['Vorname', 'Nachname', 'Status', 'Geburtstag', 'Ausgeschieden', 'Grund'],
    ['Karla', id, 'Mitglied', '', '', ''],
    ['Lutz', id, 'ehemalig', '', '2001', 'verstorben'],
  ];
  const sheet =
    '<worksheet><sheetData>' +
    rows
      .map(
        (r, i) =>
          `<row r="${i + 1}">${r.map((v, j) => (v ? cell(`${'ABCDEF'[j]}${i + 1}`, v) : '')).join('')}${i === 1 ? '<c r="D2" s="1"><v>29254</v></c>' : ''}</row>`,
      )
      .join('') +
    '</sheetData></worksheet>';
  const xlsx = zipSync({
    'xl/workbook.xml': strToU8('<workbook><sheets><sheet name="A" sheetId="1"/></sheets></workbook>'),
    'xl/styles.xml': strToU8('<styleSheet><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>'),
    'xl/worksheets/sheet1.xml': strToU8(sheet),
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.getByRole('button', { name: '+ Mitglied anlegen' }).click();
  await page.getByRole('button', { name: 'Aus Datei importieren (Excel oder CSV)' }).click();
  await page.getByLabel('Datei wählen (Excel .xlsx oder CSV)').setInputFiles({
    name: 'mitglieder.xlsx',
    mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    buffer: Buffer.from(xlsx),
  });
  await expect(page.getByLabel('Inhalt von mitglieder.xlsx')).toHaveValue(new RegExp(`Karla\t${id}\tMitglied\t03\.02\.1980`));
  await page.getByRole('button', { name: 'Vorschau' }).click();
  await expect(page.getByRole('status')).toContainText('Neu: 1 Konto mit Anmeldung · 1 ehemalig');
  await page.getByRole('button', { name: 'Übernehmen' }).click();
  await expect(page.getByRole('heading', { name: 'Import übernommen' })).toBeVisible();
  await expect(page.locator('.print-sheet')).toHaveCount(1);
  await expect(page.locator('.print-sheet')).toContainText(`Karla ${id}`);
  await page.getByRole('button', { name: '‹ Zur Mitgliederliste' }).click();
  await expect(page.locator('.row', { hasText: `${id}, Karla` })).toBeVisible();
  await expect(page.locator('.row', { hasText: `${id}, Lutz` })).toHaveCount(0);
  await adminMenu(page, 'Ehemalige');
  await expect(page.locator('.row', { hasText: `${id}, Lutz` })).toBeVisible();
});

test('Konten: mehrere anlegen mit Zugangsdaten, Angaben ändern, Konto löschen', async ({ page }) => {
  const id = Date.now().toString(36);
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.getByRole('button', { name: '+ Mitglied anlegen' }).click();
  await page.getByRole('button', { name: 'Mehrere auf einmal anlegen' }).click();
  const rows = page.locator('.bulk-row');
  await rows.nth(0).getByLabel('Vorname').fill('Ida');
  await rows.nth(0).getByLabel('Nachname').fill(id);
  await rows.nth(1).getByLabel('Vorname').fill('Jan');
  await rows.nth(1).getByLabel('Nachname').fill(id);
  await page.getByRole('button', { name: 'Alle anlegen' }).click();
  await expect(page.getByRole('heading', { name: '2 Konten angelegt' })).toBeVisible();
  await expect(page.locator('.print-sheet')).toHaveCount(2);
  await expect(page.locator('.print-sheet').first()).toContainText('installieren');
  await expect(page.getByRole('button', { name: 'Ausdrucken' })).toBeVisible();

  await page.getByRole('button', { name: '‹ Zur Mitgliederliste' }).click();
  await page.locator('.row', { hasText: `${id}, Ida` }).click();
  await memberAccount(page);
  await page.getByRole('button', { name: 'Angaben ändern' }).click();
  await expect(page.locator('.account-edit').getByLabel('Vorname')).toHaveValue('Ida');
  await expect(page.locator('.account-edit').getByLabel('Nachname')).toHaveValue(id);
  await page.locator('.account-edit').getByLabel('Vorname').fill('Ida Neu');
  await page.locator('.account-edit').getByLabel('E-Mail (optional)').fill(`ida-${id}@example.org`);
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.member-name')).toHaveText(`Ida Neu ${id}`);
  await expect(page.locator('.account-panel')).toContainText(`ida-${id}@example.org`);

  await page.getByRole('button', { name: 'Alle Mitglieder' }).click();
  await page.locator('.row', { hasText: `${id}, Jan` }).click();
  await memberAccount(page);
  await page
    .locator('.account-panel')
    .getByRole('button', { name: /Konto löschen|Aus der App entfernen/ })
    .click();
  const confirm = page.getByRole('button', { name: /Endgültig (löschen|entfernen)/ });
  await expect(confirm).toBeDisabled();
  await page.getByLabel('Zur Bestätigung den Namen eintippen').fill(`jan ${id}`);
  await confirm.click();
  await expect(page.locator('.toast')).toContainText(`Jan ${id}`);
  await expect(page.locator('.row', { hasText: `${id}, Jan` })).toHaveCount(0);
});

test('Konten: das eigene Konto in der Verwaltung ändern, ohne Löschen', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.evaluate(() => (location.hash = `#/verwaltung/mitglied/${window.KOMPANIE_CONFIG!.user!.id}`));
  await memberAccount(page);
  const panel = page.locator('.account-panel');
  await expect(panel.getByRole('button', { name: 'Angaben ändern' })).toBeVisible();
  await expect(panel.getByRole('button', { name: /Konto löschen|Aus der App entfernen/ })).toHaveCount(0);

  // Handynummer und Adresse ohne Passwort, bei den persönlichen Angaben (view_personal, manage_personal).
  const personal = page.locator('.member-personal');
  await personal.getByRole('button', { name: 'Ändern' }).click();
  await personal.getByLabel('Handynummer (optional)').fill('0171 7654321');
  await personal.getByLabel('Straße').fill('Musterstraße 1');
  await personal.getByLabel('PLZ').fill('1234');
  await personal.getByLabel('Ort').fill('Musterstadt');
  await personal.getByLabel('PLZ').blur();
  await expect(personal.locator('.address-postal-code .form-error')).toContainText('Deutschland');
  await personal.getByLabel('PLZ').fill('12345');
  await expect(personal.getByLabel(/Aktuelles Passwort/)).toHaveCount(0);
  await personal.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(personal).toContainText('+49 171 7654321');
  await expect(personal.locator('.address-lines')).toHaveText('Musterstraße 1\n12345 Musterstadt');
  // Die Handynummer steht nicht mehr bei „Konto und Rolle“.
  await panel.getByRole('button', { name: 'Angaben ändern' }).click();
  const form = page.locator('.account-edit');
  await expect(form.getByLabel('Handynummer (optional)')).toHaveCount(0);
  await form.getByRole('button', { name: 'Abbrechen' }).click();

  // Neue E-Mail-Adresse nur mit dem aktuellen Passwort; das Feld erscheint erst dann.
  await panel.getByRole('button', { name: 'Angaben ändern' }).click();
  const email = await form.getByLabel('E-Mail (optional)').inputValue();
  await form.getByLabel('E-Mail (optional)').fill('chef-neu@example.org');
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(form.locator('.form-error')).toHaveText('Bitte zur Bestätigung das aktuelle Passwort eingeben.');
  await form.getByLabel(/Aktuelles Passwort/).fill(ADMIN_PASSWORD);
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(panel).toContainText('chef-neu@example.org');

  // Wieder wie vorher, damit andere Tests die Angaben des Admins unverändert vorfinden.
  await panel.getByRole('button', { name: 'Angaben ändern' }).click();
  await form.getByLabel('E-Mail (optional)').fill(email);
  if (email !== 'chef-neu@example.org') await form.getByLabel(/Aktuelles Passwort/).fill(ADMIN_PASSWORD);
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(form).toHaveCount(0);
  // Erst die neu geladenen Angaben abwarten (E-Mail wieder wie vorher).
  if (email !== 'chef-neu@example.org') await expect(personal).not.toContainText('chef-neu@example.org');
  await personal.getByRole('button', { name: 'Ändern' }).click();
  await personal.getByLabel('Handynummer (optional)').fill('');
  for (const field of ['Straße', 'Nr.', 'PLZ', 'Ort']) await personal.getByLabel(field, { exact: true }).fill('');
  await personal.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(personal).not.toContainText('+49 171 7654321');
  await expect(personal.locator('.address-lines')).toHaveText('nicht hinterlegt');
});

/** Kleines gültiges PNG (1 × 1 Pixel) zum Hochladen. */
/** Kurzes WebM-Video (2 Sekunden, 160 × 90), Issue #350 */
const WEBM = {
  name: 'clip.webm',
  mimeType: 'video/webm',
  buffer: readFileSync(new URL('../../../tests/fixtures/galerie-video.webm', import.meta.url)),
};

const PNG = {
  name: 'foto.png',
  mimeType: 'image/png',
  buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', 'base64'),
};

test('Fotos: beim Anlegen mitgeben (einzeln und mehrere), in Liste und Details, entfernen; Mitglied sieht sein Foto', async ({ page }) => {
  const id = Date.now().toString(36);
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.getByRole('button', { name: '+ Mitglied anlegen' }).click();
  await page.getByLabel('Vorname').fill('Fiona');
  await page.getByLabel('Nachname').fill(id);
  await page.locator('.new-member-photo').getByLabel('Foto-Datei').setInputFiles(PNG);
  await expect(page.locator('.new-member-photo .member-avatar img')).toBeVisible();
  await page.getByRole('button', { name: 'Mitglied anlegen' }).click();
  await expect(page.getByText(`Fiona ${id} ist angelegt`)).toBeVisible();
  await expect(page.locator('.print-sheet .form-error')).toHaveCount(0);
  const username = (await page.getByTestId('new-username').textContent())!.trim();
  const password = (await page.getByTestId('new-password').textContent())!.trim();

  // Mehrere: Foto nur bei der zweiten Person
  await page.getByRole('button', { name: 'Weiteres Mitglied' }).click();
  await page.getByRole('button', { name: 'Mehrere auf einmal anlegen' }).click();
  const rows = page.locator('.bulk-row');
  await rows.nth(0).getByLabel('Vorname').fill('Gerd');
  await rows.nth(0).getByLabel('Nachname').fill(id);
  await rows.nth(1).getByLabel('Vorname').fill('Hanna');
  await rows.nth(1).getByLabel('Nachname').fill(id);
  await rows.nth(1).getByLabel('Foto-Datei').setInputFiles(PNG);
  await expect(rows.nth(1).locator('.member-avatar img')).toBeVisible();
  await page.getByRole('button', { name: 'Alle anlegen' }).click();
  await expect(page.getByRole('heading', { name: '2 Konten angelegt' })).toBeVisible();
  await expect(page.locator('.print-sheet .form-error')).toHaveCount(0);

  // Liste: Foto bzw. Anfangsbuchstaben; Details: Foto neben dem Dienstgrad, entfernen
  await page.getByRole('button', { name: '‹ Zur Mitgliederliste' }).click();
  await page.getByLabel('Mitglied suchen').fill(id);
  await expect(page.locator('.row', { hasText: `${id}, Hanna` }).locator('.member-avatar img')).toBeVisible();
  await expect(page.locator('.row', { hasText: `${id}, Gerd` }).locator('.member-avatar-initials')).toHaveText(`G${id[0].toUpperCase()}`);
  await page.locator('.row', { hasText: `${id}, Hanna` }).click();
  await expect(page.locator('.member-rank-line .member-avatar img')).toBeVisible();
  // Antippen vergrößert das Foto; bis es geladen ist, dreht sich eine Ladeschnecke. Erst die 1024-Pixel-Fassung, dann
  // ersetzt sie die nachgeladene Originalauflösung (s=4096). Escape und ✕ schließen die Ansicht.
  const hold = () => {
    let release = () => {};
    const held = new Promise<void>((resolve) => (release = resolve));
    return { held, release };
  };
  // Über den Kontext: Fotos lädt der Service Worker (Bilder-Speicher), seine Anfragen sieht page.route nicht.
  const heldBig = hold();
  const heldOriginal = hold();
  const bigPhoto = /[?&]s=1024(&|$)/;
  const originalPhoto = /[?&]s=4096(&|$)/;
  await page.context().route(bigPhoto, async (route) => {
    await heldBig.held;
    await route.continue();
  });
  await page.context().route(originalPhoto, async (route) => {
    await heldOriginal.held;
    await route.continue();
  });
  await page.getByRole('button', { name: /vergrößern/ }).click();
  const zoom = page.getByRole('dialog', { name: /^Foto von / });
  await expect(zoom.getByRole('status', { name: 'Foto lädt' })).toBeVisible();
  await expect(zoom.locator('img')).toBeHidden();
  heldBig.release();
  await expect(zoom.locator('img')).toBeVisible();
  await expect(zoom.getByRole('status', { name: 'Foto lädt' })).toHaveCount(0);
  await expect(zoom.locator('img')).toHaveAttribute('src', bigPhoto);
  heldOriginal.release();
  await expect(zoom.locator('img')).toHaveAttribute('src', originalPhoto);
  await page.context().unroute(bigPhoto);
  await page.context().unroute(originalPhoto);
  await page.keyboard.press('Escape');
  await expect(zoom).toHaveCount(0);
  await page.getByRole('button', { name: /vergrößern/ }).click();
  await zoom.getByRole('button', { name: 'Schließen' }).click();
  await expect(zoom).toHaveCount(0);
  // Ersetzen und entfernen nur in der vergrößerten Ansicht, nicht mehr auf der Seite
  await expect(page.getByRole('button', { name: 'Foto entfernen' })).toHaveCount(0);
  await page.getByRole('button', { name: /vergrößern/ }).click();
  await expect(zoom.getByRole('button', { name: 'Foto ersetzen' })).toBeVisible();
  await zoom.getByRole('button', { name: 'Foto entfernen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toContainText('Foto entfernt');
  await expect(zoom).toHaveCount(0);
  await expect(page.locator('.member-rank-line .member-avatar-initials')).toBeVisible();
  // Ohne Foto öffnen die Anfangsbuchstaben ein Fenster zum Hochladen.
  await page.getByRole('button', { name: /hochladen$/ }).click();
  const upload = page.getByRole('dialog', { name: 'Foto' });
  await upload.getByLabel('Foto-Datei').setInputFiles(PNG);
  await expect(page.locator('.toast')).toContainText('Foto gespeichert');
  await expect(upload).toHaveCount(0);
  await expect(page.locator('.member-rank-line .member-avatar img')).toBeVisible();

  // Das Mitglied sieht sein Foto unter „Konto“, kann es dort aber nicht ändern.
  await login(page, username, password);
  await openKonto(page);
  await expect(page.locator('.account-card .member-avatar-large img')).toBeVisible();
  await expect(page.getByRole('button', { name: /Foto/ })).toHaveCount(0);

  // In der Mitgliederliste („Mitglieder“) vergrößert auch ein Mitglied ohne Verwaltungsrechte ein Foto.
  await internMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill(id);
  await page
    .locator('.directory .member-row', { hasText: 'Fiona' })
    .getByRole('button', { name: /vergrößern/ })
    .click();
  const big = page.getByRole('dialog', { name: `Foto von Fiona ${id}` }).locator('img');
  await expect(big).toBeVisible();
  await expect.poll(() => big.evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
  await page.keyboard.press('Escape');
  await expect(big).toHaveCount(0);
});

test('Anwärter: sieht den internen Kalender, aber keinen Mitgliederbereich, bis er aufgenommen ist', async ({ page }) => {
  // Eindeutiger Name: Bei WordPress bleiben Konten früherer Läufe bestehen.
  const last = `Anwärterin ${Date.now() % 1000000}`;
  const name = `Anna ${last}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  // Anwärter sind eine eigene Rolle: nur Kalender, für neue Konten, als Mitglied aufzunehmen (bei WordPress ggf. schon da).
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  const rollen = page.locator('#einstellungen-rollen');
  await expect(rollen.locator('.row-title').first()).toBeVisible();
  if ((await rollen.locator('.row-title', { hasText: /^Anwärter$/ }).count()) === 0) {
    await rollen.getByRole('button', { name: '+ Neue Rolle' }).click();
    await rollen.getByLabel('Name der Rolle').fill('Anwärter');
    await chooseRights(rollen, CANDIDATE_RIGHTS);
    await expect(rollen.getByLabel(/^Gehört zur Kompanie/)).not.toBeChecked();
    await rollen.getByLabel(/^Beim Anlegen neuer Konten wählbar/).check();
    await rollen.getByLabel(/^Anwärter-Rolle/).check();
    await rollen.getByRole('button', { name: 'Anlegen' }).click();
    await expect(page.locator('.toast')).toHaveText('Rolle angelegt');
  }
  await expect(rollen.locator('.row', { hasText: /^Anwärter/ })).toContainText('für neue Konten');
  // Auch feste Rollen lassen sich verschieben: Anwärter am Griff (Pfeil hoch) zwischen Gast und Mitglied.
  const all = async () => (await rollen.locator('.role-item .row-title').allTextContents()).map((t) => t.trim());
  const titles = async () => (await all()).slice(0, 3);
  // exact: Im WordPress-Test gibt es aus dem API-Szenario auch „Kptest Anwärter“.
  const handle = rollen.getByRole('button', { name: 'Anwärter verschieben (ziehen oder Pfeiltasten)', exact: true });
  const saves = countOrderSaves(page, 'roles/order');
  let moves = 0;
  await handle.focus();
  for (let i = (await all()).indexOf('Anwärter'); i > 1; i--, moves++) {
    await page.keyboard.press('ArrowUp');
    await expect.poll(async () => (await all()).indexOf('Anwärter')).toBe(i - 1);
  }
  if ((await all()).indexOf('Anwärter') === 0) {
    await page.keyboard.press('ArrowDown');
    moves++;
  }
  await expect.poll(titles).toEqual(['Gast', 'Anwärter', 'Mitglied']);
  // Erst neu laden, wenn alles gespeichert ist (das Speichern läuft im Hintergrund nacheinander).
  await expect.poll(saves, { timeout: 15_000 }).toBe(moves);
  await page.reload();
  await expect.poll(titles).toEqual(['Gast', 'Anwärter', 'Mitglied']);

  await adminMenu(page, 'Mitglieder');
  await page.getByRole('button', { name: '+ Mitglied anlegen' }).click();
  await page.getByLabel('Vorname').fill('Anna');
  await page.getByLabel('Nachname').fill(last);
  await page.getByLabel('Rolle').selectOption({ label: 'Anwärter' });
  await page.getByRole('button', { name: 'Mitglied anlegen' }).click();
  const username = (await page.getByTestId('new-username').textContent())!.trim();
  const password = (await page.getByTestId('new-password').textContent())!.trim();

  await login(page, username, password);
  await expect(page.getByText('Vereinsabend')).toBeVisible(); // interner Kalender
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  // Unter „Meins“ nur das Konto, keine Daten aus dem Mitgliederbereich
  await openKonto(page);
  await expect(page.locator('.meins-menu')).toHaveCount(0);

  // Öffentliche Liste (ohne Anmeldung): Die Rolle steht wie ein Titel neben dem Namen.
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.locator('.tabbar').getByRole('button', { name: 'Mitglieder' }).click();
  await expect(page.locator('.directory .member-row', { hasText: last }).locator('.badge-candidate')).toHaveText('Anwärter');

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  // Zähler über „Mitglied anlegen“: Gruppen wie in der Anwesenheit
  await expect(page.locator('.member-counts')).toContainText(/Anwärter \d+/);
  // Filter und Sortierung sind zunächst eingeklappt.
  await expect(page.getByRole('button', { name: 'Filter und Sortierung' })).toHaveAttribute('aria-expanded', 'false');
  await expect(page.getByLabel('Sortierung')).toBeHidden();
  // Die Rolle steht wie ein Titel neben dem Namen, solange die Person noch aufzunehmen ist.
  await expect(page.locator('.row', { hasText: `${last}, Anna` }).locator('.badge-candidate')).toHaveText('Anwärter');
  await page.locator('.row', { hasText: `${last}, Anna` }).click();
  await memberAccount(page);
  await page.getByRole('button', { name: 'Als Mitglied aufnehmen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText(`${name} ist jetzt Mitglied`);
  await expect(page.getByRole('button', { name: 'Als Mitglied aufnehmen' })).toHaveCount(0);

  await login(page, username, password);
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.meins-menu')).toBeVisible();
});

test('Aufnahme: Voraussetzung mit UND/ODER und Gruppen an der Anwärter-Rolle', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { key?: string; label?: string }[] };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/event-kinds', 'PUT', { kinds: ['Versammlung', 'Arbeitsdienst'], hidden: [] })).status).toBe(200);
  const key = (await api('admin/roles', 'GET')).data.find((r) => r.label === 'Anwärter')?.key;
  expect(key).toBeTruthy();
  try {
    expect((await api(`admin/roles/${key}`, 'PATCH', { admission_rule: null })).status).toBe(200);
    await page.goto('/app/');
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Rollen', { exact: true }) })
      .click();
    const rollen = page.locator('#einstellungen-rollen');
    await rollen.getByRole('button', { name: 'Anwärter bearbeiten', exact: true }).click();
    const editor = rollen.locator('.rule-editor');
    await expect(editor.locator('.rule-sentence')).toHaveText('Ohne Voraussetzung');

    // 12 Monate UND (6 Versammlungen ODER 10 Arbeitsdienste)
    await editor.getByRole('button', { name: '+ Dauer' }).click();
    await editor.getByLabel('Mindestens so viele Monate als Anwärter').fill('12');
    await editor.getByRole('button', { name: '+ Gruppe' }).click();
    const group = editor.locator('.rule-group .rule-group');
    await expect(group.getByRole('button', { name: 'Eine reicht' })).toHaveAttribute('aria-pressed', 'true');
    await group.getByLabel('Mindestens so viele Teilnahmen („anwesend“)').fill('6');
    await group.getByRole('button', { name: '+ Teilnahmen' }).click();
    await group.getByLabel('Mindestens so viele Teilnahmen („anwesend“)').nth(1).fill('10');
    await group.getByLabel('an Terminen der Art').nth(1).selectOption('Arbeitsdienst');
    const sentence = 'Voraussetzung: 12 Monate als Anwärter und (6 Teilnahmen an „Versammlung“ oder 10 Teilnahmen an „Arbeitsdienst“)';
    await expect(editor.locator('.rule-sentence')).toHaveText(sentence);
    await shotsNarrowAndWide(page, 'aufnahme-regeln');
    await rollen.getByRole('button', { name: 'Speichern', exact: true }).click();
    await expect(page.locator('.toast')).toHaveText('Rolle gespeichert');

    // Gespeichert als Baum; beim nächsten Öffnen wieder da
    const saved = (await api('admin/roles', 'GET')).data.find((r) => r.key === key) as { admission_rule?: unknown };
    expect(saved.admission_rule).toEqual({
      type: 'group',
      op: 'and',
      items: [
        { type: 'duration', months: 12 },
        {
          type: 'group',
          op: 'or',
          items: [
            { type: 'attendance', kind: 'Versammlung', count: 6 },
            { type: 'attendance', kind: 'Arbeitsdienst', count: 10 },
          ],
        },
      ],
    });
    await rollen.getByRole('button', { name: 'Anwärter bearbeiten', exact: true }).click();
    await expect(rollen.locator('.rule-editor .rule-sentence')).toHaveText(sentence);
  } finally {
    await api(`admin/roles/${key}`, 'PATCH', { admission_rule: null });
    expect((await api('admin/event-kinds', 'PUT', { kinds: [], hidden: [] })).status).toBe(200);
  }
});

/** Navigation per API zurücksetzen (Standardnavigation, ohne eigene Namen und Startseiten), falls ein Test mittendrin scheitert. */
async function resetNavigation(page: Page) {
  await page.evaluate(async () => {
    const cfg = window.KOMPANIE_CONFIG!;
    await fetch(cfg.apiBase + 'admin/navigation', {
      method: 'PUT',
      headers: { [cfg.csrf.header]: cfg.csrf.token, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ navigation: null, guest_navigation: null, names: {}, start: {}, show_labels: true }),
    });
  });
}

test('Navigation einrichten (Issue #277): Untermenü umbenennen, Termine hineinschieben, für Mitglieder sichtbar, Standard wiederherstellen', async ({
  page,
}) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  try {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    const card = page.locator('#einstellungen-navigation');
    await expect(card.getByText('Zurzeit gilt die Standardnavigation', { exact: false })).toBeVisible();
    // Der Entwurf beginnt mit der Standardnavigation: Termine, News, Galerie und das Untermenü Intern.
    await expect(card.getByLabel('Name des Untermenüs')).toHaveValue('Intern');
    await card.getByLabel('Name des Untermenüs').fill('Verein');
    await card.getByLabel('Platz von Termine').selectOption({ label: 'Im Untermenü „Verein“' });
    await card.getByLabel('Platz von Punktekatalog').selectOption({ label: 'Nicht in der Navigation' });
    await expect(card.getByRole('heading', { name: 'Nicht in der Navigation' })).toBeVisible();
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();
    await expect(card.getByText('Zurzeit gilt eure eigene Navigation.')).toBeVisible();
    // Kein Baustein klebt am vorigen: Listen, Zwischenüberschriften, Felder der Startseite, beide Knöpfe unten und das
    // Untermenü (Felder, Liste, „Untermenü entfernen“).
    expect((await smallestStackGap(card)).gap).toBeGreaterThanOrEqual(12);
    expect((await smallestStackGap(card.locator('.nav-menu').first())).gap).toBeGreaterThanOrEqual(12);

    const tabbar = page.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Verein' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveCount(0);
    await expect(tabbar.getByRole('button', { name: 'Termine', exact: true })).toHaveCount(0);

    // Mitglied: dieselbe Leiste, nur was es sehen darf; Termine im Untermenü, „‹ Verein“ führt zurück.
    await login(page, 'mitglied1');
    await expect(tabbar.getByRole('button', { name: 'Termine', exact: true })).toHaveCount(0);
    await tabbar.getByRole('button', { name: 'Verein' }).click();
    await expect(page).toHaveURL(/#\/menue\/1$/);
    await expect(page.locator('.topbar-title')).toHaveText('Verein');
    const tiles = page.getByRole('navigation', { name: 'Verein' });
    await expect(tiles.getByRole('button', { name: 'Punktekatalog', exact: true })).toHaveCount(0);
    await tiles.getByRole('button', { name: 'Termine', exact: true }).click();
    await expect(page).toHaveURL(/#\/termine$/);
    await expect(page.getByText('Vereinsabend')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Verein' })).toHaveAttribute('aria-current', 'page');
    await page.getByRole('button', { name: '‹ Verein' }).click();
    await expect(page).toHaveURL(/#\/menue\/1$/);
    await shot(page, '40-navigation-untermenue');

    // Admin stellt die Standardnavigation wieder her.
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    await card.getByRole('button', { name: 'Standardnavigation wiederherstellen' }).click();
    await askOk(page);
    await expect(page.getByText('Standardnavigation wiederhergestellt')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Intern' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Termine', exact: true })).toBeVisible();
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD).catch(() => undefined);
    await resetNavigation(page).catch(() => undefined);
  }
});

test('Eigene Leiste für Gäste: Mitglieder unten statt unter „Intern“, Angemeldete behalten ihre Leiste', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  try {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    const card = page.locator('#einstellungen-navigation');
    // Eigene Navigation für alle: Punktekatalog raus, sonst wie der Standard (Mitglieder unter „Intern“).
    await card.getByLabel('Platz von Punktekatalog').selectOption({ label: 'Nicht in der Navigation' });
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();

    await card.getByRole('button', { name: 'Für Gäste', exact: true }).click();
    await expect(card.getByRole('button', { name: 'Für Gäste', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(card.getByText('Gäste sehen dieselbe Leiste wie Angemeldete', { exact: false })).toBeVisible();
    await card.getByLabel('Eigene Leiste für Gäste').check();
    // Der Entwurf beginnt als Kopie, Mitglieder stehen schon unten. Zur Auswahl steht nur, was Gäste sehen dürfen:
    // Dokumente und Punktekatalog hat die Rolle Gast nicht.
    await expect(card.getByLabel('Platz von Mitglieder')).toHaveValue('main');
    await expect(card.getByLabel('Platz von Dokumente')).toHaveCount(0);
    await expect(card.getByLabel('Platz von Punktekatalog')).toHaveCount(0);
    await expect(card.getByText('Nicht zur Auswahl, weil Gäste sie nicht sehen dürfen', { exact: false })).toContainText('Dokumente');
    expect((await smallestStackGap(card)).gap).toBeGreaterThanOrEqual(12);
    await card.getByRole('combobox', { name: /^Für Gäste/ }).selectOption({ label: 'Mitglieder' });
    // Auf die Antwort warten: Der Hinweis „Navigation gespeichert“ vom ersten Speichern steht noch da. Ohne das konnte die
    // Seite für Gäste schon die neue Leiste, aber noch nicht die Startseite haben (der Server speichert nacheinander).
    const saved = page.waitForResponse((r) => r.request().method() === 'PUT' && decodeURIComponent(r.url()).includes('/navigation'));
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    expect((await saved).ok()).toBe(true);

    // Admin (angemeldet): weiter „Intern“, Mitglieder nicht unten.
    const tabbar = page.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Intern' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveCount(0);

    // Gast ohne Anmeldung: Mitglieder unten und als Startseite. Ohne Abmelden über die App weiß der Service Worker nichts
    // vom Wechsel und zeigte zuerst die gespeicherte Seite des Admins; sie neu zu laden, verhindert evtl. die Grenze von
    // drei Neuladungen je Minute (pageReload.ts). Wie auf einem neuen Gerät: ohne gespeicherte Seiten.
    await page.evaluate(async () => {
      for (const key of await caches.keys()) await caches.delete(key);
    });
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-current', 'page');
    // Ohne Adresse leitet die App nur um, wenn die Startseite nicht schon der erste Punkt der Leiste ist (startRedirect in
    // App.tsx); sonst bleibt die Adresse ohne #/….
    const first = (
      (await tabbar.getByRole('button').first().getAttribute('aria-label')) ?? (await tabbar.getByRole('button').first().innerText())
    ).trim();
    await expect(page).toHaveURL(first === 'Mitglieder' ? /\/app\/$/ : /#\/mitglieder$/);
    await shot(page, '41-navigation-gaeste');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD).catch(() => undefined);
    await resetNavigation(page).catch(() => undefined);
  }
});

test('Navigation (Issue #362): Galerie umbenennen mit eigenem Symbol, Startseite für Gäste, nur Symbole', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  try {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    const card = page.locator('#einstellungen-navigation');
    const row = card.locator('.row-main').filter({ has: page.getByLabel('Platz von Galerie') });
    await row.getByText('Umbenennen').click();
    // Erst das Symbol: Mit dem neuen Namen heißt auch die Zeile anders („Platz von Fotos“).
    await row.getByLabel('Symbol').selectOption({ label: 'Kamera' });
    await row.getByLabel('Eigener Name (leer = Standard)').fill('Fotos');
    await card.getByRole('combobox', { name: /^Für Gäste/ }).selectOption({ label: 'Fotos' });
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();
    // Unverändert aus der Standardnavigation: Sie bleibt, nur mit dem neuen Namen.
    await expect(card.getByText('Zurzeit gilt die Standardnavigation', { exact: false })).toBeVisible();

    // Nach dem Neuladen heißt der Bereich überall „Fotos“; die Adresse bleibt #/galerie.
    const tabbar = page.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Fotos' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Galerie' })).toHaveCount(0);
    await tabbar.getByRole('button', { name: 'Fotos' }).click();
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect(page.locator('.topbar-title')).toHaveText('Fotos');

    // Gast: Die App öffnet auf der eingestellten Startseite.
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect(tabbar.getByRole('button', { name: 'Fotos' })).toHaveAttribute('aria-current', 'page');

    // Nur Symbole: Die Namen stehen weiter am Knopf (für Screenreader), aber nicht mehr sichtbar darunter.
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    await card.getByLabel('Namen unter den Symbolen zeigen').uncheck();
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.locator('.tabbar.tabbar-icons')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(tabbar.getByText('Meins', { exact: true })).toBeHidden();

    // Standardnavigation wiederherstellen setzt alles zurück.
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    await card.getByRole('button', { name: 'Standardnavigation wiederherstellen' }).click();
    await askOk(page);
    await expect(page.getByText('Standardnavigation wiederhergestellt')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Galerie' })).toBeVisible();
    await expect(page.locator('.tabbar.tabbar-icons')).toHaveCount(0);
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD).catch(() => undefined);
    await resetNavigation(page).catch(() => undefined);
  }
});

test('Intern: Knöpfe für Mitglieder, Dokumente, Brett, Dienstgrade und Punktekatalog, „‹ Intern“ führt zurück; ohne Anmeldung Mitglieder als eigener Tab', async ({
  page,
}) => {
  await login(page, 'mitglied1');
  const tabbar = page.locator('.tabbar');
  await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveCount(0);
  await expect(tabbar.getByRole('button', { name: 'Dokumente' })).toHaveCount(0);
  await tabbar.getByRole('button', { name: 'Intern' }).click();
  await expect(page).toHaveURL(/#\/intern$/);
  await expect(page.locator('.topbar-title')).toHaveText('Intern');
  const tiles = page.getByRole('navigation', { name: 'Intern' });
  // Unten höchstens fünf Punkte (mit Intern): Sponsoren passen nicht mehr und stehen vorn unter Intern.
  await expect(tiles.getByRole('listitem').getByRole('button')).toHaveText([
    'Sponsoren',
    'Mitglieder',
    'Dokumente',
    'Schwarzes Brett',
    'Dienstgrade',
    'Punktekatalog',
    'Arbeitsdienste',
  ]);

  await tiles.getByRole('button', { name: 'Dokumente', exact: true }).click();
  await expect(page).toHaveURL(/#\/dokumente$/);
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await tiles.getByRole('button', { name: 'Mitglieder', exact: true }).click();
  await expect(page).toHaveURL(/#\/mitglieder$/);
  await expect(page.locator('.directory .member-row').first()).toBeVisible();
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await expect(page).toHaveURL(/#\/intern$/);

  // Schwarzes Brett zum Lesen: gehört zu „Intern“ (wer schreibt, hat es in der Verwaltung; Test „Schwarzes Brett: Banner …“)
  await tiles.getByRole('button', { name: 'Schwarzes Brett', exact: true }).click();
  await expect(page).toHaveURL(/#\/brett$/);
  await expect(page.locator('.topbar-title')).toHaveText('Schwarzes Brett');
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await expect(page.getByRole('button', { name: 'Nachricht schreiben' })).toHaveCount(0);
  await page.getByRole('button', { name: '‹ Intern' }).click();

  // Nachschlagen: Dienstgrade und Punktekatalog (nur aktive Vorlagen, mit Punktzahl)
  await tiles.getByRole('button', { name: 'Dienstgrade', exact: true }).click();
  await expect(page).toHaveURL(/#\/dienstgrade$/);
  await expect(page.locator('.topbar-title')).toHaveText('Dienstgrade');
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await tiles.getByRole('button', { name: 'Punktekatalog', exact: true }).click();
  await expect(page).toHaveURL(/#\/punktekatalog$/);
  await expect(page.locator('.topbar-title')).toHaveText('Punktekatalog');
  await expect(page.locator('.card.row', { hasText: 'Teilnahme Sommerfest' }).locator('.row-value')).toHaveText('+5');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await expect(page).toHaveURL(/#\/intern$/);

  // Ohne Anmeldung nur die Mitglieder: kein „Intern“, die Mitglieder stehen unten als eigener Tab.
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveCount(0);
  await tabbar.getByRole('button', { name: 'Mitglieder' }).click();
  await expect(page).toHaveURL(/#\/mitglieder$/);
  await expect(page.locator('.directory .member-row').first()).toBeVisible();
  await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-current', 'page');
  await expect(page.getByRole('button', { name: '‹ Intern' })).toHaveCount(0);
  // Auch ein Link auf #/intern führt Gäste nicht auf eine leere Seite.
  await page.goto('/app/#/intern');
  await expect(page.locator('.admin-tiles')).toHaveCount(0);
  // Dienstgrade und Punktekatalog sind nur für Mitglieder.
  await page.goto('/app/#/punktekatalog');
  await expect(page.locator('.card.row', { hasText: 'Teilnahme Sommerfest' })).toHaveCount(0);
  await expect(tabbar.getByRole('button', { name: 'Dienstgrade' })).toHaveCount(0);
});

test('Mitgliederliste: Mitglied sieht alle Mitglieder mit Suche, ohne Punkte oder Rollen', async ({ page }) => {
  await login(page, 'mitglied1');
  await internMenu(page, 'Mitglieder');
  await expect(page.locator('.topbar-title')).toHaveText('Mitglieder');
  const list = page.locator('.directory .card-list');
  await expect(list.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
  await expect(list.locator('.member-row', { hasText: 'Verwalter' })).toBeVisible();
  // Zähler je Gruppe wie in der Verwaltung
  await expect(page.locator('.directory .member-counts')).toHaveText(/^Mitglieder? \d+/);
  await expect(list).not.toContainText(/Punkte|offen/);
  await page.getByLabel('Mitglied suchen').fill('mitglied2');
  await expect(list.locator('.member-row')).toHaveCount(1);
  await shot(page, '1-mitgliederliste');

  // Öffentlich (Issue #112): auch ohne Anmeldung, ebenfalls ohne Punkte
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await page.locator('.tabbar').getByRole('button', { name: 'Mitglieder' }).click();
  await expect(list.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
  await expect(list).not.toContainText(/Punkte|offen/);
});

test.describe('ohne Service Worker', () => {
  // page.route sieht Anfragen des Service Workers nicht
  test.use({ serviceWorkers: 'block' });

  test('Ehemalige: auf der Seite einer ehemaligen Person bleibt „Ehemalige“ markiert', async ({ page }) => {
    // Die Liste kommt aus dem Test, damit keine Daten zurückbleiben.
    await page.route(/directory\/former(?![\w/])/, (route) =>
      route.fulfill({
        json: [
          {
            id: 987654,
            name: 'Erwin Ehemalig',
            first_name: 'Erwin',
            last_name: 'Ehemalig',
            photo_url: null,
            founder: true,
            joined_year: '1985',
            left_year: '2010',
            joined_on: '1985-04-01',
            left_on: '2010',
          },
        ],
      }),
    );
    await page.goto('/app/#/mitglieder/ehemalige');
    const switcher = page.locator('.members-switch');
    const list = page.locator('.directory .card-list');
    await list.locator('.member-row', { hasText: 'Ehemalig, Erwin' }).locator('.member-row-open').click();
    await expect(page).toHaveURL(/#\/mitglieder\/987654$/);
    await expect(page.locator('.member-page')).toContainText('Ehemalig · Gründungsmitglied · 01.04.1985 – 2010');
    await expect(switcher.getByRole('button', { name: 'Ehemalige' })).toHaveAttribute('aria-pressed', 'true');
    await expect(switcher.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-pressed', 'false');

    // Bei Mitgliedern bleibt es „Mitglieder“
    await switcher.getByRole('button', { name: 'Mitglieder' }).click();
    await list.locator('.member-row', { hasText: 'Mitglied2' }).locator('.member-row-open').click();
    await expect(page.locator('.member-page').getByRole('heading', { name: 'Mitglied2' })).toBeVisible();
    await expect(switcher.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-pressed', 'true');
    await expect(switcher.getByRole('button', { name: 'Ehemalige' })).toHaveAttribute('aria-pressed', 'false');
  });
});

test('Ämter: pflegen in der Verwaltung, Zeitstrahl öffentlich im Tab Mitglieder', async ({ page }) => {
  const id = Date.now() % 1000000;
  const group = `Verein ${id}`;
  const office = `Kassenprüfer ${id}`;
  const former = `Erich Ehemalig${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  // Ein Ehemaliger mit Konto (Import wie aus einer Chronik), wählbar als Inhaber
  const formerId = await page.evaluate(async (name) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const headers = { [cfg.csrf.header]: cfg.csrf.token, 'Content-Type': 'application/json' };
    const csv = `vorname;nachname;eintritt;ausgeschieden;grund\n${name.split(' ').join(';')};1980;2010;ausgetreten`;
    await fetch(cfg.apiBase + 'members/former/import', {
      method: 'POST',
      headers,
      credentials: 'same-origin',
      body: JSON.stringify({ csv, apply: true }),
    });
    const list: { id: number; name: string }[] = await (
      await fetch(cfg.apiBase + 'members/former', { headers, credentials: 'same-origin' })
    ).json();
    return list.find((m) => m.name === name)?.id;
  }, former);
  expect(formerId).toBeTruthy();
  await adminMenu(page, 'Ämter');
  await page.getByLabel('Neue Gruppe').fill(group);
  await page.getByRole('button', { name: 'Gruppe anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Gruppe angelegt');
  const newOffice = page.locator('form', { hasText: 'Neues Amt' });
  await newOffice.getByLabel('Bezeichnung').fill(office);
  await newOffice.getByLabel('Gruppe').selectOption({ label: group });
  await newOffice.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Amt angelegt');
  await page.getByRole('button', { name: office, exact: true }).click();

  // Frühere Amtszeit mit einem Namen ohne Konto
  await page.getByRole('button', { name: 'Amtszeit eintragen' }).click();
  let form = page.locator('form', { hasText: 'Neue Amtszeit' });
  await form.getByLabel('Von (Jahr)').fill('1990');
  await form.getByLabel('Bis (leer: bis heute)').fill('2005');
  await form.getByLabel('Name', { exact: true }).fill(`Frieda Früher ${id}`);
  // Zweite Person: ein Ehemaliger mit Konto
  await form.getByRole('button', { name: 'Weitere Person' }).click();
  const formerRow = form.locator('.office-holder-row').nth(1);
  await formerRow.getByRole('combobox', { name: 'Profil' }).selectOption({ label: 'Ehemaliger' });
  await formerRow.getByRole('combobox', { name: 'Ehemaliger', exact: true }).selectOption({ label: former });
  await form.getByLabel(/Zusatz/).fill('Gründungsmitglied');
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Amtszeit eingetragen');
  // Beim Bearbeiten stehen beide wieder unter ihrem Profil
  await page.locator('.office-term-row', { hasText: '1990' }).getByRole('button', { name: 'Bearbeiten' }).click();
  form = page.locator('form', { hasText: 'Amtszeit bearbeiten' });
  await expect(form.locator('.office-holder-row').nth(0).getByRole('combobox', { name: 'Profil' })).toHaveValue('name');
  await expect(form.locator('.office-holder-row').nth(1).getByRole('combobox', { name: 'Profil' })).toHaveValue('former');
  await expect(form.getByRole('combobox', { name: 'Ehemaliger', exact: true })).toHaveValue(String(formerId));
  await form.getByRole('button', { name: 'Abbrechen' }).click();
  // Laufende Amtszeit mit einem Konto und einem zweiten Namen
  await page.getByRole('button', { name: 'Amtszeit eintragen' }).click();
  form = page.locator('form', { hasText: 'Neue Amtszeit' });
  await form.getByLabel('Von (Jahr)').fill('2020');
  await form.getByRole('combobox', { name: 'Profil' }).first().selectOption({ label: 'Mitglied' });
  await form.getByRole('combobox', { name: 'Mitglied', exact: true }).selectOption({ label: 'Mitglied1' });
  await form.getByRole('button', { name: 'Weitere Person' }).click();
  await form.locator('.office-holder-row').nth(1).getByLabel('Name', { exact: true }).fill(`Paul Partner ${id}`);
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Amtszeit eingetragen');
  await expect(page.locator('.office-term-row').first()).toContainText('seit 2020');
  // Abstände um „Amtszeit eintragen“ wie zwischen Karten, auch mit offenem Formular (Issue #179)
  const addTerm = page.getByRole('button', { name: 'Amtszeit eintragen' });
  expect(await gapBetween(page.locator('.office-term-row').last(), addTerm)).toBe(16);
  expect(await gapBetween(addTerm, page.locator('.btn-block + .card'))).toBe(16);
  await shotsNarrowAndWide(page, '1a-amt-bearbeiten');
  await addTerm.click();
  form = page.locator('form', { hasText: 'Neue Amtszeit' });
  expect(await gapBetween(page.locator('.office-term-row').last(), form)).toBe(16);
  expect(await gapBetween(form, page.locator('form.card:has-text("Neue Amtszeit") + .card'))).toBe(16);
  await shotsNarrowAndWide(page, '1a-amt-bearbeiten-neue-amtszeit');
  await form.getByRole('button', { name: 'Abbrechen' }).click();

  // Ohne Anmeldung: Zeitstrahl im Tab Mitglieder, laufende Amtszeit oben
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.locator('.tabbar').getByRole('button', { name: 'Mitglieder' }).click();
  await page.getByRole('button', { name: 'Ämter', exact: true }).click();
  await expect(page).toHaveURL(/#\/mitglieder\/aemter$/);
  const card = page.locator('.office-card', { hasText: office });
  await expect(card.locator('.office-summary-text')).toHaveText(`Mitglied1, Paul Partner ${id} · seit 2020`);
  await expect(card.locator('.office-meta')).toHaveText('Chronik seit 1990 · 2 Einträge');
  await card.locator('.office-head').click();
  // Laufende Amtszeit oben unter „Im Amt“, die frühere in der Chronik
  const spotlight = card.locator('.spotlight');
  await expect(spotlight.locator('.spotlight-person')).toHaveCount(2);
  await expect(spotlight).toContainText('seit 2020');
  const items = card.locator('.tl-item');
  await expect(items).toHaveCount(1);
  await expect(items.nth(0)).toContainText('1990–2005');
  await expect(items.nth(0)).toContainText('Gründungsmitglied');
  await expect(items.nth(0)).toContainText(former);
  await shot(page, '1b-aemter-zeitstrahl');
  if (SHOTS) {
    // Breiter Bildschirm: abwechselnd links und rechts
    await page.setViewportSize({ width: 1000, height: 900 });
    await shot(page, '1c-aemter-zeitstrahl-breit');
  }

  // Schmaler Bildschirm: nichts ragt seitlich heraus
  await page.setViewportSize({ width: 360, height: 740 });
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

  // Personen der Mitgliederliste: Tipp auf den Namen öffnet ihre Seite mit den Ämtern als Zeitstrahl
  await spotlight.getByRole('button', { name: /^Mitglied1/ }).click();
  await expect(page.locator('.member-page').getByRole('heading', { name: 'Mitglied1' })).toBeVisible();
  await expect(page.locator('.member-page .tl-item', { hasText: office })).toContainText('seit 2020');
  // Ebenso aus der Liste: ganze Zeile antippen, ohne eigenen Knopf
  await page.goto('/app/#/mitglieder/liste');
  await expect(page.locator('.member-row', { hasText: 'Mitglied1' }).getByRole('button', { name: 'Ämter' })).toHaveCount(0);
  await page.locator('.member-row', { hasText: 'Mitglied1' }).locator('.member-row-open').click();
  await expect(page).toHaveURL(/#\/mitglieder\/\d+$/);
  await expect(page.locator('.member-page .tl-item', { hasText: office })).toBeVisible();

  // Aufräumen (WordPress behält die Daten zwischen den Läufen)
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/verwaltung/aemter');
  await page.getByRole('button', { name: office, exact: true }).click();
  await page.getByRole('button', { name: 'Amt löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Amt gelöscht');
  await page.locator('.row', { hasText: group }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Gelöscht');
  const deleted = await page.evaluate(async (formerId) => {
    const cfg = window.KOMPANIE_CONFIG!;
    return (
      await fetch(cfg.apiBase + `members/${formerId}`, {
        method: 'DELETE',
        headers: { [cfg.csrf.header]: cfg.csrf.token },
        credentials: 'same-origin',
      })
    ).status;
  }, formerId);
  expect(deleted).toBeLessThan(300);
});

test('Ämter: Haken „Ehrung“ an der Amtszeit, einzelnes Jahr ohne Ehrung (Issue #180)', async ({ page }) => {
  const office = `Ehrentest ${Date.now() % 1000000}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Ämter');
  const newOffice = page.locator('form', { hasText: 'Neues Amt' });
  await newOffice.getByLabel('Bezeichnung').fill(office);
  await newOffice.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Amt angelegt');
  await page.getByRole('button', { name: office, exact: true }).click();

  const add = async (kind: 'period' | 'point', from: string, to: string, name: string, honor: boolean) => {
    await page.getByRole('button', { name: 'Amtszeit eintragen' }).click();
    const form = page.locator('form', { hasText: 'Neue Amtszeit' });
    await form.getByRole('combobox', { name: /^Art/ }).selectOption(kind);
    await form.getByLabel(kind === 'point' ? 'Jahr' : 'Von (Jahr)', { exact: true }).fill(from);
    if (to) await form.getByLabel('Bis (leer: bis heute)').fill(to);
    await form.getByLabel('Name', { exact: true }).fill(name);
    if (honor) await form.getByLabel(/^Ehrung/).check();
    await form.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Amtszeit eingetragen');
  };
  await expect(page.getByRole('button', { name: 'Amtszeit eintragen' })).toBeVisible();
  await page.getByRole('button', { name: 'Amtszeit eintragen' }).click();
  await expect(page.locator('form', { hasText: 'Neue Amtszeit' }).getByRole('combobox', { name: /^Art/ }).locator('option')).toHaveText([
    'Zeitraum (von–bis oder bis heute)',
    'Einzelnes Jahr',
  ]);
  await page.locator('form', { hasText: 'Neue Amtszeit' }).getByRole('button', { name: 'Abbrechen' }).click();
  await add('point', '2019', '', 'Karl König', false);
  await add('point', '2008', '', 'Gustav Gans', true);
  await add('period', '2000', '2004', 'Ida Igel', true);
  // Der Haken steht beim Bearbeiten wieder da
  await page.locator('.office-term-row', { hasText: '2008' }).getByRole('button', { name: 'Bearbeiten' }).click();
  const edit = page.locator('form', { hasText: 'Amtszeit bearbeiten' });
  await expect(edit.getByLabel(/^Ehrung/)).toBeChecked();
  await edit.getByRole('button', { name: 'Abbrechen' }).click();
  await page.locator('.office-term-row', { hasText: '2019' }).getByRole('button', { name: 'Bearbeiten' }).click();
  await expect(page.locator('form', { hasText: 'Amtszeit bearbeiten' }).getByLabel(/^Ehrung/)).not.toBeChecked();
  await page.locator('form', { hasText: 'Amtszeit bearbeiten' }).getByRole('button', { name: 'Abbrechen' }).click();

  // Öffentlicher Zeitstrahl: Stern und Abzeichen nur mit dem Haken, bei jeder Art
  await page.goto('/app/#/mitglieder/aemter');
  const card = page.locator('.office-card', { hasText: office });
  await card.locator('.office-head').click();
  const item = (text: string) => card.locator('.tl-item', { hasText: text });
  await expect(item('Karl König')).not.toHaveClass(/\bhonor\b/);
  await expect(item('Karl König').locator('.timeline-honor')).toHaveCount(0);
  await expect(item('Karl König').locator('.tl-dot')).toHaveText('');
  await expect(item('Gustav Gans')).toHaveClass(/\bhonor\b/);
  await expect(item('Gustav Gans').locator('.timeline-honor')).toHaveText('Ehrung');
  await expect(item('Gustav Gans').locator('.tl-dot')).toHaveText('★');
  await expect(item('Ida Igel').locator('.timeline-honor')).toHaveText('Ehrung');
  await expect(item('Ida Igel')).toContainText('4 Jahre');

  await page.goto('/app/#/verwaltung/aemter');
  await page.getByRole('button', { name: office, exact: true }).click();
  await page.getByRole('button', { name: 'Amt löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Amt gelöscht');
});

test('Nicht gespeicherte Eingaben: Rückfrage vor dem Verlassen, mit Tab und mit „Zurück“', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Ämter');
  const field = page.locator('form', { hasText: 'Neues Amt' }).getByLabel('Bezeichnung');
  await field.fill('Nur getippt');
  const ask = page.locator('.ask-dialog');

  // Tab unten: Rückfrage, Abbrechen bleibt mit der Eingabe auf der Seite
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(ask).toContainText('noch nicht gespeichert');
  await askCancel(page);
  await expect(page).toHaveURL(/#\/verwaltung\/aemter/);
  await expect(field).toHaveValue('Nur getippt');

  // „Zurück“: ebenso, Bleiben und dann Verlassen
  await page.goBack();
  await expect(ask).toContainText('noch nicht gespeichert');
  await askCancel(page);
  await expect(page).toHaveURL(/#\/verwaltung\/aemter/);
  await expect(field).toHaveValue('Nur getippt');
  await page.goBack();
  await askOk(page);
  await expect(page).toHaveURL(/#\/verwaltung\/einrichtungen$/);

  // Nach dem Speichern keine Rückfrage
  await page.locator('.admin-tiles').getByRole('button', { name: 'Ämter', exact: true }).click();
  const office = `Ohne Rückfrage ${Date.now() % 1000000}`;
  await field.fill(office);
  await page.locator('form', { hasText: 'Neues Amt' }).getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Amt angelegt');
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(page).toHaveURL(/#\/meins/);
  await expect(ask).toHaveCount(0);
  await page.goto('/app/#/verwaltung/aemter');
  await page.getByRole('button', { name: office, exact: true }).click();
  await page.getByRole('button', { name: 'Amt löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Amt gelöscht');
});

test('Ämter: gemeinsame Amtszeiten einer Gruppe mit Gruppenbild, öffentlich als Karte (Issue #282)', async ({ page }) => {
  const n = Date.now() % 1000000;
  const group = `Königshaus ${n}`;
  const offices = [`Majestät ${n}`, `Adjutant ${n}`];
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Ämter');
  await page.getByLabel('Neue Gruppe').fill(group);
  await page.getByRole('button', { name: 'Gruppe anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Gruppe angelegt');
  const newOffice = page.locator('form', { hasText: 'Neues Amt' });
  for (const office of offices) {
    await newOffice.getByLabel('Bezeichnung').fill(office);
    await newOffice.getByLabel('Gruppe').selectOption({ label: group });
    await newOffice.getByRole('button', { name: 'Anlegen' }).click();
    await expect(page.locator('.toast')).toHaveText('Amt angelegt');
  }
  const groupRow = page.locator('li.card', { hasText: group }).filter({ has: page.getByLabel('Amtszeiten gemeinsam') });
  // Gesteuert: der Haken steht erst, wenn der Server die Änderung bestätigt hat
  await groupRow.getByLabel('Amtszeiten gemeinsam').click();
  await expect(page.locator('.toast')).toHaveText('Gemeinsame Amtszeiten an');
  await expect(groupRow.getByLabel('Amtszeiten gemeinsam')).toBeChecked();
  // Einzahl der Gruppe: steht über einer einzelnen gemeinsamen Amtszeit
  const singular = `Hofstaat ${n}`;
  await groupRow.getByRole('button', { name: 'Bearbeiten' }).click();
  const groupForm = page.locator('form', { has: page.getByLabel(/^Einzahl/) });
  await groupForm.getByLabel(/^Einzahl/).fill(singular);
  await groupForm.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await expect(groupRow).toContainText(`Einzahl: ${singular}`);

  const admin = page.locator('.office-admin-group', { hasText: group }).locator('.joint-admin');
  await expect(admin).toContainText('Noch keine gemeinsamen Amtszeiten.');
  await admin.getByRole('button', { name: 'Neue gemeinsame Amtszeit' }).click();
  const form = admin.locator('form.joint-term-form');
  await form.getByLabel('Von (Jahr)', { exact: true }).fill('2023');
  await form.locator('input[type=file]').setInputFiles(PNG);
  await expect(form.locator('img.joint-term-form-image')).toBeVisible();
  const holders = [`Anna ${n}`, `Bernd ${n}`];
  for (const [i, office] of offices.entries()) {
    const set = form.locator('fieldset', { hasText: office });
    await set.getByRole('button', { name: 'Person hinzufügen' }).click();
    await set.getByLabel('Name', { exact: true }).fill(holders[i]);
  }
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gemeinsame Amtszeit angelegt');
  await expect(admin.locator('li.card')).toContainText(`${offices[0]}: ${holders[0]}`);
  await expect(admin.locator('li.card')).toContainText(`${offices[1]}: ${holders[1]}`);
  // Eine frühere gemeinsame Amtszeit: steht öffentlich eingeklappt da
  await admin.getByRole('button', { name: 'Neue gemeinsame Amtszeit' }).click();
  const earlier = admin.locator('form.joint-term-form');
  await earlier.getByLabel('Von (Jahr)', { exact: true }).fill('2020');
  await earlier.getByLabel('Bis (leer: bis heute)').fill('2022');
  const former = `Clara ${n}`;
  const firstSet = earlier.locator('fieldset', { hasText: offices[0] });
  await firstSet.getByRole('button', { name: 'Person hinzufügen' }).click();
  await firstSet.getByLabel('Name', { exact: true }).fill(former);
  await earlier.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gemeinsame Amtszeit angelegt');
  await expect(admin.locator('li.card')).toHaveCount(2);

  // Einzahl des ersten Amts: steht auf der Karte statt seiner Bezeichnung
  const officeSingular = `König ${n}`;
  const patched = await page.evaluate(
    async ({ title, singular }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const headers = { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token };
      const all = await (await fetch(cfg.apiBase + 'offices', { credentials: 'same-origin' })).json();
      const o = (all.offices as { id: number; title: string }[]).find((x) => x.title === title)!;
      const r = await fetch(cfg.apiBase + `offices/${o.id}`, {
        method: 'PATCH',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify({ singular }),
      });
      return r.status;
    },
    { title: offices[0], singular: officeSingular },
  );
  expect(patched).toBeLessThan(300);

  // Öffentlich: eine Karte je gemeinsame Amtszeit mit Bild und den Personen je Amt
  await page.goto('/app/#/mitglieder/aemter');
  await expect(page.locator('.office-group h2', { hasText: group })).toBeVisible();
  const card = page.locator('.joint-term', { hasText: `${singular} seit 2023` });
  await expect(card.locator('.joint-term-title')).toContainText(`${singular} seit 2023`);
  await expect(card.locator('.joint-term-title')).toContainText('aktuell');
  await expect(card.locator('img.joint-term-image')).toBeVisible();
  expect(await card.locator('img.joint-term-image').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
  await expect(card.locator('.joint-term-offices > div', { hasText: officeSingular }).locator('dd')).toContainText(holders[0]);
  await expect(card.locator('.joint-term-offices dt', { hasText: offices[0] })).toHaveCount(0);
  await expect(card.locator('.joint-term-offices > div', { hasText: offices[1] }).locator('dd')).toContainText(holders[1]);
  // Die laufende ist aufgeklappt, die frühere zu: nur Jahre und Namen, ein Tipp auf den Kopf klappt sie auf und zu
  const current = card;
  await expect(current.locator('.joint-term-head')).toHaveAttribute('aria-expanded', 'true');
  const past = page.locator('.joint-term', { hasText: `${singular} 2020–2022` });
  const pastHead = past.locator('.joint-term-head');
  await expect(pastHead).toHaveAttribute('aria-expanded', 'false');
  await expect(pastHead).toContainText(former);
  await expect(past.locator('.joint-term-offices')).toHaveCount(0);
  await pastHead.click();
  await expect(pastHead).toHaveAttribute('aria-expanded', 'true');
  await expect(past.locator('.joint-term-offices > div', { hasText: officeSingular }).locator('dd')).toContainText(former);
  await current.locator('.joint-term-head').click();
  await expect(current.locator('.joint-term-offices')).toHaveCount(0);
  // „Alle aufklappen“ öffnet auch die gemeinsamen Amtszeiten, „Alle zuklappen“ schließt sie
  await page.getByRole('button', { name: 'Alle aufklappen' }).click();
  await expect(current.locator('.joint-term-head')).toHaveAttribute('aria-expanded', 'true');
  await expect(pastHead).toHaveAttribute('aria-expanded', 'true');
  await page.getByRole('button', { name: 'Alle zuklappen' }).click();
  await expect(current.locator('.joint-term-head')).toHaveAttribute('aria-expanded', 'false');
  await expect(pastHead).toHaveAttribute('aria-expanded', 'false');

  // Aufräumen: gemeinsame Amtszeiten, Ämter und Gruppe löschen
  await page.goto('/app/#/verwaltung/aemter');
  const jointAdmin = page.locator('.office-admin-group', { hasText: group }).locator('.joint-admin');
  for (let left = 2; left > 0; left--) {
    await jointAdmin.getByRole('button', { name: 'Löschen' }).first().click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
    await expect(jointAdmin.locator('li.card')).toHaveCount(left - 1);
  }
  for (const office of offices) {
    await page.getByRole('button', { name: office, exact: true }).click();
    await page.getByRole('button', { name: 'Amt löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Amt gelöscht');
  }
  await page.locator('li.card', { hasText: group }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Gelöscht');
});

test('Ämter: Foto für eine Person ohne Profil, öffentlich im Zeitstrahl, Übernahme in eine spätere Amtszeit (Issue #283)', async ({
  page,
}) => {
  const n = Date.now() % 1000000;
  const office = `Hofdamen ${n}`;
  const name = `Erika ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Ämter');
  const newOffice = page.locator('form', { hasText: 'Neues Amt' });
  await newOffice.getByLabel('Bezeichnung').fill(office);
  await newOffice.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Amt angelegt');
  await page.getByRole('button', { name: office, exact: true }).click();

  await page.getByRole('button', { name: 'Amtszeit eintragen' }).click();
  let form = page.locator('form', { hasText: 'Neue Amtszeit' });
  await form.getByLabel('Von (Jahr)', { exact: true }).fill('2010');
  await form.getByLabel('Bis (leer: bis heute)').fill('2012');
  await form.getByLabel('Name', { exact: true }).fill(name);
  await expect(form.getByRole('button', { name: 'Foto von früher übernehmen' })).toHaveCount(0);
  await form.getByLabel(`Foto von ${name}`).setInputFiles(PNG);
  await expect(form.locator('.office-holder-photo img')).toBeVisible();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Amtszeit eingetragen');

  // Spätere Amtszeit mit demselben Namen: Foto von früher übernehmen
  await page.getByRole('button', { name: 'Amtszeit eintragen' }).click();
  form = page.locator('form', { hasText: 'Neue Amtszeit' });
  await form.getByLabel('Von (Jahr)', { exact: true }).fill('2020');
  await form.getByLabel('Name', { exact: true }).fill(name.toUpperCase());
  await form.getByRole('button', { name: 'Foto von früher übernehmen' }).click();
  await expect(form.locator('.office-holder-photo img')).toBeVisible();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Amtszeit eingetragen');

  // Zeitstrahl: das Foto bei beiden Amtszeiten (ohne Anmeldung prüft OfficeHolderPhotoTest)
  await page.goto('/app/#/mitglieder/aemter');
  const card = page.locator('.office-card', { hasText: office });
  await card.locator('.office-head').click();
  const photos = card.locator('.spotlight-avatar img, .holder-chip .member-avatar img');
  await expect(photos).toHaveCount(2);
  expect(await photos.first().evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth)).toBeGreaterThan(0);

  await page.goto('/app/#/verwaltung/aemter');
  await page.getByRole('button', { name: office, exact: true }).click();
  await page.getByRole('button', { name: 'Amt löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Amt gelöscht');
});

test('Galerie: Album nur in der App anlegen, Bilder hochladen, ändern und löschen (Issue #285)', async ({ page }) => {
  const n = Date.now() % 1000000;
  const title = `Sommerfest ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/galerie');
  const section = page.locator('#einstellungen-galerie-alben');
  await expect(page.getByLabel('Quelle')).toHaveValue('drive');
  const form = section.locator('form', { hasText: 'Neues Album in der App' });
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Jahr').fill('2026');
  await form.getByRole('button', { name: 'Album anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Album angelegt');
  const item = section.locator('.gallery-album-item', { hasText: title });
  await expect(item).toContainText('nur in der App · 0 hochgeladen');

  // Zwei Bilder auf einmal, eines davon später löschen
  await item.getByLabel(`Bilder oder Videos in ${title} hochladen`).setInputFiles([PNG, { ...PNG, name: 'zweites.png' }]);
  await expect(page.locator('.toast')).toHaveText('2 Bilder hochgeladen');
  await expect(item.locator('.gallery-upload')).toHaveCount(2);
  await expect(item).toContainText('2 hochgeladen');

  // Ein Video (Issue #350): in Stücken hochgeladen, mit Standbild als Vorschau, in der Galerie abspielbar
  await item.getByLabel(`Bilder oder Videos in ${title} hochladen`).setInputFiles([WEBM]);
  await expect(page.locator('.toast')).toHaveText('1 Video hochgeladen');
  await expect(item.locator('.gallery-upload')).toHaveCount(3);
  const albumId = await page.evaluate(async (title) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + 'admin/gallery/albums', {
      credentials: 'same-origin',
      headers: { [cfg.csrf.header]: cfg.csrf.token },
    });
    return ((await res.json()) as { albums: { id: number; title: string }[] }).albums.find((a) => a.title === title)!.id;
  }, title);
  const video = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const album = (await (
      await fetch(cfg.apiBase + `gallery/${id}`, { credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } })
    ).json()) as {
      photos: { type: string; video?: string; mime?: string; width: number; height: number; duration?: number }[];
    };
    const v = album.photos.find((p) => p.type === 'video')!;
    const res = await fetch(v.video!, { headers: { Range: 'bytes=0-3' } });
    return {
      status: res.status,
      bytes: [...new Uint8Array(await res.arrayBuffer())],
      mime: v.mime,
      size: [v.width, v.height],
      duration: v.duration,
    };
  }, albumId);
  expect(video).toEqual({ status: 206, bytes: [0x1a, 0x45, 0xdf, 0xa3], mime: 'video/webm', size: [160, 90], duration: 2 });
  await item.locator('.gallery-upload', { hasText: 'clip.webm' }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Video gelöscht');
  await expect(item.locator('.gallery-upload', { hasText: 'foto.jpg' })).toBeVisible();
  await item.locator('.gallery-upload', { hasText: 'zweites.jpg' }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Bild gelöscht');
  await expect(item.locator('.gallery-upload')).toHaveCount(1);

  await item.getByLabel('Titel des Albums').fill(`${title} neu`);
  await item.getByRole('button', { name: 'Album speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await expect(section.locator('.gallery-album-head', { hasText: `${title} neu` })).toBeVisible();

  await item.getByRole('button', { name: 'Album löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Album gelöscht');
  await expect(section.locator('.gallery-album-item', { hasText: title })).toHaveCount(0);
});

test('Galerie: Knöpfe zum Herunterladen für ein Bild und das Album als ZIP, nur wenn eingeschaltet', async ({ page }) => {
  const n = Date.now() % 1000000;
  const title = `Download ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: number } };
      },
      [path, method, body] as const,
    );
  const albumId = (await api('admin/gallery/albums', 'POST', { title, year: 2026 })).data.id!;
  const upload = await api(`admin/gallery/albums/${albumId}/photos`, 'POST', {
    file: { name: 'foto.png', data: PNG.buffer.toString('base64') },
  });
  expect(upload.status).toBe(201);
  try {
    // Aus (Vorgabe): keine Knöpfe
    await page.goto(`/app/#/galerie/${albumId}`);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(1);
    await expect(page.getByRole('button', { name: /Album herunterladen/ })).toHaveCount(0);

    // Einschalten unter Einstellungen → Galerie
    await page.goto('/app/#/einstellungen/galerie');
    const toggle = page.getByLabel(/Knöpfe zum Herunterladen zeigen/);
    await expect(toggle).not.toBeChecked();
    await toggle.check();
    await page.locator('#einstellungen-galerie').getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');

    await page.goto(`/app/#/galerie/${albumId}`);
    const zipButton = page.getByRole('button', { name: 'Album herunterladen (1 Bild, ZIP)' });
    // Runder Icon-Knopf in der Reihe direkt neben Einreichen: Anzahl nur im Namen und Tooltip, nicht als Text
    await expect(zipButton).toHaveText('');
    await expect(zipButton).toHaveAttribute('title', 'Album herunterladen (1 Bild, ZIP)');
    await expect(page.locator('.gallery-actions .album-download-btn svg')).toBeVisible();
    const row = page.locator('.gallery-actions > button');
    const names = await row.evaluateAll((els) => els.map((el) => el.getAttribute('aria-label')));
    const at = names.indexOf('Album herunterladen (1 Bild, ZIP)');
    // Reihenfolge: Einreichen (nur mit Haken „Einreichen erlauben“), Herunterladen, Album bearbeiten
    expect(names.slice(0, at)).toEqual(
      names.includes('Bilder und Videos in dieses Album einreichen') ? ['Bilder und Videos in dieses Album einreichen'] : [],
    );
    expect(names[at + 1]).toBe('Album bearbeiten');
    await expect(page.getByText(/WLAN/)).toHaveCount(0);
    const [zip] = await Promise.all([page.waitForEvent('download'), zipButton.click()]);
    expect(zip.suggestedFilename()).toBe(`${title} 2026.zip`);
    const bytes = readFileSync((await zip.path())!);
    expect(bytes.subarray(0, 4).toString('latin1')).toBe('PK\x03\x04');
    expect(bytes.includes(Buffer.from('foto.jpg'))).toBe(true);
    await expect(page.locator('.album-download [role=status]')).toHaveText('1 Datei gespeichert.');

    await page.locator('.photo-grid .photo').first().click();
    const [single] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Bild herunterladen' }).click()]);
    expect(single.suggestedFilename()).toBe('foto.jpg');
    const jpeg = readFileSync((await single.path())!);
    expect(jpeg.subarray(0, 2).toString('hex')).toBe('ffd8');
  } finally {
    expect((await api('admin/settings', 'PATCH', { gallery_downloads: '0' })).status).toBe(200);
    expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
  }
});

test('Galerie verwalten: Bilder auswählen, verschieben und löschen, Alben ins andere Jahr setzen und löschen', async ({ page }) => {
  const n = Date.now() % 1000000;
  const from = `Alt ${n}`;
  const to = `Neu ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: number } };
      },
      [path, method, body] as const,
    );
  const fromId = (await api('admin/gallery/albums', 'POST', { title: from, year: 2026 })).data.id!;
  const toId = (await api('admin/gallery/albums', 'POST', { title: to, year: 2026 })).data.id!;
  for (const name of ['eins.png', 'zwei.png', 'drei.png']) {
    expect(
      (await api(`admin/gallery/albums/${fromId}/photos`, 'POST', { file: { name, data: PNG.buffer.toString('base64') } })).status,
    ).toBe(201);
  }
  try {
    // Zwei auswählen und ins andere Album verschieben
    await page.goto(`/app/#/galerie/${fromId}`);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(3);
    // Langes Drücken auf ein Bild beginnt das Auswählen, mit diesem Bild; danach genügt Tippen
    await page.getByRole('button', { name: 'Bild 1 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await expect(page.locator('.lightbox')).toHaveCount(0);
    await expect(page.locator('.gallery-select-bar')).toContainText('1 Bild oder Video gewählt');
    // Kein Knopf zum Beenden: Ist nichts mehr gewählt, endet das Auswählen von selbst; Escape (bzw. Zurück) ebenso
    await expect(page.getByRole('button', { name: /^(Auswählen|Fertig)$/ })).toHaveCount(0);
    await page.getByRole('button', { name: 'Bild 1 wählen' }).click();
    await expect(page.locator('.gallery-select-bar')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Bild 1 öffnen' })).toBeVisible();
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.keyboard.press('Escape');
    await expect(page.locator('.gallery-select-bar')).toHaveCount(0);
    await page.getByRole('button', { name: 'Bild 1 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.getByRole('button', { name: 'Bild 2 wählen' }).click();
    await expect(page.locator('.gallery-select-bar')).toContainText('2 Bilder und Videos gewählt');
    // Knöpfe der Leiste nur mit Symbol: Name als aria-label und Tooltip, kein sichtbarer Text
    const moveButton = page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' });
    await expect(moveButton).toHaveText('');
    await expect(moveButton).toHaveAttribute('title', 'Verschieben');
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' }).click();
    const sheet = page.locator('.sheet', { hasText: '2 Bilder und Videos verschieben' });
    // „Zurück“ des Geräts schließt zuerst das Fenster (das Auswählen bleibt), dann das Auswählen, erst dann die Seite.
    const albumUrl = page.url();
    await expect(sheet).toBeVisible();
    await page.goBack();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('.gallery-select-bar')).toContainText('2 Bilder und Videos gewählt');
    expect(page.url()).toBe(albumUrl);
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' }).click();
    // Mit ✕ geschlossen bleibt kein Eintrag übrig: Das nächste „Zurück“ beendet das Auswählen.
    await sheet.getByRole('button', { name: 'Schließen' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    // Die App nimmt den Eintrag des Fensters gleich danach weg (ein Mensch drückt nicht innerhalb von Millisekunden).
    await page.waitForFunction(() => (history.state as { backLayers?: number } | null)?.backLayers === 1);
    await page.goBack();
    await expect(page.locator('.gallery-select-bar')).toHaveCount(0);
    expect(page.url()).toBe(albumUrl);
    await page.getByRole('button', { name: 'Bild 1 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.getByRole('button', { name: 'Bild 2 wählen' }).click();
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' }).click();
    await sheet.getByLabel('In das Album').selectOption({ label: to });
    await sheet.getByRole('button', { name: 'Verschieben' }).click();
    await expect(page.locator('.toast')).toHaveText(`2 Bilder und Videos nach „${to}“ verschoben`);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(1);

    // Großansicht: „Zurück“ schließt erst die Rückfrage bzw. das Fenster zum Verschieben, die Großansicht bleibt offen.
    await page.locator('.photo-grid .photo').first().click();
    await page.locator('.lb-count').getByRole('button', { name: 'Verschieben' }).click();
    await expect(page.locator('.sheet', { hasText: '1 Bild oder Video verschieben' })).toBeVisible();
    await page.goBack();
    await expect(page.locator('.sheet')).toHaveCount(0);
    await expect(page.locator('.lightbox')).toHaveCount(1);
    await page.locator('.lb-count').getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.ask-dialog')).toBeVisible();
    await page.goBack();
    await expect(page.locator('.ask-dialog')).toHaveCount(0);
    await expect(page.locator('.lightbox')).toHaveCount(1);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(1);

    // Das letzte in der Großansicht löschen: Das Album ist leer, zurück zur Übersicht
    await page.locator('.lb-count').getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.ask-dialog')).toContainText('1 Bild oder Video löschen?');
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
    await expect(page).toHaveURL(/#\/galerie$/);
    // Das leere Album ist durch die Übersicht ersetzt: „Zurück“ führt nicht dorthin.
    await page.goBack();
    await expect(page).not.toHaveURL(new RegExp(`#/galerie/${fromId}$`));
    await page.goto('/app/#/galerie');

    // Übersicht: Album wählen, ins Jahr 2025 setzen, dann löschen
    await page.locator('.album-card', { hasText: to }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect(page.locator('.gallery-select-bar')).toContainText('1 Album gewählt');
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Jahr ändern' }).click();
    await askOk(page, '2025');
    await expect(page.locator('.toast')).toHaveText('Album ins Jahr 2025 gesetzt');
    await expect(
      page.locator('section', { has: page.locator('h2', { hasText: '2025' }) }).locator('.album-card', { hasText: to }),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Alben auswählen' })).toHaveCount(0);
    await page.locator('.album-card', { hasText: to }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.ask-dialog')).toContainText(`Album „${to}“ löschen? Dabei werden 2 Bilder und Videos mitgelöscht.`);
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Album gelöscht');
    await expect(page.locator('.album-card', { hasText: to })).toHaveCount(0);
  } finally {
    await api(`admin/gallery/albums/${fromId}`, 'DELETE');
    await api(`admin/gallery/albums/${toId}`, 'DELETE');
  }
});

test('Galerie: Link auf ein Bild aus der Großansicht teilen, öffnet das Bild; intern nur nach Anmeldung', async ({ page }) => {
  const title = `Bildlink ${Date.now() % 1000000}`;
  // Teilen-Menü des Geräts nachgestellt: Was die App teilt, landet in window.__shared.
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'share', {
      configurable: true,
      value: async (data: ShareData) => {
        (window as unknown as { __shared: ShareData }).__shared = data;
      },
    });
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: number; photos?: { id: number }[] } };
      },
      [path, method, body] as const,
    );
  const albumId = (await api('admin/gallery/albums', 'POST', { title, year: 2026 })).data.id!;
  for (const name of ['a-eins.png', 'b-zwei.png']) {
    expect(
      (await api(`admin/gallery/albums/${albumId}/photos`, 'POST', { file: { name, data: PNG.buffer.toString('base64') } })).status,
    ).toBe(201);
  }
  try {
    const second = (await api(`gallery/${albumId}`, 'GET')).data.photos![1].id;
    await page.goto(`/app/#/galerie/${albumId}`);
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).click();
    const share = page.locator('.lightbox .lb-share');
    await expect(share).toHaveAttribute('title', 'Link zu diesem Bild teilen');
    await expect(share).toHaveAccessibleName('Link zu diesem Bild teilen');
    await share.click();
    const sharedData = () => page.evaluate(() => (window as unknown as { __shared?: ShareData }).__shared ?? null);
    await expect.poll(sharedData).not.toBeNull();
    const shared = (await sharedData())!;
    expect(shared.url).toMatch(new RegExp(`/app/#/galerie/${albumId}/bild/${second}$`));
    expect(shared.title).toContain(title);

    // Der Link öffnet das Bild groß; die Adresse wird die des Albums, Schließen führt ins Album.
    await page.goto('/app/#/galerie');
    await page.goto(shared.url!);
    await expect(page.locator('.lb-count')).toContainText('2 / 2');
    await expect(page).toHaveURL(new RegExp(`#/galerie/${albumId}$`));
    await page.keyboard.press('Escape');
    await expect(page.locator('.lightbox')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Bild 2 öffnen' })).toBeVisible();

    // Intern: Gäste sehen das Bild nicht, nur den Hinweis mit Anmelden
    expect((await api(`gallery/photos/${second}`, 'PATCH', { intern: true })).status).toBe(200);
    page.on('console', (m) => console.log('CONSOLE', m.type(), m.text()));
    page.on('pageerror', (e) => console.log('PAGEERROR', e.message, e.stack));
    await page.context().clearCookies();
    await page.goto('/app/');
    await page.goto(shared.url!);
    await expect(page.locator('.login-first')).toContainText('nur für angemeldete Mitglieder');
    await expect(page.locator('.lightbox')).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/galerie/${albumId}/bild/${second}$`));
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
  }
});

test('Galerie verwalten: Titelbild eines Albums in der Großansicht wählen und zurück auf automatisch', async ({ page }) => {
  const title = `Titelbild ${Date.now() % 1000000}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: number; photos?: { thumb: string }[] } };
      },
      [path, method, body] as const,
    );
  const albumId = (await api('admin/gallery/albums', 'POST', { title, year: 2026 })).data.id!;
  for (const name of ['a-eins.png', 'b-zwei.png']) {
    expect(
      (await api(`admin/gallery/albums/${albumId}/photos`, 'POST', { file: { name, data: PNG.buffer.toString('base64') } })).status,
    ).toBe(201);
  }
  try {
    // Titelbild der Übersicht im Vergleich zu den Bildern des Albums (beide zur selben Zeit abgefragt: Adressen ändern
    // sich, sobald ein Bild aufbereitet ist): 0 = erstes, 1 = zweites
    const coverIndex = async () => {
      const overview = (await api('gallery', 'GET')).data as unknown as { years: { albums: { id: number; cover: string }[] }[] };
      const cover = overview.years.flatMap((y) => y.albums).find((a) => a.id === albumId)?.cover;
      return (await api(`gallery/${albumId}`, 'GET')).data.photos!.findIndex((p) => p.thumb === cover);
    };
    await expect.poll(coverIndex).toBe(0);
    await page.goto('/app/#/galerie');
    await expect(page.locator('.album-card', { hasText: title }).locator('.album-cover img')).toBeVisible();

    await page.goto(`/app/#/galerie/${albumId}`);
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).click();
    const coverButton = page.locator('.lb-count').getByRole('button', { name: 'Als Titelbild des Albums verwenden' });
    await expect(coverButton).toHaveAttribute('title', 'Als Titelbild des Albums verwenden');
    await coverButton.click();
    await expect(page.locator('.toast')).toHaveText('Titelbild gewählt');
    await expect(page.locator('.lb-count')).toContainText('Titelbild');
    await expect(page.locator('.lb-count').getByRole('button', { name: 'Titelbild wieder automatisch wählen' })).toBeVisible();
    await expect.poll(coverIndex).toBe(1);

    // Noch einmal getippt: wieder automatisch
    await page.goto(`/app/#/galerie/${albumId}`);
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).click();
    await page.locator('.lb-count').getByRole('button', { name: 'Titelbild wieder automatisch wählen' }).click();
    await expect(page.locator('.toast')).toHaveText('Titelbild wieder automatisch');
    await expect(page.locator('.lb-count').getByRole('button', { name: 'Als Titelbild des Albums verwenden' })).toBeVisible();
    await expect.poll(coverIndex).toBe(0);
  } finally {
    expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
  }
});

test('Galerie: Bilder einreichen, prüfen, freigeben und ablehnen (Issue #286)', async ({ page }) => {
  const n = Date.now() % 1000000;
  const title = `Einreichung ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const albumId = await page.evaluate(async (title) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + 'admin/gallery/albums', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
      body: JSON.stringify({ title, year: 2026 }),
    });
    return ((await res.json()) as { id: number }).id;
  }, title);
  expect(albumId).toBeGreaterThan(0);

  // Einreichen erst erlauben (Einstellungen → Galerie; neue Installationen: aus)
  await page.goto('/app/#/einstellungen/galerie');
  await page.getByLabel(/Einreichen von Bildern und Videos durch Mitglieder erlauben/).check();
  await page.locator('#einstellungen-galerie').getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  await page.goto('/app/#/galerie');
  await page.getByRole('button', { name: 'Bilder und Videos einreichen' }).click();
  const form = page.locator('form', { hasText: 'Bilder und Videos einreichen' });
  await form.getByLabel('Album').selectOption({ label: `2026 · ${title}` });
  await form.getByLabel('Bilder oder Videos').setInputFiles([PNG, { ...PNG, name: 'zweites.png' }, WEBM]);
  await expect(form.getByRole('button', { name: 'Einreichen' })).toBeDisabled();
  await form.getByLabel('Ich habe die Rechte an den Bildern und Videos, und die erkennbaren Personen sind einverstanden.').check();
  await form.getByRole('button', { name: 'Einreichen' }).click();
  await expect(page.locator('.toast')).toHaveText('2 Bilder und 1 Video eingereicht');
  const mine = page.locator('.gallery-upload', { hasText: title });
  await expect(mine).toHaveCount(3);
  await expect(mine.first()).toContainText('wartet auf Freigabe');
  // Standbild als Vorschau des Videos
  await expect(mine.filter({ hasText: 'clip.webm' }).getByRole('img', { name: 'Video clip.webm' }).locator('img')).toHaveCount(1);

  // Prüfen: das Video vorher ansehen und ablehnen, ein Bild öffentlich freigeben, eines mit Grund ablehnen
  await page.getByRole('button', { name: '‹ Alle Alben' }).click();
  await page.getByRole('button', { name: 'Einreichungen prüfen' }).click();
  const items = page.locator('.gallery-review-item', { hasText: title });
  await expect(items).toHaveCount(3);
  const clip = items.filter({ hasText: 'clip.webm' }).locator('video');
  await expect(clip).toHaveAttribute('poster', /^data:image\/jpeg;base64,/);
  expect(await clip.evaluate(async (v: HTMLVideoElement) => (await fetch(v.src, { headers: { Range: 'bytes=0-3' } })).status)).toBe(206);
  await items.filter({ hasText: 'clip.webm' }).getByRole('button', { name: 'Ablehnen' }).click();
  await askOk(page, 'Zu dunkel');
  await expect(page.locator('.toast')).toHaveText('Abgelehnt');
  await expect(items).toHaveCount(2);
  await items.filter({ hasText: 'foto.jpg' }).getByRole('button', { name: 'Öffentlich freigeben' }).click();
  await expect(page.locator('.toast')).toHaveText('Freigegeben');
  await items.filter({ hasText: 'zweites.jpg' }).getByRole('button', { name: 'Ablehnen' }).click();
  await askOk(page, 'Unscharf');
  await expect(page.locator('.toast')).toHaveText('Abgelehnt');
  await expect(items).toHaveCount(0);
  await expect(page.locator('.gallery-upload', { hasText: title })).toHaveCount(1);

  // Nachträglich intern stellen: Haken unter „Zuletzt freigegeben“, bleibt nach dem Neuladen gesetzt
  const intern = page
    .locator('.gallery-upload', { hasText: title })
    .getByRole('checkbox', { name: 'foto.jpg nur für Mitglieder (intern)' });
  await expect(intern).not.toBeChecked();
  await intern.check();
  await expect(page.locator('.toast')).toHaveText('Jetzt nur für Mitglieder');
  await page.reload();
  await expect(
    page.locator('.gallery-upload', { hasText: title }).getByRole('checkbox', { name: 'foto.jpg nur für Mitglieder (intern)' }),
  ).toBeChecked();

  await page.goto('/app/#/galerie/einreichen');
  await expect(page.locator('.gallery-upload', { hasText: 'zweites.jpg' })).toContainText('nicht freigegeben: Unscharf');
  await expect(page.locator('.gallery-upload', { hasText: 'foto.jpg' }).filter({ hasText: title })).toContainText('freigegeben');

  // Aus dem Album heraus einreichen: das Album ist schon gewählt, „‹ Zum Album“ führt zurück
  await page.goto(`/app/#/galerie/${albumId}`);
  await page.getByRole('button', { name: 'Bilder und Videos in dieses Album einreichen' }).click();
  await expect(page).toHaveURL(new RegExp(`#/galerie/einreichen/${albumId}$`));
  await expect(page.locator('form', { hasText: 'Bilder und Videos einreichen' }).getByLabel('Album')).toHaveValue(String(albumId));
  await page.getByRole('button', { name: '‹ Zum Album' }).click();
  await expect(page).toHaveURL(new RegExp(`#/galerie/${albumId}$`));

  // Ausgeschaltet: kein Knopf mehr, das Formular sagt es; eigene Einreichungen bleiben sichtbar
  await page.goto('/app/#/einstellungen/galerie');
  await page.getByLabel(/Einreichen von Bildern und Videos durch Mitglieder erlauben/).uncheck();
  await page.locator('#einstellungen-galerie').getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.goto('/app/#/galerie');
  await expect(page.getByRole('button', { name: 'Einreichungen prüfen' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Bilder und Videos einreichen' })).toHaveCount(0);
  await page.goto(`/app/#/galerie/${albumId}`);
  await expect(page.getByRole('heading', { name: new RegExp(title) })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Bilder und Videos in dieses Album einreichen' })).toHaveCount(0);
  await page.goto('/app/#/galerie/einreichen');
  await expect(page.getByText('Das Einreichen ist zurzeit ausgeschaltet.')).toBeVisible();
  await expect(page.locator('.gallery-upload', { hasText: 'zweites.jpg' })).toContainText('nicht freigegeben: Unscharf');

  // Aufräumen: das Album mit dem freigegebenen Bild löschen
  const status = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    return (
      await fetch(cfg.apiBase + `admin/gallery/albums/${id}`, {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: { [cfg.csrf.header]: cfg.csrf.token },
      })
    ).status;
  }, albumId);
  expect(status).toBe(200);
});

test('Galerie: Bilder und Videos über das Teilen-Menü an die App schicken (share_target)', async ({ page }) => {
  test.setTimeout(150_000);
  const n = Date.now() % 1000000;
  const title = `Geteilt ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const albumId = await page.evaluate(async (title) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const headers = { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token };
    await fetch(cfg.apiBase + 'admin/settings', {
      method: 'PATCH',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({ gallery_submissions: '1' }),
    });
    const res = await fetch(cfg.apiBase + 'admin/gallery/albums', {
      method: 'POST',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({ title, year: 2026 }),
    });
    return ((await res.json()) as { id: number }).id;
  }, title);
  expect(albumId).toBeGreaterThan(0);

  // Das Manifest meldet die App als Ziel für Bilder und Videos; die Adresse liegt im Bereich des Service Workers.
  const share = await page.evaluate(async () => {
    const href = document.querySelector<HTMLLinkElement>('link[rel="manifest"]')!.href;
    return (
      (await (await fetch(href)).json()) as {
        share_target: { action: string; method: string; enctype: string; params: { files: { name: string; accept: string[] }[] } };
      }
    ).share_target;
  });
  expect(share.method).toBe('POST');
  expect(share.enctype).toBe('multipart/form-data');
  expect(share.params.files[0].accept).toEqual(expect.arrayContaining(['image/jpeg', 'video/mp4', '.webm']));
  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  const scope = await page.evaluate(async () => (await navigator.serviceWorker.ready).scope);
  expect(share.action.startsWith(scope)).toBe(true);

  // Teilen nachstellen, wie es Android tut: Formular per POST an die Adresse aus dem Manifest.
  const shareFiles = (files: { name: string; type: string; b64: string }[]) =>
    page.evaluate(
      ({ action, field, files }) => {
        const list = new DataTransfer();
        for (const f of files) list.items.add(new File([Uint8Array.from(atob(f.b64), (c) => c.charCodeAt(0))], f.name, { type: f.type }));
        const form = document.createElement('form');
        form.method = 'POST';
        form.enctype = 'multipart/form-data';
        form.action = action;
        const input = document.createElement('input');
        input.type = 'file';
        input.name = field;
        input.multiple = true;
        input.files = list.files;
        form.append(input);
        document.body.append(form);
        form.submit();
      },
      { action: share.action, field: share.params.files[0].name, files },
    );
  const png = { name: 'bild', type: 'image/png', b64: PNG.buffer.toString('base64') };

  // Ein Bild ohne Endung (bekommt sie vom Typ), ein Video und eine Datei, die die Galerie nicht annimmt. Wer die Galerie
  // verwaltet, landet beim direkten Hochladen und kann von dort zum Einreichen wechseln.
  await shareFiles([
    png,
    { name: 'clip.webm', type: 'video/webm', b64: WEBM.buffer.toString('base64') },
    { name: 'notiz.txt', type: 'text/plain', b64: Buffer.from('text').toString('base64') },
  ]);
  await expect(page).toHaveURL(/#\/galerie\/geteilt$/);
  expect(page.url()).not.toContain('kompanie-teilen');
  const direct = page.locator('form', { hasText: 'Geteilte Bilder und Videos hochladen' });
  await expect(direct.getByRole('status')).toHaveText(
    '1 Bild und 1 Video aus dem Teilen. Sie kommen ohne Prüfung direkt ins Album. 1 geteilte Datei hat ein Format, das die Galerie nicht annimmt.',
  );
  await direct.getByRole('button', { name: 'Stattdessen zur Prüfung einreichen' }).click();
  await expect(page).toHaveURL(/#\/galerie\/einreichen$/);
  expect(page.url()).not.toContain('kompanie-teilen');
  const form = page.locator('form', { hasText: 'Bilder und Videos einreichen' });
  await expect(form.getByRole('status')).toHaveText(
    '1 Bild und 1 Video aus dem Teilen übernommen. Wähle das Album und reiche sie ein. 1 geteilte Datei hat ein Format, das die Galerie nicht annimmt.',
  );
  await expect(form.locator('.file-input-name')).toHaveText('2 Dateien ausgewählt');
  await form.getByLabel('Album').selectOption({ label: `2026 · ${title}` });
  await form.getByLabel('Ich habe die Rechte an den Bildern und Videos, und die erkennbaren Personen sind einverstanden.').check();
  await form.getByRole('button', { name: 'Einreichen' }).click();
  await expect(page.locator('.toast')).toHaveText('1 Bild und 1 Video eingereicht');
  const mine = page.locator('.gallery-upload', { hasText: title });
  await expect(mine).toHaveCount(2);
  await expect(mine.filter({ hasText: 'bild.jpg' })).toHaveCount(1); // als JPG gespeichert
  await expect(form.getByRole('status')).toHaveCount(0);
  // Eingereicht: Beim nächsten Öffnen ist nichts mehr vorausgewählt.
  await page.reload();
  await expect(form.locator('.file-input-name')).toHaveText('Keine Dateien ausgewählt');
  expect(await page.evaluate(() => caches.has('kompanie-geteilt-v1'))).toBe(false);

  // Direkt ins Album hochladen (ohne Prüfung), danach öffnet sich das Album
  await shareFiles([png]);
  await expect(page).toHaveURL(/#\/galerie\/geteilt$/);
  await expect(direct.getByRole('status')).toHaveText('1 Bild aus dem Teilen. Sie kommen ohne Prüfung direkt ins Album.');
  await expect(direct.getByRole('button', { name: 'Hochladen' })).toBeDisabled();
  await direct.getByLabel('Album').selectOption({ label: `2026 · ${title}` });
  await direct.getByRole('button', { name: 'Hochladen' }).click();
  // Der Service Worker steuert die Seite: Mit Background Fetch lädt Chromium selbst hoch, die App geht zur Übersicht.
  // Die Meldung „hochgeladen“ kommt vom Service Worker; Chromium schickt ihm das Ende hier erst nach etwa 30 Sekunden.
  await expect(page.locator('.toast')).toHaveText(/^Lädt im Hintergrund hoch/);
  await expect(page).toHaveURL(/#\/galerie$/);
  await expect(page.locator('.toast')).toHaveText('1 Bild hochgeladen', { timeout: 60000 });
  expect(await page.evaluate(() => caches.has('kompanie-geteilt-v1'))).toBe(false);
  const uploads = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + `admin/gallery/albums/${id}`, {
      credentials: 'same-origin',
      headers: { [cfg.csrf.header]: cfg.csrf.token },
    });
    return ((await res.json()) as { uploads: { name: string; intern: boolean }[] }).uploads;
  }, albumId);
  expect(uploads.map((u) => [u.name, u.intern])).toEqual([['bild.jpg', false]]);

  const status = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const headers = { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token };
    await fetch(cfg.apiBase + 'admin/settings', {
      method: 'PATCH',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({ gallery_submissions: '0' }),
    });
    return (await fetch(cfg.apiBase + `admin/gallery/albums/${id}`, { method: 'DELETE', credentials: 'same-origin', headers })).status;
  }, albumId);
  expect(status).toBe(200);
});

test('Ehemalig eintragen: Vorschau der endenden Ämter, danach enden sie mit dem Austrittsjahr (Issue #181)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const flag = `Fahne ${id}`;
  const ministers = `Minister ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const ids = await page.evaluate(
    async ({ id, flag, ministers }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const post = async (path: string, body: unknown) =>
        (
          await fetch(cfg.apiBase + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
            body: JSON.stringify(body),
          })
        ).json();
      const user = await post('users', { first_name: 'Erna', last_name: `Austritt${id}` });
      const a = await post('offices', { title: flag });
      const b = await post('offices', { title: ministers });
      await post(`offices/${a.id}/terms`, { start_year: 2006, holders: [{ user_id: user.id }] });
      await post(`offices/${b.id}/terms`, { start_year: 2020, holders: [{ user_id: user.id }, { name: `Paul Partner ${id}` }] });
      return { user: user.id as number, offices: [a.id as number, b.id as number] };
    },
    { id, flag, ministers },
  );
  expect(ids.user).toBeTruthy();

  await page.goto(`/app/#/verwaltung/mitglied/${ids.user}`);
  await page.getByRole('button', { name: /^Austritt/ }).click();
  // Das Fenster „Austritt“ zeigt gleich das Formular
  const sheet = page.getByRole('dialog');
  const hint = sheet.locator('.ending-offices');
  const year = new Date().getFullYear();
  // Ohne Datum: dieses Jahr; mit Datum: dessen Jahr
  await expect(hint).toContainText(`Mit dem Ausscheiden enden: ${flag} (seit 2006), ${ministers} (seit 2020) – Ende ${year}.`);
  await expect(hint).toContainText('nur dieser Eintrag endet');
  await sheet.getByLabel(/^Ausgeschieden am/).fill('15.03.2024');
  await expect(hint).toContainText(`– Ende 2024.`);
  await sheet.getByLabel(/^Ausgeschieden am/).fill('2010');
  await expect(hint).toContainText(`Der Austritt liegt vor dem Beginn von ${ministers}`);
  await sheet.getByLabel(/^Ausgeschieden am/).fill('15.03.2024');
  await expect(hint).toContainText(`– Ende 2024.`);
  await sheet.getByRole('button', { name: 'Als ehemalig eintragen', exact: true }).click();
  await expect(page.locator('.toast')).toContainText('ist jetzt als ehemalig eingetragen');
  await expect(page.locator('.toast')).toContainText('beendet: 2');
  // Das Fenster bleibt offen (jetzt zum Bearbeiten); erst schließen: Ein Seitenwechsel bei offenem Fenster schließt
  // sonst nur das Fenster (backClose.ts), und die Seite bleibt beim Mitglied
  await sheet.getByRole('button', { name: 'Schließen' }).click();
  await expect(sheet).toBeHidden();

  // Öffentlicher Zeitstrahl: beendet statt „seit“; der Partner bleibt im Amt
  await page.goto('/app/#/mitglieder/aemter');
  const flagCard = page.locator('.office-card', { hasText: flag });
  await expect(flagCard.locator('.office-summary-text')).not.toContainText('seit');
  await flagCard.locator('.office-head').click();
  await expect(flagCard.locator('.tl-item').first()).toContainText('2006–2024');
  const ministerCard = page.locator('.office-card', { hasText: ministers });
  await expect(ministerCard.locator('.office-summary-text')).toHaveText(`Paul Partner ${id} · seit 2020`);

  // Aufräumen (WordPress behält die Daten zwischen den Läufen)
  const status = await page.evaluate(async (ids) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const del = (path: string) =>
      fetch(cfg.apiBase + path, { method: 'DELETE', credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } }).then(
        (r) => r.status,
      );
    return [await del(`offices/${ids.offices[0]}`), await del(`offices/${ids.offices[1]}`), await del(`members/${ids.user}`)];
  }, ids);
  expect(status.every((s) => s < 300)).toBe(true);
});

test('Ämter: Einzahl auf der Seite einer Person, Hinweis mit Link bei Titeln, die ein Amt vergibt (Issue #112)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const office = `Wartleute ${id}`;
  const title = `Wartlauf ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const ids = await page.evaluate(
    async ({ id, office, title }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const send = async (method: string, path: string, body: unknown) =>
        (
          await fetch(cfg.apiBase + path, {
            method,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
            body: JSON.stringify(body),
          })
        ).json();
      const user = await send('POST', 'users', { first_name: 'Theo', last_name: `Titelprobe${id}` });
      const t = await send('POST', 'titles', { title });
      const o = await send('POST', 'offices', { title: office, singular: `Wartmann ${id}` });
      await send('POST', `offices/${o.id}/terms`, { start_year: 2020, holders: [{ user_id: user.id }] });
      await send('PATCH', `offices/${o.id}`, { title_id: t.id });
      return { user: user.id as number, title: t.id as number, office: o.id as number };
    },
    { id, office, title },
  );

  // Titel verwalten: Hinweis mit Link zum Amt
  await adminMenu(page, 'Titel');
  const row = page.locator('.title-list .row', { hasText: title });
  await expect(row).toContainText(`Wird über das Amt „${office}“ vergeben`);
  await row.getByRole('button', { name: `das Amt „${office}“` }).click();
  await expect(page).toHaveURL(new RegExp(`#/verwaltung/aemter/${ids.office}$`));
  await expect(page.getByLabel(/^Einzahl/)).toHaveValue(`Wartmann ${id}`);

  // Mitgliedsdetails: Häkchen gesperrt, Hinweis darunter
  await page.goto(`/app/#/verwaltung/mitglied/${ids.user}`);
  await page.locator('.member-titles-tile').click();
  const box = page.locator('.member-titles').getByLabel(title);
  await expect(box).toBeChecked();
  await expect(box).toBeDisabled();
  await expect(page.locator('.member-titles .title-office-note')).toContainText(`Wird über das Amt „${office}“ vergeben`);
  await page.getByRole('dialog').getByRole('button', { name: 'Schließen' }).click();

  // Seite der Person: die Einzahl statt der Bezeichnung des Amts
  await page.goto(`/app/#/mitglieder/${ids.user}`);
  await expect(page.locator('.member-page .tl-item', { hasText: `Wartmann ${id}` })).toContainText('seit 2020');
  await expect(page.locator('.member-page .tl-item', { hasText: office })).toHaveCount(0);

  const status = await page.evaluate(async (ids) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const del = (path: string) =>
      fetch(cfg.apiBase + path, { method: 'DELETE', credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } }).then(
        (r) => r.status,
      );
    return [await del(`offices/${ids.office}`), await del(`members/${ids.user}`), await del(`titles/${ids.title}`)];
  }, ids);
  expect(status.every((s) => s < 300)).toBe(true);
});

test('Querformat: Navigation links, Listen und Formulare zweispaltig, nichts scrollt seitlich', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  // Handy quer (iPhone 13): niedrig, daher Leiste links statt unten
  await page.setViewportSize({ width: 844, height: 390 });
  const noSideScroll = () => expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.goto('/app/#/verwaltung/mitglieder');
  await expect
    .poll(async () => {
      const bar = await page.locator('.tabbar').boundingBox();
      return !!bar && bar.x === 0 && bar.width < 120 && bar.height > 300;
    })
    .toBe(true);
  // Mitgliederliste in zwei Spalten (erst nach dem Gerüst: Es trägt dieselben Klassen und wird gleich ersetzt)
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  const rows = page.locator('.card-list .member-row');
  await expect(rows.nth(1)).toBeVisible();
  const [a, b] = [await rows.nth(0).boundingBox(), await rows.nth(1).boundingBox()];
  expect(Math.abs(a!.y - b!.y)).toBeLessThan(2);
  expect(b!.x).toBeGreaterThan(a!.x + a!.width);
  await noSideScroll();
  // Formular: zwei Felder nebeneinander
  await page.goto('/app/#/verwaltung/neu');
  const user = await page.getByLabel('Benutzername (optional)').boundingBox();
  const mail = await page.getByLabel('E-Mail (optional)').boundingBox();
  expect(Math.abs(user!.y - mail!.y)).toBeLessThan(2);
  expect(mail!.x).toBeGreaterThan(user!.x + user!.width);
  await noSideScroll();
  await shot(page, '1e-querformat');
  // Wieder hochkant: Tab-Leiste unten über die ganze Breite
  await page.setViewportSize({ width: 390, height: 844 });
  await expect
    .poll(async () => {
      const bar = await page.locator('.tabbar').boundingBox();
      return !!bar && bar.width === 390 && bar.y > 700;
    })
    .toBe(true);
});

test('Computer: Inhalt über die ganze Breite, Formulare mit mehr Feldern je Zeile, Ziehlisten begrenzt', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.setViewportSize({ width: 1440, height: 900 });
  const noSideScroll = () => expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const box = async (selector: string) => (await page.locator(selector).first().boundingBox())!;
  // Mitgliederliste: Inhalt fast so breit wie das Fenster, mindestens vier Karten nebeneinander
  await page.goto('/app/#/verwaltung/mitglieder');
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  await expect.poll(async () => (await box('.content')).width).toBeGreaterThan(1300);
  const rows = page.locator('.card-list .member-row');
  await expect(rows.nth(3)).toBeVisible();
  const ys = await Promise.all([0, 1, 2, 3].map(async (i) => (await rows.nth(i).boundingBox())!.y));
  expect(Math.max(...ys) - Math.min(...ys)).toBeLessThan(2);
  await noSideScroll();
  // Formular über die ganze Breite mit mindestens vier Spalten
  await page.goto('/app/#/verwaltung/neu');
  const form = page.locator('form.form').first();
  await expect(form).toBeVisible();
  await expect.poll(() => form.evaluate((e) => getComputedStyle(e).gridTemplateColumns.split(' ').length)).toBeGreaterThanOrEqual(4);
  expect((await form.boundingBox())!.width).toBeGreaterThan(1300);
  await noSideScroll();
  // Liste zum Ziehen (Rollen): höchstens 960 px, mittig
  await page.goto('/app/#/einstellungen/rollen');
  const list = page.locator('.card-list:has(.drag-handle)').first();
  await expect(list).toBeVisible();
  const l = (await list.boundingBox())!;
  expect(l.width).toBeLessThanOrEqual(960);
  const c = await box('.content');
  expect(Math.abs(l.x + l.width / 2 - (c.x + c.width / 2))).toBeLessThan(2);
  await noSideScroll();
  // Haken-Liste (Bereiche) in mehreren Spalten
  await page.goto('/app/#/einstellungen/bereiche');
  const features = page.locator('.feature-list').first();
  await expect(features).toBeVisible();
  await expect.poll(() => features.evaluate((e) => getComputedStyle(e).gridTemplateColumns.split(' ').length)).toBeGreaterThanOrEqual(3);
  await noSideScroll();
  await page.goto('/app/#/einstellungen/rollen');
  await shot(page, '1f-computer');
});

test('Computer: eigenes Profil und Mitglied in der Verwaltung zweispaltig', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.setViewportSize({ width: 1440, height: 900 });
  for (const route of ['/app/#/meins', '/app/#/verwaltung/mitglieder']) {
    await page.goto(route);
    await expect(page.locator('main [data-loading]')).toHaveCount(0);
    if (route.includes('verwaltung')) await page.locator('.card-list li').first().click();
    const cols = page.locator('.member-col');
    await expect(cols).toHaveCount(2);
    const [a, b] = await Promise.all([cols.nth(0).boundingBox(), cols.nth(1).boundingBox()]);
    expect(b!.x).toBeGreaterThan(a!.x + a!.width - 1);
    expect(Math.abs(a!.y - b!.y)).toBeLessThan(2);
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }
  // Handy hochkant: keine Spalten
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => page.locator('.member-columns').evaluate((e) => getComputedStyle(e).display)).toBe('contents');
});

test('Computer: Leiste mit den Bereichen senkrecht am linken Rand', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/app/#/meins');
  const bar = page.locator('.tabbar');
  await expect(bar).toBeVisible();
  const r = (await bar.boundingBox())!;
  expect(r.x).toBe(0);
  expect(r.width).toBeLessThan(120);
  expect(r.height).toBeGreaterThan(600);
  const c = (await page.locator('.content').first().boundingBox())!;
  expect(c.x).toBeGreaterThanOrEqual(r.x + r.width - 1);
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  // Handy hochkant: Leiste wieder unten
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(async () => (await bar.boundingBox())!.y).toBeGreaterThan(700);
});

test('Ämter: Jahresübersicht, eine Spalte je Amt, auch auf dem Handy, gemerkt (Issue #112)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const office = `Fähnriche ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const officeId = await page.evaluate(
    async ({ id, office }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const post = async (path: string, body: unknown) =>
        (
          await fetch(cfg.apiBase + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
            body: JSON.stringify(body),
          })
        ).json();
      const o = await post('offices', { title: office });
      // Zwei gleichzeitig (zwei Spuren), ein Vorgänger, eine Ehrung als einzelnes Jahr
      await post(`offices/${o.id}/terms`, { start_year: 2006, holders: [{ name: `Anna Alt ${id}` }] });
      await post(`offices/${o.id}/terms`, { start_year: 2010, holders: [{ name: `Bert Bunt ${id}` }] });
      await post(`offices/${o.id}/terms`, { start_year: 1990, end_year: 2006, holders: [{ name: `Carl Clau ${id}` }] });
      await post(`offices/${o.id}/terms`, { kind: 'point', start_year: 2000, honor: true, holders: [{ name: `Dora Dank ${id}` }] });
      return o.id as number;
    },
    { id, office },
  );

  // Handy hochkant: „Jahre“ zeigt das schmale Raster mit dem Tipp zum Drehen; nur das Raster scrollt seitlich
  await page.setViewportSize({ width: 360, height: 740 });
  await page.goto('/app/#/mitglieder/aemter');
  await expect(page.locator('.office-card', { hasText: office })).toBeVisible();
  await page.getByRole('group', { name: 'Ansicht' }).getByRole('button', { name: 'Jahre' }).click();
  const grid = page.locator('.year-grid');
  await expect(page.locator('.year-grid-head .yg-office', { hasText: office })).toBeAttached();
  await expect(page.locator('.yg-rotate-hint')).toBeVisible();
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  // Ein Tipp auf einen Balken zeigt Jahre und Personen
  await grid.locator('.yg-bar', { hasText: `Carl Clau ${id}` }).scrollIntoViewIfNeeded();
  await grid.locator('.yg-bar', { hasText: `Carl Clau ${id}` }).click();
  await expect(page.locator('.yg-detail')).toContainText(`${office}: 1990–2006 · Carl Clau ${id}`);
  await page.locator('.yg-detail').getByRole('button', { name: 'Schließen' }).click();
  await expect(page.locator('.yg-detail')).toHaveCount(0);
  // Senkrecht scrollt nur die Seite, nie das Raster (gemeldet: Wischen auf dem Kopf bewegte das Raster statt der Seite,
  // man kam nicht mehr nach oben zum Schalter). Der Kopf mit den Ämtern bleibt beim Scrollen unter der Kopfleiste stehen.
  const body = page.locator('.year-grid-scroll');
  expect(await body.evaluate((el) => el.scrollHeight - el.clientHeight)).toBeLessThanOrEqual(1);
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await expect
    .poll(async () => {
      const head = await page.locator('.year-grid-head').boundingBox();
      const bar = await page.locator('.topbar').boundingBox();
      return !!head && !!bar && Math.abs(head.y - (bar.y + bar.height)) <= 1;
    })
    .toBe(true);
  // Seitlich laufen Kopf und Raster zusammen (so weit das Raster breiter ist als der Bildschirm)
  const left = await body.evaluate((el) => {
    el.scrollLeft = 120;
    return el.scrollLeft;
  });
  await expect.poll(() => page.locator('.year-grid-head').evaluate((el) => el.scrollLeft)).toBe(left);
  const view = page.getByRole('group', { name: 'Ansicht' });
  await page.evaluate(() => window.scrollTo(0, 0));
  await expect(view).toBeInViewport();

  // Quer: ohne Tipp, die Seite scrollt weiter nicht seitlich
  await page.setViewportSize({ width: 740, height: 360 });
  await expect(page.locator('.yg-rotate-hint')).toBeHidden();
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

  // Breit: dasselbe Raster
  await page.setViewportSize({ width: 1200, height: 900 });
  await expect(grid).toBeVisible();
  await expect(page.locator('.year-grid-head .yg-office', { hasText: office })).toBeVisible();
  const bar = (name: string) => grid.locator('.yg-bar', { hasText: name });
  await expect(bar(`Anna Alt ${id}`)).toHaveClass(/current/);
  await expect(bar(`Bert Bunt ${id}`)).toHaveClass(/current/);
  await expect(bar(`Dora Dank ${id}`)).toHaveClass(/honor/);
  await expect(bar(`Dora Dank ${id}`)).toContainText('★');
  await expect(bar(`Carl Clau ${id}`)).toHaveAttribute('title', `${office}: 1990–2006 · Carl Clau ${id}`);
  // Gleichzeitige Amtszeiten nebeneinander, die Nachfolge in derselben Spalte
  const x = async (name: string) => (await bar(name).boundingBox())!.x;
  expect(await x(`Anna Alt ${id}`)).toBe(await x(`Carl Clau ${id}`));
  expect(await x(`Bert Bunt ${id}`)).not.toBe(await x(`Anna Alt ${id}`));
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await shot(page, '1d-aemter-jahre');

  // Gemerkt: nach dem Neuladen wieder die Jahre
  await page.reload();
  await expect(page.locator('.year-grid')).toBeVisible();
  await page.getByRole('group', { name: 'Ansicht' }).getByRole('button', { name: 'Chronik' }).click();
  await expect(page.locator('.year-grid')).toHaveCount(0);

  const status = await page.evaluate(async (officeId) => {
    const cfg = window.KOMPANIE_CONFIG!;
    return (
      await fetch(cfg.apiBase + `offices/${officeId}`, {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: { [cfg.csrf.header]: cfg.csrf.token },
      })
    ).status;
  }, officeId);
  expect(status).toBeLessThan(300);
});

test('Listen: anlegen, Mitglieder aktualisieren, Spalten und Zeilen, Vorschau, CSV und Druck', async ({ page }) => {
  const title = `Unterschriften ${Date.now() % 1000000}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Listen');
  const create = page.locator('form', { hasText: 'Neue Liste' });
  await create.getByLabel('Titel').fill(title);
  await create.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page).toHaveURL(/#\/verwaltung\/listen\/\d+$/);
  await expect(page.locator('.list-rows')).toHaveCount(0);

  // Mitglieder aktualisieren: erst die Übersicht, dann übernehmen
  await page.getByRole('button', { name: 'Mitglieder aktualisieren' }).click();
  const sync = page.getByRole('dialog', { name: 'Mitglieder aktualisieren' });
  await expect(sync).toContainText('Mitglied1');
  await sync.getByRole('button', { name: 'Übernehmen' }).click();
  await expect(page.locator('.toast')).toHaveText('Mitglieder aktualisiert');
  await expect(page.locator('.list-row', { hasText: 'Mitglied1' })).toHaveCount(1);
  const members = await page.locator('.list-row').count();
  // Nichts mehr zu tun
  await page.getByRole('button', { name: 'Mitglieder aktualisieren' }).click();
  await expect(page.locator('.toast')).toHaveText('Die Liste ist aktuell');
  // Zeile eines Mitglieds von Hand entfernt (noch nicht gespeichert): Aktualisieren speichert erst und bietet sie wieder an
  await page
    .locator('.list-row', { hasText: 'Mitglied1' })
    .getByRole('button', { name: /entfernen$/ })
    .click();
  await page.getByRole('button', { name: 'Mitglieder aktualisieren' }).click();
  await expect(sync).toContainText('1 Zeile kommt dazu: Mitglied1');
  await expect(page.locator('.list-row', { hasText: 'Mitglied1' })).toHaveCount(0);
  await sync.getByRole('button', { name: 'Übernehmen' }).click();
  await expect(page.locator('.list-row', { hasText: 'Mitglied1' })).toHaveCount(1);
  await expect(page.locator('.list-row')).toHaveCount(members);

  // Leere Spalte mit Kästchen, zwei eigene Zeilen (eine mit Namen), speichern
  await page.getByRole('button', { name: '+ Leere Spalte' }).click();
  const column = page.locator('.list-column').last();
  await column.getByLabel('Überschrift').fill('Bezahlt');
  await column.getByLabel('Breite').selectOption('narrow');
  await column.getByLabel('Kästchen zum Abhaken').check();
  await page.getByRole('button', { name: '+ Leere Spalte' }).click();
  const count = page.locator('.list-column').last();
  await count.getByLabel('Überschrift').fill('Anzahl Kinder');
  await count.getByLabel('Breite').selectOption('narrow');
  await page.getByRole('button', { name: '+ Zeile' }).click();
  await page.getByRole('button', { name: '+ Zeile' }).click();
  await page.getByLabel(`Zeile ${members + 1}: Name`).fill('Gast vom Nachbarverein');
  await page.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await expect(page.getByRole('button', { name: 'Speichern' })).toHaveCount(0);

  // Vorschau wie gedruckt: Kopf mit Titel, Spalten, Kästchen, eigene Zeilen
  const preview = page.locator('.list-preview');
  await expect(preview.locator('.list-sheet-title')).toHaveText(title);
  // Ab der Spalte vor der ersten gedrehten ist der Kopf eine Zelle (sonst schneidet Chrome ihn im Druck ab)
  await expect(preview.locator('thead th:not(.list-th-slanted)')).toHaveText(['Name', 'Vorname']);
  await expect(preview.locator('thead th.list-th-slanted .list-th-straight')).toHaveText(['Unterschrift']);
  // Schmale Spalten mit gedrehter Überschrift (wie in den Tabellen der Kompanie), Nr. nicht
  await expect(preview.locator('thead th.list-th-slanted .list-th-label')).toHaveText(['Bezahlt', 'Anzahl Kinder']);
  // Titel der Seite = Titel der Liste: Den schlägt der Browser als Namen der PDF-Datei vor
  await expect(page).toHaveTitle(title);
  await expect(preview.locator('tbody tr')).toHaveCount(members + 2);
  await expect(preview.locator('tbody tr').nth(members)).toHaveText('NachbarvereinGast vom☐');

  // CSV für Excel: BOM, Semikolon
  const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'CSV herunterladen' }).click()]);
  expect(download.suggestedFilename()).toBe(`${title}.csv`);
  const csv = readFileSync((await download.path())!, 'utf8');
  expect(csv.startsWith(String.fromCharCode(0xfeff) + 'Name;Vorname;Unterschrift;Bezahlt;Anzahl Kinder\r\n')).toBe(true);
  expect(csv).toContain(';Mitglied1;;;\r\n');
  expect(csv).toContain('\r\nNachbarverein;Gast vom;;;\r\n');

  // PDF direkt als Datei, ohne Druckdialog
  const [pdf] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'PDF herunterladen' }).click()]);
  expect(pdf.suggestedFilename()).toBe(`${title}.pdf`);
  const pdfData = readFileSync((await pdf.path())!);
  expect(pdfData.subarray(0, 5).toString('latin1')).toBe('%PDF-');
  expect(pdfData.toString('latin1')).toContain(`/Title (${title})`);
  await expect(page.locator('.list-editor .form-error')).toHaveCount(0);

  // Sortieren: nach Namen, nach einer Spalte (Vorname absteigend, Zeilen ohne Wert am Ende) und wieder nach Namen
  const sortBy = async (label: string, dir: 'asc' | 'desc') => {
    await page.getByLabel('Sortieren nach').selectOption({ label });
    await page.getByLabel('Richtung').selectOption(dir);
    await page.getByRole('button', { name: 'Sortieren', exact: true }).click();
  };
  const rowTexts = () => page.locator('.list-row').allInnerTexts();
  await sortBy('Name (Nachname, Vorname)', 'asc');
  const byName = await rowTexts();
  await sortBy('Vorname', 'desc');
  const firstNames = await preview.locator('tbody tr td:nth-child(2)').allInnerTexts();
  const filled = firstNames.filter((n) => n.trim() !== '');
  expect(filled).toEqual([...filled].sort((a, b) => b.localeCompare(a, 'de', { sensitivity: 'base', numeric: true })));
  expect(firstNames.slice(filled.length).every((n) => n.trim() === '')).toBe(true);
  await sortBy('Name (Nachname, Vorname)', 'asc');
  expect(await rowTexts()).toEqual(byName);

  // Druck: nur die Liste, ohne Kopf- und Tab-Leiste der App
  await page.emulateMedia({ media: 'print' });
  await expect(page.locator('.list-print-root .list-table')).toBeVisible();
  await expect(page.locator('.tabbar')).toBeHidden();
  await expect(page.locator('.list-editor')).toBeHidden();
  await shot(page, '40b-liste-druck');
  // Auf A4, wie gedruckt (nur mit Bildschirmfotos)
  if (SHOTS) await page.pdf({ path: `${SHOTS}/40c-liste.pdf`, format: 'A4', preferCSSPageSize: true });
  await page.emulateMedia({ media: 'screen' });
  await expect(page.locator('.list-print-root')).toBeHidden();
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/40a-liste-bearbeiten.png`, fullPage: true });

  // Schmaler Bildschirm: nichts ragt seitlich heraus (die Vorschau scrollt in sich)
  await page.setViewportSize({ width: 360, height: 740 });
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

  // Auch im dunklen Modus schwarz auf weiß; Zeilen werden nicht geteilt, der Kopf steht auf jeder Seite (Issue #121).
  // Mit vielen Zeilen über mehrere Seiten (nicht gespeichert, die Druckansicht zeigt den Entwurf).
  for (let i = 0; i < 8; i++) await page.getByRole('button', { name: '+ 5 Zeilen' }).click();
  await page.emulateMedia({ media: 'print', colorScheme: 'dark' });
  const printed = await page.evaluate(() => {
    const css = (sel: string) => getComputedStyle(document.querySelector(sel)!);
    const rows = [...document.querySelectorAll('.list-print-root .list-table tbody tr')];
    return {
      html: getComputedStyle(document.documentElement).backgroundColor,
      body: css('body').backgroundColor,
      sheet: [css('.list-print-root .list-sheet').color, css('.list-print-root .list-sheet').backgroundColor],
      cell: css('.list-print-root .list-table tbody td').color,
      title: css('.list-print-root .list-sheet-title').color,
      head: css('.list-print-root .list-table thead').display,
      rows: rows.length,
      avoid: rows.every((r) => getComputedStyle(r).breakInside === 'avoid'),
    };
  });
  expect(printed).toEqual({
    html: 'rgb(255, 255, 255)',
    body: 'rgb(255, 255, 255)',
    sheet: ['rgb(0, 0, 0)', 'rgb(255, 255, 255)'],
    cell: 'rgb(0, 0, 0)',
    title: 'rgb(255, 255, 255)',
    head: 'table-header-group',
    rows: members + 42,
    avoid: true,
  });
  if (SHOTS) await page.pdf({ path: `${SHOTS}/40e-liste-dunkel-mehrseitig.pdf`, format: 'A4', preferCSSPageSize: true });
  await page.emulateMedia({ media: 'screen', colorScheme: 'light' });

  // Kopieren und löschen (WordPress behält die Daten zwischen den Läufen); die leeren Zeilen von eben verwerfen
  await page.getByRole('button', { name: /Alle Listen/ }).click();
  await askOk(page);
  await expect(page).toHaveURL(/#\/verwaltung\/listen$/);
  await expect(page).toHaveTitle('Listen – Verwaltung – Musterkompanie Beispielstadt');
  await page.locator('.row', { hasText: title }).first().getByRole('button', { name: 'Kopieren' }).click();
  await expect(page.locator('.toast')).toHaveText('Liste kopiert');
  // Abstand zwischen der letzten Liste und „Neue Liste“ (Issue #179), erst wenn die Kopie in der Liste steht
  await expect(page.locator('.row', { hasText: `${title} (Kopie)` }).first()).toBeVisible();
  await expect.poll(() => gapBetween(page.locator('.card-list'), page.locator('form.card', { hasText: 'Neue Liste' }))).toBe(16);
  await shotsNarrowAndWide(page, '40d-listen-uebersicht');
  for (const t of [`${title} (Kopie)`, title]) {
    await page
      .locator('.row', { has: page.locator('.row-title', { hasText: new RegExp(`^${t.replace(/[()]/g, '\\$&')}$`) }) })
      .getByRole('button', { name: 'Löschen' })
      .click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
  await expect(page.locator('.row', { hasText: title })).toHaveCount(0);
});

test('Listen zum Ausfüllen: freigeben, Mitglied trägt sich ein, Einträge in Ausgabe und CSV (Issue #572)', async ({ page }) => {
  const title = `Grillfest ${Date.now() % 1000000}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Listen');
  const create = page.locator('form', { hasText: 'Neue Liste' });
  await create.getByLabel('Titel').fill(title);
  await create.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page).toHaveURL(/#\/verwaltung\/listen\/\d+$/);
  await page.getByRole('button', { name: 'Mitglieder aktualisieren' }).click();
  await page.getByRole('dialog', { name: 'Mitglieder aktualisieren' }).getByRole('button', { name: 'Übernehmen' }).click();
  await expect(page.locator('.list-row', { hasText: 'Mitglied1' })).toHaveCount(1);

  // Ohne Spalte zum Eintragen lässt sich die Liste nicht freigeben
  const share = page.getByLabel('Zum Ausfüllen freigeben');
  await expect(share).toBeDisabled();
  // Auswahl und Haken zum Eintragen in der App
  await page.getByRole('button', { name: '+ Leere Spalte' }).click();
  const food = page.locator('.list-column').last();
  await food.getByLabel('Überschrift').fill('Essen');
  await food.getByLabel('Ausfüllen').selectOption('choice');
  await food.getByLabel(/^Möglichkeiten/).fill('Wurst\nVegetarisch');
  await page.getByRole('button', { name: '+ Leere Spalte' }).click();
  const salad = page.locator('.list-column').last();
  await salad.getByLabel('Überschrift').fill('Salat');
  await salad.getByLabel('Ausfüllen').selectOption('check');
  await expect(salad.getByLabel('Kästchen zum Abhaken')).toHaveCount(0);
  await share.check();
  await page.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  const listUrl = page.url();

  // Mitglied: Kachel unter Intern, Liste offen, eigene Zeile ausfüllen
  await login(page, 'mitglied1');
  await internMenu(page, 'Listen');
  const entry = page.locator('.card-list li', { hasText: title });
  await expect(entry.locator('.badge')).toHaveText('offen');
  await entry.click();
  await expect(page.getByRole('heading', { name: title })).toBeVisible();
  const own = page.locator('.fill-row-own');
  await expect(own).toHaveCount(1);
  await own.getByLabel('Essen').selectOption('Vegetarisch');
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await own.getByLabel('Salat').check();
  await expect(own.getByLabel('Salat')).toBeChecked();
  // Zeilen anderer sind nur zu lesen
  await expect(page.locator('.fill-row:not(.fill-row-own) select')).toHaveCount(0);
  await page.getByRole('button', { name: /Alle Listen/ }).click();
  await expect(page.locator('.card-list li', { hasText: title }).locator('.badge')).toHaveText('eingetragen');

  // Verwaltung: Einträge in der Vorschau und in der CSV
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto(listUrl);
  await expect(page.locator('.list-preview tbody tr', { hasText: 'Mitglied1' })).toContainText('Vegetarisch');
  await expect(page.locator('.list-preview tbody tr', { hasText: 'Mitglied1' })).toContainText('☒');
  const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'CSV herunterladen' }).click()]);
  expect(readFileSync((await download.path())!, 'utf8')).toContain(';Mitglied1;;Vegetarisch;x\r\n');
});

test('Verwalter ohne Admin-Rechte kann weder anlegen noch zurücksetzen', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await expect(page.locator('.row', { hasText: 'Mitglied1' })).toBeVisible();
  await expect(page.getByRole('button', { name: '+ Mitglied anlegen' })).toHaveCount(0);
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await memberAccount(page);
  await expect(page.getByRole('button', { name: /Neues Startpasswort/ })).toHaveCount(0);
});

test('Mitglied 1 sieht eigene Punkte und Kasse', async ({ page }) => {
  await login(page, 'mitglied1');
  await page.getByRole('button', { name: 'Meins' }).click();
  // Übersicht zuerst: Name, Rolle und beide Summen
  const overview = page.locator('.my-overview');
  await expect(overview.locator('.account-name')).toBeVisible();
  await expect(overview.locator('.stat-value')).toHaveText(['5', /2,50/]);
  await shot(page, 'meins-uebersicht');

  await meinsMenu(page, 'Punkte');
  // Erst wenn die Übersicht weg ist, gibt es nur noch eine Kachel.
  await expect(overview).toHaveCount(0);
  await expect(page.locator('.stat-value')).toHaveText('5');
  await expect(page.getByText('Teilnahme Sommerfest')).toBeVisible();
  await shot(page, '2-punkte');

  await meinsMenu(page, 'Kasse');
  await expect(page.locator('.stat-value')).toContainText('2,50');
  await expect(page.getByText('Zu spät gekommen')).toBeVisible();
  await expect(page.getByText('Handy klingelt <10 min')).toBeVisible();
  await shot(page, '3-kasse');
});

test('Mitglied 2 sieht keine fremden Einträge und keine Verwaltungsdaten', async ({ page }) => {
  await login(page, 'mitglied2');
  await page.getByRole('button', { name: 'Meins' }).click();
  await meinsMenu(page, 'Kasse');
  await expect(page.locator('.my-overview')).toHaveCount(0);
  await expect(page.locator('.stat-value')).toContainText('0,00');
  await expect(page.getByText('Zu spät gekommen')).toHaveCount(0);

  const status = await page.evaluate(async () => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + 'members', { headers: { [cfg.csrf.header]: cfg.csrf.token }, credentials: 'same-origin' });
    return res.status;
  });
  expect(status).toBe(403);
});

test('Abgelaufenes Token wird erneuert, ohne dass die App auffällt', async ({ page }) => {
  await login(page, 'mitglied1');
  // WordPress prüft das Token bei jeder Anfrage, die eigenständige Version nur bei Änderungen.
  // Geprüft wird eine Änderung, die nach der Token-Prüfung mit 400 abgelehnt wird (leeres Passwort).
  const result = await page.evaluate(async (standalone) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const send = (token: string) =>
      standalone
        ? fetch(cfg.apiBase + 'me/password', {
            method: 'POST',
            headers: { [cfg.csrf.header]: token, 'Content-Type': 'application/json' },
            body: '{}',
            credentials: 'same-origin',
          })
        : fetch(cfg.apiBase + 'me', { headers: { [cfg.csrf.header]: token }, credentials: 'same-origin' });
    const bad = await send('ungueltig');
    const body = await bad.json();
    const fresh = await (await fetch(cfg.csrf.refreshUrl, { credentials: 'same-origin' })).json();
    const ok = await send(fresh.token);
    return { badStatus: bad.status, code: body.code, okStatus: ok.status };
  }, STANDALONE);
  expect(result).toEqual(
    STANDALONE
      ? { badStatus: 403, code: 'csrf_invalid', okStatus: 400 }
      : { badStatus: 403, code: 'rest_cookie_invalid_nonce', okStatus: 200 },
  );
});

test('Mitglied ändert sein Passwort und bleibt angemeldet', async ({ page }) => {
  const NEW = 'Neues-Testpasswort-1';
  await login(page, 'mitglied2');
  await openKonto(page);
  await kontoBereich(page, 'Passwort ändern');

  await page.getByLabel('Aktuelles Passwort').fill('falsch');
  await page.getByLabel(/^Neues Passwort \(/).fill(NEW);
  await page.getByLabel('Neues Passwort wiederholen').fill(NEW);
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.form-error')).toHaveText('Das aktuelle Passwort ist falsch.');

  await page.getByLabel('Aktuelles Passwort').fill(PASSWORD);
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.toast')).toContainText('Passwort geändert');
  await shot(page, '9-konto');

  // Sitzung bleibt gültig: Daten laden weiterhin (neues Token wurde geholt).
  await page.getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.stat-label').first()).toHaveText('Punkte');

  await login(page, 'mitglied2', NEW);
  await openKonto(page);
  await kontoBereich(page, 'Passwort ändern');
  await page.getByLabel('Aktuelles Passwort').fill(NEW);
  await page.getByLabel(/^Neues Passwort \(/).fill(PASSWORD);
  await page.getByLabel('Neues Passwort wiederholen').fill(PASSWORD);
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.toast')).toContainText('Passwort geändert');
});

test('Mitglied wählt die Darstellung hell oder dunkel unabhängig vom Gerät', async ({ page }) => {
  const bg = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  await page.emulateMedia({ colorScheme: 'light' });
  await login(page, 'mitglied2');
  await openKonto(page);
  await kontoBereich(page, 'Darstellung');
  const choice = page.getByRole('navigation', { name: 'Darstellung' });
  await expect(choice.getByRole('button', { name: 'Wie Gerät' })).toHaveAttribute('aria-pressed', 'true');
  const light = await bg();

  await choice.getByRole('button', { name: 'Dunkel' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  const dark = await bg();
  expect(dark).not.toBe(light);
  // Wie der Dunkelmodus des Geräts
  await choice.getByRole('button', { name: 'Wie Gerät' }).click();
  await page.emulateMedia({ colorScheme: 'dark' });
  expect(await bg()).toBe(dark);

  // Hell gewinnt gegen den Dunkelmodus des Geräts und bleibt nach dem Neuladen.
  await choice.getByRole('button', { name: 'Hell' }).click();
  expect(await bg()).toBe(light);
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  expect(await bg()).toBe(light);
  // Nach dem Neuladen ist der Bereich wieder eingeklappt.
  await kontoBereich(page, 'Darstellung');
  await expect(page.getByRole('navigation', { name: 'Darstellung' }).getByRole('button', { name: 'Hell' })).toHaveAttribute(
    'aria-pressed',
    'true',
  );

  await page.getByRole('navigation', { name: 'Darstellung' }).getByRole('button', { name: 'Wie Gerät' }).click();
  await expect(page.locator('html')).not.toHaveAttribute('data-theme');
  expect(await bg()).toBe(dark);
  await page.emulateMedia({ colorScheme: 'light' });
});

test('Knopf in der Kopfzeile wechselt hell und dunkel, auch ohne Anmeldung', async ({ page }) => {
  const bg = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  await page.emulateMedia({ colorScheme: 'light' });
  await page.goto('/app/');
  const light = await bg();
  // Ohne Anmeldung: Kopfzeile mit Hilfe, Darstellung und „Login“
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await page.locator('.topbar').getByRole('button', { name: 'Dunkle Darstellung' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  const dark = await bg();
  expect(dark).not.toBe(light);
  // Zurück zur Darstellung des Geräts: folgt wieder dem Gerät.
  await page.locator('.topbar').getByRole('button', { name: 'Helle Darstellung' }).click();
  await expect(page.locator('html')).not.toHaveAttribute('data-theme');
  expect(await bg()).toBe(light);
  await page.emulateMedia({ colorScheme: 'dark' });
  await expect(page.locator('.topbar').getByRole('button', { name: 'Helle Darstellung' })).toBeVisible();
  expect(await bg()).toBe(dark);

  // Angemeldet: kein „Konto“ mehr oben; Knopf und Auswahl unter Meins → Konto zeigen dasselbe.
  await login(page, 'mitglied2');
  await expect(page.locator('.topbar').getByRole('button', { name: 'Konto' })).toHaveCount(0);
  await openKonto(page);
  await kontoBereich(page, 'Darstellung');
  const choice = page.getByRole('navigation', { name: 'Darstellung' });
  await page.locator('.topbar').getByRole('button', { name: 'Helle Darstellung' }).click();
  await expect(choice.getByRole('button', { name: 'Hell' })).toHaveAttribute('aria-pressed', 'true');
  expect(await bg()).toBe(light);
  await page.locator('.topbar').getByRole('button', { name: 'Dunkle Darstellung' }).click();
  await expect(choice.getByRole('button', { name: 'Wie Gerät' })).toHaveAttribute('aria-pressed', 'true');
  await page.emulateMedia({ colorScheme: 'light' });
  // Alte Adresse #/konto führt zum Konto unter „Meins“.
  await page.goto('/app/#/konto');
  await expect(page.locator('.topbar-title')).toHaveText('Meins');
  await expect(page.getByRole('button', { name: 'Abmelden' })).toBeVisible();
});

test('Admin pflegt öffentliche Termine', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  // „Kalender abonnieren“ über den Knöpfen zum Pflegen klebt nicht am nächsten Knopf. Das Abo gibt es hier nur, wenn
  // der Kalender eingerichtet ist: für die Prüfung in der Konfiguration der Seite einschalten.
  await page.addInitScript(() => {
    let cfg: unknown;
    Object.defineProperty(window, 'KOMPANIE_CONFIG', {
      configurable: true,
      get: () => cfg,
      set: (v: { calendarFeed?: boolean } | undefined) => {
        if (v) v.calendarFeed = true;
        cfg = v;
      },
    });
  });
  await page.reload();
  const feed = page.getByRole('button', { name: 'Kalender abonnieren' });
  const manage = page.getByRole('button', { name: 'Öffentliche Termine verwalten' });
  await expect(feed).toBeVisible();
  await expect(manage).toBeVisible();
  expect((await manage.boundingBox())!.y - ((await feed.boundingBox())!.y + (await feed.boundingBox())!.height)).toBeGreaterThanOrEqual(12);
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' }).click();
  const d = new Date(Date.now() + 10 * 86400000);
  const ymd = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  await page.getByLabel('Titel').fill('Tag der offenen Tür');
  await page.getByLabel('Datum').fill(ymd);
  await page.getByLabel('Beginn (optional)').fill('14:00');
  await page.getByLabel('Ort').fill('Vereinsheim');
  await page.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Termin angelegt');
  await expect(page.locator('.row', { hasText: 'Tag der offenen Tür' })).toBeVisible();
  await shot(page, '10-termine-verwalten');
});

test('Gast ohne Anmeldung sieht öffentliche Termine und News', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect(page.getByText('Vereinsabend')).toHaveCount(0); // nur im Kalender für Mitglieder
  await expect(page.getByRole('button', { name: 'Meins' })).toHaveCount(0);
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await shot(page, '11-gast-termine');

  await page.getByRole('button', { name: 'News' }).click();
  await expect(page.locator('.news-card').first()).toBeVisible();
  await page.locator('.news-card').first().click();
  await expect(page.getByRole('link', { name: 'Auf der Webseite öffnen' })).toBeVisible();
  await shot(page, '12-gast-news');

  const status = await page.evaluate(
    async () => (await fetch(window.KOMPANIE_CONFIG!.apiBase + 'me/points', { credentials: 'same-origin' })).status,
  );
  expect(status).toBe(401);
});

test('Geteilter Link: Gast meldet sich an und landet auf der Seite; Teilen-Knopf liefert die Adresse', async ({ page }) => {
  await page.context().clearCookies();
  // Teilen-Menü des Geräts nachbilden: Die App gibt ihm die Adresse der Seite.
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'share', {
      value: async (data: ShareData) => {
        (window as unknown as { shared: ShareData }).shared = data;
      },
    });
  });
  await page.goto('/app/#/meins/punkte');
  const hint = page.locator('.login-first');
  await expect(hint).toBeVisible();
  await hint.getByRole('button', { name: 'Anmelden' }).click();
  await fillLogin(page, 'mitglied1', PASSWORD);
  await expect(page).toHaveURL(/\/app\/#\/meins\/punkte$/);
  await expect(page.locator('.topbar-title')).toHaveText('Meins');
  await expect(page.locator('.login-first')).toHaveCount(0);

  await page.getByRole('button', { name: 'Link zu dieser Seite teilen' }).click();
  const shared = await page.evaluate(() => (window as unknown as { shared?: ShareData }).shared);
  expect(shared?.url).toMatch(/\/app\/#\/meins\/punkte$/);
  expect(shared?.title).toContain('Meins');
});

/**
 * Headless-Chromium hat keinen Push-Dienst: Erlaubnis und PushManager nachbilden. Das Abo hat einen echten
 * P-256-Schlüssel (der Server prüft ihn) und liegt im localStorage, damit es ein Neuladen übersteht.
 */
async function fakePush(page: Page) {
  await page.addInitScript(() => {
    Object.defineProperty(Notification, 'permission', { get: () => localStorage.getItem('fake-push-perm') ?? 'default' });
    Notification.requestPermission = async () => {
      localStorage.setItem('fake-push-perm', 'granted');
      return 'granted';
    };
    const b64u = (buf: ArrayBuffer) =>
      btoa(String.fromCharCode(...new Uint8Array(buf)))
        .replace(/\+/g, '-')
        .replace(/\//g, '_')
        .replace(/=+$/, '');
    const make = (json: { endpoint: string; keys: { p256dh: string; auth: string } }, key: ArrayBuffer) =>
      ({
        endpoint: json.endpoint,
        options: { applicationServerKey: key, userVisibleOnly: true },
        toJSON: () => json,
        unsubscribe: async () => {
          localStorage.removeItem('fake-push-sub');
          return true;
        },
      }) as unknown as PushSubscription;
    PushManager.prototype.getSubscription = async () => {
      const saved = localStorage.getItem('fake-push-sub');
      if (!saved) return null;
      const { json, key } = JSON.parse(saved);
      return make(json, Uint8Array.from(atob(key), (c) => c.charCodeAt(0)).buffer);
    };
    PushManager.prototype.subscribe = async (options?: PushSubscriptionOptionsInit) => {
      const pair = await crypto.subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, true, ['deriveBits']);
      const raw = await crypto.subtle.exportKey('raw', pair.publicKey);
      const json = {
        endpoint: 'https://fcm.googleapis.com/fcm/send/e2e-' + crypto.randomUUID(),
        keys: { p256dh: b64u(raw), auth: b64u(crypto.getRandomValues(new Uint8Array(16)).buffer) },
      };
      const key = new Uint8Array(options!.applicationServerKey as ArrayBuffer).slice().buffer;
      localStorage.setItem('fake-push-sub', JSON.stringify({ json, key: btoa(String.fromCharCode(...new Uint8Array(key))) }));
      return make(json, key);
    };
  });
}

test('iPhone im Browser-Tab: Fenster nach der Anmeldung führt zu „App installieren“', async ({ page }) => {
  await page.goto('/app/');
  await page.evaluate(() => {
    localStorage.setItem('e2e-keep-push-hint', '1');
    localStorage.removeItem('kompanie-push-hint-later');
    localStorage.removeItem('kompanie-push-hint-round');
  });
  await login(page, 'mitglied1');
  const hint = page.getByRole('dialog', { name: 'Nichts mehr verpassen' });
  await expect(hint).toContainText('nur in der installierten App');
  await hint.getByRole('button', { name: 'App installieren' }).click();
  await expect(page).toHaveURL(/#\/installieren$/);
  await expect(hint).toHaveCount(0);
  // Einmal je Runde: nach dem Neustart nicht wieder
  await page.goto('/app/');
  await page.reload();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(hint).toHaveCount(0);
});

test('Benachrichtigungen auf dem iPhone: erst die App installieren', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.getByRole('button', { name: 'Bei neuen Terminen benachrichtigen' }).click();
  await expect(page.getByText('nur in der installierten App')).toBeVisible();
  await page.getByRole('button', { name: 'App installieren' }).click();
  await expect(page).toHaveURL(/#\/installieren$/);
});

test.describe('Android', () => {
  const { defaultBrowserType: _browser, ...pixel } = devices['Pixel 7'];
  test.use(pixel);

  test('Benachrichtigungen: Gast ohne Konto und Mitglied schalten sie ein und aus', async ({ page }) => {
    await fakePush(page);
    await page.context().clearCookies();
    await page.goto('/app/');
    await page.evaluate(() => navigator.serviceWorker.ready);
    await page.getByRole('button', { name: 'Bei neuen Terminen benachrichtigen' }).click();
    await expect(page.getByRole('heading', { name: 'Benachrichtigungen' }).last()).toBeVisible();
    // Gäste: nur Öffentliches
    await expect(page.getByLabel('Termine: neue und geänderte')).toBeChecked();
    await expect(page.getByLabel('Schwarzes Brett: öffentliche Nachrichten')).toBeChecked();
    await expect(page.getByText('Schwarzes Brett: dringende Nachrichten')).toHaveCount(0);
    await expect(page.getByText('Kasse: neue Einträge')).toHaveCount(0);
    await page.getByLabel('News: neue Beiträge').uncheck();
    await page.getByRole('button', { name: 'Benachrichtigungen einschalten' }).click();
    await expect(page.getByRole('button', { name: 'Testnachricht senden' })).toBeVisible();
    await shot(page, '13-benachrichtigungen-gast');
    // Der Service Worker zeigt eine Nachricht an (über das DevTools-Protokoll zugestellt, ohne Push-Dienst).
    await page.context().grantPermissions(['notifications']);
    const cdp = await page.context().newCDPSession(page);
    const regs: string[] = [];
    cdp.on('ServiceWorker.workerRegistrationUpdated', (e) => regs.push(...e.registrations.map((r) => r.registrationId)));
    await cdp.send('ServiceWorker.enable');
    await expect.poll(() => regs.length).toBeGreaterThan(0);
    // Headless-Chromium verwirft gelegentlich eine angezeigte Benachrichtigung: Das Push-Ereignis kommt an und
    // showNotification() meldet Erfolg, getNotifications() liefert direkt danach aber nichts (Issue #68, etwa jeder
    // zehnte Lauf). Dann noch einmal zustellen; dieselbe Kennung (tag) ersetzt die vorige, es bleibt eine.
    await expect(async () => {
      await cdp.send('ServiceWorker.deliverPushMessage', {
        origin: new URL(page.url()).origin,
        registrationId: regs[0],
        data: JSON.stringify({ title: 'Neuer Termin', body: 'Sommerfest', route: 'termine', tag: 'termin-1' }),
      });
      await expect
        .poll(
          () =>
            page.evaluate(async () =>
              (await (await navigator.serviceWorker.ready).getNotifications()).map((n) => [n.title, n.body, n.tag, n.data.route, n.icon]),
            ),
          { timeout: 3000 },
        )
        .toEqual([['Neuer Termin', 'Sommerfest', 'termin-1', 'termine', expect.stringMatching(/icons\/icon-192\.png$/)]]);
    }).toPass({ timeout: 15_000 });
    // Der Server kennt das Abo samt Auswahl (auch nach dem Neuladen).
    await page.reload();
    await expect(page.getByRole('button', { name: 'Testnachricht senden' })).toBeVisible();
    await expect(page.getByLabel('News: neue Beiträge')).not.toBeChecked();
    await page.getByRole('button', { name: 'Benachrichtigungen ausschalten' }).click();
    await expect(page.getByRole('button', { name: 'Benachrichtigungen einschalten' })).toBeVisible();

    // Mitglied: eigene Punkte und Kasse, Schalter für Beträge. Erlaubt, aber ausgeschaltet: Nach dem Update fragt das
    // Fenster einmal (pushHint.ts, Runde), danach nicht mehr.
    await login(page, 'mitglied1');
    const once = page.getByRole('dialog', { name: 'Nichts mehr verpassen' });
    await once.getByRole('button', { name: 'Nicht jetzt' }).click();
    await expect(once).toHaveCount(0);
    await page.reload();
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(once).toHaveCount(0);
    await openKonto(page);
    await kontoBereich(page, 'Benachrichtigungen');
    await page.getByRole('button', { name: 'Benachrichtigungen einstellen' }).click();
    await expect(page.getByLabel('Punkte: neue Einträge')).toBeChecked();
    await expect(page.getByLabel('Kasse: neue Einträge')).toBeChecked();
    await expect(page.getByLabel('Schwarzes Brett: dringende Nachrichten')).toBeChecked();
    await expect(page.getByLabel('Umfragen: neue Umfrage und Erinnerung')).toBeChecked();
    await expect(page.getByLabel('Geburtstage: am Tag selbst')).toBeChecked();
    await expect(page.getByLabel('Kasse: Betrag und Grund in der Nachricht zeigen')).not.toBeChecked();
    await page.getByRole('button', { name: 'Benachrichtigungen einschalten' }).click();
    await expect(page.getByRole('button', { name: 'Testnachricht senden' })).toBeVisible();
    await page.getByLabel('Kasse: Betrag und Grund in der Nachricht zeigen').check();
    const device = await page.evaluate(() => JSON.parse(localStorage.getItem('fake-push-sub') ?? 'null').json);
    const status = async () =>
      page.evaluate(async (d) => {
        const c = window.KOMPANIE_CONFIG!;
        const res = await fetch(c.apiBase + 'me/push/status', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [c.csrf.header]: c.csrf.token },
          body: JSON.stringify({ endpoint: d.endpoint }),
        });
        return (await res.json()).subscription;
      }, device);
    await expect.poll(status).toEqual({
      types: [
        'board',
        'board_reminder',
        'polls',
        'birthdays',
        'reports',
        'penalties',
        'points',
        'ranks',
        'titles',
        'events',
        'reminder',
        'lists',
        'work_duties',
        'news',
      ],
      details: true,
    });

    // Abmelden meldet das Gerät beim Server ab.
    await openKonto(page);
    await page.getByRole('button', { name: 'Abmelden' }).click();
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    expect(await page.evaluate(() => localStorage.getItem('fake-push-sub'))).toBeNull();
    await login(page, 'mitglied1');
    expect(await status()).toBeNull();
  });

  test('Nach der Anmeldung: Fenster schaltet Benachrichtigungen mit allen Arten ein, „Nicht jetzt“ blendet es aus', async ({ page }) => {
    await fakePush(page);
    await login(page, 'mitglied1');
    await page.evaluate(() => navigator.serviceWorker.ready);
    const hint = page.getByRole('dialog', { name: 'Nichts mehr verpassen' });
    await expect(hint).toBeVisible();
    await hint.getByRole('button', { name: 'Nicht jetzt' }).click();
    await expect(hint).toHaveCount(0);
    await page.reload();
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(hint).toHaveCount(0);

    // Auch auf einer anderen Seite als der Startseite (z. B. nach einem geteilten Link); ✕ zählt wie „Nicht jetzt“.
    await page.evaluate(() => localStorage.removeItem('kompanie-push-hint-later'));
    await page.goto('/app/#/news');
    await page.reload();
    await expect(hint).toBeVisible();
    await hint.getByRole('button', { name: 'Schließen' }).click();
    await expect(hint).toHaveCount(0);
    expect(await page.evaluate(() => localStorage.getItem('kompanie-push-hint-later'))).not.toBeNull();

    await page.evaluate(() => localStorage.removeItem('kompanie-push-hint-later'));
    await page.goto('/app/');
    await page.reload();
    await hint.getByRole('button', { name: 'Benachrichtigungen einschalten' }).click();
    await expect(page.getByText('Benachrichtigungen sind an')).toBeVisible();
    await expect(hint).toHaveCount(0);
    await openKonto(page);
    await kontoBereich(page, 'Benachrichtigungen');
    await page.getByRole('button', { name: 'Benachrichtigungen einstellen' }).click();
    for (const label of [
      'Punkte: neue Einträge',
      'Schwarzes Brett: dringende Nachrichten',
      'Termine: neue und geänderte',
      'News: neue Beiträge',
    ]) {
      await expect(page.getByLabel(label)).toBeChecked();
    }
    await page.getByRole('button', { name: 'Benachrichtigungen ausschalten' }).click();
    await expect(page.getByRole('button', { name: 'Benachrichtigungen einschalten' })).toBeVisible();
    // Der Browser hat schon gefragt: kein Hinweis mehr, auch wenn sie jetzt aus sind.
    await page.goto('/app/');
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(hint).toHaveCount(0);
  });
});

test('Tab-Wechsel zeigt sofort die zuletzt geladenen Daten', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  // Ab jetzt antwortet die API für Termine sehr langsam: Die Liste muss trotzdem sofort da sein.
  await page.context().route(/events/, async (route) => {
    await new Promise((r) => setTimeout(r, 8000));
    await route.continue().catch(() => undefined);
  });
  try {
    await page.getByRole('button', { name: 'News' }).click();
    await expect(page.locator('.news-card').first()).toBeVisible();
    await page.getByRole('button', { name: 'Termine', exact: true }).click();
    await expect(page.getByText('Tag der offenen Tür')).toBeVisible({ timeout: 1500 });
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test('Beim ersten Öffnen ohne gemerktes Gerüst steht ein allgemeines in der Form der Seite, keine Ladeschnecke', async ({ page }) => {
  await page.goto('/app/#/news');
  await expect(page.locator('.tabbar')).toBeVisible();
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  // Gemerkte Gerüste löschen, erst danach (ohne weiteres Laden) neu laden: wie das erste Öffnen auf einem Gerät
  await page.context().route(/news/, async (route) => {
    await new Promise((r) => setTimeout(r, 8000));
    await route.continue().catch(() => undefined);
  });
  try {
    await page.evaluate(async () => {
      await caches.delete('kompanie-ansicht-geruest-v1');
      await caches.delete('kompanie-data-v2');
    });
    await page.reload();
    await expect(page.locator('.skeleton[data-shape="news"] .news-card').first()).toBeVisible({ timeout: 1500 });
    await expect(page.getByRole('status').filter({ hasText: 'Lädt …' })).toHaveCount(1);
    await expect(page.locator('.spinner')).toHaveCount(0);
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test('Ohne gespeicherte Daten zeigt eine Seite beim Laden ihr Gerüst statt „Lädt …“', async ({ page }) => {
  await page.context().clearCookies();
  // Laufende Abrufe der News, auch die des Service Workers (die sieht nur der Kontext, nicht die Seite).
  const running = new Set<Request>();
  page.context().on('request', (r) => /news/.test(r.url()) && running.add(r));
  page.context().on('requestfinished', (r) => running.delete(r));
  page.context().on('requestfailed', (r) => running.delete(r));
  const layouts = () =>
    page.evaluate(async () => {
      const cache = await caches.open('kompanie-ansicht-geruest-v1');
      return Promise.all((await cache.keys()).map(async (k) => decodeURIComponent(k.url) + (await (await cache.match(k))!.text())));
    });
  // Erst über die Navigation zu den News, später direkt: Das Gerüst muss trotzdem passen.
  await page.goto('/app/');
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await page.getByRole('button', { name: 'News' }).click();
  await expect(page.locator('.news-card').first()).toBeVisible();
  // Sofort weiter (wie in WordPress, wo die Daten schnell da sind): Das Gerüst ist trotzdem gemerkt.
  await page.getByRole('button', { name: 'Termine', exact: true }).click();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect.poll(async () => (await layouts()).some((l) => l.includes('/news|'))).toBe(true);
  // Nur der Aufbau, kein Text
  expect((await layouts()).join('')).not.toContain('Tag der offenen Tür');

  // Keine gespeicherten Daten (auch nicht beim Service Worker), News antworten sehr langsam. Erst verlangsamen, dann
  // leeren: Ein Abruf des Service Workers, der vorher begann, speichert seine Antwort sonst nach dem Löschen wieder, und
  // die News kämen beim Neuladen sofort, ohne Gerüst. Also warten, bis er fertig ist, und prüfen, dass es leer bleibt.
  await page.context().route(/news/, async (route) => {
    await new Promise((r) => setTimeout(r, 8000));
    await route.continue().catch(() => undefined);
  });
  try {
    const before = [...running];
    await expect.poll(() => before.filter((r) => running.has(r)).length).toBe(0);
    await expect
      .poll(() =>
        page.evaluate(async () => {
          await caches.delete('kompanie-data-v2');
          await new Promise((r) => setTimeout(r, 300));
          const cache = await caches.open('kompanie-data-v2');
          return (await cache.keys()).some((k) => k.url.includes('news'));
        }),
      )
      .toBe(false);
    await page.goto('/app/#/news');
    await page.reload();
    // Das gemerkte Gerüst (ohne data-shape), nicht das allgemeine
    await expect(page.locator('.skeleton:not([data-shape]) .news-card').first()).toBeVisible({ timeout: 1500 });
    await expect(page.locator('.skeleton[data-shape]')).toHaveCount(0);
    await shot(page, 'geruest-news');
    await expect(page.locator('.news-card:not(.skeleton .news-card)').first()).toBeVisible({ timeout: 15000 });
    await expect(page.locator('.skeleton')).toHaveCount(0);
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test.describe('Vorabladen (Issue #104)', () => {
  // page.route und page.on('request') sehen Anfragen, die der Service Worker selbst stellt, nicht.
  test.use({ serviceWorkers: 'block' });

  /** Pfad einer API-Anfrage: eigenständig …/api/v1/…, WordPress …/kompanie-app/v1/… (auch ?rest_route=…) */
  const API_PATH = /\/(?:api|kompanie-app)\/v1(\/[^?&]*)/;

  /** Anfragen an die API mitschreiben (Pfad, z. B. „/news“), dazu Antworten mit 403. preview: nur die der Vorschau. */
  function watchApi(page: Page, preview = false) {
    const paths: string[] = [];
    const forbidden: string[] = [];
    page.on('request', (r) => {
      const m = decodeURIComponent(r.url()).match(API_PATH);
      if (m && r.method() === 'GET' && (!preview || r.headers()['x-kompanie-preview'])) paths.push(m[1]);
    });
    page.on('response', (r) => {
      if (r.status() === 403) forbidden.push(r.url());
    });
    return { paths, forbidden, count: (p: string) => paths.filter((x) => x === p).length };
  }

  /** Termine sind geladen (mit oder ohne öffentliche Termine, je nachdem, welche Tests vorher liefen). */
  const startPageLoaded = (page: Page) => expect(page.getByText(/Tag der offenen Tür|Zurzeit steht nichts an/)).toBeVisible();

  /** Datensparmodus (navigator.connection.saveData) wie in Chrome auf Android */
  const saveData = (page: Page) =>
    page.addInitScript(() => Object.defineProperty(navigator, 'connection', { value: { saveData: true, effectiveType: '4g' } }));

  /** API ab jetzt sehr langsam: Was nicht schon vorab da ist, zeigt „Lädt …“ bzw. das Gerüst. */
  // Nur Anfragen an die API bremsen, nicht Programmteile, deren Name zufällig passt (z. B. galleryIcons-….js)
  const slowApi = (page: Page, re: RegExp) =>
    page.route(
      (url) => re.test(decodeURIComponent(url.toString()).match(API_PATH)?.[1] ?? ''),
      async (route) => {
        await new Promise((r) => setTimeout(r, 8000));
        await route.continue().catch(() => undefined);
      },
    );

  test('Leerlauf: Die übrigen Tabs sind beim ersten Öffnen sofort da, ohne 403', async ({ page }) => {
    const api = watchApi(page);
    await login(page, 'mitglied1');
    await expect(page.getByText('Vereinsabend')).toBeVisible();
    // Nach dem Start im Leerlauf, eins nach dem anderen (Reihenfolge der Tab-Leiste)
    await expect.poll(() => api.count('/me')).toBeGreaterThan(0);
    for (const p of ['/news', '/gallery', '/documents', '/directory']) expect(api.count(p), p).toBeGreaterThan(0);
    // Nichts aus der Verwaltung (Mitglied hat keine), keine abgelehnten Anfragen
    expect(api.paths.filter((p) => p.startsWith('/admin'))).toEqual([]);
    expect(api.forbidden).toEqual([]);

    await slowApi(page, /news|gallery|documents/);
    try {
      const tabbar = page.locator('.tabbar');
      await tabbar.getByRole('button', { name: 'News' }).click();
      await expect(page.locator('.news-card').first()).toBeVisible({ timeout: 1500 });
      await tabbar.getByRole('button', { name: 'Galerie' }).click();
      await expect(page.locator('.album-card').first()).toBeVisible({ timeout: 1500 });
      await internMenu(page, 'Dokumente');
      await expect(page.locator('.doc-group, .empty').first()).toBeVisible({ timeout: 1500 });
      await expect(page.locator('.loading, .skeleton')).toHaveCount(0);
    } finally {
      await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
  });

  test('Sitzung endet, während im Hintergrund vorab geladen wird: keine Weiterleitung zur Anmeldung', async ({ page }) => {
    const api = watchApi(page);
    await login(page, 'mitglied1');
    await expect(page.getByText('Vereinsabend')).toBeVisible();
    // Abgemeldet (z. B. Sitzung abgelaufen), bevor die App im Leerlauf vorab lädt: /me antwortet dann mit 401.
    await page.context().clearCookies();
    await expect.poll(() => api.count('/me')).toBeGreaterThan(0);
    await page.waitForTimeout(500);
    await expect(page).not.toHaveURL(/#\/anmelden|wp-login\.php/);
    await expect(page.getByText('Vereinsabend')).toBeVisible();
  });

  test('Antippen: Die Anfrage startet bei pointerdown, vor dem Wechsel der Ansicht; ebenso ein Album', async ({ page }) => {
    // Im Datensparmodus lädt die App im Leerlauf nichts vorab: So zählt hier nur das Antippen.
    await saveData(page);
    const api = watchApi(page);
    await page.context().clearCookies();
    await page.goto('/app/');
    await startPageLoaded(page);
    const news = page.locator('.tabbar').getByRole('button', { name: 'News' });
    await news.dispatchEvent('pointerdown');
    await expect.poll(() => api.count('/news')).toBe(1);
    await expect(page).not.toHaveURL(/#\/news/);
    await news.click();
    await expect(page.locator('.news-card').first()).toBeVisible();
    // Die Ansicht wartet auf die schon laufende Anfrage bzw. nimmt ihre Antwort, statt noch einmal zu fragen.
    expect(api.count('/news')).toBe(1);

    await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
    const album = page.locator('.album-card', { hasText: 'Sommerfest' });
    await expect(album).toBeVisible();
    const before = api.paths.filter((p) => /^\/gallery\/\d+$/.test(p)).length;
    await album.dispatchEvent('pointerdown');
    await expect.poll(() => api.paths.filter((p) => /^\/gallery\/\d+$/.test(p)).length).toBe(before + 1);
    await album.click();
    await expect(page.locator('.photo')).toHaveCount(2);
    expect(api.paths.filter((p) => /^\/gallery\/\d+$/.test(p)).length).toBe(before + 1);
  });

  test('Datensparmodus: im Leerlauf nichts vorab', async ({ page }) => {
    await saveData(page);
    const api = watchApi(page);
    await page.context().clearCookies();
    await page.goto('/app/');
    await startPageLoaded(page);
    // Ohne Datensparmodus käme die erste Vorab-Anfrage nach etwa einer Sekunde (Test oben).
    await page.waitForTimeout(3000);
    expect(api.count('/news')).toBe(0);
    expect(api.count('/gallery')).toBe(0);
  });

  test('Vorschau „App als Rolle ansehen“: kein Vorabladen, auch nicht beim Antippen', async ({ page }) => {
    await login(page, 'admin', ADMIN_PASSWORD);
    await page.evaluate(() => sessionStorage.setItem('kompanie-preview', '@public'));
    // Nur Anfragen der Vorschau: Die Admin-Ansicht davor lädt im Leerlauf noch vorab.
    const api = watchApi(page, true);
    await page.goto('/app/#/termine');
    await page.reload();
    await expect(page.locator('.preview-banner')).toHaveText(/Vorschau ohne Anmeldung/);
    await startPageLoaded(page);
    expect(api.paths.length).toBeGreaterThan(0); // Die Vorschau lädt ihre Startseite mit dem Header.
    await page.waitForTimeout(3000);
    await page.locator('.tabbar').getByRole('button', { name: 'News' }).dispatchEvent('pointerdown');
    await page.waitForTimeout(500);
    expect(api.count('/news')).toBe(0);
    expect(api.count('/gallery')).toBe(0);
    await page.locator('.preview-banner').getByRole('button', { name: 'Beenden' }).click();
    await expect(page.locator('.preview-banner')).toHaveCount(0);
  });
});

test('Admin stuft ein Mitglied zum Gast herab und zurück', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  if (!STANDALONE) await expect(page.locator('.role-control option', { hasText: 'Admin' })).toHaveCount(0); // WordPress: Admins im Backend
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Gast' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Gast');
  await shot(page, '13-rolle');

  await login(page, 'mitglied2');
  // Als Gast keine eigenen Daten: „Meins“ zeigt nur das Konto, ohne Tabs.
  await openKonto(page);
  await expect(page.locator('.meins-menu')).toHaveCount(0);

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.getByRole('button', { name: 'Filter und Sortierung' }).click();
  await page.getByLabel('Auch Gast-Konten anzeigen').check();
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Mitglied' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Mitglied');
});

test('Standardrolle „Termine verwalten“: Termine pflegen ja, Punkte und Strafen nein', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Termine verwalten' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Termine verwalten');

  await login(page, 'mitglied2');
  await expect(page.getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await expect(page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' })).toBeVisible();
  // Die Rechte auf dem Server prüft das API-Szenario (tests/contract) für beide Varianten.

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Mitglied' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Mitglied');
});

test('Admin gibt einem Mitglied einzeln ein Recht und nimmt es wieder', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  const rechte = page.locator('.member-rights');
  await rechte.getByRole('button', { name: 'Alle aufklappen' }).click();
  await expect(rechte.getByLabel(/^Gehört zur Kompanie/)).toBeChecked();
  await rechte.getByLabel('Öffentliche Termine pflegen').check();
  await expect(rechte.locator('.badge-override')).toHaveText('zusätzlich');
  await rechte.getByRole('button', { name: 'Rechte speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Rechte gespeichert');
  await shot(page, '20b-rechte');

  await login(page, 'mitglied2');
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await expect(page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' })).toBeVisible();

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await expect(page.locator('.member-level')).toContainText('mit Ausnahmen bei den Rechten');
  await memberAccount(page);
  await rechte.getByRole('button', { name: 'Wie die Rolle' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Rechte wie die Rolle');
  await expect(rechte.getByLabel('Öffentliche Termine pflegen')).not.toBeChecked();

  await login(page, 'mitglied2');
  await expect(page.getByRole('button', { name: 'Öffentliche Termine verwalten' })).toHaveCount(0);
});

test('Admin legt eine eigene Rolle an, vergibt sie und löscht sie wieder', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  const rollen = page.locator('#einstellungen-rollen');
  await expect(rollen.locator('.row-title', { hasText: SPIESS })).toBeVisible();
  // Rollenname in einer Feldbeschriftung in Großbuchstaben: „SPIEẞ“ statt „SPIESS“; das Feld heißt weiter „Spieß“.
  const gruppen = rollen.locator('.attendance-group-form');
  await expect(gruppen.getByText('Spieẞ', { exact: true })).toBeVisible();
  await expect(gruppen.getByLabel(SPIESS)).toBeVisible();
  await expect(rollen.locator('.row-title', { hasText: 'Kasse verwalten' })).toBeVisible(); // Standardrolle des Bereichs
  // „+ Neue Rolle“ klebt nicht an der letzten Rolle.
  expect(await gapBetween(rollen.locator('.role-list'), rollen.getByRole('button', { name: '+ Neue Rolle' }))).toBeGreaterThanOrEqual(12);
  await rollen.getByRole('button', { name: '+ Neue Rolle' }).click();
  await rollen.getByLabel('Name der Rolle').fill('Kassenwart');
  await rollen.getByRole('button', { name: /^Kompanie verwalten/ }).click();
  await rollen.getByLabel(/^Kasse vergeben/).check();
  await rollen.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Rolle angelegt');
  await expect(rollen.locator('.row', { hasText: 'Kassenwart' })).toContainText('0 Personen');
  await shot(page, '20-rollen');

  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Kassenwart' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Kassenwart');

  await login(page, 'mitglied2');
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Öffentliche Termine verwalten' })).toHaveCount(0);

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  await rollen.getByRole('button', { name: 'Kassenwart bearbeiten' }).click();
  await rollen.getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Rolle gelöscht');
  await expect(rollen.locator('.row', { hasText: 'Kassenwart' })).toHaveCount(0);
});

test('Wer sieht was: Gruppen einklappbar, Mitglied ohne Punktekatalog sieht den Knopf unter „Intern“ nicht', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  const rollen = page.locator('#einstellungen-rollen');
  // Im Formular der Rolle: Gruppen zu Beginn zu, aufklappen zeigt die Haken; Haken der Gruppe für alle.
  await rollen.getByRole('button', { name: 'Mitglied bearbeiten' }).click();
  const intern = rollen.locator('.rights-group-toggle', { hasText: /^Intern/ });
  await expect(intern).toHaveAttribute('aria-expanded', 'false');
  await expect(rollen.getByLabel('Punktekatalog', { exact: true })).toBeHidden();
  await intern.click();
  await expect(intern).toHaveAttribute('aria-expanded', 'true');
  await expect(rollen.getByLabel('Punktekatalog', { exact: true })).toBeChecked();
  await expect(rollen.getByLabel('Intern: alle')).toBeChecked();
  await expect(rollen.getByLabel(/^Gehört zur Kompanie/)).toBeDisabled();
  await rollen.getByRole('button', { name: 'Abbrechen' }).click();

  // Übersicht: Punktekatalog für Mitglied abhaken, speichern.
  await rollen.getByRole('button', { name: 'Wer sieht was' }).click();
  await rollen.locator('.rights-matrix-toggle', { hasText: /^Intern/ }).click();
  await rollen.getByLabel('Punktekatalog für Mitglied').uncheck();
  await expect(rollen.getByLabel('Intern für Mitglied')).not.toBeChecked();
  await shot(page, '20c-wer-sieht-was');
  await rollen.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Rechte gespeichert');

  await login(page, 'mitglied1');
  await page.locator('.tabbar').getByRole('button', { name: 'Intern' }).click();
  await expect(page.getByRole('button', { name: 'Dienstgrade' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Punktekatalog' })).toHaveCount(0);

  // Wieder wie vorher.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  await rollen.getByRole('button', { name: 'Wer sieht was' }).click();
  await rollen.locator('.rights-matrix-toggle', { hasText: /^Intern/ }).click();
  await rollen.getByLabel('Punktekatalog für Mitglied').check();
  await rollen.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Rechte gespeichert');
});

test('Zusatzrollen: Mitglied bekommt „Termine verwalten“ dazu, hat die Rechte beider Rollen, Filter findet sie', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  const extra = page.locator('.extra-roles');
  // Feste Rollen sind nur Grundrolle.
  await expect(extra.getByLabel('Mitglied', { exact: true })).toHaveCount(0);
  await extra.getByLabel('Termine verwalten').check();
  await expect(page.locator('.toast')).toHaveText('Zusatzrolle vergeben: Termine verwalten');
  await expect(page.locator('.role-control').getByLabel('Grundrolle')).toHaveValue('member');
  await shot(page, '21-zusatzrollen');

  // Liste zeigt keine Rollen, Filter findet die Person über die Zusatzrolle.
  await page.getByRole('button', { name: '‹ Alle Mitglieder' }).click();
  await expect(page.locator('.row', { hasText: 'Mitglied2' }).locator('.badge-role')).toHaveCount(0);
  await page.getByRole('button', { name: 'Filter und Sortierung' }).click();
  await page.getByLabel('Nach Rolle filtern').selectOption({ label: 'Termine verwalten' });
  await expect(page.locator('.card-list .row', { hasText: 'Mitglied2' })).toBeVisible();
  await expect(page.locator('.card-list .row', { hasText: 'Mitglied1' })).toHaveCount(0);

  // Rechte beider Rollen: Mitgliederbereich und Termine pflegen.
  await login(page, 'mitglied2');
  await expect(page.getByRole('button', { name: 'Meins' })).toBeVisible();
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await expect(page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' })).toBeVisible();
  await openKonto(page);
  await expect(page.locator('.account-card').first()).toContainText('Rollen: Mitglied, Termine verwalten');

  // Vorschau als Person (Grundrolle und Zusatzrolle zusammen): Banner mit Namen und Rollen, Beenden führt zurück.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.getByRole('button', { name: /^App als .*Mitglied2.* ansehen$/ }).click();
  const banner = page.locator('.preview-banner');
  await expect(banner).toHaveText(/Vorschau als .*Mitglied2.* \(Mitglied, Termine verwalten\) – nur ansehen/);
  await expect(page.getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Öffentliche Termine verwalten' })).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await banner.getByRole('button', { name: 'Beenden' }).click();
  await expect(banner).toHaveCount(0);
  await expect(page.locator('.member-account')).toBeVisible();

  await memberAccount(page);
  await page.locator('.extra-roles').getByLabel('Termine verwalten').uncheck();
  await expect(page.locator('.toast')).toHaveText('Zusatzrolle entfernt: Termine verwalten');
});

test('Vorschau: Admin sieht die App als Mitglied und ohne Anmeldung, nur zum Ansehen, danach wieder als Admin', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const openRoles = async () => {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Rollen', { exact: true }) })
      .click();
  };
  await openRoles();
  const rollen = page.locator('#einstellungen-rollen');
  await expect(rollen.getByRole('button', { name: 'App als Admin ansehen' })).toHaveCount(0);
  await rollen.getByRole('button', { name: 'App als Mitglied ansehen' }).click();

  // Wie ein Mitglied: Navigation ohne Verwaltung und Einstellungen, eigene Daten des Admins, Banner auf jeder Seite.
  const banner = page.locator('.preview-banner');
  await expect(banner).toHaveText(/Vorschau als Mitglied – nur ansehen/);
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await shot(page, '22-vorschau-mitglied');
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.stat-label').first()).toBeVisible();
  await expect(banner).toBeVisible();
  await page.goto('/app/#/einstellungen');
  await expect(page.locator('.topbar-title')).not.toHaveText('Einstellungen');
  await expect(banner).toBeVisible();
  // Neu laden: Die Vorschau bleibt in diesem Tab; ein anderer Tab zeigt die Admin-Ansicht.
  await page.reload();
  await expect(banner).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  const other = await page.context().newPage();
  await other.goto('/app/');
  await expect(other.locator('.tabbar').getByRole('button', { name: MANAGER })).toBeVisible();
  await expect(other.locator('.preview-banner')).toHaveCount(0);
  await other.close();

  // Nur ansehen: Der Server lehnt Änderungen ab, die App zeigt die Meldung.
  await openKonto(page);
  await kontoBereich(page, 'Passwort ändern');
  await page.getByLabel('Aktuelles Passwort').fill(ADMIN_PASSWORD);
  await page.getByLabel(/^Neues Passwort \(/).fill('Vorschau-Passwort-1');
  await page.getByLabel('Neues Passwort wiederholen').fill('Vorschau-Passwort-1');
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.form-error')).toHaveText('In der Vorschau kannst du nichts ändern.');
  await expect(banner).toBeVisible();

  // Beenden: zurück in die Einstellungen, wieder mit allen Rechten.
  await banner.getByRole('button', { name: 'Beenden' }).click();
  await expect(rollen).toBeVisible();
  await expect(banner).toHaveCount(0);
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toBeVisible();

  // Ohne Anmeldung: nur Öffentliches, mit „Login“ oben.
  await rollen.getByRole('button', { name: 'App ohne Anmeldung ansehen' }).click();
  await expect(banner).toHaveText(/Vorschau ohne Anmeldung – nur ansehen/);
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect(page.getByText('Vereinsabend')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Meins' })).toHaveCount(0);
  await banner.getByRole('button', { name: 'Beenden' }).click();
  await expect(rollen).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
});

/**
 * In der Großansicht der Galerie waagerecht wischen (Touch über CDP, wie ein Finger), um die Mitte des Bildschirms oder
 * um die Stelle at. hold: Finger liegen lassen; release() hebt ihn ab.
 */
async function lightboxSwipe(page: Page, dx: number, hold = false, at?: { x: number; y: number }) {
  const cdp = await page.context().newCDPSession(page);
  const { width, height } = page.viewportSize()!;
  const x = (at?.x ?? width / 2) - dx / 2;
  const y = at?.y ?? height / 2;
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const f of [0.25, 0.5, 0.75, 1]) {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx * f, y }] });
  }
  const release = async () => {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await cdp.detach();
  };
  if (!hold) await release();
  return { release };
}

test('Galerie: Gäste sehen öffentliche Bilder, Mitglieder zusätzlich interne', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/#/galerie');
  await expect(page.locator('.album-card', { hasText: 'Sommerfest' })).toBeVisible();
  await expect(page.locator('.album-card', { hasText: 'Vereinsabend' })).toHaveCount(0);
  await page.locator('.album-card', { hasText: 'Sommerfest' }).click();
  await expect(page.locator('.photo')).toHaveCount(2);
  await expect(page.locator('.photo[data-intern]')).toHaveCount(0);
  await page.locator('.photo').first().click();
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  // Wischen: Das Bild folgt dem Finger, daneben steht schon das nächste; zu kurz gezogen schnappt es zurück.
  const lb = await lightboxSwipe(page, -30, true);
  await expect(page.locator('.lb-peek-next img')).toBeVisible();
  // Touch-Bewegungen kommen erst mit dem nächsten Bild an, daher warten statt sofort lesen.
  await expect.poll(() => page.locator('.lb-track').evaluate((el) => el.style.transform)).toBe('translateX(-30px)');
  await lb.release();
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  await lightboxSwipe(page, -200);
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  expect(await page.locator('.lb-track').evaluate((el) => el.style.transform)).toBe('');
  await lightboxSwipe(page, 200);
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  // Zwei Finger auseinander: vergrößert; vergrößert verschiebt ein Finger das Bild statt zu blättern.
  const touch = (type: string, points: [number, number][]) =>
    page.locator('.lightbox').evaluate(
      (el, [type, points]) => {
        const touches = (points as [number, number][]).map(
          ([x, y], id) => new Touch({ identifier: id, target: el, clientX: x, clientY: y }),
        );
        el.dispatchEvent(
          new TouchEvent(type as string, {
            bubbles: true,
            touches: type === 'touchend' ? [] : touches,
            changedTouches: touches,
          }),
        );
      },
      [type, points] as const,
    );
  await touch('touchstart', [
    [150, 300],
    [200, 300],
  ]);
  await touch('touchmove', [
    [100, 300],
    [250, 300],
  ]);
  await touch('touchend', [
    [100, 300],
    [250, 300],
  ]);
  await expect(page.locator('.lb-track > img')).toHaveClass(/zoomed/);
  await touch('touchstart', [[200, 300]]);
  await touch('touchmove', [[100, 300]]);
  await touch('touchend', [[100, 300]]);
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  // Auch ein echter Finger (mit Pointer-Ereignissen) blättert vergrößert nicht.
  await lightboxSwipe(page, -200);
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  await page.keyboard.press('ArrowLeft');
  await expect(page.locator('.lb-track > img')).not.toHaveClass(/zoomed/);
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  await page.keyboard.press('ArrowRight');
  await shot(page, '15-galerie-lightbox');
  await page.keyboard.press('Escape');
  await expect(page.locator('.lightbox')).toHaveCount(0);

  await login(page, 'mitglied1');
  await page.getByRole('button', { name: 'Galerie' }).click();
  await expect(page.locator('.album-card', { hasText: 'Vereinsabend' })).toBeVisible();
  await expect(page.locator('.album-card .img-loading')).toHaveCount(0);
  await shot(page, '16-galerie-alben');
  await page.locator('.album-card', { hasText: 'Sommerfest' }).click();
  await expect(page.locator('.photo')).toHaveCount(3);
  await expect(page.locator('.photo[data-intern]')).toHaveCount(1);
  // Geladen: keine Ladeschnecke mehr, weder im Raster noch in der Übersicht oder der Großansicht.
  await expect(page.locator('.photo .img-loading')).toHaveCount(0);
  await page.locator('.photo[data-intern]').click();
  await expect(page.locator('.lb-track > img')).toBeVisible();
  await expect(page.locator('.lightbox .img-loading')).toHaveCount(0);
  await page.keyboard.press('Escape');
  const internSrc = await page.locator('.photo[data-intern] img').getAttribute('src');
  expect(internSrc).toContain('/app/foto/');
  const asMember = await page.request.get(internSrc!);
  expect(asMember.status()).toBe(200);
  expect(asMember.headers()['content-type']).toBe('image/jpeg');
  await shot(page, '17-galerie-album');

  await page.context().clearCookies();
  const asGuest = await page.request.get(internSrc!);
  expect(asGuest.status()).toBe(401);
});

test('Galerie: Zurück führt an die Stelle der Übersicht, Schließen der Großansicht zum zuletzt gezeigten Bild', async ({ page }) => {
  await login(page, 'mitglied1');
  // Niedrig, damit die Übersicht mit drei Alben scrollt.
  await page.setViewportSize({ width: 390, height: 260 });
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  const card = page.locator('.album-card', { hasText: 'Vereinsabend' });
  await expect(card).toBeVisible();
  const scrollY = () => page.evaluate(() => window.scrollY);
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  const bottom = await scrollY();
  expect(bottom).toBeGreaterThan(50);
  const near = (y: number) => async () => Math.abs((await scrollY()) - y) < 2;

  // Zurück im Browser
  await card.click();
  await expect(page.locator('.photo')).toHaveCount(1);
  await page.goBack();
  await expect(card).toBeVisible();
  await expect.poll(near(bottom)).toBe(true);

  // „‹ Alle Alben“
  await card.click();
  await expect(page.locator('.photo')).toHaveCount(1);
  expect(await scrollY()).toBe(0);
  await page.getByRole('button', { name: '‹ Alle Alben' }).click();
  await expect(card).toBeVisible();
  await expect.poll(near(bottom)).toBe(true);

  // Neu über die Tableiste geöffnet beginnt die Übersicht oben.
  await page.locator('.tabbar').getByRole('button', { name: 'Termine', exact: true }).click();
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  await expect(card).toBeVisible();
  expect(await scrollY()).toBe(0);

  // In der Großansicht weitergeblättert: Nach dem Schließen hat das zuletzt gezeigte Bild den Fokus.
  await page.locator('.album-card', { hasText: 'Sommerfest' }).click();
  await expect(page.locator('.photo')).toHaveCount(3);
  await page.locator('.photo').first().click();
  await page.keyboard.press('ArrowRight');
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('.lb-count')).toHaveText(/^3 \/ 3/);
  await page.keyboard.press('Escape');
  await expect(page.locator('.lightbox')).toHaveCount(0);
  await expect(page.locator('.photo').nth(2)).toBeFocused();
  await expect(page.locator('.photo').nth(2)).toBeInViewport();

  // Zurück bei offener Großansicht schließt nur sie, das Album bleibt.
  const albumUrl = page.url();
  await page.locator('.photo').nth(1).click();
  await expect(page.locator('.lb-count')).toHaveText('2 / 3');
  await page.goBack();
  await expect(page.locator('.lightbox')).toHaveCount(0);
  await expect(page.locator('.photo')).toHaveCount(3);
  expect(page.url()).toBe(albumUrl);
  await expect(page.locator('.photo').nth(1)).toBeFocused();
  // Nach dem Schließen (oben mit Escape, hier mit Zurück) bleibt kein Eintrag übrig: Zurück führt zur Übersicht.
  await page.goBack();
  await expect(page.locator('.album-card', { hasText: 'Sommerfest' })).toBeVisible();
  await page.setViewportSize(devices['iPhone 13'].viewport);
});

test('Galerie: Video mit ▶ im Album, spielt in der Großansicht aus Drive (Range)', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/#/galerie');
  const card = page.locator('.album-card', { hasText: 'Umzug' });
  await expect(card).toContainText('1 Bild · 1 Video');
  await card.click();
  await expect(page.locator('.photo')).toHaveCount(2);
  const tile = page.locator('.photo-video');
  await expect(tile).toHaveCount(1);
  await expect(tile.locator('.photo-play')).toBeVisible();
  await expect(tile.locator('.photo-duration')).toHaveText('0:02');
  // Der Browser fragt das Video mit Range ab; die App reicht den Ausschnitt aus Drive durch.
  const videoResponse = page.waitForResponse((r) => /\/foto\/\d+\/video/.test(r.url()));
  await tile.click();
  const video = page.locator('.lightbox video');
  await expect(video).toHaveAttribute('src', /\/foto\/\d+\/video/);
  const res = await videoResponse;
  expect(res.status()).toBe(206);
  expect(res.headers()['content-type']).toBe('video/webm');
  expect(res.headers()['content-range']).toMatch(/^bytes 0-\d+\/\d+$/);
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.readyState)).toBeGreaterThanOrEqual(1);
  expect(await video.evaluate((v: HTMLVideoElement) => Math.round(v.duration))).toBe(2);
  // Tippen auf das Bild des Videos spielt ab und hält an.
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(false);
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(true);
  // In der Leiste unten bedient Wischen den Player, auf dem Video blättert es (wie bei Bildern, mit dem Bild daneben).
  // Das Testvideo ist klein (160 × 90): kurze Wege, die auf dem Video bleiben.
  const box = (await video.boundingBox())!;
  const mid = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
  await lightboxSwipe(page, -120, false, { x: mid.x, y: box.y + box.height - 8 });
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  await expect(video).toHaveCount(1);
  const drag = await lightboxSwipe(page, -30, true, mid);
  await expect(page.locator('.lb-peek-next img')).toBeVisible();
  await drag.release();
  await lightboxSwipe(page, -120, false, mid);
  await expect(page.locator('.lightbox video')).toHaveCount(0);
  await expect(page.locator('.lb-track > img')).toBeVisible();
  // Zurück zum Video und mit der Pfeiltaste wieder zum Bild
  await lightboxSwipe(page, 200);
  await expect(page.locator('.lightbox video')).toHaveCount(1);
  // Nach dem Wischen startet schon das erste Tippen das Video (gemeldet: erst das zweite, weil der Browser dafür kein
  // click liefert).
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(false);
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(true);
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('.lightbox video')).toHaveCount(0);
  await expect(page.locator('.lb-track > img')).toBeVisible();
  await page.keyboard.press('Escape');
});

test('Galerie: Videos lassen sich herunterladen, einzeln und im ZIP des Albums', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const patch = (value: '0' | '1') =>
    page.evaluate(async (value) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + 'admin/settings', {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
        body: JSON.stringify({ gallery_downloads: value }),
      });
      return res.status;
    }, value);
  expect(await patch('1')).toBe(200);
  try {
    // Als Gast wie im Test oben (Umzug: ein Bild und ein Video)
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    await page.goto('/app/#/galerie');
    await page.locator('.album-card', { hasText: 'Umzug' }).click();
    await expect(page.locator('.photo')).toHaveCount(2);
    const size = readFileSync(new URL('../../../tests/fixtures/galerie-video.webm', import.meta.url)).length;

    const zipButton = page.getByRole('button', { name: /^Album herunterladen \(1 Bild · 1 Video, ZIP\)$/ });
    const [zip] = await Promise.all([page.waitForEvent('download'), zipButton.click()]);
    const bytes = readFileSync((await zip.path())!);
    expect(bytes.includes(Buffer.from('umzug.webm'))).toBe(true);
    expect(bytes.length).toBeGreaterThan(size);
    await expect(page.locator('.album-download [role=status]')).toHaveText('2 Dateien gespeichert.');

    await page.locator('.photo-video').click();
    const [single] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Video herunterladen' }).click()]);
    expect(single.suggestedFilename()).toBe('umzug.webm');
    expect(readFileSync((await single.path())!).length).toBe(size);
    await page.keyboard.press('Escape');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    expect(await patch('0')).toBe(200);
  }
});

test('iPhone: Banner führt zur bebilderten Installationsanleitung', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.evaluate(() => localStorage.removeItem('kompanie-install-hint-dismissed'));
  await page.reload();
  const banner = page.locator('.install-hint');
  await expect(banner).toContainText('Die App aufs Handy holen');
  await shot(page, '12-install-banner');
  await banner.getByRole('button', { name: "So geht's" }).click();
  await expect(page.locator('.topbar-title')).toHaveText('App installieren');
  await expect(page.locator('.install-step')).toHaveCount(4);
  await expect(page.locator('.install-pic text', { hasText: new URL(page.url()).host }).first()).toBeAttached();
  await expect(page.getByRole('button', { name: 'iPhone / iPad' })).toHaveAttribute('aria-pressed', 'true');
  await shot(page, '13-install-ios');
  await page.getByRole('button', { name: 'Android' }).click();
  await expect(page.locator('.install-step')).toHaveCount(3);

  // Eigene Adresse zum Weitergeben öffnet direkt die Anleitung.
  await page.goto('/app/installieren/');
  await expect(page.locator('.topbar-title')).toHaveText('App installieren');
  await expect(page).toHaveURL(/\/app\/#\/installieren$/);
  await expect(page.locator('.install-share code')).toHaveText(/\/app\/installieren\/$/);

  // Ausblenden bleibt gespeichert.
  await page.goto('/app/#/termine');
  await page.getByRole('button', { name: 'Hinweis schließen' }).click();
  await page.reload();
  await expect(page.locator('.topbar')).toBeVisible();
  await expect(page.locator('.install-hint')).toHaveCount(0);

  await login(page, 'mitglied1');
  await openKonto(page);
  await kontoBereich(page, 'App aufs Handy holen');
  await page.getByRole('button', { name: 'App installieren' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('App installieren');
});

test.describe('Android', () => {
  const { defaultBrowserType: _ignored, ...pixel } = devices['Pixel 7'];
  test.use(pixel);

  test('Installieren-Knopf öffnet den Installationsdialog des Browsers', async ({ page }) => {
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar')).toBeVisible();
    await page.evaluate(() => {
      const w = window as unknown as { __prompted: number };
      w.__prompted = 0;
      const ev = new Event('beforeinstallprompt', { cancelable: true }) as Event & Record<string, unknown>;
      ev.prompt = () => {
        w.__prompted++;
        return Promise.resolve();
      };
      ev.userChoice = Promise.resolve({ outcome: 'accepted' });
      window.dispatchEvent(ev);
    });
    const button = page.locator('.install-hint').getByRole('button', { name: 'Installieren' });
    await expect(button).toBeVisible();
    await shot(page, '14-install-android');
    await button.click();
    await expect(page.locator('.toast')).toContainText('Die App wird installiert');
    expect(await page.evaluate(() => (window as unknown as { __prompted: number }).__prompted)).toBe(1);
    await expect(page.locator('.install-hint').getByRole('button', { name: "So geht's" })).toBeVisible();
  });

  test('Anleitung in Chrome: Hinweis aufs Warten, bis Chrome den Installieren-Knopf freigibt', async ({ page }) => {
    await page.goto('/app/#/installieren');
    await expect(page.locator('.install-wait')).toContainText('30 Sekunden');
    await page.evaluate(() => {
      const ev = new Event('beforeinstallprompt', { cancelable: true }) as Event & Record<string, unknown>;
      ev.prompt = () => Promise.resolve();
      ev.userChoice = Promise.resolve({ outcome: 'dismissed' });
      window.dispatchEvent(ev);
    });
    await expect(page.locator('.install-intro').getByRole('button', { name: 'App installieren' })).toBeVisible();
    await expect(page.locator('.install-wait')).toHaveCount(0);
  });

  // Andere Browser als Chrome: Hinweis mit Grund (androidBrowser.ts), Weg zu Chrome und Schritte im eigenen Browser.
  for (const [name, ua, expected] of [
    ['Firefox', 'Mozilla/5.0 (Android 14; Mobile; rv:145.0) Gecko/145.0 Firefox/145.0', 'Firefox legt nur eine Verknüpfung'],
    [
      'Samsung Internet',
      'Mozilla/5.0 (Linux; Android 14; SM-S921B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36',
      'Ab Android 14 blockiert Google Play Protect',
    ],
    [
      'eingebauter Browser',
      'Mozilla/5.0 (Linux; Android 14; Pixel 8 Build/AP2A; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/158.0.0.0 Mobile Safari/537.36',
      'können keine Apps installieren und keine Benachrichtigungen zeigen',
    ],
  ] as const) {
    test(`Anleitung in ${name}: Hinweis mit Grund und Weg zu Chrome`, async ({ browser }) => {
      const context = await browser.newContext({ ...pixel, userAgent: ua, locale: 'de-DE' });
      const page = await context.newPage();
      await page.goto('/app/#/installieren');
      await expect(page.locator('.install-warn')).toContainText(expected);
      if (name === 'Firefox') {
        await expect(page.locator('.install-warn')).toContainText('Automatisch hinzufügen');
        await expect(page.locator('.install-warn').getByRole('link', { name: 'In Chrome öffnen' })).toHaveAttribute(
          'href',
          /^intent:\/\/.+package=com\.android\.chrome;S\.browser_fallback_url=https%3A%2F%2Fplay\.google\.com%2F.+;end$/,
        );
        await expect(page.locator('.install-warn').getByRole('link', { name: 'Chrome herunterladen' })).toHaveAttribute(
          'href',
          'https://play.google.com/store/apps/details?id=com.android.chrome',
        );
      }
      await expect(page.locator('.install-trouble')).toContainText('Xiaomi');
      await context.close();
    });
  }
});

test('Angemeldet bleiben ist vorausgewählt und hält rund 400 Tage', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.locator('.topbar').getByRole('button', { name: 'Login' }).click();
  await expect(STANDALONE ? page.getByLabel('Angemeldet bleiben') : page.locator('#rememberme')).toBeChecked();
  await fillLogin(page, 'mitglied1', PASSWORD);
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  const cookie = (await page.context().cookies()).find((c) =>
    STANDALONE ? c.name === 'kompanie_session' : c.name.startsWith('wordpress_logged_in_'),
  );
  expect(cookie).toBeDefined();
  const days = (cookie!.expires - Date.now() / 1000) / 86400;
  expect(days).toBeGreaterThan(390);
});

test('Admin wird durch die Einrichtung geführt', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const hint = page.locator('.setup-hint');
  await expect(hint).toBeVisible();
  // Die Karte hat Innenabstand und hält Abstand zu dem, was darunter folgt.
  const style = await hint.evaluate((el) => {
    const s = getComputedStyle(el);
    return { padding: parseFloat(s.paddingLeft), margin: parseFloat(s.marginBottom) };
  });
  expect(style.padding).toBeGreaterThan(0);
  expect(style.margin).toBeGreaterThan(0);
  await hint.getByRole('button', { name: 'Einrichtung starten' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Einrichtung');
  // Erster Schritt: Bereiche wählen. Ohne Galerie entfällt deren Schritt.
  await expect(page.getByRole('heading', { name: 'Willkommen!' })).toBeVisible();
  await page.getByRole('checkbox', { name: /^Galerie/ }).uncheck();
  await page.getByRole('button', { name: 'Weiter', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Kalender für Mitglieder' })).toBeVisible();
  // Kalender (und bei der eigenständigen Version Neuigkeiten) lassen sich überspringen.
  let importStep = false;
  while ((await page.getByRole('heading', { name: 'Fast fertig' }).count()) === 0) {
    importStep ||= (await page.getByRole('heading', { name: 'Mitglieder übernehmen' }).count()) > 0;
    await expect(page.getByRole('heading', { name: 'Galerie', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Weiter', exact: true }).click();
  }
  expect(importStep).toBe(true);
  await page.getByRole('button', { name: 'Einrichtung abschließen' }).click();
  await expect(page).toHaveURL(/#\/verwaltung$/);
  await expect(hint).toHaveCount(0);
  const nav = page.getByRole('navigation', { name: 'Hauptnavigation' });
  await expect(nav.getByRole('button', { name: 'Galerie' })).toHaveCount(0);
  await page.reload();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(hint).toHaveCount(0);
  await expect(nav.getByRole('button', { name: 'Galerie' })).toHaveCount(0);
  // Ausgeschaltet heißt auch auf dem Server gesperrt.
  await page.context().clearCookies();
  const blocked = await page.request.get(STANDALONE ? '/app/api/v1/gallery' : '/?rest_route=/kompanie-app/v1/gallery');
  expect(blocked.status()).toBe(403);
  expect((await blocked.json()).code).toBe('feature_disabled');

  // Einstellungen → Bereiche: Galerie wieder einschalten, die Alben sind unverändert da.
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/bereiche');
  const bereiche = page.locator('.settings-section', { hasText: 'Bereiche' }).first();
  // Der Schalter speichert sofort und zeigt den neuen Stand erst nach der Antwort des Servers.
  await bereiche.getByRole('checkbox', { name: /^Galerie/ }).click();
  await expect(page.locator('.toast')).toHaveText('Galerie eingeschaltet');
  await expect(bereiche.getByRole('checkbox', { name: /^Galerie/ })).toBeChecked();
  await nav.getByRole('button', { name: 'Galerie' }).click();
  await expect(page.locator('.album-card', { hasText: 'Sommerfest' })).toBeVisible();

  // Ausschalten nur nach Rückfrage; Abbrechen lässt den Bereich an.
  await page.goto('/app/#/einstellungen/bereiche');
  await bereiche.getByRole('checkbox', { name: /^Galerie/ }).click();
  await expect(page.locator('.ask-message')).toContainText('Die Daten bleiben erhalten');
  await askCancel(page);
  await expect(bereiche.getByRole('checkbox', { name: /^Galerie/ })).toBeChecked();

  // Wer kein Admin ist, kommt nicht an die Bereiche.
  await login(page, 'verwalter');
  await page.goto('/app/#/einstellungen/bereiche');
  await expect(page.getByRole('heading', { name: 'Bereiche' })).toHaveCount(0);
});

test('Admin sieht Zustand, Updates und lädt eine Sicherung herunter', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await expect(page.locator('.topbar-title')).toHaveText('Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Zustand und Updates', { exact: true }) })
    .click();
  const status = page.locator('.settings-section', { hasText: 'Zustand der App' });
  await expect(status.locator('.status-item').first()).toBeVisible();
  // Die Test-Instanz ist kein Paket aus einem Release: keine Updates über die App.
  await expect(page.getByText(/bekommt keine Updates über die App/)).toBeVisible();
  // Fehlerprotokoll mit den Fehlertexten bleibt auf dem Server (ohne Statusmeldungen sichtbar).
  await expect(page.getByRole('heading', { name: 'Fehlerprotokoll' })).toBeVisible();

  await expect(status.locator('.status-item.status-warn', { hasText: 'Datensicherung' })).toBeVisible();
  await page.getByRole('button', { name: '‹ Einstellungen' }).click();
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Datensicherung', { exact: true }) })
    .click();
  const backup = page.locator('.settings-section', { hasText: 'Datensicherung' });
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    backup.getByRole('button', { name: 'Sicherung herunterladen' }).click(),
  ]);
  expect(download.suggestedFilename()).toMatch(/^sicherung-\d{4}-\d{2}-\d{2}\.json$/);
  // Der Server schreibt die Datei Stück für Stück direkt in den Download (eigene Route statt API-Antwort).
  expect(decodeURIComponent(download.url())).toMatch(/sicherung\/?$/);
  const data = JSON.parse(await (await import('node:fs/promises')).readFile((await download.path())!, 'utf8'));
  expect(data.format).toBe('kompanie-app-backup');
  expect(data.variant).toBe(STANDALONE ? 'standalone' : 'wordpress');
  expect(Object.keys(data.tables)).toContain('events');
  // Die Sicherung (und alles unter /admin/) landet nie im Speicher des Service Workers. Gegenprobe: Der
  // Service Worker steuert die Seite und hat andere API-Antworten gespeichert (sonst wäre die Prüfung leer).
  const cachedUrls = () =>
    page.evaluate(async () => {
      const urls: string[] = [];
      for (const name of await caches.keys()) {
        for (const req of await (await caches.open(name)).keys()) urls.push(decodeURIComponent(req.url));
      }
      return urls;
    });
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  const apiBase = await page.evaluate(() => new URL(window.KOMPANIE_CONFIG!.apiBase, location.href).href);
  await expect.poll(async () => (await cachedUrls()).some((u) => u.startsWith(decodeURIComponent(apiBase)))).toBe(true);
  expect((await cachedUrls()).filter((u) => u.includes('/admin/') || /[/=]sicherung\/?$/.test(u))).toEqual([]);
  // Vorher gelb (noch nie gesichert), nach dem Herunterladen grün.
  // Neu geladen: Die Seite fragt den Server (Verwaltung kommt nie aus dem Speicher des Service Workers), nicht den
  // Stand im Speicher der App von vor dem Herunterladen.
  await page.goto('/app/#/einstellungen/zustand');
  await page.reload();
  await expect(status.locator('.status-item.status-ok', { hasText: 'Datensicherung' })).toBeVisible();
  await shot(page, '19-wartung');
});

test('Impressum und Datenschutz: Admin trägt die Links ein, alle sehen sie (Anmeldung, Hilfe, Konto), Ampel wird grün', async ({
  page,
  browser,
}) => {
  const imprint = 'https://www.beispiel.de/impressum';
  const privacy = 'https://www.beispiel.de/datenschutz';
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/zustand');
  const status = page.locator('.settings-section', { hasText: 'Zustand der App' });
  await expect(status.locator('.status-item.status-warn', { hasText: 'Impressum und Datenschutz' })).toBeVisible();

  await page.goto('/app/#/einstellungen/rechtliches');
  const form = page.locator('.settings-section', { hasText: 'Impressum und Datenschutz' });
  // Ungültige Adresse: Der Server lehnt sie ab, nichts wird gespeichert.
  await form.getByLabel('Impressum').fill('javascript:alert(1)');
  await form.getByLabel('Impressum').evaluate((el) => el.setAttribute('type', 'text'));
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(form.locator('.form-error')).toContainText('Adresse des Impressums');
  await form.getByLabel('Impressum').fill(imprint);
  await form.getByLabel('Datenschutzerklärung').fill(privacy);
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  // Gleich im Konto sichtbar, ohne neu zu laden.
  await openKonto(page);
  const konto = page.locator('.account-legal');
  await expect(konto.getByRole('link', { name: 'Impressum' })).toHaveAttribute('href', imprint);
  await expect(konto.getByRole('link', { name: 'Datenschutz' })).toHaveAttribute('href', privacy);
  await page.goto('/app/#/einstellungen/zustand');
  await page.reload();
  await expect(status.locator('.status-item.status-ok', { hasText: 'Impressum und Datenschutz' })).toBeVisible();

  // Ohne Anmeldung: in der Hilfe und (eigenständig) auf der Anmeldeseite, in einem neuen Fenster.
  const guest = await quietPage(browser);
  await guest.goto('/app/#/hilfe');
  const hilfe = guest.locator('.legal-links');
  await expect(hilfe.getByRole('link', { name: 'Impressum' })).toHaveAttribute('href', imprint);
  await expect(hilfe.getByRole('link', { name: 'Datenschutz' })).toHaveAttribute('target', '_blank');
  if (STANDALONE) {
    await guest.goto('/app/#/anmelden');
    await expect(guest.locator('form.login').getByRole('link', { name: 'Datenschutz' })).toHaveAttribute('href', privacy);
  }
  await guest.close();

  // Aufräumen: Links entfernen, die Ampel ist wieder gelb.
  await page.goto('/app/#/einstellungen/rechtliches');
  await form.getByLabel('Impressum').fill('');
  await form.getByLabel('Datenschutzerklärung').fill('');
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await openKonto(page);
  await expect(page.locator('.account-legal')).toHaveCount(0);
});

test('Sprachen: Admin schaltet Englisch ein, Flagge oben, Wahl gilt am Konto, zurück auf Deutsch', async ({ page, browser }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  // Nur Deutsch: keine Flagge
  await expect(page.locator('.settings-link', { hasText: 'Sprachen' })).toBeVisible();
  await expect(page.locator('.topbar-lang')).toHaveCount(0);
  await page.goto('/app/#/einstellungen/sprachen');
  const form = page.locator('.settings-section', { hasText: 'Sprachen' });
  await expect(form.getByLabel('Deutsch')).toBeDisabled();
  await form.getByLabel('English').check();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  // Flagge in der Kopfzeile, Auswahl mit den Namen der Sprachen
  const flag = page.getByRole('button', { name: 'Sprache: Deutsch' });
  await expect(flag).toHaveAttribute('aria-haspopup', 'menu');
  await flag.click();
  await expect(flag).toHaveAttribute('aria-expanded', 'true');
  await expect(page.getByRole('menuitemradio', { name: 'Deutsch' })).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByRole('menuitemradio', { name: 'English' })).toHaveAttribute('lang', 'en');
  // Escape schließt
  await page.keyboard.press('Escape');
  await expect(page.getByRole('menu')).toHaveCount(0);
  await flag.click();
  await page.getByRole('menuitemradio', { name: 'English' }).click();

  // Nach dem Neuladen auf Englisch, auch Meldungen des Servers
  await expect(page.getByRole('button', { name: 'Language: English' })).toBeVisible();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  await expect(page.locator('.topbar-title')).toHaveText('Settings');
  await page.goto('/app/#/einstellungen/rechtliches');
  const legal = page.locator('.settings-section', { hasText: 'Legal notice and privacy' });
  await legal.getByLabel('Legal notice').fill('javascript:alert(1)');
  await legal.getByLabel('Legal notice').evaluate((el) => el.setAttribute('type', 'text'));
  await legal.getByRole('button', { name: 'Save' }).click();
  await expect(legal.locator('.form-error')).toContainText('address of the legal notice');

  // Am Konto gespeichert: gilt auch ohne die Wahl am Gerät
  await page.evaluate(() => localStorage.removeItem('kompanie-locale'));
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');

  // Gäste wählen am Gerät; ohne Wahl gilt Deutsch (Browser auf Deutsch)
  const guest = await quietPage(browser);
  await guest.goto('/app/#/hilfe');
  await expect(guest.getByRole('button', { name: 'Sprache: Deutsch' })).toBeVisible();
  await guest.close();

  // Zurück unter Meins → Konto
  await page.goto('/app/#/meins');
  const menu = page.locator('.meins-menu');
  if (await menu.count()) await menu.getByRole('button', { name: 'Account', exact: true }).click();
  await kontoBereich(page, 'Language');
  const card = page.locator('.account-card', { hasText: 'Language' });
  await expect(card.getByRole('button', { name: 'English' })).toHaveAttribute('aria-pressed', 'true');
  await card.getByRole('button', { name: 'Deutsch' }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'de');
  await expect(page.getByRole('button', { name: 'Sprache: Deutsch' })).toBeVisible();

  // Übersetzungen: eigener englischer Name für die Galerie, der deutsche bleibt; ohne Eintrag grau die Vorgabe
  await page.goto('/app/#/einstellungen/sprachen');
  const translations = page.locator('#einstellungen-uebersetzungen');
  await openTranslationGroup(translations, 'Bereiche der Navigation');
  await expect(translations.getByLabel('Galerie auf English', { exact: true })).toHaveAttribute('placeholder', 'Gallery');
  await translateName(page, 'Bereiche der Navigation', 'Galerie', 'Photos');
  // Gäste mit Englisch am Gerät sehen den englischen Namen, auf Deutsch bleibt „Galerie“
  const visitor = await quietPage(browser);
  await visitor.goto('/app/#/galerie');
  await expect(visitor.locator('.tabbar')).toContainText('Galerie');
  await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
  await visitor.reload();
  await expect(visitor.locator('.tabbar')).toContainText('Photos');
  await visitor.close();
  // Den englischen Namen wieder löschen; danach fehlt nichts mehr, was nicht schon die Vorgabe hätte
  await page.reload();
  await expect(await translateName(page, 'Bereiche der Navigation', 'Galerie', '')).toHaveValue('');

  // Aufräumen: nur Deutsch, die Flagge verschwindet (erst die Meldung vom Speichern oben abwarten)
  await page.goto('/app/#/einstellungen/sprachen');
  await expect(page.locator('.toast')).toHaveCount(0);
  await form.getByLabel('English').uncheck();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.reload();
  await expect(page.locator('.topbar-lang')).toHaveCount(0);
});

test('Sprachen: englischer Name eines Dienstgrads unter Übersetzungen, Ansicht auf Englisch zeigt ihn', async ({ page }) => {
  const stamp = String(Date.now()).slice(-6);
  const german = `Feldwebel ${stamp}`;
  const english = `Sergeant ${stamp}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/sprachen');
  const form = page.locator('.settings-section', { hasText: 'Sprachen' });
  await form.getByLabel('English').check();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  // Neu angelegt wird immer mit dem deutschen Namen
  await adminMenu(page, 'Dienstgrade');
  await page.getByLabel('Bezeichnung').fill(german);
  await page.getByRole('button', { name: 'Anlegen' }).click();
  const row = page.locator('.card-list > li', { hasText: german });
  await expect(row).toBeVisible();

  // Übersetzungen: englischer Name, die Verwaltung zeigt weiter den deutschen
  const field = await translateName(page, 'Dienstgrade', german, english);
  await expect(field).toHaveValue(english);
  await expect(field).toHaveAttribute('placeholder', german);
  await adminMenu(page, 'Dienstgrade');
  await expect(page.locator('.card-list .row-title', { hasText: german })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Einstellungen → Sprachen' })).toBeVisible();

  // Mitglied1 bekommt den Dienstgrad
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  const id = Number(page.url().split('/').pop());
  await page.goto(`/app/#/verwaltung/mitglied/${id}/dienstgrad`);
  await page.getByLabel('Neuer Dienstgrad').selectOption({ label: german });
  await page.getByRole('button', { name: 'Dienstgrad ändern' }).click();
  await expect(page.locator('.toast')).toHaveText('Dienstgrad geändert');

  // Auf Englisch: der englische Name an der Seite des Mitglieds, im Verlauf und in der Liste der Dienstgrade
  await page.goto(`/app/#/verwaltung/mitglied/${id}`);
  await page.getByRole('button', { name: 'Sprache: Deutsch' }).click();
  await page.getByRole('menuitemradio', { name: 'English' }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  await expect(page.locator('.member-rank-badge')).toContainText(english);
  await page.goto(`/app/#/verwaltung/mitglied/${id}/dienstgrad`);
  await expect(page.locator('.member-rank strong')).toHaveText(english);
  await expect(page.locator('.member-rank .card-list')).toContainText(english);
  await page.goto('/app/#/dienstgrade');
  await expect(page.locator('.rank-list')).toContainText(english);

  // Aufräumen: zurück auf Deutsch, Dienstgrad abnehmen und löschen, nur Deutsch
  await page.goto(`/app/#/verwaltung/mitglied/${id}`);
  await page.getByRole('button', { name: 'Language: English' }).click();
  await page.getByRole('menuitemradio', { name: 'Deutsch' }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'de');
  await page.goto(`/app/#/verwaltung/mitglied/${id}/dienstgrad`);
  await expect(page.locator('.member-rank strong')).toHaveText(german);
  await page.getByLabel('Neuer Dienstgrad').selectOption({ label: 'Kein Dienstgrad' });
  await page.getByRole('button', { name: 'Dienstgrad ändern' }).click();
  await expect(page.locator('.toast')).toHaveText('Dienstgrad geändert');
  await page.goto('/app/#/verwaltung/dienstgrade');
  await page.locator('.card-list > li', { hasText: german }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Gelöscht');
  await page.goto('/app/#/einstellungen/sprachen');
  await form.getByLabel('English').uncheck();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
});

test('Sprachen: englischer Name eines Amts unter Übersetzungen, Gäste auf Englisch sehen ihn', async ({ page, browser }) => {
  const id = Date.now() % 1000000;
  const office = `Schriftführer ${id}`;
  const english = `Secretary ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: number } };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  const created = await api('offices', 'POST', { title: office, group_id: null });
  expect(created.status).toBe(201);
  const officeId = created.data.id!;
  try {
    expect(
      (await api(`offices/${officeId}/terms`, 'POST', { kind: 'period', start_year: 2020, holders: [{ name: `Sabine Schreiber ${id}` }] }))
        .status,
    ).toBe(201);
    await page.goto('/app/#/einstellungen/sprachen');
    await page.reload();
    await translateName(page, 'Ämter', office, english);
    // In der Verwaltung bleibt der deutsche Name
    await page.goto(`/app/#/verwaltung/aemter/${officeId}`);
    await expect(page.locator('form', { hasText: 'Amt bearbeiten' }).getByLabel('Bezeichnung')).toHaveValue(office);

    // Gäste auf Englisch sehen den englischen Namen im Zeitstrahl, auf Deutsch den deutschen
    const visitor = await quietPage(browser);
    await visitor.goto('/app/#/mitglieder/aemter');
    await expect(visitor.locator('.office-title', { hasText: office })).toBeVisible();
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.reload();
    await expect(visitor.locator('.office-title', { hasText: english })).toBeVisible();
    await expect(visitor.locator('.office-title', { hasText: office })).toHaveCount(0);
    await visitor.close();
  } finally {
    expect((await api(`offices/${officeId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: englische Namen für eine Terminart und ein Untermenü, Mitglied mit Englisch am Gerät sieht sie', async ({
  page,
  browser,
}) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: string; title?: string; kinds?: string[] }[] };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  expect((await api('admin/event-kinds', 'PUT', { kinds: ['Versammlung'], hidden: [] })).status).toBe(200);
  const evening = (await api('calendar', 'GET')).data.find((e) => e.title === 'Vereinsabend');
  expect((await api(`calendar/${encodeURIComponent(evening!.id!)}/kind`, 'PUT', { kinds: ['Versammlung'] })).status).toBe(200);
  try {
    // Terminart unter Übersetzungen (neu laden: die eingeschaltete Sprache kommt mit der Konfiguration)
    await page.goto('/app/#/einstellungen/sprachen');
    await page.reload();
    await translateName(page, 'Terminarten', 'Versammlung', 'Meeting');

    // Untermenü: „Intern“ in „Verein“ umbenennen (eigene Navigation), dann unter Übersetzungen „Club“
    await page.goto('/app/#/einstellungen/navigation');
    const navCard = page.locator('#einstellungen-navigation');
    await navCard.getByLabel('Name des Untermenüs').fill('Verein');
    await navCard.getByLabel('Platz von Termine').selectOption({ label: 'Im Untermenü „Verein“' });
    await navCard.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();
    await expect(navCard.getByText('Zurzeit gilt eure eigene Navigation.')).toBeVisible();
    await translateName(page, 'Untermenüs', 'Verein', 'Club');
    // Auf Deutsch bleibt alles beim deutschen Namen
    await page.reload();
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Verein' })).toBeVisible();

    // Mitglied ohne Sprache am Konto, Englisch am Gerät
    const member = await quietPage(browser);
    await login(member, 'mitglied1');
    await member.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await member.reload();
    await expect(member.locator('html')).toHaveAttribute('lang', 'en');
    const tabbar = member.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Verein' })).toHaveCount(0);
    await tabbar.getByRole('button', { name: 'Club' }).click();
    await expect(member.locator('.topbar-title')).toHaveText('Club');
    await member.getByRole('navigation', { name: 'Club' }).getByRole('button', { name: 'Events', exact: true }).click();
    await expect(member.locator('.card.event', { hasText: 'Vereinsabend' }).locator('.badge.event-kind')).toHaveText(['Meeting']);
    await member.close();
  } finally {
    await page.goto('/app/');
    for (const e of (await api('calendar', 'GET')).data) {
      if (e.kinds && e.kinds.length > 0) await api(`calendar/${encodeURIComponent(e.id!)}/kind`, 'PUT', { kinds: [] });
    }
    await api('admin/event-kinds', 'PUT', { kinds: [], hidden: [] });
    await api('admin/translations', 'PUT', {
      locale: 'en',
      items: [
        { kind: 'event_kind', ref: 'Versammlung', text: '' },
        { kind: 'menu', ref: 'Verein', text: '' },
      ],
    });
    await resetNavigation(page).catch(() => undefined);
    await page.evaluate(() => localStorage.removeItem('kompanie-edit-locale'));
    await api('admin/settings', 'PATCH', { languages: 'de' });
  }
});

test('Sprachen: eigene Seite zentral auf Englisch übersetzen, Gäste auf Englisch lesen sie, sonst Hinweis „Nur auf Deutsch“', async ({
  page,
  browser,
}) => {
  const id = Date.now() % 1000000;
  const german = `Anfahrt ${id}`;
  const english = `Directions ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: number } };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  const created = await api('pages', 'POST', {
    title: german,
    audience: 'public',
    blocks: [
      { id: 't1', type: 'text', html: '<p>Über die Brücke und dann links.</p>' },
      { id: 'n1', type: 'notice', title: 'Parken', text: 'Am Markt ist Platz.', tone: 'info' },
    ],
  });
  expect(created.status).toBe(201);
  const pageId = created.data.id!;
  try {
    // Gäste auf Englisch sehen vorerst die deutsche Seite mit Hinweis
    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto(`/app/#/seiten/${pageId}`);
    await visitor.reload();
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'en');
    await expect(visitor.locator('.page-article')).toContainText('Über die Brücke');
    await expect(visitor.locator('.untranslated-note')).toHaveText('Only available in German');

    // Unter Seiten nur noch der Hinweis auf die zentrale Stelle
    await page.goto('/app/#/verwaltung/seiten');
    await page.reload();
    await expect(page.getByRole('link', { name: 'Einstellungen → Sprachen' })).toBeVisible();
    await expect(page.locator('.edit-lang')).toHaveCount(0);

    // Zentral unter Übersetzungen: Titel und Texte, Aufbau bleibt
    await openLanguages(page);
    const card = page.locator('#einstellungen-uebersetzungen');
    await openTranslationGroup(card, 'Seiten');
    const row = card.locator('.translation-blocks', { hasText: german });
    await expect(row).toContainText('0 von 4 übersetzt');
    await row.getByRole('button', { name: `„${german}“ übersetzen` }).click();
    const edit = row.locator('form.blocks-translation');
    await expect(edit.getByLabel('Titel auf English')).toHaveAttribute('placeholder', german);
    await edit.getByLabel('Titel auf English').fill(english);
    await edit.getByRole('textbox', { name: 'Text', exact: true }).first().fill('Over the bridge, then left.');
    await expect(edit.locator('textarea')).toHaveAttribute('placeholder', 'Am Markt ist Platz.');
    await edit.locator('textarea').fill('There is room at the market.');
    await edit.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await expect(row).toContainText('3 von 4 übersetzt');

    // Rest übersetzen: die Überschrift des Hinweises
    await row.getByRole('button', { name: `„${german}“ übersetzen` }).click();
    await expect(edit.getByLabel('Titel auf English')).toHaveValue(english);
    await edit.getByLabel('Überschrift').fill('Parking');
    await edit.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await expect(row).toContainText('4 von 4 übersetzt');

    await visitor.goto(`/app/#/seiten/${pageId}`);
    await visitor.reload();
    await expect(visitor.locator('.page-article')).toContainText('Over the bridge, then left.');
    await expect(visitor.locator('.page-article')).toContainText('There is room at the market.');
    await expect(visitor.locator('.page-article')).toContainText('Parking');
    await expect(visitor.locator('.untranslated-note')).toHaveCount(0);
    await expect(visitor.locator('.tabbar').getByRole('button', { name: english })).toBeVisible();
    // Auf Deutsch bleibt alles deutsch
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'de'));
    await visitor.reload();
    await expect(visitor.locator('.page-article')).toContainText('Über die Brücke');
    await visitor.close();
  } finally {
    expect((await api(`pages/${pageId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: News aus der App auf Englisch schreiben, Gäste auf Englisch lesen sie', async ({ page, browser }) => {
  const id = Date.now() % 1000000;
  const german = `Schützenfest ${id}`;
  const english = `Shooting festival ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: string; news?: { source: string } } };
      },
      [path, method, body] as const,
    );
  const before = (await api('admin/settings', 'GET')).data.news!.source;
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en', news_source: 'app' })).status).toBe(200);
  const created = await api('news', 'POST', { title: german, blocks: [{ id: 't1', type: 'text', html: '<p>Am Samstag feiern wir.</p>' }] });
  expect(created.status).toBe(201);
  const newsId = created.data.id!;
  try {
    await page.goto(`/app/#/news/${newsId}`);
    await page.reload();
    await page.getByRole('button', { name: 'Bearbeiten' }).click();
    await page.locator('.edit-lang').getByRole('button', { name: 'English' }).click();
    const form = page.locator('form.news-editor');
    await expect(form.getByLabel('Titel', { exact: true })).toHaveAttribute('placeholder', german);
    await form.getByLabel('Titel', { exact: true }).fill(english);
    await form.getByRole('textbox', { name: 'Text', exact: true }).fill('We celebrate on Saturday.');
    await form.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    // Auf Deutsch bleibt der deutsche Beitrag, auch beim Bearbeiten
    await expect(page.locator('.news-headline')).toHaveText(german);
    await page.getByRole('button', { name: 'Bearbeiten' }).click();
    await page.locator('.edit-lang').getByRole('button', { name: 'Deutsch' }).click();
    await expect(page.locator('form.news-editor').getByLabel('Titel', { exact: true })).toHaveValue(german);
    await page.locator('form.news-editor').getByRole('button', { name: 'Abbrechen' }).click();

    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto('/app/#/news');
    await visitor.reload();
    await expect(visitor.locator('.news-card', { hasText: english })).toBeVisible();
    await visitor.locator('.news-card', { hasText: english }).click();
    await expect(visitor.locator('.news-headline')).toHaveText(english);
    await expect(visitor.locator('.news-content')).toContainText('We celebrate on Saturday.');
    await expect(visitor.locator('.untranslated-note')).toHaveCount(0);
    await visitor.close();
  } finally {
    expect((await api(`news/${newsId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de', news_source: before })).status).toBe(200);
  }
});

test('Sprachen: Nachricht am Brett auch auf Englisch schreiben, Gäste auf Englisch sehen sie', async ({ page, browser }) => {
  const id = Date.now().toString(36);
  const german = `Training fällt aus ${id}`;
  const english = `No practice ${id}`;
  const dialogs: string[] = [];
  autoAsk(page, dialogs);
  await login(page, 'admin', ADMIN_PASSWORD);
  const settings = (body: unknown) =>
    page.evaluate(async (body) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + 'admin/settings', {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
        body: JSON.stringify(body),
      });
      return res.status;
    }, body);
  expect(await settings({ languages: 'de,en' })).toBe(200);
  try {
    await page.goto('/app/#/brett');
    await page.reload();
    const form = page.locator('.board-form');
    await form.getByLabel('Titel', { exact: true }).fill(german);
    await form.getByLabel('Text der Nachricht').fill('Die Halle ist gesperrt.');
    await form.getByLabel('Sichtbar für').selectOption('public');
    const tr = form.locator('.board-translation');
    await tr.getByText('Auf English schreiben (freiwillig)').click();
    await expect(tr.getByLabel('Titel auf English')).toHaveAttribute('placeholder', german);
    await tr.getByLabel('Titel auf English').fill(english);
    await tr.getByRole('textbox', { name: 'Text', exact: true }).fill('The hall is closed.');
    await form.getByRole('button', { name: 'Veröffentlichen' }).click();
    const card = page.locator('.board-card', { hasText: german });
    await expect(card).toBeVisible();
    await expect(card).toContainText('Die Halle ist gesperrt.');

    // Beim Bearbeiten: deutsche Fassung oben, englische im Abschnitt darunter
    const editing = page.locator(`.board-card[data-focus-id="${await card.getAttribute('data-focus-id')}"]`);
    await editing.getByRole('button', { name: 'Bearbeiten' }).click();
    await expect(editing.getByLabel('Titel', { exact: true })).toHaveValue(german);
    await expect(editing.getByLabel('Titel auf English')).toHaveValue(english);
    await editing.getByRole('button', { name: 'Abbrechen' }).click();

    // Auch zentral unter Übersetzungen, mit Stand (Titel und Text übersetzt)
    await openLanguages(page);
    const translations = page.locator('#einstellungen-uebersetzungen');
    await openTranslationGroup(translations, 'Schwarzes Brett');
    const row = translations.locator('.translation-blocks', { hasText: german });
    await expect(row).toContainText('2 von 2 übersetzt');
    await row.getByRole('button', { name: `„${german}“ übersetzen` }).click();
    await expect(row.getByLabel('Titel auf English')).toHaveValue(english);
    await row.getByRole('button', { name: 'Abbrechen' }).click();
    await page.goto('/app/#/brett');

    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto('/app/#/brett');
    await visitor.reload();
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'en');
    const own = visitor.locator('.board-card', { hasText: english });
    await expect(own).toContainText('The hall is closed.');
    await expect(own.locator('.untranslated-note')).toHaveCount(0);
    await visitor.goto('/app/#/termine');
    await expect(visitor.locator('.board-banner')).toContainText(english);
    await visitor.close();
  } finally {
    const card = page.locator('.board-card', { hasText: german });
    if ((await card.count()) > 0) {
      await card.getByRole('button', { name: 'Löschen' }).click();
      await expect(card).toHaveCount(0);
    }
    expect(await settings({ languages: 'de' })).toBe(200);
  }
});

test('Sprachen: öffentlichen Termin und Umfrage zentral unter Übersetzungen auf Englisch eintragen', async ({ page, browser }) => {
  const id = Date.now().toString(36);
  const german = `Schützenfest ${id}`;
  const english = `Shooting fair ${id}`;
  const question = `Grillfest ${id}?`;
  const dialogs: string[] = [];
  autoAsk(page, dialogs);
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ({ path, method, body }) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json().catch(() => null)) as { id?: number }[] | null };
      },
      { path, method, body },
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  try {
    await page.goto('/app/#/termine/verwalten');
    await page.reload();
    await page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' }).click();
    const form = page.locator('.event-form');
    const d = new Date(Date.now() + 12 * 86400000);
    await form.getByLabel('Titel', { exact: true }).fill(german);
    await form
      .getByLabel('Datum', { exact: true })
      .fill(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`);
    await form.getByLabel('Ort', { exact: true }).fill('Festzelt');
    await form.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Termin angelegt');
    // Im Formular nur noch der Hinweis auf die zentrale Stelle
    await page.locator('.row', { hasText: german }).getByRole('button', { name: 'Bearbeiten' }).click();
    await expect(form.getByRole('link', { name: 'Einstellungen → Sprachen' })).toBeVisible();
    await expect(form.getByText('Auf English schreiben (freiwillig)')).toHaveCount(0);
    await form.getByRole('button', { name: 'Abbrechen' }).click();

    // Umfrage auf Deutsch anlegen
    await page.goto('/app/#/umfragen/verwalten');
    const poll = page.locator('.poll-form');
    await poll.getByLabel('Frage', { exact: true }).fill(question);
    await poll.getByLabel('Möglichkeit 1', { exact: true }).fill('Ja');
    await poll.getByLabel('Möglichkeit 2', { exact: true }).fill('Nein');
    await poll.getByRole('button', { name: 'Veröffentlichen' }).click();
    await expect(page.getByText(question).first()).toBeVisible();

    // Englisch zentral unter Übersetzungen: Termin (Titel) und Umfrage (Frage, eine Möglichkeit) mit einem Speichern
    await page.goto('/app/#/einstellungen/sprachen');
    const card = page.locator('#einstellungen-uebersetzungen');
    await openTranslationGroup(card, 'Kommende Termine');
    await expect(card.getByLabel(`Ort von „${german}`)).toHaveAttribute('placeholder', 'Festzelt');
    await card.getByLabel(`Titel von „${german}`).fill(english);
    await openTranslationGroup(card, 'Laufende Umfragen');
    await expect(card.getByLabel(`Antwort 2 von „${question}`)).toHaveAttribute('placeholder', 'Nein');
    await card.getByLabel(`Frage von „${question}`).fill('Barbecue?');
    await card.getByLabel(`Antwort 1 von „${question}`).fill('Yes');
    await card.getByRole('button', { name: 'Speichern (3)' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.reload();
    await openTranslationGroup(card, 'Kommende Termine');
    await expect(card.getByLabel(`Titel von „${german}`)).toHaveValue(english);

    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto('/app/#/termine');
    await visitor.reload();
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'en');
    const ev = visitor.locator('.event', { hasText: english });
    await expect(ev).toContainText('Festzelt');
    await ev.locator('button').first().click();
    await expect(ev.locator('.untranslated-note')).toContainText('Partly only available in German');
    await visitor.close();

    // Mitglied auf Englisch: Frage und Möglichkeiten der Fassung, fehlende deutsch
    const polls = (await api('polls', 'GET')).data ?? [];
    const pollId = (polls as { id: number; title: string }[]).find((p) => p.title === question)?.id;
    expect(pollId).toBeTruthy();
    const en = await page.evaluate(async (pollId) => {
      const cfg = window.KOMPANIE_CONFIG!;
      // Mit dem CSRF-Kopf: WordPress meldet die Sitzung sonst nicht an (REST-Nonce)
      const res = await fetch(cfg.apiBase + `polls/${pollId}`, {
        credentials: 'same-origin',
        headers: { 'X-Kompanie-Lang': 'en', [cfg.csrf.header]: cfg.csrf.token },
      });
      return (await res.json()) as { title: string; options: { title: string }[]; source?: { title: string } };
    }, pollId);
    expect([en.title, en.options.map((o) => o.title), en.source?.title]).toEqual(['Barbecue?', ['Yes', 'Nein'], question]);
  } finally {
    const events = ((await api('events?source=1', 'GET')).data ?? []) as { id: number; title: string }[];
    for (const e of events.filter((e) => e.title === german)) expect((await api(`events/${e.id}`, 'DELETE')).status).toBe(200);
    const polls = ((await api('polls', 'GET')).data ?? []) as { id: number; title: string }[];
    for (const p of polls.filter((p) => p.title === question)) expect((await api(`polls/${p.id}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: Dokument, Kategorie und Album zentral mit englischem Namen', async ({ page }) => {
  const id = Date.now().toString(36);
  const pdf = Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n');
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ({ path, method, body }) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json().catch(() => null)) as Record<string, unknown> | null };
      },
      { path, method, body },
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  let albumId = 0;
  try {
    await page.goto('/app/#/dokumente/verwalten');
    await page.reload();
    await page.getByLabel('Neue Kategorie').fill(`Satzungen ${id}`);
    await page.getByRole('button', { name: 'Kategorie hinzufügen' }).click();
    await expect(page.locator('.toast')).toHaveText('Kategorie angelegt');
    await expect(
      page.locator('.doc-categories li', { hasText: `Satzungen ${id}` }).getByRole('button', { name: 'Auf English' }),
    ).toHaveCount(0);

    await page.getByLabel('Datei').setInputFiles({ name: 'satzung.pdf', mimeType: 'application/pdf', buffer: pdf });
    const upload = page.locator('form', { has: page.getByRole('button', { name: 'Hochladen' }) });
    await upload.getByLabel('Titel', { exact: true }).fill(`Satzung ${id}`);
    await upload.getByLabel('Kategorie', { exact: true }).selectOption({ label: `Satzungen ${id}` });
    await upload.getByRole('button', { name: 'Hochladen' }).click();
    await expect(page.locator('.toast')).toHaveText(`„Satzung ${id}“ hochgeladen`);

    const album = await api('admin/gallery/albums', 'POST', { title: `Kirmes ${id}`, year: 2026 });
    albumId = Number(album.data?.id);
    expect(albumId).toBeGreaterThan(0);

    // Englische Namen zentral unter Übersetzungen
    await translateContent(page, 'Kategorien der Dokumente', { [`Bezeichnung von „Satzungen ${id}`]: `Statutes ${id}` });
    await translateContent(page, 'Dokumente', { [`Titel von „Satzung ${id}`]: `Constitution ${id}` });
    await translateContent(page, 'Alben der Galerie', { [`Titel von „Kirmes ${id}`]: `Fair ${id}` });
    const albumRes = await page.evaluate(async (albumId) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + `admin/gallery/albums/${albumId}`, {
        credentials: 'same-origin',
        headers: { [cfg.csrf.header]: cfg.csrf.token },
      });
      return (await res.json()) as { title: string; translations?: Record<string, { title: string }> };
    }, albumId);
    expect([albumRes.title, albumRes.translations?.en?.title]).toEqual([`Kirmes ${id}`, `Fair ${id}`]);

    // Auf Englisch (Sprache der Anfrage; das Konto des Admins kann auf Deutsch stehen): englische Namen
    const english = await page.evaluate(async () => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + 'documents', {
        credentials: 'same-origin',
        headers: { 'X-Kompanie-Lang': 'en', [cfg.csrf.header]: cfg.csrf.token },
      });
      return (await res.json()) as { documents: { title: string }[]; categories: { title: string }[] };
    });
    expect(english.documents.map((d) => d.title)).toContain(`Constitution ${id}`);
    expect(english.categories.map((c) => c.title)).toContain(`Statutes ${id}`);
  } finally {
    const docs = (await api('documents?source=1', 'GET')).data as {
      documents: { id: number; title: string }[];
      categories: { id: number; title: string }[];
    } | null;
    for (const d of docs?.documents.filter((d) => d.title === `Satzung ${id}`) ?? [])
      expect((await api(`documents/${d.id}`, 'DELETE')).status).toBe(200);
    for (const c of docs?.categories.filter((c) => c.title === `Satzungen ${id}`) ?? [])
      expect((await api(`document-categories/${c.id}`, 'DELETE')).status).toBe(200);
    if (albumId > 0) expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: Handbuch auf Englisch, auch die Seiten für Admins', async ({ page, browser }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return res.status;
      },
      [path, method, body] as const,
    );
  expect(await api('admin/settings', 'PATCH', { languages: 'de,en' })).toBe(200);
  try {
    // Gäste auf Englisch: übersetzte Seite und Verzeichnis auf Englisch
    const visitor = await quietPage(browser);
    await visitor.goto('/app/#/hilfe/anmelden');
    await expect(visitor.locator('.hilfe-seite h2.news-headline')).toHaveText('Anmelden');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.reload();
    await expect(visitor.locator('.hilfe-seite h2.news-headline')).toHaveText('Log in');
    await expect(visitor.locator('.hilfe-text')).toContainText('Stay logged in');
    await expect(visitor.locator('.untranslated-note')).toHaveCount(0);
    await visitor.goto('/app/#/hilfe');
    await expect(visitor.locator('.hilfe .row-title', { hasText: 'Get the app on your phone' })).toBeVisible();
    await visitor.close();

    // Seite für Admins (Admin mit Englisch am Konto): seit alle Seiten eine Fassung haben, ebenfalls englisch ohne Hinweis
    expect(await api('me/locale', 'PUT', { locale: 'en' })).toBe(200);
    await page.goto('/app/#/hilfe/admin-sprachen');
    await page.reload();
    await expect(page.locator('.hilfe-seite h2.news-headline')).toHaveText('Languages');
    await expect(page.locator('.hilfe-text')).toContainText('Switch on English');
    await expect(page.locator('.hilfe-seite .untranslated-note')).toHaveCount(0);
  } finally {
    expect(await api('me/locale', 'PUT', { locale: null })).toBe(200);
    expect(await api('admin/settings', 'PATCH', { languages: 'de' })).toBe(200);
  }
});

test('Was ist neu: Admin sieht das Changelog der gebauten Version, Mitglied nicht', async ({ page }) => {
  // So, wie scripts/changelog.php es beim Bauen in die App gelegt hat.
  const changelog = JSON.parse(readFileSync(new URL('../src/generated/changelog.json', import.meta.url), 'utf8')) as {
    versionen: { version: string; abschnitte: { eintraege: { id: string }[] }[] }[];
    unveroeffentlicht: unknown[] | null;
  };
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Was ist neu', { exact: true }) })
    .click();
  await expect(page).toHaveURL(/#\/einstellungen\/neuerungen$/);
  for (const v of changelog.versionen) {
    await expect(
      page.locator('.changelog-version > summary', { hasText: new RegExp(`Version ${v.version.replace(/\./g, '\\.')}(?![.\\d])`) }),
    ).toBeVisible();
  }
  await expect(page.getByRole('heading', { name: /^Vorabversion/ })).toHaveCount(changelog.unveroeffentlicht ? 1 : 0);
  // Text der aufgeklappten Fassung: Vorabversion oder die installierte bzw. neueste Version (bei WordPress im Test
  // meldet das Plugin 0.1.0, dann ist diese aufgeklappt und nicht die erste Version der Liste)
  await expect(
    page.locator('section.changelog-version .changelog-text h4, details.changelog-version[open] .changelog-text h4').first(),
  ).toBeVisible();
  // Aufgeklappt nur die Vorabversion bzw. eine Version, ältere eingeklappt (Issue #352)
  await expect(page.locator('details.changelog-version[open]')).toHaveCount(changelog.unveroeffentlicht ? 0 : 1);
  if (changelog.versionen.length > 1) {
    // Die letzte eingeklappte Version (bei WordPress im Test ist die letzte Version 0.1.0 die installierte, also offen)
    const versions = page.locator('details.changelog-version');
    const closed = await versions.evaluateAll((els) => els.map((el) => (el as HTMLDetailsElement).open).lastIndexOf(false));
    expect(closed).toBeGreaterThanOrEqual(0);
    const last = versions.nth(closed);
    await expect(last.locator('.changelog-text')).toBeHidden();
    await last.locator('summary').click();
    await expect(last.locator('.changelog-text')).toBeVisible();
  }
  // Einzelne Einträge sind eingeklappt und zeigen nur ihren Titel (ohne Beschreibung); der Pfeil zeigt alles und klappt wieder ein
  const foldEntry = page.locator('.changelog-entry:visible', { has: page.locator('.changelog-fold') }).first();
  if ((await foldEntry.count()) > 0) {
    const fold = foldEntry.locator('.changelog-fold');
    const text = foldEntry.locator('.changelog-entry-text');
    await expect(fold).toHaveAttribute('aria-expanded', 'false');
    await expect(text).toHaveClass(/collapsed/);
    const title = (await text.textContent()) ?? '';
    const closedHeight = (await text.boundingBox())?.height ?? 0;
    await fold.click();
    await expect(fold).toHaveAttribute('aria-expanded', 'true');
    await expect(text).not.toHaveClass(/collapsed/);
    await expect(text).toContainText(`${title}:`);
    expect((await text.boundingBox())?.height ?? 0).toBeGreaterThan(closedHeight);
    await shot(page, '19-was-ist-neu-eintrag-offen');
    await fold.click();
    await expect(text).toHaveClass(/collapsed/);
  }
  await shot(page, '19-was-ist-neu');

  // Link auf einen Eintrag der ältesten Version: Sie klappt auf, der Eintrag ist hervorgehoben und hat den Knopf zum Teilen
  const oldest = changelog.versionen.at(-1);
  const entry = oldest?.abschnitte[0]?.eintraege[0]?.id;
  if (oldest && entry) {
    await page.goto(`/app/#/einstellungen/neuerungen/${entry}`);
    const target = page.locator(`[data-focus-id="${entry}"]`);
    await expect(target).toBeVisible();
    await expect(target).toHaveClass(/focused/);
    await expect(target.getByRole('button', { name: 'Link zu diesem Eintrag teilen' })).toBeVisible();
    // Der verlinkte Eintrag steht ganz da
    await expect(target.locator('.changelog-entry-text')).not.toHaveClass(/collapsed/);
    await expect(page.locator('details.changelog-version', { has: target })).toHaveAttribute('open', '');
    // Einen Eintrag, den es nicht (mehr) gibt: Hinweis, die Seite bleibt benutzbar
    await page.goto('/app/#/einstellungen/neuerungen/e00000000');
    await expect(page.getByText('Den verlinkten Eintrag gibt es so nicht mehr.', { exact: false })).toBeVisible();
    await expect(page.locator('.changelog-version').first()).toBeVisible();
  }

  // Neuere Versionen vom Server stehen oben, eingeklappt und als noch nicht installiert gekennzeichnet
  await page.route('**/admin/update/changelog*', (route) =>
    route.fulfill({
      json: {
        versionen: [
          {
            version: '99.0.0',
            datum: '2026-12-22',
            abschnitte: [
              { art: 'Neu', eintraege: [{ id: 'eaaaaaaaa', titel: 'Künftiges', html: '<strong>Künftiges</strong>: Kommt noch.' }] },
            ],
          },
        ],
        vorab: null,
      },
    }),
  );
  await page.goto('/app/#/einstellungen/neuerungen');
  await page.reload();
  const pending = page.locator('details.changelog-version').first();
  await expect(pending.locator('summary')).toContainText('Version 99.0.0');
  await expect(pending.locator('summary')).toContainText('noch nicht installiert');
  await expect(pending.locator('.changelog-text')).toBeHidden();
  await expect(page.getByText('Es gibt neuere Versionen, die hier noch nicht installiert sind.')).toBeVisible();
  await shot(page, '19-was-ist-neu-neuere');
  await page.unroute('**/admin/update/changelog*');

  await login(page, 'mitglied1');
  await page.goto('/app/#/einstellungen/neuerungen');
  await expect(page.locator('.changelog-text')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: /^Version / })).toHaveCount(0);
});

test('Neue Version: Hinweis „Neu starten“, neu geladen erst auf Knopfdruck und mit Rückfrage bei offenen Eingaben', async ({ page }) => {
  // Neuer Build auf dem Server: Den Abruf von sw.js selbst kann Playwright nicht abfangen. Stattdessen hängt die Seite
  // eine Build-Nummer an die Adresse des Service Workers; eine neue Adresse installiert ihn neu wie ein neuer Build.
  await page.addInitScript(() => {
    // eslint-disable-next-line @typescript-eslint/unbound-method -- unten mit call() aufgerufen
    const register = ServiceWorkerContainer.prototype.register;
    ServiceWorkerContainer.prototype.register = function (url, options) {
      const u = new URL(String(url), location.href);
      u.searchParams.set('e2e-build', localStorage.getItem('e2e-build') ?? '0');
      return register.call(this, u.href, options);
    };
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  const hint = page.locator('.update-hint');
  // Der erste Service Worker ist keine neue Version.
  await expect(hint).toHaveCount(0);

  let build = 0;
  const newBuild = async () => {
    // Die neue Version übernimmt erst, wenn die alte nichts mehr zu tun hat (z. B. Daten im Hintergrund nachladen).
    await page.waitForLoadState('networkidle');
    build++;
    await page.evaluate(async (n) => {
      localStorage.setItem('e2e-build', String(n));
      const reg = await navigator.serviceWorker.getRegistration();
      await navigator.serviceWorker.register(reg!.active!.scriptURL, { scope: reg!.scope });
    }, build);
    await expect(hint).toContainText('Die App wurde aktualisiert', { timeout: 15_000 });
  };
  await newBuild();

  // Nichts lädt von selbst neu: Die Eingabe bleibt, „Neu starten“ fragt vorher.
  await adminMenu(page, 'Ämter');
  const field = page.locator('form', { hasText: 'Neues Amt' }).getByLabel('Bezeichnung');
  await field.fill('Nur getippt');
  await page.evaluate(() => ((window as unknown as { vorNeustart: boolean }).vorNeustart = true));
  await hint.getByRole('button', { name: 'Neu starten' }).click();
  await expect(page.locator('.ask-dialog')).toContainText('noch nicht gespeichert');
  await askCancel(page);
  await expect(field).toHaveValue('Nur getippt');
  await expect(hint).toBeVisible();
  await hint.getByRole('button', { name: 'Neu starten' }).click();
  await askOk(page);
  await expect.poll(() => page.evaluate(() => (window as unknown as { vorNeustart?: boolean }).vorNeustart ?? false)).toBe(false);
  await expect(page).toHaveURL(/#\/verwaltung\/aemter/);
  await expect(field).toHaveValue('');
  // Neu gestartet läuft die neue Version: kein Hinweis mehr.
  await expect.poll(() => page.evaluate(() => navigator.serviceWorker.controller?.scriptURL ?? '')).toContain('e2e-build=1');
  await expect(hint).toHaveCount(0);

  // „Später“ blendet den Hinweis aus; eine noch neuere Version zeigt ihn wieder.
  await newBuild();
  await hint.getByRole('button', { name: 'Später' }).click();
  await expect(hint).toHaveCount(0);
  await newBuild();
});

test('Offline: App und zuletzt geladene Termine kommen aus dem Speicher', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  // Erst ab dem nächsten Laden steuert der Service Worker die Seite und speichert Antworten.
  await page.reload();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  // Gegenprobe: Die Termine liegen wirklich im Speicher des Service Workers.
  await expect
    .poll(() =>
      page.evaluate(async () => {
        for (const name of await caches.keys()) {
          for (const req of await (await caches.open(name)).keys()) if (decodeURIComponent(req.url).includes('events')) return true;
        }
        return false;
      }),
    )
    .toBe(true);
  await page.context().setOffline(true);
  try {
    await page.reload();
    await expect(page.locator('.offline')).toBeVisible();
    await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }
});

test('Service Worker: nach einem Update alte Speicher gelöscht, alle Programmteile offline da, langsames Netz', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  const assets = await page.evaluate(() => {
    const src = document.querySelector<HTMLScriptElement>('script[type="module"][src]')!.src;
    return src.slice(0, src.lastIndexOf('/assets/') + 1);
  });
  await page.evaluate(async (assets) => {
    // Stand vor einem Update: Speicher früherer Versionen (alter Name und voriger Build), kein Service Worker,
    // keine gespeicherte App-Seite. Erst warten, bis die App ihren Service Worker angemeldet hat (nach dem Laden der
    // Seite): Sonst installiert er sich erst danach und speichert die App-Seite vor dem Neuladen.
    await navigator.serviceWorker.ready;
    for (const r of await navigator.serviceWorker.getRegistrations()) await r.unregister();
    await (await caches.open('kompanie-static-v2')).put('/alt.js', new Response('alt'));
    await (await caches.open('kompanie-static-000000000000')).put(assets + 'assets/Alt-0000.js', new Response('alt'));
    await caches.delete('kompanie-data-v2');
  }, assets);
  await page.reload();
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  const statics = () => page.evaluate(async () => (await caches.keys()).filter((k) => k.startsWith('kompanie-static-')));
  await expect.poll(statics).toHaveLength(1);
  expect(['kompanie-static-v2', 'kompanie-static-000000000000']).not.toContain((await statics())[0]);
  // Vorab gespeichert: auch die erst bei Bedarf geladenen Ansichten und die Icons.
  const cached = await page.evaluate(async () => {
    const name = (await caches.keys()).find((k) => k.startsWith('kompanie-static-'))!;
    return (await (await caches.open(name)).keys()).map((r) => new URL(r.url).pathname.split('/').slice(-2).join('/'));
  });
  for (const chunk of ['Verwaltung', 'Einstellungen', 'Installieren', 'Galerie', 'Meins', 'maintenance']) {
    expect(
      cached.some((f) => new RegExp(`^assets/${chunk}-.*\\.js$`).test(f)),
      chunk,
    ).toBe(true);
  }
  expect(cached).toContain('icons/icon-192.png');
  // Auch die App-Seite ist schon gespeichert (beim Installieren, ohne weiteres Laden).
  await expect
    .poll(() => page.evaluate(async () => !!(await (await caches.open('kompanie-data-v2')).match(new URL('./', location.href).href))))
    .toBe(true);

  // Offline: App-Seite und erst bei Bedarf geladene Ansichten kommen aus dem Speicher.
  await page.context().setOffline(true);
  try {
    await page.goto('/app/#/installieren');
    await expect(page.getByRole('heading', { name: 'Die App aufs Handy holen' })).toBeVisible();
    // „?“ öffnet die Hilfeseite zur aktuellen Seite.
    await page.getByRole('button', { name: 'Hilfe' }).click();
    await expect(page.locator('.hilfe-seite h2', { hasText: 'Die App aufs Handy holen' })).toBeVisible();
    await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
    await expect(page.locator('.row-title', { hasText: 'Die App aufs Handy holen' })).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }

  // Langsames Netz: Die gespeicherte App-Seite erscheint sofort (der Service Worker wartet nicht auf den Server).
  await page.goto('/app/');
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await page.context().route(/\/app\/?$/, async (route) => {
    await new Promise((r) => setTimeout(r, 10000));
    await route.continue().catch(() => undefined);
  });
  try {
    const start = Date.now();
    await page.goto('/app/', { waitUntil: 'commit', timeout: 9000 });
    await expect(page.locator('.topbar')).toBeVisible({ timeout: 9000 });
    expect(Date.now() - start).toBeLessThan(3500);
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test.describe('ohne Service Worker', () => {
  // Damit der Programmteil wirklich aus dem Netz kommt.
  test.use({ serviceWorkers: 'block' });

  test('Fehlt ein Programmteil (nach einem Update), lädt die App einmal neu, ohne Schleife', async ({ page, context }) => {
    let failures = 1;
    await context.route(/\/assets\/Hilfe-[^/]*\.js$/, async (route) => {
      if (failures-- > 0) await route.fulfill({ status: 404, body: '' });
      else await route.continue();
    });
    await context.clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar')).toBeVisible();
    let loads = 0;
    page.on('load', () => loads++);
    await page.getByRole('button', { name: 'Hilfe' }).click();
    // Erster Versuch scheitert → einmal neu laden → jetzt klappt es (Hilfe zur Startseite).
    await expect(page.locator('.hilfe-seite')).toBeVisible();
    expect(loads).toBe(1);

    // Fehlt der Teil dauerhaft und wurde eben erst neu geladen: keine Schleife, sondern eine Meldung.
    failures = 100;
    const page2 = await context.newPage();
    await page2.goto('/app/');
    await page2.evaluate(() => sessionStorage.setItem('kompanie-chunk-reload', String(Date.now())));
    let loads2 = 0;
    page2.on('load', () => loads2++);
    await page2.getByRole('button', { name: 'Hilfe' }).click();
    await expect(page2.getByText('Diese Ansicht konnte nicht angezeigt werden.')).toBeVisible();
    expect(loads2).toBe(0);
  });
});

test('Hilfe: Seiten passend zu Rechten, Bereichen und Variante, mit eigenen Bezeichnungen, auch offline', async ({ page }) => {
  // Einträge der Seitenliste (Titel stehen teils auch in Hinweisen der App)
  const item = (title: string) => page.locator('.row-title', { hasText: title });
  // Gast: nur Seiten für alle
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Hilfe');
  // „?“ öffnet die Hilfe zur aktuellen Seite (Termine), von dort geht es zum Verzeichnis.
  await expect(page.locator('.hilfe-seite')).toBeVisible();
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(item('Die App aufs Handy holen')).toBeVisible();
  // Titel des Browser-Tabs nennt die Ansicht; Zeilen öffnen sich auch mit der Tastatur
  await expect(page).toHaveTitle('Hilfe – Musterkompanie Beispielstadt');
  await item('Die App aufs Handy holen').getByRole('button').press('Enter');
  await expect(page).toHaveURL(/#\/hilfe\/.+/);
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(page.getByRole('heading', { name: 'Für Admins' })).toHaveCount(0);
  await expect(item('Meine Punkte')).toHaveCount(0);
  // Lizenzen (Issue #173): für alle, mit Lizenz der App, Quellcode und den Bausteinen aus dem Build samt Lizenztext
  await page.getByRole('link', { name: 'Lizenzen' }).click();
  await expect(page.locator('.news-headline')).toHaveText('Lizenzen');
  await expect(page.locator('.hilfe-text')).toContainText('GPL-2.0-or-later');
  await expect(page.locator('.hilfe-text a[href="https://github.com/Steuten-IT-Solutions/Kompanie-App-Template"]')).toBeVisible();
  await page.locator('.lizenz-liste summary', { hasText: 'react-dom' }).click();
  await expect(page.locator('.lizenz-liste details[open] .lizenz-text')).toContainText('Permission is hereby granted');
  await expect(page.locator('.lizenz-liste summary', { hasText: /^sharp / })).toHaveCount(0);
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();

  // Mitglied: dazu die Seiten für Mitglieder; Bezeichnung „Kasse“ statt „Strafen“
  await login(page, 'mitglied1');
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(item('Meine Punkte')).toBeVisible();
  await item('Meine Kasse').click();
  await expect(page.locator('.news-headline')).toHaveText('Meine Kasse');
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(page.getByRole('heading', { name: 'Für Admins' })).toHaveCount(0);
  await expect(item('Punkte vergeben')).toHaveCount(0);

  // Admin: Seiten für Admins, nur die Installation der eigenen Variante; Suche
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(page.getByRole('heading', { name: 'Für Admins' })).toBeVisible();
  await expect(item(STANDALONE ? 'Installation ohne WordPress' : 'Installation mit WordPress')).toBeVisible();
  await expect(item(STANDALONE ? 'Installation mit WordPress' : 'Installation ohne WordPress')).toHaveCount(0);
  await page.getByLabel('Hilfe durchsuchen').fill('Startpasswort');
  await expect(item('Mitglied anlegen')).toBeVisible();
  await expect(item('Wartungsmodus')).toHaveCount(0);
  await page.getByLabel('Hilfe durchsuchen').fill('');
  await page.locator('.row-title', { hasText: /^Rollen$/ }).click();
  await page.locator('.hilfe-text a', { hasText: 'Konto und Rolle' }).first().click(); // Verweis auf eine andere Seite
  await expect(page.locator('.news-headline')).toHaveText('Konto und Rolle');
  await shot(page, '21-hilfe');

  // Offline: Hilfe kommt aus dem Speicher des Service Workers
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  await page.context().setOffline(true);
  try {
    await page.goto('/app/#/hilfe/app-installieren');
    await expect(page.locator('.news-headline')).toHaveText('Die App aufs Handy holen');
    await page.goto('/app/#/hilfe/lizenzen');
    await expect(page.locator('.lizenz-liste summary', { hasText: 'react' }).first()).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }
});

test('Fehler melden: Gast und Mitglied, Eingang der Admins (schließen, weiterleiten)', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/#/termine');
  // Weiterleiten nur mit Empfänger (reportUrl); die eigenständige Testinstallation hat einen simulierten
  // (tests/standalone/MockHttp.php).
  const available = await page.evaluate(() => !!window.KOMPANIE_CONFIG?.reports);
  test.skip(!available, 'Fehlermeldungen in dieser Testinstallation nicht eingerichtet');
  test.setTimeout(180_000);
  const details = page.locator('.report-details');
  // 1x1-PNG
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

  // Gast: über „?“ zur Hilfe, dort der Knopf; die Seite, von der aus gemeldet wird, steht in den Angaben.
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: 'Fehler melden' }).click();
  await expect(page.locator('.report-form h2')).toHaveText('Fehler melden');
  await expect(details).toContainText('#/termine');
  await expect(details).toContainText('ohne Anmeldung');
  await expect(details.locator('dd').last()).toHaveText('keine');
  await expect(page.getByText(/Meinen Namen/)).toHaveCount(0);
  await expect(page.locator('input[name="website"]')).not.toBeInViewport();
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.locator('.form-error')).toHaveText('Bitte beschreibe kurz, was nicht klappt.');
  const guestText = `Gast-Test ${Date.now()}`;
  await page.getByLabel('Was klappt nicht? (Pflicht)').fill(guestText);
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.locator('.form-error')).toContainText('Bitte bestätige');
  await page.getByLabel('Bildschirmfoto').setInputFiles({ name: 'bild.png', mimeType: 'image/png', buffer: png });
  await expect(page.getByAltText('Gewähltes Bildschirmfoto')).toBeVisible();
  await page.getByLabel(/Ich bin einverstanden/).check();
  await expect(page.getByLabel(/Ich bin einverstanden/)).toBeChecked();
  await expect(page.locator('.report-consent')).toContainText('an die Admins');
  await expect(page.locator('.report-consent')).toContainText('dem Bildschirmfoto');
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.getByRole('heading', { name: 'Danke, deine Meldung ist angekommen' })).toBeVisible({ timeout: 15_000 });

  // Mitglied: letzte Fehlermeldung der App und auf Wunsch der Name
  await login(page, 'mitglied1');
  await page.goto('/app/#/news/gibt-es-nicht');
  await expect(page.locator('.error')).toBeVisible();
  // Zu Neuigkeiten gibt es keine eigene Hilfeseite: „?“ öffnet das Verzeichnis, auch dort steht der Knopf.
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: 'Fehler melden' }).click();
  await expect(details).toContainText('#/news/gibt-es-nicht');
  await expect(details.locator('dd').last()).not.toHaveText('keine');
  await expect(details).not.toContainText('ohne Anmeldung');
  // Den Namen sehen die Admins immer; der Haken gilt fürs Weiterleiten an die Betreuer.
  await expect(details).toContainText('Mitglied1');
  // Ohne Empfänger (forward: false) gibt es keinen Haken; der Name bleibt dann ohnehin bei den Admins.
  const forward = await page.getByText('Meinen Namen beim Weiterleiten an die Betreuer mitschicken').count();
  await expect(details).toContainText(forward > 0 ? 'sehen nur die Admins' : 'sehen die Admins');
  if (forward > 0) {
    await page.getByText('Meinen Namen beim Weiterleiten an die Betreuer mitschicken').click();
    await expect(details).toContainText('geht beim Weiterleiten mit');
  }
  const text = `Mitglied-Test ${Date.now()}`;
  await page.getByLabel('Was klappt nicht? (Pflicht)').fill(text);
  await page.getByLabel('Was hast du erwartet? (freiwillig)').fill('Eine Neuigkeit');
  await page.getByLabel(/Ich bin einverstanden/).check();
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.getByRole('heading', { name: 'Danke, deine Meldung ist angekommen' })).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('.my-reports')).toContainText(text);
  await expect(page.locator('.my-reports')).toContainText('offen');

  // Admin: Gastmeldung mit Begründung schließen, Meldung des Mitglieds weiterleiten
  await login(page, 'admin', ADMIN_PASSWORD);
  // Der Knopf trägt die Zahl der offenen Meldungen als Zahl im Kreis an der Ecke (mindestens die beiden von oben).
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  const reportsTile = page.locator('.admin-tiles').getByRole('button', { name: 'Fehlermeldungen', exact: true });
  await expect(reportsTile.locator('.count-badge')).toHaveText(/^(\d+|99\+)$/);
  expect(Number((await reportsTile.locator('.count-badge').textContent())?.replace('+', ''))).toBeGreaterThanOrEqual(2);
  await expect(reportsTile).toHaveAttribute('title', /offene Fehlermeldungen$/);
  await reportsTile.click();
  const guestCard = page.locator('.report-review', { hasText: guestText });
  await expect(guestCard).toContainText('Ohne Anmeldung');
  await guestCard.getByRole('button', { name: 'Bildschirmfoto anzeigen' }).click();
  await expect(guestCard.getByAltText('Bildschirmfoto zur Meldung')).toBeVisible();
  await guestCard.getByRole('button', { name: 'Schließen …' }).click();
  await guestCard.getByRole('button', { name: 'Schließen', exact: true }).click();
  await expect(guestCard.locator('.form-error')).toContainText('Bitte schreibe kurz');
  await guestCard.getByLabel(/Begründung/).fill('Bitte die App neu laden.');
  await guestCard.getByRole('button', { name: 'Schließen', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Meldung geschlossen');
  await expect(guestCard).toContainText('geschlossen von');
  const memberCard = page.locator('.report-review', { hasText: text });
  await expect(memberCard).toContainText('Mitglied1');
  if (forward > 0) {
    page.once('dialog', (d) => d.accept());
    await memberCard.getByRole('button', { name: 'An die Betreuer weiterleiten' }).click();
    await expect(page.locator('.toast')).toHaveText('Meldung weitergeleitet');
    await expect(memberCard).toContainText('an die Betreuer weitergeleitet');
  }

  // Eigenständig: Die Hintergrundaufgabe schickt die Meldung an den simulierten Empfänger (mit Namen, signiert). Ohne
  // Cronjob startet die Aufgabe über den Selbstaufruf, höchstens einmal pro Minute: Das kann etwas dauern.
  const log = process.env.KOMPANIE_DATA_DIR ? `${process.env.KOMPANIE_DATA_DIR}/mock-reports.jsonl` : '';
  if (STANDALONE && log && forward > 0) {
    await expect
      .poll(
        async () => {
          await page.request.get('/app/');
          return existsSync(log) ? readFileSync(log, 'utf8') : '';
        },
        { timeout: 100_000, intervals: [2000] },
      )
      .toContain(text);
    const sent = readFileSync(log, 'utf8')
      .trim()
      .split('\n')
      .map((l) => JSON.parse(l))
      .find((r) => r.report?.description === text);
    expect(sent.report.name).toBe('Mitglied1');
    expect(sent.report.expected).toBe('Eine Neuigkeit');
    expect(sent.report.page).toBe('#/news/gibt-es-nicht');
  }
});

test('Admin richtet Kalender, Galerie und Neuigkeiten in der App ein', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await expect(page.locator('.topbar-title')).toHaveText('Einstellungen');
  const open = async (title: string) => {
    await page.goto('/app/#/einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText(title, { exact: true }) })
      .click();
  };
  // Zwischenspeicher-Dauer (Issue #177): 1441 lehnt schon das Feld ab; eine reine Änderung der Minuten wird gespeichert.
  const cacheMinutes = async () => {
    const cal = page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
    const field = cal.getByLabel('Aktualisieren alle … Minuten');
    await expect(field).toHaveValue('15');
    await field.fill('1441');
    await cal.getByRole('button', { name: 'Speichern' }).click();
    expect(await field.evaluate((el: HTMLInputElement) => el.validity.rangeOverflow && el.validationMessage !== '')).toBe(true);
    await expect(page.locator('.toast')).toHaveCount(0);
    await field.fill('30');
    await cal.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.reload();
    await expect(
      page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' }).getByLabel('Aktualisieren alle … Minuten'),
    ).toHaveValue('30');
    await page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' }).getByLabel('Aktualisieren alle … Minuten').fill('15');
    await page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' }).getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.locator('.toast').waitFor({ state: 'detached' });
  };
  if (!STANDALONE) {
    // WordPress: Neuigkeiten aus den Beiträgen der Seite oder in der App; Kalender und Galerie sind einstellbar.
    // Die Test-Instanz hat keine Attrappen für Google, deshalb nur Speichern und Prüfen der Eingabe.
    await expect(page.locator('.settings-link').filter({ has: page.getByText('Galerie', { exact: true }) })).toBeVisible();
    await open('Neuigkeiten');
    await expect(page.locator('.settings-section', { hasText: 'Neuigkeiten' }).getByLabel('Quelle')).toHaveValue('site');
    await open('Kalender');
    await cacheMinutes();
    const cal = page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
    await cal.locator('input[type=url]').fill('ftp://falsch');
    await cal.getByRole('button', { name: 'Speichern' }).click();
    await expect(cal.locator('.form-error')).toBeVisible();
    return;
  }
  await open('Kalender');
  await expect(page.getByText('✓ Eingerichtet über die iCal-Adresse.')).toBeVisible();
  await expect(page.getByText('https://kalender.test')).toHaveCount(0); // geheime Adresse wird nicht angezeigt

  await page.getByRole('button', { name: 'Kalender testen' }).click();
  await expect(page.getByText(/3 Termine gefunden/)).toBeVisible();
  await cacheMinutes();

  const cal = page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
  // Speichern ohne Änderung ist kein Fehler.
  await cal.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Nichts geändert – der Kalender ist schon eingerichtet.');
  await cal.getByLabel('Neue iCal-Adresse (ersetzt die bisherige)').fill('ftp://falsch');
  await cal.getByRole('button', { name: 'Speichern' }).click();
  await expect(cal.locator('.form-error')).toBeVisible();

  await open('Galerie');
  const gallery = page.locator('.settings-section', { has: page.getByRole('heading', { name: 'Galerie', exact: true }) });
  await expect(gallery.getByText('test@example.iam.gserviceaccount.com')).toBeVisible();
  await gallery.getByRole('button', { name: 'Jetzt abgleichen' }).click();
  await expect(gallery.getByText('Fertig: 3 Alben, 6 Bilder und Videos.')).toBeVisible();

  await open('Neuigkeiten');
  const news = page.locator('.settings-section', { hasText: 'Neuigkeiten' });
  await news.getByRole('button', { name: 'Neuigkeiten testen' }).click();
  await expect(news.getByText('2 Beiträge gefunden.')).toBeVisible();
  await page.goto('/app/#/einstellungen');
  await expect(page.locator('.settings-link').first()).toBeVisible();
  await shot(page, '18-einstellungen');
});

test('Admin stellt den internen Kalender auf „In der App pflegen“ um, legt einen Termin an, Mitglieder sehen ihn', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const section = () => page.locator('.settings-section', { hasText: 'Kalender für Mitglieder' });
  const source = async (label: string) => {
    await page.goto('/app/#/einstellungen/kalender');
    await section().getByLabel('Quelle').selectOption({ label });
    await section().getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.locator('.toast').waitFor({ state: 'detached' });
  };
  await source('In der App pflegen');
  await expect(section().getByText('✓ Die Termine werden in der App gepflegt.')).toBeVisible();
  await expect(section().getByLabel('Aktualisieren alle … Minuten')).toHaveCount(0);
  await shot(page, 'kalender-quelle');
  // Zu- und Absagen sind erst nach dem Einschalten da; die Erinnerung steht darunter.
  const responses = page.locator('#einstellungen-zu-und-absagen');
  await expect(responses.getByRole('checkbox', { name: /An Zu- und Absage erinnern/ })).toHaveCount(0);
  await responses.getByRole('checkbox', { name: /Zu- und Absagen bei Terminen/ }).check();
  await expect(responses.getByRole('checkbox', { name: /An Zu- und Absage erinnern/ })).toBeChecked();
  await responses.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.locator('.toast').waitFor({ state: 'detached' });

  await page.goto('/app/#/termine');
  await page.getByRole('button', { name: 'Internen Kalender verwalten' }).click();
  await expect(page.getByRole('heading', { name: 'Kommend im internen Kalender' })).toBeVisible();
  await page.getByRole('button', { name: '+ Internen Termin anlegen' }).click();
  const form = page.locator('.event-form');
  await expect(form.getByRole('heading', { name: 'Neuer interner Termin' })).toBeVisible();
  await form.getByLabel('Titel').fill('E2E Vorstandssitzung');
  await form.getByLabel('Datum').fill(new Date(Date.now() + 5 * 86400_000).toISOString().slice(0, 10));
  await form.getByLabel('Beginn (optional)').fill('19:30');
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Termin angelegt');
  await expect(page.locator('.card-list .row-title', { hasText: 'E2E Vorstandssitzung' })).toBeVisible();
  await shot(page, 'kalender-pflegen');

  // Mitglieder sehen ihn im internen Kalender, Gäste nicht.
  await login(page, 'mitglied1');
  await page.goto('/app/#/termine');
  await expect(page.locator('.event-title', { hasText: 'E2E Vorstandssitzung' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Internen Kalender verwalten' })).toHaveCount(0);
  // Zu- und absagen direkt unter dem Termin; ein zweiter Tipp nimmt die Antwort zurück.
  const card = page.locator('.card.event', { hasText: 'E2E Vorstandssitzung' });
  await card.getByRole('button', { name: 'Zusagen' }).click();
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
  await expect(card.locator('.event-response-counts')).toHaveText('1 Zusage');
  await shot(page, 'termin-zusagen');
  // Aufgeklappt: Kasten „Deine Zusage“; das Feld für den Hinweis erst nach „+ Hinweis hinzufügen“, der Knopf
  // „Speichern“ klebt nicht am Feld darüber. Gespeichert steht der Hinweis als Text da.
  await card.locator('.event-head').click();
  const mine = card.locator('.event-mine');
  await expect(mine.locator('.event-mine-title')).toHaveText('Deine Zusage');
  await expect(mine.getByLabel('Hinweis zu deiner Zusage')).toHaveCount(0);
  await mine.getByRole('button', { name: '+ Hinweis hinzufügen' }).click();
  await mine.getByLabel('Hinweis zu deiner Zusage').fill('komme später');
  const saveNote = mine.getByRole('button', { name: 'Speichern', exact: true });
  await expect(saveNote).toBeVisible();
  expect((await smallestStackGap(mine.locator('.stack'))).gap).toBeGreaterThanOrEqual(12);
  await saveNote.click();
  await expect(mine.locator('.event-mine-note')).toContainText('komme später');
  await expect(mine.getByLabel('Hinweis zu deiner Zusage')).toHaveCount(0);
  // Aktionen gleich breit in einer Reihe, auch auf schmalen Handys (360 px)
  const viewport = page.viewportSize()!;
  await page.setViewportSize({ width: 360, height: 800 });
  const actions = card.locator('.event-action');
  const boxes = await Promise.all((await actions.all()).map((a) => a.boundingBox()));
  expect(boxes.length).toBeGreaterThan(0);
  expect(new Set(boxes.map((b) => Math.round(b!.y))).size).toBe(1);
  expect(new Set(boxes.map((b) => Math.round(b!.width))).size).toBe(1);
  await shot(page, 'termin-aufgeklappt');
  await page.setViewportSize(viewport);
  await card.locator('.event-head').click();
  await card.getByRole('button', { name: 'Zugesagt' }).click();
  await expect(card.getByRole('button', { name: 'Zusagen' })).toHaveAttribute('aria-pressed', 'false');
  await expect(card.locator('.event-response-counts')).toHaveCount(0);
  // Ohne Netz: Die Zusage wird vorgemerkt, übersteht einen Neustart und geht online von selbst raus.
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  await expect(card).toBeVisible();
  await page.context().setOffline(true);
  try {
    await card.getByRole('button', { name: 'Zusagen' }).click();
    await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
    await expect(card.locator('.event-response-counts')).toHaveText('1 Zusage');
    await expect(card.locator('.event-response-pending')).toContainText('Noch nicht übertragen');
    await page.reload();
    await expect(page.locator('.offline')).toBeVisible();
    await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
    await expect(card.locator('.event-response-pending')).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }
  await expect(page.locator('.toast')).toHaveText('Offline vorgemerkte Zu- und Absagen übertragen');
  await expect(card.locator('.event-response-pending')).toHaveCount(0);
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
  // Gegenprobe vom Server, dann wieder zurücknehmen
  await page.reload();
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');
  await card.getByRole('button', { name: 'Zugesagt' }).click();
  await expect(card.locator('.event-response-counts')).toHaveCount(0);
  // Server gestört (503): Die Absage wird vorgemerkt statt nur gemeldet. Lehnt der Server sie beim Nachsenden ab (hier
  // Frist vorbei, 409), steht oben „Nicht übertragen“, auch nach dem Neuladen, bis man es wegtippt.
  const ownResponse = (url: URL) => /\/calendar\/[^/]+\/response(?:$|[?&])/.test(decodeURIComponent(url.href));
  const answer = (status: number, code: string, message: string) => (route: import('@playwright/test').Route) =>
    route.request().method() === 'GET'
      ? route.continue()
      : route.fulfill({ status, contentType: 'application/json', body: JSON.stringify({ code, message }) });
  await page.route(ownResponse, answer(503, 'unavailable', 'Server gestört'));
  await card.getByRole('button', { name: 'Absagen' }).click();
  await expect(card.getByRole('button', { name: 'Abgesagt' })).toHaveAttribute('aria-pressed', 'true');
  await expect(card.locator('.event-response-pending')).toContainText('Noch nicht übertragen');
  await page.unroute(ownResponse);
  await page.route(ownResponse, answer(409, 'responses_closed', 'Für diesen Termin kannst du nicht mehr zu- oder absagen.'));
  await page.evaluate(() => window.dispatchEvent(new Event('online')));
  const rejected = page.locator('.offline-rejected');
  await expect(rejected).toContainText(
    'Zu- oder Absage zu „E2E Vorstandssitzung“: Für diesen Termin kannst du nicht mehr zu- oder absagen.',
  );
  await expect(card.locator('.event-response-pending')).toHaveCount(0);
  await page.unroute(ownResponse);
  await page.reload();
  await expect(rejected).toBeVisible();
  await rejected.getByRole('button', { name: 'Gelesen' }).click();
  await expect(rejected).toHaveCount(0);
  await page.reload();
  await expect(card).toBeVisible();
  await expect(rejected).toHaveCount(0);
  await expect(card.getByRole('button', { name: 'Absagen' })).toHaveAttribute('aria-pressed', 'false');
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.reload();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toHaveCount(0);
  await page.goto('/app/#/termine');
  await expect(page.locator('.events, .empty').first()).toBeVisible();
  await expect(page.locator('.event-title', { hasText: 'E2E Vorstandssitzung' })).toHaveCount(0);

  // Begleitung und Plätze (Issue #573): 2 Plätze, der Admin kommt mit einer Begleitperson, das Mitglied kommt auf die
  // Warteliste und rückt nach, sobald der Admin allein kommt.
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/termine');
  const adminCard = page.locator('.card.event', { hasText: 'E2E Vorstandssitzung' });
  await adminCard.locator('.event-head').click();
  const settings = adminCard.getByRole('button', { name: 'Termin einstellen' });
  await settings.click();
  await adminCard.getByRole('checkbox', { name: 'Begleitpersonen erlauben' }).check();
  await adminCard.getByRole('checkbox', { name: 'Plätze begrenzen' }).check();
  await adminCard.getByLabel('Anzahl der Plätze (Zusagen und Begleitung)').fill('2');
  await adminCard.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(adminCard.getByRole('checkbox', { name: 'Begleitpersonen erlauben' })).toBeChecked();
  await settings.click();
  await expect(adminCard.locator('.event-settings-summary')).toHaveText('Begleitung erlaubt · 2 Plätze');
  await adminCard.getByRole('button', { name: 'Zusagen' }).click();
  // Begleitung mit + und −, gespeichert kurz nach dem letzten Tipp
  await adminCard.getByRole('button', { name: 'Eine Begleitperson mehr' }).click();
  await expect(adminCard.locator('.event-response-counts')).toHaveText('1 Zusage (+1 Begleitung) · 2 von 2 Plätzen belegt');
  await shot(page, 'termin-plaetze');
  await login(page, 'mitglied1');
  await page.goto('/app/#/termine');
  await card.getByRole('button', { name: 'Zusagen' }).click();
  await expect(card.getByRole('button', { name: 'Warteliste' })).toHaveAttribute('aria-pressed', 'true');
  await expect(card.locator('.event-response-waiting')).toContainText('Du stehst auf Platz 1 der Warteliste');
  await expect(card.locator('.event-response-counts')).toHaveText(
    '1 Zusage (+1 Begleitung) · 2 von 2 Plätzen belegt · 1 auf der Warteliste',
  );
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/termine');
  await adminCard.locator('.event-head').click();
  await adminCard.getByRole('button', { name: 'Eine Begleitperson weniger' }).click();
  await expect(adminCard.locator('.event-response-counts')).toHaveText('2 Zusagen · 2 von 2 Plätzen belegt');
  // Die Namen im Fenster: über die Zahl der Zusagen und über den Knopf „Rückmeldungen“
  const names = page.getByRole('dialog', { name: 'Rückmeldungen' });
  await adminCard.getByRole('button', { name: '2 Zusagen · 2 von 2 Plätzen belegt' }).click();
  await expect(names.locator('.event-response-group', { hasText: 'Zugesagt' }).locator('li')).toHaveCount(2);
  await names.getByRole('button', { name: 'Schließen' }).click();
  await adminCard.getByRole('button', { name: 'Rückmeldungen', exact: true }).click();
  await expect(names.locator('.event-response-group', { hasText: 'Zugesagt' }).locator('li')).toHaveCount(2);
  await names.getByRole('button', { name: 'Schließen' }).click();
  await login(page, 'mitglied1');
  await page.goto('/app/#/termine');
  await expect(card.getByRole('button', { name: 'Zugesagt' })).toHaveAttribute('aria-pressed', 'true');

  // Zurück zur bisherigen Quelle (die anderen Tests erwarten den Kalender aus der iCal-Adresse bzw. ohne Kalender).
  await login(page, 'admin', ADMIN_PASSWORD);
  await source('iCal-Adresse');
  await page.goto('/app/#/termine');
  await expect(page.getByRole('button', { name: 'Internen Kalender verwalten' })).toHaveCount(0);
});

test('Admin verbindet die App mit Google (Google simuliert) und trennt wieder', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  // In der Übersicht über Kalender und Galerie (die Übersicht erscheint erst nach dem Laden)
  await expect(page.locator('.settings-link', { hasText: 'Google-Zugang' })).toBeVisible();
  const order = await page.locator('.settings-link .row-title').allTextContents();
  expect(order.indexOf('Google-Zugang')).toBeLessThan(order.indexOf('Kalender'));
  expect(order.indexOf('Google-Zugang')).toBeLessThan(order.indexOf('Galerie'));
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Google-Zugang', { exact: true }) })
    .click();
  const google = page.locator('#einstellungen-google');
  await expect(google.getByRole('heading', { name: 'Google-Zugang' })).toBeVisible();
  // Mit dem Dienstkonto als Alternative
  await expect(google.getByText('Alternative: Dienstkonto mit JSON-Schlüssel')).toBeVisible();
  const redirect = await google.getByLabel('Weiterleitungs-URI (im OAuth-Client bei Google eintragen)').inputValue();
  expect(redirect).toMatch(STANDALONE ? /\/google\/callback$/ : /\/wp-admin\/admin-post\.php$/);

  // Google selbst: Anmeldung und Zustimmung überspringen, mit Code zurück an die Weiterleitungs-URI.
  let authorize: URL | null = null;
  await page.route('https://accounts.google.com/**', (route) => {
    authorize = new URL(route.request().url());
    const back = new URL(authorize.searchParams.get('redirect_uri')!);
    back.searchParams.set('state', authorize.searchParams.get('state')!);
    back.searchParams.set('code', 'TESTCODE');
    return route.fulfill({ status: 302, headers: { Location: back.toString() } });
  });
  await google.getByLabel('Client-ID').fill('1-e2e.apps.googleusercontent.com');
  await google.getByLabel('Clientschlüssel (Client-Secret)').fill('GOCSPX-e2e');
  await google.getByRole('button', { name: 'Speichern und mit Google verbinden' }).click();
  await expect(google.getByRole('status')).toContainText('Mit Google verbunden (kompanie@example.org)');
  await expect(page).toHaveURL(/#\/einstellungen\/google$/);
  expect(authorize!.searchParams.get('redirect_uri')).toBe(redirect);
  expect(authorize!.searchParams.get('scope')).toContain('calendar.readonly');
  await expect(google.getByText('Es darf auch den Kalender lesen.')).toBeVisible();
  expect(page.url()).not.toContain('google=1'); // Hinweis nur einmal
  await page.goto('/app/#/einstellungen/galerie');
  await expect(page.locator('.settings-section', { has: page.getByRole('heading', { name: 'Galerie', exact: true }) })).toContainText(
    'die Verbindung mit Google (kompanie@example.org)',
  );
  await page.goto('/app/#/einstellungen/google');
  await shot(page, '18b-google-zugang');

  await google.getByRole('button', { name: 'Verbindung trennen' }).click();
  await askOk(page);
  await expect(google.getByRole('button', { name: 'Speichern und mit Google verbinden' })).toBeVisible();
  await expect(google.getByLabel('Client-ID')).toHaveValue('1-e2e.apps.googleusercontent.com');
});

test('Dienstgrade: Liste anlegen, mit Punkteschwelle befördern, Mitglied sieht Stand und Verlauf', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Dienstgrade');
  for (const [title, min] of [
    ['Gefreiter', '10'],
    ['Unteroffizier', '1000'],
  ]) {
    await page.getByLabel('Bezeichnung').fill(title);
    await page.getByLabel('Punkteschwelle (optional)').fill(min);
    await page.getByRole('button', { name: 'Anlegen' }).click();
    await expect(page.locator('.row', { hasText: title })).toBeVisible();
  }
  // „‹ Einrichtungen“ und „‹ Verwaltung“ führen zurück zur Startseite; mit Punkten gibt es dort auch „Beförderungen“,
  // die Dienstgrade stehen dort nur unter „Einrichtungen“ (vor „Einstellungen“).
  await page.getByRole('button', { name: '‹ Einrichtungen' }).click();
  await expect(page).toHaveURL(/#\/verwaltung\/einrichtungen$/);
  await expect(page.locator('.admin-tiles').getByRole('button', { name: 'Punktekatalog', exact: true })).toBeVisible();
  await page.getByRole('button', { name: '‹ Verwaltung' }).click();
  await expect(page).toHaveURL(/#\/verwaltung$/);
  const tiles = page.locator('.admin-tiles');
  await expect(tiles.getByRole('button', { name: 'Beförderungen', exact: true })).toBeVisible();
  await expect(tiles.getByRole('button', { name: 'Dienstgrade', exact: true })).toHaveCount(0);
  await expect(tiles.locator('li').nth(-2)).toHaveText('Einrichtungen');
  await expect(tiles.locator('li').last()).toHaveText('Einstellungen');
  // Zahl im Kreis an der Kachel „Beförderungen“: wie viele schon zur Beförderung bereit sind (Testdaten).
  const dueNow = () =>
    page.evaluate(async () => {
      const c = window.KOMPANIE_CONFIG!;
      const list = await (
        await fetch(c.apiBase + 'promotions', { credentials: 'same-origin', headers: { [c.csrf.header]: c.csrf.token } })
      ).json();
      return list.filter(
        (p: { next_rank: unknown; points_to_next: number | null }) => p.next_rank && p.points_to_next !== null && p.points_to_next <= 0,
      ).length as number;
    });
  const badge = tiles.getByRole('button', { name: 'Beförderungen', exact: true }).locator('.count-badge');
  const dueBefore = await dueNow();
  if (dueBefore) await expect(badge).toHaveText(String(dueBefore));
  else await expect(badge).toHaveCount(0);

  // Punkte für mitglied2 im Formular vergeben: Hinweis, dass mitglied2 die Schwelle neu erreicht hat; die Zahl an der
  // Kachel steigt um eins.
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  const id = Number(page.url().split('/').pop());
  await page.goto(`/app/#/verwaltung/punkte/${id}`);
  await page.getByLabel('Punkte', { exact: true }).fill('12');
  await page.getByLabel('Grund').fill('E2E Dienstgrad');
  await page.locator('form').getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.toast')).toContainText('vergeben');
  const notice = page.locator('.notice-card');
  await expect(notice).toContainText('Neue Beförderungsschwelle erreicht');
  await expect(notice).toContainText('Mitglied2: Schwelle für „Gefreiter“ erreicht');
  await page.getByRole('button', { name: '‹ Verwaltung' }).click();
  await expect(notice).toBeVisible();
  await expect(badge).toHaveText(String(dueBefore + 1));
  await shot(page, 'befoerderung-schwelle-erreicht');
  await badge.scrollIntoViewIfNeeded();
  await shot(page, 'befoerderung-kachel');

  // Aus dem Hinweis zu „Beförderungen“, von dort direkt zum Dienstgrad des Mitglieds, der nächste Dienstgrad ist vorgeschlagen.
  await notice.getByRole('button', { name: 'Zu den Beförderungen' }).click();
  await expect(page).toHaveURL(/#\/verwaltung\/befoerderungen$/);
  await expect(notice).toHaveCount(0);
  await page.locator('.promotions .row', { hasText: 'Mitglied2' }).click();
  await expect(page).toHaveURL(new RegExp(`#/verwaltung/mitglied/${id}/dienstgrad$`));
  await expect(page.getByLabel('Neuer Dienstgrad').locator('option:checked')).toHaveText('Gefreiter (ab 10)');
  await page.getByLabel('Neuer Dienstgrad').selectOption({ label: 'Gefreiter (ab 10)' });
  await page.getByLabel('Begründung (optional)').fill('Gute Arbeit');
  await page.getByRole('button', { name: 'Dienstgrad ändern' }).click();
  await expect(page.locator('.toast')).toHaveText('Dienstgrad geändert');
  await expect(page.getByText('Beförderung: kein Dienstgrad → Gefreiter')).toBeVisible();
  await expect(page.locator('.member-rank strong')).toHaveText('Gefreiter');
  // Befördert: an der Kachel wieder einer weniger.
  expect(await dueNow()).toBe(dueBefore);
  // Über einen Link geöffnet: Schließen bleibt auf der Seite des Mitglieds; das Abzeichen öffnet das Fenster wieder.
  await page.getByRole('dialog').getByRole('button', { name: 'Schließen' }).click();
  await expect(page).toHaveURL(new RegExp(`#/verwaltung/mitglied/${id}$`));
  await page.locator('.member-rank-open').click();
  await expect(page.getByRole('dialog', { name: 'Dienstgrad' }).locator('.member-rank strong')).toHaveText('Gefreiter');

  // Unter die Schwelle des eigenen Dienstgrads (Issue #178): eigener Abschnitt ganz oben, ohne Schalter.
  const book = (points: number) =>
    page.evaluate(
      async ([userId, n]) => {
        const c = window.KOMPANIE_CONFIG!;
        const r = await fetch(c.apiBase + 'points', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [c.csrf.header]: c.csrf.token },
          body: JSON.stringify({ user_ids: [userId], points: n, reason: 'E2E Schwelle' }),
        });
        return r.status;
      },
      [id, points],
    );
  // Auf 9 Punkte, eins unter der Schwelle des Gefreiten (andere Tests haben schon Punkte vergeben)
  const current = await page.evaluate(async (userId) => {
    const c = window.KOMPANIE_CONFIG!;
    const list = await (
      await fetch(c.apiBase + 'promotions', { credentials: 'same-origin', headers: { [c.csrf.header]: c.csrf.token } })
    ).json();
    return (list as { user_id: number; points: number }[]).find((p) => p.user_id === userId)!.points;
  }, id);
  const minus = 9 - current;
  expect(await book(minus)).toBeLessThan(300);
  await page.goto('/app/#/verwaltung/befoerderungen');
  const promotions = page.locator('.promotions');
  await expect(promotions.locator('li').first()).toHaveText('Unter der Schwelle');
  await expect(promotions.locator('li').nth(1)).toContainText('Mitglied2');
  await expect(promotions.locator('li').nth(1)).toHaveClass(/\bbelow\b/);
  await expect(promotions.locator('.row', { hasText: 'Mitglied2' })).toHaveCount(1);
  await expect(page.locator('label.toggle')).toHaveCount(0);
  await shot(page, '24c-befoerderungen-unter-der-schwelle');
  expect(await book(-minus)).toBeLessThan(300);
  await page.reload();
  await expect(promotions.locator('.list-divider', { hasText: 'Unter der Schwelle' })).toHaveCount(0);
  await expect(promotions.locator('.list-divider').first()).toHaveText(/Schwelle erreicht|Noch nicht erreicht/);

  await login(page, 'mitglied2');
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await meinsMenu(page, 'Dienstgrad');
  await expect(page.locator('.rank-card-title')).toHaveText('Gefreiter');
  await expect(page.locator('.rank-progress')).toContainText('bis „Unteroffizier“');
  await expect(page.getByText('Gute Arbeit')).toBeVisible();
});

test('Punktekatalog und Dienstgrade per Ziehen am Griff umsortieren, Schwellen werden geprüft', async ({ page }) => {
  const id = Date.now().toString(36);
  await login(page, 'admin', ADMIN_PASSWORD);

  /** Griff von „from“ mit der Maus auf die Zeile „onto“ ziehen. */
  const drag = async (from: string, onto: Locator) => {
    const handle = page.getByRole('button', { name: `${from} verschieben (ziehen oder Pfeiltasten)` });
    await handle.scrollIntoViewIfNeeded();
    const a = (await handle.boundingBox())!;
    const b = (await onto.boundingBox())!;
    await page.mouse.move(a.x + a.width / 2, a.y + a.height / 2);
    await page.mouse.down();
    await page.mouse.move(a.x + a.width / 2, b.y + 5, { steps: 10 });
    await page.mouse.up();
  };
  const saved = (path: string) => page.waitForResponse((r) => r.request().method() === 'PUT' && r.url().includes(path));

  // Punktekatalog (Issue #176): ziehen und Pfeiltasten, gilt auch für die Vorlagen beim Vergeben
  const items = ['A', 'B', 'C'].map((n) => `Vorlage ${n} ${id}`);
  await adminMenu(page, 'Punktekatalog');
  for (const title of items) {
    // Das Formular leert sich erst nach der Meldung
    await expect(page.getByPlaceholder('z. B. Teilnahme am Sommerfest')).toHaveValue('');
    await page.getByPlaceholder('z. B. Teilnahme am Sommerfest').fill(title);
    await page.locator('.field.narrow input').fill('2');
    await page.getByRole('button', { name: 'Hinzufügen' }).click();
    await expect(page.locator('.toast')).toHaveText('Vorlage angelegt');
  }
  const catalogOrder = async () => (await page.locator('.card-list .row-title').allTextContents()).filter((t) => t.includes(id));
  await expect.poll(catalogOrder).toEqual(items); // neue Einträge ans Ende
  let done = saved('catalog');
  await drag(items[2], page.locator('.card-list .row', { hasText: items[0] }));
  expect((await done).status()).toBe(200);
  expect(await catalogOrder()).toEqual([items[2], items[0], items[1]]);
  done = saved('catalog');
  await page.getByRole('button', { name: `${items[1]} verschieben (ziehen oder Pfeiltasten)` }).press('ArrowUp');
  expect((await done).status()).toBe(200);
  await page.reload();
  await expect.poll(catalogOrder).toEqual([items[2], items[1], items[0]]);
  await adminMenu(page, 'Punkte +');
  const options = async () =>
    (await page.getByLabel('Vorlage aus dem Katalog').locator('option').allTextContents()).filter((t) => t.includes(id));
  await expect.poll(options).toEqual([items[2], items[1], items[0]].map((t) => `${t} (+2)`));
  // Aufräumen: deaktivieren (Katalogeinträge lassen sich nicht löschen)
  await adminMenu(page, 'Punktekatalog');
  for (const title of items) {
    await page.locator('.card-list .row', { hasText: title }).getByRole('button', { name: 'Deaktivieren' }).click();
    await expect(page.locator('.toast')).toHaveText('Deaktiviert');
  }

  // Dienstgrade: keine Knöpfe „niedriger“/„höher“ mehr; ein Zug gegen die Schwellen springt mit Meldung zurück
  const ranks = [`Rang A ${id}`, `Rang B ${id}`, `Rang C ${id}`];
  await adminMenu(page, 'Dienstgrade');
  for (const [title, min] of [
    [ranks[0], '5000'],
    [ranks[1], '6000'],
    [ranks[2], ''],
  ]) {
    await expect(page.getByLabel('Bezeichnung')).toHaveValue('');
    await page.getByLabel('Bezeichnung').fill(title);
    await page.getByLabel('Punkteschwelle (optional)').fill(min);
    await page.getByRole('button', { name: 'Anlegen' }).click();
    await expect(page.locator('.row', { hasText: title })).toBeVisible();
  }
  await expect(page.getByRole('button', { name: /niedriger|höher/ })).toHaveCount(0);
  const rankOrder = async () => (await page.locator('.card-list .row-title').allTextContents()).filter((t) => t.includes(id));
  await expect.poll(rankOrder).toEqual(ranks);
  // C (ohne Schwelle) per Pfeiltaste vor B: erlaubt
  done = saved('ranks');
  await page.getByRole('button', { name: `${ranks[2]} verschieben (ziehen oder Pfeiltasten)` }).press('ArrowUp');
  expect((await done).status()).toBe(200);
  await expect.poll(rankOrder).toEqual([ranks[0], ranks[2], ranks[1]]);
  // B (6000) vor A (5000): Die Schwellen fallen, der Server lehnt ab, B springt zurück
  done = saved('ranks');
  await drag(ranks[1], page.locator('.card-list .row', { hasText: ranks[0] }));
  expect((await done).status()).toBe(400);
  await expect(page.locator('.form-error')).toBeVisible();
  await expect.poll(rankOrder).toEqual([ranks[0], ranks[2], ranks[1]]);
  await page.reload();
  await expect.poll(rankOrder).toEqual([ranks[0], ranks[2], ranks[1]]);
  // Während ein Dienstgrad bearbeitet wird, ist Ziehen gesperrt
  await page.locator('.card-list .row', { hasText: ranks[0] }).getByRole('button', { name: 'Ändern' }).click();
  await page.getByRole('button', { name: `${ranks[1]} verschieben (ziehen oder Pfeiltasten)` }).press('ArrowUp');
  await page.getByRole('button', { name: 'Abbrechen' }).click();
  await expect.poll(rankOrder).toEqual([ranks[0], ranks[2], ranks[1]]);
  // Aufräumen
  for (const title of ranks) {
    await page.locator('.card-list .row', { hasText: title }).getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
});

test('Kompanien (Issue #280): anlegen, Mitglied zuordnen, Gast öffnet die Seite mit Beschreibung und Mitgliedern, Filter, löschen', async ({
  page,
}) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Kompanien');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Kompanie' }) });
  await form.getByLabel('Name', { exact: true }).fill('Testkompanie');
  await form.getByLabel(/^Kurzname/).fill('TK');
  await form.getByLabel(/^Gründungsjahr/).fill('1905');
  // Eigene Meldung am Feld statt „Gib eine URL ein.“ des Browsers; ohne Schema ergänzt die App https://
  await form.getByLabel(/^Webseite/).fill('http://kompanie.example/');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(form.locator('.field-note.form-error')).toHaveText('Bitte eine sichere Adresse mit https:// angeben, nicht http://.');
  await form.getByLabel(/^App der Kompanie/).fill('kompanie.example/app');
  await form.getByLabel(/^App der Kompanie/).blur();
  await expect(form.getByLabel(/^App der Kompanie/)).toHaveValue('https://kompanie.example/app');
  await form.getByLabel(/^Webseite/).fill('kompanie.example/');
  const description = form.getByRole('textbox', { name: 'Beschreibung (optional)' });
  await description.fill('Gegründet zum Schützenfest.');
  // Von einer Webseite eingefügt: dunkle Schrift mit großem Zeilenabstand (im dunklen Design schlecht lesbar)
  await description.press('End');
  await description.evaluate((el) => {
    const data = new DataTransfer();
    data.setData('text/html', '<span style="color: rgb(51, 85, 34); line-height: 2.6">Seit 1905 dabei.</span>');
    data.setData('text/plain', 'Seit 1905 dabei.');
    el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
  });
  await expect(description).toContainText('Seit 1905 dabei.');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Kompanie angelegt');
  // Zweite Kompanie für Suche und Sortierung der Liste (steht in der Reihenfolge der Verwaltung hinten)
  await form.getByLabel('Name', { exact: true }).fill('Alte Garde');
  await form.getByLabel(/^Gründungsjahr/).fill('1880');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.row', { has: page.getByText('Alte Garde', { exact: true }) })).toContainText('gegründet 1880');
  const row = page.locator('.row', { has: page.getByText('Testkompanie', { exact: true }) });
  await expect(row).toContainText('TK · gegründet 1905 · 0 Mitglieder');
  await row.getByRole('button', { name: 'Mitglieder' }).click();
  await page.locator('.company-member-form').getByLabel('Mitglied1', { exact: true }).check();
  await page.locator('.company-member-form').getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Mitglieder gespeichert');
  await expect(row).toContainText('1 Mitglied');
  await shot(page, 'kompanien-verwalten');

  try {
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    await page.locator('.tabbar').getByRole('button', { name: 'Kompanien' }).click();
    const card = page.locator('.company-card', { hasText: 'Testkompanie' });
    await expect(card).toContainText('TK · gegründet 1905 · 1 Mitglied');
    // Suche und Sortierung wie in der Mitgliederliste: zuerst wie festgelegt, dann nach Name, nach Gründung jüngste zuerst
    const names = page.locator('.company-list .company-card .row-title');
    await expect(names).toHaveText(['Testkompanie', 'Alte Garde']);
    const sortSelect = page.getByRole('combobox', { name: 'Sortierung' });
    await sortSelect.selectOption({ label: 'Name' });
    await expect(names).toHaveText(['Alte Garde', 'Testkompanie']);
    await sortSelect.selectOption({ label: 'Gründung' });
    await page.getByRole('button', { name: 'Reihenfolge Älteste zuerst' }).click();
    await expect(names).toHaveText(['Testkompanie', 'Alte Garde']);
    await sortSelect.selectOption({ label: 'Wie festgelegt' });
    const search = page.getByRole('searchbox', { name: 'Kompanien suchen' });
    await search.fill('tk');
    await expect(names).toHaveText(['Testkompanie']);
    await search.fill('xyz');
    await expect(page.locator('.company-list')).toContainText('Nichts gefunden.');
    await search.fill('');
    // Antippen öffnet die eigene Seite der Kompanie (statt Aufklappen), zurück zur Liste
    await card.getByRole('button', { name: /Testkompanie/ }).click();
    await expect(page).toHaveURL(/#\/kompanien\/\d+$/);
    const detail = page.locator('.company-page');
    await expect(detail.getByRole('heading', { name: 'Testkompanie' })).toBeVisible();
    await expect(detail).toContainText('TK · gegründet 1905 · 1 Mitglied');
    await expect(detail).toContainText('Gegründet zum Schützenfest.');
    await expect(detail.getByRole('link', { name: 'Webseite' })).toHaveAttribute('href', 'https://kompanie.example/');
    await expect(detail.getByRole('link', { name: 'Webseite' })).toHaveClass(/\bbtn\b/);
    await detail.getByRole('button', { name: '‹ Alle Kompanien' }).click();
    await expect(page).toHaveURL(/#\/kompanien$/);
    await card.getByRole('button', { name: /Testkompanie/ }).click();
    // Eingefügte Farbe: hell lesbar und angezeigt, dunkel zu wenig Kontrast und entfernt; großer Zeilenabstand nie
    const pasted = detail.locator('.rich-text span', { hasText: 'Seit 1905 dabei.' });
    const setTheme = (theme: 'light' | 'dark') =>
      page.evaluate((t) => {
        localStorage.setItem('kompanie-theme', t);
        document.documentElement.dataset.theme = t;
        window.dispatchEvent(new Event('kompanie-theme-changed'));
      }, theme);
    await setTheme('light');
    await expect(pasted).toHaveCSS('color', 'rgb(51, 85, 34)');
    await expect(pasted).not.toHaveAttribute('style', /line-height/);
    await setTheme('dark');
    await expect(pasted).not.toHaveAttribute('style', /color/);
    await expect(pasted).not.toHaveAttribute('style', /line-height/);
    await setTheme('light');
    await shot(page, 'kompanien');
    await detail.getByRole('button', { name: 'Mitglied1' }).click();
    await expect(page.locator('.member-page-companies')).toHaveText('Testkompanie');
    // Von der Seite der Person zurück zur Seite der Kompanie
    await page.locator('.member-page-companies').getByRole('button', { name: 'Testkompanie' }).click();
    await expect(page.locator('.company-page').getByRole('heading', { name: 'Testkompanie' })).toBeVisible();
    // Filter in der Mitgliederliste
    await page.locator('.tabbar').getByRole('button', { name: 'Mitglieder' }).click();
    await page.locator('.member-company-filter select').selectOption({ label: 'Testkompanie' });
    await expect(page.locator('.directory .member-row')).toHaveCount(1);
    await expect(page.locator('.directory .member-row')).toContainText('Mitglied1');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Kompanien');
    for (const name of ['Testkompanie', 'Alte Garde']) {
      await page
        .locator('.row', { has: page.getByText(name, { exact: true }) })
        .getByRole('button', { name: 'Löschen' })
        .click();
      await askOk(page);
      await expect(page.locator('.toast')).toHaveText('Gelöscht');
      await expect(page.locator('.toast')).toHaveCount(0);
    }
  }
});

test('Sponsoren (Issue #279): anlegen mit Link und Logo, Gast sieht sie ohne Anmeldung, löschen', async ({ page }) => {
  // 64 × 32 Pixel, transparenter Hintergrund mit rotem Rechteck
  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAEAAAAAgCAYAAACinX6EAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAR0lEQVRo3u3SMQ0AIAxFwYKQ6sD/hA6MgIgODL0T0OS/NAIA6GpUD+zM+3PAOqe0YXb/AAEEEEAAAQQQQAABBBBAAAEAADp5dzgEIAd9ksQAAAAASUVORK5CYII=',
    'base64',
  );
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Sponsoren');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neuer Sponsor' }) });
  await form.getByLabel('Name').fill('Bäckerei Test');
  await form.getByLabel('Link (optional)').fill('http://baeckerei.example/');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(form.locator('.field-note.form-error')).toContainText('https://');
  await form.getByLabel('Link (optional)').fill('baeckerei.example/');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Sponsor angelegt');
  const row = page.locator('.row', { has: page.getByText('Bäckerei Test', { exact: true }) });
  await expect(row).toContainText('https://baeckerei.example/');
  const chooser = page.waitForEvent('filechooser');
  await row.getByRole('button', { name: 'Logo hochladen' }).click();
  await (await chooser).setFiles({ name: 'logo.png', mimeType: 'image/png', buffer: png });
  await expect(page.locator('.toast')).toHaveText('Logo gespeichert');
  await expect(row.locator('img[alt="Bäckerei Test"]')).toBeVisible();
  await shot(page, 'sponsoren-verwalten');

  try {
    // Neu laden ohne Anmeldung (ein Sprung nur im Anker # lädt die Seite nicht neu)
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    await page.locator('.tabbar').getByRole('button', { name: 'Sponsoren' }).click();
    const link = page.locator('.sponsor-grid a', { has: page.locator('img[alt="Bäckerei Test"]') });
    await expect(link).toHaveAttribute('href', 'https://baeckerei.example/');
    await expect(link).toHaveAttribute('rel', 'sponsored noopener noreferrer');
    await expect.poll(() => page.evaluate(() => document.querySelector<HTMLImageElement>('.sponsor-grid img')?.naturalWidth ?? 0)).toBe(64);
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Sponsoren' })).toHaveAttribute('aria-current', 'page');
    await shot(page, 'sponsoren');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Sponsoren');
    await page
      .locator('.row', { has: page.getByText('Bäckerei Test', { exact: true }) })
      .getByRole('button', { name: 'Löschen' })
      .click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
});

test('News in der App: Quelle wählen, Beitrag schreiben, Gast liest ihn, bearbeiten, löschen, Quelle zurück', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const openNewsSettings = async () => {
    await page.goto('/app/#/einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Neuigkeiten', { exact: true }) })
      .click();
    return page.locator('.settings-section', { hasText: 'Neuigkeiten' });
  };
  let section = await openNewsSettings();
  const before = await section.getByLabel('Quelle').inputValue();
  await section.getByLabel('Quelle').selectOption({ label: 'In der App schreiben' });
  await expect(section.locator('input[type=url]')).toHaveCount(0);
  await section.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  try {
    await page.goto('/app/#/news');
    await page.getByRole('button', { name: 'Neuer Beitrag' }).click();
    const form = page.locator('form.news-editor');
    await form.getByLabel('Titel', { exact: true }).fill('Schützenfest am Samstag');
    await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Wir treffen uns um 14 Uhr am Festplatz.');
    await form.getByRole('button', { name: 'Veröffentlichen' }).click();
    await expect(page.locator('.toast')).toHaveText('Beitrag veröffentlicht');
    await expect(page.locator('.news-headline')).toHaveText('Schützenfest am Samstag');
    await expect(page.locator('.news-content')).toContainText('Wir treffen uns um 14 Uhr am Festplatz.');
    await expect(page.getByRole('link', { name: 'Auf der Webseite öffnen' })).toHaveCount(0);
    await shot(page, 'news-schreiben');

    // Bearbeiten
    await page.getByRole('button', { name: 'Bearbeiten' }).click();
    const edit = page.locator('form.news-editor');
    await expect(edit.getByRole('textbox', { name: 'Text', exact: true })).toContainText('Festplatz');
    await edit.getByLabel('Titel', { exact: true }).fill('Schützenfest am Samstag, 14 Uhr');
    // Titelbild (Issue #351): Vorschau im Format der Karte, danach groß oben im Beitrag und in der Liste
    await expect(page.locator('.news-hero')).toHaveCount(0);
    await edit.getByLabel('Titelbild').setInputFiles(PNG);
    await expect(edit.locator('.news-cover-preview img')).toBeVisible();
    await edit.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await expect(page.locator('.news-headline')).toHaveText('Schützenfest am Samstag, 14 Uhr');
    await expect(page.locator('.news-hero')).toBeVisible();

    // Ohne Anmeldung: lesen ja, schreiben nein
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    await page.locator('.tabbar').getByRole('button', { name: 'News' }).click();
    await expect(page.locator('.news-card').first()).toContainText('Schützenfest am Samstag, 14 Uhr');
    await expect(page.locator('.news-card').first().locator('.news-image')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Neuer Beitrag' })).toHaveCount(0);
    await page.locator('.news-card').first().click();
    await expect(page.locator('.news-content')).toContainText('Festplatz');
    await expect(page.getByRole('button', { name: 'Bearbeiten' })).toHaveCount(0);

    // Löschen
    await login(page, 'admin', ADMIN_PASSWORD);
    await page.goto('/app/#/news');
    await page.locator('.news-card', { hasText: 'Schützenfest am Samstag, 14 Uhr' }).click();
    await page.getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Beitrag gelöscht');
    await expect(page.locator('.news-card', { hasText: 'Schützenfest' })).toHaveCount(0);
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    section = await openNewsSettings();
    await section.getByLabel('Quelle').selectOption(before);
    await section.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
  }
});

test('Eigene Seiten (Issue #287): anlegen öffentlich und nur für Mitglieder, je Seite ein Punkt der Navigation, Gast sieht nur die öffentliche, löschen', async ({
  page,
}) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
  await form.getByLabel('Titel').fill('Anfahrt');
  await form.getByLabel('Für wen?').selectOption({ label: 'Alle, auch ohne Anmeldung' });
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Über die Brücke und dann links.');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  await form.getByLabel('Titel').fill('Uniform');
  await expect(form.getByLabel('Für wen?')).toHaveValue('members');
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Nur intern.');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  const row = (title: string) =>
    page.locator('.page-admin-list .row', { has: page.locator('.row-title', { hasText: new RegExp(`^${title}\\s*(nur Mitglieder)?$`) }) });
  await expect(row('Uniform')).toContainText('nur Mitglieder');
  await expect(row('Anfahrt')).not.toContainText('nur Mitglieder');
  await expect(row('Anfahrt')).toContainText('Zuletzt geändert');
  // Bearbeiten: Titel ändern
  await row('Anfahrt').getByRole('button', { name: 'Bearbeiten' }).click();
  const edit = page.locator('.page-admin-list form');
  await expect(edit.getByRole('textbox', { name: 'Text', exact: true })).toContainText('Über die Brücke');
  await edit.getByLabel('Titel').fill('Anfahrt und Parken');
  await edit.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await expect(row('Anfahrt und Parken')).toBeVisible();
  await shot(page, 'seiten-verwalten');

  try {
    // Neu laden ohne Anmeldung: nur die öffentliche Seite, als eigener Punkt der Leiste mit ihrem Titel
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    const tabbar = page.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Uniform' })).toHaveCount(0);
    await tabbar.getByRole('button', { name: 'Anfahrt und Parken' }).click();
    await expect(page).toHaveURL(/#\/seiten\/\d+$/);
    await expect(page.locator('.topbar-title')).toHaveText('Anfahrt und Parken');
    await expect(page.locator('.page-article')).toContainText('Über die Brücke und dann links.');
    await expect(tabbar.getByRole('button', { name: 'Anfahrt und Parken' })).toHaveAttribute('aria-current', 'page');
    await shot(page, 'seiten');

    // Mitglied (mit „Intern“): unten kein Platz mehr, beide Seiten vorne unter „Intern“
    await login(page, 'mitglied1');
    await tabbar.getByRole('button', { name: 'Intern' }).click();
    const intern = page.getByRole('navigation', { name: 'Intern' });
    await intern.getByRole('button', { name: 'Uniform', exact: true }).click();
    await expect(page.locator('.page-article')).toContainText('Nur intern.');
    await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
    // „‹ Intern“ steht über dem Inhalt, nicht darunter
    expect(
      await page.evaluate(() => {
        const back = document.querySelector('main.content .back');
        const article = document.querySelector('.page-article');
        return !!back && !!article && !!(back.compareDocumentPosition(article) & Node.DOCUMENT_POSITION_FOLLOWING);
      }),
    ).toBe(true);
    await page.getByRole('button', { name: '‹ Intern' }).click();
    await expect(intern.getByRole('button', { name: 'Anfahrt und Parken', exact: true })).toBeVisible();

    // Admin: in Einstellungen → Navigation hat jede Seite einen eigenen Platz
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    const card = page.locator('#einstellungen-navigation');
    await expect(card.getByLabel('Platz von Uniform')).toHaveValue('0');
    await expect(card.getByLabel('Platz von Anfahrt und Parken')).toHaveValue('0');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Seiten');
    for (const title of ['Anfahrt und Parken', 'Uniform']) {
      await row(title).getByRole('button', { name: 'Löschen' }).click();
      await askOk(page);
      await expect(page.locator('.toast')).toHaveText('Gelöscht');
      await expect(row(title)).toHaveCount(0);
    }
  }
});

test('Block einfügen: Fenster mit allen Blockarten, Zurück und Esc schließen es ohne Block', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
  // Eine neue Seite beginnt mit einem Textblock.
  const blocks = form.locator('.block-edit');
  await expect(blocks).toHaveCount(1);
  const open = form.getByRole('button', { name: '+ Block einfügen', exact: true });
  const dialog = page.getByRole('dialog', { name: 'Block einfügen' });
  await open.click();
  await expect(dialog.locator('.block-kind')).toHaveCount(15);
  // Nach Gruppen: eigene Bilder stehen neben Album und Dokument
  await expect(dialog.locator('.block-kind-group-title')).toHaveText([
    'Text und Medien',
    'Termine und Ablauf',
    'Personen und Zahlen',
    'Mitmachen und Links',
    'Gestaltung',
  ]);
  expect(
    await dialog
      .locator('.block-kind-group')
      .first()
      .locator('.block-kind')
      .evaluateAll((els) => els.map((e) => e.getAttribute('data-kind'))),
  ).toEqual(['text', 'image', 'album', 'document']);
  await expect(dialog.locator('.block-kind[data-kind="countdown"]')).toContainText('Zählt bis zu einem Datum');
  await shot(page, 'seiten-block-einfuegen');
  // „Zurück“ schließt nur das Fenster, die Seite bleibt
  const url = page.url();
  await page.goBack();
  await expect(dialog).toHaveCount(0);
  expect(page.url()).toBe(url);
  await open.click();
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(blocks).toHaveCount(1);
});

test('Eigene Seiten aus Blöcken: Countdown einfügen, Block nur für Mitglieder, Gast sieht Countdown ohne den Block', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
  await form.getByLabel('Titel').fill('Festprogramm');
  await form.getByLabel('Für wen?').selectOption({ label: 'Alle, auch ohne Anmeldung' });
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Herzlich willkommen.');
  // Countdown darunter, ein Jahr im Voraus
  await insertBlock(form, '+ Block darunter einfügen', 'countdown');
  const next = new Date();
  next.setFullYear(next.getFullYear() + 1);
  const date = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-${String(next.getDate()).padStart(2, '0')}`;
  await form.getByLabel('Überschrift (optional)').fill('Bis zum Fest');
  await form.locator('.block-countdown-fields input[type="date"]').first().fill(date);
  await form.getByLabel('Uhrzeit (optional)').fill('14:00');
  await expect(form.locator('.block-preview .block-countdown')).toContainText('Tage');
  await form.locator('.block-countdown-fields').scrollIntoViewIfNeeded();
  await shot(page, 'seiten-countdown-bearbeiten');
  // Am Ende ein Text nur für Mitglieder
  await insertBlock(form, '+ Block einfügen', 'text');
  await form.getByLabel('Zielgruppe des Blocks (Text)').last().selectOption('members');
  await form.getByRole('textbox', { name: 'Text', exact: true }).last().fill('Treffpunkt intern.');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  await shot(page, 'seiten-bloecke');
  const row = page.locator('.page-admin-list .row', { hasText: 'Festprogramm' });
  try {
    await page.context().clearCookies();
    await page.goto('/app/');
    await page.locator('.tabbar').getByRole('button', { name: 'Festprogramm' }).click();
    const article = page.locator('.page-article');
    await expect(article).toContainText('Herzlich willkommen.');
    await expect(article.locator('.block-countdown')).toContainText('Bis zum Fest');
    await expect(article.locator('.block-countdown-unit').first()).toHaveText(/^Tag/);
    await expect(article).not.toContainText('Treffpunkt intern.');
    await shot(page, 'seiten-countdown');

    await login(page, 'mitglied1');
    await page.goto('/app/#/seiten');
    await page.getByRole('button', { name: 'Festprogramm' }).first().click();
    await expect(page.locator('.page-article')).toContainText('Treffpunkt intern.');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Seiten');
    await row.getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
});

test('Eigene Seiten: Knopf mit Link und Nächste Termine, Gast sieht beide', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
  const title = `Mitmachen ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Für wen?').selectOption({ label: 'Alle, auch ohne Anmeldung' });
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Sei dabei.');
  await insertBlock(form, '+ Block darunter einfügen', 'button');
  await form.getByLabel('Beschriftung').fill('Zu den Terminen');
  await form.locator('.block-button-fields input[inputmode="url"]').fill('#/termine');
  await insertBlock(form, '+ Block einfügen', 'events');
  await form.getByLabel('Überschrift (optional)').fill('Demnächst');
  await form.getByLabel('Wie viele Termine').fill('2');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  const row = page.locator('.page-admin-list .row', { hasText: title });
  try {
    await page.context().clearCookies();
    await page.goto('/app/');
    await page.locator('.tabbar').getByRole('button', { name: title }).click();
    const article = page.locator('.page-article');
    await expect(article.getByRole('link', { name: 'Zu den Terminen' })).toHaveAttribute('href', '#/termine');
    await expect(article.locator('.block-events h3')).toHaveText('Demnächst');
    expect(await article.locator('.block-events-list li').count()).toBeLessThanOrEqual(2);
    await article.getByRole('link', { name: 'Zu den Terminen' }).click();
    await expect(page).toHaveURL(/#\/termine$/);
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Seiten');
    await row.getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
});

test('Eigene Seiten: Hinweis-Kasten, Trennlinie, Ablauf und Zahlen', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
  const title = `Hinweise ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
  await insertBlock(form, '+ Block darunter einfügen', 'notice');
  await form.getByLabel('Hinweis', { exact: true }).fill('Halle gesperrt.');
  await form.locator('.block-notice-fields select').selectOption('warning');
  await insertBlock(form, '+ Block einfügen', 'divider');
  await insertBlock(form, '+ Block einfügen', 'schedule');
  await form.getByLabel('Zeit 1').fill('14:00');
  await form.getByLabel('Programmpunkt 1').fill('Treffen');
  await form.getByRole('button', { name: '+ Programmpunkt' }).click();
  await form.getByLabel('Programmpunkt 2').fill('Umzug');
  await insertBlock(form, '+ Block einfügen', 'facts');
  await form.getByLabel('Wert 1').fill('1848');
  await form.getByLabel('Bezeichnung 1').fill('gegründet');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  const row = page.locator('.page-admin-list .row', { hasText: title });
  try {
    await page.goto('/app/#/seiten');
    await page.getByRole('button', { name: title }).first().click();
    const article = page.locator('.page-article');
    await expect(article.locator('.block-notice-warning')).toHaveText('Halle gesperrt.');
    await expect(article.locator('hr.block-divider')).toHaveCount(1);
    await expect(article.locator('.block-schedule-item')).toHaveText(['14:00Treffen', 'Umzug']);
    await expect(article.locator('.block-facts-list li')).toHaveText('1848gegründet');
  } finally {
    await adminMenu(page, 'Seiten');
    await row.getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
});

test('Eigene Seiten: Block Sponsoren zeigt die Sponsoren mit Link', async ({ page }) => {
  const name = `Getränke ${Date.now().toString(36)}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Sponsoren');
  const sponsorForm = page.locator('form', { has: page.getByRole('heading', { name: 'Neuer Sponsor' }) });
  await sponsorForm.getByLabel('Name').fill(name);
  await sponsorForm.getByLabel('Link (optional)').fill('https://getraenke.example/');
  await sponsorForm.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Sponsor angelegt');
  const title = `Dank ${Date.now().toString(36)}`;
  try {
    await adminMenu(page, 'Seiten');
    const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
    await form.getByLabel('Titel').fill(title);
    await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
    await insertBlock(form, '+ Block darunter einfügen', 'sponsors');
    await form.locator('.block-edit').last().getByLabel('Überschrift (optional)').fill('Mit Dank an');
    await form.getByRole('button', { name: 'Anlegen' }).click();
    await expect(page.locator('.toast')).toHaveText('Seite angelegt');
    const row = page.locator('.page-admin-list .row', { hasText: title });
    try {
      await page.goto('/app/#/seiten');
      await page.getByRole('button', { name: title }).first().click();
      const block = page.locator('.page-article .block-sponsors');
      await expect(block.locator('h3')).toHaveText('Mit Dank an');
      const link = block.locator('a', { hasText: name });
      await expect(link).toHaveAttribute('href', 'https://getraenke.example/');
      await expect(link).toHaveAttribute('rel', 'sponsored noopener noreferrer');
    } finally {
      await adminMenu(page, 'Seiten');
      await row.getByRole('button', { name: 'Löschen' }).click();
      await askOk(page);
      await expect(page.locator('.toast')).toHaveText('Gelöscht');
    }
  } finally {
    await adminMenu(page, 'Sponsoren');
    await page
      .locator('.row', { has: page.getByText(name, { exact: true }) })
      .getByRole('button', { name: 'Löschen' })
      .click();
    await askOk(page);
  }
});

test('Eigene Seiten: Karte zur Anfahrt öffnet den Ort in der Karten-App', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
  const title = `Anfahrt ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
  await insertBlock(form, '+ Block darunter einfügen', 'map');
  await form.locator('.block-map-fields input').nth(1).fill('Am Markt 1, 12345 Musterstadt');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  const row = page.locator('.page-admin-list .row', { hasText: title });
  try {
    await page.goto('/app/#/seiten');
    await page.getByRole('button', { name: title }).first().click();
    const block = page.locator('.page-article .block-map');
    await expect(block.locator('.block-map-place')).toHaveText('Am Markt 1, 12345 Musterstadt');
    // Welche Karten-App, hängt vom Gerät ab (wie bei Terminen); https-Links öffnen in einem neuen Tab
    const link = block.getByRole('link', { name: 'Karte' });
    await expect(link).toHaveAttribute(
      'href',
      /^https:\/\/(maps\.apple\.com\/\?q=|www\.google\.com\/maps\/search\/\?api=1&query=)Am%20Markt%201%2C%2012345%20Musterstadt$/,
    );
    await expect(link).toHaveAttribute('target', '_blank');
  } finally {
    await adminMenu(page, 'Seiten');
    await row.getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
});

test('Eigene Seiten: Block Bild lädt ein eigenes Bild hoch und zeigt es mit Bildunterschrift', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
  const title = `Bild ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
  await insertBlock(form, '+ Block darunter einfügen', 'image');
  const fields = form.locator('.block-image-fields');
  await fields.getByLabel('Bild', { exact: true }).setInputFiles(PNG);
  await expect(fields.locator('.block-image-preview')).toBeVisible();
  await fields.getByLabel('Bildunterschrift (optional)').fill('Unser Plakat');
  await fields.getByLabel('Beschreibung für Screenreader (optional)').fill('Plakat zum Fest');
  await fields.getByLabel('Größe').selectOption('small');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  const row = page.locator('.page-admin-list .row', { hasText: title });
  try {
    await page.goto('/app/#/seiten');
    await page.getByRole('button', { name: title }).first().click();
    const figure = page.locator('.page-article figure.block-image-small');
    await expect(figure.locator('figcaption')).toHaveText('Unser Plakat');
    const img = figure.getByRole('img', { name: 'Plakat zum Fest' });
    await expect(img).toBeVisible();
    await expect.poll(() => img.evaluate((el: HTMLImageElement) => el.complete && el.naturalWidth > 0)).toBe(true);
  } finally {
    await adminMenu(page, 'Seiten');
    await row.getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
  }
});

test('Abzeichen: PNG und SVG hochladen, Mitglied sieht sie in der Liste und in „Meins“, offline, ohne eigene Fläche im Dunkelmodus', async ({
  page,
}) => {
  // 64 × 32 Pixel, transparenter Hintergrund mit rotem Rechteck
  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAEAAAAAgCAYAAACinX6EAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAR0lEQVRo3u3SMQ0AIAxFwYKQ6sD/hA6MgIgODL0T0OS/NAIA6GpUD+zM+3PAOqe0YXb/AAEEEEAAAQQQQAABBBBAAAEAADp5dzgEIAd9ksQAAAAASUVORK5CYII=',
    'base64',
  );
  const svg = Buffer.from(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 20" onload="alert(1)"><script>alert(2)</script>' +
      '<path d="M2 18 L20 2 L38 18 Z" fill="#c8a400" stroke="#fff" stroke-width="2"/></svg>',
  );
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Dienstgrade');
  for (const [title, file] of [
    ['Gefreiter', { name: 'gefreiter.png', mimeType: 'image/png', buffer: png }],
    ['Unteroffizier', { name: 'uffz.svg', mimeType: 'image/svg+xml', buffer: svg }],
  ] as const) {
    const row = page.locator('.row', { has: page.getByText(title, { exact: true }) });
    const chooser = page.waitForEvent('filechooser');
    await row.getByRole('button', { name: 'Abzeichen hochladen' }).click();
    await (await chooser).setFiles(file);
    await expect(page.locator('.toast')).toHaveText('Abzeichen gespeichert');
    // Vorschau auf heller und dunkler Fläche nebeneinander
    await expect(row.locator('.badge-preview-light img')).toHaveAttribute('alt', title);
    await expect(row.locator('.badge-preview-dark img')).toHaveAttribute('alt', title);
    await expect(row.getByRole('button', { name: 'Ersetzen' })).toBeVisible();
    await expect(row.getByRole('button', { name: 'Entfernen' })).toBeVisible();
  }
  await shot(page, 'abzeichen-verwalten');
  // Das SVG hat im Browser eine PNG-Fassung für Benachrichtigungen bekommen.
  await expect(page.locator('.row', { has: page.getByText('Unteroffizier', { exact: true }) })).not.toContainText(
    'Ohne Bild in Benachrichtigungen',
  );
  // Beförderungen: Abzeichen beim aktuellen und beim nächsten Dienstgrad (Mitglied2: Gefreiter → Unteroffizier).
  await adminMenu(page, 'Beförderungen');
  const promo = page.locator('.promotions .row', { hasText: 'Mitglied2' });
  await expect(promo.locator('img[alt="Gefreiter"]')).toBeVisible();
  await expect(promo.locator('img[alt="Unteroffizier"]')).toBeVisible();
  await expect(promo).toContainText('„Unteroffizier“');

  await login(page, 'mitglied2');
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await meinsMenu(page, 'Dienstgrad');
  const loaded = (alt: string, scope: string) =>
    page.evaluate(
      ([a, s]) => {
        const img = document.querySelector<HTMLImageElement>(`${s} img[alt="${a}"]`);
        return !!img && img.complete && img.naturalWidth > 0;
      },
      [alt, scope],
    );
  const hero = page.locator('.rank-badge-hero img');
  await expect(hero).toHaveAttribute('alt', 'Gefreiter');
  await expect.poll(() => loaded('Gefreiter', '.rank-badge-hero')).toBe(true);
  await expect(page.locator('.rank-progress img')).toHaveAttribute('alt', 'Unteroffizier');
  await page.getByText('Alle Dienstgrade').click();
  await expect(page.locator('.rank-list img[alt="Gefreiter"]')).toBeVisible();
  await expect(page.locator('.rank-list img[alt="Unteroffizier"]')).toBeVisible();
  await expect.poll(() => loaded('Unteroffizier', '.rank-list')).toBe(true);
  await shot(page, 'abzeichen-meins');
  // Ausgeliefert wird das bereinigte SVG.
  const svgText = await page.evaluate(async () =>
    (await fetch(document.querySelector<HTMLImageElement>('.rank-list img[alt="Unteroffizier"]')!.src)).text(),
  );
  expect(svgText).toContain('<path');
  expect(svgText).not.toContain('script');
  expect(svgText).not.toContain('onload');

  // Dunkelmodus: keine eigene Fläche, kein Rahmen, kein Filter
  await page.emulateMedia({ colorScheme: 'dark' });
  const look = await hero.evaluate((img) => {
    const s = getComputedStyle(img);
    const p = getComputedStyle(img.parentElement!);
    return [s.backgroundColor, s.backgroundImage, s.borderTopWidth, s.filter, p.backgroundColor];
  });
  expect(look).toEqual(['rgba(0, 0, 0, 0)', 'none', '0px', 'none', 'rgba(0, 0, 0, 0)']);
  await shot(page, 'abzeichen-meins-dunkel');
  await page.emulateMedia({ colorScheme: 'light' });

  // Einmal geladen, auch offline da (versionierte Adressen, zuerst aus dem Speicher).
  await expect
    .poll(() =>
      page.evaluate(async () => {
        if (!(await caches.keys()).includes('kompanie-badges-v1')) return 0;
        return (await (await caches.open('kompanie-badges-v1')).keys()).length;
      }),
    )
    .toBeGreaterThanOrEqual(2);
  await page.context().setOffline(true);
  try {
    await page.reload();
    await expect(page.locator('.offline')).toBeVisible();
    await expect(hero).toHaveAttribute('alt', 'Gefreiter');
    await expect.poll(() => loaded('Gefreiter', '.rank-badge-hero')).toBe(true);
    await page.getByText('Alle Dienstgrade').click();
    await expect.poll(() => loaded('Unteroffizier', '.rank-list')).toBe(true);
  } finally {
    await page.context().setOffline(false);
  }
});

test('Anwesenheit: freie Liste, Status, Punkte aus dem Vorschlag, Mitglied sieht seine Anwesenheit', async ({ page }) => {
  const title = `Übung ${Date.now().toString(36)}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Anwesenheit');
  await page.locator('.free-event').getByLabel('Titel').fill(title);
  await page.getByRole('button', { name: 'Liste anlegen' }).click();
  await expect(page.locator('.attendance .field').first().locator('input')).toHaveValue(title);

  await page.getByRole('radio', { name: 'Mitglied2: anwesend' }).check();
  await expect(page.locator('.attendance-counts')).toContainText('1 anwesend');
  await page.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Anwesenheit gespeichert');

  await page.getByRole('button', { name: 'Punkte für 1 Anwesenden' }).click();
  await expect(page.getByLabel('Grund')).toHaveValue(title);
  await page.getByLabel('Punkte', { exact: true }).fill('2');
  await page.getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.attendance-list li', { hasText: 'Mitglied2' })).toContainText('Punkte gebucht');
  await expect(page.getByRole('button', { name: 'Punkte für 0 Anwesende' })).toBeDisabled();

  await login(page, 'mitglied2');
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await meinsMenu(page, 'Anwesenheit');
  await expect(page.locator('.my-attendance .row', { hasText: title })).toContainText('anwesend');
});

test('Anwesenheit: Terminarten der Liste eingeklappt, Häkchen erst auf Tipp', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return res.status;
      },
      [path, method, body] as const,
    );
  expect(await api('admin/event-kinds', 'PUT', { kinds: ['Versammlung', 'Arbeitsdienst'], hidden: [] })).toBe(200);
  let listId: number | null = null;
  try {
    await page.goto('/app/');
    await adminMenu(page, 'Anwesenheit');
    await page
      .locator('.free-event')
      .getByLabel('Titel')
      .fill(`Arten ${Date.now().toString(36)}`);
    await page.getByRole('button', { name: 'Liste anlegen' }).click();
    await expect(page).toHaveURL(/#\/verwaltung\/anwesenheit\/\d+$/);
    listId = Number(/(\d+)$/.exec(page.url())![1]);
    const checks = page.getByRole('group', { name: 'Terminarten' });
    const toggle = page.getByRole('button', { name: 'Terminarten' });
    // Eingeklappt: keine Häkchen, nur die gewählten Arten
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(checks).toHaveCount(0);
    await expect(page.locator('.event-kind-summary')).toHaveText('keine');
    await toggle.click();
    await checks.getByLabel('Versammlung').check();
    await expect(page.locator('.toast')).toHaveText('Terminarten gespeichert');
    await toggle.click();
    await expect(checks).toHaveCount(0);
    await expect(page.locator('.event-kind-summary')).toHaveText('Versammlung');
  } finally {
    if (listId !== null) await api(`attendance/${listId}`, 'DELETE');
    expect(await api('admin/event-kinds', 'PUT', { kinds: [], hidden: [] })).toBe(200);
  }
});

test('Anwesenheit offline: auf dem Gerät gespeichert, nach dem Neustart noch da, online von selbst übertragen', async ({ page }) => {
  const title = `Offline ${Date.now().toString(36)}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Anwesenheit');
  await page.locator('.free-event').getByLabel('Titel').fill(title);
  await page.getByRole('button', { name: 'Liste anlegen' }).click();
  // Erst die geöffnete Liste: Das Feld „Titel“ der Übersicht hat denselben Text, und solange die Liste nicht angelegt
  // ist, fragt die App vor dem Neuladen nach (nicht gespeicherte Eingabe).
  await expect(page).toHaveURL(/#\/verwaltung\/anwesenheit\/\d+$/);
  await expect(page.locator('.attendance .field').first().locator('input')).toHaveValue(title);
  const openList = async () => {
    await adminMenu(page, 'Anwesenheit');
    await page.locator('.attendance-lists li', { hasText: title }).click();
    await expect(page.locator('.attendance .field').first().locator('input')).toHaveValue(title);
  };
  // Erst ab dem nächsten Laden steuert der Service Worker die Seite und speichert die Liste für offline.
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  // Übersicht und Liste einmal online laden, damit sie auch offline da sind.
  await openList();

  await page.context().setOffline(true);
  try {
    await page.getByRole('radio', { name: 'Mitglied2: anwesend' }).check();
    await page.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toContainText('Auf diesem Gerät gespeichert');
    await expect(page.locator('.attendance-pending')).toContainText('bei 1 Person');
    await expect(page.getByRole('button', { name: 'Auf dem Gerät gespeichert' })).toBeDisabled();
    // Neustart der App ohne Netz: Die Auswahl ist noch da (vorher war sie weg).
    await page.reload();
    await expect(page.locator('.offline')).toBeVisible();
    await openList();
    await expect(page.getByRole('radio', { name: 'Mitglied2: anwesend' })).toBeChecked();
    await expect(page.locator('.attendance-pending')).toBeVisible();
    await page.locator('.attendance .back').click();
    await expect(page.locator('.attendance-lists li', { hasText: title })).toContainText('Noch nicht übertragen');
  } finally {
    await page.context().setOffline(false);
  }
  // Wieder online: Die App überträgt von selbst.
  await expect(page.locator('.toast')).toHaveText('Offline gespeicherte Anwesenheit übertragen');
  await expect(page.locator('.attendance-lists li', { hasText: title })).not.toContainText('Noch nicht übertragen');
  // Gegenprobe: Die Warteschlange ist leer, der Haken kommt also vom Server.
  await page.locator('.attendance-lists li', { hasText: title }).click();
  await expect(page.getByRole('radio', { name: 'Mitglied2: anwesend' })).toBeChecked();
  await expect(page.locator('.attendance-pending')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Gespeichert', exact: true })).toBeDisabled();
});

test('Dokumente: hochladen, Kategorien eingeklappt, PDF anzeigen, Sortierung gemerkt, offline erneut öffnen', async ({ page }) => {
  const id = Date.now().toString(36);
  const pdf = Buffer.from(
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
      '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n',
  );
  await login(page, 'admin', ADMIN_PASSWORD);
  await internMenu(page, 'Dokumente');
  await page.getByRole('button', { name: 'Dokumente verwalten' }).click();
  await page.getByLabel('Neue Kategorie').fill(`Satzungen ${id}`);
  await page.getByRole('button', { name: 'Kategorie hinzufügen' }).click();
  await expect(page.locator('.toast')).toHaveText('Kategorie angelegt');
  await page.getByLabel('Datei').setInputFiles({ name: 'satzung.pdf', mimeType: 'application/pdf', buffer: pdf });
  await expect(page.getByLabel('Titel')).toHaveValue('satzung');
  await page.getByLabel('Titel').fill(`Satzung ${id}`);
  await page.getByLabel('Kategorie', { exact: true }).selectOption({ label: `Satzungen ${id}` });
  await page.getByRole('button', { name: 'Hochladen' }).click();
  await expect(page.locator('.toast')).toHaveText(`„Satzung ${id}“ hochgeladen`);
  // PDF mit Text: Den liest der Browser beim Hochladen für die Suche aus (docText.ts).
  const words = `Beschluss zur Fahnenweihe ${id}`;
  const content = `BT /F1 12 Tf 20 100 Td (${words}) Tj ET`;
  const textPdf = Buffer.from(
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
      '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 200]/Resources<</Font<</F1 5 0 R>>>>/Contents 4 0 R>>endobj\n' +
      `4 0 obj<</Length ${content.length}>>stream\n${content}\nendstream endobj\n` +
      '5 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n',
  );
  await page.getByLabel('Datei').setInputFiles({ name: 'protokoll.pdf', mimeType: 'application/pdf', buffer: textPdf });
  await page.getByLabel('Titel').fill(`Protokoll ${id}`);
  await page.getByLabel('Kategorie', { exact: true }).selectOption({ label: `Satzungen ${id}` });
  await page.getByRole('button', { name: 'Hochladen' }).click();
  await expect(page.locator('.toast')).toHaveText(`„Protokoll ${id}“ hochgeladen`);

  await login(page, 'mitglied1');
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  await internMenu(page, 'Dokumente');
  const group = page.locator('.doc-group', { hasText: `Satzungen ${id}` });
  const doc = group.locator('.doc-card', { hasText: `Satzung ${id}` });
  await expect(group.getByRole('button', { name: `Satzungen ${id} (2)` })).toHaveAttribute('aria-expanded', 'false');
  await expect(doc).toBeHidden();
  await group.getByRole('button', { name: `Satzungen ${id} (2)` }).click();
  await doc.getByRole('button', { name: 'Öffnen' }).click();
  await expect(page.getByAltText(`Satzung ${id}, Seite 1 von 1`)).toBeVisible();
  await page.getByRole('button', { name: '‹ Alle Dokumente' }).click();
  await expect(doc).toBeVisible();
  await expect(doc).toContainText('Auch offline verfügbar');

  // Sortierung wird auf dem Gerät gemerkt (Standard: Stand neu → alt).
  await expect(page.getByLabel('Sortierung')).toHaveValue('date-desc');
  await page.getByLabel('Sortierung').selectOption('name-asc');
  await page.reload();
  await expect(page.getByLabel('Sortierung')).toHaveValue('name-asc');

  // Suche im Text der Datei, mit Ausschnitt und hervorgehobenem Wort (Tippfehler verziehen). Die Texte lädt die App
  // beim ersten Suchen; danach liegen sie auch offline vor.
  const search = page.getByLabel('In Dokumente suchen', { exact: true });
  const textHit = group.locator('.doc-card', { hasText: `Protokoll ${id}` });
  await search.fill(`fahnenwihe ${id}`);
  await expect(page.locator('.doc-search-count')).toHaveText('1 Treffer');
  await expect(textHit.locator('.doc-snippet mark')).toHaveText('Fahnenweihe');
  await expect(textHit.locator('.doc-snippet')).toHaveText(words);
  await shot(page, 'dokumente-suche-text');
  // Tipp auf die Fundstelle: Die PDF geht auf, die Fundstelle ist markiert (findInPdf.ts).
  await textHit.locator('.doc-snippet-open').click();
  await expect(page.locator('.pdf-find-count')).toHaveText('Fundstelle 1 von 1');
  await expect(page.locator('.pdf-hit-current')).toBeVisible();
  await expect(page.getByAltText(`Protokoll ${id}, Seite 1 von 1`)).toBeVisible();
  await shot(page, 'dokumente-fundstelle');
  await page.getByRole('button', { name: '‹ Alle Dokumente' }).click();
  await expect(search).toHaveValue(`fahnenwihe ${id}`);
  await search.fill('');

  await page.context().setOffline(true);
  try {
    await page.reload();
    await group.getByRole('button', { name: `Satzungen ${id} (2)` }).click();
    await doc.getByRole('button', { name: 'Öffnen' }).click();
    await expect(page.getByAltText(`Satzung ${id}, Seite 1 von 1`)).toBeVisible();

    // Suche (docSearch.ts) läuft auf dem Gerät, also auch offline: Treffer aufgeklappt, Tippfehler verziehen.
    await page.getByRole('button', { name: '‹ Alle Dokumente' }).click();
    await search.fill(`satzunk ${id}`);
    await expect(page.locator('.doc-search-count')).toHaveText('1 Treffer');
    await expect(doc).toBeVisible();
    await shot(page, 'dokumente-suche');
    // Text der Dateien auch offline (nach dem Neuladen aus dem Speicher des Service Workers)
    await search.fill(`fahnenwihe ${id}`);
    await expect(page.locator('.doc-search-count')).toHaveText('1 Treffer');
    await expect(textHit.locator('.doc-snippet mark')).toHaveText('Fahnenweihe');
    await expect(textHit.locator('.doc-snippet')).toHaveText(words);
    await search.fill(`Gartenfest ${id}`);
    await expect(page.locator('.doc-search-count')).toHaveText('Nichts gefunden.');
    await expect(group).toHaveCount(0);
    await search.fill('');
    await expect(page.locator('.doc-search-count')).toHaveCount(0);
    await expect(group).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }
});

test('Dokumente: Text älterer Dateien beim Öffnen der Verwaltung nachholen, ohne Text „Nicht durchsuchbar“', async ({ page }) => {
  const id = Date.now().toString(36);
  const content = `BT /F1 12 Tf 20 100 Td (Kassenbericht Schatzmeister${id}) Tj ET`;
  const pdf =
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
    '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 200]/Resources<</Font<</F1 5 0 R>>>>/Contents 4 0 R>>endobj\n' +
    `4 0 obj<</Length ${content.length}>>stream\n${content}\nendstream endobj\n` +
    '5 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n';
  // Kleinstes PNG (1×1 Pixel)
  const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
  await login(page, 'admin', ADMIN_PASSWORD);
  // Hochgeladen wie aus einer älteren Version: ohne Text
  await page.evaluate(
    async ({ id, pdf, png }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const headers = { [cfg.csrf.header]: cfg.csrf.token, 'Content-Type': 'application/json' };
      for (const [title, name, data] of [
        [`Bericht ${id}`, 'bericht.pdf', btoa(pdf)],
        [`Plakat ${id}`, 'plakat.png', png],
      ]) {
        await fetch(cfg.apiBase + 'documents', {
          method: 'POST',
          headers,
          credentials: 'same-origin',
          body: JSON.stringify({ title, date: '2026-01-01', file: { name, data } }),
        });
      }
    },
    { id, pdf, png },
  );
  await internMenu(page, 'Dokumente');
  await page.getByRole('button', { name: 'Dokumente verwalten' }).click();
  const poster = page.locator('.card.row', { hasText: `Plakat ${id}` });
  const report = page.locator('.card.row', { hasText: `Bericht ${id}` });
  const search = page.getByLabel('In Dokumente suchen', { exact: true });
  await search.fill(id);
  await expect(poster.locator('.badge', { hasText: 'Nicht durchsuchbar' })).toBeVisible();
  await expect(report.locator('.badge', { hasText: 'Nicht durchsuchbar' })).toHaveCount(0);
  await search.fill(`schatzmeister${id}`);
  await expect(report.locator('.doc-snippet mark')).toHaveText(`Schatzmeister${id}`);
  await expect(poster).toHaveCount(0);
});

test('Dokumente: Kategorien per Ziehen am Griff umsortieren, bleibt nach dem Neuladen', async ({ page }) => {
  const id = Date.now().toString(36);
  const names = ['A', 'B', 'C'].map((n) => `Ordner ${n} ${id}`);
  await login(page, 'admin', ADMIN_PASSWORD);
  await internMenu(page, 'Dokumente');
  await page.getByRole('button', { name: 'Dokumente verwalten' }).click();
  for (const name of names) {
    await page.getByLabel('Neue Kategorie').fill(name);
    await page.getByRole('button', { name: 'Kategorie hinzufügen' }).click();
    await expect(page.locator('.doc-categories .row', { hasText: name })).toBeVisible();
  }
  await expect(page.getByRole('button', { name: /nach oben/ })).toHaveCount(0);
  const order = async () => (await page.locator('.doc-categories .row-title').allTextContents()).filter((t) => t.includes(id));
  expect(await order()).toEqual(names);

  // C am Griff über A ziehen
  const handle = page.getByRole('button', { name: `${names[2]} verschieben (ziehen oder Pfeiltasten)` });
  // Liste knapp unter die Kopfleiste scrollen, damit alle drei Griffe im Bild sind
  await page.evaluate(() => window.scrollBy(0, document.querySelector('.doc-categories')!.getBoundingClientRect().top - 100));
  const from = (await handle.boundingBox())!;
  const to = (await page.locator('.doc-categories .row', { hasText: names[0] }).boundingBox())!;
  await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
  await page.mouse.down();
  await page.mouse.move(from.x + from.width / 2, to.y + 5, { steps: 10 });
  await page.mouse.up();
  await expect(page.locator('.toast')).toHaveText('Reihenfolge gespeichert');
  expect(await order()).toEqual([names[2], names[0], names[1]]);

  await page.reload();
  await expect(page.locator('.doc-categories .row', { hasText: names[1] })).toBeVisible();
  expect(await order()).toEqual([names[2], names[0], names[1]]);
});

test('Dokumente: Links in einer PDF lassen sich antippen (echte Links, Adressen im Text, Sprung zu einer Seite)', async ({ page }) => {
  const id = Date.now().toString(36);
  const content =
    'BT /F1 12 Tf 20 150 Td (Satzung online) Tj 0 -40 Td (Mehr unter www.example.org.) Tj 0 -40 Td (Weiter auf Seite 2) Tj ET';
  // Seite 1: Link auf eine Adresse über „Satzung online“, Sprung zu Seite 2 über „Weiter auf Seite 2“, eine javascript:-Adresse
  // (darf nicht anklickbar werden) und „www.example.org“ nur als Text.
  const pdf = Buffer.from(
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R 6 0 R]/Count 2>>endobj\n' +
      '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 200]/Resources<</Font<</F1 5 0 R>>>>/Contents 4 0 R' +
      '/Annots[7 0 R 8 0 R 9 0 R]>>endobj\n' +
      `4 0 obj<</Length ${content.length}>>stream\n${content}\nendstream endobj\n` +
      '5 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\n' +
      '6 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 200]>>endobj\n' +
      '7 0 obj<</Type/Annot/Subtype/Link/Rect[18 145 110 162]/Border[0 0 0]/A<</S/URI/URI(https://example.org/satzung)>>>>endobj\n' +
      '8 0 obj<</Type/Annot/Subtype/Link/Rect[18 65 130 82]/Border[0 0 0]/Dest[6 0 R/Fit]>>endobj\n' +
      '9 0 obj<</Type/Annot/Subtype/Link/Rect[200 10 280 30]/Border[0 0 0]/A<</S/URI/URI(javascript:alert\\(1\\))>>>>endobj\n' +
      'trailer<</Root 1 0 R>>\n%%EOF\n',
  );
  await login(page, 'admin', ADMIN_PASSWORD);
  await internMenu(page, 'Dokumente');
  await page.getByRole('button', { name: 'Dokumente verwalten' }).click();
  await page.getByLabel('Neue Kategorie').fill(`Links ${id}`);
  await page.getByRole('button', { name: 'Kategorie hinzufügen' }).click();
  await expect(page.locator('.toast')).toHaveText('Kategorie angelegt');
  await page.getByLabel('Datei').setInputFiles({ name: 'links.pdf', mimeType: 'application/pdf', buffer: pdf });
  await page.getByLabel('Titel').fill(`Links ${id}`);
  await page.getByLabel('Kategorie', { exact: true }).selectOption({ label: `Links ${id}` });
  await page.getByRole('button', { name: 'Hochladen' }).click();
  await expect(page.locator('.toast')).toHaveText(`„Links ${id}“ hochgeladen`);

  await login(page, 'mitglied1');
  await internMenu(page, 'Dokumente');
  const group = page.locator('.doc-group', { hasText: `Links ${id}` });
  await group.getByRole('button', { name: `Links ${id} (1)` }).click();
  await group
    .locator('.doc-card', { hasText: `Links ${id}` })
    .getByRole('button', { name: 'Öffnen' })
    .click();
  await expect(page.getByAltText(`Links ${id}, Seite 1 von 2`)).toBeVisible();

  // Echter Link der Datei und Adresse aus dem Text: öffnen außerhalb der App
  const fileLink = page.getByRole('link', { name: 'Link öffnen: https://example.org/satzung' });
  await expect(fileLink).toHaveAttribute('href', 'https://example.org/satzung');
  await expect(fileLink).toHaveAttribute('target', '_blank');
  await expect(fileLink).toHaveAttribute('rel', 'noopener noreferrer');
  await expect(page.getByRole('link', { name: 'Link öffnen: https://www.example.org/' })).toHaveAttribute(
    'href',
    'https://www.example.org/',
  );
  // Nur diese beiden: javascript: wird nicht anklickbar
  await expect(page.locator('a.pdf-link')).toHaveCount(2);
  // Die Fläche liegt über dem Text des Links (oberes Drittel der Seite, links)
  const pageBox = (await page.getByAltText(`Links ${id}, Seite 1 von 2`).boundingBox())!;
  const linkBox = (await fileLink.boundingBox())!;
  expect(linkBox.y - pageBox.y).toBeLessThan(pageBox.height / 3);
  expect(linkBox.x - pageBox.x).toBeLessThan(pageBox.width / 4);

  // Sprung innerhalb der PDF: rollt zu Seite 2, die Adresse der App bleibt
  const before = page.url();
  await page.getByRole('button', { name: 'Zu Seite 2' }).click();
  await expect(page.locator('[data-page-box="2"]')).toBeInViewport();
  expect(page.url()).toBe(before);
});

test('PDF: Seiten erst zeichnen, wenn sie ins Bild scrollen, als JPEG', async ({ page }) => {
  const id = Date.now().toString(36);
  // Zehn A4-Seiten mit je einer Zeile Text
  const objs = ['<</Type/Catalog/Pages 2 0 R>>', '', '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>'];
  const kids: number[] = [];
  for (let p = 1; p <= 10; p++) {
    const text = `BT /F1 24 Tf 72 720 Td (Seite ${p}) Tj ET`;
    objs.push(`<</Length ${text.length}>>stream\n${text}\nendstream`);
    objs.push(`<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Resources<</Font<</F1 3 0 R>>>>/Contents ${objs.length} 0 R>>`);
    kids.push(objs.length);
  }
  objs[1] = `<</Type/Pages/Kids[${kids.map((k) => `${k} 0 R`).join(' ')}]/Count 10>>`;
  const pdf = Buffer.from(
    `%PDF-1.4\n${objs.map((o, i) => `${i + 1} 0 obj${o}endobj\n`).join('')}trailer<</Root 1 0 R>>\n%%EOF\n`,
    'latin1',
  );
  // Bildformat der gezeichneten Seiten mitschreiben (Blob-Adressen lassen sich wegen der CSP nicht abrufen)
  await page.addInitScript(() => {
    const types: string[] = [];
    (window as unknown as { pdfImageTypes: string[] }).pdfImageTypes = types;
    // eslint-disable-next-line @typescript-eslint/unbound-method -- unten mit call() aufgerufen
    const toBlob = HTMLCanvasElement.prototype.toBlob;
    HTMLCanvasElement.prototype.toBlob = function (callback, type, quality) {
      types.push(String(type));
      return toBlob.call(this, callback, type, quality);
    };
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await internMenu(page, 'Dokumente');
  await page.getByRole('button', { name: 'Dokumente verwalten' }).click();
  await page.getByLabel('Datei').setInputFiles({ name: 'lang.pdf', mimeType: 'application/pdf', buffer: pdf });
  await page.getByLabel('Titel').fill(`Langes Dokument ${id}`);
  await page.getByRole('button', { name: 'Hochladen' }).click();
  await expect(page.locator('.toast')).toHaveText(`„Langes Dokument ${id}“ hochgeladen`);
  await page.getByRole('button', { name: '‹ Alle Dokumente' }).click();

  const doc = page.locator('.doc-card', { hasText: `Langes Dokument ${id}` });
  await expect(doc).toBeAttached();
  const toggle = page.locator('.doc-group', { has: doc }).locator('.fold-toggle');
  if ((await toggle.count()) > 0 && (await toggle.getAttribute('aria-expanded')) === 'false') await toggle.click();
  await doc.getByRole('button', { name: 'Öffnen' }).click();
  const first = page.getByAltText(`Langes Dokument ${id}, Seite 1 von 10`);
  await expect(first).toBeVisible();
  // Weit unten: noch nicht gezeichnet, nur der Platzhalter im Seitenverhältnis der Seite
  const last = page.getByRole('img', { name: `Langes Dokument ${id}, Seite 10 von 10 wird aufbereitet` });
  await expect(last).toBeAttached();
  const box = await last.boundingBox();
  expect(box && Math.abs(box.height / box.width - 842 / 595)).toBeLessThan(0.05);
  expect(await page.locator('img.pdf-page').count()).toBeLessThan(10);
  expect(new Set(await page.evaluate(() => (window as unknown as { pdfImageTypes: string[] }).pdfImageTypes))).toEqual(
    new Set(['image/jpeg']),
  );
  await last.scrollIntoViewIfNeeded();
  await expect(page.getByAltText(`Langes Dokument ${id}, Seite 10 von 10`)).toBeVisible();
});

test('Titel: anlegen und vergeben, Mitglied sieht ihn in „Meins“', async ({ page }) => {
  const title = `Ehrenmitglied ${Date.now().toString(36)}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Titel');
  await page.getByLabel('Bezeichnung').fill(title);
  await page.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.title-list .row', { hasText: title })).toContainText('nicht vergeben');

  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await page.locator('.member-titles-tile').click();
  await page.locator('.member-titles').getByLabel(title).check();
  await page.getByRole('button', { name: 'Titel speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Titel gespeichert');
  await page.getByRole('dialog').getByRole('button', { name: 'Schließen' }).click();
  await expect(page.locator('.member-titles-tile .badge-title')).toContainText(title);
  await page.getByRole('button', { name: 'Alle Mitglieder' }).click();
  await expect(page.locator('.row', { hasText: 'Mitglied2' }).locator('.badge-title')).toContainText(title);

  // Vergeben: nicht löschen, nur umbenennen oder deaktivieren.
  await adminMenu(page, 'Titel');
  const row = page.locator('.title-list .row', { hasText: title });
  await expect(row).toContainText('1× vergeben');
  await expect(row.getByRole('button', { name: 'Löschen' })).toHaveCount(0);

  await login(page, 'mitglied2');
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.my-titles')).toContainText(title);
  await shot(page, 'meins-titel');
});

test('Titel: Reihenfolge per Ziehen am Griff und mit Pfeiltasten, bleibt nach dem Neuladen', async ({ page }) => {
  const id = Date.now().toString(36);
  const names = ['A', 'B', 'C'].map((n) => `Reihe ${n} ${id}`);
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Titel');
  for (const name of names) {
    await page.getByLabel('Bezeichnung').fill(name);
    await page.getByRole('button', { name: 'Anlegen' }).click();
    await expect(page.locator('.title-list .row', { hasText: name })).toBeVisible();
  }
  await expect(page.getByRole('button', { name: /nach oben/ })).toHaveCount(0);
  const order = async () => (await page.locator('.title-list .row-title').allTextContents()).filter((t) => t.includes(id));
  expect(await order()).toEqual(names);

  const saves = countOrderSaves(page, 'titles/order');
  // C am Griff über A ziehen
  const handle = page.getByRole('button', { name: `${names[2]} verschieben (ziehen oder Pfeiltasten)` });
  const from = (await handle.boundingBox())!;
  const to = (await page.locator('.title-list .row', { hasText: names[0] }).boundingBox())!;
  await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
  await page.mouse.down();
  await page.mouse.move(from.x + from.width / 2, to.y + 5, { steps: 10 });
  await page.mouse.up();
  await expect.poll(order).toEqual([names[2], names[0], names[1]]);

  // A mit Pfeil hoch vor C, gleich danach, während das Ziehen noch gespeichert wird; der Griff behält den Fokus
  const handleA = page.getByRole('button', { name: `${names[0]} verschieben (ziehen oder Pfeiltasten)` });
  await handleA.focus();
  await page.keyboard.press('ArrowUp');
  await expect.poll(order).toEqual([names[0], names[2], names[1]]);
  await expect(handleA).toBeFocused();

  // Beide Züge gespeichert (das Speichern läuft im Hintergrund), dann neu laden
  await expect.poll(saves).toBe(2);
  await page.reload();
  await expect(page.locator('.title-list .row', { hasText: names[1] })).toBeVisible();
  expect(await order()).toEqual([names[0], names[2], names[1]]);
});

test('Titel: beim Ziehen an den unteren Rand scrollt die Seite mit', async ({ page }) => {
  const id = Date.now().toString(36);
  const names = Array.from({ length: 8 }, (_, i) => `Lang ${i + 1} ${id}`);
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Titel');
  for (const name of names) {
    await page.getByLabel('Bezeichnung').fill(name);
    await page.getByRole('button', { name: 'Anlegen' }).click();
    await expect(page.locator('.title-list .row', { hasText: name })).toBeVisible();
  }
  const order = async () => (await page.locator('.title-list .row-title').allTextContents()).filter((t) => t.includes(id));

  // Ersten Titel knapp unter die Kopfleiste holen; der letzte liegt dann weit außerhalb des Bildes
  const first = page.locator('.title-list .row', { hasText: names[0] });
  await first.evaluate((el) => window.scrollBy(0, el.getBoundingClientRect().top - 120));
  const scrolled = await page.evaluate(() => window.scrollY);
  const handle = (await first.getByRole('button', { name: /verschieben/ }).boundingBox())!;
  const tabbar = (await page.locator('.tabbar').boundingBox())!;
  const saves = countOrderSaves(page, 'titles/order');
  await page.mouse.move(handle.x + handle.width / 2, handle.y + handle.height / 2);
  await page.mouse.down();
  // Knapp über der Tab-Leiste halten, bis die Seite unten angekommen ist
  await page.mouse.move(handle.x + handle.width / 2, tabbar.y - 10, { steps: 10 });
  await expect
    .poll(() => page.evaluate(() => Math.ceil(window.scrollY + window.innerHeight) >= document.documentElement.scrollHeight - 2), {
      timeout: 10_000,
    })
    .toBe(true);
  expect(await page.evaluate(() => window.scrollY)).toBeGreaterThan(scrolled);
  await page.mouse.up();
  await expect.poll(order).toEqual([...names.slice(1), names[0]]);

  await expect.poll(saves).toBe(1);
  await page.reload();
  await expect(page.locator('.title-list .row', { hasText: names[0] })).toBeVisible();
  expect(await order()).toEqual([...names.slice(1), names[0]]);
});

/** Karte einer Nachricht über ihre Kennung (beim Bearbeiten steht der Titel in einem Feld, nicht mehr als Text). */
async function boardCard(page: Page, title: string): Promise<Locator> {
  const id = await page.locator('.board-card', { hasText: title }).first().getAttribute('data-focus-id');
  return page.locator(`.board-card[data-focus-id="${id}"]`);
}

/**
 * Geänderte Nachricht speichern und warten, bis der Server die Änderung bestätigt hat. Nur auf den Hinweis „Nachricht
 * geändert“ zu warten reicht nicht: Der von der vorigen Änderung steht evtl. noch da (3,5 s, gleicher Text), und ein
 * anderes Gerät, das gleich danach lädt, bekäme sonst noch den Stand davor.
 */
async function saveBoardCard(page: Page, card: Locator) {
  const saved = page.waitForResponse((r) => r.request().method() === 'PATCH' && decodeURIComponent(r.url()).includes('/board/'));
  await card.getByRole('button', { name: 'Speichern' }).click();
  expect((await saved).ok()).toBe(true);
  await expect(page.locator('.toast')).toHaveText('Nachricht geändert');
}

/** Neue Nachricht am Brett schreiben (Titel, Text im Editor) und veröffentlichen; der Bestätigungsdialog wird angenommen. */
async function postBoard(page: Page, title: string, text: string) {
  const form = page.locator('.board-form');
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Text der Nachricht').fill(text);
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(page.locator('.board-card', { hasText: title })).toBeVisible();
}

test('Schwarzes Brett: Banner mit Titel auf allen Seiten, ausblenden, „+1 weitere“, Änderung zeigt es wieder, abgelaufen weg', async ({
  page,
  browser,
}) => {
  const id = Date.now().toString(36);
  const first = `Heute kein Training ${id}`;
  const second = `Treffpunkt Schützenhaus ${id}`;
  // Admin schreibt (Recht post_board) über „Verwaltung“ → „Schwarzes Brett“; die Verwaltung bleibt markiert.
  const admin = await quietPage(browser);
  const dialogs: string[] = [];
  autoAsk(admin, dialogs);
  await login(admin, 'admin', ADMIN_PASSWORD);
  await openKonto(admin);
  await expect(admin.getByRole('button', { name: 'Nachricht schreiben' })).toHaveCount(0);
  await adminMenu(admin, 'Schwarzes Brett');
  await expect(admin.locator('.tabbar button.active')).toHaveText(MANAGER);
  await expect(admin.locator('.topbar-title')).toHaveText('Schwarzes Brett');
  const form = admin.locator('.board-form');
  await form.getByLabel('Titel').fill(first);
  // Formatierter Text: „Halle gesperrt.“ fett über die Werkzeugleiste
  const editor = form.getByLabel('Text der Nachricht');
  await editor.click();
  await admin.keyboard.type('Die ');
  await form.getByRole('button', { name: 'Fett' }).click();
  await admin.keyboard.type('Halle ist gesperrt.');
  await expect(form.getByRole('button', { name: 'Fett' })).toHaveAttribute('aria-pressed', 'true');
  await expect(form).toContainText('sofort eine Benachrichtigung mit dem Titel');
  // Sichtbar bis: vorbelegt mit jetzt + 24 Stunden (Ortszeit)
  await expect(form.getByLabel('Sichtbar bis')).toHaveValue(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/);
  // Haken „Benachrichtigung senden“: standardmäßig an, abwählbar; „E-Mail senden“ ohne eingerichteten Mailversand aus
  await expect(form.getByLabel('Benachrichtigung senden')).toBeChecked();
  await form.getByLabel('Benachrichtigung senden').uncheck();
  await expect(form).toContainText('Ohne Benachrichtigung');
  await form.getByLabel('Benachrichtigung senden').check();
  await expect(form.getByLabel(/E-Mail senden/)).toBeDisabled();
  await expect(form).toContainText('Einstellungen → E-Mail');
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(admin.locator('.toast')).toHaveText('Nachricht veröffentlicht');
  // Die Bestätigung nennt Titel, Ende und Versandwege.
  expect(dialogs.at(-1)).toContain(`„${first}“`);
  expect(dialogs.at(-1)).toMatch(/Sichtbar bis: .+ Uhr/);
  expect(dialogs.at(-1)).toContain('E-Mail: keine');
  const card = admin.locator('.board-card', { hasText: first });
  await expect(card.locator('.board-text strong, .board-text b')).toHaveText('Halle ist gesperrt.');

  // Mitglied: Banner oben auf jeder Seite, nur mit dem Titel.
  await login(page, 'mitglied1');
  const banner = page.locator('.board-banner');
  await expect(banner).toContainText(first);
  await expect(banner).not.toContainText('Halle ist gesperrt.');
  // Kompakt (Issue #347): nur der Titel, ohne Verfasser und Uhrzeit
  await expect(banner).not.toContainText(/admin ·/i);
  const tabs = page.locator('.tabbar button');
  for (let i = 0; i < (await tabs.count()); i++) {
    await tabs.nth(i).click();
    await expect(banner).toContainText(first);
  }
  await openKonto(page);
  await expect(banner).toContainText(first);
  await expect(page.getByRole('button', { name: 'Nachricht schreiben' })).toHaveCount(0);
  await shot(page, '33-schwarzes-brett');

  // Zweite Nachricht: die neueste oben, „+1 weitere“ klappt die erste auf.
  await postBoard(admin, second, 'Wir treffen uns am Schützenhaus.');
  await page.reload();
  await expect(banner.locator('.board-entry')).toHaveCount(1);
  await expect(banner.locator('.board-entry')).toContainText(second);
  await banner.getByRole('button', { name: '+1 weitere' }).click();
  await expect(banner.locator('.board-entry')).toHaveCount(2);
  await expect(banner.locator('.board-entry').nth(1)).toContainText(first);

  // „×“ blendet sie auf diesem Gerät dauerhaft aus.
  await banner.locator('.board-entry', { hasText: first }).getByRole('button', { name: 'Nachricht ausblenden' }).click();
  await expect(banner.locator('.board-entry')).toHaveCount(1);
  await expect(banner.getByRole('button', { name: /weitere/ })).toHaveCount(0);
  await page.reload();
  await expect(banner).toContainText(second);
  await expect(banner).not.toContainText(first);
  // Ein Klick auf den Titel öffnet die vollständige Nachricht am Brett; dort bleibt die ausgeblendete sichtbar.
  await banner.getByRole('button', { name: second }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Schwarzes Brett');
  await expect(page.locator('.board-card', { hasText: second })).toContainText('Wir treffen uns am Schützenhaus.');
  await expect(page.locator('.board-card', { hasText: first })).toContainText('Halle ist gesperrt.');
  await expect(page.locator('.board-form')).toHaveCount(0);
  // Mitglieder sehen weder Verlauf noch, wer geändert hat.
  await expect(page.getByRole('button', { name: 'Verlauf' })).toHaveCount(0);

  // Nur das Enddatum geändert: ausgeblendet bleibt ausgeblendet.
  const firstCard = await boardCard(admin, first);
  await firstCard.getByRole('button', { name: 'Bearbeiten' }).click();
  const until = await firstCard.getByLabel('Sichtbar bis').inputValue();
  const later = new Date(new Date(until).getTime() + 2 * 3600 * 1000);
  const pad = (n: number) => String(n).padStart(2, '0');
  await firstCard
    .getByLabel('Sichtbar bis')
    .fill(
      `${later.getFullYear()}-${pad(later.getMonth() + 1)}-${pad(later.getDate())}T${pad(later.getHours())}:${pad(later.getMinutes())}`,
    );
  await saveBoardCard(admin, firstCard);
  await expect(admin.locator('.board-card', { hasText: first }).locator('.board-last-edit')).toContainText(/Zuletzt geändert von admin/i);
  await page.goto('/app/#/termine');
  await page.reload();
  await expect(banner).toContainText(second);
  await expect(banner.getByRole('button', { name: /weitere/ })).toHaveCount(0);

  // Titel geändert: Die ausgeblendete Nachricht erscheint wieder (ohne neue Benachrichtigung).
  const card2 = await boardCard(admin, first);
  await card2.getByRole('button', { name: 'Bearbeiten' }).click();
  await card2.getByLabel('Titel').fill(`${first} – fällt aus`);
  await saveBoardCard(admin, card2);
  // Nach dem Neuladen kommt zuerst der gespeicherte Stand (Issue #108), die geänderte Fassung folgt, sobald das Netz
  // antwortet: Dann ist die ausgeblendete Nachricht wieder da („+1 weitere“).
  await page.goto('/app/#/termine');
  await page.reload();
  await expect(banner.getByRole('button', { name: '+1 weitere' })).toBeVisible();
  await expect(banner.locator('.board-entry')).toHaveCount(1);
  await banner.getByRole('button', { name: '+1 weitere' }).click();
  await expect(banner).toContainText(`${first} – fällt aus`);

  // Alle ausgeblendet: Eine schmale Zeile führt weiter zum Brett, auch nach dem Neuladen.
  for (const text of [first, second]) {
    await banner.locator('.board-entry', { hasText: text }).getByRole('button', { name: 'Nachricht ausblenden' }).click();
  }
  await expect(banner.locator('.board-entry')).toHaveCount(0);
  await expect(banner).toContainText('Schwarzes Brett · 2 ausgeblendet');
  await page.reload();
  await expect(banner).toContainText('2 ausgeblendet');
  await banner.getByRole('button', { name: 'Brett öffnen' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Schwarzes Brett');
  for (const text of [first, second]) await expect(page.locator('.board-card', { hasText: text })).toBeVisible();
  await page.goto('/app/#/termine');

  // Nach dem Ende blendet die App sie selbst aus (Uhr des Browsers vorgestellt).
  await page.clock.install({ time: new Date(Date.now() + 27 * 3600 * 1000) });
  await page.reload();
  await expect(page.locator('.topbar-title')).toHaveText('Termine');
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await expect(banner).toHaveCount(0);

  // Aufräumen: vorzeitig löschen.
  for (const text of [second, first]) {
    await admin.locator('.board-card', { hasText: text }).getByRole('button', { name: 'Löschen' }).click();
    await expect(admin.locator('.board-card', { hasText: text })).toHaveCount(0);
  }
  await expect(admin.getByText('Zurzeit gibt es keine Nachrichten.')).toBeVisible();
  await admin.close();
});

test('Schwarzes Brett: öffentliche Nachricht auch ohne Anmeldung, interne nicht', async ({ page, browser }) => {
  const id = Date.now().toString(36);
  const open = `Tag der offenen Tür ${id}`;
  const intern = `Nur intern ${id}`;
  const admin = await quietPage(browser);
  const dialogs: string[] = [];
  autoAsk(admin, dialogs);
  await login(admin, 'admin', ADMIN_PASSWORD);
  await admin.goto('/app/#/brett');
  const form = admin.locator('.board-form');
  await expect(form.getByLabel('Sichtbar für')).toHaveValue('members');
  await postBoard(admin, intern, 'Nur für Mitglieder');
  await form.getByLabel('Titel').fill(open);
  await form.getByLabel('Text der Nachricht').fill('Alle sind eingeladen.');
  await form.getByLabel('Sichtbar für').selectOption('public');
  await expect(form).toContainText('auch ohne Anmeldung');
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(admin.locator('.board-card', { hasText: open })).toBeVisible();
  expect(dialogs.at(-1)).toContain('Sichtbar für: alle, auch ohne Anmeldung');
  await expect(admin.locator('.board-card', { hasText: open }).locator('.board-public')).toHaveText('öffentlich');
  await expect(admin.locator('.board-card', { hasText: intern }).locator('.board-public')).toHaveCount(0);

  // Ohne Anmeldung: Banner und Seite nur mit der öffentlichen Nachricht.
  await page.goto('/app/#/termine');
  const banner = page.locator('.board-banner');
  await expect(banner).toContainText(open);
  await expect(banner).not.toContainText(intern);
  await banner.getByRole('button', { name: open }).click();
  await expect(page.locator('.board-card', { hasText: open })).toContainText('Alle sind eingeladen.');
  await expect(page.locator('.board-card', { hasText: intern })).toHaveCount(0);
  await expect(page.locator('.board-form')).toHaveCount(0);
  await expect(page.getByText('Interne Nachrichten siehst du nach der Anmeldung.')).toBeVisible();

  // Wieder intern gestellt: ohne Anmeldung weg.
  const card = await boardCard(admin, open);
  await card.getByRole('button', { name: 'Bearbeiten' }).click();
  await card.getByLabel('Sichtbar für').selectOption('members');
  await saveBoardCard(admin, card);
  await page.reload();
  await expect(page.getByText('Zurzeit gibt es keine öffentlichen Nachrichten.')).toBeVisible();

  for (const text of [open, intern]) {
    await admin.locator('.board-card', { hasText: text }).getByRole('button', { name: 'Löschen' }).click();
    await expect(admin.locator('.board-card', { hasText: text })).toHaveCount(0);
  }
  await admin.close();
});

test('Schwarzes Brett aus Blöcken: Countdown und Text nur für Mitglieder, ohne Anmeldung nur der Countdown', async ({ page, browser }) => {
  const id = Date.now().toString(36);
  const title = `Festbeginn ${id}`;
  const admin = await quietPage(browser);
  autoAsk(admin);
  await login(admin, 'admin', ADMIN_PASSWORD);
  await admin.goto('/app/#/brett');
  const form = admin.locator('.board-form');
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Text der Nachricht').fill('Alle sind eingeladen.');
  await insertBlock(form, '+ Block darunter einfügen', 'countdown');
  const next = new Date();
  next.setFullYear(next.getFullYear() + 1);
  const date = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-${String(next.getDate()).padStart(2, '0')}`;
  await form.getByLabel('Überschrift (optional)').fill('Bis zum Fest');
  await form.locator('.block-countdown-fields input[type="date"]').first().fill(date);
  await insertBlock(form, '+ Block einfügen', 'text');
  await form.getByLabel('Zielgruppe des Blocks (Text)').last().selectOption('members');
  await form.getByLabel('Text der Nachricht').last().fill('Treffpunkt intern.');
  await form.locator('.board-audience').selectOption('public');
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  const card = admin.locator('.board-card', { hasText: title });
  await expect(card.locator('.block-countdown')).toContainText('Bis zum Fest');
  await expect(card).toContainText('Treffpunkt intern.');
  await expect(card.locator('.block-badge')).toHaveText('nur Mitglieder');

  await page.goto('/app/#/brett');
  const pub = page.locator('.board-card', { hasText: title });
  await expect(pub).toContainText('Alle sind eingeladen.');
  await expect(pub.locator('.block-countdown-unit').first()).toHaveText(/^Tag/);
  await expect(pub).not.toContainText('Treffpunkt intern.');

  await card.getByRole('button', { name: 'Löschen' }).click();
  await expect(card).toHaveCount(0);
  await admin.close();
});

test('Schwarzes Brett: Nachricht nur für ausgewählte Personen (Einzeln)', async ({ page }) => {
  const title = `Nur für dich ${Date.now().toString(36)}`;
  const dialogs: string[] = [];
  autoAsk(page, dialogs);
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/brett');
  const form = page.locator('.board-form');
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Text der Nachricht').fill('Persönliche Nachricht.');
  await form.getByLabel('Sichtbar für').selectOption('person');
  const picker = form.locator('.board-targets-person');
  await expect(picker).toBeVisible();
  // Ohne Auswahl: Hinweis statt Veröffentlichen
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(form.locator('.form-error')).toHaveText('Bitte mindestens eine Person auswählen.');
  const first = picker.locator('label.toggle').first();
  const name = (await first.innerText()).trim();
  await first.getByRole('checkbox').check();
  await expect(picker.locator('legend')).toContainText('1 ausgewählt');
  const posted = page.waitForResponse((r) => r.request().method() === 'POST' && /\/board(\b(?!\/)|$)/.test(decodeURIComponent(r.url())));
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  expect((await posted).status()).toBe(201);
  expect(dialogs.at(-1)).toContain(`Sichtbar für: nur ${name}`);
  const card = page.locator('.board-card', { hasText: title });
  await expect(card.locator('.board-audience-person')).toHaveText(`nur für ${name}`);

  // Aufräumen
  await card.getByRole('button', { name: 'Löschen' }).click();
  await expect(page.locator('.board-card', { hasText: title })).toHaveCount(0);
});

test('Schwarzes Brett: Lesebestätigung (gelesen beim Ansehen, Namen für den Verfasser) und Erinnerung nach Stunden', async ({
  page,
  browser,
}) => {
  const title = `Bitte lesen ${Date.now().toString(36)}`;
  const dialogs: string[] = [];
  autoAsk(page, dialogs);
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/brett');
  const form = page.locator('.board-form');
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Text der Nachricht').fill('Heute Abend Treffen.');
  // Standard: 24 Stunden sichtbar, also nur Stunden zur Auswahl
  await expect(form.locator('.board-reminder option', { hasText: 'nach 1 Tag' })).toHaveCount(0);
  await form.locator('.board-reminder').selectOption({ label: 'nach 2 Stunden' });
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  const card = page.locator('.board-card', { hasText: title });
  await expect(card).toBeVisible();
  expect(dialogs.at(-1)).toContain('Erinnerung: nach 2 Stunden');
  await expect(card.locator('.board-reminder-status')).toContainText('an alle, die noch nicht gelesen haben');
  const toggle = card.locator('.board-reads-toggle');
  await expect(toggle).toHaveText(/^Gelesen von 0 von \d+$/);

  // Ein Mitglied sieht die Nachricht ganz: gelesen
  const member = await quietPage(browser);
  await login(member, 'mitglied1');
  const read = member.waitForResponse((r) => decodeURIComponent(r.url()).includes('/board/read') && r.request().method() === 'POST');
  await member.goto('/app/#/brett');
  await expect(member.locator('.board-card', { hasText: title })).toBeVisible();
  expect((await read).status()).toBe(200);
  await expect(member.locator('.board-card', { hasText: title }).locator('.board-reads-toggle')).toHaveCount(0);
  await member.close();

  await page.reload();
  await expect(toggle).toHaveText(/^Gelesen von 1 von \d+$/);
  await toggle.click();
  await expect(card.locator('.board-readers-read li')).toHaveCount(1);

  // Aufräumen
  await card.getByRole('button', { name: 'Löschen' }).click();
  await expect(page.locator('.board-card', { hasText: title })).toHaveCount(0);
});

test('Schwarzes Brett: Verlauf mit vorher/nachher, gelöschte Nachrichten mit Konto und Zeitpunkt', async ({ page }) => {
  autoAsk(page);
  const title = `Verlauf ${Date.now().toString(36)}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/brett');
  await postBoard(page, title, 'Erste Fassung');
  const card = await boardCard(page, title);
  await card.getByRole('button', { name: 'Bearbeiten' }).click();
  await card.getByLabel('Text der Nachricht').fill('Zweite Fassung');
  await card.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Nachricht geändert');
  const edited = page.locator('.board-card', { hasText: title });
  // Nach dem Speichern lädt die App das Brett neu und baut die Karte neu auf (neues updated_at): erst danach klicken.
  await expect(edited.locator('.board-text')).toContainText('Zweite Fassung');
  await edited.getByRole('button', { name: 'Verlauf' }).click();
  const history = edited.locator('.board-history');
  await expect(history.locator('.board-revision')).toHaveCount(2);
  await expect(history.locator('.board-revision').nth(0)).toContainText(/admin: erstellt/i);
  await expect(history.locator('.board-revision').nth(1)).toContainText(/admin: Inhalt geändert/i);
  await expect(history.locator('.board-before')).toContainText('Erste Fassung');
  await expect(history.locator('.board-after')).toContainText('Zweite Fassung');
  await shot(page, '33b-brett-verlauf');

  await edited.getByRole('button', { name: 'Löschen' }).click();
  await expect(page.locator('.board-card', { hasText: title })).toHaveCount(0);
  await page.getByRole('button', { name: /Verlauf: abgelaufene und gelöschte Nachrichten/ }).click();
  const ended = page.locator('.board-ended-card', { hasText: title });
  await expect(ended).toContainText(/gelöscht von admin/i);
  await ended.getByRole('button', { name: 'Verlauf' }).click();
  await expect(ended.locator('.board-revision').last()).toContainText(/admin: gelöscht/i);
});

test('Schwarzes Brett: Signatur einrichten (Sprung ins Konto, Entwurf bleibt), einfügen, Änderung wirkt nicht auf die Nachricht', async ({
  page,
}) => {
  autoAsk(page);
  const id = Date.now().toString(36);
  await login(page, 'admin', ADMIN_PASSWORD);
  // Ausgangslage: keine Signatur
  await openKonto(page);
  await kontoBereich(page, 'Signatur');
  const signatureCard = page.locator('.signature-card');
  // Erst wenn die Signatur geladen ist, steht fest, ob es eine gibt (sonst bliebe eine aus einem früheren Lauf stehen).
  await expect(
    signatureCard.getByRole('button', { name: 'Löschen' }).or(signatureCard.getByRole('button', { name: 'Signatur einrichten' })),
  ).toBeVisible();
  if (await signatureCard.getByRole('button', { name: 'Löschen' }).count()) {
    await signatureCard.getByRole('button', { name: 'Löschen' }).click();
    await expect(signatureCard.getByRole('button', { name: 'Signatur einrichten' })).toBeVisible();
  }
  await page.goto('/app/#/brett');
  const form = page.locator('.board-form');
  await form.getByLabel('Titel').fill(`Mit Signatur ${id}`);
  await form.getByLabel('Text der Nachricht').fill('Bitte pünktlich sein.');
  // Ohne Signatur führt der Knopf direkt zur Einrichtung im Konto.
  await form.getByRole('button', { name: 'Noch keine Signatur – jetzt einrichten' }).click();
  await expect(page.locator('.signature-card')).toBeVisible();
  await page.locator('.signature-card').getByLabel('Signatur').fill(`Gruß, der Vorstand ${id}`);
  // Bild in der Signatur: hochgeladen über den Bildspeicher der App, im Editor gleich sichtbar
  const uploaded = page.waitForResponse((r) => r.request().method() === 'POST' && decodeURIComponent(r.url()).includes('/rich-images'));
  await page.locator('.signature-card input[type=file]').setInputFiles(PNG);
  expect((await uploaded).status()).toBe(201);
  await expect(page.locator('.signature-card .rich-editor-content img[data-image]')).toHaveCount(1);
  await page.locator('.signature-card').getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Signatur gespeichert');
  await expect(page.locator('.signature-preview')).toContainText(`Gruß, der Vorstand ${id}`);
  const previewImage = page.locator('.signature-preview img');
  await expect(previewImage).toHaveCount(1);
  await expect.poll(() => previewImage.evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
  const signatureImage = await previewImage.getAttribute('data-image');
  await shot(page, '33c-signatur');
  // Zurück zum Brett: Der Entwurf ist noch da.
  await page
    .locator('.signature-card')
    .getByRole('button', { name: /Zurück zur Nachricht/ })
    .click();
  await expect(form.getByLabel('Titel')).toHaveValue(`Mit Signatur ${id}`);
  await expect(form.getByLabel('Text der Nachricht')).toContainText('Bitte pünktlich sein.');
  await form.getByRole('button', { name: 'Signatur einfügen' }).click();
  await expect(form.getByLabel('Text der Nachricht')).toContainText(`Gruß, der Vorstand ${id}`);
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  const card = page.locator('.board-card', { hasText: `Mit Signatur ${id}` });
  await expect(card).toContainText(`Gruß, der Vorstand ${id}`);
  // Das Bild der Signatur wurde für die Nachricht kopiert (eigene Kennung) und lädt.
  const messageImage = card.locator('.board-text img');
  await expect.poll(() => messageImage.evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
  expect(await messageImage.getAttribute('data-image')).not.toBe(signatureImage);

  // Signatur ändern: die Nachricht bleibt, wie sie ist.
  await openKonto(page);
  await kontoBereich(page, 'Signatur');
  await page.locator('.signature-card').getByRole('button', { name: 'Ändern' }).click();
  await page.locator('.signature-card').getByLabel('Signatur').fill('Ganz andere Signatur');
  await page.locator('.signature-card').getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.signature-preview')).toContainText('Ganz andere Signatur');
  await page.goto('/app/#/brett');
  await expect(page.locator('.board-card', { hasText: `Mit Signatur ${id}` })).toContainText(`Gruß, der Vorstand ${id}`);
  await page
    .locator('.board-card', { hasText: `Mit Signatur ${id}` })
    .getByRole('button', { name: 'Löschen' })
    .click();
  await expect(page.locator('.toast')).toHaveText('Nachricht gelöscht');
});

test('Einstellungen durchsuchen: findet Seiten über ihre Einstellungen, Suche bleibt beim Zurückkommen', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  const search = page.getByRole('searchbox', { name: 'Einstellungen durchsuchen' });
  await search.fill('backup server');
  const hits = page.locator('.settings-hits > li');
  await expect(hits).toHaveCount(1);
  await expect(hits.first()).toContainText('Sicherungen auf dem Server');
  await shot(page, '18b-einstellungen-suche');
  await hits.first().getByRole('button', { name: 'Datensicherung' }).click();
  await expect(page).toHaveURL(/#\/einstellungen\/datensicherung$/);
  await page.goBack();
  await expect(search).toHaveValue('backup server');
  await search.fill('gibtesnicht');
  await expect(page.getByText('Nichts gefunden.')).toBeVisible();
  await search.fill('');
  await expect(page.locator('.settings-tile').first()).toBeVisible();
});

test('Konto: angemeldete Geräte, zweiter Faktor einrichten, damit anmelden, ausschalten', async ({ page, browser }) => {
  test.skip(!STANDALONE, 'Sitzungen und Anmeldung verwaltet sonst WordPress');
  await login(page, 'admin', ADMIN_PASSWORD);
  const other = await quietPage(browser);
  await login(other, 'admin', ADMIN_PASSWORD);

  await openKonto(page);
  const devices = page.locator('.devices-card');
  await devices.getByRole('button', { name: 'Angemeldete Geräte' }).click();
  await expect(devices.locator('li').first()).toContainText('Dieses Gerät');
  await expect(devices.getByRole('button', { name: 'Alle anderen Geräte abmelden' })).toBeVisible();
  await shot(page, '33f-konto-geraete');

  const factor = page.locator('.second-factor-card');
  await factor.getByRole('button', { name: 'Zweiter Faktor bei der Anmeldung' }).click();
  await factor.getByLabel('Aktuelles Passwort').fill(ADMIN_PASSWORD);
  await factor.getByRole('button', { name: 'Zweiten Faktor einrichten' }).click();
  await expect(factor.getByRole('img', { name: 'QR-Code für die Authenticator-App' })).toBeVisible();
  const secret = (await factor.getByTestId('second-factor-secret').innerText()).replace(/\s/g, '');
  await shot(page, '33g-konto-zweiter-faktor');
  await factor.getByLabel('2. Code aus der Authenticator-App').fill(totp(secret));
  await factor.getByRole('button', { name: 'Einschalten' }).click();
  const codes = await factor.getByTestId('recovery-codes').locator('li').allInnerTexts();
  expect(codes).toHaveLength(10);
  await factor.getByRole('button', { name: 'Ich habe sie gespeichert' }).click();
  await expect(factor).toContainText('Du hast noch 10 Ersatzcodes.');

  // Das andere Gerät ist abgemeldet; dort reicht das Passwort nicht mehr
  await other.goto('/app/#/anmelden');
  await other.reload();
  await other.getByLabel('Benutzername').fill('admin');
  await other.getByLabel('Passwort', { exact: true }).fill(ADMIN_PASSWORD);
  await other.getByRole('button', { name: 'Anmelden', exact: true }).click();
  await expect(other.getByText('Dein Passwort stimmt.')).toBeVisible();
  await other.getByLabel('Code').fill('000000');
  await other.getByRole('button', { name: 'Anmelden', exact: true }).click();
  await expect(other.getByRole('alert')).toContainText('Der Code ist falsch');
  await shot(other, '33h-anmelden-code');
  await other.getByLabel('Code').fill(codes[0]);
  await other.getByRole('button', { name: 'Anmelden', exact: true }).click();
  await expect(other.locator('.topbar-sub')).toContainText('Admin');
  await other.close();

  await factor.getByLabel('Aktuelles Passwort').fill(ADMIN_PASSWORD);
  await factor.getByLabel('Code aus der Authenticator-App oder Ersatzcode').fill(codes[1]);
  await factor.getByRole('button', { name: 'Zweiten Faktor ausschalten' }).click();
  await expect(factor.getByRole('button', { name: 'Zweiten Faktor einrichten' })).toBeVisible();
});

test('Einstellungen → E-Mail: Kompanieadresse und Mailserver speichern, Passwort nie angezeigt', async ({ page, browser }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  await page.getByRole('button', { name: /^E-Mail/ }).click();
  const section = page.locator('#einstellungen-email');
  await section.getByLabel('Kompanieadresse (Absender)').fill('info@musterkompanie.example');
  await section.getByLabel('Mailserver (SMTP)').fill('smtp.musterkompanie.example');
  await section.getByRole('spinbutton', { name: 'Port', exact: true }).fill('587');
  await section.getByLabel(/^Passwort/).fill('geheimes-smtp-passwort');
  await section.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await expect(section.getByLabel(/^Passwort/)).toHaveValue('');
  await expect(section).toContainText('gespeichert – leer lassen, um es zu behalten');
  await expect(section.getByRole('button', { name: 'Verbindung prüfen' })).toBeVisible();
  await expect(page.locator('body')).not.toContainText('geheimes-smtp-passwort');
  await shot(page, '33d-einstellungen-email');
  if (STANDALONE) {
    // Mit Mailversand: „Passwort vergessen?“ im Anmeldeformular; die Antwort verrät nicht, ob es das Konto gibt
    const guest = await quietPage(browser);
    await guest.goto('/app/#/anmelden');
    await guest.getByRole('button', { name: 'Passwort vergessen?' }).click();
    await guest.getByLabel('Benutzername oder E-Mail-Adresse').fill('gibt-es-nicht');
    await guest.getByRole('button', { name: 'Link anfordern' }).click();
    await expect(guest.getByRole('heading', { name: 'Schau in dein Postfach' })).toBeVisible();
    await shot(guest, '33e-passwort-vergessen');
    await guest.goto(`/app/#/passwort/${'0'.repeat(64)}`);
    await guest.getByLabel(/^Neues Passwort \(/).fill('ein-neues-passwort');
    await guest.getByLabel('Neues Passwort wiederholen').fill('ein-neues-passwort');
    await guest.getByRole('button', { name: 'Passwort speichern' }).click();
    await expect(guest.getByRole('alert')).toContainText('Der Link ist ungültig oder abgelaufen');
    await guest.getByRole('button', { name: 'Neuen Link anfordern' }).click();
    await expect(guest.getByRole('button', { name: 'Link anfordern' })).toBeVisible();
    await guest.close();
  }
  // Aufräumen: Mailversand wieder aus (andere Tests erwarten den Haken „E-Mail senden“ deaktiviert)
  await section.getByLabel('Mailserver (SMTP)').fill('');
  await section.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
});

test('E-Mails: an Rolle, Mitglied und freie Adressen (An, Cc, Bcc) mit dem Editor des Bretts schreiben, Bestätigung, Verlauf', async ({
  page,
  browser,
}) => {
  const id = Date.now().toString(36);
  const dialogs: string[] = [];
  autoAsk(page, dialogs);
  await login(page, 'admin', ADMIN_PASSWORD);
  // Ohne Mailversand gibt es den Bereich noch nicht (wie Kalender oder Galerie ohne Einrichtung)
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect(page.locator('.admin-tiles').getByRole('button', { name: 'Listen', exact: true })).toBeVisible();
  await expect(page.locator('.admin-tiles').getByRole('button', { name: 'E-Mails', exact: true })).toHaveCount(0);
  // Mailversand einrichten (Server nicht erreichbar: Die Mails bleiben im Hintergrund ausstehend)
  await page.goto('/app/#/einstellungen/email');
  const section = page.locator('#einstellungen-email');
  await section.getByLabel('Kompanieadresse (Absender)').fill('info@musterkompanie.example');
  await section.getByLabel('Mailserver (SMTP)').fill('127.0.0.1');
  await section.getByRole('spinbutton', { name: 'Port', exact: true }).fill('9');
  await section.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  await page.reload();
  await adminMenu(page, 'E-Mails');
  await expect(page.locator('.topbar-title')).toHaveText('Verwaltung');
  const form = page.locator('.mail-form');
  await expect(form.locator('.mail-from')).toContainText('info@musterkompanie.example');
  // An: Rolle per Vorschlag, Mitglied ohne Adresse (markiert)
  const to = form.locator('.mail-to-input');
  await to.fill('Adm');
  await form
    .locator('.mail-suggestions')
    .getByRole('button', { name: /Admin.*Rolle/ })
    .click();
  await to.fill('Mitglied1');
  await to.press('Enter');
  // Testaufbau: In der eigenständigen Version hat Mitglied1 keine Mailadresse (markiert), in WordPress schon.
  if (STANDALONE) await expect(form.locator('.mail-chip-missing')).toContainText('ohne Adresse');
  else await expect(form.locator('.mail-chip', { hasText: 'Mitglied1' })).not.toHaveClass(/mail-chip-missing/);
  // Cc und Bcc: freie Adressen (eine ungültige bleibt mit Hinweis stehen)
  await form.getByRole('button', { name: 'Cc und Bcc hinzufügen' }).click();
  await form.locator('.mail-cc-input').fill('extern@example.net');
  await form.locator('.mail-cc-input').press('Enter');
  await form.locator('.mail-bcc-input').fill('keine-adresse@');
  await form.locator('.mail-bcc-input').press('Enter');
  await expect(form).toContainText('Keine gültige Adresse: keine-adresse@');
  await form.locator('.mail-bcc-input').fill(`geheim-${id}@example.net`);
  await form.locator('.mail-bcc-input').press('Enter');
  await expect(form.locator('.mail-chip-email')).toHaveCount(2);
  await form.getByLabel('Betreff').fill(`Einladung ${id}`);
  // Derselbe Editor wie am Brett: Werkzeugleiste und „Signatur einfügen“
  const editor = form.getByLabel('Text der E-Mail');
  await editor.click();
  await page.keyboard.type('Liebe ');
  await form.getByRole('button', { name: 'Fett' }).click();
  await page.keyboard.type('Kameraden');
  await expect(form.getByRole('button', { name: /Signatur/ })).toBeVisible();
  await shot(page, '33e-emails-schreiben');
  // Entwurf bleibt beim Neuladen
  await page.reload();
  await expect(page.locator('.mail-form').getByLabel('Betreff')).toHaveValue(`Einladung ${id}`);
  await page.locator('.mail-form').getByRole('button', { name: 'Senden' }).click();
  await expect(page.locator('.toast')).toHaveText('E-Mail wird versendet');
  expect(dialogs.at(-1)).toContain(`„Einladung ${id}“ jetzt an ${STANDALONE ? 3 : 4} Empfänger senden?`);
  expect(dialogs.at(-1)).toContain(`An: ${STANDALONE ? 1 : 2} · Cc: 1 · Bcc: 1`);
  if (STANDALONE) expect(dialogs.at(-1)).toContain('Ohne Mailadresse (bekommen nichts): Mitglied1');
  else expect(dialogs.at(-1)).not.toContain('Ohne Mailadresse');
  await expect(page.locator('.mail-form').getByLabel('Betreff')).toHaveValue('');
  // Verlauf und Versand je Empfänger
  await page.locator('.mail-history-item', { hasText: `Einladung ${id}` }).click();
  const detail = page.locator('.mail-detail');
  await expect(detail.locator('.board-text strong, .board-text b')).toHaveText('Kameraden');
  await expect(detail.locator('.mail-selection')).toContainText('Admin (Rolle), Mitglied1');
  await expect(detail.locator('.mail-selection')).toContainText(`geheim-${id}@example.net`);
  await detail.getByText('Versand je Empfänger').click();
  await expect(detail.locator('.board-mail-log li')).toHaveCount(STANDALONE ? 3 : 4);
  await shot(page, '33f-email-verlauf');
  await page.getByRole('button', { name: '‹ E-Mails' }).click();
  await expect(page.locator('.mail-form')).toBeVisible();

  // Mailgruppen: Standardgruppen nur umbenennen, eigene Gruppe anlegen und beim Schreiben wählen
  await page.getByRole('button', { name: /Mailgruppen verwalten/ }).click();
  const groups = page.locator('.mail-groups');
  await expect(groups.locator('.mail-group-item').first()).toContainText('Alle Mitglieder');
  await expect(groups.locator('.mail-group-item', { hasText: 'Alle Konten' })).toContainText('Standardgruppe');
  await expect(groups.locator('.mail-group-item', { hasText: 'Alle Mitglieder' }).getByRole('button', { name: 'Löschen' })).toHaveCount(0);
  await groups.getByRole('button', { name: 'Neue Mailgruppe' }).click();
  const groupForm = groups.locator('.mail-group-form');
  await groupForm.getByLabel('Bezeichnung').fill(`Vorstand ${id}`);
  await groupForm.locator('.mail-recipient-input').fill('Mitglied1');
  await groupForm.locator('.mail-recipient-input').press('Enter');
  await groupForm.locator('.mail-recipient-input').fill(`vorstand-${id}@example.net`);
  await groupForm.locator('.mail-recipient-input').press('Enter');
  await groupForm.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gruppe angelegt');
  await expect(groups.locator('.mail-group-item', { hasText: `Vorstand ${id}` })).toContainText('+ 1 Adresse');
  await shot(page, '33h-email-gruppen');
  await page.getByRole('button', { name: '‹ E-Mails' }).click();
  // Erst das Gerüst, dann das Formular: auf das echte Eingabefeld warten (das Gerüst trägt dieselbe Klasse)
  const to2 = page.locator('.mail-form input.mail-to-input');
  await to2.fill('Alle Mitg');
  await page
    .locator('.mail-suggestions')
    .getByRole('button', { name: /Alle Mitglieder.*Gruppe/ })
    .click();
  await to2.fill(`Vorstand ${id}`);
  await to2.press('Enter');
  await expect(page.locator('.mail-form .mail-chip-group')).toHaveCount(2);
  // Entwurf verwerfen: Gruppe wieder löschen und Formular leeren
  await page.getByRole('button', { name: /Mailgruppen verwalten/ }).click();
  await groups
    .locator('.mail-group-item', { hasText: `Vorstand ${id}` })
    .getByRole('button', { name: 'Löschen' })
    .click();
  await expect(page.locator('.toast')).toHaveText('Gelöscht');
  await expect(groups.locator('.mail-group-item')).toHaveCount(2);
  await page.evaluate(() => localStorage.removeItem('kompanie-mail-draft'));

  if (STANDALONE) {
    // Mit Mailversand: „Passwort vergessen?“ im Anmeldeformular; die Antwort verrät nicht, ob es das Konto gibt
    const guest = await quietPage(browser);
    await guest.goto('/app/#/anmelden');
    await guest.getByRole('button', { name: 'Passwort vergessen?' }).click();
    await guest.getByLabel('Benutzername oder E-Mail-Adresse').fill('gibt-es-nicht');
    await guest.getByRole('button', { name: 'Link anfordern' }).click();
    await expect(guest.getByRole('heading', { name: 'Schau in dein Postfach' })).toBeVisible();
    await shot(guest, '33e-passwort-vergessen');
    await guest.goto(`/app/#/passwort/${'0'.repeat(64)}`);
    await guest.getByLabel(/^Neues Passwort \(/).fill('ein-neues-passwort');
    await guest.getByLabel('Neues Passwort wiederholen').fill('ein-neues-passwort');
    await guest.getByRole('button', { name: 'Passwort speichern' }).click();
    await expect(guest.getByRole('alert')).toContainText('Der Link ist ungültig oder abgelaufen');
    await guest.getByRole('button', { name: 'Neuen Link anfordern' }).click();
    await expect(guest.getByRole('button', { name: 'Link anfordern' })).toBeVisible();
    await guest.close();
  }
  // Aufräumen: Mailversand wieder aus (andere Tests erwarten den Haken „E-Mail senden“ deaktiviert)
  await page.goto('/app/#/einstellungen/email');
  await section.getByLabel('Mailserver (SMTP)').fill('');
  await section.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
});

test('Anhänge: am Brett anhängen, Mitglied lädt herunter, beim Bearbeiten ändern (Verlauf); an einer E-Mail', async ({ page, browser }) => {
  const id = Date.now().toString(36);
  autoAsk(page);
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Schwarzes Brett');
  const form = page.locator('.board-form');
  await form.getByLabel('Titel').fill(`Mit Anhang ${id}`);
  await form.getByLabel('Text der Nachricht').click();
  await page.keyboard.type('Siehe Anhang.');
  await form.locator('.attachments-field input[type=file]').setInputFiles([
    { name: `Einladung ${id}.pdf`, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4 Einladung') },
    { name: 'Werkzeug.exe', mimeType: 'application/octet-stream', buffer: Buffer.from('MZ') },
  ]);
  await expect(form.locator('.attachment-list-edit li')).toHaveCount(2);
  await form.getByRole('button', { name: 'Werkzeug.exe entfernen' }).click();
  await expect(form.locator('.attachment-list-edit li')).toHaveCount(1);
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(page.locator('.toast')).toHaveText('Nachricht veröffentlicht');
  const card = page.locator('.board-card', { hasText: `Mit Anhang ${id}` });
  await expect(card.locator('.attachment-link')).toHaveText(new RegExp(`Einladung ${id}\\.pdf`));
  await shot(page, '33g-brett-anhang');

  // Mitglied sieht den Anhang und lädt ihn herunter
  const member = await quietPage(browser);
  await login(member, 'mitglied1');
  await member.locator('.board-banner').getByText(`Mit Anhang ${id}`).click();
  const memberCard = member.locator('.board-card', { hasText: `Mit Anhang ${id}` });
  const [download] = await Promise.all([member.waitForEvent('download'), memberCard.locator('.attachment-link').click()]);
  expect(download.suggestedFilename()).toBe(`Einladung ${id}.pdf`);
  await member.close();

  // Bearbeiten: zweiten Anhang dazu, ersten entfernen; im Verlauf (im Bearbeiten steht der Titel in einem Feld)
  const editCard = page.locator(`.board-card[data-focus-id="${await card.getAttribute('data-focus-id')}"]`);
  await editCard.getByRole('button', { name: 'Bearbeiten' }).click();
  await editCard
    .locator('.attachments-field input[type=file]')
    .setInputFiles({ name: 'Plan.xlsx', mimeType: 'application/octet-stream', buffer: Buffer.from('PK') });
  await expect(editCard.locator('.attachment-list-edit li')).toHaveCount(2);
  await editCard.getByRole('button', { name: `Einladung ${id}.pdf entfernen` }).click();
  await editCard.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Nachricht geändert');
  await expect(editCard.locator('.attachment-link')).toHaveText(/Plan\.xlsx/);
  await editCard.getByRole('button', { name: 'Verlauf' }).click();
  await expect(editCard.locator('.board-revision', { hasText: 'Anhänge geändert' })).toContainText(`Einladung ${id}.pdf`);
  await editCard.getByRole('button', { name: 'Löschen' }).click();
  await expect(page.locator('.toast')).toHaveText('Nachricht gelöscht');

  // E-Mail mit Anhang (Mailversand eingerichtet, Server nicht erreichbar)
  await page.goto('/app/#/einstellungen/email');
  const section = page.locator('#einstellungen-email');
  await section.getByLabel('Kompanieadresse (Absender)').fill('info@musterkompanie.example');
  await section.getByLabel('Mailserver (SMTP)').fill('127.0.0.1');
  await section.getByRole('spinbutton', { name: 'Port', exact: true }).fill('9');
  await section.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.reload();
  await adminMenu(page, 'E-Mails');
  const mail = page.locator('.mail-form');
  await mail.locator('.mail-to-input').fill(`anhang-${id}@example.net`);
  await mail.locator('.mail-to-input').press('Enter');
  await mail.getByLabel('Betreff').fill(`Satzung ${id}`);
  await mail.getByLabel('Text der E-Mail').click();
  await page.keyboard.type('Anbei die Satzung.');
  await mail
    .locator('.attachments-field input[type=file]')
    .setInputFiles({ name: 'Satzung.docx', mimeType: 'application/octet-stream', buffer: Buffer.from('PK') });
  await expect(mail.locator('.attachment-list-edit li')).toHaveCount(1);
  await mail.getByRole('button', { name: 'Senden' }).click();
  await expect(page.locator('.toast')).toHaveText('E-Mail wird versendet');
  await page.locator('.mail-history-item', { hasText: `Satzung ${id}` }).click();
  await expect(page.locator('.mail-detail .attachment-link')).toHaveText(/Satzung\.docx/);

  await page.goto('/app/#/einstellungen/email');
  await section.getByLabel('Mailserver (SMTP)').fill('');
  await section.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
});

test('Schwarzes Brett: Enddatum in der Ortszeit eines Geräts in New York, gespeichert in UTC, in Berlin richtig angezeigt', async ({
  browser,
  page,
}) => {
  const context = await browser.newContext({ ...devices['iPhone 13'], locale: 'de-DE', timezoneId: 'America/New_York' });
  await quietPushHint(context);
  const ny = await context.newPage();
  autoAsk(ny);
  const title = `Zeitzone ${Date.now().toString(36)}`;
  await login(ny, 'admin', ADMIN_PASSWORD);
  await ny.goto('/app/#/brett');
  const form = ny.locator('.board-form');
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Text der Nachricht').fill('Gilt bis Mitte Januar.');
  // 15. Januar 2031, 10:00 Uhr in New York (EST, UTC−5) = 15:00 UTC = 16:00 Uhr in Berlin (MEZ)
  await form.getByLabel('Sichtbar bis').fill('2031-01-15T10:00');
  const posted = ny.waitForResponse((r) => r.request().method() === 'POST' && /\/board(\b(?!\/)|$)/.test(decodeURIComponent(r.url())));
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  const body = (await (await posted).json()) as { expires_at: string; id: number };
  expect(body.expires_at).toBe('2031-01-15T15:00:00+00:00');
  await expect(ny.locator('.board-card', { hasText: title }).locator('.board-until')).toContainText('15. Jan. 2031, 10:00 Uhr');

  await login(page, 'admin', ADMIN_PASSWORD);
  autoAsk(page);
  await page.goto('/app/#/brett');
  const card = page.locator('.board-card', { hasText: title });
  await expect(card.locator('.board-until')).toContainText('15. Jan. 2031, 16:00 Uhr');
  await card.getByRole('button', { name: 'Löschen' }).click();
  await expect(page.locator('.toast')).toHaveText('Nachricht gelöscht');
  await context.close();
});

test('Umfragen: anlegen, Mitglied sieht sie im Banner, antwortet, sieht das Ergebnis, ändert; beendet keine Änderung mehr', async ({
  page,
  browser,
}) => {
  const title = `Grillfest ${Date.now().toString(36)}: Samstag oder Sonntag?`;
  // Admin (Recht manage_polls) legt über „Verwaltung“ → „Umfragen“ an.
  const admin = await quietPage(browser);
  autoAsk(admin);
  await login(admin, 'admin', ADMIN_PASSWORD);
  await adminMenu(admin, 'Umfragen');
  await expect(admin.locator('.topbar-title')).toHaveText('Umfragen');
  const form = admin.locator('.poll-form');
  await form.getByLabel('Frage', { exact: true }).fill(title);
  await form.getByLabel('Möglichkeit 1').fill('Samstag');
  await form.getByLabel('Möglichkeit 2').fill('Sonntag');
  await expect(form.getByLabel('Namentlich')).toBeChecked();
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(admin.locator('.toast')).toHaveText('Umfrage veröffentlicht');
  await expect(admin.locator('.poll-managed', { hasText: title })).toBeVisible();

  // Mitglied: Die Umfrage steht im Banner; „Teilnehmen“ öffnet sie.
  await login(page, 'mitglied1');
  const banner = page.locator('.board-banner');
  const entry = banner.locator('.board-entry-poll', { hasText: title });
  await expect(entry).toBeVisible();
  await entry.getByRole('button', { name: 'Teilnehmen' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Umfragen');
  const card = page.locator('.poll-card');
  await expect(card.locator('.poll-title')).toHaveText(title);
  // Vor dem Antworten: namentlich oder anonym und wann die Ergebnisse sichtbar werden.
  await expect(card.locator('.poll-privacy')).toContainText('Namentlich');
  await expect(card.locator('.poll-privacy')).toContainText('sobald du geantwortet hast');
  await expect(card.locator('.poll-results')).toHaveCount(0);

  await card.getByRole('radio', { name: 'Samstag' }).check();
  await card.getByRole('button', { name: 'Antwort senden' }).click();
  await expect(page.locator('.toast')).toHaveText('Antwort gespeichert');
  const results = card.locator('.poll-results');
  await expect(results.locator('.poll-bar', { hasText: 'Samstag' })).toContainText('1 · 100 %');
  await expect(results.locator('.poll-bar', { hasText: 'Samstag' })).toContainText('Mitglied1');
  await expect(results.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('0 · 0 %');
  await shot(page, '34-umfrage');

  // Beantwortet: nicht mehr im Banner, am Brett als „beantwortet“.
  await page.goto('/app/#/termine');
  await expect(page.locator('.topbar-title')).toHaveText('Termine');
  await expect(page.locator('.board-entry-poll', { hasText: title })).toHaveCount(0);
  await page.goto('/app/#/brett');
  const onBoard = page.locator('.board-poll-card', { hasText: title });
  await expect(onBoard).toContainText('beantwortet');

  // Antwort ändern: Summen stimmen.
  await onBoard.getByRole('button', { name: 'Antwort ansehen' }).click();
  await card.getByRole('radio', { name: 'Sonntag' }).check();
  await card.getByRole('button', { name: 'Antwort ändern' }).click();
  await expect(page.locator('.toast')).toHaveText('Antwort geändert');
  await expect(results.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('1 · 100 %');
  await expect(results.locator('.poll-bar', { hasText: 'Samstag' })).toContainText('0 · 0 %');

  // Admin beendet die Umfrage vorzeitig.
  await admin.reload();
  const managed = admin.locator('.poll-managed', { hasText: title });
  await expect(managed.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('1 · 100 %');
  await managed.getByRole('button', { name: 'Beenden' }).click();
  await expect(admin.locator('.toast')).toHaveText('Umfrage beendet');

  // Danach keine Änderung mehr möglich; das Ergebnis bleibt sichtbar.
  await page.reload();
  await expect(card.locator('.poll-closed-note')).toContainText('Die Umfrage ist beendet');
  await expect(card.getByRole('button', { name: 'Antwort ändern' })).toHaveCount(0);
  await expect(card.getByRole('radio', { name: 'Samstag' })).toBeDisabled();
  await expect(results.locator('.poll-bar', { hasText: 'Sonntag' })).toContainText('1 · 100 %');
  // Beendete Umfragen findet man über das Brett.
  await page.goto('/app/#/brett');
  await expect(page.locator('.board-poll-card', { hasText: title })).toHaveCount(0);
  await page.getByRole('button', { name: 'Beendete Umfragen' }).click();
  await expect(page.locator('.poll-list-item', { hasText: title })).toContainText('beantwortet');

  // Aufräumen
  await admin.locator('.poll-managed', { hasText: title }).getByRole('button', { name: 'Löschen' }).click();
  await expect(admin.locator('.toast')).toHaveText('Umfrage gelöscht');
  await admin.close();
});

test('Geburtstage: Mitglied trägt seinen ein, ein anderes sieht ihn unter „Anstehende Geburtstage“, ausgeblendet verschwindet er', async ({
  page,
  browser,
}) => {
  // In drei Tagen (Zeitzone des Browsers; die der Kompanie verschiebt das höchstens um einen Tag, bleibt also in 7 Tagen).
  const in3 = new Date(Date.now() + 3 * 86400 * 1000);
  const member = await quietPage(browser);
  autoAsk(member);
  await login(member, 'mitglied1');
  await openKonto(member);
  await kontoBereich(member, 'Geburtstag');
  const card = member.locator('.birthday-card');
  await card.getByLabel('Tag').selectOption(String(in3.getDate()));
  await card.getByLabel('Monat').selectOption(String(in3.getMonth() + 1));
  await card.getByLabel('Jahr', { exact: true }).fill(String(in3.getFullYear() - 30));
  await expect(card.getByLabel('Anderen Mitgliedern zeigen')).toBeChecked();
  await expect(card.getByLabel(/Alter anzeigen/)).not.toBeChecked();
  await card.getByLabel(/Alter anzeigen/).check();
  await card.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await card.scrollIntoViewIfNeeded();
  await shot(member, '36-geburtstag-konto');

  // Ein anderes Mitglied sieht ihn oben unter Termine, mit Alter; eine Liste aller Geburtstage gibt es nicht.
  await login(page, 'mitglied2');
  await page.goto('/app/#/termine');
  const upcoming = page.locator('.birthdays-upcoming');
  await expect(upcoming.getByRole('heading', { name: 'Anstehende Geburtstage' })).toBeVisible();
  const entry = upcoming.locator('.birthday-item', { hasText: 'Mitglied1' });
  await expect(entry).toBeVisible();
  await expect(entry).toContainText('wird 30');
  await expect(entry).not.toContainText(String(in3.getFullYear() - 30));
  await shot(page, '35-geburtstage');
  await expect(upcoming.getByRole('button', { name: 'Alle Geburtstage' })).toHaveCount(0);

  // Admins stellen den Vorlauf ein: 1 Tag vorher → der Geburtstag in drei Tagen steht (noch) nicht drin.
  const admin = await quietPage(browser);
  await login(admin, 'admin', ADMIN_PASSWORD);
  await admin.goto('/app/#/einstellungen/geburtstage');
  const days = admin.getByLabel('Anstehende Geburtstage anzeigen');
  await expect(days).toHaveValue('7');
  await days.selectOption('1');
  await expect(admin.locator('.toast')).toHaveText('Gespeichert');
  await page.reload();
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await expect(page.locator('.birthday-item', { hasText: 'Mitglied1' })).toHaveCount(0);
  // Auf die Antwort warten, nicht auf den Toast: Der vom ersten Speichern kann noch zu sehen sein, und admin.close()
  // bräche das Speichern sonst ab (Vorlauf bliebe 1 Tag).
  const saved = admin.waitForResponse((r) => r.request().method() === 'PATCH' && decodeURIComponent(r.url()).includes('/admin/birthdays'));
  await days.selectOption('7');
  expect((await saved).ok()).toBe(true);
  await admin.close();
  await page.reload();
  await expect(page.locator('.birthday-item', { hasText: 'Mitglied1' })).toBeVisible();

  // „Anderen Mitgliedern zeigen“ aus: verschwindet.
  await card.getByLabel('Anderen Mitgliedern zeigen').uncheck();
  await card.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await page.goto('/app/#/termine');
  await page.reload();
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await expect(page.locator('.birthday-item', { hasText: 'Mitglied1' })).toHaveCount(0);

  // Aufräumen
  await card.getByRole('button', { name: 'Entfernen' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag entfernt');
  await member.close();
});

test('Seite in der Mitgliederliste: Geburtstag und Eintrittsjahr nur, wem das Mitglied sie zeigt', async ({ page, browser }) => {
  // Die Verwaltung trägt den Eintritt mit Datum ein; die Anzeige wählt nur die Person, auf der Seite steht nur das Jahr.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await page
    .locator('.member-dates')
    .getByRole('button', { name: /^Eintritt/ })
    .click();
  const adminCard = page.locator('.member-join-year');
  await adminCard.getByLabel('Datum oder Jahr').fill('1.4.2005');
  await adminCard.getByRole('button', { name: 'Eintritt speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintritt gespeichert');
  await expect(adminCard).toContainText('Eingetreten am 01.04.2005');
  // Neben der Beschriftung „Eintritt“ nur das Datum, ohne „am“ (Issue #174)
  await expect(page.locator('.member-dates .member-date', { hasText: 'Eintritt' }).locator('.member-date-value')).toHaveText('01.04.2005');
  await expect(adminCard.getByLabel('Datum oder Jahr')).toHaveValue('01.04.2005');
  await expect(adminCard).toContainText('Mitgliedern anzeigen (wählt nur die Person selbst)');
  await expect(adminCard.getByLabel('Auf meiner Seite', { exact: false })).toHaveCount(0);

  // Mitglied2 zeigt den Geburtstag allen (mit Alter) und das Eintrittsjahr nur Mitgliedern.
  const member = await quietPage(browser);
  autoAsk(member);
  await login(member, 'mitglied2');
  await openKonto(member);
  await kontoBereich(member, 'Geburtstag');
  await kontoBereich(member, 'Eintritt');
  const birthday = member.locator('.birthday-card');
  await birthday.getByLabel('Tag').selectOption('12');
  await birthday.getByLabel('Monat').selectOption('3');
  await birthday.getByLabel('Jahr', { exact: true }).fill('1988');
  await birthday.getByLabel(/Alter anzeigen/).check();
  await expect(birthday.getByLabel(/Auf meiner Seite/)).toHaveValue('members');
  await birthday.getByLabel(/Auf meiner Seite/).selectOption('public');
  await expect(birthday).toContainText('Dort steht das ganze Datum mit deinem Alter.');
  await birthday.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  const joined = member.locator('.join-year-card');
  await expect(joined.getByLabel('Datum oder Jahr')).toHaveValue('01.04.2005');
  await joined.getByLabel(/Auf meiner Seite/).selectOption('members');
  await joined.getByRole('button', { name: 'Eintritt speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Eintritt gespeichert');
  await joined.scrollIntoViewIfNeeded();
  await shot(member, '36b-eintritt-konto');
  await member.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(member.locator('.member-dates .member-date', { hasText: 'Eintritt' }).locator('.member-date-value')).toHaveText(
    '01.04.2005',
  );
  await openKonto(member);
  await kontoBereich(member, 'Geburtstag');
  await kontoBereich(member, 'Eintritt');

  // Ein anderes Mitglied sieht beides auf der Seite.
  const today = new Date();
  const age = today.getFullYear() - 1988 - (today.getMonth() < 2 || (today.getMonth() === 2 && today.getDate() < 12) ? 1 : 0);
  await login(page, 'mitglied1');
  await page.goto('/app/#/mitglieder/liste');
  await page.locator('.member-row', { hasText: 'Mitglied2' }).locator('.member-row-open').click();
  const facts = page.locator('.member-page .member-page-facts');
  await expect(facts).toHaveText(
    new RegExp(`^Geburtstag 12\\.03\\.1988 \\((${age - 1}|${age}|${age + 1}) Jahre\\) · Eintritt 01\\.04\\.2005$`),
  );
  await shot(page, '1d-mitglied-seite');

  // Ohne Anmeldung nur der Geburtstag.
  await page.context().clearCookies();
  await page.reload();
  await expect(facts).toHaveText(/^Geburtstag 12\.03\.1988 \(\d+ Jahre\)$/);

  // Ohne „Alter anzeigen“ nur Tag und Monat; „Nicht anzeigen“ blendet ihn aus.
  await birthday.getByLabel(/Alter anzeigen/).uncheck();
  await birthday.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await page.reload();
  await expect(facts).toHaveText('Geburtstag 12.03.');
  await birthday.getByLabel(/Auf meiner Seite/).selectOption('none');
  await birthday.getByRole('button', { name: 'Geburtstag speichern' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag gespeichert');
  await page.reload();
  await expect(page.locator('.member-page').getByRole('heading', { name: 'Mitglied2' })).toBeVisible();
  await expect(facts).toHaveCount(0);

  // Aufräumen (WordPress behält die Daten zwischen den Läufen)
  await birthday.getByRole('button', { name: 'Entfernen' }).click();
  await expect(member.locator('.toast')).toHaveText('Geburtstag entfernt');
  await joined.getByRole('button', { name: 'Entfernen' }).click();
  await expect(member.locator('.toast')).toHaveText('Eintritt entfernt');
  await member.close();
});

test('Inventar: anlegen, umlagern, Menge mit Grund ändern, Verlauf zeigt alle Schritte mit Namen', async ({ page }) => {
  const title = `Bierbank ${Date.now().toString(36)}`;
  autoAsk(page);
  // Mitglieder ohne das Recht sehen das Inventar nicht.
  await login(page, 'mitglied1');
  await page.goto('/app/#/inventar');
  await expect(page.locator('.topbar-title')).not.toHaveText('Inventar');

  // Admin (hat manage_inventory) öffnet es über „Verwaltung“.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Inventar');
  await expect(page.locator('.topbar-title')).toHaveText('Inventar');
  await page.getByRole('button', { name: '+ Eintrag anlegen' }).click();
  const form = page.locator('.inventory-form');
  await form.getByLabel('Bezeichnung').fill(title);
  await form.getByLabel('Menge').fill('10');
  await form.getByLabel('Einheit').fill('Stück');
  await form.getByLabel('Ort').fill('Lager');
  await form.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintrag angelegt');
  const group = page.locator('.inventory-group', { hasText: title });
  await expect(group.locator('.inventory-sum')).toHaveText('10 Stück');

  // Umlagern: 4 in die Halle → zwei Einträge, die Summe bleibt.
  const lager = group.locator('.inventory-entry[data-location="Lager"]');
  await lager.getByRole('button', { name: 'Umlagern' }).click();
  const move = lager.locator('.inventory-move');
  await move.getByLabel('Menge').fill('4');
  await move.getByLabel('Zielort').fill('Halle');
  await move.getByLabel(/Grund/).fill('Sommerfest');
  await move.getByRole('button', { name: 'Umlagern' }).click();
  await expect(page.locator('.toast')).toHaveText('Umgelagert');
  await expect(group.locator('.inventory-group-places')).toHaveText('an 2 Orten');
  await expect(group.locator('.inventory-sum')).toHaveText('10 Stück');
  await expect(group.locator('.inventory-entry[data-location="Halle"] .inventory-qty-value')).toHaveText('4 Stück');
  await expect(lager.locator('.inventory-qty-value')).toHaveText('6 Stück');

  // Menge mit Grund ändern; −/+ ändern um eins.
  await lager.getByRole('button', { name: 'Bearbeiten' }).click();
  const edit = lager.locator('.inventory-form');
  await edit.getByLabel('Menge').fill('5');
  await edit.getByLabel(/Grund/).fill('Inventur');
  await edit.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintrag gespeichert');
  await expect(group.locator('.inventory-sum')).toHaveText('9 Stück');
  await group
    .locator('.inventory-entry[data-location="Halle"]')
    .getByRole('button', { name: /eins mehr/ })
    .click();
  await expect(group.locator('.inventory-sum')).toHaveText('10 Stück');
  await shot(page, '37-inventar');

  // Verlauf des Eintrags im Lager: angelegt, umgelagert, geändert – mit Namen und Gründen.
  await lager.getByRole('button', { name: 'Verlauf' }).click();
  await expect(page).toHaveURL(/#\/inventar\/verlauf\/\d+$/);
  const log = page.locator('.inventory-log-entry');
  await expect(log).toHaveCount(3);
  await expect(log.nth(0)).toContainText('Menge: 6 Stück → 5 Stück');
  await expect(log.nth(0)).toContainText('Grund: Inventur');
  await expect(log.nth(1)).toContainText('Umgelagert: 4 Stück von Lager nach Halle');
  await expect(log.nth(1)).toContainText('Grund: Sommerfest');
  await expect(log.nth(2)).toContainText('Angelegt mit 10 Stück in Lager');
  for (let i = 0; i < 3; i++) await expect(log.nth(i).locator('.inventory-log-user')).toHaveText(/admin/i);

  // Gesamter Verlauf: auch der neue Eintrag in der Halle (Umlagern und +1).
  await page.getByRole('button', { name: /Zurück zum Inventar/ }).click();
  await page.getByRole('button', { name: 'Gesamter Verlauf' }).click();
  const all = page.locator('.inventory-log-entry', { hasText: title });
  await expect(all).toHaveCount(5);
  await expect(all.filter({ hasText: 'Halle' }).first()).toContainText('Menge: 4 Stück → 5 Stück');

  // Zurück im Inventar ist die Gruppe noch aufgeklappt, wie beim Verlassen.
  await page.getByRole('button', { name: /Zurück zum Inventar/ }).click();
  await expect(group.locator('.inventory-entry[data-location="Halle"]')).toBeVisible();

  // Materialliste: Kategorie am Material gilt für alle Orte; ein weiterer Ort gehört zum selben Material.
  await group.getByRole('button', { name: 'Material bearbeiten' }).click();
  const material = group.locator('.inventory-material-form');
  await material.getByLabel('Kategorie (optional)').fill('Feste');
  await material.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Material gespeichert');
  await expect(group.locator('.inventory-entry[data-location="Halle"] .inventory-entry-meta')).toHaveText('Feste');
  await expect(lager.locator('.inventory-entry-meta')).toHaveText('Feste');
  await group.getByRole('button', { name: 'Ort hinzufügen' }).click();
  const place = group.locator('.inventory-material .inventory-form');
  await place.getByLabel(/Menge/).fill('2');
  await place.getByLabel('Ort').fill('Keller');
  await place.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Eintrag angelegt');
  await expect(group.locator('.inventory-group-places')).toHaveText('an 3 Orten');
  await expect(group.locator('.inventory-sum')).toHaveText('12 Stück');

  // Vormerken für heute über alle Orte: mehr als frei geht nicht, dann „Jetzt ausgeben“ vom ersten Ort, zurücknehmen.
  // Heute in der Zeitzone des Browsers (Europe/Berlin), nicht der des Testrechners: sonst scheitert der Test kurz nach Mitternacht.
  const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Berlin' }).format(new Date());
  await group.getByRole('button', { name: 'Vormerken' }).click();
  const reserve = group.locator('.inventory-reserve-form');
  await reserve.getByLabel('Für').selectOption({ index: 1 });
  await reserve.getByLabel('Von').fill(today);
  await reserve.getByLabel('Bis').fill(today);
  await expect(reserve.locator('.inventory-free')).toHaveText('Im Zeitraum frei: 12 Stück');
  await reserve.getByLabel(/Menge/).fill('13');
  await reserve.getByRole('button', { name: 'Vormerken' }).click();
  await expect(reserve.locator('.form-error')).toHaveText('Im Zeitraum sind nur 12 Stück frei.');
  await reserve.getByLabel(/Menge/).fill('3');
  await reserve.getByRole('button', { name: 'Vormerken' }).click();
  await expect(page.locator('.toast')).toHaveText('Vorgemerkt');
  await expect(group.locator('.inventory-group-places')).toHaveText('an 3 Orten · 1 vorgemerkt');
  const reservation = group.locator('.inventory-reservation');
  await expect(reservation.locator('.badge')).toHaveText('heute abzuholen');
  // Normales Ausgeben warnt, wenn es danach für die Vormerkung nicht mehr reicht (12 − 3 = 9 frei), sperrt aber nicht.
  await lager.getByRole('button', { name: 'Ausgeben' }).click();
  const plainIssue = lager.locator('.inventory-issue-form');
  await plainIssue.getByLabel('Menge').fill('5');
  await expect(plainIssue.locator('.inventory-issue-warning')).toHaveCount(0);
  await plainIssue.getByLabel('Menge').fill('10');
  await expect(plainIssue.locator('.inventory-issue-warning')).toContainText('nur 9 Stück frei');
  await plainIssue.getByRole('button', { name: 'Abbrechen' }).click();
  await reservation.getByRole('button', { name: 'Jetzt ausgeben' }).click();
  const issueNow = reservation.locator('.inventory-reservation-issue');
  await expect(issueNow.locator('.inventory-issue-place[data-location="Halle"] input')).toHaveValue('3');
  await issueNow.getByRole('button', { name: 'Ausgeben' }).click();
  await expect(page.locator('.toast')).toHaveText('Ausgegeben');
  await expect(group.locator('.inventory-sum')).toHaveText('9 Stück im Lager · 3 Stück ausgegeben');
  const issuedRow = group.locator('.inventory-issued-entry');
  await expect(issuedRow.locator('.inventory-entry-meta')).toContainText('zurück bis');
  await page.getByRole('button', { name: 'Vormerkungen' }).click();
  await expect(page.locator('.inventory-reservation-issued .inventory-reservation', { hasText: title })).toContainText('Halle');
  await page.goBack();
  await issuedRow.getByRole('button', { name: 'Zurücknehmen' }).click();
  await issuedRow.locator('.inventory-return-form').getByRole('button', { name: 'Zurücknehmen' }).click();
  await expect(page.locator('.toast')).toHaveText('Zurückgenommen');
  await expect(group.locator('.inventory-sum')).toHaveText('12 Stück');

  // Aufräumen: Einträge löschen; das Material bleibt ohne Bestand, bis es selbst gelöscht wird.
  for (const where of ['Halle', 'Keller', 'Lager']) {
    await group.locator(`.inventory-entry[data-location="${where}"]`).getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.toast')).toHaveText('Eintrag gelöscht');
    await expect(group.locator(`.inventory-entry[data-location="${where}"]`)).toHaveCount(0);
  }
  await expect(group.locator('.inventory-group-places')).toHaveText('kein Bestand');
  await group.getByRole('button', { name: 'Material löschen' }).click();
  await expect(page.locator('.toast')).toHaveText('Material gelöscht');
  await expect(page.locator('.inventory-group', { hasText: title })).toHaveCount(0);
});

test('Wartungsmodus: Admin schaltet mit Begründung ein, Mitglied sieht die Wartungsseite, danach wieder normal', async ({
  page,
  browser,
}) => {
  // Mitglied hat die App offen; seine Termine liegen im Speicher des Service Workers.
  const member = await quietPage(browser);
  await login(member, 'mitglied1');
  await expect(member.getByText('Vereinsabend')).toBeVisible();
  const storedApi = () =>
    member.evaluate(async () => {
      const urls: string[] = [];
      for (const name of await caches.keys()) {
        if (name.startsWith('kompanie-data')) for (const req of await (await caches.open(name)).keys()) urls.push(req.url);
      }
      return urls.length;
    });
  await expect.poll(storedApi).toBeGreaterThan(0);
  const before = await storedApi();

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Wartungsmodus', { exact: true }) })
    .click();
  const card = page.locator('.settings-section', { hasText: 'Wartungsmodus' });
  await card.getByLabel(/Begründung/).fill('Umstellung auf die neue App,\nbis ca. 18 Uhr');
  await expect(card.getByText('43/500 Zeichen')).toBeVisible();
  await card.getByRole('button', { name: 'Wartungsmodus einschalten' }).click();
  await askOk(page);
  await expect(page.locator('.maintenance-banner')).toContainText('Wartungsmodus aktiv – nur Admins können die App nutzen.');
  await expect(page.locator('.maintenance-banner')).toContainText('bis ca. 18 Uhr');
  await shot(page, '31-wartungsmodus-admin');
  // Im Wartungsmodus lädt die App nichts vorab (Issue #104), auch für Admins nicht: nur die geöffnete Ansicht.
  await page.reload();
  await expect(page.locator('.maintenance-banner')).toBeVisible();
  await page.waitForTimeout(3000);
  const prefetched = await page.evaluate(() =>
    performance
      .getEntriesByType('resource')
      .map((e) => decodeURIComponent(e.name))
      .filter((u) => /\/(?:api|kompanie-app)\/v1\/(news|gallery|documents|directory)\b/.test(u)),
  );
  expect(prefetched).toEqual([]);

  // Das Mitglied öffnet die App erneut: nur die Wartungsseite, die gespeicherten Daten bleiben.
  await member.reload();
  await expect(member.locator('.maintenance-page')).toContainText('Die App wird gerade gewartet. Bitte versuche es später noch einmal.');
  await expect(member.locator('.maintenance-reason')).toHaveText('Umstellung auf die neue App,\nbis ca. 18 Uhr');
  await expect(member.locator('.tabbar')).toHaveCount(0);
  await member.getByRole('button', { name: 'Erneut versuchen' }).click();
  await expect(member.getByText('Die Wartung läuft noch.')).toBeVisible();
  expect(await storedApi()).toBeGreaterThanOrEqual(before);
  await shot(member, '32-wartungsmodus-mitglied');

  // Admin beendet über das Banner; das Mitglied ist nach „Erneut versuchen“ wieder in der App.
  await page.locator('.maintenance-banner').getByRole('button', { name: 'Beenden' }).click();
  await expect(page.locator('.maintenance-banner')).toHaveCount(0);
  await member.getByRole('button', { name: 'Erneut versuchen' }).click();
  await expect(member.getByText('Vereinsabend')).toBeVisible();
  await expect(member.locator('.maintenance-page')).toHaveCount(0);
  await member.close();
});

test('Vorabversionen erhalten: nach dem Bestätigen der Rückfrage wird der Vorab-Kanal gespeichert', async ({ page }) => {
  // Die Testinstallation bekommt keine Updates über die App: Zustand so beantworten, als wäre sie dafür eingerichtet.
  let channel: 'early' | 'stable' = 'stable';
  const sent: unknown[] = [];
  await page.route('**/admin/status', async (route) => {
    const res = await route.fetch();
    const body = await res.json();
    body.updates = { ...body.updates, configured: true, channel };
    await route.fulfill({ response: res, json: body });
  });
  await page.route('**/admin/update', async (route) => {
    if (route.request().method() !== 'PATCH') return route.continue();
    const data = route.request().postDataJSON() as { channel?: 'early' | 'stable' };
    sent.push(data);
    if (data.channel) channel = data.channel;
    const res = await route.fetch({ method: 'GET' });
    const body = await res.json();
    await route.fulfill({ response: res, json: { ...body, configured: true, channel } });
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Zustand und Updates', { exact: true }) })
    .click();
  const box = page.getByLabel('Vorabversionen erhalten (zum Testen)');
  await expect(box).not.toBeChecked();

  // Abbrechen: nichts gespeichert, Haken bleibt aus
  await box.click();
  await askCancel(page);
  await expect(box).not.toBeChecked();
  expect(sent).toEqual([]);

  // Bestätigen: Vorab-Kanal gespeichert, Haken bleibt gesetzt
  await box.click();
  await askOk(page);
  await expect(box).toBeChecked();
  await expect(page.getByText('(Vorab-Kanal)')).toBeVisible();
  expect(sent).toEqual([{ channel: 'early' }]);

  // Ausschalten braucht keine Rückfrage
  await box.click();
  await expect(box).not.toBeChecked();
  expect(sent).toEqual([{ channel: 'early' }, { channel: 'stable' }]);
  // Eine Abfrage des Zustands, die beim Ende des Tests noch läuft, soll ihn nicht rot machen („Response has been disposed“).
  await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('Update-Paket hochladen: in Stücken, Version aus der Datei zeigen, nach Bestätigung einspielen', async ({ page }) => {
  // Die Testinstallation bekommt keine Updates über die App: Zustand und Hochladen so beantworten, als wäre sie eingerichtet.
  await page.route('**/admin/status', async (route) => {
    const res = await route.fetch();
    const body = await res.json();
    body.updates = { ...body.updates, configured: true };
    await route.fulfill({ response: res, json: body });
  });
  const chunks: number[] = [];
  const calls: string[] = [];
  let received = 0;
  await page.route('**/admin/update/upload**', async (route) => {
    const url = route.request().url();
    const data = route.request().postDataJSON() as Record<string, unknown>;
    if (url.endsWith('/upload')) {
      calls.push(`start ${data.size}`);
      return route.fulfill({ status: 201, json: { id: 'a'.repeat(32), chunk_size: 4, max_bytes: 100 } });
    }
    if (url.endsWith('/chunk')) {
      chunks.push(data.offset as number);
      received = (data.offset as number) + atob(data.data as string).length;
      return route.fulfill({ json: { received } });
    }
    calls.push(`${url.split('/').pop()} ${JSON.stringify(data)}`);
    if (url.endsWith('/check')) {
      return route.fulfill({ json: { version: '9.9.9.1', current: '0.1.0.1', major: false, older: false, released: false } });
    }
    if (url.endsWith('/install')) return route.fulfill({ json: { installed: '9.9.9.1' } });
    return route.fulfill({ json: { cancelled: true } });
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Zustand und Updates', { exact: true }) })
    .click();
  await page.getByText('Update-Paket hochladen').click();
  const input = page.locator('input[type=file][accept*=".zip"]');
  const pkg = { name: 'kompanie-app-standalone.zip', mimeType: 'application/zip', buffer: Buffer.from('PK\x03\x04abcdef') };

  // Abbrechen: Sitzung gelöscht, nichts eingespielt
  await input.setInputFiles(pkg);
  await expect(page.locator('.ask-dialog')).toContainText('Version 9.9.9.1 aus „kompanie-app-standalone.zip“ einspielen?');
  await expect(page.locator('.ask-dialog')).toContainText('noch nicht für alle freigegeben (Vorabversion)');
  await askCancel(page);
  await expect.poll(() => calls.at(-1)).toBe(`cancel {"upload":"${'a'.repeat(32)}"}`);
  expect(chunks).toEqual([0, 4, 8]);
  expect(calls.filter((c) => c.startsWith('install'))).toEqual([]);

  // Bestätigen: eingespielt, die App lädt neu
  chunks.length = 0;
  await input.setInputFiles(pkg);
  await askOk(page);
  await expect(page.getByText('Version 9.9.9.1 ist eingespielt.')).toBeVisible();
  expect(calls).toContain(`install {"upload":"${'a'.repeat(32)}","major":false,"without_drive":false}`);
  expect(chunks).toEqual([0, 4, 8]);
});

test('Nutzung: Admin sieht aktive Konten, Nutzung je Bereich und den Verlauf einer Person, schaltet die Erfassung je Person aus und an', async ({
  page,
  browser,
}) => {
  // Ein Mitglied nutzt die App (Termine, eigene Punkte).
  const member = await quietPage(browser);
  await login(member, 'mitglied1');
  await expect(member.getByText('Vereinsabend')).toBeVisible();
  await member.close();

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Nutzung', { exact: true }) })
    .click();
  await expect(page.getByRole('heading', { name: 'Aktive Personen je Tag' })).toBeVisible();
  const aktiv = page.locator('.stat', { hasText: 'Aktiv (24 Std.)' }).locator('.stat-value');
  await expect.poll(async () => Number(await aktiv.textContent())).toBeGreaterThanOrEqual(2);
  await expect(page.locator('.usage-bars li', { hasText: 'Allgemein' }).first()).toBeVisible();
  await shot(page, '33-nutzung');

  // Verlauf einer Person: nur Bereich, Aktion und Zeit
  const members = page.locator('.settings-section', { has: page.getByRole('heading', { name: 'Mitglieder', exact: true }) });
  await members.locator('.row', { hasText: 'zuletzt aktiv' }).first().click();
  await expect(page.locator('.usage-history li').first()).toContainText(/angesehen|angelegt|geändert|gelöscht|abgestimmt|angemeldet/);
  await page.keyboard.press('Escape');

  // Ausschalten löscht die Einträge je Person; die Liste der Mitglieder verschwindet, gezählt wird weiter.
  const schalter = page.getByLabel('Nutzung je Person erfassen (wer, wann, welcher Bereich)');
  // Der Schalter folgt dem Server (erst nach der Antwort umgelegt): klicken, dann auf den neuen Stand warten.
  await schalter.click();
  await askOk(page);
  await expect(schalter).not.toBeChecked();
  await expect(page.getByText('Ausgeschaltet: Die App zählt nur noch')).toBeVisible();
  await expect(members).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Als CSV-Datei herunterladen' })).toHaveCount(0);
  await schalter.click();
  await expect(schalter).toBeChecked();
  await expect(members).toBeVisible();
});

test('Passive: Liste aus einer Tabelle importieren, mit Kopfzeile unter dem Titel und Beitrag je Zahlungsart', async ({ page }) => {
  const id = Date.now().toString(36);
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/bereiche');
  const bereiche = page.locator('.settings-section', { hasText: 'Bereiche' }).first();
  const passive = bereiche.getByRole('checkbox', { name: /^Passive/ });
  if (!(await passive.isChecked())) {
    await passive.click();
    await expect(passive).toBeChecked();
  }
  await page.goto('/app/#/verwaltung/passive');
  await page.getByRole('button', { name: 'Tabelle importieren' }).click();
  await expect(page.getByRole('heading', { name: 'Passive importieren' })).toBeVisible();
  // Erfundene Daten: Titel über der Kopfzeile, Betrag in der Spalte der Zahlungsart, Datum am Anfang der Spalte „Info“
  const csv = [
    ';Stand: 01.11.2026',
    '',
    `Nachname;Vorname;Strasse;PLZ;Wohnort;Bar;PayPal;Info;Eintritt;Bemerkung`,
    `${id};Erika;Musterstr. 3;12345;Musterstadt;25;;;2023;Will keine Post`,
    `${id};Otto;;;;;25;12.03. per PayPal;vor 2014;`,
    `${id};Fritz;;;;;;;2099;Kommt erst noch`,
    ';Summe;;;;25;25;;;',
  ].join('\n');
  await page
    .getByLabel('Datei wählen (Excel .xlsx oder CSV)')
    .setInputFiles({ name: 'passive.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
  await page.getByRole('button', { name: 'Vorschau' }).click();
  await expect(page.getByRole('status')).toContainText('Neu: 3 Passive · davon mit Beitrag');
  await page.locator('.passive-import-columns').getByLabel('Bezahlt am').selectOption({ label: 'Info' });
  await page.getByRole('button', { name: 'Vorschau' }).click();
  await expect(page.locator('.office-import-rows')).toContainText('PayPal, 12.03.2026');
  await expect(page.getByRole('button', { name: 'Übernehmen' })).toBeDisabled();
  await page.getByRole('checkbox', { name: 'Zeilen mit Fehler überspringen' }).check();
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/passive-import.png`, fullPage: true });
  await page.getByRole('button', { name: 'Übernehmen' }).click();
  await expect(page.locator('.toast')).toContainText('3 Passive angelegt, 2 Zahlungen');
  // Die Liste zeigt nur die Namen; Antippen öffnet die Karte mit allen Angaben
  await expect(page.locator('.member-counts')).toContainText('noch nicht dabei');
  await page.getByLabel('Passiven suchen').fill(id);
  const erika = page.locator('.passive-list .card', { hasText: `${id}, Erika` });
  await expect(erika).not.toContainText('Will keine Post');
  await erika.click();
  const card = page.locator('.passive-card');
  await expect(card.getByRole('heading', { name: `Erika ${id}` })).toBeVisible();
  await expect(card).toContainText('Will keine Post');
  await expect(card).toContainText('2023');
  await expect(card.locator('.passive-payments')).toContainText('25,00');
  // Blättern zum nächsten der Liste (Fritz), dessen Eintritt in der Zukunft liegt: Beitrag nicht offen
  await card.getByRole('button', { name: 'Nächster Passiver' }).click();
  await expect(card.getByRole('heading', { name: `Fritz ${id}` })).toBeVisible();
  await expect(card.locator('.passive-payments')).toContainText('noch nicht dabei');
  await expect(card.locator('.passive-payments')).not.toContainText('offen');
  await card.getByRole('button', { name: '‹ Alle Passiven' }).click();
  await page.getByRole('button', { name: 'Filter nach Beitrag' }).click();
  await page.getByLabel('Zeigen').selectOption('open');
  await expect(page.locator('.passive-list .card', { hasText: `${id}, Fritz` })).toHaveCount(0);
  await page.getByLabel('Zeigen').selectOption('all');
  await page.locator('.passive-list .card', { hasText: `${id}, Otto` }).click();
  await expect(page.locator('.passive-card')).toContainText('vor 2014');
});

test('Anfragen auf einen Zugang: Liste nur mit Namen, Karte je Anfrage zum Blättern, nach dem Freigeben zurück', async ({ page }) => {
  // Anfragen stellt das Formular nur mit Zeitsperre; hier kommen sie vom Testserver-Ersatz (die API prüfen die HTTP-Tests).
  const request = (id: number, first: string, last: string, extra: Record<string, unknown> = {}) => ({
    id,
    name: `${first} ${last}`,
    first_name: first,
    last_name: last,
    email: `${first.toLowerCase()}@example.org`,
    username: first.toLowerCase(),
    username_taken: false,
    email_taken: false,
    message: '',
    created_at: '2026-11-10 08:00:00',
    email_confirmed: false,
    expires_at: '2026-12-10 08:00:00',
    matches: [],
    companies: [] as { id: number; name: string }[],
    company_choice: '',
    ...extra,
  });
  let requests = [request(9101, 'Zora', 'Zander'), request(9102, 'Anna', 'Ahrens', { message: 'Ich bin neu dabei.' })];
  // Mit dem Bereich Kompanien: Anna hat die zweite Kompanie gewählt
  const companies = [
    { id: 9201, name: 'Erste Testkompanie', active: true },
    { id: 9202, name: 'Zweite Testkompanie', active: true },
  ];
  requests[1] = { ...requests[1], companies: [{ id: 9202, name: 'Zweite Testkompanie' }], company_choice: 'company' };
  const approved: number[] = [];
  await page.addInitScript(() => {
    // „Zugang beantragen“ an, ohne die Einstellung der Testinstallation zu ändern
    let value: unknown;
    Object.defineProperty(window, 'KOMPANIE_CONFIG', {
      configurable: true,
      get: () => value,
      set: (v: Record<string, unknown> | undefined) => {
        value = v && { ...v, registration: true };
      },
    });
  });
  // Über den Kontext: Der Service Worker stellt Anfragen selbst, die sieht page.route nicht.
  await page.context().route('**/registrations', async (route) => {
    if (route.request().method() !== 'GET') return route.continue();
    await route.fulfill({ json: { requests, companies, default_role: 'member', email_confirmation: false, no_access_members: [] } });
  });
  await page.context().route('**/registrations/*/approve', async (route) => {
    const id = Number(/registrations\/(\d+)\/approve/.exec(route.request().url())![1]);
    const r = requests.find((x) => x.id === id)!;
    approved.push(id);
    requests = requests.filter((x) => x.id !== id);
    await route.fulfill({ json: { member: { id: 1, name: r.name }, linked: false, mailed: false } });
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Anfragen');
  await expect(page.locator('.member-counts')).toHaveText('2 offene Anfragen');
  // Nur die Namen, nach Nachnamen sortiert; Nachricht und Formular erst auf der Karte
  const rows = page.locator('.registration-list .card .row-title');
  await expect(rows).toHaveText(['Ahrens, Anna', 'Zander, Zora']);
  await expect(page.getByText('Ich bin neu dabei.')).toHaveCount(0);
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/anfragen-liste.png`, fullPage: true });
  await page.getByLabel('Anfragen suchen').fill('zora');
  await expect(rows).toHaveText(['Zander, Zora']);
  await page.getByLabel('Anfragen suchen').fill('');
  await rows.filter({ hasText: 'Ahrens, Anna' }).click();
  const card = page.locator('.registration-card');
  await expect(card.getByRole('heading', { name: 'Anna Ahrens' })).toBeVisible();
  await expect(card.locator('.registration-details')).toContainText('Ich bin neu dabei.');
  await expect(card.locator('.registration-details')).toContainText('anna@example.org');
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/anfrage-karte.png`, fullPage: true });
  // Kompanie zuordnen: eingeklappt mit der gewählten Kompanie, aufgeklappt alle mit Haken an der gewählten
  const assign = card.locator('.registration-companies');
  await expect(assign.locator('.registration-companies-summary')).toHaveText('Zweite Testkompanie');
  await expect(assign.getByRole('checkbox', { name: 'Erste Testkompanie' })).toBeHidden();
  await assign.getByRole('button', { name: 'Kompanie zuordnen' }).click();
  await expect(assign.getByRole('checkbox', { name: 'Zweite Testkompanie' })).toBeChecked();
  await assign.getByRole('checkbox', { name: 'Erste Testkompanie' }).check();
  await assign.getByRole('button', { name: 'Kompanie zuordnen' }).click();
  await expect(assign.locator('.registration-companies-summary')).toHaveText('Erste Testkompanie, Zweite Testkompanie');
  // Blättern zur nächsten Anfrage der Liste
  await card.getByRole('button', { name: 'Nächste Anfrage' }).click();
  await expect(card.getByRole('heading', { name: 'Zora Zander' })).toBeVisible();
  await expect(card).toContainText('2 / 2');
  await card.getByRole('button', { name: 'Freigeben', exact: true }).click();
  await expect(page.locator('.toast')).toContainText('Zora Zander ist freigegeben');
  expect(approved).toEqual([9101]);
  // Zurück in der Liste, ohne die freigegebene Anfrage
  await expect(page.locator('.member-counts')).toHaveText('1 offene Anfrage');
  await expect(rows).toHaveText(['Ahrens, Anna']);
});

test('Kacheln anordnen: ziehen, Breite, Tastatur, je Konto gespeichert, Zurück-Taste, zurücksetzen', async ({ page }) => {
  const grid = page.locator('.admin-tiles');
  const tile = (id: string) => grid.locator(`li[data-tile="${id}"]`);
  /** Kacheln in der Reihenfolge im Raster (ohne freie Felder): Kennung@Spalte+Breite/Zeile */
  const layout = () =>
    grid.locator('li[data-tile]').evaluateAll((els) =>
      els.map((e) => {
        const s = (e as HTMLElement).style;
        return `${(e as HTMLElement).dataset.tile}@${s.gridColumn.replace(' / span ', '+')}/${s.gridRow}`;
      }),
    );
  // Kurz nach dem Öffnen lädt die App bei einer neueren Seite einmal selbst neu (pageUpdate.ts): Ein Ablesen mitten darin
  // bricht mit einem Fehler ab. toPass versucht es dann erneut, expect.poll nicht.
  const expectLayout = (want: string[]) =>
    expect(async () => {
      expect(await layout()).toEqual(want);
    }).toPass({ timeout: 15_000 });
  const id = (entry: string | undefined) => entry?.split('@')[0] ?? '';
  const put = () => page.waitForResponse((r) => r.url().includes('/me/tiles') && r.request().method() === 'PUT');

  // Hoch genug, dass Kachel und freies Feld zugleich zu sehen sind (Ziehen ohne Mitscrollen)
  const size = page.viewportSize()!;
  await page.setViewportSize({ width: size.width, height: 1600 });
  await login(page, 'verwalter');
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect(tile('mitglieder')).toBeVisible();
  const before = await layout();
  expect(before.length).toBeGreaterThan(2);
  const [first, second] = [id(before[0]), id(before[1])];
  // Ohne Anordnung: der Reihe nach, zwei Spalten am Handy
  expect(before.slice(0, 2)).toEqual([`${first}@1+1/1`, `${second}@2+1/1`]);
  // Der Knopf steht unter den Kacheln, der Bearbeiten-Hinweis darüber
  const arrangeBox = await page.getByRole('button', { name: 'Kacheln anordnen' }).boundingBox();
  const gridBox = await grid.boundingBox();
  expect(arrangeBox!.y).toBeGreaterThanOrEqual(gridBox!.y + gridBox!.height);

  await page.getByRole('button', { name: 'Kacheln anordnen' }).click();
  const hintBox = await page.locator('.tile-arrange').boundingBox();
  expect(hintBox!.y + hintBox!.height).toBeLessThanOrEqual((await grid.boundingBox())!.y);
  // Im Bearbeiten-Modus ist die Kachel selbst nicht bedienbar
  await expect(tile(first).locator('.tile-body')).toHaveAttribute('inert', '');
  // Erste Kachel mit der Maus in die freie Zeile unten ziehen
  const slot = grid.locator('li.tile-slot').last();
  const to = (await slot.boundingBox())!;
  const from = (await tile(first).locator('.tile-handle').boundingBox())!;
  let saved = put();
  await page.mouse.move(from.x + from.width / 2, from.y + 20);
  await page.mouse.down();
  await page.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 6 });
  await page.mouse.up();
  expect((await saved).status()).toBe(200);
  expect(id((await layout()).at(-1))).toBe(first);
  // Zweite Kachel breiter: ganze Zeile, breiter geht dann nicht mehr
  saved = put();
  await tile(second).locator('.tile-size button').last().click();
  expect((await saved).status()).toBe(200);
  expect((await layout())[0]).toBe(`${second}@1+2/1`);
  await expect(tile(second).locator('.tile-size button').last()).toBeDisabled();
  // Tastatur: die nächste Kachel (erste der zweiten Zeile) mit Pfeil rechts eine Spalte weiter
  const third = id((await layout())[1]);
  saved = put();
  await tile(third).locator('.tile-handle').focus();
  await page.keyboard.press('ArrowRight');
  await saved;
  expect((await layout()).find((l) => l.startsWith(`${third}@`))).toBe(`${third}@2+1/2`);
  await expect(tile(third).locator('.tile-handle')).toBeFocused();
  // Zurück-Taste beendet das Anordnen, die Seite bleibt
  await page.goBack();
  await expect(page.getByRole('button', { name: 'Fertig' })).toHaveCount(0);
  await expect(page).toHaveURL(/#\/verwaltung$/);
  const arranged = await layout();

  // Bleibt nach dem Neuladen; gilt nur für dieses Konto
  await page.reload();
  await expectLayout(arranged);
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect.poll(async () => (await layout())[0]?.split('@')[1]).toBe('1+1/1');

  // Zurücksetzen: wieder die Vorgabe
  await login(page, 'verwalter');
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expectLayout(arranged);
  await page.getByRole('button', { name: 'Kacheln anordnen' }).click();
  const removed = page.waitForResponse((r) => r.url().includes('/me/tiles') && r.request().method() === 'DELETE');
  await page.locator('.tile-arrange').getByRole('button', { name: 'Zurücksetzen' }).click();
  await askOk(page);
  expect((await removed).status()).toBeLessThan(300);
  await expectLayout(before);
  await page.getByRole('button', { name: 'Fertig' }).click();
  await page.reload();
  await expectLayout(before);
});

test('Kacheln: Admin legt ein Raster als Vorgabe für alle fest, gilt ohne eigene Anordnung, Vorgabe löschen', async ({ page }) => {
  const grid = page.locator('.admin-tiles');
  const tile = (id: string) => grid.locator(`li[data-tile="${id}"]`);
  const placeOf = async (id: string) => {
    const s = await tile(id).evaluate((e) => (e as HTMLElement).style);
    return `${s.gridColumn.replace(' / span ', '+')}/${s.gridRow}`;
  };
  const response = (method: string, path: string) => page.waitForResponse((r) => r.url().includes(path) && r.request().method() === method);

  await login(page, 'verwalter');
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect(tile('mitglieder')).toBeVisible();
  // Für alle ohne Vorgabe: der Reihe nach, Breite 1; der Verwalter sieht den Knopf für die Vorgabe nicht
  expect(await placeOf('mitglieder')).toMatch(/\+1\//);
  await page.getByRole('button', { name: 'Kacheln anordnen' }).click();
  await expect(page.getByRole('button', { name: 'Als Vorgabe für alle' })).toHaveCount(0);
  await page.getByRole('button', { name: 'Fertig' }).click();

  // Admin: Mitglieder breiter (eigene Anordnung), dann als Vorgabe für alle
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect(tile('mitglieder')).toBeVisible();
  await page.getByRole('button', { name: 'Kacheln anordnen' }).click();
  let saved = response('PUT', '/me/tiles');
  await tile('mitglieder').locator('.tile-size button').last().click();
  await saved;
  saved = response('PUT', '/admin/tiles');
  await page.getByRole('button', { name: 'Als Vorgabe für alle' }).click();
  await askOk(page);
  expect((await saved).status()).toBe(200);
  await expect(page.getByRole('button', { name: 'Vorgabe löschen' })).toBeVisible();
  await page.getByRole('button', { name: 'Fertig' }).click();

  // Verwalter ohne eigene Anordnung bekommt die Vorgabe: Mitglieder zwei Spalten breit
  await login(page, 'verwalter');
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect.poll(() => placeOf('mitglieder')).toBe('1+2/1');

  // Vorgabe löschen: wieder der Reihe nach
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await page.getByRole('button', { name: 'Kacheln anordnen' }).click();
  const removed = response('DELETE', '/admin/tiles');
  await page.getByRole('button', { name: 'Vorgabe löschen' }).click();
  await askOk(page);
  expect((await removed).status()).toBe(200);
  await expect(page.getByRole('button', { name: 'Vorgabe löschen' })).toHaveCount(0);
  const own = response('DELETE', '/me/tiles');
  await page.locator('.tile-arrange').getByRole('button', { name: 'Zurücksetzen' }).click();
  await askOk(page);
  await own;
  await page.getByRole('button', { name: 'Fertig' }).click();
  await login(page, 'verwalter');
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect(tile('mitglieder')).toBeVisible();
  await expect.poll(() => placeOf('mitglieder')).toMatch(/\+1\//);
});

test('Kacheln: am Computer 5 Spalten auf Kachel-Seiten (904 px), andere Seiten über die ganze Breite', async ({ page }) => {
  const columns = () => page.locator('.admin-tiles').evaluate((e) => getComputedStyle(e).gridTemplateColumns.split(' ').length);
  const width = () => page.locator('.content').evaluate((e) => e.getBoundingClientRect().width);
  await page.setViewportSize({ width: 1280, height: 800 });
  await login(page, 'verwalter');
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await expect(page.locator('.admin-tiles li').first()).toBeVisible();
  await expect.poll(columns).toBe(5);
  expect(await width()).toBe(904);
  await page.goto('/app/#/termine');
  await expect(page.locator('.admin-tiles')).toHaveCount(0);
  await expect.poll(width).toBeGreaterThan(1150);
  // Schmaleres Fenster unter 900 px: Inhalt wie bisher 640 px, 3 Spalten
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  await page.setViewportSize({ width: 880, height: 800 });
  await expect.poll(columns).toBe(3);
});
