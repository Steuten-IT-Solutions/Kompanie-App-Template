import { expect } from '@playwright/test';
import { autoAsk } from '../ask';
import {
  quietPage,
  test,
  ADMIN_PASSWORD,
  MANAGER,
  adminMenu,
  openKonto,
  kontoBereich,
  countOrderSaves,
  login,
  insertBlock,
  shot,
  PNG,
  boardCard,
  saveBoardCard,
  postBoard,
} from './helpers';

test.describe.configure({ mode: 'serial' });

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
