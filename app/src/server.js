'use strict';
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const { openDb } = require('./db');
const { createDomain, DomainError } = require('./domain');
const { seed } = require('./seed');

function createServer(dbFile) {
  const db = openDb(dbFile || process.env.DB_FILE || path.join(__dirname, '..', 'data', 'sefareshyar.db'));
  const shopId = seed(db);
  const d = createDomain(db);
  const send = (res, code, body, type = 'application/json; charset=utf-8') => {
    res.writeHead(code, { 'Content-Type': type, 'X-Content-Type-Options': 'nosniff' });
    res.end(type.startsWith('application/json') ? JSON.stringify(body) : body);
  };
  const readBody = (req) => new Promise((resolve) => {
    let data = ''; req.on('data', (c) => { data += c; if (data.length > 1e6) req.destroy(); });
    req.on('end', () => { try { resolve(data ? JSON.parse(data) : {}); } catch { resolve({}); } });
  });

  return http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    const p = url.pathname;
    try {
      if (p === '/' || p === '/index.html') return send(res, 200, fs.readFileSync(path.join(__dirname, '..', 'public', 'index.html'), 'utf8'), 'text/html; charset=utf-8');
      if (p === '/app.js') return send(res, 200, fs.readFileSync(path.join(__dirname, '..', 'public', 'app.js'), 'utf8'), 'text/javascript; charset=utf-8');
      if (p === '/styles.css') return send(res, 200, fs.readFileSync(path.join(__dirname, '..', 'public', 'styles.css'), 'utf8'), 'text/css; charset=utf-8');
      if (p === '/api/health') return send(res, 200, { ok: true });
      if (p === '/api/dashboard' && req.method === 'GET') return send(res, 200, d.dashboard(shopId));
      if (p === '/api/report' && req.method === 'GET') return send(res, 200, d.report(shopId));
      if (p === '/api/export.csv' && req.method === 'GET') return send(res, 200, d.exportCsv(shopId), 'text/csv; charset=utf-8');
      const body = req.method === 'POST' ? await readBody(req) : {};
      const m = (re) => p.match(re);
      let match;
      if (p === '/api/orders' && req.method === 'POST') return send(res, 201, d.createOrder(shopId, body));
      if ((match = m(/^\/api\/orders\/(\d+)\/stage$/))) return send(res, 200, d.setStage(shopId, +match[1], body.stage, body.nextAction));
      if ((match = m(/^\/api\/orders\/(\d+)\/change$/))) return send(res, 200, d.changeOrder(shopId, +match[1], body));
      if ((match = m(/^\/api\/orders\/(\d+)\/confirm-version$/))) return send(res, 200, d.confirmVersion(shopId, +match[1], body.version));
      if ((match = m(/^\/api\/orders\/(\d+)\/payments$/))) return send(res, 201, d.addPayment(shopId, +match[1], body));
      if ((match = m(/^\/api\/orders\/(\d+)\/refund$/))) return send(res, 200, d.refund(shopId, +match[1], body.amount, body.method));
      if ((match = m(/^\/api\/orders\/(\d+)\/shipping$/))) return send(res, 200, d.setShipping(shopId, +match[1], body));
      if ((match = m(/^\/api\/payments\/(\d+)\/review$/))) return send(res, 200, d.reviewPayment(shopId, +match[1], body.decision));
      if (p === '/api/conversations' && req.method === 'POST') return send(res, 201, d.addConversation(shopId, body));
      if ((match = m(/^\/api\/conversations\/(\d+)\/convert$/))) return send(res, 201, d.convertConversation(shopId, +match[1], body));
      if ((match = m(/^\/api\/conversations\/(\d+)\/assign$/))) return send(res, 200, d.assignConversation(shopId, +match[1], body.userId, body.nextAction));
      if (p === '/api/products' && req.method === 'POST') return send(res, 201, d.addProduct(shopId, body));
      if (p === '/api/customers' && req.method === 'POST') return send(res, 201, d.upsertCustomer(shopId, body));
      if (p === '/api/team' && req.method === 'POST') return send(res, 201, d.addTeamMember(shopId, body));
      if (p === '/api/templates' && req.method === 'POST') return send(res, 201, d.addTemplate(shopId, body.title, body.body));
      if (p === '/api/capacity' && req.method === 'POST') return send(res, 200, d.setCapacity(shopId, body.stage, body.day, body.capacity));
      if (p === '/api/settings' && req.method === 'POST') { d.setSetting(shopId, body.key, body.value); return send(res, 200, { ok: true }); }
      // Public customer order form (no account): creates a conversation + order in review queue
      if (p === '/api/public/order' && req.method === 'POST') {
        const conv = d.addConversation(shopId, { channelKind: body.channelKind || 'website', customerName: body.customerName, mobile: body.mobile, title: 'فرم سفارش مشتری', lastMessage: body.title, nextAction: 'بررسی فرم سفارش' });
        const order = d.convertConversation(shopId, conv.id, { title: body.title, amount: body.amount || 0, customerName: body.customerName, mobile: body.mobile, custom: body.custom || {} });
        d.setStage(shopId, order.id, 'review', 'تأیید سفارش فرم مشتری');
        return send(res, 201, { orderId: order.id, message: 'سفارش شما ثبت شد و در صف بررسی فروشگاه قرار گرفت.' });
      }
      return send(res, 404, { error: 'not found' });
    } catch (e) {
      return send(res, e instanceof DomainError ? 400 : 500, { error: e.message, code: e.code || 'server' });
    }
  });
}
if (require.main === module) {
  const port = process.env.PORT || 3000;
  createServer().listen(port, () => console.log(`Sefaresh Yar: http://localhost:${port}`));
}
module.exports = { createServer };
