'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { openDb } = require('../src/db');
const { createDomain } = require('../src/domain');
const { createServer } = require('../src/server');

test('reminders are deduped per day and audit flags delivered-with-balance', () => {
  const d = createDomain(openDb(':memory:'));
  const { shop } = d.createShop({ name: 'تست' });
  const o = d.createOrder(shop.id, { title: 'سفارش', amount: 500000, mobile: '09120000001', customerName: 'الف', dueAt: '2020-01-01' });
  const first = d.generateReminders(shop.id, '2020-01-02');
  assert.ok(first.created >= 2); // overdue + balance_due
  const second = d.generateReminders(shop.id, '2020-01-02');
  assert.equal(second.created, 0); // never twice
  assert.equal(d.financialAudit(shop.id).ok, true);
  d.setStage(shop.id, o.id, 'delivered');
  const audit = d.financialAudit(shop.id);
  assert.equal(audit.ok, false);
  assert.ok(audit.issues.some((i) => i.kind === 'delivered_with_balance'));
  const repeated = d.repeatOrder(shop.id, o.id);
  assert.notEqual(repeated.id, o.id);
  assert.equal(repeated.title, o.title);
  assert.equal(repeated.financials.balance, 500000);
});

test('admin token guards api but not health or public form', async (t) => {
  const server = createServer(':memory:', { adminToken: 'secret-token' });
  await new Promise((r) => server.listen(0, r));
  t.after(() => server.close());
  const base = `http://127.0.0.1:${server.address().port}`;
  assert.equal((await fetch(`${base}/api/health`)).status, 200);
  assert.equal((await fetch(`${base}/api/dashboard`)).status, 401);
  assert.equal((await fetch(`${base}/api/dashboard`, { headers: { 'x-admin-token': 'secret-token' } })).status, 200);
  const pub = await fetch(`${base}/api/public/order`, { method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ title: 'فرم', amount: 1000, customerName: 'م', mobile: '09120000002' }) });
  assert.equal(pub.status, 201);
  const audit = await (await fetch(`${base}/api/audit`, { headers: { 'x-admin-token': 'secret-token' } })).json();
  assert.equal(typeof audit.ok, 'boolean');
});
