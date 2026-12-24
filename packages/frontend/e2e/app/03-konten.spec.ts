import { expect } from '@playwright/test';
import { strToU8, zipSync } from 'fflate';
import { askOk } from '../ask';
import {
  test,
  ADMIN_PASSWORD,
  MANAGER,
  adminMenu,
  internMenu,
  openKonto,
  memberAccount,
  countOrderSaves,
  chooseRights,
  CANDIDATE_RIGHTS,
  login,
  shot,
  shotsNarrowAndWide,
  PNG,
} from './helpers';

test.describe.configure({ mode: 'serial' });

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
  // Kurz nach dem Öffnen lädt die App bei einer neueren Seite einmal selbst neu (pageUpdate.ts): Ein Ablesen mitten darin
  // bricht mit einem Fehler ab. toPass versucht es dann erneut, expect.poll nicht.
  await expect(async () => expect(await titles()).toEqual(['Gast', 'Anwärter', 'Mitglied'])).toPass({ timeout: 15_000 });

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
