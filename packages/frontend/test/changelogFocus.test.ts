// Links auf einen Eintrag oder eine Version in „Was ist neu“ (src/changelogFocus.ts, Kennungen aus scripts/changelog.php).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { changelogFocus, changelogUrl, notInstalled, type ChangelogSection } from '../src/changelogFocus.ts';

const neu = (...ids: string[]): ChangelogSection[] => [{ art: 'Neu', eintraege: ids.map((id) => ({ id, titel: id, html: id })) }];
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

test('Noch nicht installiert: ohne Bekanntes, Vorabversion zuerst, Verweise in die App als Text', () => {
  const link = 'Unter <a href="#/einstellungen/neu">Einstellungen → Neu</a> und <a href="https://x.de" rel="noopener">x</a>';
  const list = notInstalled(
    {
      versionen: [
        { version: '1.4.0', datum: '2026-12-22', abschnitte: [{ art: 'Neu', eintraege: [{ id: 'e55555555', titel: 'T', html: link }] }] },
        { version: '1.3.0', datum: '2026-12-21', abschnitte: neu('e44444444') }, // steckt schon in der Vorabversion
        { version: '1.2.0', datum: '2026-12-20', abschnitte: neu('e66666666') }, // Version ist installiert
      ],
      vorab: { version: '1.4.0.3', abschnitte: neu('e77777777', 'e44444444') },
    },
    versionen.map((v) => ({ ...v, datum: '2026-12-01' })),
    neu('e44444444'),
  );
  assert.deepEqual(
    list.map((v) => [v.version, v.vorab ?? false, v.abschnitte[0].eintraege.map((e) => e.id)]),
    [
      ['1.4.0.3', true, ['e77777777']],
      ['1.4.0', false, ['e55555555']],
    ],
  );
  assert.equal(list[1].abschnitte[0].eintraege[0].html, 'Unter Einstellungen → Neu und <a href="https://x.de" rel="noopener">x</a>');
});
