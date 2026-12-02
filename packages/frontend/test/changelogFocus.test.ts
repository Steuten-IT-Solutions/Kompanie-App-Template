// Links auf einen Eintrag oder eine Version in „Was ist neu“ (src/changelogFocus.ts, Kennungen aus scripts/changelog.php).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { changelogFocus, changelogUrl, type ChangelogSection } from '../src/changelogFocus.ts';

const neu = (...ids: string[]): ChangelogSection[] => [{ art: 'Neu', eintraege: ids.map((id) => ({ id, html: id })) }];
const versionen = [
  { version: '1.2.0', abschnitte: neu('e11111111', 'e22222222') },
  { version: '1.1.0', abschnitte: neu('e33333333', 'e22222222-2') },
];

test('Link auf einen Eintrag klappt seine Version auf', () => {
  assert.deepEqual(changelogFocus('e33333333', versionen, null), { version: '1.1.0', entry: true });
  assert.deepEqual(changelogFocus('e22222222-2', versionen, null), { version: '1.1.0', entry: true });
  assert.deepEqual(changelogFocus('e44444444', versionen, neu('e44444444')), { version: null, entry: true });
});

test('Eintrag, den es nicht mehr gibt, und andere Ziele', () => {
  assert.deepEqual(changelogFocus('e99999999', versionen, null), { missing: true });
  assert.deepEqual(changelogFocus('1.1.0', versionen, null), { version: '1.1.0' });
  assert.deepEqual(changelogFocus('0.9.0', versionen, null), {});
  assert.deepEqual(changelogFocus('rollen', versionen, null), {});
  assert.deepEqual(changelogFocus(undefined, versionen, null), {});
});

test('Adresse zum Teilen', () => {
  assert.equal(changelogUrl('https://x.de/app/#/einstellungen', 'e11111111'), 'https://x.de/app/#/einstellungen/neuerungen/e11111111');
});

test('Die Kennungen im gebauten Changelog sind eindeutig und passen zum Link', () => {
  const d = JSON.parse(readFileSync(new URL('../src/generated/changelog.json', import.meta.url), 'utf8')) as {
    versionen: { abschnitte: ChangelogSection[] }[];
    unveroeffentlicht: ChangelogSection[] | null;
  };
  const ids = [...d.versionen.flatMap((v) => v.abschnitte), ...(d.unveroeffentlicht ?? [])].flatMap((a) => a.eintraege.map((e) => e.id));
  assert.ok(ids.length > 0);
  assert.equal(new Set(ids).size, ids.length);
  for (const id of ids) assert.match(id, /^e[0-9a-f]{8}(-\d+)?$/);
});
