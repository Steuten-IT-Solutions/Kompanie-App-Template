import { expect } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, SHOTS, MANAGER, adminMenu, login } from './helpers';

test.describe.configure({ mode: 'serial' });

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
  // (ohne Jahr, es gilt das laufende; der 1. Januar liegt nie in der Zukunft, das lehnte der Import ab)
  const csv = [
    ';Stand: 01.11.2026',
    '',
    `Nachname;Vorname;Strasse;PLZ;Wohnort;Bar;PayPal;Info;Eintritt;Bemerkung`,
    `${id};Erika;Musterstr. 3;12345;Musterstadt;25;;;2023;Will keine Post`,
    `${id};Otto;;;;;25;01.01. per PayPal;vor 2014;`,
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
  await expect(page.locator('.office-import-rows')).toContainText(`PayPal, 01.01.${new Date().getFullYear()}`);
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
