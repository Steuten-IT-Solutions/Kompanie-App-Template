import { devices, expect } from '@playwright/test';
import { test, openKonto, kontoBereich, login, shot, fakePush } from './helpers';

test.describe.configure({ mode: 'serial' });

test('iPhone im Browser-Tab: Fenster nach der Anmeldung führt zu „App installieren“', async ({ page }) => {
  await page.goto('/app/');
  await page.evaluate(() => {
    localStorage.setItem('e2e-keep-push-hint', '1');
    localStorage.removeItem('kompanie-push-hint-later');
    localStorage.removeItem('kompanie-push-hint-round');
  });
  await login(page, 'mitglied1');
  const hint = page.getByRole('dialog', { name: 'Nichts mehr verpassen' });
  await expect(hint).toContainText('nur in der installierten App');
  await hint.getByRole('button', { name: 'App installieren' }).click();
  await expect(page).toHaveURL(/#\/installieren$/);
  await expect(hint).toHaveCount(0);
  // Einmal je Runde: nach dem Neustart nicht wieder
  await page.goto('/app/');
  await page.reload();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(hint).toHaveCount(0);
});

test('Benachrichtigungen auf dem iPhone: erst die App installieren', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.getByRole('button', { name: 'Bei neuen Terminen benachrichtigen' }).click();
  await expect(page.getByText('nur in der installierten App')).toBeVisible();
  await page.getByRole('button', { name: 'App installieren' }).click();
  await expect(page).toHaveURL(/#\/installieren$/);
});

test.describe('Android', () => {
  const { defaultBrowserType: _browser, ...pixel } = devices['Pixel 7'];
  test.use(pixel);

  test('Benachrichtigungen: Gast ohne Konto und Mitglied schalten sie ein und aus', async ({ page }) => {
    await fakePush(page);
    await page.context().clearCookies();
    await page.goto('/app/');
    await page.evaluate(() => navigator.serviceWorker.ready);
    await page.getByRole('button', { name: 'Bei neuen Terminen benachrichtigen' }).click();
    await expect(page.getByRole('heading', { name: 'Benachrichtigungen' }).last()).toBeVisible();
    // Gäste: nur Öffentliches
    await expect(page.getByLabel('Termine: neue und geänderte')).toBeChecked();
    await expect(page.getByLabel('Schwarzes Brett: öffentliche Nachrichten')).toBeChecked();
    await expect(page.getByText('Schwarzes Brett: dringende Nachrichten')).toHaveCount(0);
    await expect(page.getByText('Kasse: neue Einträge')).toHaveCount(0);
    await page.getByLabel('News: neue Beiträge').uncheck();
    await page.getByRole('button', { name: 'Benachrichtigungen einschalten' }).click();
    await expect(page.getByRole('button', { name: 'Testnachricht senden' })).toBeVisible();
    await shot(page, '13-benachrichtigungen-gast');
    // Der Service Worker zeigt eine Nachricht an (über das DevTools-Protokoll zugestellt, ohne Push-Dienst).
    await page.context().grantPermissions(['notifications']);
    const cdp = await page.context().newCDPSession(page);
    const regs: string[] = [];
    cdp.on('ServiceWorker.workerRegistrationUpdated', (e) => regs.push(...e.registrations.map((r) => r.registrationId)));
    await cdp.send('ServiceWorker.enable');
    await expect.poll(() => regs.length).toBeGreaterThan(0);
    // Headless-Chromium verwirft gelegentlich eine angezeigte Benachrichtigung: Das Push-Ereignis kommt an und
    // showNotification() meldet Erfolg, getNotifications() liefert direkt danach aber nichts (Issue #68, etwa jeder
    // zehnte Lauf). Dann noch einmal zustellen; dieselbe Kennung (tag) ersetzt die vorige, es bleibt eine.
    await expect(async () => {
      await cdp.send('ServiceWorker.deliverPushMessage', {
        origin: new URL(page.url()).origin,
        registrationId: regs[0],
        data: JSON.stringify({ title: 'Neuer Termin', body: 'Sommerfest', route: 'termine', tag: 'termin-1' }),
      });
      await expect
        .poll(
          () =>
            page.evaluate(async () =>
              (await (await navigator.serviceWorker.ready).getNotifications()).map((n) => [n.title, n.body, n.tag, n.data.route, n.icon]),
            ),
          { timeout: 3000 },
        )
        .toEqual([['Neuer Termin', 'Sommerfest', 'termin-1', 'termine', expect.stringMatching(/icons\/icon-192\.png$/)]]);
    }).toPass({ timeout: 15_000 });
    // Der Server kennt das Abo samt Auswahl (auch nach dem Neuladen).
    await page.reload();
    await expect(page.getByRole('button', { name: 'Testnachricht senden' })).toBeVisible();
    await expect(page.getByLabel('News: neue Beiträge')).not.toBeChecked();
    await page.getByRole('button', { name: 'Benachrichtigungen ausschalten' }).click();
    await expect(page.getByRole('button', { name: 'Benachrichtigungen einschalten' })).toBeVisible();

    // Mitglied: eigene Punkte und Kasse, Schalter für Beträge. Erlaubt, aber ausgeschaltet: Nach dem Update fragt das
    // Fenster einmal (pushHint.ts, Runde), danach nicht mehr.
    await login(page, 'mitglied1');
    const once = page.getByRole('dialog', { name: 'Nichts mehr verpassen' });
    await once.getByRole('button', { name: 'Nicht jetzt' }).click();
    await expect(once).toHaveCount(0);
    await page.reload();
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(once).toHaveCount(0);
    await openKonto(page);
    await kontoBereich(page, 'Benachrichtigungen');
    await page.getByRole('button', { name: 'Benachrichtigungen einstellen' }).click();
    await expect(page.getByLabel('Punkte: neue Einträge')).toBeChecked();
    await expect(page.getByLabel('Kasse: neue Einträge')).toBeChecked();
    await expect(page.getByLabel('Schwarzes Brett: dringende Nachrichten')).toBeChecked();
    await expect(page.getByLabel('Umfragen: neue Umfrage und Erinnerung')).toBeChecked();
    await expect(page.getByLabel('Geburtstage: am Tag selbst')).toBeChecked();
    await expect(page.getByLabel('Kasse: Betrag und Grund in der Nachricht zeigen')).not.toBeChecked();
    await page.getByRole('button', { name: 'Benachrichtigungen einschalten' }).click();
    await expect(page.getByRole('button', { name: 'Testnachricht senden' })).toBeVisible();
    await page.getByLabel('Kasse: Betrag und Grund in der Nachricht zeigen').check();
    const device = await page.evaluate(() => JSON.parse(localStorage.getItem('fake-push-sub') ?? 'null').json);
    const status = async () =>
      page.evaluate(async (d) => {
        const c = window.KOMPANIE_CONFIG!;
        const res = await fetch(c.apiBase + 'me/push/status', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [c.csrf.header]: c.csrf.token },
          body: JSON.stringify({ endpoint: d.endpoint }),
        });
        return (await res.json()).subscription;
      }, device);
    await expect.poll(status).toEqual({
      types: [
        'board',
        'board_reminder',
        'polls',
        'birthdays',
        'reports',
        'penalties',
        'points',
        'ranks',
        'titles',
        'events',
        'reminder',
        'lists',
        'work_duties',
        'news',
      ],
      details: true,
    });

    // Abmelden meldet das Gerät beim Server ab.
    await openKonto(page);
    await page.getByRole('button', { name: 'Abmelden' }).click();
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    expect(await page.evaluate(() => localStorage.getItem('fake-push-sub'))).toBeNull();
    await login(page, 'mitglied1');
    expect(await status()).toBeNull();
  });

  test('Nach der Anmeldung: Fenster schaltet Benachrichtigungen mit allen Arten ein, „Nicht jetzt“ blendet es aus', async ({ page }) => {
    await fakePush(page);
    await login(page, 'mitglied1');
    await page.evaluate(() => navigator.serviceWorker.ready);
    const hint = page.getByRole('dialog', { name: 'Nichts mehr verpassen' });
    await expect(hint).toBeVisible();
    await hint.getByRole('button', { name: 'Nicht jetzt' }).click();
    await expect(hint).toHaveCount(0);
    await page.reload();
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(hint).toHaveCount(0);

    // Auch auf einer anderen Seite als der Startseite (z. B. nach einem geteilten Link); ✕ zählt wie „Nicht jetzt“.
    await page.evaluate(() => localStorage.removeItem('kompanie-push-hint-later'));
    await page.goto('/app/#/news');
    await page.reload();
    await expect(hint).toBeVisible();
    await hint.getByRole('button', { name: 'Schließen' }).click();
    await expect(hint).toHaveCount(0);
    expect(await page.evaluate(() => localStorage.getItem('kompanie-push-hint-later'))).not.toBeNull();

    await page.evaluate(() => localStorage.removeItem('kompanie-push-hint-later'));
    await page.goto('/app/');
    await page.reload();
    await hint.getByRole('button', { name: 'Benachrichtigungen einschalten' }).click();
    await expect(page.getByText('Benachrichtigungen sind an')).toBeVisible();
    await expect(hint).toHaveCount(0);
    await openKonto(page);
    await kontoBereich(page, 'Benachrichtigungen');
    await page.getByRole('button', { name: 'Benachrichtigungen einstellen' }).click();
    for (const label of [
      'Punkte: neue Einträge',
      'Schwarzes Brett: dringende Nachrichten',
      'Termine: neue und geänderte',
      'News: neue Beiträge',
    ]) {
      await expect(page.getByLabel(label)).toBeChecked();
    }
    await page.getByRole('button', { name: 'Benachrichtigungen ausschalten' }).click();
    await expect(page.getByRole('button', { name: 'Benachrichtigungen einschalten' })).toBeVisible();
    // Der Browser hat schon gefragt: kein Hinweis mehr, auch wenn sie jetzt aus sind.
    await page.goto('/app/');
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
    await expect(hint).toHaveCount(0);
  });
});
