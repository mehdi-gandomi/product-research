'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { openDb } = require('../src/db');
const { createDomain } = require('../src/domain');
const { sttStatus, setSttConfig, testSttConnection, transcribeAudio } = require('../src/stt');

const AUDIO = Buffer.from('fake-wav').toString('base64');

test('stt off by default: manual fallback, no key needed', async () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  const s = sttStatus(d, shop.id);
  assert.equal(s.selected.provider, 'off');
  const r = await transcribeAudio(d, shop.id, { audioBase64: AUDIO });
  assert.equal(r.source, 'manual');
  assert.equal(r.text, '');
});

test('tinyasr local endpoint with mock fetch -> transcript', async () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  setSttConfig(d, shop.id, { provider: 'tinyasr', endpoint: 'http://127.0.0.1:8765/transcribe' });
  const mock = async (url, opts) => {
    if (url.endsWith('/health')) return { ok: true, json: async () => ({ ok: true }) };
    assert.equal(url, 'http://127.0.0.1:8765/transcribe');
    assert.equal(JSON.parse(opts.body).language, 'fa');
    return { ok: true, json: async () => ({ text: 'یک کیک شکلاتی دو کیلویی برای فردا' }) };
  };
  const t = await testSttConnection(d, shop.id, mock);
  assert.equal(t.ok, true);
  const r = await transcribeAudio(d, shop.id, { audioBase64: AUDIO, mime: 'audio/ogg' }, mock);
  assert.equal(r.source, 'tinyasr');
  assert.match(r.text, /کیک شکلاتی/);
  // Endpoint down -> manual fallback, never throws
  const down = await transcribeAudio(d, shop.id, { audioBase64: AUDIO }, async () => { throw new Error('down'); });
  assert.equal(down.source, 'manual');
  assert.throws(() => setSttConfig(d, shop.id, { provider: 'nope' }), /unknown/);
});

test('tinyasr command mode with mock exec', async () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  setSttConfig(d, shop.id, { provider: 'tinyasr' });
  process.env.STT_COMMAND = 'python tools/stt-cli.py {file}';
  const mockExec = (cmd, args, opts, cb) => {
    assert.equal(cmd, 'python');
    assert.ok(args[1].endsWith('.wav'));
    cb(null, 'سفارش صوتی تست\n');
  };
  const r = await transcribeAudio(d, shop.id, { audioBase64: AUDIO }, null, mockExec);
  assert.equal(r.source, 'tinyasr');
  assert.equal(r.text, 'سفارش صوتی تست');
  delete process.env.STT_COMMAND;
});
