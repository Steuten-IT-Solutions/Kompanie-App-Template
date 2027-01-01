// Gemeinsames der E2E-Tests in diesem Ordner: Anmeldung, Wege durch die App, Prüfhilfen.
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { expect, test as base, type Browser, type Locator, type Page } from '@playwright/test';
import { quietPushHint } from '../pushHintQuiet';

// Jeder Test: Fenster „Nichts mehr verpassen“ als iPhone ausblenden (pushHintQuiet.ts).
/** Eigene Seite in einem neuen Browser-Kontext (zweite Person), ebenfalls ohne das Fenster. */
export async function quietPage(browser: Browser): Promise<Page> {
  const p = await browser.newPage();
  await quietPushHint(p);
  return p;
}

export const test = base.extend({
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

export const PASSWORD = process.env.KOMPANIE_TEST_PASSWORD ?? 'test1234';
export const ADMIN_PASSWORD = process.env.KOMPANIE_ADMIN_PASSWORD ?? 'admin';
export const SHOTS = process.env.KOMPANIE_SCREENSHOT_DIR;
/** Tab für Punkte und Strafen */
export const MANAGER = 'Verwaltung';

/** Bereiche, die unter „Einrichtungen“ stehen, sobald es davon mindestens zwei gibt. */
export const SETUP = ['Punktekatalog', 'Dienstgrade', 'Titel', 'Ämter', 'Kompanien', 'Sponsoren', 'Seiten'];

/** Startseite der Verwaltung (Tab unten) öffnen und dort den Knopf eines Bereichs wählen (ggf. über „Einrichtungen“). */
export async function adminMenu(page: Page, name: string) {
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
export async function openTranslationGroup(card: Locator, group: string) {
  const details = card.locator('details.translation-group', {
    has: card.page().locator('summary .row-title').getByText(group, { exact: true }),
  });
  if (!(await details.evaluate((d: HTMLDetailsElement) => d.open))) await details.locator('summary').click();
}

export async function translateName(page: Page, group: string, source: string, text: string) {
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
export async function translateContent(page: Page, group: string, fields: Record<string, string>) {
  await openLanguages(page);
  const card = page.locator('#einstellungen-uebersetzungen');
  await openTranslationGroup(card, group);
  for (const [label, text] of Object.entries(fields)) await card.getByLabel(label).fill(text);
  await card.getByRole('button', { name: /^Speichern/ }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  return card;
}

/** Einstellungen → Sprachen öffnen; ist sie schon offen, neu laden (dieselbe Adresse noch einmal öffnen hieße „Zurück“). */
export async function openLanguages(page: Page) {
  if (page.url().endsWith('#/einstellungen/sprachen')) await page.reload();
  else await page.goto('/app/#/einstellungen/sprachen');
}

/** „Intern“ (Tab unten) öffnen und dort den Knopf eines Bereichs wählen (Mitglieder oder Dokumente). */
export async function internMenu(page: Page, name: string) {
  await page.locator('.tabbar').getByRole('button', { name: 'Intern' }).click();
  await page.getByRole('navigation', { name: 'Intern' }).getByRole('button', { name, exact: true }).click();
}

/** Bereich unter „Meins“ wählen (Tabs mit Symbolen). */
export async function meinsMenu(page: Page, name: string) {
  const tab = page.locator('.meins-menu').getByRole('button', { name, exact: true });
  await tab.click();
  await expect(tab).toHaveAttribute('aria-current', 'page');
}

/** Konto öffnen: „Meins“ und dort „Konto“ (ohne eigene Daten unter „Meins“ steht das Konto gleich da). */
export async function openKonto(page: Page) {
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Meins');
  const menu = page.locator('.meins-menu');
  const logout = page.getByRole('button', { name: 'Abmelden' });
  await expect(menu.or(logout)).toBeVisible();
  if (await menu.count()) await meinsMenu(page, 'Konto');
  await expect(logout).toBeVisible();
}

/** Auf der Konto-Seite einen Bereich aufklappen (alle beginnen eingeklappt); bleibt offen, wenn er es schon ist. */
export async function kontoBereich(page: Page, name: string) {
  const toggle = page.locator('.account-fold > h3').getByRole('button', { name, exact: true });
  if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
}

/** Auf der Seite eines Mitglieds in der Verwaltung „Konto und Rolle“ aufklappen (ganz unten). */
export async function memberAccount(page: Page) {
  const toggle = page.locator('.member-account .fold-toggle');
  if ((await toggle.getAttribute('aria-expanded')) === 'false') await toggle.click();
}
/** Auf der Seite eines Mitglieds die Kachel „Offen“ antippen: Fenster mit Formular und Einträgen der Kasse. */
export async function memberPenalties(page: Page) {
  await page.locator('.member-stats .stat-button', { hasText: 'Offen' }).click();
  await expect(page.getByRole('dialog', { name: 'Kasse' })).toBeVisible();
}
/** Zählt beantwortete Aufrufe zum Speichern einer Reihenfolge (PUT …/order), um vor dem Neuladen darauf zu warten. */
export function countOrderSaves(page: Page, path: string) {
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
export async function chooseRights(scope: Locator, keep: RegExp[]) {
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
export const CANDIDATE_RIGHTS = [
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
export const SPIESS = 'Spieß';
export const STANDALONE = process.env.KOMPANIE_VARIANT === 'standalone';

/** Anmeldeformular: wp-login.php bzw. das Formular der App. */
export async function fillLogin(page: Page, user: string, password: string) {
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

export async function login(page: Page, user: string, password = PASSWORD) {
  await page.context().clearCookies();
  await page.goto('/app/');
  // Gäste sehen die öffentliche Ansicht; angemeldet wird über den Knopf in der Kopfleiste.
  await page.locator('.topbar').getByRole('button', { name: 'Login' }).click();
  await fillLogin(page, user, password);
  await expect(page).toHaveURL(/\/app\/?(#.*)?$/);
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
}

/**
 * Warten, bis der Service Worker die Seite steuert und die App mit der Anmeldung läuft. Nach dem ersten Neuladen zeigt er
 * kurz noch die abgemeldete Seite, und die App lädt dann selbst neu (pageUpdate.ts). waitForFunction übersteht das;
 * page.evaluate bräche mittendrin ab.
 */
export async function appReady(page: Page) {
  await page.waitForFunction(() => !!navigator.serviceWorker.controller && !!window.KOMPANIE_CONFIG?.user, undefined, {
    timeout: 15_000,
  });
}

/**
 * „+ Block einfügen“ in `scope` antippen und im Fenster die Blockart `type` wählen.
 * Die Kacheln tragen die Blockart in data-kind, weil der Name (z. B. Sponsoren) aus der Konfiguration kommen kann.
 */
export async function insertBlock(scope: Locator, label: string, type: string) {
  await scope.getByRole('button', { name: label, exact: true }).click();
  const dialog = scope.page().getByRole('dialog', { name: 'Block einfügen' });
  await dialog.locator(`.block-kind[data-kind="${type}"]`).click();
  await expect(dialog).toHaveCount(0);
}

/** Den aufgeklappten Block nur Mitgliedern zeigen (Rubrik „Wer sieht den Block?“). */
export async function onlyMembers(scope: Locator) {
  const block = scope.locator('.block-item.is-open');
  await block.locator('.block-part-toggle', { hasText: 'Wer sieht den Block?' }).click();
  await block.getByLabel('Nur Mitglieder').check();
  await expect(block.locator('.badge')).toHaveText('nur Mitglieder');
}

/** Einmalcode wie aus einer Authenticator-App (TOTP, RFC 6238) zu einem Base32-Schlüssel. */
export function totp(secret: string): string {
  const bits = [...secret].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g)!.map((b) => parseInt(b, 2)));
  const step = Buffer.alloc(8);
  step.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
  const hash = createHmac('sha1', key).update(step).digest();
  const number = hash.readUInt32BE(hash[19] & 0x0f) & 0x7fffffff;
  return String(number % 1_000_000).padStart(6, '0');
}

export async function shot(page: Page, name: string) {
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/${name}.png` });
}

/** Senkrechter Abstand zwischen der Unterkante von a und der Oberkante von b (Pixel). */
export async function gapBetween(a: Locator, b: Locator): Promise<number> {
  const [ra, rb] = [await a.boundingBox(), await b.boundingBox()];
  return Math.round(rb!.y - (ra!.y + ra!.height));
}

/**
 * Kleinster senkrechter Abstand zwischen zwei untereinander stehenden, sichtbaren Kindern von `scope` (Pixel). Bausteine
 * im normalen Fluss (Liste, Knopf, Feld, Zwischenzeile) dürfen nicht aneinanderkleben; erwartet sind mindestens 12 px.
 */
export async function smallestStackGap(scope: Locator): Promise<{ gap: number; between: string }> {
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
export async function shotsNarrowAndWide(page: Page, name: string) {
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

/** Waagerecht über den Namen auf der Seite eines Mitglieds wischen (Touch-Ereignisse über CDP, wie ein Finger). */
export async function swipe(page: Page, dx: number) {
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

/**
 * Anfragen nach den Daten von Personen: einzeln (members/<id>, nicht Unterseiten wie members/<id>/points) oder mehrere
 * auf einmal beim Vorladen (members/details?ids=…).
 */
export const MEMBER_DETAIL = /members\/(?:\d+(?![\w/])|details(?![\w/]))/;

/** Ids, nach denen eine solche Anfrage fragt. */
export function memberIds(url: string): string[] {
  const single = /members\/(\d+)(?![\w/])/.exec(url);
  if (single) return [single[1]];
  if (!MEMBER_DETAIL.test(url)) return [];
  return (new URL(url).searchParams.get('ids') ?? '').split(',').filter(Boolean);
}

/** Kleines gültiges PNG (1 × 1 Pixel) zum Hochladen. */
/** Kurzes WebM-Video (2 Sekunden, 160 × 90), Issue #350 */
export const WEBM = {
  name: 'clip.webm',
  mimeType: 'video/webm',
  buffer: readFileSync(new URL('../../../../tests/fixtures/galerie-video.webm', import.meta.url)),
};

export const PNG = {
  name: 'foto.png',
  mimeType: 'image/png',
  buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', 'base64'),
};

/** Navigation per API zurücksetzen (Standardnavigation, ohne eigene Namen und Startseiten), falls ein Test mittendrin scheitert. */
export async function resetNavigation(page: Page) {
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

/**
 * Headless-Chromium hat keinen Push-Dienst: Erlaubnis und PushManager nachbilden. Das Abo hat einen echten
 * P-256-Schlüssel (der Server prüft ihn) und liegt im localStorage, damit es ein Neuladen übersteht.
 */
export async function fakePush(page: Page) {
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

/**
 * In der Großansicht der Galerie waagerecht wischen (Touch über CDP, wie ein Finger), um die Mitte des Bildschirms oder
 * um die Stelle at. hold: Finger liegen lassen; release() hebt ihn ab.
 */
export async function lightboxSwipe(page: Page, dx: number, hold = false, at?: { x: number; y: number }) {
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

/** Karte einer Nachricht über ihre Kennung (beim Bearbeiten steht der Titel in einem Feld, nicht mehr als Text). */
export async function boardCard(page: Page, title: string): Promise<Locator> {
  const id = await page.locator('.board-card', { hasText: title }).first().getAttribute('data-focus-id');
  return page.locator(`.board-card[data-focus-id="${id}"]`);
}

/**
 * Geänderte Nachricht speichern und warten, bis der Server die Änderung bestätigt hat. Nur auf den Hinweis „Nachricht
 * geändert“ zu warten reicht nicht: Der von der vorigen Änderung steht evtl. noch da (3,5 s, gleicher Text), und ein
 * anderes Gerät, das gleich danach lädt, bekäme sonst noch den Stand davor.
 */
export async function saveBoardCard(page: Page, card: Locator) {
  const saved = page.waitForResponse((r) => r.request().method() === 'PATCH' && decodeURIComponent(r.url()).includes('/board/'));
  await card.getByRole('button', { name: 'Speichern' }).click();
  expect((await saved).ok()).toBe(true);
  await expect(page.locator('.toast')).toHaveText('Nachricht geändert');
}

/** Neue Nachricht am Brett schreiben (Titel, Text im Editor) und veröffentlichen; der Bestätigungsdialog wird angenommen. */
export async function postBoard(page: Page, title: string, text: string) {
  const form = page.locator('.board-form');
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Text der Nachricht').fill(text);
  await form.getByRole('button', { name: 'Veröffentlichen' }).click();
  await expect(page.locator('.board-card', { hasText: title })).toBeVisible();
}
