import { expect, type Page, type Request } from '@playwright/test';
import { test, ADMIN_PASSWORD, internMenu, login, shot } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Tab-Wechsel zeigt sofort die zuletzt geladenen Daten', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  // Ab jetzt antwortet die API für Termine sehr langsam: Die Liste muss trotzdem sofort da sein.
  await page.context().route(/events/, async (route) => {
    await new Promise((r) => setTimeout(r, 8000));
    await route.continue().catch(() => undefined);
  });
  try {
    await page.getByRole('button', { name: 'News' }).click();
    await expect(page.locator('.news-card').first()).toBeVisible();
    await page.getByRole('button', { name: 'Termine', exact: true }).click();
    await expect(page.getByText('Tag der offenen Tür')).toBeVisible({ timeout: 1500 });
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test('Beim ersten Öffnen ohne gemerktes Gerüst steht ein allgemeines in der Form der Seite, keine Ladeschnecke', async ({ page }) => {
  await page.goto('/app/#/news');
  await expect(page.locator('.tabbar')).toBeVisible();
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  // Gemerkte Gerüste löschen, erst danach (ohne weiteres Laden) neu laden: wie das erste Öffnen auf einem Gerät
  await page.context().route(/news/, async (route) => {
    await new Promise((r) => setTimeout(r, 8000));
    await route.continue().catch(() => undefined);
  });
  try {
    await page.evaluate(async () => {
      await caches.delete('kompanie-ansicht-geruest-v1');
      await caches.delete('kompanie-data-v2');
    });
    await page.reload();
    await expect(page.locator('.skeleton[data-shape="news"] .news-card').first()).toBeVisible({ timeout: 1500 });
    await expect(page.getByRole('status').filter({ hasText: 'Lädt …' })).toHaveCount(1);
    await expect(page.locator('.spinner')).toHaveCount(0);
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test('Ohne gespeicherte Daten zeigt eine Seite beim Laden ihr Gerüst statt „Lädt …“', async ({ page }) => {
  await page.context().clearCookies();
  // Laufende Abrufe der News, auch die des Service Workers (die sieht nur der Kontext, nicht die Seite).
  const running = new Set<Request>();
  page.context().on('request', (r) => /news/.test(r.url()) && running.add(r));
  page.context().on('requestfinished', (r) => running.delete(r));
  page.context().on('requestfailed', (r) => running.delete(r));
  const layouts = () =>
    page.evaluate(async () => {
      const cache = await caches.open('kompanie-ansicht-geruest-v1');
      return Promise.all((await cache.keys()).map(async (k) => decodeURIComponent(k.url) + (await (await cache.match(k))!.text())));
    });
  // Erst über die Navigation zu den News, später direkt: Das Gerüst muss trotzdem passen.
  await page.goto('/app/');
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await page.getByRole('button', { name: 'News' }).click();
  await expect(page.locator('.news-card').first()).toBeVisible();
  // Sofort weiter (wie in WordPress, wo die Daten schnell da sind): Das Gerüst ist trotzdem gemerkt.
  await page.getByRole('button', { name: 'Termine', exact: true }).click();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect.poll(async () => (await layouts()).some((l) => l.includes('/news|'))).toBe(true);
  // Nur der Aufbau, kein Text
  expect((await layouts()).join('')).not.toContain('Tag der offenen Tür');

  // Keine gespeicherten Daten (auch nicht beim Service Worker), News antworten sehr langsam. Erst verlangsamen, dann
  // leeren: Ein Abruf des Service Workers, der vorher begann, speichert seine Antwort sonst nach dem Löschen wieder, und
  // die News kämen beim Neuladen sofort, ohne Gerüst. Also warten, bis er fertig ist, und prüfen, dass es leer bleibt.
  await page.context().route(/news/, async (route) => {
    await new Promise((r) => setTimeout(r, 8000));
    await route.continue().catch(() => undefined);
  });
  try {
    const before = [...running];
    await expect.poll(() => before.filter((r) => running.has(r)).length).toBe(0);
    await expect
      .poll(() =>
        page.evaluate(async () => {
          await caches.delete('kompanie-data-v2');
          await new Promise((r) => setTimeout(r, 300));
          const cache = await caches.open('kompanie-data-v2');
          return (await cache.keys()).some((k) => k.url.includes('news'));
        }),
      )
      .toBe(false);
    await page.goto('/app/#/news');
    await page.reload();
    // Das gemerkte Gerüst (ohne data-shape), nicht das allgemeine
    await expect(page.locator('.skeleton:not([data-shape]) .news-card').first()).toBeVisible({ timeout: 1500 });
    await expect(page.locator('.skeleton[data-shape]')).toHaveCount(0);
    await shot(page, 'geruest-news');
    await expect(page.locator('.news-card:not(.skeleton .news-card)').first()).toBeVisible({ timeout: 15000 });
    await expect(page.locator('.skeleton')).toHaveCount(0);
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test.describe('Vorabladen (Issue #104)', () => {
  // page.route und page.on('request') sehen Anfragen, die der Service Worker selbst stellt, nicht.
  test.use({ serviceWorkers: 'block' });

  /** Pfad einer API-Anfrage: eigenständig …/api/v1/…, WordPress …/kompanie-app/v1/… (auch ?rest_route=…) */
  const API_PATH = /\/(?:api|kompanie-app)\/v1(\/[^?&]*)/;

  /** Anfragen an die API mitschreiben (Pfad, z. B. „/news“), dazu Antworten mit 403. preview: nur die der Vorschau. */
  function watchApi(page: Page, preview = false) {
    const paths: string[] = [];
    const forbidden: string[] = [];
    page.on('request', (r) => {
      const m = decodeURIComponent(r.url()).match(API_PATH);
      if (m && r.method() === 'GET' && (!preview || r.headers()['x-kompanie-preview'])) paths.push(m[1]);
    });
    page.on('response', (r) => {
      if (r.status() === 403) forbidden.push(r.url());
    });
    return { paths, forbidden, count: (p: string) => paths.filter((x) => x === p).length };
  }

  /** Termine sind geladen (mit oder ohne öffentliche Termine, je nachdem, welche Tests vorher liefen). */
  const startPageLoaded = (page: Page) => expect(page.getByText(/Tag der offenen Tür|Zurzeit steht nichts an/)).toBeVisible();

  /** Datensparmodus (navigator.connection.saveData) wie in Chrome auf Android */
  const saveData = (page: Page) =>
    page.addInitScript(() => Object.defineProperty(navigator, 'connection', { value: { saveData: true, effectiveType: '4g' } }));

  /** API ab jetzt sehr langsam: Was nicht schon vorab da ist, zeigt „Lädt …“ bzw. das Gerüst. */
  // Nur Anfragen an die API bremsen, nicht Programmteile, deren Name zufällig passt (z. B. galleryIcons-….js)
  const slowApi = (page: Page, re: RegExp) =>
    page.route(
      (url) => re.test(decodeURIComponent(url.toString()).match(API_PATH)?.[1] ?? ''),
      async (route) => {
        await new Promise((r) => setTimeout(r, 8000));
        await route.continue().catch(() => undefined);
      },
    );

  test('Leerlauf: Die übrigen Tabs sind beim ersten Öffnen sofort da, ohne 403', async ({ page }) => {
    const api = watchApi(page);
    await login(page, 'mitglied1');
    await expect(page.getByText('Vereinsabend')).toBeVisible();
    // Nach dem Start im Leerlauf, eins nach dem anderen (Reihenfolge der Tab-Leiste)
    await expect.poll(() => api.count('/me')).toBeGreaterThan(0);
    for (const p of ['/news', '/gallery', '/documents', '/directory']) expect(api.count(p), p).toBeGreaterThan(0);
    // Nichts aus der Verwaltung (Mitglied hat keine), keine abgelehnten Anfragen
    expect(api.paths.filter((p) => p.startsWith('/admin'))).toEqual([]);
    expect(api.forbidden).toEqual([]);

    await slowApi(page, /news|gallery|documents/);
    try {
      const tabbar = page.locator('.tabbar');
      await tabbar.getByRole('button', { name: 'News' }).click();
      await expect(page.locator('.news-card').first()).toBeVisible({ timeout: 1500 });
      await tabbar.getByRole('button', { name: 'Galerie' }).click();
      await expect(page.locator('.album-card').first()).toBeVisible({ timeout: 1500 });
      await internMenu(page, 'Dokumente');
      await expect(page.locator('.doc-group, .empty').first()).toBeVisible({ timeout: 1500 });
      await expect(page.locator('.loading, .skeleton')).toHaveCount(0);
    } finally {
      await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
  });

  test('Sitzung endet, während im Hintergrund vorab geladen wird: keine Weiterleitung zur Anmeldung', async ({ page }) => {
    const api = watchApi(page);
    await login(page, 'mitglied1');
    await expect(page.getByText('Vereinsabend')).toBeVisible();
    // Abgemeldet (z. B. Sitzung abgelaufen), bevor die App im Leerlauf vorab lädt: /me antwortet dann mit 401.
    await page.context().clearCookies();
    await expect.poll(() => api.count('/me')).toBeGreaterThan(0);
    await page.waitForTimeout(500);
    await expect(page).not.toHaveURL(/#\/anmelden|wp-login\.php/);
    await expect(page.getByText('Vereinsabend')).toBeVisible();
  });

  test('Antippen: Die Anfrage startet bei pointerdown, vor dem Wechsel der Ansicht; ebenso ein Album', async ({ page }) => {
    // Im Datensparmodus lädt die App im Leerlauf nichts vorab: So zählt hier nur das Antippen.
    await saveData(page);
    const api = watchApi(page);
    await page.context().clearCookies();
    await page.goto('/app/');
    await startPageLoaded(page);
    const news = page.locator('.tabbar').getByRole('button', { name: 'News' });
    await news.dispatchEvent('pointerdown');
    await expect.poll(() => api.count('/news')).toBe(1);
    await expect(page).not.toHaveURL(/#\/news/);
    await news.click();
    await expect(page.locator('.news-card').first()).toBeVisible();
    // Die Ansicht wartet auf die schon laufende Anfrage bzw. nimmt ihre Antwort, statt noch einmal zu fragen.
    expect(api.count('/news')).toBe(1);

    await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
    const album = page.locator('.album-card', { hasText: 'Sommerfest' });
    await expect(album).toBeVisible();
    const before = api.paths.filter((p) => /^\/gallery\/\d+$/.test(p)).length;
    await album.dispatchEvent('pointerdown');
    await expect.poll(() => api.paths.filter((p) => /^\/gallery\/\d+$/.test(p)).length).toBe(before + 1);
    await album.click();
    await expect(page.locator('.photo')).toHaveCount(2);
    expect(api.paths.filter((p) => /^\/gallery\/\d+$/.test(p)).length).toBe(before + 1);
  });

  test('Datensparmodus: im Leerlauf nichts vorab', async ({ page }) => {
    await saveData(page);
    const api = watchApi(page);
    await page.context().clearCookies();
    await page.goto('/app/');
    await startPageLoaded(page);
    // Ohne Datensparmodus käme die erste Vorab-Anfrage nach etwa einer Sekunde (Test oben).
    await page.waitForTimeout(3000);
    expect(api.count('/news')).toBe(0);
    expect(api.count('/gallery')).toBe(0);
  });

  test('Vorschau „App als Rolle ansehen“: kein Vorabladen, auch nicht beim Antippen', async ({ page }) => {
    await login(page, 'admin', ADMIN_PASSWORD);
    await page.evaluate(() => sessionStorage.setItem('kompanie-preview', '@public'));
    // Nur Anfragen der Vorschau: Die Admin-Ansicht davor lädt im Leerlauf noch vorab.
    const api = watchApi(page, true);
    await page.goto('/app/#/termine');
    await page.reload();
    await expect(page.locator('.preview-banner')).toHaveText(/Vorschau ohne Anmeldung/);
    await startPageLoaded(page);
    expect(api.paths.length).toBeGreaterThan(0); // Die Vorschau lädt ihre Startseite mit dem Header.
    await page.waitForTimeout(3000);
    await page.locator('.tabbar').getByRole('button', { name: 'News' }).dispatchEvent('pointerdown');
    await page.waitForTimeout(500);
    expect(api.count('/news')).toBe(0);
    expect(api.count('/gallery')).toBe(0);
    await page.locator('.preview-banner').getByRole('button', { name: 'Beenden' }).click();
    await expect(page.locator('.preview-banner')).toHaveCount(0);
  });
});
