'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { openDb } = require('../src/db');
const { createDomain, parsePastedOrder } = require('../src/domain');
const { createServer } = require('../src/server');

test('parse pasted order: Persian digits, amount, mobile, source link', () => {
  const p = parsePastedOrder('مانتو مدل آوا سایز ۴۰\nمبلغ ۸۵۰٬۰۰۰ تومان\nموبایل ۰۹۱۲۳۴۵۶۷۸۹\nhttps://instagram.com/p/abc');
  assert.equal(p.title, 'مانتو مدل آوا سایز ۴۰');
  assert.equal(p.amount, 850000);
  assert.equal(p.mobile, '09123456789');
  assert.equal(p.sourceUrl, 'https://instagram.com/p/abc');
});

test('manual entry stores source/category/tags; meta edit is manual and validated', () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست', businessType: 'retail' });
  const o = d.manualEntry(shop.id, {
    text: 'کیف چرم\nقیمت: 1,200,000 تومان\n09120000000\nhttps://t.me/shop/42',
    channelKind: 'telegram', category: 'کیف', tags: 'VIP، فوری',
  });
  assert.equal(o.amount, 1200000);
  assert.equal(o.source_url, 'https://t.me/shop/42');
  assert.equal(o.category, 'کیف');
  assert.deepEqual(o.tags, ['VIP', 'فوری']);
  const edited = d.updateOrderMeta(shop.id, o.id, { category: 'چرم', tags: ['عمده'] });
  assert.equal(edited.category, 'چرم');
  assert.deepEqual(edited.tags, ['عمده']);
  assert.equal(edited.source_url, 'https://t.me/shop/42'); // untouched when not passed
  assert.throws(() => d.updateOrderMeta(shop.id, o.id, { sourceUrl: 'javascript:alert(1)' }), /http/);
  assert.throws(() => d.manualEntry(shop.id, { text: '   ' }), /خالی/);
});

test('manual entry + meta over HTTP', async () => {
  const server = createServer(':memory:');
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  try {
    const created = await (await fetch(`${base}/api/orders/manual`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ text: 'شال نخی\nمبلغ ۳۰۰٬۰۰۰ تومان\nhttps://instagram.com/p/xyz', category: 'پوشاک' }),
    })).json();
    assert.equal(created.amount, 300000);
    assert.equal(created.source_url, 'https://instagram.com/p/xyz');
    const meta = await (await fetch(`${base}/api/orders/${created.id}/meta`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ tags: 'جدید' }),
    })).json();
    assert.deepEqual(meta.tags, ['جدید']);
    assert.equal(meta.category, 'پوشاک');
  } finally { server.close(); }
});
