'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { createServer } = require('../src/server');

test('sprint5-6: http api, public form, dashboard, csv', async (t) => {
  const server = createServer(':memory:');
  await new Promise((r) => server.listen(0, r));
  t.after(() => server.close());
  const base = `http://127.0.0.1:${server.address().port}`;
  const health = await (await fetch(`${base}/api/health`)).json();
  assert.equal(health.ok, true);
  const dash = await (await fetch(`${base}/api/dashboard`)).json();
  assert.ok(dash.orders.length >= 1);
  assert.ok(dash.byChannel.instagram);
  const created = await (await fetch(`${base}/api/public/order`, {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ title: 'سفارش فرم', amount: 250000, customerName: 'مشتری فرم', mobile: '09120000000' }),
  })).json();
  assert.ok(created.orderId);
  const csv = await (await fetch(`${base}/api/export.csv`)).text();
  assert.match(csv, /channel/);
  const home = await (await fetch(`${base}/`)).text();
  assert.match(home, /سفارش‌یار/);
});
