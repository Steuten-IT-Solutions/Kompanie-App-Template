import { expect, type Page } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, adminMenu, login, insertBlock, onlyMembers, shot, PNG } from './helpers';

test.describe.configure({ mode: 'serial' });

/** Karte mit dem Plus am Ende der Liste antippen; gibt das Formular „Neue Seite“ zurück. */
async function newPage(page: Page) {
  await page.locator('.page-admin-list').getByRole('button', { name: 'Neue Seite' }).click();
  return page.locator('form', { has: page.getByRole('heading', { name: 'Neue Seite' }) });
}

test('Eigene Seiten (Issue #287): anlegen öffentlich und nur für Mitglieder, je Seite ein Punkt der Navigation, Gast sieht nur die öffentliche, löschen', async ({
  page,
}) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = await newPage(page);
  await form.getByLabel('Titel').fill('Anfahrt');
  await form.getByLabel('Für wen?').selectOption({ label: 'Alle, auch ohne Anmeldung' });
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Über die Brücke und dann links.');
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  // Danach ist das Formular wieder zu, die Karte mit dem Plus öffnet ein leeres
  await expect(form).toHaveCount(0);
  await newPage(page);
  await form.getByLabel('Titel').fill('Uniform');
  await expect(form.getByLabel('Für wen?')).toHaveValue('members');
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Nur intern.');
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Seite angelegt');
  const row = (title: string) =>
    page.locator('.page-admin-list .row', { has: page.locator('.row-title', { hasText: new RegExp(`^${title}\\s*(nur Mitglieder)?$`) }) });
  await expect(row('Uniform')).toContainText('nur Mitglieder');
  await expect(row('Anfahrt')).not.toContainText('nur Mitglieder');
  await expect(row('Anfahrt')).toContainText('Zuletzt geändert');
  // Bearbeiten: Titel ändern
  await row('Anfahrt').getByRole('button', { name: 'Bearbeiten' }).click();
  const edit = page.locator('.page-admin-list form');
  // Beim Bearbeiten steht weder ein zweites Formular noch die Karte „Neue Seite“ darunter, und die Felder haben Abstand zum Rand
  await expect(page.locator('form', { has: page.getByLabel('Für wen?') })).toHaveCount(1);
  await expect(page.getByRole('button', { name: 'Neue Seite' })).toHaveCount(0);
  await expect(edit).toHaveCSS('padding-left', '16px');
  await expect(edit.getByRole('textbox', { name: 'Text', exact: true })).toContainText('Über die Brücke');
  await edit.getByLabel('Titel').fill('Anfahrt und Parken');
  await edit.getByRole('button', { name: 'Speichern', exact: true }).click();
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
  const form = await newPage(page);
  // Eine neue Seite beginnt mit einem Textblock.
  const blocks = form.locator('.block-item');
  await expect(blocks).toHaveCount(1);
  const open = form.getByRole('button', { name: '+ Block einfügen', exact: true });
  const dialog = page.getByRole('dialog', { name: 'Block einfügen' });
  await open.click();
  await expect(dialog.locator('.block-kind')).toHaveCount(16);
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
  ).toEqual(['text', 'image', 'album', 'document', 'news']);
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
  const form = await newPage(page);
  await form.getByLabel('Titel').fill('Festprogramm');
  await form.getByLabel('Für wen?').selectOption({ label: 'Alle, auch ohne Anmeldung' });
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Herzlich willkommen.');
  // Countdown darunter, ein Jahr im Voraus
  await insertBlock(form, '+ Block einfügen', 'countdown');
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
  await onlyMembers(form);
  await form.getByRole('textbox', { name: 'Text', exact: true }).last().fill('Treffpunkt intern.');
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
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

test('Blöcke als Liste: nur einer offen, per Griff und Tasten verschieben, dazwischen einfügen, fehlende Angabe klappt auf', async ({
  page,
}) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = await newPage(page);
  await form.getByLabel('Titel').fill('Reihenfolge');
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
  await insertBlock(form, '+ Block einfügen', 'notice');
  await form.getByLabel('Hinweis', { exact: true }).fill('Mitte.');
  await insertBlock(form, '+ Block einfügen', 'countdown');
  const items = form.locator('.block-item');
  const names = form.locator('.block-item-text > strong');
  await expect(names).toHaveText(['Text', 'Hinweis-Kasten', 'Countdown']);
  await expect(form.locator('.block-item.is-open')).toHaveCount(1);
  await expect(items.first()).toContainText('Oben.');

  // Countdown ohne Datum: eingeklappt, Speichern klappt ihn samt Rubrik wieder auf
  await form.locator('.block-part-toggle', { hasText: 'Aussehen' }).click();
  await items.last().locator('.block-item-toggle').click();
  await expect(form.locator('.block-item.is-open')).toHaveCount(0);
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
  const date = items.last().locator('input[type="date"]').first();
  await expect(date).toBeVisible();
  await expect(date).toBeFocused();
  await items.last().locator('.block-item-toggle').click();

  // Ziehen: den letzten Block am Griff ganz nach oben
  const handles = form.locator('.drag-handle');
  await expect(handles).toHaveCount(3);
  await handles.last().scrollIntoViewIfNeeded();
  const from = (await handles.last().boundingBox())!;
  const to = (await handles.first().boundingBox())!;
  await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
  await page.mouse.down();
  await page.mouse.move(to.x + to.width / 2, to.y - 4, { steps: 8 });
  await page.mouse.up();
  await expect(names).toHaveText(['Countdown', 'Text', 'Hinweis-Kasten']);
  // Mit der Tastatur wieder eine Stelle nach unten; der Griff behält den Fokus
  await handles.first().focus();
  await page.keyboard.press('ArrowDown');
  await expect(names).toHaveText(['Text', 'Countdown', 'Hinweis-Kasten']);
  await expect(handles.nth(1)).toBeFocused();
  // Vor dem zweiten Block einfügen
  await form.getByRole('button', { name: 'Block hier einfügen' }).nth(1).click();
  await page.locator('.block-kind[data-kind="divider"]').click();
  await expect(names).toHaveText(['Text', 'Trennlinie', 'Countdown', 'Hinweis-Kasten']);
});

test('Eigene Seiten: Knopf mit Link und Nächste Termine, Gast sieht beide', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = await newPage(page);
  const title = `Mitmachen ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Für wen?').selectOption({ label: 'Alle, auch ohne Anmeldung' });
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Sei dabei.');
  await insertBlock(form, '+ Block einfügen', 'button');
  await form.getByLabel('Beschriftung').fill('Zu den Terminen');
  await form.locator('.block-button-fields input[inputmode="url"]').fill('#/termine');
  await insertBlock(form, '+ Block einfügen', 'events');
  await form.getByLabel('Überschrift (optional)').fill('Demnächst');
  await form.getByLabel('Wie viele Termine').fill('2');
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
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
  const form = await newPage(page);
  const title = `Hinweise ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
  await insertBlock(form, '+ Block einfügen', 'notice');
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
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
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
    const form = await newPage(page);
    await form.getByLabel('Titel').fill(title);
    await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
    await insertBlock(form, '+ Block einfügen', 'sponsors');
    await form.locator('.block-item').last().getByLabel('Überschrift (optional)').fill('Mit Dank an');
    await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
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
  const form = await newPage(page);
  const title = `Anfahrt ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
  await insertBlock(form, '+ Block einfügen', 'map');
  await form.locator('.block-map-fields input').nth(1).fill('Am Markt 1, 12345 Musterstadt');
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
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
  const form = await newPage(page);
  const title = `Bild ${Date.now().toString(36)}`;
  await form.getByLabel('Titel').fill(title);
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Oben.');
  await insertBlock(form, '+ Block einfügen', 'image');
  const fields = form.locator('.block-image-fields');
  await fields.getByLabel('Bild', { exact: true }).setInputFiles(PNG);
  await expect(fields.locator('.block-image-preview')).toBeVisible();
  await fields.getByLabel('Bildunterschrift (optional)').fill('Unser Plakat');
  await fields.getByLabel('Beschreibung für Screenreader (optional)').fill('Plakat zum Fest');
  await fields.getByLabel('Größe').selectOption('small');
  await form.getByRole('button', { name: 'Anlegen', exact: true }).click();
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

test('Eigene Seiten: Entwurf sieht nur die Pflege, Änderung als Entwurf, veröffentlichen, verwerfen, zurückziehen', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Seiten');
  const form = await newPage(page);
  await form.getByLabel('Titel').fill('Chronik');
  await form.getByLabel('Für wen?').selectOption({ label: 'Alle, auch ohne Anmeldung' });
  await form.getByRole('textbox', { name: 'Text', exact: true }).fill('Erste Fassung.');
  await form.getByRole('button', { name: 'Als Entwurf anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Entwurf angelegt');
  const row = page.locator('.page-admin-list .row', { hasText: 'Chronik' });
  const edit = page.locator('.page-admin-list form');
  const text = edit.getByRole('textbox', { name: 'Text', exact: true });
  /** Was ohne Anmeldung zu lesen ist (null: die Seite gibt es für Gäste nicht) */
  const guestText = async (): Promise<string | null> => {
    const guest = await page.context().browser()!.newContext();
    try {
      const other = await guest.newPage();
      await other.goto(new URL('/app/', page.url()).href);
      const link = other.locator('.tabbar').getByRole('button', { name: 'Chronik' });
      await expect(other.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
      if ((await link.count()) === 0) return null;
      await link.click();
      return await other.locator('.page-article').innerText();
    } finally {
      await guest.close();
    }
  };
  try {
    await expect(row).toContainText('Entwurf');
    expect(await guestText()).toBeNull();

    await row.getByRole('button', { name: 'Bearbeiten' }).click();
    await edit.getByRole('button', { name: 'Veröffentlichen', exact: true }).click();
    await expect(page.locator('.toast')).toHaveText('Veröffentlicht');
    await expect(row).not.toContainText('Entwurf');
    expect(await guestText()).toContain('Erste Fassung.');

    // Änderung als Entwurf: Gäste sehen weiter die erste Fassung
    await row.getByRole('button', { name: 'Bearbeiten' }).click();
    await text.fill('Zweite Fassung.');
    await edit.getByRole('button', { name: 'Als Entwurf speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Entwurf gespeichert');
    await expect(row).toContainText('Entwurf noch nicht veröffentlicht');
    await shot(page, 'seiten-entwurf');
    expect(await guestText()).toContain('Erste Fassung.');

    await row.getByRole('button', { name: 'Bearbeiten' }).click();
    await expect(text).toContainText('Zweite Fassung.');
    await edit.getByRole('button', { name: 'Entwurf verwerfen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Entwurf verworfen');
    await row.getByRole('button', { name: 'Bearbeiten' }).click();
    await expect(text).toContainText('Erste Fassung.');
    await edit.getByRole('button', { name: 'Zurückziehen' }).click();
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Zurückgezogen');
    expect(await guestText()).toBeNull();
  } finally {
    await row.getByRole('button', { name: 'Löschen' }).click();
    await askOk(page);
    await expect(row).toHaveCount(0);
  }
});
