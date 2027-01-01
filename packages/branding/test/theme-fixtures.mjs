// Schreibt theme-fixtures.json neu (nach einer gewollten Änderung an theme.mjs/color.mjs): node test/theme-fixtures.mjs
// Dieselbe Datei prüft die Fassung in PHP (packages/core/tests/ThemeTest.php), damit beide gleich rechnen.
import { writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { deriveTheme } from '../theme.mjs';

const primaries = [
  '#000000',
  '#ffffff',
  '#ffe600',
  '#00ff00',
  '#2e6b3f',
  '#888888',
  '#ff0000',
  '#00a0e0',
  '#ff8800',
  '#8b0000',
  '#4b0082',
  '#c0ffee',
  '#777777',
  '#123456',
];
const cases = [
  ...primaries.map((primary) => ({ primary })),
  { primary: '#8b0000', accent: '#000080' },
  { primary: '#2e6b3f', accent: '#d9a441' },
  { primary: '#2e6b3f', background: '#c8c8c8' },
  { primary: '#355c7d', accent: '#f8b195', background: '#e8e0d0' },
  { primary: '#2e6b3f', background: '#222222' },
  // Eigene Farben für die dunkle Darstellung
  { primary: '#2e6b3f', dark: { primary: '#1F4D2E', accent: '#e0b050', background: '#0d1210', card: '#18211c', text: '#f0f0ea' } },
  { primary: '#2e6b3f', dark: { primary: '#ffe600', accent: '#000080', background: '#000000', card: '#6b6b6b', text: '#ffffff' } },
  { primary: '#2e6b3f', dark: { primary: '#888888', accent: '#888888', background: '#ffffff', card: '#101010', text: '#222222' } },
  { primary: '#2e6b3f', dark: { primary: '#101010', accent: '#ff0000', background: '#101010', card: '#1c1c1c', text: '#444444' } },
];
export const fixtures = cases.map((colors) => {
  const { light, dark, errors } = deriveTheme(colors);
  return { colors, light, dark, errors: errors.length };
});
const file = fileURLToPath(new URL('./theme-fixtures.json', import.meta.url));
if (process.argv[1] === fileURLToPath(import.meta.url)) writeFileSync(file, JSON.stringify(fixtures, null, 2) + '\n');
