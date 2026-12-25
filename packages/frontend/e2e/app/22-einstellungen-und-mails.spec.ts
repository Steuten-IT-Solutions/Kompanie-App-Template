import { devices, expect } from '@playwright/test';
import { autoAsk } from '../ask';
import { quietPushHint } from '../pushHintQuiet';
import { quietPage, test, ADMIN_PASSWORD, MANAGER, adminMenu, openKonto, STANDALONE, login, totp, shot } from './helpers';

test.describe.configure({ mode: 'serial' });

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
  // Die Codes kommen erst mit der Antwort des Servers; allInnerTexts wartet nicht darauf.
  const codeItems = factor.getByTestId('recovery-codes').locator('li');
  await expect(codeItems).toHaveCount(10);
  const codes = await codeItems.allInnerTexts();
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

  // Freiwillig für alle Konten, nicht nur für Admins
  await login(page, 'mitglied1');
  await openKonto(page);
  await factor.getByRole('button', { name: 'Zweiter Faktor bei der Anmeldung' }).click();
  await expect(factor).toContainText('Das ist freiwillig.');
  await expect(factor).not.toContainText('Als Admin');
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
