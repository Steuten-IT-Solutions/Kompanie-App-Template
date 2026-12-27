import { expect } from '@playwright/test';
import { askOk } from '../ask';
import {
  test,
  ADMIN_PASSWORD,
  MANAGER,
  adminMenu,
  openKonto,
  kontoBereich,
  memberAccount,
  SPIESS,
  STANDALONE,
  login,
  shot,
  gapBetween,
} from './helpers';

test.describe.configure({ mode: 'serial' });

test('Admin stuft ein Mitglied zum Gast herab und zurück', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  if (!STANDALONE) await expect(page.locator('.role-control option', { hasText: 'Admin' })).toHaveCount(0); // WordPress: Admins im Backend
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Gast' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Gast');
  await shot(page, '13-rolle');

  await login(page, 'mitglied2');
  // Als Gast keine eigenen Daten: „Meins“ zeigt nur das Konto, ohne Tabs.
  await openKonto(page);
  await expect(page.locator('.meins-menu')).toHaveCount(0);

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.getByRole('button', { name: 'Filter und Sortierung' }).click();
  await page.getByLabel('Auch Gast-Konten anzeigen').check();
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Mitglied' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Mitglied');
});

test('Standardrolle „Termine verwalten“: Termine pflegen ja, Punkte und Strafen nein', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Termine verwalten' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Termine verwalten');

  await login(page, 'mitglied2');
  await expect(page.getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await expect(page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' })).toBeVisible();
  // Die Rechte auf dem Server prüft das API-Szenario (tests/contract) für beide Varianten.

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Mitglied' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Mitglied');
});

test('Admin gibt einem Mitglied einzeln ein Recht und nimmt es wieder', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  const rechte = page.locator('.member-rights');
  await rechte.getByRole('button', { name: 'Alle aufklappen' }).click();
  await expect(rechte.getByLabel(/^Gehört zur Kompanie/)).toBeChecked();
  await rechte.getByLabel('Öffentliche Termine pflegen').check();
  await expect(rechte.locator('.badge-override')).toHaveText('zusätzlich');
  await rechte.getByRole('button', { name: 'Rechte speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Rechte gespeichert');
  await shot(page, '20b-rechte');

  await login(page, 'mitglied2');
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await expect(page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' })).toBeVisible();

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await expect(page.locator('.member-level')).toContainText('mit Ausnahmen bei den Rechten');
  await memberAccount(page);
  await rechte.getByRole('button', { name: 'Wie die Rolle' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Rechte wie die Rolle');
  await expect(rechte.getByLabel('Öffentliche Termine pflegen')).not.toBeChecked();

  await login(page, 'mitglied2');
  await expect(page.getByRole('button', { name: 'Öffentliche Termine verwalten' })).toHaveCount(0);
});

test('Admin legt eine eigene Rolle an, vergibt sie und löscht sie wieder', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  const rollen = page.locator('#einstellungen-rollen');
  await expect(rollen.locator('.row-title', { hasText: SPIESS })).toBeVisible();
  // Rollenname in einer Feldbeschriftung in Großbuchstaben: „SPIEẞ“ statt „SPIESS“; das Feld heißt weiter „Spieß“.
  const gruppen = rollen.locator('.attendance-group-form');
  await expect(gruppen.getByText('Spieẞ', { exact: true })).toBeVisible();
  await expect(gruppen.getByLabel(SPIESS)).toBeVisible();
  await expect(rollen.locator('.row-title', { hasText: 'Kasse verwalten' })).toBeVisible(); // Standardrolle des Bereichs
  // „+ Neue Rolle“ klebt nicht an der letzten Rolle.
  expect(await gapBetween(rollen.locator('.role-list'), rollen.getByRole('button', { name: '+ Neue Rolle' }))).toBeGreaterThanOrEqual(12);
  await rollen.getByRole('button', { name: '+ Neue Rolle' }).click();
  await rollen.getByLabel('Name der Rolle').fill('Kassenwart');
  await rollen.getByRole('button', { name: /^Kompanie verwalten/ }).click();
  await rollen.getByLabel(/^Kasse vergeben/).check();
  await rollen.getByRole('button', { name: 'Anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Rolle angelegt');
  await expect(rollen.locator('.row', { hasText: 'Kassenwart' })).toContainText('0 Personen');
  await shot(page, '20-rollen');

  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.locator('.role-control').getByLabel('Grundrolle').selectOption({ label: 'Kassenwart' });
  await expect(page.locator('.toast')).toHaveText('Grundrolle geändert: Kassenwart');

  await login(page, 'mitglied2');
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Öffentliche Termine verwalten' })).toHaveCount(0);

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  await rollen.getByRole('button', { name: 'Kassenwart bearbeiten' }).click();
  await rollen.getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Rolle gelöscht');
  await expect(rollen.locator('.row', { hasText: 'Kassenwart' })).toHaveCount(0);
});

test('Wer sieht was: Gruppen einklappbar, Mitglied ohne Punktekatalog sieht den Knopf unter „Intern“ nicht', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  const rollen = page.locator('#einstellungen-rollen');
  // Im Formular der Rolle: Gruppen zu Beginn zu, aufklappen zeigt die Haken; Haken der Gruppe für alle.
  await rollen.getByRole('button', { name: 'Mitglied bearbeiten' }).click();
  const intern = rollen.locator('.rights-group-toggle', { hasText: /^Intern/ });
  await expect(intern).toHaveAttribute('aria-expanded', 'false');
  await expect(rollen.getByLabel('Punktekatalog', { exact: true })).toBeHidden();
  await intern.click();
  await expect(intern).toHaveAttribute('aria-expanded', 'true');
  await expect(rollen.getByLabel('Punktekatalog', { exact: true })).toBeChecked();
  await expect(rollen.getByLabel('Intern: alle')).toBeChecked();
  await expect(rollen.getByLabel(/^Gehört zur Kompanie/)).toBeDisabled();
  await rollen.getByRole('button', { name: 'Abbrechen' }).click();

  // Übersicht: Punktekatalog für Mitglied abhaken, speichern.
  await rollen.getByRole('button', { name: 'Wer sieht was' }).click();
  await rollen.locator('.rights-matrix-toggle', { hasText: /^Intern/ }).click();
  await rollen.getByLabel('Punktekatalog für Mitglied').uncheck();
  await expect(rollen.getByLabel('Intern für Mitglied')).not.toBeChecked();
  await shot(page, '20c-wer-sieht-was');
  await rollen.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Rechte gespeichert');

  await login(page, 'mitglied1');
  await page.locator('.tabbar').getByRole('button', { name: 'Intern' }).click();
  await expect(page.getByRole('button', { name: 'Dienstgrade' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Punktekatalog' })).toHaveCount(0);

  // Wieder wie vorher.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Rollen', { exact: true }) })
    .click();
  await rollen.getByRole('button', { name: 'Wer sieht was' }).click();
  await rollen.locator('.rights-matrix-toggle', { hasText: /^Intern/ }).click();
  await rollen.getByLabel('Punktekatalog für Mitglied').check();
  await rollen.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Rechte gespeichert');
});

test('Zusatzrollen: Mitglied bekommt „Termine verwalten“ dazu, hat die Rechte beider Rollen, Filter findet sie', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  const extra = page.locator('.extra-roles');
  // Feste Rollen sind nur Grundrolle.
  await expect(extra.getByLabel('Mitglied', { exact: true })).toHaveCount(0);
  await extra.getByLabel('Termine verwalten').check();
  await expect(page.locator('.toast')).toHaveText('Zusatzrolle vergeben: Termine verwalten');
  await expect(page.locator('.role-control').getByLabel('Grundrolle')).toHaveValue('member');
  await shot(page, '21-zusatzrollen');

  // Liste zeigt keine Rollen, Filter findet die Person über die Zusatzrolle.
  await page.getByRole('button', { name: '‹ Alle Mitglieder' }).click();
  await expect(page.locator('.row', { hasText: 'Mitglied2' }).locator('.badge-role')).toHaveCount(0);
  await page.getByRole('button', { name: 'Filter und Sortierung' }).click();
  await page.getByLabel('Nach Rolle filtern').selectOption({ label: 'Termine verwalten' });
  await expect(page.locator('.card-list .row', { hasText: 'Mitglied2' })).toBeVisible();
  await expect(page.locator('.card-list .row', { hasText: 'Mitglied1' })).toHaveCount(0);

  // Rechte beider Rollen: Mitgliederbereich und Termine pflegen.
  await login(page, 'mitglied2');
  await expect(page.getByRole('button', { name: 'Meins' })).toBeVisible();
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await expect(page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' })).toBeVisible();
  await openKonto(page);
  await expect(page.locator('.account-card').first()).toContainText('Rollen: Mitglied, Termine verwalten');

  // Vorschau als Person (Grundrolle und Zusatzrolle zusammen): Banner mit Namen und Rollen, Beenden führt zurück.
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied2' }).click();
  await memberAccount(page);
  await page.getByRole('button', { name: /^App als .*Mitglied2.* ansehen$/ }).click();
  const banner = page.locator('.preview-banner');
  await expect(banner).toHaveText(/Vorschau als .*Mitglied2.* \(Mitglied, Termine verwalten\) – nur ansehen/);
  await expect(page.getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Öffentliche Termine verwalten' })).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await banner.getByRole('button', { name: 'Beenden' }).click();
  await expect(banner).toHaveCount(0);
  await expect(page.locator('.member-account')).toBeVisible();

  await memberAccount(page);
  await page.locator('.extra-roles').getByLabel('Termine verwalten').uncheck();
  await expect(page.locator('.toast')).toHaveText('Zusatzrolle entfernt: Termine verwalten');
});

test('Vorschau: Admin sieht die App als Mitglied und ohne Anmeldung, nur zum Ansehen, danach wieder als Admin', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const openRoles = async () => {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Rollen', { exact: true }) })
      .click();
  };
  await openRoles();
  const rollen = page.locator('#einstellungen-rollen');
  await expect(rollen.getByRole('button', { name: 'App als Admin ansehen' })).toHaveCount(0);
  await rollen.getByRole('button', { name: 'App als Mitglied ansehen' }).click();

  // Wie ein Mitglied: Navigation ohne Verwaltung und Einstellungen, eigene Daten des Admins, Banner auf jeder Seite.
  const banner = page.locator('.preview-banner');
  await expect(banner).toHaveText(/Vorschau als Mitglied – nur ansehen/);
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await shot(page, '22-vorschau-mitglied');
  await page.locator('.tabbar').getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.stat-label').first()).toBeVisible();
  await expect(banner).toBeVisible();
  await page.goto('/app/#/einstellungen');
  await expect(page.locator('.topbar-title')).not.toHaveText('Einstellungen');
  await expect(banner).toBeVisible();
  // Neu laden: Die Vorschau bleibt in diesem Tab; ein anderer Tab zeigt die Admin-Ansicht.
  await page.reload();
  await expect(banner).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  const other = await page.context().newPage();
  await other.goto('/app/');
  await expect(other.locator('.tabbar').getByRole('button', { name: MANAGER })).toBeVisible();
  await expect(other.locator('.preview-banner')).toHaveCount(0);
  await other.close();

  // Nur ansehen: Der Server lehnt Änderungen ab, die App zeigt die Meldung.
  await openKonto(page);
  await kontoBereich(page, 'Passwort ändern');
  await page.getByLabel('Aktuelles Passwort').fill(ADMIN_PASSWORD);
  await page.getByLabel(/^Neues Passwort \(/).fill('Vorschau-Passwort-1');
  await page.getByLabel('Neues Passwort wiederholen').fill('Vorschau-Passwort-1');
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.form-error')).toHaveText('In der Vorschau kannst du nichts ändern.');
  await expect(banner).toBeVisible();

  // Beenden: zurück in die Einstellungen, wieder mit allen Rechten.
  await banner.getByRole('button', { name: 'Beenden' }).click();
  await expect(rollen).toBeVisible();
  await expect(banner).toHaveCount(0);
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toBeVisible();

  // Ohne Anmeldung: nur Öffentliches, mit „Login“ oben.
  await rollen.getByRole('button', { name: 'App ohne Anmeldung ansehen' }).click();
  await expect(banner).toHaveText(/Vorschau ohne Anmeldung – nur ansehen/);
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect(page.getByText('Vereinsabend')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Meins' })).toHaveCount(0);
  await banner.getByRole('button', { name: 'Beenden' }).click();
  await expect(rollen).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
});

test.describe('ohne Service Worker', () => {
  // Sonst lädt er die Liste je nach Zeitpunkt von selbst noch einmal und verdeckt den Fehler.
  test.use({ serviceWorkers: 'block' });

  test('Rollen umsortieren: eine verspätete ältere Antwort setzt die gespeicherte Reihenfolge nicht zurück', async ({ page }) => {
    await login(page, 'admin', ADMIN_PASSWORD);
    await page.goto('/app/#/einstellungen/rollen');
    const titles = page.locator('#einstellungen-rollen .role-item .row-title');
    await expect(titles.first()).toBeVisible();
    const start = (await titles.allTextContents()).map((t) => t.trim());
    const moved = start[0];
    const position = async () => (await titles.allTextContents()).map((t) => t.trim()).indexOf(moved);
    const handle = page.getByRole('button', { name: `${moved} verschieben (ziehen oder Pfeiltasten)`, exact: true });

    // Der Server beantwortet das Laden der Liste sofort, die Antwort kommt aber erst mit release() an.
    const held: (() => void)[] = [];
    await page.route(/admin(\/|%2F)roles$/, async (route) => {
      if (route.request().method() !== 'GET') return route.continue();
      const response = await route.fetch();
      await new Promise<void>((resolve) => held.push(resolve));
      await route.fulfill({ response });
    });
    const release = async () => {
      await expect.poll(() => held.length).toBe(1);
      const done = page.waitForEvent('requestfinished', (r) => r.method() === 'GET' && /roles$/.test(r.url()));
      held.shift()!();
      await done;
    };
    const move = async (key: string) => {
      const saved = page.waitForResponse((r) => r.request().method() === 'PUT' && /roles(\/|%2F)order$/.test(r.url()));
      await handle.press(key);
      await saved;
    };

    // Neue Daten im Hintergrund: Die Liste lädt neu, währenddessen wird zweimal verschoben.
    await page.evaluate(() => window.dispatchEvent(new Event('kompanie-data-updated')));
    await expect.poll(() => held.length).toBe(1);
    await move('ArrowDown');
    await release(); // älter als die Änderung: Die App lädt noch einmal.
    await expect.poll(() => held.length).toBe(1);
    await move('ArrowDown');
    await release(); // wieder älter als die letzte Änderung
    await page.waitForTimeout(300);
    expect(await position()).toBe(2);

    // Weiter von dort, wo der Eintrag steht, und zurück an den Anfang
    await page.unrouteAll();
    for (const expected of [1, 0]) {
      await move('ArrowUp');
      await expect.poll(position).toBe(expected);
    }
    await page.reload();
    await expect.poll(async () => (await titles.allTextContents()).map((t) => t.trim())).toEqual(start);
  });
});
