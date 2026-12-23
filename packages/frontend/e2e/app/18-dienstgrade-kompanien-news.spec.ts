import { expect, type Locator } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, adminMenu, meinsMenu, login, shot, PNG } from './helpers';

test.describe.configure({ mode: 'serial' });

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
