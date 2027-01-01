import { defineConfig, devices } from '@playwright/test';
import { testDateien } from './e2e/teile';

// E2E-Tests gegen eine laufende Test-Instanz (scripts/setup-test-wp.sh).
// Erwartet die Testbenutzer verwalter, mitglied1, mitglied2 (Passwort test1234) und admin/admin.
export default defineConfig({
  testDir: './e2e',
  // Bildschirmfotos nur auf Wunsch (scripts/screenshots.sh, scripts/handbuch-bilder.sh), sonst die Funktionstests.
  // neutral.spec.ts: Ersteinrichtung des gemeinsamen Pakets, eigene Installation (scripts/e2e-neutral.sh).
  testMatch: process.env.KOMPANIE_E2E_NEUTRAL
    ? 'neutral.spec.ts'
    : process.env.KOMPANIE_HANDBUCH_BILDER
      ? 'handbuch-bilder.spec.ts'
      : process.env.KOMPANIE_SCREENSHOTS
        ? 'screenshots.spec.ts'
        : testDateien(process.env.KOMPANIE_E2E_TEIL),
  // Die Dateien in e2e/app/ laufen in der Reihenfolge ihrer Nummern, und spätere bauen auf Daten der früheren auf (z. B.
  // Einrichtung, angelegte Konten; was zusammengehört, steht in e2e/teile.ts). Nach dem ersten Fehler wären die übrigen
  // Ergebnisse deshalb wertlos.
  maxFailures: process.env.KOMPANIE_HANDBUCH_BILDER || process.env.KOMPANIE_SCREENSHOTS ? 0 : 1,
  globalSetup: './e2e/global-setup.ts',
  workers: 1,
  timeout: 60_000,
  use: {
    baseURL: process.env.KOMPANIE_BASE_URL ?? 'http://localhost:8888',
    ...devices['iPhone 13'],
    browserName: 'chromium',
    // Voller Chromium im neuen Headless-Modus statt der abgespeckten Headless-Shell: Nur er zeigt Benachrichtigungen
    // des Service Workers an (E2E-Test „Benachrichtigungen“).
    channel: process.env.PW_CHROMIUM_PATH ? undefined : 'chromium',
    launchOptions: process.env.PW_CHROMIUM_PATH ? { executablePath: process.env.PW_CHROMIUM_PATH } : {},
    locale: 'de-DE',
    timezoneId: 'Europe/Berlin',
    // Bei einem Fehlschlag Ablauf mit Netzwerk und DOM behalten (CI lädt test-results/ hoch), Issue #68.
    trace: 'retain-on-failure',
  },
});
