import { execSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { expect } from '@playwright/test';
import { askCancel, askOk } from '../ask';
import { test, ADMIN_PASSWORD, MANAGER, adminMenu, STANDALONE, login, shot, appReady } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Was ist neu: Admin sieht das Changelog der gebauten Version, Mitglied nicht', async ({ page }) => {
  // So, wie scripts/changelog.php es beim Bauen in die App gelegt hat.
  const changelog = JSON.parse(readFileSync(new URL('../../src/generated/changelog.json', import.meta.url), 'utf8')) as {
    versionen: { version: string; abschnitte: { eintraege: { id: string }[] }[] }[];
    unveroeffentlicht: unknown[] | null;
  };
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Was ist neu', { exact: true }) })
    .click();
  await expect(page).toHaveURL(/#\/einstellungen\/neuerungen$/);
  for (const v of changelog.versionen) {
    await expect(
      page.locator('.changelog-version > summary', { hasText: new RegExp(`Version ${v.version.replace(/\./g, '\\.')}(?![.\\d])`) }),
    ).toBeVisible();
  }
  await expect(page.getByRole('heading', { name: /^Vorabversion/ })).toHaveCount(changelog.unveroeffentlicht ? 1 : 0);
  // Text der aufgeklappten Fassung: Vorabversion oder die installierte bzw. neueste Version (bei WordPress im Test
  // meldet das Plugin 0.1.0, dann ist diese aufgeklappt und nicht die erste Version der Liste)
  await expect(
    page.locator('section.changelog-version .changelog-text h4, details.changelog-version[open] .changelog-text h4').first(),
  ).toBeVisible();
  // Aufgeklappt nur die Vorabversion bzw. eine Version, ältere eingeklappt (Issue #352)
  await expect(page.locator('details.changelog-version[open]')).toHaveCount(changelog.unveroeffentlicht ? 0 : 1);
  if (changelog.versionen.length > 1) {
    // Die letzte eingeklappte Version (bei WordPress im Test ist die letzte Version 0.1.0 die installierte, also offen)
    const versions = page.locator('details.changelog-version');
    const closed = await versions.evaluateAll((els) => els.map((el) => (el as HTMLDetailsElement).open).lastIndexOf(false));
    expect(closed).toBeGreaterThanOrEqual(0);
    const last = versions.nth(closed);
    await expect(last.locator('.changelog-text')).toBeHidden();
    await last.locator('summary').click();
    await expect(last.locator('.changelog-text')).toBeVisible();
  }
  // Einzelne Einträge sind eingeklappt und zeigen nur ihren Titel (ohne Beschreibung); der Pfeil zeigt alles und klappt wieder ein
  const foldEntry = page.locator('.changelog-entry:visible', { has: page.locator('.changelog-fold') }).first();
  if ((await foldEntry.count()) > 0) {
    const fold = foldEntry.locator('.changelog-fold');
    const text = foldEntry.locator('.changelog-entry-text');
    await expect(fold).toHaveAttribute('aria-expanded', 'false');
    await expect(text).toHaveClass(/collapsed/);
    const title = (await text.textContent()) ?? '';
    const closedHeight = (await text.boundingBox())?.height ?? 0;
    await fold.click();
    await expect(fold).toHaveAttribute('aria-expanded', 'true');
    await expect(text).not.toHaveClass(/collapsed/);
    await expect(text).toContainText(`${title}:`);
    expect((await text.boundingBox())?.height ?? 0).toBeGreaterThan(closedHeight);
    await shot(page, '19-was-ist-neu-eintrag-offen');
    await fold.click();
    await expect(text).toHaveClass(/collapsed/);
  }
  await shot(page, '19-was-ist-neu');

  // Link auf einen Eintrag der ältesten Version: Sie klappt auf, der Eintrag ist hervorgehoben und hat den Knopf zum Teilen
  const oldest = changelog.versionen.at(-1);
  const entry = oldest?.abschnitte[0]?.eintraege[0]?.id;
  if (oldest && entry) {
    await page.goto(`/app/#/einstellungen/neuerungen/${entry}`);
    const target = page.locator(`[data-focus-id="${entry}"]`);
    await expect(target).toBeVisible();
    await expect(target).toHaveClass(/focused/);
    await expect(target.getByRole('button', { name: 'Link zu diesem Eintrag teilen' })).toBeVisible();
    // Der verlinkte Eintrag steht ganz da
    await expect(target.locator('.changelog-entry-text')).not.toHaveClass(/collapsed/);
    await expect(page.locator('details.changelog-version', { has: target })).toHaveAttribute('open', '');
    // Einen Eintrag, den es nicht (mehr) gibt: Hinweis, die Seite bleibt benutzbar
    await page.goto('/app/#/einstellungen/neuerungen/e00000000');
    await expect(page.getByText('Den verlinkten Eintrag gibt es so nicht mehr.', { exact: false })).toBeVisible();
    await expect(page.locator('.changelog-version').first()).toBeVisible();
  }

  // Neuere Versionen vom Server stehen oben, eingeklappt und als noch nicht installiert gekennzeichnet
  await page.route('**/admin/update/changelog*', (route) =>
    route.fulfill({
      json: {
        versionen: [
          {
            version: '99.0.0',
            datum: '2026-12-22',
            abschnitte: [
              { art: 'Neu', eintraege: [{ id: 'eaaaaaaaa', titel: 'Künftiges', html: '<strong>Künftiges</strong>: Kommt noch.' }] },
            ],
          },
        ],
        vorab: null,
      },
    }),
  );
  await page.goto('/app/#/einstellungen/neuerungen');
  await page.reload();
  const pending = page.locator('details.changelog-version').first();
  await expect(pending.locator('summary')).toContainText('Version 99.0.0');
  await expect(pending.locator('summary')).toContainText('noch nicht installiert');
  await expect(pending.locator('.changelog-text')).toBeHidden();
  await expect(page.getByText('Es gibt neuere Versionen, die hier noch nicht installiert sind.')).toBeVisible();
  await shot(page, '19-was-ist-neu-neuere');
  await page.unroute('**/admin/update/changelog*');

  await login(page, 'mitglied1');
  await page.goto('/app/#/einstellungen/neuerungen');
  await expect(page.locator('.changelog-text')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: /^Version / })).toHaveCount(0);
});

test('Neue Version: Hinweis „Neu starten“, neu geladen erst auf Knopfdruck und mit Rückfrage bei offenen Eingaben', async ({ page }) => {
  // Neuer Build auf dem Server: Den Abruf von sw.js selbst kann Playwright nicht abfangen. Stattdessen hängt die Seite
  // eine Build-Nummer an die Adresse des Service Workers; eine neue Adresse installiert ihn neu wie ein neuer Build.
  await page.addInitScript(() => {
    // eslint-disable-next-line @typescript-eslint/unbound-method -- unten mit call() aufgerufen
    const register = ServiceWorkerContainer.prototype.register;
    ServiceWorkerContainer.prototype.register = function (url, options) {
      const u = new URL(String(url), location.href);
      u.searchParams.set('e2e-build', localStorage.getItem('e2e-build') ?? '0');
      return register.call(this, u.href, options);
    };
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.reload();
  await appReady(page);
  const hint = page.locator('.update-hint');
  // Der erste Service Worker ist keine neue Version.
  await expect(hint).toHaveCount(0);

  let build = 0;
  const newBuild = async () => {
    // Die neue Version übernimmt erst, wenn die alte nichts mehr zu tun hat (z. B. Daten im Hintergrund nachladen).
    await page.waitForLoadState('networkidle');
    build++;
    await page.evaluate(async (n) => {
      localStorage.setItem('e2e-build', String(n));
      const reg = await navigator.serviceWorker.getRegistration();
      await navigator.serviceWorker.register(reg!.active!.scriptURL, { scope: reg!.scope });
    }, build);
    await expect(hint).toContainText('Die App wurde aktualisiert', { timeout: 15_000 });
  };
  await newBuild();

  // Nichts lädt von selbst neu: Die Eingabe bleibt, „Neu starten“ fragt vorher.
  await adminMenu(page, 'Ämter');
  const field = page.locator('form', { hasText: 'Neues Amt' }).getByLabel('Bezeichnung');
  await field.fill('Nur getippt');
  await page.evaluate(() => ((window as unknown as { vorNeustart: boolean }).vorNeustart = true));
  await hint.getByRole('button', { name: 'Neu starten' }).click();
  await expect(page.locator('.ask-dialog')).toContainText('noch nicht gespeichert');
  await askCancel(page);
  await expect(field).toHaveValue('Nur getippt');
  await expect(hint).toBeVisible();
  await hint.getByRole('button', { name: 'Neu starten' }).click();
  await askOk(page);
  await expect.poll(() => page.evaluate(() => (window as unknown as { vorNeustart?: boolean }).vorNeustart ?? false)).toBe(false);
  await expect(page).toHaveURL(/#\/verwaltung\/aemter/);
  await expect(field).toHaveValue('');
  // Neu gestartet läuft die neue Version: kein Hinweis mehr.
  await expect.poll(() => page.evaluate(() => navigator.serviceWorker.controller?.scriptURL ?? '')).toContain('e2e-build=1');
  await expect(hint).toHaveCount(0);

  // „Später“ blendet den Hinweis aus; eine noch neuere Version zeigt ihn wieder.
  await newBuild();
  await hint.getByRole('button', { name: 'Später' }).click();
  await expect(hint).toHaveCount(0);
  await newBuild();
});

test('Offline: App und zuletzt geladene Termine kommen aus dem Speicher', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  // Erst ab dem nächsten Laden steuert der Service Worker die Seite und speichert Antworten.
  await page.reload();
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  // Gegenprobe: Die Termine liegen wirklich im Speicher des Service Workers.
  await expect
    .poll(() =>
      page.evaluate(async () => {
        for (const name of await caches.keys()) {
          for (const req of await (await caches.open(name)).keys()) if (decodeURIComponent(req.url).includes('events')) return true;
        }
        return false;
      }),
    )
    .toBe(true);
  await page.context().setOffline(true);
  try {
    await page.reload();
    await expect(page.locator('.offline')).toBeVisible();
    await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }
});

test('Service Worker: nach einem Update alte Speicher gelöscht, alle Programmteile offline da, langsames Netz', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  const assets = await page.evaluate(() => {
    const src = document.querySelector<HTMLScriptElement>('script[type="module"][src]')!.src;
    return src.slice(0, src.lastIndexOf('/assets/') + 1);
  });
  await page.evaluate(async (assets) => {
    // Stand vor einem Update: Speicher früherer Versionen (alter Name und voriger Build), kein Service Worker,
    // keine gespeicherte App-Seite. Erst warten, bis die App ihren Service Worker angemeldet hat (nach dem Laden der
    // Seite): Sonst installiert er sich erst danach und speichert die App-Seite vor dem Neuladen.
    await navigator.serviceWorker.ready;
    for (const r of await navigator.serviceWorker.getRegistrations()) await r.unregister();
    await (await caches.open('kompanie-static-v2')).put('/alt.js', new Response('alt'));
    await (await caches.open('kompanie-static-000000000000')).put(assets + 'assets/Alt-0000.js', new Response('alt'));
    await caches.delete('kompanie-data-v2');
  }, assets);
  await page.reload();
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  const statics = () => page.evaluate(async () => (await caches.keys()).filter((k) => k.startsWith('kompanie-static-')));
  await expect.poll(statics).toHaveLength(1);
  expect(['kompanie-static-v2', 'kompanie-static-000000000000']).not.toContain((await statics())[0]);
  // Vorab gespeichert: auch die erst bei Bedarf geladenen Ansichten und die Icons.
  const cached = await page.evaluate(async () => {
    const name = (await caches.keys()).find((k) => k.startsWith('kompanie-static-'))!;
    return (await (await caches.open(name)).keys()).map((r) => new URL(r.url).pathname.split('/').slice(-2).join('/'));
  });
  for (const chunk of ['Verwaltung', 'Einstellungen', 'Installieren', 'Galerie', 'Meins', 'maintenance']) {
    expect(
      cached.some((f) => new RegExp(`^assets/${chunk}-.*\\.js$`).test(f)),
      chunk,
    ).toBe(true);
  }
  expect(cached).toContain('icons/icon-192.png');
  // Auch die App-Seite ist schon gespeichert (beim Installieren, ohne weiteres Laden).
  await expect
    .poll(() => page.evaluate(async () => !!(await (await caches.open('kompanie-data-v2')).match(new URL('./', location.href).href))))
    .toBe(true);

  // Offline: App-Seite und erst bei Bedarf geladene Ansichten kommen aus dem Speicher.
  await page.context().setOffline(true);
  try {
    await page.goto('/app/#/installieren');
    await expect(page.getByRole('heading', { name: 'Die App aufs Handy holen' })).toBeVisible();
    // „?“ öffnet die Hilfeseite zur aktuellen Seite.
    await page.getByRole('button', { name: 'Hilfe' }).click();
    await expect(page.locator('.hilfe-seite h2', { hasText: 'Die App aufs Handy holen' })).toBeVisible();
    await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
    await expect(page.locator('.row-title', { hasText: 'Die App aufs Handy holen' })).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }

  // Langsames Netz: Die gespeicherte App-Seite erscheint sofort (der Service Worker wartet nicht auf den Server).
  await page.goto('/app/');
  await expect(page.getByText('Tag der offenen Tür')).toBeVisible();
  await page.context().route(/\/app\/?$/, async (route) => {
    await new Promise((r) => setTimeout(r, 10000));
    await route.continue().catch(() => undefined);
  });
  try {
    const start = Date.now();
    await page.goto('/app/', { waitUntil: 'commit', timeout: 9000 });
    await expect(page.locator('.topbar')).toBeVisible({ timeout: 9000 });
    expect(Date.now() - start).toBeLessThan(3500);
  } finally {
    await page.context().unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test.describe('ohne Service Worker', () => {
  // Damit der Programmteil wirklich aus dem Netz kommt.
  test.use({ serviceWorkers: 'block' });

  test('Fehlt ein Programmteil (nach einem Update), lädt die App einmal neu, ohne Schleife', async ({ page, context }) => {
    let failures = 1;
    await context.route(/\/assets\/Hilfe-[^/]*\.js$/, async (route) => {
      if (failures-- > 0) await route.fulfill({ status: 404, body: '' });
      else await route.continue();
    });
    await context.clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar')).toBeVisible();
    let loads = 0;
    page.on('load', () => loads++);
    await page.getByRole('button', { name: 'Hilfe' }).click();
    // Erster Versuch scheitert → einmal neu laden → jetzt klappt es (Hilfe zur Startseite).
    await expect(page.locator('.hilfe-seite')).toBeVisible();
    expect(loads).toBe(1);

    // Fehlt der Teil dauerhaft und wurde eben erst neu geladen: keine Schleife, sondern eine Meldung.
    failures = 100;
    const page2 = await context.newPage();
    await page2.goto('/app/');
    await page2.evaluate(() => sessionStorage.setItem('kompanie-chunk-reload', String(Date.now())));
    let loads2 = 0;
    page2.on('load', () => loads2++);
    await page2.getByRole('button', { name: 'Hilfe' }).click();
    await expect(page2.getByText('Diese Ansicht konnte nicht angezeigt werden.')).toBeVisible();
    expect(loads2).toBe(0);
  });
});

test('Hilfe: Seiten passend zu Rechten, Bereichen und Variante, mit eigenen Bezeichnungen, auch offline', async ({ page }) => {
  // Einträge der Seitenliste (Titel stehen teils auch in Hinweisen der App)
  const item = (title: string) => page.locator('.row-title', { hasText: title });
  // Gast: nur Seiten für alle
  await page.context().clearCookies();
  await page.goto('/app/');
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await expect(page.locator('.topbar-title')).toHaveText('Hilfe');
  // „?“ öffnet die Hilfe zur aktuellen Seite (Termine), von dort geht es zum Verzeichnis.
  await expect(page.locator('.hilfe-seite')).toBeVisible();
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(item('Die App aufs Handy holen')).toBeVisible();
  // Titel des Browser-Tabs nennt die Ansicht; Zeilen öffnen sich auch mit der Tastatur
  await expect(page).toHaveTitle('Hilfe – Musterkompanie Beispielstadt');
  await item('Die App aufs Handy holen').getByRole('button').press('Enter');
  await expect(page).toHaveURL(/#\/hilfe\/.+/);
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(page.getByRole('heading', { name: 'Für Admins' })).toHaveCount(0);
  await expect(item('Meine Punkte')).toHaveCount(0);
  // Lizenzen (Issue #173): für alle, mit Lizenz der App, Quellcode und den Bausteinen aus dem Build samt Lizenztext
  await page.getByRole('link', { name: 'Lizenzen' }).click();
  await expect(page.locator('.news-headline')).toHaveText('Lizenzen');
  await expect(page.locator('.hilfe-text')).toContainText('GPL-2.0-or-later');
  await expect(page.locator('.hilfe-text a[href="https://github.com/Steuten-IT-Solutions/Kompanie-App-Template"]')).toBeVisible();
  await page.locator('.lizenz-liste summary', { hasText: 'react-dom' }).click();
  await expect(page.locator('.lizenz-liste details[open] .lizenz-text')).toContainText('Permission is hereby granted');
  await expect(page.locator('.lizenz-liste summary', { hasText: /^sharp / })).toHaveCount(0);
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();

  // Mitglied: dazu die Seiten für Mitglieder; Bezeichnung „Kasse“ statt „Strafen“
  await login(page, 'mitglied1');
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(item('Meine Punkte')).toBeVisible();
  await item('Meine Kasse').click();
  await expect(page.locator('.news-headline')).toHaveText('Meine Kasse');
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(page.getByRole('heading', { name: 'Für Admins' })).toHaveCount(0);
  await expect(item('Punkte vergeben')).toHaveCount(0);

  // Admin: Seiten für Admins, nur die Installation der eigenen Variante; Suche
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: '‹ Alle Hilfeseiten' }).click();
  await expect(page.getByRole('heading', { name: 'Für Admins' })).toBeVisible();
  await expect(item(STANDALONE ? 'Installation ohne WordPress' : 'Installation mit WordPress')).toBeVisible();
  await expect(item(STANDALONE ? 'Installation mit WordPress' : 'Installation ohne WordPress')).toHaveCount(0);
  await page.getByLabel('Hilfe durchsuchen').fill('Startpasswort');
  await expect(item('Mitglied anlegen')).toBeVisible();
  await expect(item('Wartungsmodus')).toHaveCount(0);
  await page.getByLabel('Hilfe durchsuchen').fill('');
  await page.locator('.row-title', { hasText: /^Rollen$/ }).click();
  await page.locator('.hilfe-text a', { hasText: 'Konto und Rolle' }).first().click(); // Verweis auf eine andere Seite
  await expect(page.locator('.news-headline')).toHaveText('Konto und Rolle');
  await shot(page, '21-hilfe');

  // Offline: Hilfe kommt aus dem Speicher des Service Workers
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  await page.reload();
  await appReady(page);
  await page.context().setOffline(true);
  try {
    await page.goto('/app/#/hilfe/app-installieren');
    await expect(page.locator('.news-headline')).toHaveText('Die App aufs Handy holen');
    await page.goto('/app/#/hilfe/lizenzen');
    await expect(page.locator('.lizenz-liste summary', { hasText: 'react' }).first()).toBeVisible();
  } finally {
    await page.context().setOffline(false);
  }
});

test('Fehler melden: Gast und Mitglied, Eingang der Admins (schließen, weiterleiten)', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/#/termine');
  // Weiterleiten nur mit Empfänger (reportUrl); die eigenständige Testinstallation hat einen simulierten
  // (tests/standalone/MockHttp.php).
  const available = await page.evaluate(() => !!window.KOMPANIE_CONFIG?.reports);
  test.skip(!available, 'Fehlermeldungen in dieser Testinstallation nicht eingerichtet');
  test.setTimeout(180_000);
  const details = page.locator('.report-details');
  // 1x1-PNG
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

  // Gast: über „?“ zur Hilfe, dort der Knopf; die Seite, von der aus gemeldet wird, steht in den Angaben.
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: 'Fehler melden' }).click();
  await expect(page.locator('.report-form h2')).toHaveText('Fehler melden');
  await expect(details).toContainText('#/termine');
  await expect(details).toContainText('ohne Anmeldung');
  await expect(details.locator('dd').last()).toHaveText('keine');
  await expect(page.getByText(/Meinen Namen/)).toHaveCount(0);
  await expect(page.locator('input[name="website"]')).not.toBeInViewport();
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.locator('.form-error')).toHaveText('Bitte beschreibe kurz, was nicht klappt.');
  const guestText = `Gast-Test ${Date.now()}`;
  await page.getByLabel('Was klappt nicht? (Pflicht)').fill(guestText);
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.locator('.form-error')).toContainText('Bitte bestätige');
  await page.getByLabel('Bildschirmfoto').setInputFiles({ name: 'bild.png', mimeType: 'image/png', buffer: png });
  await expect(page.getByAltText('Gewähltes Bildschirmfoto')).toBeVisible();
  await page.getByLabel(/Ich bin einverstanden/).check();
  await expect(page.getByLabel(/Ich bin einverstanden/)).toBeChecked();
  await expect(page.locator('.report-consent')).toContainText('an die Admins');
  await expect(page.locator('.report-consent')).toContainText('dem Bildschirmfoto');
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.getByRole('heading', { name: 'Danke, deine Meldung ist angekommen' })).toBeVisible({ timeout: 15_000 });

  // Mitglied: letzte Fehlermeldung der App und auf Wunsch der Name
  await login(page, 'mitglied1');
  await page.goto('/app/#/news/gibt-es-nicht');
  await expect(page.locator('.error')).toBeVisible();
  // Zu Neuigkeiten gibt es keine eigene Hilfeseite: „?“ öffnet das Verzeichnis, auch dort steht der Knopf.
  await page.getByRole('button', { name: 'Hilfe' }).click();
  await page.getByRole('button', { name: 'Fehler melden' }).click();
  await expect(details).toContainText('#/news/gibt-es-nicht');
  await expect(details.locator('dd').last()).not.toHaveText('keine');
  await expect(details).not.toContainText('ohne Anmeldung');
  // Den Namen sehen die Admins immer; der Haken gilt fürs Weiterleiten an die Betreuer.
  await expect(details).toContainText('Mitglied1');
  // Ohne Empfänger (forward: false) gibt es keinen Haken; der Name bleibt dann ohnehin bei den Admins.
  const forward = await page.getByText('Meinen Namen beim Weiterleiten an die Betreuer mitschicken').count();
  await expect(details).toContainText(forward > 0 ? 'sehen nur die Admins' : 'sehen die Admins');
  if (forward > 0) {
    await page.getByText('Meinen Namen beim Weiterleiten an die Betreuer mitschicken').click();
    await expect(details).toContainText('geht beim Weiterleiten mit');
  }
  const text = `Mitglied-Test ${Date.now()}`;
  await page.getByLabel('Was klappt nicht? (Pflicht)').fill(text);
  await page.getByLabel('Was hast du erwartet? (freiwillig)').fill('Eine Neuigkeit');
  await page.getByLabel(/Ich bin einverstanden/).check();
  await page.getByRole('button', { name: 'Meldung senden' }).click();
  await expect(page.getByRole('heading', { name: 'Danke, deine Meldung ist angekommen' })).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('.my-reports')).toContainText(text);
  await expect(page.locator('.my-reports')).toContainText('offen');

  // Admin: Gastmeldung mit Begründung schließen, Meldung des Mitglieds weiterleiten
  await login(page, 'admin', ADMIN_PASSWORD);
  // Der Knopf trägt die Zahl der offenen Meldungen als Zahl im Kreis an der Ecke (mindestens die beiden von oben).
  await page.locator('.tabbar').getByRole('button', { name: MANAGER }).click();
  const reportsTile = page.locator('.admin-tiles').getByRole('button', { name: 'Fehlermeldungen', exact: true });
  await expect(reportsTile.locator('.count-badge')).toHaveText(/^(\d+|99\+)$/);
  expect(Number((await reportsTile.locator('.count-badge').textContent())?.replace('+', ''))).toBeGreaterThanOrEqual(2);
  await expect(reportsTile).toHaveAttribute('title', /offene Fehlermeldungen$/);
  await reportsTile.click();
  const guestCard = page.locator('.report-review', { hasText: guestText });
  await expect(guestCard).toContainText('Ohne Anmeldung');
  await guestCard.getByRole('button', { name: 'Bildschirmfoto anzeigen' }).click();
  await expect(guestCard.getByAltText('Bildschirmfoto zur Meldung')).toBeVisible();
  await guestCard.getByRole('button', { name: 'Schließen …' }).click();
  await guestCard.getByRole('button', { name: 'Schließen', exact: true }).click();
  await expect(guestCard.locator('.form-error')).toContainText('Bitte schreibe kurz');
  await guestCard.getByLabel(/Begründung/).fill('Bitte die App neu laden.');
  await guestCard.getByRole('button', { name: 'Schließen', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Meldung geschlossen');
  await expect(guestCard).toContainText('geschlossen von');
  const memberCard = page.locator('.report-review', { hasText: text });
  await expect(memberCard).toContainText('Mitglied1');
  if (forward > 0) {
    page.once('dialog', (d) => d.accept());
    await memberCard.getByRole('button', { name: 'An die Betreuer weiterleiten' }).click();
    await expect(page.locator('.toast')).toHaveText('Meldung weitergeleitet');
    await expect(memberCard).toContainText('an die Betreuer weitergeleitet');
  }

  // Eigenständig: Die Hintergrundaufgabe schickt die Meldung an den simulierten Empfänger (mit Namen, signiert). Ohne
  // Cronjob startet die Aufgabe über den Selbstaufruf, höchstens einmal pro Minute; die Pause davor überspringt der Test.
  const log = process.env.KOMPANIE_DATA_DIR ? `${process.env.KOMPANIE_DATA_DIR}/mock-reports.jsonl` : '';
  if (STANDALONE && log && forward > 0) {
    execSync('php tests/standalone/e2e-cron-sofort.php', { cwd: new URL('../../../..', import.meta.url).pathname, stdio: 'inherit' });
    await expect
      .poll(
        async () => {
          await page.request.get('/app/');
          return existsSync(log) ? readFileSync(log, 'utf8') : '';
        },
        { timeout: 100_000, intervals: [2000] },
      )
      .toContain(text);
    const sent = readFileSync(log, 'utf8')
      .trim()
      .split('\n')
      .map((l) => JSON.parse(l))
      .find((r) => r.report?.description === text);
    expect(sent.report.name).toBe('Mitglied1');
    expect(sent.report.expected).toBe('Eine Neuigkeit');
    expect(sent.report.page).toBe('#/news/gibt-es-nicht');
  }
});
