import { expect } from '@playwright/test';
import { test, ADMIN_PASSWORD, adminMenu, internMenu, meinsMenu, login, shot } from './helpers';

test.describe.configure({ mode: 'serial' });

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
