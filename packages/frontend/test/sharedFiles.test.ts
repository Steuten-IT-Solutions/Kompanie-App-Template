// Namen geteilter Dateien (src/sharedFiles.ts): Endung passt, wird vom Typ ergänzt oder die Galerie nimmt die Datei nicht.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { sharedName } from '../src/sharedFiles.ts';

test('Passende Endung bleibt, auch in Großbuchstaben', () => {
  assert.equal(sharedName('PXL_20261221_101500.jpg', 'image/jpeg'), 'PXL_20261221_101500.jpg');
  assert.equal(sharedName('IMG_0001.JPEG', 'image/jpeg'), 'IMG_0001.JPEG');
  assert.equal(sharedName('VID_1.mp4', ''), 'VID_1.mp4');
  assert.equal(sharedName('clip.webm', 'video/webm'), 'clip.webm');
});

test('Ohne passende Endung: aus dem Typ ergänzt', () => {
  assert.equal(sharedName('12345', 'image/jpeg'), '12345.jpg');
  assert.equal(sharedName('image', 'image/png'), 'image.png');
  assert.equal(sharedName('video', 'video/mp4; codecs=avc1'), 'video.mp4');
  assert.equal(sharedName('', 'image/webp'), 'geteilt.webp');
});

test('Formate, die die Galerie nicht annimmt', () => {
  assert.equal(sharedName('IMG_0001.HEIC', 'image/heic'), null);
  assert.equal(sharedName('notiz.txt', 'text/plain'), null);
  assert.equal(sharedName('animation.gif', 'image/gif'), null);
  assert.equal(sharedName('ohne', ''), null);
});
