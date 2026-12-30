// Große Dateien in Stücken hochladen (src/chunkUpload.ts): Sicherungen und Update-Pakete.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { uploadInChunks } from '../src/chunkUpload.ts';

/** Server, der höchstens `limit` Zeichen Base64 je Anfrage annimmt (wie ein Webserver mit 413). */
function fakeServer(chunkSize: number, limit = Infinity) {
  const state = { bytes: Buffer.alloc(0), calls: 0, cancelled: 0 };
  return {
    state,
    start: async () => ({ id: 'a', chunk_size: chunkSize }),
    chunk: async (_id: string, offset: number, data: string) => {
      state.calls++;
      if (data.length > limit) throw Object.assign(new Error('Fehler 413'), { status: 413 });
      assert.equal(offset, state.bytes.length);
      state.bytes = Buffer.concat([state.bytes, Buffer.from(data, 'base64')]);
      return { received: state.bytes.length };
    },
    cancel: async () => void state.cancelled++,
  };
}

const content = Buffer.from(new Uint8Array(500_000).map((_, i) => (i * 31) % 256));

test('Datei kommt vollständig an, mit Fortschritt', async () => {
  const server = fakeServer(200_000);
  const shares: number[] = [];
  assert.equal(await uploadInChunks(new Blob([content]), server, (s) => shares.push(s)), 'a');
  assert.ok(server.state.bytes.equals(content));
  assert.deepEqual(shares, [0, 0.4, 0.8, 1]);
  assert.equal(server.state.cancelled, 0);
});

test('Webserver lehnt die Stücke mit 413 ab: kleinere Stücke', async () => {
  const server = fakeServer(400_000, 150_000);
  await uploadInChunks(new Blob([content]), server);
  assert.ok(server.state.bytes.equals(content));
});

test('auch kleine Stücke abgelehnt: Fehler, Sitzung gelöscht', async () => {
  const server = fakeServer(400_000, 10);
  await assert.rejects(uploadInChunks(new Blob([content]), server), /413/);
  assert.equal(server.state.cancelled, 1);
  assert.ok(server.state.calls < 10);
});
