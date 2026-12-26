'use strict';
const test = require('node:test');
const assert = require('node:assert');
const { openDb } = require('../src/db');
const { createDomain } = require('../src/domain');

function setup() { const db = openDb(':memory:'); return { db, d: createDomain(db) }; }

test('sprint1: tenancy isolation', () => {
  const { d } = setup();
  const a = d.createShop({ name: 'الف' }).shop;
  const b = d.createShop({ name: 'ب' }).shop;
  const o = d.createOrder(a.id, { title: 'سفارش الف', amount: 1000 });
  assert.throws(() => d.financials(b.id, o.id), /not found/);
  assert.equal(d.dashboard(b.id).orders.length, 0);
});

test('sprint2: conversation owner and convert to order, customer unified by mobile', () => {
  const { d } = setup();
  const { shop, ownerId } = d.createShop({ name: 'فروشگاه' });
  const c1 = d.addConversation(shop.id, { channelKind: 'instagram', customerName: 'سارا', mobile: '0912-345-6789', lastMessage: 'قیمت؟' });
  const c2 = d.addConversation(shop.id, { channelKind: 'whatsapp', customerName: 'سارا م', mobile: '09123456789', lastMessage: 'می‌خوام' });
  assert.equal(c1.customer_id, c2.customer_id);
  d.assignConversation(shop.id, c2.id, ownerId, 'ثبت سفارش');
  const order = d.convertConversation(shop.id, c2.id, { title: 'محصول', amount: 500000 });
  assert.equal(order.channel_kind, 'whatsapp');
  assert.equal(d.dashboard(shop.id).conversations.find((c) => c.id === c2.id).status, 'converted');
});

test('sprint3: deposit, balance, receipt review, duplicate receipt, refund, version confirm', () => {
  const { d } = setup();
  const { shop } = d.createShop({ name: 'فروشگاه' });
  const o = d.createOrder(shop.id, { title: 'سفارش', amount: 1000000, shippingFee: 50000 });
  const pay = d.addPayment(shop.id, o.id, { amount: 400000, receiptHash: 'abc', idempotencyKey: 'k1' });
  assert.equal(pay.financials.status, 'unpaid'); // pending receipt is not paid
  const again = d.addPayment(shop.id, o.id, { amount: 400000, idempotencyKey: 'k1' });
  assert.equal(again.duplicate, true);
  d.reviewPayment(shop.id, pay.payment.id, 'approved');
  assert.equal(d.financials(shop.id, o.id).balance, 650000);
  const o2 = d.createOrder(shop.id, { title: 'دیگر', amount: 1000 });
  assert.equal(d.addPayment(shop.id, o2.id, { amount: 1000, receiptHash: 'abc' }).duplicateReceipt, true);
  const changed = d.changeOrder(shop.id, o.id, { amount: 1100000 });
  assert.equal(changed.amount, 1000000); // not applied until customer confirms
  const confirmed = d.confirmVersion(shop.id, o.id, 2);
  assert.equal(confirmed.amount, 1100000);
  assert.equal(confirmed.versions.find((v) => v.version === 1).status, 'superseded');
  d.refund(shop.id, o.id, 100000);
  assert.equal(d.financials(shop.id, o.id).refunded, 100000);
  assert.throws(() => d.refund(shop.id, o.id, 9999999), /exceeds/);
});

test('sprint4: stock reservation single winner, expiry release, capacity, cancel releases', () => {
  const { d } = setup();
  const { shop } = d.createShop({ name: 'فروشگاه' });
  const p = d.addProduct(shop.id, { name: 'آخرین کالا', price: 100, stock: 1 });
  const o = d.createOrder(shop.id, { title: 'یک', amount: 100, items: [{ productId: p.id }] });
  assert.throws(() => d.createOrder(shop.id, { title: 'دو', amount: 100, items: [{ productId: p.id }] }), /insufficient stock/);
  d.setStage(shop.id, o.id, 'cancelled');
  assert.equal(d.getProduct(shop.id, p.id).available, 1);
  const capacityDay = new Date(Date.now() + 86400000).toISOString().slice(0, 10);
  const nextDay = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  d.setCapacity(shop.id, 'preparing', capacityDay, 1);
  d.createOrder(shop.id, { title: 'ظرفیت', amount: 100, capacityStage: 'preparing', capacityDay });
  assert.throws(() => d.createOrder(shop.id, { title: 'ظرفیت۲', amount: 100, capacityStage: 'preparing', capacityDay }), /capacity full/);
  assert.equal(d.capacityStatus(shop.id, 'preparing', capacityDay).used, 1);
  assert.equal(d.capacityStatus(shop.id, 'preparing', nextDay).used, 0);
  const p2 = d.addProduct(shop.id, { name: 'موقت', price: 100, stock: 1 });
  d.createOrder(shop.id, { title: 'رزرو موقت', amount: 100, items: [{ productId: p2.id }], reserveMinutes: -1 });
  assert.equal(d.releaseExpiredReservations(shop.id), 1);
  assert.equal(d.getProduct(shop.id, p2.id).available, 1);
});

test('sprint5: report, csv, shipping tracking, custom stages/fields, roles', () => {
  const { d } = setup();
  const { shop } = d.createShop({ name: 'خدمات', businessType: 'services' });
  const o = d.createOrder(shop.id, { title: 'نوبت', amount: 500000, channelKind: 'bale', custom: { appointment_at: 'فردا ۱۰' } });
  d.addPayment(shop.id, o.id, { amount: 500000, method: 'bale_wallet', approve: true });
  d.setShipping(shop.id, o.id, { status: 'delivered', trackingCode: 'TRK1' });
  const r = d.report(shop.id);
  assert.equal(r.sales, 500000); assert.equal(r.received, 500000); assert.equal(r.byChannel.bale.orders, 1);
  assert.match(d.exportCsv(shop.id), /TRK1/);
  assert.equal(d.can({ role: 'finance' }, 'payments'), true);
  assert.equal(d.can({ role: 'finance' }, 'orders'), false);
  assert.ok(d.dashboard(shop.id).settings.stages.includes('scheduled'));
});
