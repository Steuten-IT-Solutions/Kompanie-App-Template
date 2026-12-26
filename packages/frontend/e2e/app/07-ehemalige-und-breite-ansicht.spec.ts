import { expect } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, adminMenu, login, memberAccount, quietPage, shot } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Ehemalig eintragen: Vorschau der endenden Ämter, danach enden sie mit dem Austrittsjahr (Issue #181)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const flag = `Fahne ${id}`;
  const ministers = `Minister ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const ids = await page.evaluate(
    async ({ id, flag, ministers }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const post = async (path: string, body: unknown) =>
        (
          await fetch(cfg.apiBase + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
            body: JSON.stringify(body),
          })
        ).json();
      const user = await post('users', { first_name: 'Erna', last_name: `Austritt${id}` });
      const a = await post('offices', { title: flag });
      const b = await post('offices', { title: ministers });
      await post(`offices/${a.id}/terms`, { start_year: 2006, holders: [{ user_id: user.id }] });
      await post(`offices/${b.id}/terms`, { start_year: 2020, holders: [{ user_id: user.id }, { name: `Paul Partner ${id}` }] });
      return { user: user.id as number, offices: [a.id as number, b.id as number] };
    },
    { id, flag, ministers },
  );
  expect(ids.user).toBeTruthy();

  await page.goto(`/app/#/verwaltung/mitglied/${ids.user}`);
  await page.getByRole('button', { name: /^Austritt/ }).click();
  // Das Fenster „Austritt“ zeigt gleich das Formular
  const sheet = page.getByRole('dialog');
  const hint = sheet.locator('.ending-offices');
  const year = new Date().getFullYear();
  // Ohne Datum: dieses Jahr; mit Datum: dessen Jahr
  await expect(hint).toContainText(`Mit dem Ausscheiden enden: ${flag} (seit 2006), ${ministers} (seit 2020) – Ende ${year}.`);
  await expect(hint).toContainText('nur dieser Eintrag endet');
  await sheet.getByLabel(/^Ausgeschieden am/).fill('15.03.2024');
  await expect(hint).toContainText(`– Ende 2024.`);
  await sheet.getByLabel(/^Ausgeschieden am/).fill('2010');
  await expect(hint).toContainText(`Der Austritt liegt vor dem Beginn von ${ministers}`);
  await sheet.getByLabel(/^Ausgeschieden am/).fill('15.03.2024');
  await expect(hint).toContainText(`– Ende 2024.`);
  await sheet.getByRole('button', { name: 'Als ehemalig eintragen', exact: true }).click();
  await expect(page.locator('.toast')).toContainText('ist jetzt als ehemalig eingetragen');
  await expect(page.locator('.toast')).toContainText('beendet: 2');
  // Das Fenster bleibt offen (jetzt zum Bearbeiten); erst schließen: Ein Seitenwechsel bei offenem Fenster schließt
  // sonst nur das Fenster (backClose.ts), und die Seite bleibt beim Mitglied
  await sheet.getByRole('button', { name: 'Schließen' }).click();
  await expect(sheet).toBeHidden();

  // Öffentlicher Zeitstrahl: beendet statt „seit“; der Partner bleibt im Amt
  await page.goto('/app/#/mitglieder/aemter');
  const flagCard = page.locator('.office-card', { hasText: flag });
  await expect(flagCard.locator('.office-summary-text')).not.toContainText('seit');
  await flagCard.locator('.office-head').click();
  await expect(flagCard.locator('.tl-item').first()).toContainText('2006–2024');
  const ministerCard = page.locator('.office-card', { hasText: ministers });
  await expect(ministerCard.locator('.office-summary-text')).toHaveText(`Paul Partner ${id} · seit 2020`);

  // Aufräumen (WordPress behält die Daten zwischen den Läufen)
  const status = await page.evaluate(async (ids) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const del = (path: string) =>
      fetch(cfg.apiBase + path, { method: 'DELETE', credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } }).then(
        (r) => r.status,
      );
    return [await del(`offices/${ids.offices[0]}`), await del(`offices/${ids.offices[1]}`), await del(`members/${ids.user}`)];
  }, ids);
  expect(status.every((s) => s < 300)).toBe(true);
});

test('Ämter: Einzahl auf der Seite einer Person, Hinweis mit Link bei Titeln, die ein Amt vergibt (Issue #112)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const office = `Wartleute ${id}`;
  const title = `Wartlauf ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const ids = await page.evaluate(
    async ({ id, office, title }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const send = async (method: string, path: string, body: unknown) =>
        (
          await fetch(cfg.apiBase + path, {
            method,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
            body: JSON.stringify(body),
          })
        ).json();
      const user = await send('POST', 'users', { first_name: 'Theo', last_name: `Titelprobe${id}` });
      const t = await send('POST', 'titles', { title });
      const o = await send('POST', 'offices', { title: office, singular: `Wartmann ${id}` });
      await send('POST', `offices/${o.id}/terms`, { start_year: 2020, holders: [{ user_id: user.id }] });
      await send('PATCH', `offices/${o.id}`, { title_id: t.id });
      return { user: user.id as number, title: t.id as number, office: o.id as number };
    },
    { id, office, title },
  );

  // Titel verwalten: Hinweis mit Link zum Amt
  await adminMenu(page, 'Titel');
  const row = page.locator('.title-list .row', { hasText: title });
  await expect(row).toContainText(`Wird über das Amt „${office}“ vergeben`);
  await row.getByRole('button', { name: `das Amt „${office}“` }).click();
  await expect(page).toHaveURL(new RegExp(`#/verwaltung/aemter/${ids.office}$`));
  await expect(page.getByLabel(/^Einzahl/)).toHaveValue(`Wartmann ${id}`);

  // Mitgliedsdetails: Häkchen gesperrt, Hinweis darunter
  await page.goto(`/app/#/verwaltung/mitglied/${ids.user}`);
  await page.locator('.member-titles-tile').click();
  const box = page.locator('.member-titles').getByLabel(title);
  await expect(box).toBeChecked();
  await expect(box).toBeDisabled();
  await expect(page.locator('.member-titles .title-office-note')).toContainText(`Wird über das Amt „${office}“ vergeben`);
  await page.getByRole('dialog').getByRole('button', { name: 'Schließen' }).click();

  // Seite der Person: die Einzahl statt der Bezeichnung des Amts
  await page.goto(`/app/#/mitglieder/${ids.user}`);
  await expect(page.locator('.member-page .tl-item', { hasText: `Wartmann ${id}` })).toContainText('seit 2020');
  await expect(page.locator('.member-page .tl-item', { hasText: office })).toHaveCount(0);

  const status = await page.evaluate(async (ids) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const del = (path: string) =>
      fetch(cfg.apiBase + path, { method: 'DELETE', credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } }).then(
        (r) => r.status,
      );
    return [await del(`offices/${ids.office}`), await del(`members/${ids.user}`), await del(`titles/${ids.title}`)];
  }, ids);
  expect(status.every((s) => s < 300)).toBe(true);
});

test('Querformat: Navigation links, Listen und Formulare zweispaltig, nichts scrollt seitlich', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  // Handy quer (iPhone 13): niedrig, daher Leiste links statt unten
  await page.setViewportSize({ width: 844, height: 390 });
  const noSideScroll = () => expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.goto('/app/#/verwaltung/mitglieder');
  await expect
    .poll(async () => {
      const bar = await page.locator('.tabbar').boundingBox();
      return !!bar && bar.x === 0 && bar.width < 120 && bar.height > 300;
    })
    .toBe(true);
  // Mitgliederliste in zwei Spalten (erst nach dem Gerüst: Es trägt dieselben Klassen und wird gleich ersetzt)
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  const rows = page.locator('.card-list .member-row');
  await expect(rows.nth(1)).toBeVisible();
  const [a, b] = [await rows.nth(0).boundingBox(), await rows.nth(1).boundingBox()];
  expect(Math.abs(a!.y - b!.y)).toBeLessThan(2);
  expect(b!.x).toBeGreaterThan(a!.x + a!.width);
  await noSideScroll();
  // Formular: zwei Felder nebeneinander
  await page.goto('/app/#/verwaltung/neu');
  const user = await page.getByLabel('Benutzername (optional)').boundingBox();
  const mail = await page.getByLabel('E-Mail (optional)').boundingBox();
  expect(Math.abs(user!.y - mail!.y)).toBeLessThan(2);
  expect(mail!.x).toBeGreaterThan(user!.x + user!.width);
  await noSideScroll();
  await shot(page, '1e-querformat');
  // Wieder hochkant: Tab-Leiste unten über die ganze Breite
  await page.setViewportSize({ width: 390, height: 844 });
  await expect
    .poll(async () => {
      const bar = await page.locator('.tabbar').boundingBox();
      return !!bar && bar.width === 390 && bar.y > 700;
    })
    .toBe(true);
});

test('Computer: Inhalt über die ganze Breite, Formulare mit mehr Feldern je Zeile, Ziehlisten begrenzt', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.setViewportSize({ width: 1440, height: 900 });
  const noSideScroll = () => expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const box = async (selector: string) => (await page.locator(selector).first().boundingBox())!;
  // Mitgliederliste: Inhalt fast so breit wie das Fenster, mindestens vier Karten nebeneinander
  await page.goto('/app/#/verwaltung/mitglieder');
  await expect(page.locator('main [data-loading]')).toHaveCount(0);
  await expect.poll(async () => (await box('.content')).width).toBeGreaterThan(1300);
  const rows = page.locator('.card-list .member-row');
  await expect(rows.nth(3)).toBeVisible();
  const ys = await Promise.all([0, 1, 2, 3].map(async (i) => (await rows.nth(i).boundingBox())!.y));
  expect(Math.max(...ys) - Math.min(...ys)).toBeLessThan(2);
  await noSideScroll();
  // Formular über die ganze Breite mit mindestens vier Spalten
  await page.goto('/app/#/verwaltung/neu');
  const form = page.locator('form.form').first();
  await expect(form).toBeVisible();
  await expect.poll(() => form.evaluate((e) => getComputedStyle(e).gridTemplateColumns.split(' ').length)).toBeGreaterThanOrEqual(4);
  expect((await form.boundingBox())!.width).toBeGreaterThan(1300);
  await noSideScroll();
  // Liste zum Ziehen (Rollen): höchstens 960 px, mittig
  await page.goto('/app/#/einstellungen/rollen');
  const list = page.locator('.card-list:has(.drag-handle)').first();
  await expect(list).toBeVisible();
  const l = (await list.boundingBox())!;
  expect(l.width).toBeLessThanOrEqual(960);
  const c = await box('.content');
  expect(Math.abs(l.x + l.width / 2 - (c.x + c.width / 2))).toBeLessThan(2);
  await noSideScroll();
  // Haken-Liste (Bereiche) in mehreren Spalten
  await page.goto('/app/#/einstellungen/bereiche');
  const features = page.locator('.feature-list').first();
  await expect(features).toBeVisible();
  await expect.poll(() => features.evaluate((e) => getComputedStyle(e).gridTemplateColumns.split(' ').length)).toBeGreaterThanOrEqual(3);
  await noSideScroll();
  await page.goto('/app/#/einstellungen/rollen');
  await shot(page, '1f-computer');
});

test('Computer: eigenes Profil und Mitglied in der Verwaltung zweispaltig', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.setViewportSize({ width: 1440, height: 900 });
  for (const route of ['/app/#/meins', '/app/#/verwaltung/mitglieder']) {
    await page.goto(route);
    await expect(page.locator('main [data-loading]')).toHaveCount(0);
    if (route.includes('verwaltung')) await page.locator('.card-list li').first().click();
    const cols = page.locator('.member-col');
    await expect(cols).toHaveCount(2);
    const [a, b] = await Promise.all([cols.nth(0).boundingBox(), cols.nth(1).boundingBox()]);
    expect(b!.x).toBeGreaterThan(a!.x + a!.width - 1);
    expect(Math.abs(a!.y - b!.y)).toBeLessThan(2);
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }
  // Handy hochkant: keine Spalten
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(() => page.locator('.member-columns').evaluate((e) => getComputedStyle(e).display)).toBe('contents');
});

test('Computer: Leiste mit den Bereichen senkrecht am linken Rand', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/app/#/meins');
  const bar = page.locator('.tabbar');
  await expect(bar).toBeVisible();
  const r = (await bar.boundingBox())!;
  expect(r.x).toBe(0);
  expect(r.width).toBeLessThan(120);
  expect(r.height).toBeGreaterThan(600);
  const c = (await page.locator('.content').first().boundingBox())!;
  expect(c.x).toBeGreaterThanOrEqual(r.x + r.width - 1);
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  // Handy hochkant: Leiste wieder unten
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(async () => (await bar.boundingBox())!.y).toBeGreaterThan(700);
});

test('Ämter: Jahresübersicht, eine Spalte je Amt, auch auf dem Handy, gemerkt (Issue #112)', async ({ page }) => {
  const id = Date.now() % 1000000;
  const office = `Fähnriche ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const officeId = await page.evaluate(
    async ({ id, office }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const post = async (path: string, body: unknown) =>
        (
          await fetch(cfg.apiBase + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
            body: JSON.stringify(body),
          })
        ).json();
      const o = await post('offices', { title: office });
      // Zwei gleichzeitig (zwei Spuren), ein Vorgänger, eine Ehrung als einzelnes Jahr
      await post(`offices/${o.id}/terms`, { start_year: 2006, holders: [{ name: `Anna Alt ${id}` }] });
      await post(`offices/${o.id}/terms`, { start_year: 2010, holders: [{ name: `Bert Bunt ${id}` }] });
      await post(`offices/${o.id}/terms`, { start_year: 1990, end_year: 2006, holders: [{ name: `Carl Clau ${id}` }] });
      await post(`offices/${o.id}/terms`, { kind: 'point', start_year: 2000, honor: true, holders: [{ name: `Dora Dank ${id}` }] });
      return o.id as number;
    },
    { id, office },
  );

  // Handy hochkant: „Jahre“ zeigt das schmale Raster mit dem Tipp zum Drehen; nur das Raster scrollt seitlich
  await page.setViewportSize({ width: 360, height: 740 });
  await page.goto('/app/#/mitglieder/aemter');
  await expect(page.locator('.office-card', { hasText: office })).toBeVisible();
  await page.getByRole('group', { name: 'Ansicht' }).getByRole('button', { name: 'Jahre' }).click();
  const grid = page.locator('.year-grid');
  await expect(page.locator('.year-grid-head .yg-office', { hasText: office })).toBeAttached();
  await expect(page.locator('.yg-rotate-hint')).toBeVisible();
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  // Ein Tipp auf einen Balken zeigt Jahre und Personen
  await grid.locator('.yg-bar', { hasText: `Carl Clau ${id}` }).scrollIntoViewIfNeeded();
  await grid.locator('.yg-bar', { hasText: `Carl Clau ${id}` }).click();
  await expect(page.locator('.yg-detail')).toContainText(`${office}: 1990–2006 · Carl Clau ${id}`);
  await page.locator('.yg-detail').getByRole('button', { name: 'Schließen' }).click();
  await expect(page.locator('.yg-detail')).toHaveCount(0);
  // Senkrecht scrollt nur die Seite, nie das Raster (gemeldet: Wischen auf dem Kopf bewegte das Raster statt der Seite,
  // man kam nicht mehr nach oben zum Schalter). Der Kopf mit den Ämtern bleibt beim Scrollen unter der Kopfleiste stehen.
  const body = page.locator('.year-grid-scroll');
  expect(await body.evaluate((el) => el.scrollHeight - el.clientHeight)).toBeLessThanOrEqual(1);
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await expect
    .poll(async () => {
      const head = await page.locator('.year-grid-head').boundingBox();
      const bar = await page.locator('.topbar').boundingBox();
      return !!head && !!bar && Math.abs(head.y - (bar.y + bar.height)) <= 1;
    })
    .toBe(true);
  // Seitlich laufen Kopf und Raster zusammen (so weit das Raster breiter ist als der Bildschirm)
  const left = await body.evaluate((el) => {
    el.scrollLeft = 120;
    return el.scrollLeft;
  });
  await expect.poll(() => page.locator('.year-grid-head').evaluate((el) => el.scrollLeft)).toBe(left);
  const view = page.getByRole('group', { name: 'Ansicht' });
  await page.evaluate(() => window.scrollTo(0, 0));
  await expect(view).toBeInViewport();

  // Quer: ohne Tipp, die Seite scrollt weiter nicht seitlich
  await page.setViewportSize({ width: 740, height: 360 });
  await expect(page.locator('.yg-rotate-hint')).toBeHidden();
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

  // Breit: dasselbe Raster
  await page.setViewportSize({ width: 1200, height: 900 });
  await expect(grid).toBeVisible();
  await expect(page.locator('.year-grid-head .yg-office', { hasText: office })).toBeVisible();
  const bar = (name: string) => grid.locator('.yg-bar', { hasText: name });
  await expect(bar(`Anna Alt ${id}`)).toHaveClass(/current/);
  await expect(bar(`Bert Bunt ${id}`)).toHaveClass(/current/);
  await expect(bar(`Dora Dank ${id}`)).toHaveClass(/honor/);
  await expect(bar(`Dora Dank ${id}`)).toContainText('★');
  await expect(bar(`Carl Clau ${id}`)).toHaveAttribute('title', `${office}: 1990–2006 · Carl Clau ${id}`);
  // Gleichzeitige Amtszeiten nebeneinander, die Nachfolge in derselben Spalte
  const x = async (name: string) => (await bar(name).boundingBox())!.x;
  expect(await x(`Anna Alt ${id}`)).toBe(await x(`Carl Clau ${id}`));
  expect(await x(`Bert Bunt ${id}`)).not.toBe(await x(`Anna Alt ${id}`));
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await shot(page, '1d-aemter-jahre');

  // Gemerkt: nach dem Neuladen wieder die Jahre
  await page.reload();
  await expect(page.locator('.year-grid')).toBeVisible();
  await page.getByRole('group', { name: 'Ansicht' }).getByRole('button', { name: 'Chronik' }).click();
  await expect(page.locator('.year-grid')).toHaveCount(0);

  const status = await page.evaluate(async (officeId) => {
    const cfg = window.KOMPANIE_CONFIG!;
    return (
      await fetch(cfg.apiBase + `offices/${officeId}`, {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: { [cfg.csrf.header]: cfg.csrf.token },
      })
    ).status;
  }, officeId);
  expect(status).toBeLessThan(300);
});

test('Für Gäste ausblenden: einzeln und mehrere auf einmal, Gäste sehen die Person nicht, bei Ämtern „Nicht öffentlich“', async ({
  page,
  browser,
}) => {
  const id = Date.now() % 1000000;
  const anna = `Anna Verborgen${id}`;
  // Nach Nachname sortiert steht in den Listen „Nachname, Vorname“
  const [annaRow, bertRow] = [`Verborgen${id}, Anna`, `Verborgen${id}, Bert`];
  const office = `Schreiber ${id}`;
  await login(page, 'admin', ADMIN_PASSWORD);

  // Haken schon beim Anlegen
  await page.goto('/app/#/verwaltung/mitglieder');
  await page.getByRole('button', { name: '+ Mitglied anlegen' }).click();
  await page.getByLabel('Vorname').fill('Anna');
  await page.getByLabel('Nachname').fill(`Verborgen${id}`);
  await page.getByLabel('Für Gäste ausblenden').check();
  await shot(page, 'gaeste-1-anlegen');
  await page.getByRole('button', { name: 'Mitglied anlegen', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Weiteres Mitglied' })).toBeVisible();

  const ids = await page.evaluate(
    async ({ id, anna, office }) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const post = async (path: string, body: unknown) =>
        (
          await fetch(cfg.apiBase + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
            body: JSON.stringify(body),
          })
        ).json();
      // WordPress erkennt die Anmeldung auch beim Lesen nur mit dem Token
      const members = (await (
        await fetch(cfg.apiBase + 'members', { credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } })
      ).json()) as {
        id: number;
        name: string;
      }[];
      const first = members.find((m) => m.name === anna)!.id;
      const second = (await post('users', { first_name: 'Bert', last_name: `Verborgen${id}` })).id as number;
      const o = (await post('offices', { title: office })).id as number;
      await post(`offices/${o}/terms`, { start_year: 2020, holders: [{ user_id: first }] });
      return { users: [first, second], office: o };
    },
    { id, anna, office },
  );

  // Gast in einem eigenen Browser, ohne Anmeldung
  const guest = await quietPage(browser);
  const search = async (name: string) => {
    await guest.goto('/app/#/mitglieder');
    await guest.reload();
    await guest.getByPlaceholder('Mitglied suchen …').fill(name);
  };
  await search(`Verborgen${id}`);
  await expect(guest.getByText(bertRow)).toBeVisible();
  await expect(guest.getByText(annaRow)).toHaveCount(0);
  await guest.goto('/app/#/mitglieder/aemter');
  const card = guest.locator('.office-card', { hasText: office });
  await expect(card.locator('.office-summary-text')).toHaveText('Nicht öffentlich · seit 2020');
  await card.locator('.office-head').click();
  await shot(guest, 'gaeste-2-amt');

  // Beim Mitglied: Marke, Haken wegnehmen und wieder setzen
  await page.goto(`/app/#/verwaltung/mitglied/${ids.users[0]}`);
  await expect(page.locator('.member-level .badge-guest-hidden')).toHaveText('für Gäste ausgeblendet');
  await memberAccount(page);
  const tick = page.getByLabel('Für Gäste ausblenden');
  await expect(tick).toBeChecked();
  await tick.evaluate((el) => el.scrollIntoView({ block: 'center' }));
  await shot(page, 'gaeste-3-mitglied');
  await tick.click();
  await expect(page.locator('.toast')).toContainText('ist für Gäste sichtbar');
  await expect(page.locator('.badge-guest-hidden')).toHaveCount(0);

  // Mehrere auf einmal in der Liste
  await page.goto('/app/#/verwaltung/mitglieder');
  await page.getByRole('button', { name: 'Für Gäste ausblenden' }).click();
  const sheet = page.getByRole('dialog');
  for (const name of [anna, `Bert Verborgen${id}`]) await sheet.getByLabel(name).check();
  await shot(page, 'gaeste-4-mehrere');
  await sheet.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Bei 2 Personen geändert');
  await expect(sheet).toBeHidden();
  await page.getByText('Filter und Sortierung').click();
  await page.getByLabel('Nur Personen, die für Gäste ausgeblendet sind').check();
  await expect(page.locator('.badge-guest-hidden')).toHaveCount(2);
  await shot(page, 'gaeste-5-liste');
  await search(`Verborgen${id}`);
  await expect(guest.getByText(bertRow)).toHaveCount(0);
  await guest.context().close();

  // Aufräumen (WordPress behält die Daten zwischen den Läufen)
  const status = await page.evaluate(async (ids) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const del = (path: string) =>
      fetch(cfg.apiBase + path, { method: 'DELETE', credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } }).then(
        (r) => r.status,
      );
    return [await del(`offices/${ids.office}`), await del(`members/${ids.users[0]}`), await del(`members/${ids.users[1]}`)];
  }, ids);
  expect(status.every((s) => s < 300)).toBe(true);
});

test('Aufbewahrungsfrist für Ehemalige steht in den Einstellungen, nicht mehr in der Liste der Ehemaligen', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/verwaltung/ehemalige');
  await expect(page.getByRole('button', { name: '+ Ehemalige Person anlegen' })).toBeVisible();
  await expect(page.getByLabel('Jahre nach dem Ausscheiden')).toHaveCount(0);

  await page.goto('/app/#/einstellungen');
  await page.getByRole('button', { name: 'Aufbewahrungsfrist', exact: true }).click();
  await expect(page).toHaveURL(/#\/einstellungen\/aufbewahrung$/);
  const years = page.getByLabel('Jahre nach dem Ausscheiden');
  // 50 Jahre: trifft niemanden aus den Tests; gespeichert wird erst nach der Rückfrage
  await years.fill('50');
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.locator('.ask-dialog')).toContainText('Bei Ehemaligen 50 Jahre nach dem Ausscheiden');
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.reload();
  await expect(years).toHaveValue('50');
  await expect(page.getByText('Zurzeit ist niemand fällig.')).toBeVisible();
  await shot(page, 'aufbewahrungsfrist');

  // Aufräumen: wieder aus, ohne Rückfrage
  await years.fill('');
  await page.getByRole('button', { name: 'Speichern', exact: true }).click();
  await expect(page.getByText('Zurzeit ist niemand fällig.')).toHaveCount(0);
  await page.reload();
  await expect(years).toHaveValue('');
});

test('Änderungsprotokoll: Schalter und Frist stehen in den Einstellungen, die Liste bleibt in der Verwaltung', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/verwaltung/aenderungen');
  await expect(page.getByRole('heading', { name: 'Auswahl' })).toBeVisible();
  await expect(page.getByLabel(/^Änderungen protokollieren/)).toHaveCount(0);

  await page.goto('/app/#/einstellungen');
  await page.getByRole('button', { name: 'Änderungsprotokoll', exact: true }).click();
  await expect(page.getByLabel(/^Änderungen protokollieren/)).toBeChecked();
  const days = page.getByLabel(/^Einträge löschen nach/);
  // Länger als die Vorgabe, damit nichts gelöscht wird
  for (const value of ['400', '365']) {
    await days.fill(value);
    await page.getByRole('button', { name: 'Frist speichern' }).click();
    await expect(page.locator('.toast')).toHaveText(`Einträge werden nach ${value} Tagen gelöscht`);
    await page.reload();
    await expect(days).toHaveValue(value);
    if (value === '400') await shot(page, 'aenderungsprotokoll');
  }
});
