// Anhänge an Terminen aus Google Kalender (src/eventAttachmentTypes.ts): was die App anzeigt und welcher Typ in der Liste steht.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { attachmentKind, attachmentType } from '../src/eventAttachmentTypes';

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
