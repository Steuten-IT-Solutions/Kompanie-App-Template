import { readFileSync } from 'node:fs';
import { devices, expect } from '@playwright/test';
import { test, ADMIN_PASSWORD, login, shot, lightboxSwipe } from './helpers';

test.describe.configure({ mode: 'serial' });

test('Galerie: Gäste sehen öffentliche Bilder, Mitglieder zusätzlich interne', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/#/galerie');
  await expect(page.locator('.album-card', { hasText: 'Sommerfest' })).toBeVisible();
  await expect(page.locator('.album-card', { hasText: 'Vereinsabend' })).toHaveCount(0);
  await page.locator('.album-card', { hasText: 'Sommerfest' }).click();
  await expect(page.locator('.photo')).toHaveCount(2);
  await expect(page.locator('.photo[data-intern]')).toHaveCount(0);
  await page.locator('.photo').first().click();
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  // Wischen: Das Bild folgt dem Finger, daneben steht schon das nächste; zu kurz gezogen schnappt es zurück.
  const lb = await lightboxSwipe(page, -30, true);
  await expect(page.locator('.lb-peek-next img')).toBeVisible();
  // Touch-Bewegungen kommen erst mit dem nächsten Bild an, daher warten statt sofort lesen.
  await expect.poll(() => page.locator('.lb-track').evaluate((el) => el.style.transform)).toBe('translateX(-30px)');
  await lb.release();
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  await lightboxSwipe(page, -200);
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  expect(await page.locator('.lb-track').evaluate((el) => el.style.transform)).toBe('');
  await lightboxSwipe(page, 200);
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  // Zwei Finger auseinander: vergrößert; vergrößert verschiebt ein Finger das Bild statt zu blättern.
  const touch = (type: string, points: [number, number][]) =>
    page.locator('.lightbox').evaluate(
      (el, [type, points]) => {
        const touches = (points as [number, number][]).map(
          ([x, y], id) => new Touch({ identifier: id, target: el, clientX: x, clientY: y }),
        );
        el.dispatchEvent(
          new TouchEvent(type as string, {
            bubbles: true,
            touches: type === 'touchend' ? [] : touches,
            changedTouches: touches,
          }),
        );
      },
      [type, points] as const,
    );
  await touch('touchstart', [
    [150, 300],
    [200, 300],
  ]);
  await touch('touchmove', [
    [100, 300],
    [250, 300],
  ]);
  await touch('touchend', [
    [100, 300],
    [250, 300],
  ]);
  await expect(page.locator('.lb-track > img')).toHaveClass(/zoomed/);
  await touch('touchstart', [[200, 300]]);
  await touch('touchmove', [[100, 300]]);
  await touch('touchend', [[100, 300]]);
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  // Auch ein echter Finger (mit Pointer-Ereignissen) blättert vergrößert nicht.
  await lightboxSwipe(page, -200);
  await expect(page.locator('.lb-count')).toHaveText('2 / 2');
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  await page.keyboard.press('ArrowLeft');
  await expect(page.locator('.lb-track > img')).not.toHaveClass(/zoomed/);
  await expect(page.locator('.lb-count')).toHaveText('1 / 2');
  await page.keyboard.press('ArrowRight');
  await shot(page, '15-galerie-lightbox');
  await page.keyboard.press('Escape');
  await expect(page.locator('.lightbox')).toHaveCount(0);

  await login(page, 'mitglied1');
  await page.getByRole('button', { name: 'Galerie' }).click();
  await expect(page.locator('.album-card', { hasText: 'Vereinsabend' })).toBeVisible();
  await expect(page.locator('.album-card .img-loading')).toHaveCount(0);
  await shot(page, '16-galerie-alben');
  await page.locator('.album-card', { hasText: 'Sommerfest' }).click();
  await expect(page.locator('.photo')).toHaveCount(3);
  await expect(page.locator('.photo[data-intern]')).toHaveCount(1);
  // Geladen: keine Ladeschnecke mehr, weder im Raster noch in der Übersicht oder der Großansicht.
  await expect(page.locator('.photo .img-loading')).toHaveCount(0);
  await page.locator('.photo[data-intern]').click();
  await expect(page.locator('.lb-track > img')).toBeVisible();
  await expect(page.locator('.lightbox .img-loading')).toHaveCount(0);
  await page.keyboard.press('Escape');
  const internSrc = await page.locator('.photo[data-intern] img').getAttribute('src');
  expect(internSrc).toContain('/app/foto/');
  const asMember = await page.request.get(internSrc!);
  expect(asMember.status()).toBe(200);
  expect(asMember.headers()['content-type']).toBe('image/jpeg');
  await shot(page, '17-galerie-album');

  await page.context().clearCookies();
  const asGuest = await page.request.get(internSrc!);
  expect(asGuest.status()).toBe(401);
});

test('Galerie: Zurück führt an die Stelle der Übersicht, Schließen der Großansicht zum zuletzt gezeigten Bild', async ({ page }) => {
  await login(page, 'mitglied1');
  // Niedrig, damit die Übersicht mit drei Alben scrollt.
  await page.setViewportSize({ width: 390, height: 260 });
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  const card = page.locator('.album-card', { hasText: 'Vereinsabend' });
  await expect(card).toBeVisible();
  const scrollY = () => page.evaluate(() => window.scrollY);
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  const bottom = await scrollY();
  expect(bottom).toBeGreaterThan(50);
  const near = (y: number) => async () => Math.abs((await scrollY()) - y) < 2;

  // Zurück im Browser
  await card.click();
  await expect(page.locator('.photo')).toHaveCount(1);
  await page.goBack();
  await expect(card).toBeVisible();
  await expect.poll(near(bottom)).toBe(true);

  // „‹ Alle Alben“
  await card.click();
  await expect(page.locator('.photo')).toHaveCount(1);
  expect(await scrollY()).toBe(0);
  await page.getByRole('button', { name: '‹ Alle Alben' }).click();
  await expect(card).toBeVisible();
  await expect.poll(near(bottom)).toBe(true);

  // Neu über die Tableiste geöffnet beginnt die Übersicht oben.
  await page.locator('.tabbar').getByRole('button', { name: 'Termine', exact: true }).click();
  await page.locator('.tabbar').getByRole('button', { name: 'Galerie' }).click();
  await expect(card).toBeVisible();
  expect(await scrollY()).toBe(0);

  // In der Großansicht weitergeblättert: Nach dem Schließen hat das zuletzt gezeigte Bild den Fokus.
  await page.locator('.album-card', { hasText: 'Sommerfest' }).click();
  await expect(page.locator('.photo')).toHaveCount(3);
  await page.locator('.photo').first().click();
  await page.keyboard.press('ArrowRight');
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('.lb-count')).toHaveText(/^3 \/ 3/);
  await page.keyboard.press('Escape');
  await expect(page.locator('.lightbox')).toHaveCount(0);
  await expect(page.locator('.photo').nth(2)).toBeFocused();
  await expect(page.locator('.photo').nth(2)).toBeInViewport();

  // Zurück bei offener Großansicht schließt nur sie, das Album bleibt.
  const albumUrl = page.url();
  await page.locator('.photo').nth(1).click();
  await expect(page.locator('.lb-count')).toHaveText('2 / 3');
  await page.goBack();
  await expect(page.locator('.lightbox')).toHaveCount(0);
  await expect(page.locator('.photo')).toHaveCount(3);
  expect(page.url()).toBe(albumUrl);
  await expect(page.locator('.photo').nth(1)).toBeFocused();
  // Nach dem Schließen (oben mit Escape, hier mit Zurück) bleibt kein Eintrag übrig: Zurück führt zur Übersicht.
  await page.goBack();
  await expect(page.locator('.album-card', { hasText: 'Sommerfest' })).toBeVisible();
  await page.setViewportSize(devices['iPhone 13'].viewport);
});

test('Galerie: Video mit ▶ im Album, spielt in der Großansicht aus Drive (Range)', async ({ page }) => {
  await page.context().clearCookies();
  await page.goto('/app/#/galerie');
  const card = page.locator('.album-card', { hasText: 'Umzug' });
  await expect(card).toContainText('1 Bild · 1 Video');
  await card.click();
  await expect(page.locator('.photo')).toHaveCount(2);
  const tile = page.locator('.photo-video');
  await expect(tile).toHaveCount(1);
  await expect(tile.locator('.photo-play')).toBeVisible();
  await expect(tile.locator('.photo-duration')).toHaveText('0:02');
  // Der Browser fragt das Video mit Range ab; die App reicht den Ausschnitt aus Drive durch.
  const videoResponse = page.waitForResponse((r) => /\/foto\/\d+\/video/.test(r.url()));
  await tile.click();
  const video = page.locator('.lightbox video');
  await expect(video).toHaveAttribute('src', /\/foto\/\d+\/video/);
  const res = await videoResponse;
  expect(res.status()).toBe(206);
  expect(res.headers()['content-type']).toBe('video/webm');
  expect(res.headers()['content-range']).toMatch(/^bytes 0-\d+\/\d+$/);
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.readyState)).toBeGreaterThanOrEqual(1);
  expect(await video.evaluate((v: HTMLVideoElement) => Math.round(v.duration))).toBe(2);
  // Tippen auf das Bild des Videos spielt ab und hält an.
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(false);
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(true);
  // In der Leiste unten bedient Wischen den Player, auf dem Video blättert es (wie bei Bildern, mit dem Bild daneben).
  // Das Testvideo ist klein (160 × 90): kurze Wege, die auf dem Video bleiben.
  const box = (await video.boundingBox())!;
  const mid = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
  await lightboxSwipe(page, -120, false, { x: mid.x, y: box.y + box.height - 8 });
  await expect(page.locator('.lb-peek')).toHaveCount(0);
  await expect(video).toHaveCount(1);
  const drag = await lightboxSwipe(page, -30, true, mid);
  await expect(page.locator('.lb-peek-next img')).toBeVisible();
  await drag.release();
  await lightboxSwipe(page, -120, false, mid);
  await expect(page.locator('.lightbox video')).toHaveCount(0);
  await expect(page.locator('.lb-track > img')).toBeVisible();
  // Zurück zum Video und mit der Pfeiltaste wieder zum Bild
  await lightboxSwipe(page, 200);
  await expect(page.locator('.lightbox video')).toHaveCount(1);
  // Nach dem Wischen startet schon das erste Tippen das Video (gemeldet: erst das zweite, weil der Browser dafür kein
  // click liefert).
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(false);
  await page.locator('.lb-video-hit').tap();
  await expect.poll(() => video.evaluate((v: HTMLVideoElement) => v.paused)).toBe(true);
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('.lightbox video')).toHaveCount(0);
  await expect(page.locator('.lb-track > img')).toBeVisible();
  await page.keyboard.press('Escape');
});

test('Galerie: Videos lassen sich herunterladen, einzeln und im ZIP des Albums', async ({ page }) => {
  await login(page, 'admin', ADMIN_PASSWORD);
  const patch = (value: '0' | '1') =>
    page.evaluate(async (value) => {
      const cfg = window.KOMPANIE_CONFIG!;
      const res = await fetch(cfg.apiBase + 'admin/settings', {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', [cfg.csrf.header]: cfg.csrf.token },
        body: JSON.stringify({ gallery_downloads: value }),
      });
      return res.status;
    }, value);
  expect(await patch('1')).toBe(200);
  try {
    // Als Gast wie im Test oben (Umzug: ein Bild und ein Video)
    await page.context().clearCookies();
    await page.goto('/app/');
    await expect(page.locator('.topbar').getByRole('button', { name: 'Login' })).toBeVisible();
    await page.goto('/app/#/galerie');
    await page.locator('.album-card', { hasText: 'Umzug' }).click();
    await expect(page.locator('.photo')).toHaveCount(2);
    const size = readFileSync(new URL('../../../../tests/fixtures/galerie-video.webm', import.meta.url)).length;

    const zipButton = page.getByRole('button', { name: /^Album herunterladen \(1 Bild · 1 Video, ZIP\)$/ });
    const [zip] = await Promise.all([page.waitForEvent('download'), zipButton.click()]);
    const bytes = readFileSync((await zip.path())!);
    expect(bytes.includes(Buffer.from('umzug.webm'))).toBe(true);
    expect(bytes.length).toBeGreaterThan(size);
    await expect(page.locator('.album-download [role=status]')).toHaveText('2 Dateien gespeichert.');

    await page.locator('.photo-video').click();
    const [single] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Video herunterladen' }).click()]);
    expect(single.suggestedFilename()).toBe('umzug.webm');
    expect(readFileSync((await single.path())!).length).toBe(size);
    await page.keyboard.press('Escape');
  } finally {
    await login(page, 'admin', ADMIN_PASSWORD);
    expect(await patch('0')).toBe(200);
  }
});
