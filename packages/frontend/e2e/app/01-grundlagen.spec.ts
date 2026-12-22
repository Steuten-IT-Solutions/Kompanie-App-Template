import { devices, expect } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, SHOTS, MANAGER, adminMenu, memberPenalties, login, shot } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Gestaltung kommt aus kompanie.json, ohne fremde Motive', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/');
  await expect(page).toHaveTitle('Termine – Musterkompanie Beispielstadt');
  await expect(page.locator('.topbar-sub')).toHaveText('Musterkompanie Beispielstadt');
  const primary = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--primary').trim());
  expect(primary).toBe('#2e6b3f');
  const manifest = await (await page.request.get('/app/manifest.webmanifest')).json();
  expect(manifest.short_name).toBe('Musterkompanie');
  expect(manifest.theme_color).toBe('#2e6b3f');
  // Drehbar: installierte Apps folgen dem Handy ins Querformat
  expect(manifest.orientation).toBe('any');
  const html = await page.content();
  expect(html).not.toMatch(/marine|anker|ahoi|wappen/i);
  await shot(page, '0-start-gast');
});

test('Mitglied sieht Termine, aber keine Verwaltung', async ({ page }) => {
  await login(page, 'mitglied1');
  await expect(page.locator('.topbar-sub')).toHaveText('Hallo, Mitglied1');
  await expect(page.getByText('Vereinsabend')).toBeVisible();
  await expect(page.locator('.tabbar').getByRole('button', { name: MANAGER })).toHaveCount(0);
  await page.getByText('Vereinsabend').click();
  await expect(page.getByText('Bitte pünktlich sein!')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Kalender', exact: true })).toBeVisible();
  await page.waitForTimeout(300);
  await shot(page, '1-termine');
  if (SHOTS) {
    await page.emulateMedia({ colorScheme: 'dark' });
    await shot(page, '1-termine-dunkel');
    await page.emulateMedia({ colorScheme: 'light' });
  }
  // Termin darunter aufklappen: Der obere klappt zu, der angetippte bleibt trotzdem an seiner Stelle.
  const size = page.viewportSize();
  await page.setViewportSize({ width: 360, height: 640 });
  try {
    const next = page.locator('.card.event', { hasText: 'Frühlingsfest' }).locator('.event-head');
    // Platz darunter, wie bei einer langen Liste: sonst begrenzt das Seitenende das Scrollen
    await page.addStyleTag({ content: 'body { padding-bottom: 2000px }' });
    // Der aufgeklappte Termin oben angeschnitten, sein Inhalt noch zu sehen: So rutschte der angetippte bisher nach oben
    await page.evaluate(() => window.scrollBy(0, document.querySelector('.card.event.open')!.getBoundingClientRect().top + 150));
    expect(await page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await expect(next).toBeInViewport();
    const before = (await next.boundingBox())!.y;
    await next.click();
    await expect(next).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByText('Bitte pünktlich sein!')).toHaveCount(0);
    expect(Math.abs((await next.boundingBox())!.y - before)).toBeLessThan(2);
  } finally {
    if (size) await page.setViewportSize(size);
  }
  // Direkter Aufruf der Verwaltung fällt auf die erste Ansicht zurück.
  await page.goto('/app/#/verwaltung');
  await expect(page.locator('.topbar-title')).toHaveText('Termine');
});

test('Mehrere Terminarten am Termin ankreuzen (unter „Termin einstellen“), je Art ein Schild', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ([path, method, body]) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json()) as { id?: string; kinds?: string[] }[] };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/event-kinds', 'PUT', { kinds: ['Versammlung', 'Arbeitsdienst'], hidden: [] })).status).toBe(200);
  try {
    await page.goto('/app/');
    await page.locator('.tabbar').getByRole('button', { name: 'Termine', exact: true }).click();
    await page.getByText('Vereinsabend').click();
    const card = page.locator('.card.event.open');
    const checks = card.getByRole('group', { name: 'Terminarten' });
    const toggle = card.getByRole('button', { name: 'Termin einstellen' });
    // Eingeklappt am Ende der Karte: nur die gewählten Arten (noch keine)
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(checks).toHaveCount(0);
    await expect(card.locator('.event-settings-summary')).toHaveText('keine Terminart');
    await toggle.click();
    await checks.getByLabel('Versammlung').check();
    await expect(card.locator('.badge.event-kind')).toHaveText(['Versammlung']);
    await checks.getByLabel('Arbeitsdienst').check();
    await expect(card.locator('.badge.event-kind')).toHaveText(['Versammlung', 'Arbeitsdienst']);
    await shot(page, 'termin-mehrere-arten');
    await toggle.click();
    await expect(card.locator('.event-settings-summary')).toHaveText('Versammlung, Arbeitsdienst');
    await shot(page, 'termin-mehrere-arten-zu');
    // Gespeichert: nach dem Neuladen beide angehakt; Haken heraus entfernt nur diese Art
    await page.reload();
    await page.getByText('Vereinsabend').click();
    await toggle.click();
    await expect(checks.getByLabel('Arbeitsdienst')).toBeChecked();
    await checks.getByLabel('Versammlung').uncheck();
    await expect(card.locator('.badge.event-kind')).toHaveText(['Arbeitsdienst']);
  } finally {
    for (const e of (await api('calendar', 'GET')).data) {
      if (e.kinds && e.kinds.length > 0) await api(`calendar/${encodeURIComponent(e.id!)}/kind`, 'PUT', { kinds: [] });
    }
    expect((await api('admin/event-kinds', 'PUT', { kinds: [], hidden: [] })).status).toBe(200);
  }
});

test('Verwalter legt Katalog an, vergibt Punkte und Kassen-Einträge', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await shot(page, '5-verwaltung-mitglieder');

  await adminMenu(page, 'Punktekatalog');
  await page.getByPlaceholder('z. B. Teilnahme am Sommerfest').fill('Teilnahme Sommerfest');
  await page.locator('.field.narrow input').fill('5');
  await page.getByRole('button', { name: 'Hinzufügen' }).click();
  await expect(page.locator('.toast')).toHaveText('Vorlage angelegt');

  await adminMenu(page, 'Punkte +');
  await page.locator('select').selectOption({ label: 'Teilnahme Sommerfest (+5)' });
  await page.getByLabel('Mitglied1').check();
  await page.getByLabel('Mitglied2').check();
  await shot(page, '6-verwaltung-punkte');
  await page.getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.toast')).toHaveText('+5 Punkte an 2 Mitglieder vergeben');

  await adminMenu(page, 'Kasse +');
  await page.getByPlaceholder('2,50').fill('2,50');
  await page.getByPlaceholder('z. B. Zu spät gekommen').fill('Zu spät gekommen');
  await page.getByLabel('Mitglied1').check();
  await page.getByRole('button', { name: 'Eintragen' }).click();
  await expect(page.locator('.toast')).toContainText('2,50');

  await page.getByPlaceholder('2,50').fill('5');
  await page.getByPlaceholder('z. B. Zu spät gekommen').fill('Handy klingelt <10 min');
  await page.getByLabel('Mitglied1').check();
  await page.getByRole('button', { name: 'Eintragen' }).click();
  await expect(page.locator('.toast')).toContainText('5,00');
  // Die Summe aller offenen Einträge steht im Bereich zum Eintragen, nicht in der Mitgliederliste.
  await expect(page.locator('.stat', { hasText: 'Offen gesamt' }).locator('.stat-value')).toContainText('7,50');

  await adminMenu(page, 'Mitglieder');
  await expect(page.locator('.row', { hasText: 'Mitglied1' })).toBeVisible();
  await expect(page.locator('.stat', { hasText: 'Offen gesamt' })).toHaveCount(0);
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  // Antippen der Kachel: Formular nur für diese Person und ihre Einträge
  await memberPenalties(page);
  const sheet = page.getByRole('dialog', { name: 'Kasse' });
  await expect(sheet.getByLabel('Mitglied1')).toHaveCount(0);
  await sheet.locator('.row', { hasText: 'Handy klingelt <10 min' }).getByRole('button', { name: 'Bezahlt' }).click();
  await expect(page.locator('.toast')).toHaveText('Als bezahlt markiert');
  await page.keyboard.press('Escape');
  await expect(sheet).toHaveCount(0);
  await expect(page).toHaveURL(/\/mitglied\/\d+$/);
  await expect(page.locator('.member-stats .stat', { hasText: 'Offen' }).locator('.stat-value')).toContainText('2,50');
  await shot(page, '7-verwaltung-mitglied');
});

// Nach dem Test davor: Mitglied1 hat dann Punkte.
test('Benachrichtigung führt zum Eintrag: Termin und Punkte (Issue #190)', async ({ page }) => {
  await login(page, 'mitglied1');
  // Niedriges Fenster: Der letzte Termin steht unterhalb, die Liste muss dorthin scrollen.
  await page.setViewportSize({ width: 390, height: 420 });
  const last = page.locator('li.event', { hasText: 'Sommerfest' });
  await expect(last).toBeAttached();
  await expect(last).not.toBeInViewport();
  const id = await last.getAttribute('data-focus-id');
  expect(id).toMatch(/^[0-9a-f]{32}$/);

  // Offene App (der Service Worker ändert nur die Adresse) und Kaltstart (neues Fenster mit dieser Adresse)
  for (const open of ['offen', 'neu'] as const) {
    if (open === 'offen') await page.goto(`/app/#/termine/termin/${id}`);
    else await page.reload();
    await expect(last).toBeInViewport();
    await expect(last).toHaveClass(/\bopen\b/);
    await expect(last).toHaveClass(/\bfocused\b/);
    await expect(last.getByRole('button', { name: 'Kalender', exact: true })).toBeVisible();
    await expect(last).not.toHaveClass(/\bfocused\b/, { timeout: 5000 }); // Hervorhebung nur kurz
  }

  // Unbekannter Termin (gelöscht oder vorbei): einfach die Liste
  await page.goto('/app/#/termine/termin/gibtesnicht');
  // Erst fertig geladen: Das Gerüst beim Laden hat dieselben Klassen (li.event, li.row), aber keine Kennung.
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  await expect(page.locator('li.event').first()).toBeVisible();
  await expect(page.locator('li.event.focused, li.event.open')).toHaveCount(0);

  // Punkte: meins/punkte/<id>
  await page.setViewportSize(devices['iPhone 13'].viewport);
  await page.goto('/app/#/meins/punkte');
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  const row = page.locator('.card-list > li.row').last();
  await expect(row).toBeVisible();
  const pointId = await row.getAttribute('data-focus-id');
  expect(pointId).toMatch(/^\d+$/);
  await page.goto(`/app/#/meins/punkte/${pointId}`);
  await expect(row).toHaveClass(/\bfocused\b/);
  await expect(row).toBeInViewport();
});

test('Mitglied: Punkte-Kachel vergibt Punkte nur an diese Person, Einträge im selben Fenster', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  // Keine Knöpfe mehr unter den Kacheln und kein Menü unter dem Namen
  await expect(page.getByRole('button', { name: 'Punkte vergeben' })).toHaveCount(0);
  await expect(page.locator('.member-menu')).toHaveCount(0);
  const before = Number(
    (await page.locator('.member-stats .stat', { hasText: 'Punkte' }).locator('.stat-value').textContent())!.replace(/\D/g, ''),
  );
  await page.locator('.member-stats .stat-button', { hasText: 'Punkte' }).click();
  const sheet = page.getByRole('dialog', { name: 'Punkte' });
  await expect(page).toHaveURL(/\/mitglied\/\d+\/punkte$/);
  await expect(sheet.getByLabel('Mitglied2')).toHaveCount(0);
  await sheet.getByLabel('Punkte', { exact: true }).fill('3');
  await sheet.getByLabel('Grund').fill('E2E Kachel');
  await sheet.getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.toast')).toHaveText('+3 Punkte an 1 Mitglied vergeben');
  await expect(sheet.locator('.row', { hasText: 'E2E Kachel' })).toBeVisible();
  await expect(sheet.getByLabel('Grund')).toHaveValue('');
  await expect(page.locator('.member-stats .stat', { hasText: 'Punkte' }).locator('.stat-value')).toHaveText(String(before + 3));
  // Wieder stornieren, damit die Summen anderer Tests stimmen
  await sheet.locator('.row', { hasText: 'E2E Kachel' }).getByRole('button', { name: 'Stornieren' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Storniert');
  await sheet.getByRole('button', { name: 'Schließen' }).click();
  await expect(sheet).toHaveCount(0);
  await expect(page.locator('.member-stats .stat', { hasText: 'Punkte' }).locator('.stat-value')).toHaveText(String(before));
});

test('Punkte offline: Antwort geht verloren, die App sendet später dieselbe Buchung, gebucht wird nur einmal', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await page.locator('.member-stats .stat-button', { hasText: 'Punkte' }).click();
  const sheet = page.getByRole('dialog', { name: 'Punkte' });
  const reason = `E2E verloren ${Date.now().toString(36)}`;
  // Die Buchung kommt beim Server an, die Antwort aber nicht bei der App (Funkloch nach dem Senden).
  let lost = 0;
  const points = (url: URL) => decodeURIComponent(url.href).includes('/points');
  await page.route(points, async (route) => {
    if (route.request().method() !== 'POST') return route.continue();
    lost++;
    await route.fetch();
    await route.abort('internetdisconnected');
  });
  await sheet.getByLabel('Punkte', { exact: true }).fill('2');
  await sheet.getByLabel('Grund').fill(reason);
  await sheet.getByRole('button', { name: 'Punkte vergeben' }).click();
  await expect(page.locator('.toast')).toHaveText(/Keine Verbindung – auf dem Gerät gespeichert/);
  await expect(sheet.getByRole('status').filter({ hasText: '1 Buchung noch nicht übertragen' })).toBeVisible();
  await expect(sheet.getByLabel('Grund')).toHaveValue('');
  expect(lost).toBe(1);
  // Wieder online: Die App sendet die Buchung mit derselben Kennung, der Server bucht nicht noch einmal.
  await page.unroute(points);
  await page.evaluate(() => window.dispatchEvent(new Event('online')));
  await expect(page.locator('.toast')).toHaveText('Offline vorgemerkte Punkte und Strafen übertragen');
  await expect(sheet.getByRole('status').filter({ hasText: 'noch nicht übertragen' })).toHaveCount(0);
  await expect(sheet.locator('.row', { hasText: reason })).toHaveCount(1);
  // Wieder stornieren, damit die Summen anderer Tests stimmen
  await sheet.locator('.row', { hasText: reason }).getByRole('button', { name: 'Stornieren' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Storniert');
});

test('Mitgliederliste: Zurück aus einem Mitglied steht wieder an derselben Stelle', async ({ page }) => {
  await login(page, 'verwalter');
  // Niedriges Fenster, damit die wenigen Testmitglieder schon scrollen.
  await page.setViewportSize({ width: 390, height: 360 });
  await adminMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  const row = page.locator('.row', { hasText: 'Mitglied2' });
  await row.scrollIntoViewIfNeeded();
  const y = await page.evaluate(() => window.scrollY);
  expect(y).toBeGreaterThan(0);

  for (const back of [() => page.getByRole('button', { name: '‹ Alle Mitglieder' }).click(), () => page.goBack()]) {
    await row.click();
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await back();
    await expect(page.getByLabel('Mitglied suchen')).toHaveValue('Mitglied');
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
  }

  // Neu geöffnet beginnt die Liste wieder oben.
  await page.locator('.tabbar').getByRole('button', { name: 'Termine', exact: true }).click();
  await adminMenu(page, 'Mitglieder');
  await expect(page.getByLabel('Mitglied suchen')).toHaveValue('');
  expect(await page.evaluate(() => window.scrollY)).toBe(0);
});

test('Galerie: Zurück aus einem Album steht wieder an derselben Stelle, die Leiste unten beginnt oben', async ({ page }) => {
  await login(page, 'mitglied1');
  // Niedriges Fenster, damit die wenigen Testalben schon scrollen.
  await page.setViewportSize({ width: 390, height: 300 });
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  const album = page.locator('.album-card', { hasText: 'Sommerfest' });
  await expect(album).toBeVisible();
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  const y = await page.evaluate(() => window.scrollY);
  expect(y).toBeGreaterThan(0);

  for (const back of [() => page.getByRole('button', { name: '‹ Alle Alben' }).click(), () => page.goBack()]) {
    await album.click();
    await expect(page.locator('.photo').first()).toBeVisible();
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);
    await back();
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
  }
  // „‹ Alle Alben“ ging im Verlauf zurück: Vor dem Album liegt wieder die Seite davor, nicht noch einmal die Galerie.
  await album.click();
  await page.getByRole('button', { name: '‹ Alle Alben' }).click();
  await page.goBack();
  await expect(page).not.toHaveURL(/#\/galerie/);

  // Über die Leiste unten: immer die Startansicht, auch aus einem Album und auf der schon offenen Seite.
  await page.goForward();
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
  await album.click();
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  await expect(page).toHaveURL(/#\/galerie$/);
  await expect(album).toBeVisible();
  expect(await page.evaluate(() => window.scrollY)).toBe(0);
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);

  // Neu geladen: wieder an der Stelle von vorher.
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await page.reload();
  await expect(album).toBeVisible();
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);
});
