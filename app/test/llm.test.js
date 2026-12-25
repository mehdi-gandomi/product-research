'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { openDb } = require('../src/db');
const { createDomain } = require('../src/domain');
const { llmStatus, setLlmConfig, testLlmConnection, analyzeOrderText } = require('../src/llm');

test('llm status: AvalAI default, keys only in env, never leaked', () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  delete process.env.AVALAI_API_KEY;
  let s = llmStatus(d, shop.id);
  assert.equal(s.selected.provider, 'avalai');
  assert.equal(s.selected.configured, false);
  process.env.AVALAI_API_KEY = 'secret-test-key';
  s = llmStatus(d, shop.id);
  assert.equal(s.selected.configured, true);
  assert.ok(!JSON.stringify(s).includes('secret-test-key'));
  delete process.env.AVALAI_API_KEY;
});

test('llm config save + connection test with mock fetch', async () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  setLlmConfig(d, shop.id, { provider: 'custom', model: 'my-model', baseUrl: 'https://llm.example.com/v1' });
  process.env.LLM_API_KEY = 'k';
  const mock = async (url, opts) => {
    assert.equal(url, 'https://llm.example.com/v1/models');
    assert.equal(opts.headers.Authorization, 'Bearer k');
    return { ok: true, json: async () => ({ data: [{ id: 'my-model' }] }) };
  };
  const r = await testLlmConnection(d, shop.id, mock);
  assert.equal(r.ok, true);
  assert.equal(r.modelAvailable, true);
  delete process.env.LLM_API_KEY;
  assert.throws(() => setLlmConfig(d, shop.id, { provider: 'nope' }), /unknown/);
});

test('ai analyze with mock, offline fallback without key', async () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  const text = 'مانتو آوا برای سارا\nمبلغ ۸۵۰٬۰۰۰ تومان\nhttps://instagram.com/p/abc';
  delete process.env.AVALAI_API_KEY;
  const offline = await analyzeOrderText(d, shop.id, text);
  assert.equal(offline.source, 'offline');
  assert.equal(offline.amount, 850000);

  process.env.AVALAI_API_KEY = 'k';
  const mock = async () => ({ ok: true, json: async () => ({ choices: [{ message: { content: '{"title":"مانتو آوا","customerName":"سارا","mobile":"09120000000","amount":850000,"category":"پوشاک","tags":["جدید"]}' } }] }) });
  const ai = await analyzeOrderText(d, shop.id, text, mock);
  assert.equal(ai.source, 'ai');
  assert.equal(ai.customerName, 'سارا');
  assert.equal(ai.category, 'پوشاک');
  assert.equal(ai.sourceUrl, 'https://instagram.com/p/abc'); // link always from offline parse
  const failed = await analyzeOrderText(d, shop.id, text, async () => { throw new Error('down'); });
  assert.equal(failed.source, 'offline');
  delete process.env.AVALAI_API_KEY;
});
