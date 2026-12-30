import { expect } from '@playwright/test';
import { askOk } from '../ask';
import {
  test,
  PASSWORD,
  ADMIN_PASSWORD,
  MANAGER,
  adminMenu,
  meinsMenu,
  openKonto,
  kontoBereich,
  memberAccount,
  STANDALONE,
  fillLogin,
  login,
  shot,
} from './helpers';

test.describe.configure({ mode: 'serial' });

test('Verwalter ohne Admin-Rechte kann weder anlegen noch zurücksetzen', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await expect(page.locator('.row', { hasText: 'Mitglied1' })).toBeVisible();
  await expect(page.getByRole('button', { name: '+ Mitglied anlegen' })).toHaveCount(0);
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await memberAccount(page);
  await expect(page.getByRole('button', { name: /Neues Startpasswort/ })).toHaveCount(0);
});

test('Mitglied 1 sieht eigene Punkte und Kasse', async ({ page }) => {
  await login(page, 'mitglied1');
  await page.getByRole('button', { name: 'Meins' }).click();
  // Übersicht zuerst: Name, Rolle und beide Summen
  const overview = page.locator('.my-overview');
  await expect(overview.locator('.account-name')).toBeVisible();
  await expect(overview.locator('.stat-value')).toHaveText(['5', /2,50/]);
  await shot(page, 'meins-uebersicht');

  await meinsMenu(page, 'Punkte');
  // Erst wenn die Übersicht weg ist, gibt es nur noch eine Kachel.
  await expect(overview).toHaveCount(0);
  await expect(page.locator('.stat-value')).toHaveText('5');
  await expect(page.getByText('Teilnahme Sommerfest')).toBeVisible();
  await shot(page, '2-punkte');

  await meinsMenu(page, 'Kasse');
  await expect(page.locator('.stat-value')).toContainText('2,50');
  await expect(page.getByText('Zu spät gekommen')).toBeVisible();
  await expect(page.getByText('Handy klingelt <10 min')).toBeVisible();
  await shot(page, '3-kasse');
});

test('Mitglied 2 sieht keine fremden Einträge und keine Verwaltungsdaten', async ({ page }) => {
  await login(page, 'mitglied2');
  await page.getByRole('button', { name: 'Meins' }).click();
  await meinsMenu(page, 'Kasse');
  await expect(page.locator('.my-overview')).toHaveCount(0);
  await expect(page.locator('.stat-value')).toContainText('0,00');
  await expect(page.getByText('Zu spät gekommen')).toHaveCount(0);

  const status = await page.evaluate(async () => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + 'members', { headers: { [cfg.csrf.header]: cfg.csrf.token }, credentials: 'same-origin' });
    return res.status;
  });
  expect(status).toBe(403);
});

test('Abgelaufenes Token wird erneuert, ohne dass die App auffällt', async ({ page }) => {
  await login(page, 'mitglied1');
  // WordPress prüft das Token bei jeder Anfrage, die eigenständige Version nur bei Änderungen.
  // Geprüft wird eine Änderung, die nach der Token-Prüfung mit 400 abgelehnt wird (leeres Passwort).
  const result = await page.evaluate(async (standalone) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const send = (token: string) =>
      standalone
        ? fetch(cfg.apiBase + 'me/password', {
            method: 'POST',
            headers: { [cfg.csrf.header]: token, 'Content-Type': 'application/json' },
            body: '{}',
            credentials: 'same-origin',
          })
        : fetch(cfg.apiBase + 'me', { headers: { [cfg.csrf.header]: token }, credentials: 'same-origin' });
    const bad = await send('ungueltig');
    const body = await bad.json();
    const fresh = await (await fetch(cfg.csrf.refreshUrl, { credentials: 'same-origin' })).json();
    const ok = await send(fresh.token);
    return { badStatus: bad.status, code: body.code, okStatus: ok.status };
  }, STANDALONE);
  expect(result).toEqual(
    STANDALONE
      ? { badStatus: 403, code: 'csrf_invalid', okStatus: 400 }
      : { badStatus: 403, code: 'rest_cookie_invalid_nonce', okStatus: 200 },
  );
});

test('Mitglied ändert sein Passwort und bleibt angemeldet', async ({ page }) => {
  const NEW = 'Neues-Testpasswort-1';
  // Nach dem aktuellen Passwort fragt auch die Karte für den zweiten Faktor.
  const card = page.locator('.account-fold').filter({ hasText: 'Neues Passwort wiederholen' });
  await login(page, 'mitglied2');
  await openKonto(page);
  await kontoBereich(page, 'Passwort ändern');

  await card.getByLabel('Aktuelles Passwort').fill('falsch');
  await page.getByLabel(/^Neues Passwort \(/).fill(NEW);
  await page.getByLabel('Neues Passwort wiederholen').fill(NEW);
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.form-error')).toHaveText('Das aktuelle Passwort ist falsch.');

  await card.getByLabel('Aktuelles Passwort').fill(PASSWORD);
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.toast')).toContainText('Passwort geändert');
  await shot(page, '9-konto');

  // Sitzung bleibt gültig: Daten laden weiterhin (neues Token wurde geholt).
  await page.getByRole('button', { name: 'Meins' }).click();
  await expect(page.locator('.stat-label').first()).toHaveText('Punkte');

  await login(page, 'mitglied2', NEW);
  await openKonto(page);
  await kontoBereich(page, 'Passwort ändern');
  await card.getByLabel('Aktuelles Passwort').fill(NEW);
  await page.getByLabel(/^Neues Passwort \(/).fill(PASSWORD);
  await page.getByLabel('Neues Passwort wiederholen').fill(PASSWORD);
  await page.locator('form').getByRole('button', { name: 'Passwort ändern' }).click();
  await expect(page.locator('.toast')).toContainText('Passwort geändert');
});

test('Mitglied wählt die Darstellung hell oder dunkel unabhängig vom Gerät', async ({ page }) => {
  const bg = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  await page.emulateMedia({ colorScheme: 'light' });
  await login(page, 'mitglied2');
  await openKonto(page);
  await kontoBereich(page, 'Darstellung');
  const choice = page.getByRole('navigation', { name: 'Darstellung' });
  await expect(choice.getByRole('button', { name: 'Wie Gerät' })).toHaveAttribute('aria-pressed', 'true');
  const light = await bg();

  await choice.getByRole('button', { name: 'Dunkel' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  const dark = await bg();
  expect(dark).not.toBe(light);
  // Wie der Dunkelmodus des Geräts
  await choice.getByRole('button', { name: 'Wie Gerät' }).click();
  await page.emulateMedia({ colorScheme: 'dark' });
  expect(await bg()).toBe(dark);

  // Hell gewinnt gegen den Dunkelmodus des Geräts und bleibt nach dem Neuladen.
  await choice.getByRole('button', { name: 'Hell' }).click();
  expect(await bg()).toBe(light);
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  // Wartend statt mit bg(): War die Seite im Speicher des Service Workers veraltet, lädt die App sich hier noch einmal neu.
  await expect(page.locator('body')).toHaveCSS('background-color', light);
  // Nach dem Neuladen ist der Bereich wieder eingeklappt.
  await kontoBereich(page, 'Darstellung');
  await expect(page.getByRole('navigation', { name: 'Darstellung' }).getByRole('button', { name: 'Hell' })).toHaveAttribute(
    'aria-pressed',
    'true',
  );

  await page.getByRole('navigation', { name: 'Darstellung' }).getByRole('button', { name: 'Wie Gerät' }).click();
  await expect(page.locator('html')).not.toHaveAttribute('data-theme');
  expect(await bg()).toBe(dark);
  await page.emulateMedia({ colorScheme: 'light' });
});

test('Knopf in der Kopfzeile wechselt hell und dunkel, auch ohne Anmeldung', async ({ page }) => {
  const bg = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  await page.emulateMedia({ colorScheme: 'light' });
  await page.goto('/app/');
  const light = await bg();
  // Ohne Anmeldung: Kopfzeile mit Hilfe, Darstellung und „Login“
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await page.locator('.topbar').getByRole('button', { name: 'Dunkle Darstellung' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  const dark = await bg();
  expect(dark).not.toBe(light);
  // Zurück zur Darstellung des Geräts: folgt wieder dem Gerät.
  await page.locator('.topbar').getByRole('button', { name: 'Helle Darstellung' }).click();
  await expect(page.locator('html')).not.toHaveAttribute('data-theme');
  expect(await bg()).toBe(light);
  await page.emulateMedia({ colorScheme: 'dark' });
  await expect(page.locator('.topbar').getByRole('button', { name: 'Helle Darstellung' })).toBeVisible();
  expect(await bg()).toBe(dark);

  // Angemeldet: kein „Konto“ mehr oben; Knopf und Auswahl unter Meins → Konto zeigen dasselbe.
  await login(page, 'mitglied2');
  await expect(page.locator('.topbar').getByRole('button', { name: 'Konto' })).toHaveCount(0);
  await openKonto(page);
  await kontoBereich(page, 'Darstellung');
  const choice = page.getByRole('navigation', { name: 'Darstellung' });
  await page.locator('.topbar').getByRole('button', { name: 'Helle Darstellung' }).click();
  await expect(choice.getByRole('button', { name: 'Hell' })).toHaveAttribute('aria-pressed', 'true');
  expect(await bg()).toBe(light);
  await page.locator('.topbar').getByRole('button', { name: 'Dunkle Darstellung' }).click();
  await expect(choice.getByRole('button', { name: 'Wie Gerät' })).toHaveAttribute('aria-pressed', 'true');
  await page.emulateMedia({ colorScheme: 'light' });
  // Alte Adresse #/konto führt zum Konto unter „Meins“.
  await page.goto('/app/#/konto');
  await expect(page.locator('.topbar-title')).toHaveText('Meins');
  await expect(page.getByRole('button', { name: 'Abmelden' })).toBeVisible();
});

test('Admin pflegt öffentliche Termine', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  // „Kalender abonnieren“ über den Knöpfen zum Pflegen klebt nicht am nächsten Knopf. Das Abo gibt es hier nur, wenn
  // der Kalender eingerichtet ist: für die Prüfung in der Konfiguration der Seite einschalten.
  await page.addInitScript(() => {
    let cfg: unknown;
    Object.defineProperty(window, 'KOMPANIE_CONFIG', {
      configurable: true,
      get: () => cfg,
      set: (v: { calendarFeed?: boolean } | undefined) => {
        if (v) v.calendarFeed = true;
        cfg = v;
      },
    });
  });
  await page.reload();
  const feed = page.getByRole('button', { name: 'Kalender abonnieren' });
  const manage = page.getByRole('button', { name: 'Öffentliche Termine verwalten' });
  await expect(feed).toBeVisible();
  await expect(manage).toBeVisible();
  expect((await manage.boundingBox())!.y - ((await feed.boundingBox())!.y + (await feed.boundingBox())!.height)).toBeGreaterThanOrEqual(12);
  await page.getByRole('button', { name: 'Öffentliche Termine verwalten' }).click();
  await page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' }).click();
  const d = new Date(Date.now() + 10 * 86400000);
  const ymd = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  await page.getByLabel('Titel').fill('Tag der offenen Tür');
  await page.getByLabel('Datum').fill(ymd);
  await page.getByLabel('Beginn (optional)').fill('14:00');
  await page.getByLabel('Ort').fill('Vereinsheim');
  await page.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Termin angelegt');
  await expect(page.locator('.row', { hasText: 'Tag der offenen Tür' })).toBeVisible();
  await shot(page, '10-termine-verwalten');
});

test('Gast ohne Anmeldung sieht öffentliche Termine und News', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect(page.getByText('Vereinsabend')).toHaveCount(0); // nur im Kalender für Mitglieder
  await expect(page.getByRole('button', { name: 'Meins' })).toHaveCount(0);
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await shot(page, '11-gast-termine');

  await page.getByRole('button', { name: 'News' }).click();
  await expect(page.locator('.news-card').first()).toBeVisible();
  await page.locator('.news-card').first().click();
  await expect(page.getByRole('link', { name: 'Auf der Webseite öffnen' })).toBeVisible();
  await shot(page, '12-gast-news');

  const status = await page.evaluate(
    async () => (await fetch(window.KOMPANIE_CONFIG!.apiBase + 'me/points', { credentials: 'same-origin' })).status,
  );
  expect(status).toBe(401);
});

test('Geteilter Link: Gast meldet sich an und landet auf der Seite; Teilen-Knopf liefert die Adresse', async ({ page }) => {
  await page.context().clearCookies();
  // Teilen-Menü des Geräts nachbilden: Die App gibt ihm die Adresse der Seite.
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'share', {
      value: async (data: ShareData) => {
        (window as unknown as { shared: ShareData }).shared = data;
      },
    });
  });
  await page.goto('/app/#/meins/punkte');
  const hint = page.locator('.login-first');
  await expect(hint).toBeVisible();
  await hint.getByRole('button', { name: 'Anmelden' }).click();
  await fillLogin(page, 'mitglied1', PASSWORD);
  await expect(page).toHaveURL(/\/app\/#\/meins\/punkte$/);
  await expect(page.locator('.topbar-title')).toHaveText('Meins');
  await expect(page.locator('.login-first')).toHaveCount(0);

  await page.getByRole('button', { name: 'Link zu dieser Seite teilen' }).click();
  const shared = await page.evaluate(() => (window as unknown as { shared?: ShareData }).shared);
  expect(shared?.url).toMatch(/\/app\/#\/meins\/punkte$/);
  expect(shared?.title).toContain('Meins');
});

test('Hinweis unten: derselbe Hinweis noch einmal bleibt wieder volle 3,5 Sekunden stehen', async ({ page, context }) => {
  await context.addInitScript(() => {
    Object.defineProperty(navigator, 'share', { value: undefined, configurable: true });
    Object.defineProperty(navigator, 'clipboard', { value: { writeText: async () => undefined }, configurable: true });
  });
  await page.goto('/app/#/termine');
  const share = page.getByRole('button', { name: 'Link zu dieser Seite teilen' });
  const toast = page.locator('.toast');
  await share.click();
  await expect(toast).toHaveText('Link kopiert');
  await page.waitForTimeout(2500);
  await share.click();
  // Die Zeit des ersten Hinweises (3,5 s) ist um, die des zweiten nicht: Er darf nicht mit dem ersten verschwinden.
  await page.waitForTimeout(1800);
  expect(await toast.count()).toBe(1);
  await expect(toast).toHaveCount(0);
});

test('Eigenes Konto löschen: mit Passwort und Rückfrage, danach abgemeldet und als ausgetreten eingetragen', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const last = `Selbstweg${Date.now() % 1000000}`;
  const user = await page.evaluate(async (last) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + 'users', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
      body: JSON.stringify({ first_name: 'Sina', last_name: last }),
    });
    return (await res.json()) as { id: number; username: string; password: string };
  }, last);

  await login(page, user.username, user.password);
  await openKonto(page);
  await kontoBereich(page, 'Konto löschen');
  const card = page.locator('.delete-account-card');
  await expect(card).toContainText('Für die Chronik bleiben');
  await shot(page, 'konto-loeschen');
  await card.getByLabel('Aktuelles Passwort').fill('falsch');
  await card.locator('form').getByRole('button', { name: 'Konto löschen' }).click();
  await askOk(page);
  await expect(card.locator('.form-error')).toHaveText('Das aktuelle Passwort ist falsch.');
  await card.getByLabel('Aktuelles Passwort').fill(user.password);
  await card.locator('form').getByRole('button', { name: 'Konto löschen' }).click();
  await askOk(page);
  await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();

  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/verwaltung/ehemalige');
  await expect(page.locator('.row', { hasText: last })).toBeVisible();
});
