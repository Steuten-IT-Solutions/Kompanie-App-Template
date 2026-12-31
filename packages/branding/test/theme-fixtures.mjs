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
];
export const fixtures = cases.map((colors) => {
  const { light, dark, errors } = deriveTheme(colors);
  return { colors, light, dark, errors: errors.length };
});
const file = fileURLToPath(new URL('./theme-fixtures.json', import.meta.url));
if (process.argv[1] === fileURLToPath(import.meta.url)) writeFileSync(file, JSON.stringify(fixtures, null, 2) + '\n');
