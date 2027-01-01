import { expect } from '@playwright/test';
import { askCancel, askOk } from '../ask';
import { quietPage, test, ADMIN_PASSWORD, STANDALONE, adminMenu, login, shot } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Wartungsmodus: Admin schaltet mit Begründung ein, Mitglied sieht die Wartungsseite, danach wieder normal', async ({
  page,
  browser,
}) => {
  // Mitglied hat die App offen; seine Termine liegen im Speicher des Service Workers.
  const member = await quietPage(browser);
  await login(member, 'mitglied1');
  await expect(member.getByText('Vereinsabend')).toBeVisible();
  const storedApi = () =>
    member.evaluate(async () => {
      const urls: string[] = [];
      for (const name of await caches.keys()) {
        if (name.startsWith('kompanie-data')) for (const req of await (await caches.open(name)).keys()) urls.push(req.url);
      }
      return urls.length;
    });
  await expect.poll(storedApi).toBeGreaterThan(0);
  const before = await storedApi();

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Wartungsmodus', { exact: true }) })
    .click();
  const card = page.locator('.settings-section', { hasText: 'Wartungsmodus' });
  await card.getByLabel(/Begründung/).fill('Umstellung auf die neue App,\nbis ca. 18 Uhr');
  await expect(card.getByText('43/500 Zeichen')).toBeVisible();
  await card.getByRole('button', { name: 'Wartungsmodus einschalten' }).click();
  await askOk(page);
  await expect(page.locator('.maintenance-banner')).toContainText('Wartungsmodus aktiv – nur Admins können die App nutzen.');
  await expect(page.locator('.maintenance-banner')).toContainText('bis ca. 18 Uhr');
  await shot(page, '31-wartungsmodus-admin');
  // Im Wartungsmodus lädt die App nichts vorab (Issue #104), auch für Admins nicht: nur die geöffnete Ansicht.
  await page.reload();
  await expect(page.locator('.maintenance-banner')).toBeVisible();
  await page.waitForTimeout(3000);
  const prefetched = await page.evaluate(() =>
    performance
      .getEntriesByType('resource')
      .map((e) => decodeURIComponent(e.name))
      .filter((u) => /\/(?:api|kompanie-app)\/v1\/(news|gallery|documents|directory)\b/.test(u)),
  );
  expect(prefetched).toEqual([]);

  // Das Mitglied öffnet die App erneut: nur die Wartungsseite, die gespeicherten Daten bleiben.
  await member.reload();
  await expect(member.locator('.maintenance-page')).toContainText('Die App wird gerade gewartet. Bitte versuche es später noch einmal.');
  await expect(member.locator('.maintenance-reason')).toHaveText('Umstellung auf die neue App,\nbis ca. 18 Uhr');
  await expect(member.locator('.tabbar')).toHaveCount(0);
  await member.getByRole('button', { name: 'Erneut versuchen' }).click();
  await expect(member.getByText('Die Wartung läuft noch.')).toBeVisible();
  expect(await storedApi()).toBeGreaterThanOrEqual(before);
  await shot(member, '32-wartungsmodus-mitglied');

  // Admin beendet über das Banner; das Mitglied ist nach „Erneut versuchen“ wieder in der App.
  await page.locator('.maintenance-banner').getByRole('button', { name: 'Beenden' }).click();
  await expect(page.locator('.maintenance-banner')).toHaveCount(0);
  await member.getByRole('button', { name: 'Erneut versuchen' }).click();
  await expect(member.getByText('Vereinsabend')).toBeVisible();
  await expect(member.locator('.maintenance-page')).toHaveCount(0);
  await member.close();
});

test('Vorabversionen erhalten: nach dem Bestätigen der Rückfrage wird der Vorab-Kanal gespeichert', async ({ page }) => {
  // Die Testinstallation bekommt keine Updates über die App: Zustand so beantworten, als wäre sie dafür eingerichtet.
  let channel: 'early' | 'stable' = 'stable';
  const sent: unknown[] = [];
  await page.route('**/admin/status', async (route) => {
    const res = await route.fetch();
    const body = await res.json();
    body.updates = { ...body.updates, configured: true, channel };
    await route.fulfill({ response: res, json: body });
  });
  await page.route('**/admin/update', async (route) => {
    if (route.request().method() !== 'PATCH') return route.continue();
    const data = route.request().postDataJSON() as { channel?: 'early' | 'stable' };
    sent.push(data);
    if (data.channel) channel = data.channel;
    const res = await route.fetch({ method: 'GET' });
    const body = await res.json();
    await route.fulfill({ response: res, json: { ...body, configured: true, channel } });
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Zustand und Updates', { exact: true }) })
    .click();
  const box = page.getByLabel('Vorabversionen erhalten (zum Testen)');
  await expect(box).not.toBeChecked();

  // Abbrechen: nichts gespeichert, Haken bleibt aus
  await box.click();
  await askCancel(page);
  await expect(box).not.toBeChecked();
  expect(sent).toEqual([]);

  // Bestätigen: Vorab-Kanal gespeichert, Haken bleibt gesetzt
  await box.click();
  await askOk(page);
  await expect(box).toBeChecked();
  await expect(page.getByText('(Vorab-Kanal)')).toBeVisible();
  expect(sent).toEqual([{ channel: 'early' }]);

  // Ausschalten braucht keine Rückfrage
  await box.click();
  await expect(box).not.toBeChecked();
  expect(sent).toEqual([{ channel: 'early' }, { channel: 'stable' }]);
  // Eine Abfrage des Zustands, die beim Ende des Tests noch läuft, soll ihn nicht rot machen („Response has been disposed“).
  await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('Update-Paket hochladen: in Stücken, Version aus der Datei zeigen, nach Bestätigung einspielen', async ({ page }) => {
  // Die Testinstallation bekommt keine Updates über die App: Zustand und Hochladen so beantworten, als wäre sie eingerichtet.
  await page.route('**/admin/status', async (route) => {
    const res = await route.fetch();
    const body = await res.json();
    body.updates = { ...body.updates, configured: true };
    await route.fulfill({ response: res, json: body });
  });
  const chunks: number[] = [];
  const calls: string[] = [];
  let received = 0;
  await page.route('**/admin/update/upload**', async (route) => {
    const url = route.request().url();
    const data = route.request().postDataJSON() as Record<string, unknown>;
    if (url.endsWith('/upload')) {
      calls.push(`start ${data.size}`);
      return route.fulfill({ status: 201, json: { id: 'a'.repeat(32), chunk_size: 4, max_bytes: 100 } });
    }
    if (url.endsWith('/chunk')) {
      chunks.push(data.offset as number);
      received = (data.offset as number) + atob(data.data as string).length;
      return route.fulfill({ json: { received } });
    }
    calls.push(`${url.split('/').pop()} ${JSON.stringify(data)}`);
    if (url.endsWith('/check')) {
      return route.fulfill({ json: { version: '9.9.9.1', current: '0.1.0.1', major: false, older: false, released: false } });
    }
    if (url.endsWith('/install')) return route.fulfill({ json: { installed: '9.9.9.1' } });
    return route.fulfill({ json: { cancelled: true } });
  });
  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Zustand und Updates', { exact: true }) })
    .click();
  await page.getByText('Update-Paket hochladen').click();
  const input = page.locator('input[type=file][accept*=".zip"]');
  const pkg = { name: 'kompanie-app-standalone.zip', mimeType: 'application/zip', buffer: Buffer.from('PK\x03\x04abcdef') };

  // Abbrechen: Sitzung gelöscht, nichts eingespielt
  await input.setInputFiles(pkg);
  await expect(page.locator('.ask-dialog')).toContainText('Version 9.9.9.1 aus „kompanie-app-standalone.zip“ einspielen?');
  await expect(page.locator('.ask-dialog')).toContainText('noch nicht für alle freigegeben (Vorabversion)');
  await askCancel(page);
  await expect.poll(() => calls.at(-1)).toBe(`cancel {"upload":"${'a'.repeat(32)}"}`);
  expect(chunks).toEqual([0, 4, 8]);
  expect(calls.filter((c) => c.startsWith('install'))).toEqual([]);

  // Bestätigen: eingespielt, die App lädt neu
  chunks.length = 0;
  await input.setInputFiles(pkg);
  await askOk(page);
  await expect(page.getByText('Version 9.9.9.1 ist eingespielt.')).toBeVisible();
  expect(calls).toContain(`install {"upload":"${'a'.repeat(32)}","major":false,"without_drive":false}`);
  expect(chunks).toEqual([0, 4, 8]);
});

test('Nutzung: Admin sieht aktive Konten, Nutzung je Bereich und den Verlauf einer Person, schaltet die Erfassung je Person aus und an', async ({
  page,
  browser,
}) => {
  // Ein Mitglied nutzt die App (Termine, eigene Punkte).
  const member = await quietPage(browser);
  await login(member, 'mitglied1');
  await expect(member.getByText('Vereinsabend')).toBeVisible();
  await member.close();

  await login(page, 'admin', ADMIN_PASSWORD);
  await adminMenu(page, 'Einstellungen');
  await page
    .locator('.settings-link')
    .filter({ has: page.getByText('Nutzung', { exact: true }) })
    .click();
  await expect(page.getByRole('heading', { name: 'Aktive Personen je Tag' })).toBeVisible();
  const aktiv = page.locator('.stat', { hasText: 'Aktiv (24 Std.)' }).locator('.stat-value');
  await expect.poll(async () => Number(await aktiv.textContent())).toBeGreaterThanOrEqual(2);
  await expect(page.locator('.usage-bars li', { hasText: 'Allgemein' }).first()).toBeVisible();
  await shot(page, '33-nutzung');

  // Verlauf einer Person: nur Bereich, Aktion und Zeit
  const members = page.locator('.settings-section', { has: page.getByRole('heading', { name: 'Mitglieder', exact: true }) });
  await members.locator('.row', { hasText: 'zuletzt aktiv' }).first().click();
  await expect(page.locator('.usage-history li').first()).toContainText(/angesehen|angelegt|geändert|gelöscht|abgestimmt|angemeldet/);
  await page.keyboard.press('Escape');

  // Ausschalten löscht die Einträge je Person; die Liste der Mitglieder verschwindet, gezählt wird weiter.
  const schalter = page.getByLabel('Nutzung je Person erfassen (wer, wann, welcher Bereich)');
  // Der Schalter folgt dem Server (erst nach der Antwort umgelegt): klicken, dann auf den neuen Stand warten.
  await schalter.click();
  await askOk(page);
  await expect(schalter).not.toBeChecked();
  await expect(page.getByText('Ausgeschaltet: Die App zählt nur noch')).toBeVisible();
  await expect(members).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Als CSV-Datei herunterladen' })).toHaveCount(0);
  await schalter.click();
  await expect(schalter).toBeChecked();
  await expect(members).toBeVisible();
});

test('Testsystem: Schalter mit Rückfrage, Hinweis auf jeder Seite und gekennzeichnetes Symbol', async ({ page }) => {
  test.skip(!STANDALONE, 'nur in der eigenständigen Version');
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/testsystem');
  const toggle = page.getByLabel('Diese App ist ein Testsystem');
  const icon = async () => (await (await page.request.get('/app/manifest.webmanifest')).json()).icons[0].src as string;
  const note = page.getByRole('note').filter({ hasText: 'Testsystem:' });
  await expect(toggle).not.toBeChecked();
  expect(await icon()).not.toContain('/icons/test/');
  try {
    await toggle.click();
    await askOk(page);
    await expect(note).toBeVisible();
    await expect(toggle).toBeChecked();
    const marked = await icon();
    expect(marked).toContain('/icons/test/icon-192.png');
    expect((await page.request.get(marked)).ok()).toBe(true);
    await expect(page.locator('link[rel="apple-touch-icon"]')).toHaveAttribute('href', /icons\/test\/apple-touch-icon\.png$/);
    // Benachrichtigungen sind absichtlich aus: kein Mangel des Servers, kein Verweis an den Hoster.
    for (const path of ['zustand', 'benachrichtigungen']) {
      await page.goto(`/app/#/einstellungen/${path}`);
      await expect(page.getByText('Diese App ist ein Testsystem und verschickt keine Benachrichtigungen.')).toBeVisible();
      await expect(page.getByText(/es fehlt: Diese App/i)).toHaveCount(0);
    }
  } finally {
    await page.goto('/app/#/einstellungen/testsystem');
    await expect(toggle).toBeVisible();
    // Die anderen Tests brauchen die App ohne Sperre.
    if (await toggle.isChecked()) {
      await toggle.click();
      await askOk(page);
    }
  }
  await expect(note).toHaveCount(0);
  await expect(toggle).not.toBeChecked();
});

test('Aussehen: eigener Name, eigene Farben und eigenes Logo gelten sofort, danach wieder wie im Paket', async ({ page }) => {
  test.skip(!STANDALONE, 'nur in der eigenständigen Version');
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/aussehen');
  const form = page.locator('#einstellungen-aussehen');

  // Name, Begrüßung und Farbe: nach dem Speichern lädt die App neu
  await form.getByLabel('Name der Kompanie').fill('Verein Neuland');
  await form
    .getByLabel(/^Begrüßung/)
    .first()
    .fill('Servus');
  await form.getByLabel('Hauptfarbe').fill('#7a1f5c');
  await form.getByLabel('Schrift für Überschriften').selectOption('Oswald');
  await expect(form.locator('.brand-preview-head').first()).toContainText('Verein Neuland');
  await expect(form.locator('.brand-preview-head').first()).toHaveCSS('border-bottom-width', '3px');
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(form.getByRole('alert')).toContainText('In der Begrüßung muss {name} stehen');
  await form
    .getByLabel(/^Begrüßung/)
    .first()
    .fill('Servus, {name}');
  await Promise.all([page.waitForEvent('load'), form.getByRole('button', { name: 'Speichern' }).click()]);
  await expect(page.locator('.topbar-sub')).toContainText('Servus, ');
  await expect(page).toHaveTitle(/Verein Neuland$/);
  await expect(page.locator('meta[name="theme-color"]')).toHaveAttribute('content', '#7a1f5c');
  const primary = () => page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--primary').trim());
  expect(await primary()).toBe('#7a1f5c');
  await expect(page.locator('.topbar-title')).toHaveCSS('font-family', /Oswald/);

  // Logo als SVG ohne feste Größe: Vorschau der Symbole, danach in Kopfzeile, Tab und Manifest
  const logo = page.locator('#einstellungen-logo');
  await logo.locator('input[type=file]').setInputFiles({
    name: 'logo.svg',
    mimeType: 'image/svg+xml',
    buffer: Buffer.from(
      '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 30 40"><path d="M0 0H30V25A15 15 0 0 1 0 25Z" fill="#7a1f5c"/></svg>',
    ),
  });
  await expect(logo.getByText('App-Symbol', { exact: true })).toBeVisible();
  await logo.evaluate((el) => el.scrollIntoView({ block: 'center' }));
  await shot(page, '33-aussehen');
  await Promise.all([page.waitForEvent('load'), logo.getByRole('button', { name: 'Logo übernehmen' }).click()]);
  await expect(page.locator('.topbar .logo')).toHaveAttribute('src', /marke\/logo-small/);
  await expect.poll(() => page.locator('.topbar .logo').evaluate((img: HTMLImageElement) => img.naturalHeight)).toBe(144);
  await expect(page.locator('link[rel="icon"]')).toHaveAttribute('href', /marke\/favicon-32/);
  const icon = await page.evaluate(async () => {
    const manifest = await (await fetch(document.querySelector<HTMLLinkElement>('link[rel="manifest"]')!.href)).json();
    const img = new Image();
    img.src = manifest.icons[0].src;
    await img.decode();
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = img.naturalWidth;
    const ctx = canvas.getContext('2d')!;
    ctx.drawImage(img, 0, 0);
    const at = (x: number, y: number) => [...ctx.getImageData(x, y, 1, 1).data];
    return { name: manifest.name, size: img.naturalWidth, corner: at(2, 2), middle: at(96, 96) };
  });
  expect(icon).toEqual({ name: 'Verein Neuland', size: 192, corner: [255, 255, 255, 255], middle: [122, 31, 92, 255] });

  // Zurück: Logo entfernen, Felder leeren
  await logo.getByRole('button', { name: 'Eigenes Logo entfernen' }).click();
  await Promise.all([page.waitForEvent('load'), askOk(page)]);
  await expect(page.locator('.topbar .logo')).not.toHaveAttribute('src', /marke/);
  await form.getByLabel('Name der Kompanie').fill('');
  await form
    .getByLabel(/^Begrüßung/)
    .first()
    .fill('');
  await form.getByRole('button', { name: 'Hauptfarbe zurücksetzen' }).click();
  await form.getByLabel('Schrift für Überschriften').selectOption({ label: 'Schrift des Geräts' });
  await Promise.all([page.waitForEvent('load'), form.getByRole('button', { name: 'Speichern' }).click()]);
  await expect(page).toHaveTitle(/Musterkompanie Beispielstadt$/);
  expect(await page.evaluate(() => (window as { KOMPANIE_CONFIG?: { branding?: unknown } }).KOMPANIE_CONFIG?.branding)).toBeNull();
});

test('Aussehen: eigene dunkle Farben, Varianten speichern und wieder auswählen', async ({ page }) => {
  test.skip(!STANDALONE, 'nur in der eigenständigen Version');
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/aussehen');
  const form = page.locator('#einstellungen-aussehen');
  const presets = page.locator('#einstellungen-varianten');
  const variable = (name: string) => page.evaluate((n) => getComputedStyle(document.documentElement).getPropertyValue(n).trim(), name);

  // Das mitgelieferte Aussehen als erste Variante
  await presets.getByRole('button', { name: 'Jetziges Aussehen speichern' }).click();
  await askOk(page, 'Alltag');
  await expect(presets.locator('.brand-preset')).toContainText('Ausgewählt');

  // Dunkle Farben: beginnen mit den berechneten, unlesbare lehnt die Seite ab
  await form.getByLabel('Farben selbst festlegen').check();
  await expect(presets.getByRole('button', { name: 'Jetziges Aussehen speichern' })).toBeDisabled();
  await form.getByLabel('Hintergrundfarbe (dunkel)', { exact: true }).fill('#ffffff');
  await expect(form.getByRole('alert')).toContainText('Text nicht lesbar');
  await expect(form.getByRole('button', { name: 'Speichern' })).toBeDisabled();
  await form.getByLabel('Hintergrundfarbe (dunkel)', { exact: true }).fill('#101418');
  await form.getByLabel('Hauptfarbe (dunkel)', { exact: true }).fill('#403060');
  await form.locator('#einstellungen-dunkel').evaluate((el) => el.scrollIntoView({ block: 'center' }));
  await shot(page, '33-aussehen-dunkle-farben');
  await form.getByLabel('Name der Kompanie').fill('Verein im Festjahr');
  await Promise.all([page.waitForEvent('load'), form.getByRole('button', { name: 'Speichern' }).click()]);
  await expect(page).toHaveTitle(/Verein im Festjahr$/);
  const light = await variable('--primary');
  await page.emulateMedia({ colorScheme: 'dark' });
  expect(await variable('--primary')).toBe('#403060');
  expect(await variable('--bg')).toBe('#101418');
  await expect(page.locator('meta[name="theme-color"]')).toHaveAttribute('content', '#403060');
  await presets.scrollIntoViewIfNeeded();
  await shot(page, '33-aussehen-dunkel');
  await page.emulateMedia({ colorScheme: 'light' });
  expect(await variable('--primary')).toBe(light);

  // Als zweite Variante speichern, zur ersten wechseln und zurück
  await presets.getByRole('button', { name: 'Jetziges Aussehen speichern' }).click();
  await askOk(page, 'Festjahr');
  const row = (name: string) => presets.locator('.brand-preset').filter({ hasText: name });
  await expect(row('Festjahr')).toContainText('Ausgewählt');
  await expect(row('Alltag')).not.toContainText('Ausgewählt');
  await presets.evaluate((el) => el.scrollIntoView({ block: 'center' }));
  await shot(page, '33-aussehen-varianten');
  await row('Alltag').getByRole('button', { name: '„Alltag“ auswählen' }).click();
  await Promise.all([page.waitForEvent('load'), askOk(page)]);
  await expect(page).toHaveTitle(/Musterkompanie Beispielstadt$/);
  await expect(form.getByLabel('Farben selbst festlegen')).not.toBeChecked();
  await row('Festjahr').getByRole('button', { name: '„Festjahr“ auswählen' }).click();
  await Promise.all([page.waitForEvent('load'), askOk(page)]);
  await expect(page).toHaveTitle(/Verein im Festjahr$/);
  await expect(form.getByLabel('Hauptfarbe (dunkel)', { exact: true })).toHaveValue('#403060');

  // Aufräumen: mitgeliefertes Aussehen, keine Varianten
  await row('Alltag').getByRole('button', { name: '„Alltag“ auswählen' }).click();
  await Promise.all([page.waitForEvent('load'), askOk(page)]);
  for (const name of ['Festjahr', 'Alltag']) {
    await row(name)
      .getByRole('button', { name: `„${name}“ löschen` })
      .click();
    await askOk(page);
    await expect(row(name)).toHaveCount(0);
  }
});
