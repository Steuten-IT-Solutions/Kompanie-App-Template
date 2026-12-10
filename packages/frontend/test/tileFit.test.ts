// Lange Wörter in Kacheln: kleinste passende Schriftstufe, sonst umbrechen (src/tileFit.ts)
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FIT_SCALES, fitScale } from '../src/tileFit';

test('passt das Wort, bleibt die Schrift normal', () => {
  assert.deepEqual(
    fitScale(() => false),
    { scale: 1, break: false },
  );
});

test('nimmt die größte Stufe, bei der das Wort passt', () => {
  // Wort ist 160 px breit, Kachel 142 px: passt ab 0.88 (140,8 px)
  assert.deepEqual(
    fitScale((s) => 160 * s > 142),
    { scale: 0.88, break: false },
  );
});

test('passt auch die kleinste Stufe nicht, wird umgebrochen', () => {
  assert.deepEqual(
    fitScale(() => true),
    { scale: FIT_SCALES[FIT_SCALES.length - 1], break: true },
  );
});
