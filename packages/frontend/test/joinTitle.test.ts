import { test } from 'node:test';
import assert from 'node:assert/strict';
import { joinTitle } from '../src/joinTitle.ts';

test('Titel des Tabs: Unterseite, Ansicht, Kompanie; leere und doppelte Teile fallen weg', () => {
  assert.equal(joinTitle(['Listen', 'Verwaltung', 'Musterkompanie']), 'Listen – Verwaltung – Musterkompanie');
  assert.equal(joinTitle(['', 'Termine', 'Musterkompanie']), 'Termine – Musterkompanie');
  assert.equal(joinTitle(['Kalender', 'Kalender', 'Musterkompanie']), 'Kalender – Musterkompanie');
});
