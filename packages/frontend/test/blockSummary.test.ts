// Kurzinfo eingeklappter Blöcke und Rubriken (src/blocks/blockSummary.ts)
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { blockSummary, countdownAfterSummary, countdownGoalSummary, countdownLookSummary } from '../src/blocks/blockSummary.ts';
import { newBlock, type BlockDraft, type CountdownDraft } from '../src/blocks/blockDrafts.ts';

const block = (type: BlockDraft['type'], patch: object): BlockDraft => ({ ...newBlock(type), ...patch }) as BlockDraft;
const countdown = (patch: Partial<CountdownDraft>) => block('countdown', patch) as CountdownDraft;
const units = { day: 'Tage', hour: 'Stunden', minute: 'Minuten', second: 'Sekunden' };

test('Kurzinfo eines Blocks: Text ohne Formatierung, sonst Titel oder Inhalt, leer bei neuen Blöcken', () => {
  assert.equal(
    blockSummary(block('text', { html: '<p>Kaffee &amp; <b>Kuchen</b></p><p>ab&nbsp;15 Uhr</p>' })),
    'Kaffee & Kuchen ab 15 Uhr',
  );
  assert.equal(blockSummary(block('text', { html: '<p>&amp;lt;</p>' })), '&lt;');
  assert.equal(blockSummary(newBlock('text')), '');
  assert.equal(blockSummary(newBlock('countdown')), '');
  assert.equal(blockSummary(block('schedule', { title: 'Freitag' })), 'Freitag · 1 Programmpunkt');
  assert.equal(blockSummary(block('notice', { text: 'Halle gesperrt' })), 'Halle gesperrt');
  assert.equal(blockSummary(block('countdown', { title: 'Fest', date: '2027-06-25' })), 'Fest · 25.06.2027');
});

test('Kurzinfo der Rubriken eines Countdowns', () => {
  assert.equal(countdownGoalSummary(countdown({})), 'Noch kein Datum');
  assert.equal(countdownGoalSummary(countdown({ title: 'Fest', date: '2027-06-25', time: '14:00' })), 'Fest · zählt bis 25.06.2027, 14:00');
  const designs = [{ value: 'card' as const, label: 'Karte' }];
  assert.equal(countdownLookSummary(countdown({}), designs, units), 'Karte · Angaben automatisch');
  assert.equal(countdownLookSummary(countdown({ units: ['day', 'hour'] }), designs, units), 'Karte · Tage, Stunden');
  assert.equal(countdownAfterSummary(countdown({ running_text: 'Läuft!', after: 'hide' })), 'Läuft! · danach ausgeblendet');
});
