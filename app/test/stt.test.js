'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { openDb } = require('../src/db');
const { createDomain } = require('../src/domain');
const { sttStatus, setSttConfig, testSttConnection, transcribeAudio } = require('../src/stt');

const AUDIO = Buffer.from('fake-wav').toString('base64');
const FAKE_KEY = 'vajlabs-test-key-not-real';

function withVajlabsEnv(vars, fn) {
  const keys = ['VAJLABS_API_KEY', 'VAJLABS_BASE_URL', 'VAJLABS_CONTEXT', 'VAJLABS_POLL_INTERVAL_MS', 'VAJLABS_TIMEOUT_MS'];
  const saved = Object.fromEntries(keys.map((k) => [k, process.env[k]]));
  for (const k of keys) delete process.env[k];
  Object.assign(process.env, vars);
  return Promise.resolve().then(fn).finally(() => {
    for (const k of keys) {
      if (saved[k] === undefined) delete process.env[k]; else process.env[k] = saved[k];
    }
  });
}

function vajlabsShop(model) {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  setSttConfig(d, shop.id, model ? { provider: 'vajlabs', model } : { provider: 'vajlabs' });
  return { d, shop };
}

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

test('vajlabs listed as selectable provider; no key -> manual fallback, no network', async () => {
  await withVajlabsEnv({}, async () => {
    const { d, shop } = vajlabsShop();
    const s = sttStatus(d, shop.id);
    const listed = s.providers.find((p) => p.id === 'vajlabs');
    assert.ok(listed, 'vajlabs must be selectable in Settings');
    assert.equal(listed.keyEnv, 'VAJLABS_API_KEY');
    assert.equal(s.selected.provider, 'vajlabs');
    assert.equal(s.selected.model, 'shur-sync-stt');
    assert.equal(s.selected.configured, false);
    let calls = 0;
    const noNetwork = async () => { calls += 1; throw new Error('network must not be called'); };
    const r = await transcribeAudio(d, shop.id, { audioBase64: AUDIO, mime: 'audio/ogg' }, noNetwork);
    assert.equal(r.source, 'manual');
    assert.match(r.error, /VAJLABS_API_KEY/);
    const t = await testSttConnection(d, shop.id, noNetwork);
    assert.equal(t.ok, false);
    assert.match(t.error, /VAJLABS_API_KEY/);
    assert.equal(calls, 0);
  });
});

test('vajlabs shur sync success with mock fetch', async () => {
  await withVajlabsEnv({ VAJLABS_API_KEY: FAKE_KEY }, async () => {
    const { d, shop } = vajlabsShop();
    const mock = async (url, opts) => {
      assert.equal(url, 'https://api.vajlabs.ir/v1/transcriptions/sync');
      assert.equal(opts.method, 'POST');
      assert.equal(opts.headers.Authorization, `Bearer ${FAKE_KEY}`);
      assert.equal(opts.body.get('model'), 'shur-sync-stt');
      assert.equal(opts.body.get('file').name, 'voice.ogg');
      return {
        ok: true, status: 200,
        json: async () => ({
          id: 'tr_1', model: 'shur-sync-stt', audio_duration_ms: 8200,
          text: 'سلام، دوازده عدد کیف چرمی می‌خواهم', tokens: [{ text: 'سلام' }],
        }),
      };
    };
    const r = await transcribeAudio(d, shop.id, { audioBase64: AUDIO, mime: 'audio/ogg; codecs=opus' }, mock);
    assert.equal(r.source, 'vajlabs');
    assert.equal(r.provider, 'vajlabs');
    assert.equal(r.model, 'shur-sync-stt');
    assert.match(r.text, /دوازده عدد کیف/);
    assert.equal(r.audioSeconds, 8.2);
    assert.equal(r.tokens.length, 1);
    // Connection test with a key reports configured without a live/billed call.
    let calls = 0;
    const t = await testSttConnection(d, shop.id, async () => { calls += 1; throw new Error('no live call'); });
    assert.equal(t.ok, true);
    assert.equal(t.mode, 'configured');
    assert.equal(calls, 0);
  });
});

test('vajlabs mahur async upload + create + poll with mock fetch', async () => {
  await withVajlabsEnv(
    { VAJLABS_API_KEY: FAKE_KEY, VAJLABS_CONTEXT: 'کیف چرمی، بیعانه', VAJLABS_POLL_INTERVAL_MS: '0' },
    async () => {
      const { d, shop } = vajlabsShop('mahur-async-stt');
      const seen = [];
      let polls = 0;
      const mock = async (url, opts) => {
        seen.push(`${opts.method} ${url}`);
        assert.equal(opts.headers.Authorization, `Bearer ${FAKE_KEY}`);
        if (url.endsWith('/files')) {
          assert.equal(opts.body.get('file').name, 'voice.m4a');
          return { ok: true, status: 200, json: async () => ({ id: 'file_1' }) };
        }
        if (url.endsWith('/transcriptions') && opts.method === 'POST') {
          const payload = JSON.parse(opts.body);
          assert.equal(payload.file_id, 'file_1');
          assert.equal(payload.model, 'mahur-async-stt');
          assert.deepEqual(payload.language_hints, ['fa']);
          assert.equal(payload.context, 'کیف چرمی، بیعانه');
          return { ok: true, status: 200, json: async () => ({ id: 'job_1', status: 'queued' }) };
        }
        assert.equal(url, 'https://api.vajlabs.ir/v1/transcriptions/job_1');
        polls += 1;
        if (polls === 1) return { ok: true, status: 200, json: async () => ({ id: 'job_1', status: 'processing' }) };
        return {
          ok: true, status: 200,
          json: async () => ({
            id: 'job_1', status: 'completed',
            transcript: { text: 'مبلغ قرارداد نهصد و هشتاد و پنج میلیون تومان است', segments: [{ text: 'مبلغ قرارداد' }] },
          }),
        };
      };
      const r = await transcribeAudio(d, shop.id, { audioBase64: AUDIO, mime: 'audio/mp4' }, mock);
      assert.equal(r.source, 'vajlabs');
      assert.equal(r.model, 'mahur-async-stt');
      assert.match(r.text, /نهصد و هشتاد و پنج/);
      assert.equal(r.segments.length, 1);
      assert.deepEqual(seen, [
        'POST https://api.vajlabs.ir/v1/files',
        'POST https://api.vajlabs.ir/v1/transcriptions',
        'GET https://api.vajlabs.ir/v1/transcriptions/job_1',
        'GET https://api.vajlabs.ir/v1/transcriptions/job_1',
      ]);
    },
  );
});

test('vajlabs HTTP 402 -> manual fallback, key never in error', async () => {
  await withVajlabsEnv({ VAJLABS_API_KEY: FAKE_KEY }, async () => {
    const { d, shop } = vajlabsShop();
    const mock = async () => ({
      ok: false, status: 402,
      json: async () => ({ error: { code: 'insufficient_credits', message: `no credit for ${FAKE_KEY}`, request_id: 'req_1' } }),
    });
    const r = await transcribeAudio(d, shop.id, { audioBase64: AUDIO, mime: 'audio/wav' }, mock);
    assert.equal(r.source, 'manual');
    assert.equal(r.text, '');
    assert.match(r.error, /402/);
    assert.match(r.error, /insufficient_credits/);
    assert.ok(!r.error.includes(FAKE_KEY), 'API key must not leak into the error');
  });
});
