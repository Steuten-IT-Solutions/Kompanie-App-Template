// Eigene Angaben der Installation (Einstellungen → Aussehen) über denen aus dem Paket, und die Maße der App-Symbole.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fitInside, sizedSvg, svgSize, visibleBox } from '../src/brandIcons.ts';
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

test('Logo als SVG: Größe steht danach im öffnenden <svg>, der Rest bleibt', () => {
  assert.equal(sizedSvg('<svg viewBox="0 0 30 40"><path/></svg>'), '<svg width="768" height="1024" viewBox="0 0 30 40"><path/></svg>');
  // ohne viewBox aus width/height, auch mit einfachen Anführungszeichen; stroke-width bleibt
  assert.equal(
    sizedSvg(`<svg width='200px' height = "100" stroke-width="3"><g width="5"/></svg>`),
    '<svg width="1024" height="512" viewBox="0 0 200 100" stroke-width="3"><g width="5"/></svg>',
  );
  assert.equal(sizedSvg('<svg/>'), '<svg width="1024" height="1024"/>');
  assert.equal(
    sizedSvg('<s:svg xmlns:s="x" viewBox="0 0 1 1"></s:svg>'),
    '<s:svg width="1024" height="1024" xmlns:s="x" viewBox="0 0 1 1"></s:svg>',
  );
});

test('Logo als SVG: Vorspann wie aus Zeichenprogrammen', () => {
  const doctype =
    '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://x/svg11.dtd" [\n<!ENTITY ns_svg "http://www.w3.org/2000/svg">\n]>';
  const file = `\uFEFF<?xml version="1.0" encoding="iso-8859-1"?>\n<!-- <svg width="1"> -->\n${doctype}\n<svg xmlns="&ns_svg;" data-a="a>b" viewBox="0 0 2 1"/>`;
  assert.equal(
    sizedSvg(file),
    `<!-- <svg width="1"> -->\n${doctype}\n<svg width="1024" height="512" xmlns="&ns_svg;" data-a="a>b" viewBox="0 0 2 1"/>`,
  );
});

test('Logo als SVG: andere Dateien abgelehnt', () => {
  for (const text of ['', 'Text', '<html><svg/></html>', '<svgx/>', '<!-- <svg/> -->', '<svg viewBox="0 0 1 1"'])
    assert.equal(sizedSvg(text), null, text);
});
