import { devices, expect } from '@playwright/test';
import { askCancel } from '../ask';
import {
  quietPage,
  test,
  PASSWORD,
  ADMIN_PASSWORD,
  adminMenu,
  openKonto,
  kontoBereich,
  STANDALONE,
  fillLogin,
  login,
  shot,
  appReady,
} from './helpers';

test.describe.configure({ mode: 'serial' });

test('iPhone: Banner führt zur bebilderten Installationsanleitung', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.evaluate(() => localStorage.removeItem('kompanie-install-hint-dismissed'));
  await page.reload();
  const banner = page.locator('.install-hint');
  await expect(banner).toContainText('Die App aufs Handy holen');
  await shot(page, '12-install-banner');
  await banner.getByRole('button', { name: "So geht's" }).click();
  await expect(page.locator('.topbar-title')).toHaveText('App installieren');
  await expect(page.locator('.install-step')).toHaveCount(4);
  await expect(page.locator('.install-pic text', { hasText: new URL(page.url()).host }).first()).toBeAttached();
  await expect(page.getByRole('button', { name: 'iPhone / iPad' })).toHaveAttribute('aria-pressed', 'true');
  await shot(page, '13-install-ios');
  await page.getByRole('button', { name: 'Android' }).click();
  await expect(page.locator('.install-step')).toHaveCount(3);

  // Eigene Adresse zum Weitergeben öffnet direkt die Anleitung.
  await page.goto('/app/installieren/');
  await expect(page.locator('.topbar-title')).toHaveText('App installieren');
  await expect(page).toHaveURL(/\/app\/#\/installieren$/);
  await expect(page.locator('.install-share code')).toHaveText(/\/app\/installieren\/$/);

  // Ausblenden bleibt gespeichert.
  await page.goto('/app/#/termine');
  await page.getByRole('button', { name: 'Hinweis schließen' }).click();
  await page.reload();
  await expect(page.locator('.topbar')).toBeVisible();
  await expect(page.locator('.install-hint')).toHaveCount(0);

  await login(page, 'mitglied1');
  await openKonto(page);
  await kontoBereich(page, 'App aufs Handy holen');
  await page.getByRole('button', { name: 'App installieren' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('App installieren');
});

test.describe('Android', () => {
  const { defaultBrowserType: _ignored, ...pixel } = devices['Pixel 7'];
  test.use(pixel);

  test('Neues App-Symbol: die installierte App zeigt einmal, wie man es bekommt', async ({ page }) => {
    await page.context().clearCookies();
    // Als installierte App gestartet
    await page.addInitScript(() => {
      const matchMedia = window.matchMedia.bind(window);
      window.matchMedia = (q: string) => (q.includes('display-mode: standalone') ? ({ matches: true } as MediaQueryList) : matchMedia(q));
    });
    await page.goto('/app/');
    await expect(page.locator('.topbar')).toBeVisible();
    await expect(page.locator('.install-hint')).toHaveCount(0);

    await page.evaluate(() => localStorage.setItem('kompanie-app-icon', 'vorher'));
    await page.reload();
    const hint = page.locator('.install-hint');
    await expect(hint).toContainText('Neues App-Symbol');
    await shot(page, '12-app-symbol-hinweis');
    await hint.getByRole('button', { name: "So geht's" }).click();
    const guide = page.locator('.install-icon');
    await expect(guide).toContainText('Deinstallieren');
    await expect(guide.locator('code')).toHaveText(/\/app\/installieren\/$/);
    await shot(page, '12-app-symbol-anleitung');

    await page.goto('/app/#/termine');
    await page.getByRole('button', { name: 'Hinweis schließen' }).click();
    await page.reload();
    await expect(page.locator('.topbar')).toBeVisible();
    await expect(hint).toHaveCount(0);
  });

  test('Installieren-Knopf öffnet den Installationsdialog des Browsers', async ({ page }) => {
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar')).toBeVisible();
    await page.evaluate(() => {
      const w = window as unknown as { __prompted: number };
      w.__prompted = 0;
      const ev = new Event('beforeinstallprompt', { cancelable: true }) as Event & Record<string, unknown>;
      ev.prompt = () => {
        w.__prompted++;
        return Promise.resolve();
      };
      ev.userChoice = Promise.resolve({ outcome: 'accepted' });
      window.dispatchEvent(ev);
    });
    const button = page.locator('.install-hint').getByRole('button', { name: 'Installieren' });
    await expect(button).toBeVisible();
    await shot(page, '14-install-android');
    await button.click();
    await expect(page.locator('.toast')).toContainText('Die App wird installiert');
    expect(await page.evaluate(() => (window as unknown as { __prompted: number }).__prompted)).toBe(1);
    await expect(page.locator('.install-hint').getByRole('button', { name: "So geht's" })).toBeVisible();
  });

  test('Anleitung in Chrome: Hinweis aufs Warten, bis Chrome den Installieren-Knopf freigibt', async ({ page }) => {
    await page.goto('/app/#/installieren');
    await expect(page.locator('.install-wait')).toContainText('30 Sekunden');
    await page.evaluate(() => {
      const ev = new Event('beforeinstallprompt', { cancelable: true }) as Event & Record<string, unknown>;
      ev.prompt = () => Promise.resolve();
      ev.userChoice = Promise.resolve({ outcome: 'dismissed' });
      window.dispatchEvent(ev);
    });
    await expect(page.locator('.install-intro').getByRole('button', { name: 'App installieren' })).toBeVisible();
    await expect(page.locator('.install-wait')).toHaveCount(0);
  });

  // Andere Browser als Chrome: Hinweis mit Grund (androidBrowser.ts), Weg zu Chrome und Schritte im eigenen Browser.
  for (const [name, ua, expected] of [
    ['Firefox', 'Mozilla/5.0 (Android 14; Mobile; rv:145.0) Gecko/145.0 Firefox/145.0', 'Firefox legt nur eine Verknüpfung'],
    [
      'Samsung Internet',
      'Mozilla/5.0 (Linux; Android 14; SM-S921B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36',
      'Ab Android 14 blockiert Google Play Protect',
    ],
    [
      'eingebauter Browser',
      'Mozilla/5.0 (Linux; Android 14; Pixel 8 Build/AP2A; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/158.0.0.0 Mobile Safari/537.36',
      'können keine Apps installieren und keine Benachrichtigungen zeigen',
    ],
  ] as const) {
    test(`Anleitung in ${name}: Hinweis mit Grund und Weg zu Chrome`, async ({ browser }) => {
      const context = await browser.newContext({ ...pixel, userAgent: ua, locale: 'de-DE' });
      const page = await context.newPage();
      await page.goto('/app/#/installieren');
      await expect(page.locator('.install-warn')).toContainText(expected);
      if (name === 'Firefox') {
        await expect(page.locator('.install-warn')).toContainText('Automatisch hinzufügen');
        await expect(page.locator('.install-warn').getByRole('link', { name: 'In Chrome öffnen' })).toHaveAttribute(
          'href',
          /^intent:\/\/.+package=com\.android\.chrome;S\.browser_fallback_url=https%3A%2F%2Fplay\.google\.com%2F.+;end$/,
        );
        await expect(page.locator('.install-warn').getByRole('link', { name: 'Chrome herunterladen' })).toHaveAttribute(
          'href',
          'https://play.google.com/store/apps/details?id=com.android.chrome',
        );
      }
      await expect(page.locator('.install-trouble')).toContainText('Xiaomi');
      await context.close();
    });
  }
});

test('Angemeldet bleiben ist vorausgewählt und hält rund 400 Tage', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.locator('.topbar').getByRole('button', { name: 'Login' }).click();
  await expect(STANDALONE ? page.getByLabel('Angemeldet bleiben') : page.locator('#rememberme')).toBeChecked();
  await fillLogin(page, 'mitglied1', PASSWORD);
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  const cookie = (await page.context().cookies()).find((c) =>
    STANDALONE ? c.name === 'kompanie_session' : c.name.startsWith('wordpress_logged_in_'),
  );
  expect(cookie).toBeDefined();
  const days = (cookie!.expires - Date.now() / 1000) / 86400;
  expect(days).toBeGreaterThan(390);
});

test('Admin wird durch die Einrichtung geführt', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const hint = page.locator('.setup-hint');
  await expect(hint).toBeVisible();
  // Die Karte hat Innenabstand und hält Abstand zu dem, was darunter folgt.
  const style = await hint.evaluate((el) => {
    const s = getComputedStyle(el);
    return { padding: parseFloat(s.paddingLeft), margin: parseFloat(s.marginBottom) };
  });
  expect(style.padding).toBeGreaterThan(0);
  expect(style.margin).toBeGreaterThan(0);
  await hint.getByRole('button', { name: 'Einrichtung starten' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Einrichtung');
  // Erster Schritt: Bereiche wählen. Ohne Galerie entfällt deren Schritt.
  await expect(page.getByRole('heading', { name: 'Willkommen!' })).toBeVisible();
  await page.getByRole('checkbox', { name: /^Galerie/ }).uncheck();
  await page.getByRole('button', { name: 'Weiter', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Kalender für Mitglieder' })).toBeVisible();
  // Kalender (und bei der eigenständigen Version Neuigkeiten) lassen sich überspringen.
  let importStep = false;
  while ((await page.getByRole('heading', { name: 'Fast fertig' }).count()) === 0) {
    importStep ||= (await page.getByRole('heading', { name: 'Mitglieder übernehmen' }).count()) > 0;
    await expect(page.getByRole('heading', { name: 'Galerie', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Weiter', exact: true }).click();
  }
  expect(importStep).toBe(true);
  await page.getByRole('button', { name: 'Einrichtung abschließen' }).click();
  await expect(page).toHaveURL(/#\/verwaltung$/);
  await expect(hint).toHaveCount(0);
  const nav = page.getByRole('navigation', { name: 'Hauptnavigation' });
  await expect(nav.getByRole('button', { name: 'Galerie' })).toHaveCount(0);
  await page.reload();
  await expect(page.locator('.tabbar').getByRole('button', { name: 'Meins' })).toBeVisible();
  await expect(hint).toHaveCount(0);
  await expect(nav.getByRole('button', { name: 'Galerie' })).toHaveCount(0);
  // Ausgeschaltet heißt auch auf dem Server gesperrt.
  await page.context().clearCookies();
  const blocked = await page.request.get(STANDALONE ? '/app/api/v1/gallery' : '/?rest_route=/kompanie-app/v1/gallery');
  expect(blocked.status()).toBe(403);
  expect((await blocked.json()).code).toBe('feature_disabled');

  // Einstellungen → Bereiche: Galerie wieder einschalten, die Alben sind unverändert da.
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/bereiche');
  const bereiche = page.locator('.settings-section', { hasText: 'Bereiche' }).first();
  // Der Schalter speichert sofort und zeigt den neuen Stand erst nach der Antwort des Servers.
  await bereiche.getByRole('checkbox', { name: /^Galerie/ }).click();
  await expect(page.locator('.toast')).toHaveText('Galerie eingeschaltet');
  await expect(bereiche.getByRole('checkbox', { name: /^Galerie/ })).toBeChecked();
  await nav.getByRole('button', { name: 'Galerie' }).click();
  await expect(page.locator('.album-card', { hasText: 'Sommerfest' })).toBeVisible();

  // Ausschalten nur nach Rückfrage; Abbrechen lässt den Bereich an.
  await page.goto('/app/#/einstellungen/bereiche');
  await bereiche.getByRole('checkbox', { name: /^Galerie/ }).click();
  await expect(page.locator('.ask-message')).toContainText('Die Daten bleiben erhalten');
  await askCancel(page);
  await expect(bereiche.getByRole('checkbox', { name: /^Galerie/ })).toBeChecked();

  // Wer kein Admin ist, kommt nicht an die Bereiche.
  await login(page, 'verwalter');
  await page.goto('/app/#/einstellungen/bereiche');
  await expect(page.getByRole('heading', { name: 'Bereiche' })).toHaveCount(0);
});

test('Admin sieht Zustand, Updates und lädt eine Sicherung herunter', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await expect(page.locator('.topbar-title')).toHaveText('Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Zustand und Updates', { exact: true }) })
    .click();
  const status = page.locator('.settings-section', { hasText: 'Zustand der App' });
  await expect(status.locator('.status-item').first()).toBeVisible();
  // Die Test-Instanz ist kein Paket aus einem Release: keine Updates über die App.
  await expect(page.getByText(/bekommt keine Updates über die App/)).toBeVisible();
  // Fehlerprotokoll mit den Fehlertexten bleibt auf dem Server (ohne Statusmeldungen sichtbar).
  await expect(page.getByRole('heading', { name: 'Fehlerprotokoll' })).toBeVisible();

  await expect(status.locator('.status-item.status-warn', { hasText: 'Datensicherung' })).toBeVisible();
  await page.getByRole('button', { name: '‹ Einstellungen' }).click();
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Datensicherung', { exact: true }) })
    .click();
  const backup = page.locator('.settings-section', { hasText: 'Datensicherung' });
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    backup.getByRole('button', { name: 'Sicherung herunterladen' }).click(),
  ]);
  expect(download.suggestedFilename()).toMatch(/^sicherung-\d{4}-\d{2}-\d{2}\.json$/);
  // Der Server schreibt die Datei Stück für Stück direkt in den Download (eigene Route statt API-Antwort).
  expect(decodeURIComponent(download.url())).toMatch(/sicherung\/?$/);
  const data = JSON.parse(await (await import('node:fs/promises')).readFile((await download.path())!, 'utf8'));
  expect(data.format).toBe('kompanie-app-backup');
  expect(data.variant).toBe(STANDALONE ? 'standalone' : 'wordpress');
  expect(Object.keys(data.tables)).toContain('events');
  // Die Sicherung (und alles unter /admin/) landet nie im Speicher des Service Workers. Gegenprobe: Der
  // Service Worker steuert die Seite und hat andere API-Antworten gespeichert (sonst wäre die Prüfung leer).
  const cachedUrls = () =>
    page.evaluate(async () => {
      const urls: string[] = [];
      for (const name of await caches.keys()) {
        for (const req of await (await caches.open(name)).keys()) urls.push(decodeURIComponent(req.url));
      }
      return urls;
    });
  await appReady(page);
  const apiBase = await page.evaluate(() => new URL(window.KOMPANIE_CONFIG!.apiBase, location.href).href);
  await expect.poll(async () => (await cachedUrls()).some((u) => u.startsWith(decodeURIComponent(apiBase)))).toBe(true);
  expect((await cachedUrls()).filter((u) => u.includes('/admin/') || /[/=]sicherung\/?$/.test(u))).toEqual([]);
  // Vorher gelb (noch nie gesichert), nach dem Herunterladen grün.
  // Neu geladen: Die Seite fragt den Server (Verwaltung kommt nie aus dem Speicher des Service Workers), nicht den
  // Stand im Speicher der App von vor dem Herunterladen.
  await page.goto('/app/#/einstellungen/zustand');
  await page.reload();
  await expect(status.locator('.status-item.status-ok', { hasText: 'Datensicherung' })).toBeVisible();
  await shot(page, '19-wartung');
});

test('Zustand der App: Galerie nennt den Grund und führt zur aufgeklappten Liste der Dateien', async ({ page }) => {
  // Antworten nur ergänzt: Die Testdaten haben keine Dateien, die sich nicht laden ließen.
  const text = '1 Video hat ein Format, das die App nicht abspielen kann (nur MP4 und WebM).';
  const api = (path: string) => (url: URL) => decodeURIComponent(url.href).includes(path);
  await page.context().route(api('/admin/status'), async (route) => {
    const res = await route.fetch();
    const body = await res.json();
    const link = { link: 'einstellungen/galerie/nicht-geladen', link_label: 'Betroffene Dateien anzeigen' };
    body.items = body.items.map((i: { key: string }) => (i.key === 'gallery' ? { ...i, level: 'warn', text, ...link } : i));
    await route.fulfill({ response: res, json: body });
  });
  await page.context().route(api('/admin/settings'), async (route) => {
    const res = await route.fetch();
    const body = await res.json();
    body.gallery.status.failed = 1;
    await route.fulfill({ response: res, json: body });
  });
  const photo = { id: 1, name: 'umzug.avi', album: '2009 · Umzug', intern: false, attempts: 5, unsupported: true };
  const failed = {
    ...photo,
    error: 'Videoformat nicht unterstützt (nur MP4 und WebM).',
    drive_url: 'https://drive.google.com/file/d/X/view',
  };
  await page.context().route(api('/admin/gallery/failed'), (route) => route.fulfill({ json: { photos: [failed], total: 1 } }));

  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/zustand');
  const item = page.locator('.status-item.status-warn', { hasText: text });
  await expect(item).toBeVisible();
  await shot(page, '19-zustand-galerie');
  await item.getByRole('link', { name: 'Betroffene Dateien anzeigen' }).click();
  const list = page.locator('.gallery-failed');
  await expect(list.getByText('umzug.avi')).toBeInViewport();
  await expect(list.getByText('1 Datei ließ sich nicht laden – anzeigen')).toBeInViewport();
  await shot(page, '19-galerie-nicht-geladen');
  // Zuklappen geht weiter
  await list.locator('summary').click();
  await expect(list.getByText('umzug.avi')).toBeHidden();
  await page.context().unrouteAll({ behavior: 'ignoreErrors' });
});

test('Zustand der App: Hintergrundaufgaben zeigen die Cron-Adresse auch bei Grün', async ({ page }) => {
  // Antwort ergänzt: Die Zeile gibt es nur in der eigenständigen Version, und ihr Text hängt vom Server ab.
  const url = 'https://app.beispiel.de/app/cron?key=0123456789abcdef0123456789abcdef';
  const cron = { key: 'cron', label: 'Hintergrundaufgaben', level: 'ok', text: `Zuverlässiger ist ein Cronjob: ${url}` };
  await page.context().route(
    (u: URL) => decodeURIComponent(u.href).includes('/admin/status'),
    async (route) => {
      const res = await route.fetch();
      const body = await res.json();
      body.items = [...body.items.filter((i: { key: string }) => i.key !== 'cron'), cron];
      await route.fulfill({ response: res, json: body });
    },
  );
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/zustand');
  const item = page.locator('.status-item.status-ok', { hasText: 'Hintergrundaufgaben' });
  await expect(item).toContainText(url);
  // Die lange Adresse bricht am Handy um, statt aus der Karte zu ragen.
  expect(await item.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
  // Bei den übrigen grünen Zeilen bleibt der Text weg.
  await expect(page.locator('.status-item.status-ok', { hasText: 'Server' }).locator('.small')).toHaveCount(0);
  await item.scrollIntoViewIfNeeded();
  await shot(page, '19-zustand-cron');
  await page.context().unrouteAll({ behavior: 'ignoreErrors' });
});

test('Impressum und Datenschutz: Admin trägt die Links ein, alle sehen sie (Anmeldung, Hilfe, Konto), Ampel wird grün', async ({
  page,
  browser,
}) => {
  const imprint = 'https://www.beispiel.de/impressum';
  const privacy = 'https://www.beispiel.de/datenschutz';
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/zustand');
  const status = page.locator('.settings-section', { hasText: 'Zustand der App' });
  await expect(status.locator('.status-item.status-warn', { hasText: 'Impressum und Datenschutz' })).toBeVisible();

  await page.goto('/app/#/einstellungen/rechtliches');
  const form = page.locator('.settings-section', { hasText: 'Impressum und Datenschutz' });
  // Ungültige Adresse: Der Server lehnt sie ab, nichts wird gespeichert.
  await form.getByLabel('Impressum').fill('javascript:alert(1)');
  await form.getByLabel('Impressum').evaluate((el) => el.setAttribute('type', 'text'));
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(form.locator('.form-error')).toContainText('Adresse des Impressums');
  await form.getByLabel('Impressum').fill(imprint);
  await form.getByLabel('Datenschutzerklärung').fill(privacy);
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  // Gleich im Konto sichtbar, ohne neu zu laden.
  await openKonto(page);
  const konto = page.locator('.account-legal');
  await expect(konto.getByRole('link', { name: 'Impressum' })).toHaveAttribute('href', imprint);
  await expect(konto.getByRole('link', { name: 'Datenschutz' })).toHaveAttribute('href', privacy);
  await page.goto('/app/#/einstellungen/zustand');
  await page.reload();
  await expect(status.locator('.status-item.status-ok', { hasText: 'Impressum und Datenschutz' })).toBeVisible();

  // Ohne Anmeldung: in der Hilfe und (eigenständig) auf der Anmeldeseite, in einem neuen Fenster.
  const guest = await quietPage(browser);
  await guest.goto('/app/#/hilfe');
  const hilfe = guest.locator('.legal-links');
  await expect(hilfe.getByRole('link', { name: 'Impressum' })).toHaveAttribute('href', imprint);
  await expect(hilfe.getByRole('link', { name: 'Datenschutz' })).toHaveAttribute('target', '_blank');
  if (STANDALONE) {
    await guest.goto('/app/#/anmelden');
    await expect(guest.locator('form.login').getByRole('link', { name: 'Datenschutz' })).toHaveAttribute('href', privacy);
  }
  await guest.close();

  // Aufräumen: Links entfernen, die Ampel ist wieder gelb.
  await page.goto('/app/#/einstellungen/rechtliches');
  await form.getByLabel('Impressum').fill('');
  await form.getByLabel('Datenschutzerklärung').fill('');
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await openKonto(page);
  await expect(page.locator('.account-legal')).toHaveCount(0);
});
