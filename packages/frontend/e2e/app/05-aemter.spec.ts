import { expect } from '@playwright/test';
import { askCancel, askOk } from '../ask';
import { test, ADMIN_PASSWORD, SHOTS, adminMenu, login, shot, gapBetween, shotsNarrowAndWide, PNG } from './helpers';

test.describe.configure({ mode: 'serial' });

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
  // Die Meldung kann noch die der ersten Amtszeit sein; gespeichert ist erst, wenn das Formular zu ist.
  await expect(form).toHaveCount(0);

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
