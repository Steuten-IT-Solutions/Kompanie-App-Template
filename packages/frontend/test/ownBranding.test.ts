// Eigene Angaben der Installation (Einstellungen → Aussehen) über denen aus dem Paket, und die Maße der App-Symbole.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fitInside, svgSize, visibleBox } from '../src/brandIcons.ts';
import { ownBranding, type OwnBranding } from '../src/brandLocale.ts';

const brand = () => ({
  name: 'Musterverein',
  shortName: 'MV',
  description: 'Die App des Mustervereins',
  greeting: 'Moin, {name}',
  guestWelcome: 'Willkommen',
  themeColor: '#2e6b3f',
  labels: { roles: {}, sections: {}, rank: 'Dienstgrad' },
  translations: { en: { greeting: 'Hi, {name}', guestWelcome: 'Welcome', description: 'The app', labels: { rank: 'Rank' } } },
});
const own = (extra: Partial<OwnBranding> = {}): OwnBranding => ({
  name: 'Neu',
  short_name: 'N',
  description: 'Die App des Mustervereins',
  greeting: null,
  guest_welcome: null,
  translations: [],
  theme_color: '#aa2244',
  logo: null,
  logo_small: null,
  ...extra,
});

test('ohne eigene Angaben bleibt alles wie im Paket', () => {
  const b = brand();
  ownBranding(b, { branding: null });
  ownBranding(b, undefined);
  assert.deepEqual(b, brand());
});

test('eigener Name und eigene Farbe, Texte und Übersetzungen aus dem Paket bleiben', () => {
  const b = brand();
  ownBranding(b, { branding: own() });
  assert.deepEqual([b.name, b.shortName, b.themeColor, b.greeting], ['Neu', 'N', '#aa2244', 'Moin, {name}']);
  assert.deepEqual(b.translations, brand().translations);
});

test('eigene Begrüßung: Die Übersetzung aus dem Paket gilt nicht mehr, die eigene schon', () => {
  const b = brand();
  ownBranding(b, { branding: own({ greeting: 'Servus, {name}' }) });
  assert.equal(b.greeting, 'Servus, {name}');
  assert.equal(b.translations.en.greeting, undefined);
  assert.equal(b.translations.en.guestWelcome, 'Welcome');
  const c = brand();
  ownBranding(c, { branding: own({ greeting: 'Servus, {name}', translations: { en: { greeting: 'Howdy, {name}' } } }) });
  assert.equal(c.translations.en.greeting, 'Howdy, {name}');
  assert.deepEqual(c.translations.en.labels, { rank: 'Rank' });
});

test('Größen: einpassen, SVG ohne feste Größe, durchsichtiger Rand', () => {
  assert.deepEqual(fitInside(1000, 500, 512, 512), [512, 256]);
  assert.deepEqual(fitInside(100, 50, 512, 512), [100, 50], 'nie vergrößern');
  assert.deepEqual(svgSize('0 0 24 12', null, null), [1024, 512]);
  assert.deepEqual(svgSize(null, '30px', '60'), [512, 1024]);
  assert.deepEqual(svgSize(null, '100%', null), [1024, 1024]);
  const px = new Uint8ClampedArray(4 * 4 * 4);
  px[(1 * 4 + 2) * 4 + 3] = 255;
  px[(2 * 4 + 3) * 4 + 3] = 255;
  assert.deepEqual(visibleBox(px, 4, 4), [2, 1, 2, 2]);
  assert.equal(visibleBox(new Uint8ClampedArray(16), 2, 2), null);
});
