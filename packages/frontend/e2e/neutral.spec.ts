import { expect } from '@playwright/test';
import { appReady, shot, test } from './app/helpers';

// Gemeinsames Paket ohne Angaben einer Kompanie (ADR 0012), frisch eingerichtet von scripts/e2e-neutral.sh.
test('Ersteinrichtung: Sprache, Name, Logo und Farben gelten danach überall', async ({ page, context, request }) => {
  await page.goto('/#/anmelden');
  await expect(page).toHaveTitle(/Kompanie-App/);
  await page.getByLabel('Benutzername').fill('admin');
  await page.getByLabel('Passwort').fill('geheim-12345');
  await page.locator('form.login').getByRole('button', { name: 'Anmelden' }).click();

  await page.getByRole('button', { name: 'Einrichtung starten' }).click();

  // 1. Sprache: Text in der gewählten Sprache, danach die ganze App
  await expect(page.locator('.setup-steps')).toContainText('Schritt 1 von');
  await expect(page.getByRole('heading', { name: 'Willkommen!' })).toBeVisible();
  await shot(page, 'neutral-1-sprache');
  await page.getByRole('button', { name: 'English' }).click();
  await expect(page.getByRole('heading', { name: 'Welcome!' })).toBeVisible();
  await page.getByRole('button', { name: 'Continue' }).click();

  // 2. Name und Farben; ohne Logo entsteht eines aus den Anfangsbuchstaben
  await expect(page.locator('.setup-steps')).toContainText('Step 2 of');
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  await shot(page, 'neutral-2-aussehen');
  await page.locator('form').getByRole('textbox').nth(0).fill('Rifle Company Sampletown');
  await page.locator('form').getByRole('textbox').nth(1).fill('Rifles');
  await page.locator('input[type=color]').first().fill('#7a1f3d');
  await shot(page, 'neutral-3-aussehen');
  await page.getByRole('button', { name: 'Continue' }).click();

  // 3. Bereiche, wie bisher; die Seite trägt schon den Namen
  await expect(page.locator('.setup-steps')).toContainText('Step 3 of');
  await expect(page).toHaveTitle(/Rifle Company Sampletown/);
  await page.locator('.feature-toggle input[type=checkbox]').first().check();
  await shot(page, 'neutral-4-bereiche');
  await page.getByRole('button', { name: 'Continue' }).click();
  await expect(page.locator('.setup-steps')).toContainText('Step 4 of');

  // Was Gäste bekommen: Seite, Manifest und Symbole ohne Rest aus dem Paket
  const html = await (await request.get('/')).text();
  expect(html).toContain('<html lang="en">');
  expect(html).toContain('<title>Rifle Company Sampletown</title>');
  expect(html).toContain('<meta name="theme-color" content="#7a1f3d"');
  expect(html).toContain('<meta name="apple-mobile-web-app-title" content="Rifles"');
  const icon = /<link rel="apple-touch-icon"[^>]*href="([^"]+)"/.exec(html)![1];
  expect(icon).toContain('marke/apple-touch-icon');
  expect((await request.get(icon)).headers()['content-type']).toBe('image/png');
  const manifestUrl = /<link rel="manifest"[^>]*href="([^"]+)"/.exec(html)![1];
  const manifest = await (await request.get(manifestUrl)).json();
  expect(manifest).toMatchObject({ name: 'Rifle Company Sampletown', short_name: 'Rifles', theme_color: '#7a1f3d', lang: 'en' });
  expect(manifest.icons.every((i: { src: string }) => i.src.includes('marke/'))).toBe(true);
  expect(html + JSON.stringify(manifest)).not.toContain('Kompanie-App');

  // Ohne Netz ebenso
  await page.goto('/#/installieren');
  await page.reload();
  await appReady(page);
  await page.reload();
  await context.setOffline(true);
  await page.reload();
  await expect(page).toHaveTitle(/Rifle Company Sampletown/);
  await expect(page.locator('.topbar')).toBeVisible();
  await context.setOffline(false);
});
