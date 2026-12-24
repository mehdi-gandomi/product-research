'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { openDb } = require('../src/db');
const { createDomain } = require('../src/domain');
const { parseCsv, parseXlsx } = require('../src/csv');
const { importCatalog, searchCatalog, priceInquiryReply, importWooCommerceOrders } = require('../src/integrations');
const { createBotClient, handleBotUpdate, pollOnce } = require('../src/bots');
const { backupDb } = require('../src/backup');
const { createServer } = require('../src/server');

function freshShop() {
  const db = openDb(':memory:');
  const d = createDomain(db);
  const { shop } = d.createShop({ name: 'فروشگاه تست' });
  return { db, d, shopId: shop.id };
}
// Build a minimal stored-entry XLSX in memory (no binary fixture in repo)
function makeXlsx(rows) {
  const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;');
  const sheet = `<?xml version="1.0"?><worksheet><sheetData>${rows.map((r, i) =>
    `<row r="${i + 1}">${r.map((c, j) =>
      `<c r="${String.fromCharCode(65 + j)}${i + 1}" t="inlineStr"><is><t>${esc(c)}</t></is></c>`).join('')}</row>`).join('')}</sheetData></worksheet>`;
  const files = { 'xl/worksheets/sheet1.xml': Buffer.from(sheet) };
  const chunks = [];
  for (const [name, data] of Object.entries(files)) {
    const head = Buffer.alloc(30);
    head.writeUInt32LE(0x04034b50, 0); head.writeUInt16LE(0, 8);
    head.writeUInt32LE(data.length, 18); head.writeUInt32LE(data.length, 22);
    head.writeUInt16LE(Buffer.byteLength(name), 26);
    chunks.push(head, Buffer.from(name), data);
  }
  return Buffer.concat(chunks);
}

test('csv parser: quotes, persian headers, semicolon', () => {
  const { records } = parseCsv('نام;قیمت\n"مانتو; آبی";۱٬۲۰۰٬۰۰۰\nشلوار,900000');
  assert.equal(records.length, 2);
  assert.equal(records[0]['نام'], 'مانتو; آبی');
});

test('catalog import csv+xlsx, upsert by sku, price inquiry', () => {
  const { d, shopId } = freshShop();
  const csv = 'نام محصول,کد,قیمت,موجودی\nمانتو آبی,M1,1200000,5\nشلوار جین,S1,900000,0\n,XX,1,1';
  const r1 = importCatalog(d, shopId, { csv });
  assert.deepEqual([r1.created, r1.skipped], [2, 1]);
  const r2 = importCatalog(d, shopId, { csv: 'نام,کد,قیمت,موجودی\nمانتو آبی,M1,1300000,4' });
  assert.equal(r2.updated, 1);
  const xlsx = makeXlsx([['نام', 'کد', 'قیمت', 'موجودی'], ['کیف چرم', 'B1', '2000000', '3']]);
  assert.equal(parseXlsx(xlsx).records[0]['نام'], 'کیف چرم');
  assert.equal(importCatalog(d, shopId, { xlsxBase64: xlsx.toString('base64') }).created, 1);
  const found = searchCatalog(d, shopId, 'قيمت مانتو چنده؟');
  assert.equal(found[0].name, 'مانتو آبی');
  assert.equal(found[0].price, 1300000);
  assert.match(priceInquiryReply(d, shopId, 'کیف').reply, /کیف چرم/);
  assert.match(priceInquiryReply(d, shopId, 'یخچال').reply, /پیدا نکردم/);
});

test('woocommerce csv import is idempotent and maps status', () => {
  const { d, shopId } = freshShop();
  const csv = [
    'Order ID,Billing First Name,Billing Last Name,Billing Phone,Order Total,Shipping Total,Order Status,Line Items',
    '101,سارا,احمدی,09121111111,1500000,50000,processing,"مانتو × 1"',
    '102,رضا,کریمی,09122222222,900000,0,completed,شلوار',
    ',,,,0,0,pending,',
  ].join('\n');
  const r1 = importWooCommerceOrders(d, shopId, { csv });
  assert.deepEqual([r1.created, r1.skipped], [2, 1]);
  const r2 = importWooCommerceOrders(d, shopId, { csv });
  assert.deepEqual([r2.created, r2.duplicates], [0, 2]);
  const dash = d.dashboard(shopId);
  assert.equal(dash.byChannel.website.orders, 2);
  assert.equal(dash.orders.find((o) => o.external_id === '101').stage, 'confirmed');
  assert.equal(dash.orders.find((o) => o.external_id === '102').stage, 'delivered');
  assert.equal(dash.orders.find((o) => o.external_id === '101').financials.total, 1500000);
});

test('telegram/bale bots with mock fetch: inquiry, order, receipt, poll', async () => {
  const { d, shopId } = freshShop();
  importCatalog(d, shopId, { csv: 'نام,کد,قیمت,موجودی\nمانتو آبی,M1,1200000,5' });
  const sent = [];
  const mockFetch = async (url, opts) => {
    sent.push({ url, body: JSON.parse(opts.body) });
    if (url.endsWith('/getUpdates')) {
      return { ok: true, json: async () => ({ ok: true, result: [
        { update_id: 7, message: { chat: { id: 55 }, from: { first_name: 'سارا' }, text: 'قیمت مانتو' } },
      ] }) };
    }
    return { ok: true, json: async () => ({ ok: true, result: {} }) };
  };
  const tg = createBotClient('telegram', { env: { TELEGRAM_BOT_TOKEN: 'test-token' }, fetchFn: mockFetch });
  assert.equal(tg.configured, true);
  const noToken = createBotClient('bale', { env: {}, fetchFn: mockFetch });
  assert.equal((await noToken.sendMessage(1, 'x')).skipped, true);

  const inquiry = await handleBotUpdate(d, shopId, 'telegram',
    { message: { chat: { id: 55 }, from: { first_name: 'سارا' }, text: 'قیمت مانتو' } }, tg);
  assert.equal(inquiry.action, 'price_inquiry');
  assert.match(sent.at(-1).body.text, /مانتو آبی/);

  const order = await handleBotUpdate(d, shopId, 'bale',
    { message: { chat: { id: 77 }, from: { first_name: 'رضا' }, text: 'سفارش مانتو آبی 1200000' } }, tg);
  assert.equal(order.action, 'order');
  const receipt = await handleBotUpdate(d, shopId, 'bale',
    { message: { chat: { id: 77 }, from: { first_name: 'رضا' }, caption: '600000', photo: [{ file_id: 'ph1' }] } }, tg);
  assert.equal(receipt.action, 'receipt');
  const dash = d.dashboard(shopId);
  const o = dash.orders.find((x) => x.id === order.orderId);
  assert.equal(o.payments[0].status, 'pending_review');
  assert.equal(o.payments[0].method, 'bale_wallet');

  const polled = await pollOnce(d, shopId, 'telegram', tg, 0);
  assert.deepEqual([polled.handled, polled.nextOffset], [1, 8]);
});

test('backup creates restorable copy and prunes', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'sy-'));
  const dbFile = path.join(dir, 'app.db');
  const db = openDb(dbFile);
  const d = createDomain(db);
  d.createShop({ name: 'پشتیبان' });
  db.close();
  const r = backupDb(dbFile, path.join(dir, 'backups'), { keep: 1 });
  assert.ok(r.size > 0);
  const restored = openDb(r.target);
  assert.equal(restored.prepare('SELECT COUNT(*) c FROM shops').get().c, 1);
  restored.close();
  fs.rmSync(dir, { recursive: true, force: true });
});

test('http: import endpoints, catalog search, webhook secret', async (t) => {
  const sent = [];
  const mockClient = { configured: true, sendMessage: async (chatId, text) => { sent.push({ chatId, text }); return { ok: true }; } };
  const server = createServer(':memory:', { botClients: { telegram: mockClient } });
  await new Promise((r) => server.listen(0, r));
  t.after(() => server.close());
  const base = `http://127.0.0.1:${server.address().port}`;

  const imp = await (await fetch(`${base}/api/catalog/import`, {
    method: 'POST', headers: { 'Content-Type': 'text/csv' },
    body: 'نام,کد,قیمت,موجودی\nمانتو آبی,M1,1200000,5',
  })).json();
  assert.equal(imp.created, 1);
  const search = await (await fetch(`${base}/api/catalog/search?q=M1`)).json();
  assert.equal(search.results[0].sku, 'M1');
  const woo = await (await fetch(`${base}/api/import/woocommerce`, {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ csv: 'Order ID,Billing Phone,Order Total,Order Status\n201,09123333333,500000,processing' }),
  })).json();
  assert.equal(woo.created, 1);

  process.env.WEBHOOK_SECRET = 's3cret';
  t.after(() => delete process.env.WEBHOOK_SECRET);
  const denied = await fetch(`${base}/api/webhooks/telegram`, {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ message: { chat: { id: 9 }, text: 'قیمت مانتو' } }),
  });
  assert.equal(denied.status, 401);
  const ok = await (await fetch(`${base}/api/webhooks/telegram`, {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'x-telegram-bot-api-secret-token': 's3cret' },
    body: JSON.stringify({ message: { chat: { id: 9 }, from: { first_name: 'مریم' }, text: 'قیمت مانتو' } }),
  })).json();
  assert.equal(ok.action, 'price_inquiry');
  assert.match(sent[0].text, /مانتو آبی/);
});
