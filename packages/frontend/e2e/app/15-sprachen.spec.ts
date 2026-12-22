import { expect } from '@playwright/test';
import { askOk, autoAsk } from '../ask';
import {
  quietPage,
  test,
  ADMIN_PASSWORD,
  adminMenu,
  openTranslationGroup,
  translateName,
  translateContent,
  openLanguages,
  kontoBereich,
  login,
  resetNavigation,
} from './helpers';

test.describe.configure({ mode: 'serial' });

test('Sprachen: Admin schaltet Englisch ein, Flagge oben, Wahl gilt am Konto, zurück auf Deutsch', async ({ page, browser }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen');
  // Nur Deutsch: keine Flagge
  await expect(page.locator('.settings-link', { hasText: 'Sprachen' })).toBeVisible();
  await expect(page.locator('.topbar-lang')).toHaveCount(0);
  await page.goto('/app/#/einstellungen/sprachen');
  const form = page.locator('.settings-section', { hasText: 'Sprachen' });
  await expect(form.getByLabel('Deutsch')).toBeDisabled();
  await form.getByLabel('English').check();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  // Flagge in der Kopfzeile, Auswahl mit den Namen der Sprachen
  const flag = page.getByRole('button', { name: 'Sprache: Deutsch' });
  await expect(flag).toHaveAttribute('aria-haspopup', 'menu');
  await flag.click();
  await expect(flag).toHaveAttribute('aria-expanded', 'true');
  await expect(page.getByRole('menuitemradio', { name: 'Deutsch' })).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByRole('menuitemradio', { name: 'English' })).toHaveAttribute('lang', 'en');
  // Escape schließt
  await page.keyboard.press('Escape');
  await expect(page.getByRole('menu')).toHaveCount(0);
  await flag.click();
  await page.getByRole('menuitemradio', { name: 'English' }).click();

  // Nach dem Neuladen auf Englisch, auch Meldungen des Servers
  await expect(page.getByRole('button', { name: 'Language: English' })).toBeVisible();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  await expect(page.locator('.topbar-title')).toHaveText('Settings');
  await page.goto('/app/#/einstellungen/rechtliches');
  const legal = page.locator('.settings-section', { hasText: 'Legal notice and privacy' });
  await legal.getByLabel('Legal notice').fill('javascript:alert(1)');
  await legal.getByLabel('Legal notice').evaluate((el) => el.setAttribute('type', 'text'));
  await legal.getByRole('button', { name: 'Save' }).click();
  await expect(legal.locator('.form-error')).toContainText('address of the legal notice');

  // Am Konto gespeichert: gilt auch ohne die Wahl am Gerät
  await page.evaluate(() => localStorage.removeItem('kompanie-locale'));
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');

  // Gäste wählen am Gerät; ohne Wahl gilt Deutsch (Browser auf Deutsch)
  const guest = await quietPage(browser);
  await guest.goto('/app/#/hilfe');
  await expect(guest.getByRole('button', { name: 'Sprache: Deutsch' })).toBeVisible();
  await guest.close();

  // Zurück unter Meins → Konto
  await page.goto('/app/#/meins');
  const menu = page.locator('.meins-menu');
  if (await menu.count()) await menu.getByRole('button', { name: 'Account', exact: true }).click();
  await kontoBereich(page, 'Language');
  const card = page.locator('.account-card', { hasText: 'Language' });
  await expect(card.getByRole('button', { name: 'English' })).toHaveAttribute('aria-pressed', 'true');
  await card.getByRole('button', { name: 'Deutsch' }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'de');
  await expect(page.getByRole('button', { name: 'Sprache: Deutsch' })).toBeVisible();

  // Übersetzungen: eigener englischer Name für die Galerie, der deutsche bleibt; ohne Eintrag grau die Vorgabe
  await page.goto('/app/#/einstellungen/sprachen');
  const translations = page.locator('#einstellungen-uebersetzungen');
  await openTranslationGroup(translations, 'Bereiche der Navigation');
  await expect(translations.getByLabel('Galerie auf English', { exact: true })).toHaveAttribute('placeholder', 'Gallery');
  await translateName(page, 'Bereiche der Navigation', 'Galerie', 'Photos');
  // Gäste mit Englisch am Gerät sehen den englischen Namen, auf Deutsch bleibt „Galerie“
  const visitor = await quietPage(browser);
  await visitor.goto('/app/#/galerie');
  await expect(visitor.locator('.tabbar')).toContainText('Galerie');
  await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
  await visitor.reload();
  await expect(visitor.locator('.tabbar')).toContainText('Photos');
  await visitor.close();
  // Den englischen Namen wieder löschen; danach fehlt nichts mehr, was nicht schon die Vorgabe hätte
  await page.reload();
  await expect(await translateName(page, 'Bereiche der Navigation', 'Galerie', '')).toHaveValue('');

  // Aufräumen: nur Deutsch, die Flagge verschwindet (erst die Meldung vom Speichern oben abwarten)
  await page.goto('/app/#/einstellungen/sprachen');
  await expect(page.locator('.toast')).toHaveCount(0);
  await form.getByLabel('English').uncheck();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.reload();
  await expect(page.locator('.topbar-lang')).toHaveCount(0);
});

test('Sprachen: englischer Name eines Dienstgrads unter Übersetzungen, Ansicht auf Englisch zeigt ihn', async ({ page }) => {
  const stamp = String(Date.now()).slice(-6);
  const german = `Feldwebel ${stamp}`;
  const english = `Sergeant ${stamp}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/sprachen');
  const form = page.locator('.settings-section', { hasText: 'Sprachen' });
  await form.getByLabel('English').check();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  // Neu angelegt wird immer mit dem deutschen Namen
  await adminMenu(page, 'Dienstgrade');
  await page.getByLabel('Bezeichnung').fill(german);
  await page.getByRole('button', { name: 'Anlegen' }).click();
  const row = page.locator('.card-list > li', { hasText: german });
  await expect(row).toBeVisible();

  // Übersetzungen: englischer Name, die Verwaltung zeigt weiter den deutschen
  const field = await translateName(page, 'Dienstgrade', german, english);
  await expect(field).toHaveValue(english);
  await expect(field).toHaveAttribute('placeholder', german);
  await adminMenu(page, 'Dienstgrade');
  await expect(page.locator('.card-list .row-title', { hasText: german })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Einstellungen → Sprachen' })).toBeVisible();

  // Mitglied1 bekommt den Dienstgrad
  await adminMenu(page, 'Mitglieder');
  await page.locator('.row', { hasText: 'Mitglied1' }).click();
  const id = Number(page.url().split('/').pop());
  await page.goto(`/app/#/verwaltung/mitglied/${id}/dienstgrad`);
  await page.getByLabel('Neuer Dienstgrad').selectOption({ label: german });
  await page.getByRole('button', { name: 'Dienstgrad ändern' }).click();
  await expect(page.locator('.toast')).toHaveText('Dienstgrad geändert');

  // Auf Englisch: der englische Name an der Seite des Mitglieds, im Verlauf und in der Liste der Dienstgrade
  await page.goto(`/app/#/verwaltung/mitglied/${id}`);
  await page.getByRole('button', { name: 'Sprache: Deutsch' }).click();
  await page.getByRole('menuitemradio', { name: 'English' }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  await expect(page.locator('.member-rank-badge')).toContainText(english);
  await page.goto(`/app/#/verwaltung/mitglied/${id}/dienstgrad`);
  await expect(page.locator('.member-rank strong')).toHaveText(english);
  await expect(page.locator('.member-rank .card-list')).toContainText(english);
  await page.goto('/app/#/dienstgrade');
  await expect(page.locator('.rank-list')).toContainText(english);

  // Aufräumen: zurück auf Deutsch, Dienstgrad abnehmen und löschen, nur Deutsch
  await page.goto(`/app/#/verwaltung/mitglied/${id}`);
  await page.getByRole('button', { name: 'Language: English' }).click();
  await page.getByRole('menuitemradio', { name: 'Deutsch' }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'de');
  await page.goto(`/app/#/verwaltung/mitglied/${id}/dienstgrad`);
  await expect(page.locator('.member-rank strong')).toHaveText(german);
  await page.getByLabel('Neuer Dienstgrad').selectOption({ label: 'Kein Dienstgrad' });
  await page.getByRole('button', { name: 'Dienstgrad ändern' }).click();
  await expect(page.locator('.toast')).toHaveText('Dienstgrad geändert');
  await page.goto('/app/#/verwaltung/dienstgrade');
  await page.locator('.card-list > li', { hasText: german }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Gelöscht');
  await page.goto('/app/#/einstellungen/sprachen');
  await form.getByLabel('English').uncheck();
  await form.getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
});

test('Sprachen: englischer Name eines Amts unter Übersetzungen, Gäste auf Englisch sehen ihn', async ({ page, browser }) => {
  const id = Date.now() % 1000000;
  const office = `Schriftführer ${id}`;
  const english = `Secretary ${id}`;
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
        return { status: res.status, data: (await res.json()) as { id?: number } };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  const created = await api('offices', 'POST', { title: office, group_id: null });
  expect(created.status).toBe(201);
  const officeId = created.data.id!;
  try {
    expect(
      (await api(`offices/${officeId}/terms`, 'POST', { kind: 'period', start_year: 2020, holders: [{ name: `Sabine Schreiber ${id}` }] }))
        .status,
    ).toBe(201);
    await page.goto('/app/#/einstellungen/sprachen');
    await page.reload();
    await translateName(page, 'Ämter', office, english);
    // In der Verwaltung bleibt der deutsche Name
    await page.goto(`/app/#/verwaltung/aemter/${officeId}`);
    await expect(page.locator('form', { hasText: 'Amt bearbeiten' }).getByLabel('Bezeichnung')).toHaveValue(office);

    // Gäste auf Englisch sehen den englischen Namen im Zeitstrahl, auf Deutsch den deutschen
    const visitor = await quietPage(browser);
    await visitor.goto('/app/#/mitglieder/aemter');
    await expect(visitor.locator('.office-title', { hasText: office })).toBeVisible();
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.reload();
    await expect(visitor.locator('.office-title', { hasText: english })).toBeVisible();
    await expect(visitor.locator('.office-title', { hasText: office })).toHaveCount(0);
    await visitor.close();
  } finally {
    expect((await api(`offices/${officeId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: englische Namen für eine Terminart und ein Untermenü, Mitglied mit Englisch am Gerät sieht sie', async ({
  page,
  browser,
}) => {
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
        return { status: res.status, data: (await res.json()) as { id?: string; title?: string; kinds?: string[] }[] };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  expect((await api('admin/event-kinds', 'PUT', { kinds: ['Versammlung'], hidden: [] })).status).toBe(200);
  const evening = (await api('calendar', 'GET')).data.find((e) => e.title === 'Vereinsabend');
  expect((await api(`calendar/${encodeURIComponent(evening!.id!)}/kind`, 'PUT', { kinds: ['Versammlung'] })).status).toBe(200);
  try {
    // Terminart unter Übersetzungen (neu laden: die eingeschaltete Sprache kommt mit der Konfiguration)
    await page.goto('/app/#/einstellungen/sprachen');
    await page.reload();
    await translateName(page, 'Terminarten', 'Versammlung', 'Meeting');

    // Untermenü: „Intern“ in „Verein“ umbenennen (eigene Navigation), dann unter Übersetzungen „Club“
    await page.goto('/app/#/einstellungen/navigation');
    const navCard = page.locator('#einstellungen-navigation');
    await navCard.getByLabel('Name des Untermenüs').fill('Verein');
    await navCard.getByLabel('Platz von Termine').selectOption({ label: 'Im Untermenü „Verein“' });
    await navCard.getByRole('button', { name: 'Navigation speichern' }).click();
    await expect(page.getByText('Navigation gespeichert')).toBeVisible();
    await expect(navCard.getByText('Zurzeit gilt eure eigene Navigation.')).toBeVisible();
    await translateName(page, 'Untermenüs', 'Verein', 'Club');
    // Auf Deutsch bleibt alles beim deutschen Namen
    await page.reload();
    await expect(page.locator('.tabbar').getByRole('button', { name: 'Verein' })).toBeVisible();

    // Mitglied ohne Sprache am Konto, Englisch am Gerät
    const member = await quietPage(browser);
    await login(member, 'mitglied1');
    await member.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await member.reload();
    await expect(member.locator('html')).toHaveAttribute('lang', 'en');
    const tabbar = member.locator('.tabbar');
    await expect(tabbar.getByRole('button', { name: 'Verein' })).toHaveCount(0);
    await tabbar.getByRole('button', { name: 'Club' }).click();
    await expect(member.locator('.topbar-title')).toHaveText('Club');
    await member.getByRole('navigation', { name: 'Club' }).getByRole('button', { name: 'Events', exact: true }).click();
    await expect(member.locator('.card.event', { hasText: 'Vereinsabend' }).locator('.badge.event-kind')).toHaveText(['Meeting']);
    await member.close();
  } finally {
    await page.goto('/app/');
    for (const e of (await api('calendar', 'GET')).data) {
      if (e.kinds && e.kinds.length > 0) await api(`calendar/${encodeURIComponent(e.id!)}/kind`, 'PUT', { kinds: [] });
    }
    await api('admin/event-kinds', 'PUT', { kinds: [], hidden: [] });
    await api('admin/translations', 'PUT', {
      locale: 'en',
      items: [
        { kind: 'event_kind', ref: 'Versammlung', text: '' },
        { kind: 'menu', ref: 'Verein', text: '' },
      ],
    });
    await resetNavigation(page).catch(() => undefined);
    await page.evaluate(() => localStorage.removeItem('kompanie-edit-locale'));
    await api('admin/settings', 'PATCH', { languages: 'de' });
  }
});

test('Sprachen: eigene Seite zentral auf Englisch übersetzen, Gäste auf Englisch lesen sie, sonst Hinweis „Nur auf Deutsch“', async ({
  page,
  browser,
}) => {
  const id = Date.now() % 1000000;
  const german = `Anfahrt ${id}`;
  const english = `Directions ${id}`;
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
        return { status: res.status, data: (await res.json()) as { id?: number } };
      },
      [path, method, body] as const,
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  const created = await api('pages', 'POST', {
    title: german,
    audience: 'public',
    blocks: [
      { id: 't1', type: 'text', html: '<p>Über die Brücke und dann links.</p>' },
      { id: 'n1', type: 'notice', title: 'Parken', text: 'Am Markt ist Platz.', tone: 'info' },
    ],
  });
  expect(created.status).toBe(201);
  const pageId = created.data.id!;
  try {
    // Gäste auf Englisch sehen vorerst die deutsche Seite mit Hinweis
    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto(`/app/#/seiten/${pageId}`);
    await visitor.reload();
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'en');
    await expect(visitor.locator('.page-article')).toContainText('Über die Brücke');
    await expect(visitor.locator('.untranslated-note')).toHaveText('Only available in German');

    // Unter Seiten nur noch der Hinweis auf die zentrale Stelle
    await page.goto('/app/#/verwaltung/seiten');
    await page.reload();
    await expect(page.getByRole('link', { name: 'Einstellungen → Sprachen' })).toBeVisible();
    await expect(page.locator('.edit-lang')).toHaveCount(0);

    // Zentral unter Übersetzungen: Titel und Texte, Aufbau bleibt
    await openLanguages(page);
    const card = page.locator('#einstellungen-uebersetzungen');
    await openTranslationGroup(card, 'Seiten');
    const row = card.locator('.translation-blocks', { hasText: german });
    await expect(row).toContainText('0 von 4 übersetzt');
    await row.getByRole('button', { name: `„${german}“ übersetzen` }).click();
    const edit = row.locator('form.blocks-translation');
    await expect(edit.getByLabel('Titel auf English')).toHaveAttribute('placeholder', german);
    await edit.getByLabel('Titel auf English').fill(english);
    await edit.getByRole('textbox', { name: 'Text', exact: true }).first().fill('Over the bridge, then left.');
    await expect(edit.locator('textarea')).toHaveAttribute('placeholder', 'Am Markt ist Platz.');
    await edit.locator('textarea').fill('There is room at the market.');
    await edit.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await expect(row).toContainText('3 von 4 übersetzt');

    // Rest übersetzen: die Überschrift des Hinweises
    await row.getByRole('button', { name: `„${german}“ übersetzen` }).click();
    await expect(edit.getByLabel('Titel auf English')).toHaveValue(english);
    await edit.getByLabel('Überschrift').fill('Parking');
    await edit.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await expect(row).toContainText('4 von 4 übersetzt');

    await visitor.goto(`/app/#/seiten/${pageId}`);
    await visitor.reload();
    await expect(visitor.locator('.page-article')).toContainText('Over the bridge, then left.');
    await expect(visitor.locator('.page-article')).toContainText('There is room at the market.');
    await expect(visitor.locator('.page-article')).toContainText('Parking');
    await expect(visitor.locator('.untranslated-note')).toHaveCount(0);
    await expect(visitor.locator('.tabbar').getByRole('button', { name: english })).toBeVisible();
    // Auf Deutsch bleibt alles deutsch
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'de'));
    await visitor.reload();
    await expect(visitor.locator('.page-article')).toContainText('Über die Brücke');
    await visitor.close();
  } finally {
    expect((await api(`pages/${pageId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: News aus der App auf Englisch schreiben, Gäste auf Englisch lesen sie', async ({ page, browser }) => {
  const id = Date.now() % 1000000;
  const german = `Schützenfest ${id}`;
  const english = `Shooting festival ${id}`;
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
        return { status: res.status, data: (await res.json()) as { id?: string; news?: { source: string } } };
      },
      [path, method, body] as const,
    );
  const before = (await api('admin/settings', 'GET')).data.news!.source;
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en', news_source: 'app' })).status).toBe(200);
  const created = await api('news', 'POST', { title: german, blocks: [{ id: 't1', type: 'text', html: '<p>Am Samstag feiern wir.</p>' }] });
  expect(created.status).toBe(201);
  const newsId = created.data.id!;
  try {
    await page.goto(`/app/#/news/${newsId}`);
    await page.reload();
    await page.getByRole('button', { name: 'Bearbeiten' }).click();
    await page.locator('.edit-lang').getByRole('button', { name: 'English' }).click();
    const form = page.locator('form.news-editor');
    await expect(form.getByLabel('Titel', { exact: true })).toHaveAttribute('placeholder', german);
    await form.getByLabel('Titel', { exact: true }).fill(english);
    await form.getByRole('textbox', { name: 'Text', exact: true }).fill('We celebrate on Saturday.');
    await form.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    // Auf Deutsch bleibt der deutsche Beitrag, auch beim Bearbeiten
    await expect(page.locator('.news-headline')).toHaveText(german);
    await page.getByRole('button', { name: 'Bearbeiten' }).click();
    await page.locator('.edit-lang').getByRole('button', { name: 'Deutsch' }).click();
    await expect(page.locator('form.news-editor').getByLabel('Titel', { exact: true })).toHaveValue(german);
    await page.locator('form.news-editor').getByRole('button', { name: 'Abbrechen' }).click();

    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto('/app/#/news');
    await visitor.reload();
    await expect(visitor.locator('.news-card', { hasText: english })).toBeVisible();
    await visitor.locator('.news-card', { hasText: english }).click();
    await expect(visitor.locator('.news-headline')).toHaveText(english);
    await expect(visitor.locator('.news-content')).toContainText('We celebrate on Saturday.');
    await expect(visitor.locator('.untranslated-note')).toHaveCount(0);
    await visitor.close();
  } finally {
    expect((await api(`news/${newsId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de', news_source: before })).status).toBe(200);
  }
});

test('Sprachen: Nachricht am Brett auch auf Englisch schreiben, Gäste auf Englisch sehen sie', async ({ page, browser }) => {
  const id = Date.now().toString(36);
  const german = `Training fällt aus ${id}`;
  const english = `No practice ${id}`;
  const dialogs: string[] = [];
  autoAsk(page, dialogs);
  await login(page, 'admin', ADMIN_PASSWORD);
  const settings = (body: unknown) =>
    page.evaluate(async (body) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + 'admin/settings', {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
        body: JSON.stringify(body),
      });
      return res.status;
    }, body);
  expect(await settings({ languages: 'de,en' })).toBe(200);
  try {
    await page.goto('/app/#/brett');
    await page.reload();
    const form = page.locator('.board-form');
    await form.getByLabel('Titel', { exact: true }).fill(german);
    await form.getByLabel('Text der Nachricht').fill('Die Halle ist gesperrt.');
    await form.getByLabel('Sichtbar für').selectOption('public');
    const tr = form.locator('.board-translation');
    await tr.getByText('Auf English schreiben (freiwillig)').click();
    await expect(tr.getByLabel('Titel auf English')).toHaveAttribute('placeholder', german);
    await tr.getByLabel('Titel auf English').fill(english);
    await tr.getByRole('textbox', { name: 'Text', exact: true }).fill('The hall is closed.');
    await form.getByRole('button', { name: 'Veröffentlichen' }).click();
    const card = page.locator('.board-card', { hasText: german });
    await expect(card).toBeVisible();
    await expect(card).toContainText('Die Halle ist gesperrt.');

    // Beim Bearbeiten: deutsche Fassung oben, englische im Abschnitt darunter
    const editing = page.locator(`.board-card[data-focus-id="${await card.getAttribute('data-focus-id')}"]`);
    await editing.getByRole('button', { name: 'Bearbeiten' }).click();
    await expect(editing.getByLabel('Titel', { exact: true })).toHaveValue(german);
    await expect(editing.getByLabel('Titel auf English')).toHaveValue(english);
    await editing.getByRole('button', { name: 'Abbrechen' }).click();

    // Auch zentral unter Übersetzungen, mit Stand (Titel und Text übersetzt)
    await openLanguages(page);
    const translations = page.locator('#einstellungen-uebersetzungen');
    await openTranslationGroup(translations, 'Schwarzes Brett');
    const row = translations.locator('.translation-blocks', { hasText: german });
    await expect(row).toContainText('2 von 2 übersetzt');
    await row.getByRole('button', { name: `„${german}“ übersetzen` }).click();
    await expect(row.getByLabel('Titel auf English')).toHaveValue(english);
    await row.getByRole('button', { name: 'Abbrechen' }).click();
    await page.goto('/app/#/brett');

    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto('/app/#/brett');
    await visitor.reload();
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'en');
    const own = visitor.locator('.board-card', { hasText: english });
    await expect(own).toContainText('The hall is closed.');
    await expect(own.locator('.untranslated-note')).toHaveCount(0);
    await visitor.goto('/app/#/termine');
    await expect(visitor.locator('.board-banner')).toContainText(english);
    await visitor.close();
  } finally {
    const card = page.locator('.board-card', { hasText: german });
    if ((await card.count()) > 0) {
      await card.getByRole('button', { name: 'Löschen' }).click();
      await expect(card).toHaveCount(0);
    }
    expect(await settings({ languages: 'de' })).toBe(200);
  }
});

test('Sprachen: öffentlichen Termin und Umfrage zentral unter Übersetzungen auf Englisch eintragen', async ({ page, browser }) => {
  const id = Date.now().toString(36);
  const german = `Schützenfest ${id}`;
  const english = `Shooting fair ${id}`;
  const question = `Grillfest ${id}?`;
  const dialogs: string[] = [];
  autoAsk(page, dialogs);
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ({ path, method, body }) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json().catch(() => null)) as { id?: number }[] | null };
      },
      { path, method, body },
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  try {
    await page.goto('/app/#/termine/verwalten');
    await page.reload();
    await page.getByRole('button', { name: '+ Öffentlichen Termin anlegen' }).click();
    const form = page.locator('.event-form');
    const d = new Date(Date.now() + 12 * 86400000);
    await form.getByLabel('Titel', { exact: true }).fill(german);
    await form
      .getByLabel('Datum', { exact: true })
      .fill(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`);
    await form.getByLabel('Ort', { exact: true }).fill('Festzelt');
    await form.getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Termin angelegt');
    // Im Formular nur noch der Hinweis auf die zentrale Stelle
    await page.locator('.row', { hasText: german }).getByRole('button', { name: 'Bearbeiten' }).click();
    await expect(form.getByRole('link', { name: 'Einstellungen → Sprachen' })).toBeVisible();
    await expect(form.getByText('Auf English schreiben (freiwillig)')).toHaveCount(0);
    await form.getByRole('button', { name: 'Abbrechen' }).click();

    // Umfrage auf Deutsch anlegen
    await page.goto('/app/#/umfragen/verwalten');
    const poll = page.locator('.poll-form');
    await poll.getByLabel('Frage', { exact: true }).fill(question);
    await poll.getByLabel('Möglichkeit 1', { exact: true }).fill('Ja');
    await poll.getByLabel('Möglichkeit 2', { exact: true }).fill('Nein');
    await poll.getByRole('button', { name: 'Veröffentlichen' }).click();
    await expect(page.getByText(question).first()).toBeVisible();

    // Englisch zentral unter Übersetzungen: Termin (Titel) und Umfrage (Frage, eine Möglichkeit) mit einem Speichern
    await page.goto('/app/#/einstellungen/sprachen');
    const card = page.locator('#einstellungen-uebersetzungen');
    await openTranslationGroup(card, 'Kommende Termine');
    await expect(card.getByLabel(`Ort von „${german}`)).toHaveAttribute('placeholder', 'Festzelt');
    await card.getByLabel(`Titel von „${german}`).fill(english);
    await openTranslationGroup(card, 'Laufende Umfragen');
    await expect(card.getByLabel(`Antwort 2 von „${question}`)).toHaveAttribute('placeholder', 'Nein');
    await card.getByLabel(`Frage von „${question}`).fill('Barbecue?');
    await card.getByLabel(`Antwort 1 von „${question}`).fill('Yes');
    await card.getByRole('button', { name: 'Speichern (3)' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');
    await page.reload();
    await openTranslationGroup(card, 'Kommende Termine');
    await expect(card.getByLabel(`Titel von „${german}`)).toHaveValue(english);

    const visitor = await quietPage(browser);
    await visitor.goto('/app/');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.goto('/app/#/termine');
    await visitor.reload();
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'en');
    const ev = visitor.locator('.event', { hasText: english });
    await expect(ev).toContainText('Festzelt');
    await ev.locator('button').first().click();
    await expect(ev.locator('.untranslated-note')).toContainText('Partly only available in German');
    await visitor.close();

    // Mitglied auf Englisch: Frage und Möglichkeiten der Fassung, fehlende deutsch
    const polls = (await api('polls', 'GET')).data ?? [];
    const pollId = (polls as { id: number; title: string }[]).find((p) => p.title === question)?.id;
    expect(pollId).toBeTruthy();
    const en = await page.evaluate(async (pollId) => {
      const cfg = window.KOMPANIE_CONFIG!;
      // Mit dem CSRF-Kopf: WordPress meldet die Sitzung sonst nicht an (REST-Nonce)
      const res = await fetch(cfg.apiBase + `polls/${pollId}`, {
        credentials: 'same-origin',
        headers: { 'X-Kompanie-Lang': 'en', [cfg.csrf.header]: cfg.csrf.token },
      });
      return (await res.json()) as { title: string; options: { title: string }[]; source?: { title: string } };
    }, pollId);
    expect([en.title, en.options.map((o) => o.title), en.source?.title]).toEqual(['Barbecue?', ['Yes', 'Nein'], question]);
  } finally {
    const events = ((await api('events?source=1', 'GET')).data ?? []) as { id: number; title: string }[];
    for (const e of events.filter((e) => e.title === german)) expect((await api(`events/${e.id}`, 'DELETE')).status).toBe(200);
    const polls = ((await api('polls', 'GET')).data ?? []) as { id: number; title: string }[];
    for (const p of polls.filter((p) => p.title === question)) expect((await api(`polls/${p.id}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: Dokument, Kategorie und Album zentral mit englischem Namen', async ({ page }) => {
  const id = Date.now().toString(36);
  const pdf = Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n');
  await login(page, 'admin', ADMIN_PASSWORD);
  const api = (path: string, method: string, body?: unknown) =>
    page.evaluate(
      async ({ path, method, body }) => {
        const cfg = window.KOMPANIE_CONFIG!;
        const res = await fetch(cfg.apiBase + path, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
          body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: res.status, data: (await res.json().catch(() => null)) as Record<string, unknown> | null };
      },
      { path, method, body },
    );
  expect((await api('admin/settings', 'PATCH', { languages: 'de,en' })).status).toBe(200);
  let albumId = 0;
  try {
    await page.goto('/app/#/dokumente/verwalten');
    await page.reload();
    await page.getByLabel('Neue Kategorie').fill(`Satzungen ${id}`);
    await page.getByRole('button', { name: 'Kategorie hinzufügen' }).click();
    await expect(page.locator('.toast')).toHaveText('Kategorie angelegt');
    await expect(
      page.locator('.doc-categories li', { hasText: `Satzungen ${id}` }).getByRole('button', { name: 'Auf English' }),
    ).toHaveCount(0);

    await page.getByLabel('Datei').setInputFiles({ name: 'satzung.pdf', mimeType: 'application/pdf', buffer: pdf });
    const upload = page.locator('form', { has: page.getByRole('button', { name: 'Hochladen' }) });
    await upload.getByLabel('Titel', { exact: true }).fill(`Satzung ${id}`);
    await upload.getByLabel('Kategorie', { exact: true }).selectOption({ label: `Satzungen ${id}` });
    await upload.getByRole('button', { name: 'Hochladen' }).click();
    await expect(page.locator('.toast')).toHaveText(`„Satzung ${id}“ hochgeladen`);

    const album = await api('admin/gallery/albums', 'POST', { title: `Kirmes ${id}`, year: 2026 });
    albumId = Number(album.data?.id);
    expect(albumId).toBeGreaterThan(0);

    // Englische Namen zentral unter Übersetzungen
    await translateContent(page, 'Kategorien der Dokumente', { [`Bezeichnung von „Satzungen ${id}`]: `Statutes ${id}` });
    await translateContent(page, 'Dokumente', { [`Titel von „Satzung ${id}`]: `Constitution ${id}` });
    await translateContent(page, 'Alben der Galerie', { [`Titel von „Kirmes ${id}`]: `Fair ${id}` });
    const albumRes = await page.evaluate(async (albumId) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + `admin/gallery/albums/${albumId}`, {
        credentials: 'same-origin',
        headers: { [cfg.csrf.header]: cfg.csrf.token },
      });
      return (await res.json()) as { title: string; translations?: Record<string, { title: string }> };
    }, albumId);
    expect([albumRes.title, albumRes.translations?.en?.title]).toEqual([`Kirmes ${id}`, `Fair ${id}`]);

    // Auf Englisch (Sprache der Anfrage; das Konto des Admins kann auf Deutsch stehen): englische Namen
    const english = await page.evaluate(async () => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + 'documents', {
        credentials: 'same-origin',
        headers: { 'X-Kompanie-Lang': 'en', [cfg.csrf.header]: cfg.csrf.token },
      });
      return (await res.json()) as { documents: { title: string }[]; categories: { title: string }[] };
    });
    expect(english.documents.map((d) => d.title)).toContain(`Constitution ${id}`);
    expect(english.categories.map((c) => c.title)).toContain(`Statutes ${id}`);
  } finally {
    const docs = (await api('documents?source=1', 'GET')).data as {
      documents: { id: number; title: string }[];
      categories: { id: number; title: string }[];
    } | null;
    for (const d of docs?.documents.filter((d) => d.title === `Satzung ${id}`) ?? [])
      expect((await api(`documents/${d.id}`, 'DELETE')).status).toBe(200);
    for (const c of docs?.categories.filter((c) => c.title === `Satzungen ${id}`) ?? [])
      expect((await api(`document-categories/${c.id}`, 'DELETE')).status).toBe(200);
    if (albumId > 0) expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
    expect((await api('admin/settings', 'PATCH', { languages: 'de' })).status).toBe(200);
  }
});

test('Sprachen: Handbuch auf Englisch, auch die Seiten für Admins', async ({ page, browser }) => {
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
        return res.status;
      },
      [path, method, body] as const,
    );
  expect(await api('admin/settings', 'PATCH', { languages: 'de,en' })).toBe(200);
  try {
    // Gäste auf Englisch: übersetzte Seite und Verzeichnis auf Englisch
    const visitor = await quietPage(browser);
    await visitor.goto('/app/#/hilfe/anmelden');
    await expect(visitor.locator('.hilfe-seite h2.news-headline')).toHaveText('Anmelden');
    await visitor.evaluate(() => localStorage.setItem('kompanie-locale', 'en'));
    await visitor.reload();
    await expect(visitor.locator('.hilfe-seite h2.news-headline')).toHaveText('Log in');
    await expect(visitor.locator('.hilfe-text')).toContainText('Stay logged in');
    await expect(visitor.locator('.untranslated-note')).toHaveCount(0);
    await visitor.goto('/app/#/hilfe');
    await expect(visitor.locator('.hilfe .row-title', { hasText: 'Get the app on your phone' })).toBeVisible();
    await visitor.close();

    // Seite für Admins (Admin mit Englisch am Konto): seit alle Seiten eine Fassung haben, ebenfalls englisch ohne Hinweis
    expect(await api('me/locale', 'PUT', { locale: 'en' })).toBe(200);
    await page.goto('/app/#/hilfe/admin-sprachen');
    await page.reload();
    await expect(page.locator('.hilfe-seite h2.news-headline')).toHaveText('Languages');
    await expect(page.locator('.hilfe-text')).toContainText('Switch on English');
    await expect(page.locator('.hilfe-seite .untranslated-note')).toHaveCount(0);
  } finally {
    expect(await api('me/locale', 'PUT', { locale: null })).toBe(200);
    expect(await api('admin/settings', 'PATCH', { languages: 'de' })).toBe(200);
  }
});
