// Anhänge an Terminen aus Google Kalender (src/eventAttachmentTypes.ts): was die App anzeigt und welcher Typ in der Liste steht.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { attachmentFileName, attachmentKind, attachmentType } from '../src/eventAttachmentTypes';

test('PDF und gängige Bilder zeigt die App an, alles andere wird heruntergeladen', () => {
  assert.equal(attachmentKind('application/pdf'), 'pdf');
  assert.equal(attachmentKind('image/jpeg'), 'image');
  assert.equal(attachmentKind('image/webp'), 'image');
  assert.equal(attachmentKind('image/svg+xml'), 'file');
  assert.equal(attachmentKind('application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'file');
  assert.equal(attachmentKind(''), 'file');
});

test('Typ in der Liste', () => {
  assert.equal(attachmentType('application/pdf'), 'PDF');
  assert.equal(attachmentType('application/vnd.google-apps.document'), 'Google');
  assert.equal(attachmentType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'), 'Excel');
  assert.equal(attachmentType('application/msword'), 'Word');
  assert.equal(attachmentType('application/vnd.oasis.opendocument.presentation'), 'PowerPoint');
  assert.equal(attachmentType('text/plain'), '');
});

test('Dateiname zum Herunterladen: Titel, als PDF exportierte Google Docs mit .pdf', () => {
  assert.equal(attachmentFileName({ title: 'Einladung JHV.pdf', mime: 'application/pdf' }), 'Einladung JHV.pdf');
  assert.equal(attachmentFileName({ title: 'Tagesordnung', mime: 'application/pdf' }), 'Tagesordnung.pdf');
  assert.equal(attachmentFileName({ title: 'Liste.xlsx', mime: 'application/vnd.ms-excel' }), 'Liste.xlsx');
  assert.equal(attachmentFileName({ title: 'a/b: c', mime: 'image/png' }), 'a b c');
});
