// Filter der Personenliste unter Einstellungen → Nutzung (src/usageFilter.ts): Kontoart und Rolle.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { matchesUsageFilter, usageKind, usageRoles, type UsageMember } from '../src/usageFilter.ts';

const active: UsageMember = { role: 'member', extra_roles: ['board'], former: false, no_access: false };
const candidate: UsageMember = { role: 'candidate', extra_roles: [], former: false, no_access: true };
const former: UsageMember = { role: 'guest', extra_roles: [], former: true, no_access: true };

test('Kontoart: ehemalig vor ohne Zugang, ältere Server ohne Felder = aktiv', () => {
  assert.equal(usageKind(active), 'active');
  assert.equal(usageKind(candidate), 'no_access');
  assert.equal(usageKind(former), 'former');
  assert.equal(usageKind({}), 'active');
});

test('Rollen zur Auswahl: Grund- und Zusatzrollen der Kontoart, ohne „Gast“ der Ehemaligen', () => {
  assert.deepEqual(usageRoles([active, candidate, former], 'all'), ['member', 'board', 'candidate']);
  assert.deepEqual(usageRoles([active, candidate, former], 'active'), ['member', 'board']);
  assert.deepEqual(usageRoles([active, candidate, former], 'former'), []);
});

test('Filter nach Kontoart und Rolle (auch Zusatzrolle)', () => {
  const all = [active, candidate, former];
  assert.deepEqual(
    all.filter((m) => matchesUsageFilter(m, 'all', '')),
    all,
  );
  assert.deepEqual(
    all.filter((m) => matchesUsageFilter(m, 'active', '')),
    [active],
  );
  assert.deepEqual(
    all.filter((m) => matchesUsageFilter(m, 'former', '')),
    [former],
  );
  assert.deepEqual(
    all.filter((m) => matchesUsageFilter(m, 'all', 'board')),
    [active],
  );
  assert.deepEqual(
    all.filter((m) => matchesUsageFilter(m, 'all', 'candidate')),
    [candidate],
  );
  assert.deepEqual(
    all.filter((m) => matchesUsageFilter(m, 'all', 'guest')),
    [],
    'Ehemalige nicht über ihre Grundrolle Gast',
  );
  assert.deepEqual(
    all.filter((m) => matchesUsageFilter(m, 'no_access', 'member')),
    [],
  );
});
