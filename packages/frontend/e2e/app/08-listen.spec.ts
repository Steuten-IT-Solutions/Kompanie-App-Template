import { readFileSync } from 'node:fs';
import { expect } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, SHOTS, adminMenu, internMenu, login, shot, gapBetween, shotsNarrowAndWide } from './helpers';

test.describe.configure({ mode: 'serial' });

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
