import { expect } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, adminMenu, internMenu, login, shot, smallestStackGap, resetNavigation } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Navigation einrichten (Issue #277): Untermenü umbenennen, Termine hineinschieben, für Mitglieder sichtbar, Standard wiederherstellen', async ({
  page,
}) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  try {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    const card = page.locator('#einstellungen-navigation');
    await expect(card.getByText('Zurzeit gilt die Standardnavigation', { exact: false })).toBeVisible();
    // Der Entwurf beginnt mit der Standardnavigation: Termine, News, Galerie und das Untermenü Intern.
    await expect(card.getByLabel('Name des Untermenüs')).toHaveValue('Intern');
    await card.getByLabel('Name des Untermenüs').fill('Verein');
    await card.getByLabel('Platz von Termine').selectOption({ label: 'Im Untermenü „Verein“' });
    await card.getByLabel('Platz von Punktekatalog').selectOption({ label: 'Nicht in der Navigation' });
    await expect(card.getByRole('heading', { name: 'Nicht in der Navigation' })).toBeVisible();
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();
    await expect(card.getByText('Zurzeit gilt eure eigene Navigation.')).toBeVisible();
    // Kein Baustein klebt am vorigen: Listen, Zwischenüberschriften, Felder der Startseite, beide Knöpfe unten und das
    // Untermenü (Felder, Liste, „Untermenü entfernen“).
    expect((await smallestStackGap(card)).gap).toBeGreaterThanOrEqual(12);
    expect((await smallestStackGap(card.locator('.nav-menu').first())).gap).toBeGreaterThanOrEqual(12);

    const tabbar = page.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Verein' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveCount(0);
    await expect(tabbar.getByRole('button', { name: 'Termine', exact: true })).toHaveCount(0);

    // Mitglied: dieselbe Leiste, nur was es sehen darf; Termine im Untermenü, „‹ Verein“ führt zurück.
    await login(page, 'mitglied1');
    await expect(tabbar.getByRole('button', { name: 'Termine', exact: true })).toHaveCount(0);
    await tabbar.getByRole('button', { name: 'Verein' }).click();
    await expect(page).toHaveURL(/#\/menue\/1$/);
    await expect(page.locator('.topbar-title')).toHaveText('Verein');
    const tiles = page.getByRole('navigation', { name: 'Verein' });
    await expect(tiles.getByRole('button', { name: 'Punktekatalog', exact: true })).toHaveCount(0);
    await tiles.getByRole('button', { name: 'Termine', exact: true }).click();
    await expect(page).toHaveURL(/#\/termine$/);
    await expect(page.getByText('Vereinsabend')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Verein' })).toHaveAttribute('aria-current', 'page');
    await page.getByRole('button', { name: '‹ Verein' }).click();
    await expect(page).toHaveURL(/#\/menue\/1$/);
    await shot(page, '40-navigation-untermenue');

    // Admin stellt die Standardnavigation wieder her.
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    await card.getByRole('button', { name: 'Standardnavigation wiederherstellen' }).click();
    await askOk(page);
    await expect(page.getByText('Standardnavigation wiederhergestellt')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Intern' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Termine', exact: true })).toBeVisible();
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD).catch(() => undefined);
    await resetNavigation(page).catch(() => undefined);
  }
});

test('Eigene Leiste für Gäste: Mitglieder unten statt unter „Intern“, Angemeldete behalten ihre Leiste', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  try {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    const card = page.locator('#einstellungen-navigation');
    // Eigene Navigation für alle: Punktekatalog raus, sonst wie der Standard (Mitglieder unter „Intern“).
    await card.getByLabel('Platz von Punktekatalog').selectOption({ label: 'Nicht in der Navigation' });
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();

    await card.getByRole('button', { name: 'Für Gäste', exact: true }).click();
    await expect(card.getByRole('button', { name: 'Für Gäste', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(card.getByText('Gäste sehen dieselbe Leiste wie Angemeldete', { exact: false })).toBeVisible();
    await card.getByLabel('Eigene Leiste für Gäste').check();
    // Der Entwurf beginnt als Kopie, Mitglieder stehen schon unten. Zur Auswahl steht nur, was Gäste sehen dürfen:
    // Dokumente und Punktekatalog hat die Rolle Gast nicht.
    await expect(card.getByLabel('Platz von Mitglieder')).toHaveValue('main');
    await expect(card.getByLabel('Platz von Dokumente')).toHaveCount(0);
    await expect(card.getByLabel('Platz von Punktekatalog')).toHaveCount(0);
    await expect(card.getByText('Nicht zur Auswahl, weil Gäste sie nicht sehen dürfen', { exact: false })).toContainText('Dokumente');
    expect((await smallestStackGap(card)).gap).toBeGreaterThanOrEqual(12);
    await card.getByRole('combobox', { name: /^Für Gäste/ }).selectOption({ label: 'Mitglieder' });
    // Auf die Antwort warten: Der Hinweis „Navigation gespeichert“ vom ersten Speichern steht noch da. Ohne das konnte die
    // Seite für Gäste schon die neue Leiste, aber noch nicht die Startseite haben (der Server speichert nacheinander).
    const saved = page.waitForResponse((r) => r.request().method() === 'PUT' && decodeURIComponent(r.url()).includes('/navigation'));
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    expect((await saved).ok()).toBe(true);

    // Admin (angemeldet): weiter „Intern“, Mitglieder nicht unten.
    const tabbar = page.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Intern' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveCount(0);

    // Gast ohne Anmeldung: Mitglieder unten und als Startseite. Ohne Abmelden über die App weiß der Service Worker nichts
    // vom Wechsel und zeigte zuerst die gespeicherte Seite des Admins; sie neu zu laden, verhindert evtl. die Grenze von
    // drei Neuladungen je Minute (pageReload.ts). Wie auf einem neuen Gerät: ohne gespeicherte Seiten.
    await page.evaluate(async () => {
      for (const key of await caches.keys()) await caches.delete(key);
    });
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-current', 'page');
    // Ohne Adresse leitet die App nur um, wenn die Startseite nicht schon der erste Punkt der Leiste ist (startRedirect in
    // App.tsx); sonst bleibt die Adresse ohne #/….
    const first = (
      (await tabbar.getByRole('button').first().getAttribute('aria-label')) ?? (await tabbar.getByRole('button').first().innerText())
    ).trim();
    await expect(page).toHaveURL(first === 'Mitglieder' ? /\/app\/$/ : /#\/mitglieder$/);
    await shot(page, '41-navigation-gaeste');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD).catch(() => undefined);
    await resetNavigation(page).catch(() => undefined);
  }
});

test('Navigation (Issue #362): Galerie umbenennen mit eigenem Symbol, Startseite für Gäste, nur Symbole', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  try {
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    const card = page.locator('#einstellungen-navigation');
    const row = card.locator('.row-main').filter({ has: page.getByLabel('Platz von Galerie') });
    await row.getByText('Umbenennen').click();
    // Erst das Symbol: Mit dem neuen Namen heißt auch die Zeile anders („Platz von Fotos“).
    await row.getByLabel('Symbol').selectOption({ label: 'Kamera' });
    await row.getByLabel('Eigener Name (leer = Standard)').fill('Fotos');
    await card.getByRole('combobox', { name: /^Für Gäste/ }).selectOption({ label: 'Fotos' });
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();
    // Unverändert aus der Standardnavigation: Sie bleibt, nur mit dem neuen Namen.
    await expect(card.getByText('Zurzeit gilt die Standardnavigation', { exact: false })).toBeVisible();

    // Nach dem Neuladen heißt der Bereich überall „Fotos“; die Adresse bleibt #/galerie.
    const tabbar = page.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Fotos' })).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Galerie' })).toHaveCount(0);
    await tabbar.getByRole('button', { name: 'Fotos' }).click();
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect(page.locator('.topbar-title')).toHaveText('Fotos');

    // Gast: Die App öffnet auf der eingestellten Startseite.
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect(tabbar.getByRole('button', { name: 'Fotos' })).toHaveAttribute('aria-current', 'page');

    // Nur Symbole: Die Namen stehen weiter am Knopf (für Screenreader), aber nicht mehr sichtbar darunter.
    await login(page, 'admin', ADMIN_PASSWORD);
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    await card.getByLabel('Namen unter den Symbolen zeigen').uncheck();
    await card.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.locator('.tabbar.tabbar-icons')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(tabbar.getByText('Meins', { exact: true })).toBeHidden();

    // Standardnavigation wiederherstellen setzt alles zurück.
    await adminMenu(page, 'Einstellungen');
    await page
      .locator('.settings-link')
      .filter({ has: page.getByText('Navigation', { exact: true }) })
      .click();
    await card.getByRole('button', { name: 'Standardnavigation wiederherstellen' }).click();
    await askOk(page);
    await expect(page.getByText('Standardnavigation wiederhergestellt')).toBeVisible();
    await expect(tabbar.getByRole('button', { name: 'Galerie' })).toBeVisible();
    await expect(page.locator('.tabbar.tabbar-icons')).toHaveCount(0);
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD).catch(() => undefined);
    await resetNavigation(page).catch(() => undefined);
  }
});

test('Weitere Bezeichnungen: „Kasse“ heißt „Strafgeld“, Dienstgrad „Rang“, auch nach dem Zurücksetzen der Navigation', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  try {
    await page.goto('/app/#/einstellungen/navigation');
    const card = page.locator('#einstellungen-navigation');
    await card.getByLabel('Kasse', { exact: true }).fill('Strafgeld');
    await card.getByLabel('Dienstgrad (Einzahl)', { exact: true }).fill('Rang');
    await card.getByLabel('Punkte', { exact: true }).fill('Taler');
    await expect(card.getByLabel('Platz von Talerkatalog')).toBeVisible();
    await shot(page, '42-weitere-bezeichnungen');
    // Speichern und Zurücksetzen laden die App kurz danach neu. Ohne Warten träfe das den nächsten Seitenwechsel.
    const reloaded = async (step: () => Promise<void>) => {
      const load = page.waitForEvent('load');
      await step();
      await load;
    };
    const save = () => card.getByRole('button', { name: 'Navigation speichern' }).click();
    await reloaded(save);
    await expect(card.getByLabel('Kasse', { exact: true })).toHaveValue('Strafgeld');

    // Die Navigation zurücksetzen lässt die Bezeichnungen stehen.
    await card.getByLabel('Namen unter den Symbolen zeigen').uncheck();
    await reloaded(save);
    await card.getByRole('button', { name: 'Standardnavigation wiederherstellen' }).click();
    await reloaded(() => askOk(page));
    await expect(page.locator('.tabbar.tabbar-icons')).toHaveCount(0);
    await expect(card.getByLabel('Kasse', { exact: true })).toHaveValue('Strafgeld');
    await adminMenu(page, 'Strafgeld +');

    // Der Punktekatalog heißt nach den Punkten, das Mitglied sieht seinen „Rang“.
    await login(page, 'mitglied1');
    await internMenu(page, 'Talerkatalog');
    await page.goto('/app/#/meins');
    await expect(page.getByText('Rang', { exact: true }).first()).toBeVisible();
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD).catch(() => undefined);
    await resetNavigation(page).catch(() => undefined);
  }
});

test('Intern: Knöpfe für Mitglieder, Dokumente, Brett, Dienstgrade und Punktekatalog, „‹ Intern“ führt zurück; ohne Anmeldung Mitglieder als eigener Tab', async ({
  page,
}) => {
  await login(page, 'mitglied1');
  const tabbar = page.locator('.tabbar');
  await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveCount(0);
  await expect(tabbar.getByRole('button', { name: 'Dokumente' })).toHaveCount(0);
  await tabbar.getByRole('button', { name: 'Intern' }).click();
  await expect(page).toHaveURL(/#\/intern$/);
  await expect(page.locator('.topbar-title')).toHaveText('Intern');
  const tiles = page.getByRole('navigation', { name: 'Intern' });
  // Unten höchstens fünf Punkte (mit Intern): Sponsoren passen nicht mehr und stehen vorn unter Intern.
  await expect(tiles.getByRole('listitem').getByRole('button')).toHaveText([
    'Sponsoren',
    'Mitglieder',
    'Dokumente',
    'Schwarzes Brett',
    'Dienstgrade',
    'Punktekatalog',
    'Arbeitsdienste',
  ]);

  await tiles.getByRole('button', { name: 'Dokumente', exact: true }).click();
  await expect(page).toHaveURL(/#\/dokumente$/);
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await tiles.getByRole('button', { name: 'Mitglieder', exact: true }).click();
  await expect(page).toHaveURL(/#\/mitglieder$/);
  await expect(page.locator('.directory .member-row').first()).toBeVisible();
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await expect(page).toHaveURL(/#\/intern$/);

  // Schwarzes Brett zum Lesen: gehört zu „Intern“ (wer schreibt, hat es in der Verwaltung; Test „Schwarzes Brett: Banner …“)
  await tiles.getByRole('button', { name: 'Schwarzes Brett', exact: true }).click();
  await expect(page).toHaveURL(/#\/brett$/);
  await expect(page.locator('.topbar-title')).toHaveText('Schwarzes Brett');
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await expect(page.getByRole('button', { name: 'Nachricht schreiben' })).toHaveCount(0);
  await page.getByRole('button', { name: '‹ Intern' }).click();

  // Nachschlagen: Dienstgrade und Punktekatalog (nur aktive Vorlagen, mit Punktzahl)
  await tiles.getByRole('button', { name: 'Dienstgrade', exact: true }).click();
  await expect(page).toHaveURL(/#\/dienstgrade$/);
  await expect(page.locator('.topbar-title')).toHaveText('Dienstgrade');
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveAttribute('aria-current', 'page');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await tiles.getByRole('button', { name: 'Punktekatalog', exact: true }).click();
  await expect(page).toHaveURL(/#\/punktekatalog$/);
  await expect(page.locator('.topbar-title')).toHaveText('Punktekatalog');
  await expect(page.locator('.card.row', { hasText: 'Teilnahme Sommerfest' }).locator('.row-value')).toHaveText('+5');
  await page.getByRole('button', { name: '‹ Intern' }).click();
  await expect(page).toHaveURL(/#\/intern$/);

  // Ohne Anmeldung nur die Mitglieder: kein „Intern“, die Mitglieder stehen unten als eigener Tab.
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(tabbar.getByRole('button', { name: 'Intern' })).toHaveCount(0);
  await tabbar.getByRole('button', { name: 'Mitglieder' }).click();
  await expect(page).toHaveURL(/#\/mitglieder$/);
  await expect(page.locator('.directory .member-row').first()).toBeVisible();
  await expect(tabbar.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-current', 'page');
  await expect(page.getByRole('button', { name: '‹ Intern' })).toHaveCount(0);
  // Auch ein Link auf #/intern führt Gäste nicht auf eine leere Seite.
  await page.goto('/app/#/intern');
  await expect(page.locator('.admin-tiles')).toHaveCount(0);
  // Dienstgrade und Punktekatalog sind nur für Mitglieder.
  await page.goto('/app/#/punktekatalog');
  await expect(page.locator('.card.row', { hasText: 'Teilnahme Sommerfest' })).toHaveCount(0);
  await expect(tabbar.getByRole('button', { name: 'Dienstgrade' })).toHaveCount(0);
});

test('Mitgliederliste: Mitglied sieht alle Mitglieder mit Suche, ohne Punkte oder Rollen', async ({ page }) => {
  await login(page, 'mitglied1');
  await internMenu(page, 'Mitglieder');
  await expect(page.locator('.topbar-title')).toHaveText('Mitglieder');
  const list = page.locator('.directory .card-list');
  await expect(list.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
  await expect(list.locator('.member-row', { hasText: 'Verwalter' })).toBeVisible();
  // Zähler je Gruppe wie in der Verwaltung
  await expect(page.locator('.directory .member-counts')).toHaveText(/^Mitglieder? \d+/);
  await expect(list).not.toContainText(/Punkte|offen/);
  await page.getByLabel('Mitglied suchen').fill('mitglied2');
  await expect(list.locator('.member-row')).toHaveCount(1);
  await shot(page, '1-mitgliederliste');

  // Öffentlich (Issue #112): auch ohne Anmeldung, ebenfalls ohne Punkte
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await page.locator('.tabbar').getByRole('button', { name: 'Mitglieder' }).click();
  await expect(list.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
  await expect(list).not.toContainText(/Punkte|offen/);
});

test.describe('ohne Service Worker', () => {
  // page.route sieht Anfragen des Service Workers nicht
  test.use({ serviceWorkers: 'block' });

  test('Ehemalige: auf der Seite einer ehemaligen Person bleibt „Ehemalige“ markiert', async ({ page }) => {
    // Die Liste kommt aus dem Test, damit keine Daten zurückbleiben.
    await page.route(/directory\/former(?![\w/])/, (route) =>
      route.fulfill({
        json: [
          {
            id: 987654,
            name: 'Erwin Ehemalig',
            first_name: 'Erwin',
            last_name: 'Ehemalig',
            photo_url: null,
            founder: true,
            joined_year: '1985',
            left_year: '2010',
            joined_on: '1985-04-01',
            left_on: '2010',
          },
        ],
      }),
    );
    await page.goto('/app/#/mitglieder/ehemalige');
    const switcher = page.locator('.members-switch');
    const list = page.locator('.directory .card-list');
    await list.locator('.member-row', { hasText: 'Ehemalig, Erwin' }).locator('.member-row-open').click();
    await expect(page).toHaveURL(/#\/mitglieder\/987654$/);
    await expect(page.locator('.member-page')).toContainText('Ehemalig · Gründungsmitglied · 01.04.1985 – 2010');
    await expect(switcher.getByRole('button', { name: 'Ehemalige' })).toHaveAttribute('aria-pressed', 'true');
    await expect(switcher.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-pressed', 'false');

    // Bei Mitgliedern bleibt es „Mitglieder“
    await switcher.getByRole('button', { name: 'Mitglieder' }).click();
    await list.locator('.member-row', { hasText: 'Mitglied2' }).locator('.member-row-open').click();
    await expect(page.locator('.member-page').getByRole('heading', { name: 'Mitglied2' })).toBeVisible();
    await expect(switcher.getByRole('button', { name: 'Mitglieder' })).toHaveAttribute('aria-pressed', 'true');
    await expect(switcher.getByRole('button', { name: 'Ehemalige' })).toHaveAttribute('aria-pressed', 'false');
  });
});
