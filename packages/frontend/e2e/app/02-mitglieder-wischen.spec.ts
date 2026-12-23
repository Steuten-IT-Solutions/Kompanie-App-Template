import { expect } from '@playwright/test';
import { test, ADMIN_PASSWORD, adminMenu, internMenu, memberPenalties, login, swipe, MEMBER_DETAIL, memberIds } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Mitglied: Wischen blättert in der Liste, nicht aber in einem offenen Fenster', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await expect(page.getByRole('button', { name: 'Vorheriges Mitglied' })).toBeEnabled();

  // Nach links: nächstes Mitglied.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-step')).toContainText('2 / 2');
  // Karussell: Nach dem letzten kommt wieder das erste.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');

  // Nach rechts vom ersten zum letzten; mit den Pfeilen ebenso im Kreis.
  await swipe(page, 200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await page.getByRole('button', { name: 'Nächstes Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await page.getByRole('button', { name: 'Vorheriges Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');

  // Im offenen Fenster blättert Wischen nicht; „Zurück“ schließt erst das Fenster, dann geht es zur Liste (Wischen legt
  // keine Einträge im Verlauf an).
  await memberPenalties(page);
  await expect(page).toHaveURL(/\/strafen$/);
  // Nach links: Nach rechts ginge Chromium hier manchmal selbst im Verlauf zurück (ohne Aufruf aus der App, trotz
  // overscroll-behavior-x im Fenster), und der Test wäre zufällig rot. Nach links gibt es keinen Eintrag, zu dem er vorgehen
  // könnte; blätterte die App, stünde hier Mitglied1.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.getByRole('dialog', { name: 'Kasse' })).toBeVisible();
  await expect(page).toHaveURL(/\/strafen$/);
  await page.goBack();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page).toHaveURL(/\/mitglied\/\d+$/);
  await page.goBack();
  await expect(page.getByLabel('Mitglied suchen')).toHaveValue('Mitglied');
});

test('Mitglied: Beim Wischen steht der Nachbar schon daneben, gewechselt wird ohne Laden', async ({ page }) => {
  await login(page, 'verwalter');
  await adminMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  // Erst die eigene Seite fertig laden lassen (z. B. die Ämter), sonst zählt deren „Lädt …“ als Laden beim Wechsel.
  await expect(page.locator('[data-loading]')).toHaveCount(0);
  // Merken, ob irgendwann „Lädt …“ bzw. das Gerüst erscheint.
  await page.evaluate(() => {
    const w = window as unknown as { sawLoading: boolean };
    w.sawLoading = false;
    new MutationObserver(() => {
      if (document.querySelector('[data-loading]')) w.sawLoading = true;
    }).observe(document.body, { subtree: true, childList: true });
  });

  // Finger noch auf dem Bildschirm: Die Karte ist verschoben, rechts daneben steht schon das nächste Mitglied.
  const box = (await page.locator('.member-name').boundingBox())!;
  const x = page.viewportSize()!.width / 2 + 60;
  const y = box.y + box.height / 2;
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const dx of [-20, -60, -120]) {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
  }
  await expect(page.locator('.member-peek-next .member-peek-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-peek-next .member-step')).toContainText('2 / 2');
  // Touch-Bewegungen kommen erst mit dem nächsten Bild an, daher warten statt sofort lesen.
  await expect.poll(() => page.locator('.member-track').evaluate((el) => el.style.transform)).toBe('translateX(-120px)');
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-peek')).toHaveCount(0);
  expect(await page.evaluate(() => (window as unknown as { sawLoading: boolean }).sawLoading)).toBe(false);

  // Nur kurz gezogen: Die Karte schnappt zurück, es bleibt beim selben Mitglied.
  await swipe(page, 30);
  await expect(page.locator('.member-peek')).toHaveCount(0);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  expect(await page.locator('.member-track').evaluate((el) => el.style.transform)).toBe('');
});

test('Wischen auch bei Ehemaligen und ohne vorher geöffnete Liste (Link, Neustart)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const last = `Altwisch${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.evaluate(async (last) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const headers = { [cfg.csrf.header]: cfg.csrf.token, 'Content-Type': 'application/json' };
    const csv = `vorname;nachname;eintritt;ausgeschieden;grund\nAnton;${last};1970;2000;ausgetreten\nBerta;${last};1980;2010;ausgetreten`;
    await fetch(cfg.apiBase + 'members/former/import', {
      method: 'POST',
      headers,
      credentials: 'same-origin',
      body: JSON.stringify({ csv, apply: true }),
    });
  }, last);
  // Gemerkte Sortierung aus anderen Tests weg: nach Nachname, dann Vorname
  await page.evaluate(() => localStorage.removeItem('kompanie_member_sort'));
  await adminMenu(page, 'Ehemalige');
  // Filter und Sortierung sind wie in der Mitgliederliste zunächst eingeklappt; ein gesetzter Filter zeigt „aktiv“.
  const filters = page.getByRole('button', { name: 'Filter und Sortierung' });
  await expect(filters).toHaveAttribute('aria-expanded', 'false');
  await expect(page.getByLabel('Nach Grund filtern')).toBeHidden();
  await filters.click();
  await expect(filters).toHaveAttribute('aria-expanded', 'true');
  await page.getByLabel('Nach Grund filtern').selectOption('left');
  await filters.click();
  await expect(page.getByLabel('Nach Grund filtern')).toBeHidden();
  await expect(filters).toContainText('aktiv');
  await page.getByLabel('Ehemalige suchen').fill(last);
  await page.locator('.row', { hasText: 'Anton' }).click();
  await expect(page.locator('.member-name')).toHaveText(`Anton ${last}`);
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText(`Berta ${last}`);
  await expect(page).toHaveURL(/#\/verwaltung\/ehemalige\/\d+$/);

  // Neu geladen (wie ein Link): ganze Liste der Ehemaligen in der gemerkten Sortierung
  await page.reload();
  await expect(page.locator('.member-name')).toHaveText(`Berta ${last}`);
  await expect(page.locator('.member-step')).toContainText(/\d+ \/ \d+/);
  await page.getByRole('button', { name: 'Vorheriges Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText(`Anton ${last}`);

  // Eintritt und Austritt unten auf der Seite; Antippen öffnet gleich das Formular zum Ändern.
  const dates = page.locator('.member-dates');
  await expect(dates.getByRole('button', { name: /^Eintritt/ })).toContainText('1970');
  await expect(dates.getByRole('button', { name: /^Austritt/ })).toContainText('Ausgetreten 2000');
  await dates.getByRole('button', { name: /^Austritt/ }).click();
  const sheet = page.getByRole('dialog', { name: 'Austritt' });
  await sheet.getByLabel('Ausgeschieden am (optional)').fill('2001');
  await sheet.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await sheet.getByRole('button', { name: 'Schließen' }).click();
  await expect(dates.getByRole('button', { name: /^Austritt/ })).toContainText('Ausgetreten 2001');

  // Ebenso bei Mitgliedern
  await page.goto('/app/#/verwaltung/mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  await page.reload();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText(/\d+ \/ \d+/);
  await page.getByRole('button', { name: 'Nächstes Mitglied' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
});

test('Mitglied: Alle der Liste werden vorgeladen, nicht nur die Nachbarn', async ({ page }) => {
  await login(page, 'verwalter');
  const requested = new Set<string>();
  page.on('request', (r) => {
    if (r.method() === 'GET') for (const id of memberIds(r.url())) requested.add(id);
  });
  await adminMenu(page, 'Mitglieder');
  await page.locator('.member-row').first().click();
  const step = (await page.locator('.member-step .muted').textContent()) ?? '';
  const total = Number(/\/ (\d+)/.exec(step)?.[1]);
  expect(total).toBeGreaterThan(2);
  // Die Person selbst und alle anderen der Liste (mehrere je Anfrage)
  await expect.poll(() => requested.size, { timeout: 20_000 }).toBe(total);
});

test.describe('ohne Service Worker, Daten zurückgehalten', () => {
  // page.route sieht Anfragen des Service Workers nicht
  test.use({ serviceWorkers: 'block' });

  test('Mitglied: Lädt die Seite noch, steht schon der Name da, und Wischen geht weiter', async ({ page }) => {
    await login(page, 'verwalter');
    await adminMenu(page, 'Mitglieder');
    await page.getByLabel('Mitglied suchen').fill('Mitglied');
    await expect(page.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
    // Daten der Personen zurückhalten, bis der Test sie freigibt
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    await page.route(MEMBER_DETAIL, async (route) => {
      await gate;
      await route.continue();
    });
    await page.locator('.row', { hasText: 'Mitglied1' }).click();
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    await expect(page.locator('.member-name')).toHaveText('Mitglied1');
    await expect(page.locator('.member-step')).toContainText('1 / 2');
    // Kopf schon aus der Mitgliederliste (Kacheln), obwohl die Daten der Person noch zurückgehalten werden. Die Rolle
    // sieht nur, wer Rollen vergibt (Issue #349); der Verwalter darf das nicht.
    await expect(page.locator('.member-level')).toHaveCount(0);
    await expect(page.locator('.member-stats')).toBeVisible();
    await swipe(page, -200);
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await expect(page.locator('.member-step')).toContainText('2 / 2');
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    release();
    await expect(page.locator('[data-loading]')).toHaveCount(0);
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await expect(page.locator('.member-level')).toHaveCount(0);
  });

  test('Mitglied: Lädt die Seite noch, wischt auch die leere Fläche unter dem Gerüst', async ({ page }) => {
    await login(page, 'verwalter');
    await adminMenu(page, 'Mitglieder');
    await page.getByLabel('Mitglied suchen').fill('Mitglied');
    await expect(page.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    await page.route(MEMBER_DETAIL, async (route) => {
      await gate;
      await route.continue();
    });
    await page.locator('.row', { hasText: 'Mitglied1' }).click();
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    // Unten über der Tab-Leiste: dort steht beim Laden nichts mehr von der Seite, nur die leere Fläche darunter.
    const { width, height } = page.viewportSize()!;
    const y = height - 120;
    const card = (await page.locator('.member-detail').boundingBox())!;
    expect(card.y + card.height).toBeLessThan(y);
    const cdp = await page.context().newCDPSession(page);
    const x = width / 2 + 100;
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
    for (const dx of [-50, -100, -150, -200]) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await cdp.detach();
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    release();
    await expect(page.locator('[data-loading]')).toHaveCount(0);
  });

  test('Mitglied: Kommen die Daten mitten im Wischen an, blättert die Geste trotzdem', async ({ page }) => {
    await login(page, 'verwalter');
    await adminMenu(page, 'Mitglieder');
    await page.getByLabel('Mitglied suchen').fill('Mitglied');
    await expect(page.locator('.member-row', { hasText: 'Mitglied2' })).toBeVisible();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => (release = resolve));
    await page.route(MEMBER_DETAIL, async (route) => {
      await gate;
      await route.continue();
    });
    await page.locator('.row', { hasText: 'Mitglied1' }).click();
    await expect(page.locator('[data-loading]')).not.toHaveCount(0);
    // Finger auf den Namen im Gerüst, ein Stück ziehen; dann kommen die Daten, die Seite baut sich auf.
    const box = (await page.locator('.member-name').boundingBox())!;
    const x = page.viewportSize()!.width / 2 + 60;
    const y = box.y + box.height / 2;
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x - 40, y }] });
    release();
    await expect(page.locator('[data-loading]')).toHaveCount(0);
    for (const dx of [-120, -200]) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await cdp.detach();
    await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  });
});

test('Mitglieder (für alle): Liegt der Finger schon auf, während die Karte noch gleitet, blättert er danach weiter', async ({ page }) => {
  await login(page, 'mitglied1');
  await page.evaluate(() => localStorage.removeItem('kompanie_member_sort'));
  await internMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page
    .locator('.directory .member-row', { hasText: 'Mitglied1' })
    .getByRole('button', { name: /Mitglied1/ })
    .click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  const box = (await page.locator('.member-name').boundingBox())!;
  const x = page.viewportSize()!.width / 2 + 80;
  const y = box.y + box.height / 2;
  const cdp = await page.context().newCDPSession(page);
  const move = async (dx: number) => cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
  // Erster Wisch: Die Karte gleitet zur nächsten Person.
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const dx of [-50, -100, -160]) await move(dx);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  // Gleich wieder aufsetzen, noch während sie gleitet; die Seite der nächsten Person ersetzt die Ansicht unter dem Finger.
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-step')).toContainText('2 / 2');
  // Derselbe Finger zieht weiter: Die Karte folgt ihm und blättert (im Kreis) wieder zur ersten.
  for (const dx of [-20, -60, -120, -180]) await move(dx);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
});

test('Mitglieder (für alle): Wischen und Pfeile blättern in der Liste, „Zurück“ führt zur Liste', async ({ page }) => {
  await login(page, 'mitglied1');
  await page.evaluate(() => localStorage.removeItem('kompanie_member_sort'));
  await internMenu(page, 'Mitglieder');
  await page.getByLabel('Mitglied suchen').fill('Mitglied');
  await page
    .locator('.directory .member-row', { hasText: 'Mitglied1' })
    .getByRole('button', { name: /Mitglied1/ })
    .click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await expect(page.getByRole('button', { name: 'Vorherige Person' })).toBeEnabled();

  // Nach links: nächste Person; nach der letzten wieder die erste (Karussell), nach rechts zurück zur letzten.
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');
  await expect(page.locator('.member-step')).toContainText('2 / 2');
  await expect(page).toHaveURL(/#\/mitglieder\/\d+$/);
  await swipe(page, -200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText('1 / 2');
  await swipe(page, 200);
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');

  // Beim Ziehen steht die Nachbarin daneben, mit Namen aus der Liste.
  const box = (await page.locator('.member-name').boundingBox())!;
  const x = page.viewportSize()!.width / 2 - 60;
  const y = box.y + box.height / 2;
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  for (const dx of [20, 60, 120]) {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + dx, y }] });
  }
  await expect(page.locator('.member-peek-prev .member-peek-name')).toHaveText('Mitglied1');
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await cdp.detach();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await page.getByRole('button', { name: 'Nächste Person' }).click();
  await expect(page.locator('.member-name')).toHaveText('Mitglied2');

  // Blättern legt keine Einträge im Verlauf an: „Zurück“ führt gleich zur Liste.
  await page.getByRole('button', { name: '‹ Zurück' }).click();
  await expect(page.locator('.directory .card-list')).toBeVisible();

  // Neu geladen (wie ein Link): die ganze Liste in der gemerkten Sortierung
  await page.goto('/app/#/mitglieder/liste');
  await page
    .locator('.directory .member-row', { hasText: 'Mitglied1' })
    .getByRole('button', { name: /Mitglied1/ })
    .click();
  await page.reload();
  await expect(page.locator('.member-name')).toHaveText('Mitglied1');
  await expect(page.locator('.member-step')).toContainText(/\d+ \/ \d+/);
});
