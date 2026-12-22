import { readFileSync } from 'node:fs';
import { expect } from '@playwright/test';
import { askOk } from '../ask';
import { test, ADMIN_PASSWORD, login, WEBM, PNG } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Galerie: Album nur in der App anlegen, Bilder hochladen, ändern und löschen (Issue #285)', async ({ page }) => {
  const n = Date.now() % 1000000;
  const title = `Sommerfest ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  await page.goto('/app/#/einstellungen/galerie');
  const section = page.locator('#einstellungen-galerie-alben');
  await expect(page.getByLabel('Quelle')).toHaveValue('drive');
  const form = section.locator('form', { hasText: 'Neues Album in der App' });
  await form.getByLabel('Titel').fill(title);
  await form.getByLabel('Jahr').fill('2026');
  await form.getByRole('button', { name: 'Album anlegen' }).click();
  await expect(page.locator('.toast')).toHaveText('Album angelegt');
  const item = section.locator('.gallery-album-item', { hasText: title });
  await expect(item).toContainText('nur in der App · 0 hochgeladen');

  // Zwei Bilder auf einmal, eines davon später löschen
  await item.getByLabel(`Bilder oder Videos in ${title} hochladen`).setInputFiles([PNG, { ...PNG, name: 'zweites.png' }]);
  await expect(page.locator('.toast')).toHaveText('2 Bilder hochgeladen');
  await expect(item.locator('.gallery-upload')).toHaveCount(2);
  await expect(item).toContainText('2 hochgeladen');

  // Ein Video (Issue #350): in Stücken hochgeladen, mit Standbild als Vorschau, in der Galerie abspielbar
  await item.getByLabel(`Bilder oder Videos in ${title} hochladen`).setInputFiles([WEBM]);
  await expect(page.locator('.toast')).toHaveText('1 Video hochgeladen');
  await expect(item.locator('.gallery-upload')).toHaveCount(3);
  const albumId = await page.evaluate(async (title) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + 'admin/gallery/albums', {
      credentials: 'same-origin',
      headers: { [cfg.csrf.header]: cfg.csrf.token },
    });
    return ((await res.json()) as { albums: { id: number; title: string }[] }).albums.find((a) => a.title === title)!.id;
  }, title);
  const video = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const album = (await (
      await fetch(cfg.apiBase + `gallery/${id}`, { credentials: 'same-origin', headers: { [cfg.csrf.header]: cfg.csrf.token } })
    ).json()) as {
      photos: { type: string; video?: string; mime?: string; width: number; height: number; duration?: number }[];
    };
    const v = album.photos.find((p) => p.type === 'video')!;
    const res = await fetch(v.video!, { headers: { Range: 'bytes=0-3' } });
    return {
      status: res.status,
      bytes: [...new Uint8Array(await res.arrayBuffer())],
      mime: v.mime,
      size: [v.width, v.height],
      duration: v.duration,
    };
  }, albumId);
  expect(video).toEqual({ status: 206, bytes: [0x1a, 0x45, 0xdf, 0xa3], mime: 'video/webm', size: [160, 90], duration: 2 });
  await item.locator('.gallery-upload', { hasText: 'clip.webm' }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Video gelöscht');
  await expect(item.locator('.gallery-upload', { hasText: 'foto.jpg' })).toBeVisible();
  await item.locator('.gallery-upload', { hasText: 'zweites.jpg' }).getByRole('button', { name: 'Löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Bild gelöscht');
  await expect(item.locator('.gallery-upload')).toHaveCount(1);

  await item.getByLabel('Titel des Albums').fill(`${title} neu`);
  await item.getByRole('button', { name: 'Album speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await expect(section.locator('.gallery-album-head', { hasText: `${title} neu` })).toBeVisible();

  await item.getByRole('button', { name: 'Album löschen' }).click();
  await askOk(page);
  await expect(page.locator('.toast')).toHaveText('Album gelöscht');
  await expect(section.locator('.gallery-album-item', { hasText: title })).toHaveCount(0);
});

test('Galerie: Knöpfe zum Herunterladen für ein Bild und das Album als ZIP, nur wenn eingeschaltet', async ({ page }) => {
  const n = Date.now() % 1000000;
  const title = `Download ${n}`;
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
  const albumId = (await api('admin/gallery/albums', 'POST', { title, year: 2026 })).data.id!;
  const upload = await api(`admin/gallery/albums/${albumId}/photos`, 'POST', {
    file: { name: 'foto.png', data: PNG.buffer.toString('base64') },
  });
  expect(upload.status).toBe(201);
  try {
    // Aus (Vorgabe): keine Knöpfe
    await page.goto(`/app/#/galerie/${albumId}`);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(1);
    await expect(page.getByRole('button', { name: /Album herunterladen/ })).toHaveCount(0);

    // Einschalten unter Einstellungen → Galerie
    await page.goto('/app/#/einstellungen/galerie');
    const toggle = page.getByLabel(/Knöpfe zum Herunterladen zeigen/);
    await expect(toggle).not.toBeChecked();
    await toggle.check();
    await page.locator('#einstellungen-galerie').getByRole('button', { name: 'Speichern' }).click();
    await expect(page.locator('.toast')).toHaveText('Gespeichert');

    await page.goto(`/app/#/galerie/${albumId}`);
    const zipButton = page.getByRole('button', { name: 'Album herunterladen (1 Bild, ZIP)' });
    // Runder Icon-Knopf in der Reihe direkt neben Einreichen: Anzahl nur im Namen und Tooltip, nicht als Text
    await expect(zipButton).toHaveText('');
    await expect(zipButton).toHaveAttribute('title', 'Album herunterladen (1 Bild, ZIP)');
    await expect(page.locator('.gallery-actions .album-download-btn svg')).toBeVisible();
    const row = page.locator('.gallery-actions > button');
    const names = await row.evaluateAll((els) => els.map((el) => el.getAttribute('aria-label')));
    const at = names.indexOf('Album herunterladen (1 Bild, ZIP)');
    // Reihenfolge: Einreichen (nur mit Haken „Einreichen erlauben“), Herunterladen, Album bearbeiten
    expect(names.slice(0, at)).toEqual(
      names.includes('Bilder und Videos in dieses Album einreichen') ? ['Bilder und Videos in dieses Album einreichen'] : [],
    );
    expect(names[at + 1]).toBe('Album bearbeiten');
    await expect(page.getByText(/WLAN/)).toHaveCount(0);
    const [zip] = await Promise.all([page.waitForEvent('download'), zipButton.click()]);
    expect(zip.suggestedFilename()).toBe(`${title} 2026.zip`);
    const bytes = readFileSync((await zip.path())!);
    expect(bytes.subarray(0, 4).toString('latin1')).toBe('PK\x03\x04');
    expect(bytes.includes(Buffer.from('foto.jpg'))).toBe(true);
    await expect(page.locator('.album-download [role=status]')).toHaveText('1 Datei gespeichert.');

    await page.locator('.photo-grid .photo').first().click();
    const [single] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Bild herunterladen' }).click()]);
    expect(single.suggestedFilename()).toBe('foto.jpg');
    const jpeg = readFileSync((await single.path())!);
    expect(jpeg.subarray(0, 2).toString('hex')).toBe('ffd8');
  } finally {
    expect((await api('admin/settings', 'PATCH', { gallery_downloads: '0' })).status).toBe(200);
    expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
  }
});

test('Galerie verwalten: Bilder auswählen, verschieben und löschen, Alben ins andere Jahr setzen und löschen', async ({ page }) => {
  const n = Date.now() % 1000000;
  const from = `Alt ${n}`;
  const to = `Neu ${n}`;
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
  const fromId = (await api('admin/gallery/albums', 'POST', { title: from, year: 2026 })).data.id!;
  const toId = (await api('admin/gallery/albums', 'POST', { title: to, year: 2026 })).data.id!;
  for (const name of ['eins.png', 'zwei.png', 'drei.png']) {
    expect(
      (await api(`admin/gallery/albums/${fromId}/photos`, 'POST', { file: { name, data: PNG.buffer.toString('base64') } })).status,
    ).toBe(201);
  }
  try {
    // Zwei auswählen und ins andere Album verschieben
    await page.goto(`/app/#/galerie/${fromId}`);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(3);
    // Langes Drücken auf ein Bild beginnt das Auswählen, mit diesem Bild; danach genügt Tippen
    await page.getByRole('button', { name: 'Bild 1 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await expect(page.locator('.lightbox')).toHaveCount(0);
    await expect(page.locator('.gallery-select-bar')).toContainText('1 Bild oder Video gewählt');
    // Kein Knopf zum Beenden: Ist nichts mehr gewählt, endet das Auswählen von selbst; Escape (bzw. Zurück) ebenso
    await expect(page.getByRole('button', { name: /^(Auswählen|Fertig)$/ })).toHaveCount(0);
    await page.getByRole('button', { name: 'Bild 1 wählen' }).click();
    await expect(page.locator('.gallery-select-bar')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Bild 1 öffnen' })).toBeVisible();
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.keyboard.press('Escape');
    await expect(page.locator('.gallery-select-bar')).toHaveCount(0);
    await page.getByRole('button', { name: 'Bild 1 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.getByRole('button', { name: 'Bild 2 wählen' }).click();
    await expect(page.locator('.gallery-select-bar')).toContainText('2 Bilder und Videos gewählt');
    // Knöpfe der Leiste nur mit Symbol: Name als aria-label und Tooltip, kein sichtbarer Text
    const moveButton = page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' });
    await expect(moveButton).toHaveText('');
    await expect(moveButton).toHaveAttribute('title', 'Verschieben');
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' }).click();
    const sheet = page.locator('.sheet', { hasText: '2 Bilder und Videos verschieben' });
    // „Zurück“ des Geräts schließt zuerst das Fenster (das Auswählen bleibt), dann das Auswählen, erst dann die Seite.
    const albumUrl = page.url();
    await expect(sheet).toBeVisible();
    await page.goBack();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('.gallery-select-bar')).toContainText('2 Bilder und Videos gewählt');
    expect(page.url()).toBe(albumUrl);
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' }).click();
    // Mit ✕ geschlossen bleibt kein Eintrag übrig: Das nächste „Zurück“ beendet das Auswählen.
    await sheet.getByRole('button', { name: 'Schließen' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    // Die App nimmt den Eintrag des Fensters gleich danach weg (ein Mensch drückt nicht innerhalb von Millisekunden).
    await page.waitForFunction(() => (history.state as { backLayers?: number } | null)?.backLayers === 1);
    await page.goBack();
    await expect(page.locator('.gallery-select-bar')).toHaveCount(0);
    expect(page.url()).toBe(albumUrl);
    await page.getByRole('button', { name: 'Bild 1 öffnen' }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.getByRole('button', { name: 'Bild 2 wählen' }).click();
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Verschieben' }).click();
    await sheet.getByLabel('In das Album').selectOption({ label: to });
    await sheet.getByRole('button', { name: 'Verschieben' }).click();
    await expect(page.locator('.toast')).toHaveText(`2 Bilder und Videos nach „${to}“ verschoben`);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(1);

    // Großansicht: „Zurück“ schließt erst die Rückfrage bzw. das Fenster zum Verschieben, die Großansicht bleibt offen.
    await page.locator('.photo-grid .photo').first().click();
    await page.locator('.lb-count').getByRole('button', { name: 'Verschieben' }).click();
    await expect(page.locator('.sheet', { hasText: '1 Bild oder Video verschieben' })).toBeVisible();
    await page.goBack();
    await expect(page.locator('.sheet')).toHaveCount(0);
    await expect(page.locator('.lightbox')).toHaveCount(1);
    await page.locator('.lb-count').getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.ask-dialog')).toBeVisible();
    await page.goBack();
    await expect(page.locator('.ask-dialog')).toHaveCount(0);
    await expect(page.locator('.lightbox')).toHaveCount(1);
    await expect(page.locator('.photo-grid .photo')).toHaveCount(1);

    // Das letzte in der Großansicht löschen: Das Album ist leer, zurück zur Übersicht
    await page.locator('.lb-count').getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.ask-dialog')).toContainText('1 Bild oder Video löschen?');
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Gelöscht');
    await expect(page).toHaveURL(/#\/galerie$/);
    // Das leere Album ist durch die Übersicht ersetzt: „Zurück“ führt nicht dorthin.
    await page.goBack();
    await expect(page).not.toHaveURL(new RegExp(`#/galerie/${fromId}$`));
    await page.goto('/app/#/galerie');

    // Übersicht: Album wählen, ins Jahr 2025 setzen, dann löschen
    await page.locator('.album-card', { hasText: to }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await expect(page).toHaveURL(/#\/galerie$/);
    await expect(page.locator('.gallery-select-bar')).toContainText('1 Album gewählt');
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Jahr ändern' }).click();
    await askOk(page, '2025');
    await expect(page.locator('.toast')).toHaveText('Album ins Jahr 2025 gesetzt');
    await expect(
      page.locator('section', { has: page.locator('h2', { hasText: '2025' }) }).locator('.album-card', { hasText: to }),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Alben auswählen' })).toHaveCount(0);
    await page.locator('.album-card', { hasText: to }).hover();
    await page.mouse.down();
    await page.waitForTimeout(700);
    await page.mouse.up();
    await page.locator('.gallery-select-bar').getByRole('button', { name: 'Löschen' }).click();
    await expect(page.locator('.ask-dialog')).toContainText(`Album „${to}“ löschen? Dabei werden 2 Bilder und Videos mitgelöscht.`);
    await askOk(page);
    await expect(page.locator('.toast')).toHaveText('Album gelöscht');
    await expect(page.locator('.album-card', { hasText: to })).toHaveCount(0);
  } finally {
    await api(`admin/gallery/albums/${fromId}`, 'DELETE');
    await api(`admin/gallery/albums/${toId}`, 'DELETE');
  }
});

test('Galerie: Link auf ein Bild aus der Großansicht teilen, öffnet das Bild; intern nur nach Anmeldung', async ({ page }) => {
  const title = `Bildlink ${Date.now() % 1000000}`;
  // Teilen-Menü des Geräts nachgestellt: Was die App teilt, landet in window.__shared.
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'share', {
      configurable: true,
      value: async (data: ShareData) => {
        (window as unknown as { __shared: ShareData }).__shared = data;
      },
    });
  });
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
        return { status: res.status, data: (await res.json()) as { id?: number; photos?: { id: number }[] } };
      },
      [path, method, body] as const,
    );
  const albumId = (await api('admin/gallery/albums', 'POST', { title, year: 2026 })).data.id!;
  for (const name of ['a-eins.png', 'b-zwei.png']) {
    expect(
      (await api(`admin/gallery/albums/${albumId}/photos`, 'POST', { file: { name, data: PNG.buffer.toString('base64') } })).status,
    ).toBe(201);
  }
  try {
    const second = (await api(`gallery/${albumId}`, 'GET')).data.photos![1].id;
    await page.goto(`/app/#/galerie/${albumId}`);
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).click();
    const share = page.locator('.lightbox .lb-share');
    await expect(share).toHaveAttribute('title', 'Link zu diesem Bild teilen');
    await expect(share).toHaveAccessibleName('Link zu diesem Bild teilen');
    await share.click();
    const sharedData = () => page.evaluate(() => (window as unknown as { __shared?: ShareData }).__shared ?? null);
    await expect.poll(sharedData).not.toBeNull();
    const shared = (await sharedData())!;
    expect(shared.url).toMatch(new RegExp(`/app/#/galerie/${albumId}/bild/${second}$`));
    expect(shared.title).toContain(title);

    // Der Link öffnet das Bild groß; die Adresse wird die des Albums, Schließen führt ins Album.
    await page.goto('/app/#/galerie');
    await page.goto(shared.url!);
    await expect(page.locator('.lb-count')).toContainText('2 / 2');
    await expect(page).toHaveURL(new RegExp(`#/galerie/${albumId}$`));
    await page.keyboard.press('Escape');
    await expect(page.locator('.lightbox')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Bild 2 öffnen' })).toBeVisible();

    // Intern: Gäste sehen das Bild nicht, nur den Hinweis mit Anmelden
    expect((await api(`gallery/photos/${second}`, 'PATCH', { intern: true })).status).toBe(200);
    page.on('console', (m) => console.log('CONSOLE', m.type(), m.text()));
    page.on('pageerror', (e) => console.log('PAGEERROR', e.message, e.stack));
    await page.context().clearCookies();
    await page.goto('/app/');
    await page.goto(shared.url!);
    await expect(page.locator('.login-first')).toContainText('nur für angemeldete Mitglieder');
    await expect(page.locator('.lightbox')).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#/galerie/${albumId}/bild/${second}$`));
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
  }
});

test('Galerie verwalten: Titelbild eines Albums in der Großansicht wählen und zurück auf automatisch', async ({ page }) => {
  const title = `Titelbild ${Date.now() % 1000000}`;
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
        return { status: res.status, data: (await res.json()) as { id?: number; photos?: { thumb: string }[] } };
      },
      [path, method, body] as const,
    );
  const albumId = (await api('admin/gallery/albums', 'POST', { title, year: 2026 })).data.id!;
  for (const name of ['a-eins.png', 'b-zwei.png']) {
    expect(
      (await api(`admin/gallery/albums/${albumId}/photos`, 'POST', { file: { name, data: PNG.buffer.toString('base64') } })).status,
    ).toBe(201);
  }
  try {
    // Titelbild der Übersicht im Vergleich zu den Bildern des Albums (beide zur selben Zeit abgefragt: Adressen ändern
    // sich, sobald ein Bild aufbereitet ist): 0 = erstes, 1 = zweites
    const coverIndex = async () => {
      const overview = (await api('gallery', 'GET')).data as unknown as { years: { albums: { id: number; cover: string }[] }[] };
      const cover = overview.years.flatMap((y) => y.albums).find((a) => a.id === albumId)?.cover;
      return (await api(`gallery/${albumId}`, 'GET')).data.photos!.findIndex((p) => p.thumb === cover);
    };
    await expect.poll(coverIndex).toBe(0);
    await page.goto('/app/#/galerie');
    await expect(page.locator('.album-card', { hasText: title }).locator('.album-cover img')).toBeVisible();

    await page.goto(`/app/#/galerie/${albumId}`);
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).click();
    const coverButton = page.locator('.lb-count').getByRole('button', { name: 'Als Titelbild des Albums verwenden' });
    await expect(coverButton).toHaveAttribute('title', 'Als Titelbild des Albums verwenden');
    await coverButton.click();
    await expect(page.locator('.toast')).toHaveText('Titelbild gewählt');
    await expect(page.locator('.lb-count')).toContainText('Titelbild');
    await expect(page.locator('.lb-count').getByRole('button', { name: 'Titelbild wieder automatisch wählen' })).toBeVisible();
    await expect.poll(coverIndex).toBe(1);

    // Noch einmal getippt: wieder automatisch
    await page.goto(`/app/#/galerie/${albumId}`);
    await page.getByRole('button', { name: 'Bild 2 öffnen' }).click();
    await page.locator('.lb-count').getByRole('button', { name: 'Titelbild wieder automatisch wählen' }).click();
    await expect(page.locator('.toast')).toHaveText('Titelbild wieder automatisch');
    await expect(page.locator('.lb-count').getByRole('button', { name: 'Als Titelbild des Albums verwenden' })).toBeVisible();
    await expect.poll(coverIndex).toBe(0);
  } finally {
    expect((await api(`admin/gallery/albums/${albumId}`, 'DELETE')).status).toBe(200);
  }
});

test('Galerie: Bilder einreichen, prüfen, freigeben und ablehnen (Issue #286)', async ({ page }) => {
  const n = Date.now() % 1000000;
  const title = `Einreichung ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const albumId = await page.evaluate(async (title) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + 'admin/gallery/albums', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
      body: JSON.stringify({ title, year: 2026 }),
    });
    return ((await res.json()) as { id: number }).id;
  }, title);
  expect(albumId).toBeGreaterThan(0);

  // Einreichen erst erlauben (Einstellungen → Galerie; neue Installationen: aus)
  await page.goto('/app/#/einstellungen/galerie');
  await page.getByLabel(/Einreichen von Bildern und Videos durch Mitglieder erlauben/).check();
  await page.locator('#einstellungen-galerie').getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');

  await page.goto('/app/#/galerie');
  await page.getByRole('button', { name: 'Bilder und Videos einreichen' }).click();
  const form = page.locator('form', { hasText: 'Bilder und Videos einreichen' });
  await form.getByLabel('Album').selectOption({ label: `2026 · ${title}` });
  await form.getByLabel('Bilder oder Videos').setInputFiles([PNG, { ...PNG, name: 'zweites.png' }, WEBM]);
  await expect(form.getByRole('button', { name: 'Einreichen' })).toBeDisabled();
  await form.getByLabel('Ich habe die Rechte an den Bildern und Videos, und die erkennbaren Personen sind einverstanden.').check();
  await form.getByRole('button', { name: 'Einreichen' }).click();
  await expect(page.locator('.toast')).toHaveText('2 Bilder und 1 Video eingereicht');
  const mine = page.locator('.gallery-upload', { hasText: title });
  await expect(mine).toHaveCount(3);
  await expect(mine.first()).toContainText('wartet auf Freigabe');
  // Standbild als Vorschau des Videos
  await expect(mine.filter({ hasText: 'clip.webm' }).getByRole('img', { name: 'Video clip.webm' }).locator('img')).toHaveCount(1);

  // Prüfen: das Video vorher ansehen und ablehnen, ein Bild öffentlich freigeben, eines mit Grund ablehnen
  await page.getByRole('button', { name: '‹ Alle Alben' }).click();
  await page.getByRole('button', { name: 'Einreichungen prüfen' }).click();
  const items = page.locator('.gallery-review-item', { hasText: title });
  await expect(items).toHaveCount(3);
  const clip = items.filter({ hasText: 'clip.webm' }).locator('video');
  await expect(clip).toHaveAttribute('poster', /^data:image\/jpeg;base64,/);
  expect(await clip.evaluate(async (v: HTMLVideoElement) => (await fetch(v.src, { headers: { Range: 'bytes=0-3' } })).status)).toBe(206);
  await items.filter({ hasText: 'clip.webm' }).getByRole('button', { name: 'Ablehnen' }).click();
  await askOk(page, 'Zu dunkel');
  await expect(page.locator('.toast')).toHaveText('Abgelehnt');
  await expect(items).toHaveCount(2);
  await items.filter({ hasText: 'foto.jpg' }).getByRole('button', { name: 'Öffentlich freigeben' }).click();
  await expect(page.locator('.toast')).toHaveText('Freigegeben');
  await items.filter({ hasText: 'zweites.jpg' }).getByRole('button', { name: 'Ablehnen' }).click();
  await askOk(page, 'Unscharf');
  await expect(page.locator('.toast')).toHaveText('Abgelehnt');
  await expect(items).toHaveCount(0);
  await expect(page.locator('.gallery-upload', { hasText: title })).toHaveCount(1);

  // Nachträglich intern stellen: Haken unter „Zuletzt freigegeben“, bleibt nach dem Neuladen gesetzt
  const intern = page
    .locator('.gallery-upload', { hasText: title })
    .getByRole('checkbox', { name: 'foto.jpg nur für Mitglieder (intern)' });
  await expect(intern).not.toBeChecked();
  await intern.check();
  await expect(page.locator('.toast')).toHaveText('Jetzt nur für Mitglieder');
  await page.reload();
  await expect(
    page.locator('.gallery-upload', { hasText: title }).getByRole('checkbox', { name: 'foto.jpg nur für Mitglieder (intern)' }),
  ).toBeChecked();

  await page.goto('/app/#/galerie/einreichen');
  await expect(page.locator('.gallery-upload', { hasText: 'zweites.jpg' })).toContainText('nicht freigegeben: Unscharf');
  await expect(page.locator('.gallery-upload', { hasText: 'foto.jpg' }).filter({ hasText: title })).toContainText('freigegeben');

  // Aus dem Album heraus einreichen: das Album ist schon gewählt, „‹ Zum Album“ führt zurück
  await page.goto(`/app/#/galerie/${albumId}`);
  await page.getByRole('button', { name: 'Bilder und Videos in dieses Album einreichen' }).click();
  await expect(page).toHaveURL(new RegExp(`#/galerie/einreichen/${albumId}$`));
  await expect(page.locator('form', { hasText: 'Bilder und Videos einreichen' }).getByLabel('Album')).toHaveValue(String(albumId));
  await page.getByRole('button', { name: '‹ Zum Album' }).click();
  await expect(page).toHaveURL(new RegExp(`#/galerie/${albumId}$`));

  // Ausgeschaltet: kein Knopf mehr, das Formular sagt es; eigene Einreichungen bleiben sichtbar
  await page.goto('/app/#/einstellungen/galerie');
  await page.getByLabel(/Einreichen von Bildern und Videos durch Mitglieder erlauben/).uncheck();
  await page.locator('#einstellungen-galerie').getByRole('button', { name: 'Speichern' }).click();
  await expect(page.locator('.toast')).toHaveText('Gespeichert');
  await page.goto('/app/#/galerie');
  await expect(page.getByRole('button', { name: 'Einreichungen prüfen' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Bilder und Videos einreichen' })).toHaveCount(0);
  await page.goto(`/app/#/galerie/${albumId}`);
  await expect(page.getByRole('heading', { name: new RegExp(title) })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Bilder und Videos in dieses Album einreichen' })).toHaveCount(0);
  await page.goto('/app/#/galerie/einreichen');
  await expect(page.getByText('Das Einreichen ist zurzeit ausgeschaltet.')).toBeVisible();
  await expect(page.locator('.gallery-upload', { hasText: 'zweites.jpg' })).toContainText('nicht freigegeben: Unscharf');

  // Aufräumen: das Album mit dem freigegebenen Bild löschen
  const status = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    return (
      await fetch(cfg.apiBase + `admin/gallery/albums/${id}`, {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: { [cfg.csrf.header]: cfg.csrf.token },
      })
    ).status;
  }, albumId);
  expect(status).toBe(200);
});

test('Galerie: Bilder und Videos über das Teilen-Menü an die App schicken (share_target)', async ({ page }) => {
  test.setTimeout(150_000);
  const n = Date.now() % 1000000;
  const title = `Geteilt ${n}`;
  await login(page, 'admin', ADMIN_PASSWORD);
  const albumId = await page.evaluate(async (title) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const headers = { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token };
    await fetch(cfg.apiBase + 'admin/settings', {
      method: 'PATCH',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({ gallery_submissions: '1' }),
    });
    const res = await fetch(cfg.apiBase + 'admin/gallery/albums', {
      method: 'POST',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({ title, year: 2026 }),
    });
    return ((await res.json()) as { id: number }).id;
  }, title);
  expect(albumId).toBeGreaterThan(0);

  // Das Manifest meldet die App als Ziel für Bilder und Videos; die Adresse liegt im Bereich des Service Workers.
  const share = await page.evaluate(async () => {
    const href = document.querySelector<HTMLLinkElement>('link[rel="manifest"]')!.href;
    return (
      (await (await fetch(href)).json()) as {
        share_target: { action: string; method: string; enctype: string; params: { files: { name: string; accept: string[] }[] } };
      }
    ).share_target;
  });
  expect(share.method).toBe('POST');
  expect(share.enctype).toBe('multipart/form-data');
  expect(share.params.files[0].accept).toEqual(expect.arrayContaining(['image/jpeg', 'video/mp4', '.webm']));
  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  const scope = await page.evaluate(async () => (await navigator.serviceWorker.ready).scope);
  expect(share.action.startsWith(scope)).toBe(true);

  // Teilen nachstellen, wie es Android tut: Formular per POST an die Adresse aus dem Manifest.
  const shareFiles = (files: { name: string; type: string; b64: string }[]) =>
    page.evaluate(
      ({ action, field, files }) => {
        const list = new DataTransfer();
        for (const f of files) list.items.add(new File([Uint8Array.from(atob(f.b64), (c) => c.charCodeAt(0))], f.name, { type: f.type }));
        const form = document.createElement('form');
        form.method = 'POST';
        form.enctype = 'multipart/form-data';
        form.action = action;
        const input = document.createElement('input');
        input.type = 'file';
        input.name = field;
        input.multiple = true;
        input.files = list.files;
        form.append(input);
        document.body.append(form);
        form.submit();
      },
      { action: share.action, field: share.params.files[0].name, files },
    );
  const png = { name: 'bild', type: 'image/png', b64: PNG.buffer.toString('base64') };

  // Ein Bild ohne Endung (bekommt sie vom Typ), ein Video und eine Datei, die die Galerie nicht annimmt. Wer die Galerie
  // verwaltet, landet beim direkten Hochladen und kann von dort zum Einreichen wechseln.
  await shareFiles([
    png,
    { name: 'clip.webm', type: 'video/webm', b64: WEBM.buffer.toString('base64') },
    { name: 'notiz.txt', type: 'text/plain', b64: Buffer.from('text').toString('base64') },
  ]);
  await expect(page).toHaveURL(/#\/galerie\/geteilt$/);
  expect(page.url()).not.toContain('kompanie-teilen');
  const direct = page.locator('form', { hasText: 'Geteilte Bilder und Videos hochladen' });
  await expect(direct.getByRole('status')).toHaveText(
    '1 Bild und 1 Video aus dem Teilen. Sie kommen ohne Prüfung direkt ins Album. 1 geteilte Datei hat ein Format, das die Galerie nicht annimmt.',
  );
  await direct.getByRole('button', { name: 'Stattdessen zur Prüfung einreichen' }).click();
  await expect(page).toHaveURL(/#\/galerie\/einreichen$/);
  expect(page.url()).not.toContain('kompanie-teilen');
  const form = page.locator('form', { hasText: 'Bilder und Videos einreichen' });
  await expect(form.getByRole('status')).toHaveText(
    '1 Bild und 1 Video aus dem Teilen übernommen. Wähle das Album und reiche sie ein. 1 geteilte Datei hat ein Format, das die Galerie nicht annimmt.',
  );
  await expect(form.locator('.file-input-name')).toHaveText('2 Dateien ausgewählt');
  await form.getByLabel('Album').selectOption({ label: `2026 · ${title}` });
  await form.getByLabel('Ich habe die Rechte an den Bildern und Videos, und die erkennbaren Personen sind einverstanden.').check();
  await form.getByRole('button', { name: 'Einreichen' }).click();
  await expect(page.locator('.toast')).toHaveText('1 Bild und 1 Video eingereicht');
  const mine = page.locator('.gallery-upload', { hasText: title });
  await expect(mine).toHaveCount(2);
  await expect(mine.filter({ hasText: 'bild.jpg' })).toHaveCount(1); // als JPG gespeichert
  await expect(form.getByRole('status')).toHaveCount(0);
  // Eingereicht: Beim nächsten Öffnen ist nichts mehr vorausgewählt.
  await page.reload();
  await expect(form.locator('.file-input-name')).toHaveText('Keine Dateien ausgewählt');
  expect(await page.evaluate(() => caches.has('kompanie-geteilt-v1'))).toBe(false);

  // Direkt ins Album hochladen (ohne Prüfung), danach öffnet sich das Album
  await shareFiles([png]);
  await expect(page).toHaveURL(/#\/galerie\/geteilt$/);
  await expect(direct.getByRole('status')).toHaveText('1 Bild aus dem Teilen. Sie kommen ohne Prüfung direkt ins Album.');
  await expect(direct.getByRole('button', { name: 'Hochladen' })).toBeDisabled();
  await direct.getByLabel('Album').selectOption({ label: `2026 · ${title}` });
  await direct.getByRole('button', { name: 'Hochladen' }).click();
  // Der Service Worker steuert die Seite: Mit Background Fetch lädt Chromium selbst hoch, die App geht zur Übersicht.
  // Die Meldung „hochgeladen“ kommt vom Service Worker; Chromium schickt ihm das Ende hier erst nach etwa 30 Sekunden.
  await expect(page.locator('.toast')).toHaveText(/^Lädt im Hintergrund hoch/);
  await expect(page).toHaveURL(/#\/galerie$/);
  await expect(page.locator('.toast')).toHaveText('1 Bild hochgeladen', { timeout: 60000 });
  expect(await page.evaluate(() => caches.has('kompanie-geteilt-v1'))).toBe(false);
  const uploads = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const res = await fetch(cfg.apiBase + `admin/gallery/albums/${id}`, {
      credentials: 'same-origin',
      headers: { [cfg.csrf.header]: cfg.csrf.token },
    });
    return ((await res.json()) as { uploads: { name: string; intern: boolean }[] }).uploads;
  }, albumId);
  expect(uploads.map((u) => [u.name, u.intern])).toEqual([['bild.jpg', false]]);

  const status = await page.evaluate(async (id) => {
    const cfg = window.KOMPANIE_CONFIG!;
    const headers = { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token };
    await fetch(cfg.apiBase + 'admin/settings', {
      method: 'PATCH',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({ gallery_submissions: '0' }),
    });
    return (await fetch(cfg.apiBase + `admin/gallery/albums/${id}`, { method: 'DELETE', credentials: 'same-origin', headers })).status;
  }, albumId);
  expect(status).toBe(200);
});
