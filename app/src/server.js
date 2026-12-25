'use strict';
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const { openDb } = require('./db');
const { createDomain, DomainError } = require('./domain');
const { seed } = require('./seed');
const { importCatalog, searchCatalog, priceInquiryReply, importWooCommerceOrders } = require('./integrations');
const { createBotClient, handleBotUpdate, BOT_PROVIDERS } = require('./bots');
const { llmStatus, setLlmConfig, testLlmConnection, analyzeOrderText } = require('./llm');
const { sttStatus, setSttConfig, testSttConnection, transcribeAudio } = require('./stt');
const ig = require('./instagram');

function createServer(dbFile, opts = {}) {
  const db = openDb(dbFile || process.env.DB_FILE || path.join(__dirname, '..', 'data', 'sefareshyar.db'));
  const shopId = seed(db);
  const d = createDomain(db);
  const send = (res, code, body, type = 'application/json; charset=utf-8') => {
    res.writeHead(code, { 'Content-Type': type, 'X-Content-Type-Options': 'nosniff',
      'X-Frame-Options': 'DENY', 'Referrer-Policy': 'no-referrer',
      'Content-Security-Policy': "default-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data:" });
    res.end(type.startsWith('application/json') ? JSON.stringify(body) : body);
  };
  const readRaw = (req) => new Promise((resolve) => {
    let data = ''; req.on('data', (c) => { data += c; if (data.length > 25e6) req.destroy(); });
    req.on('end', () => resolve(data));
  });
  const readBody = async (req) => {
    const data = await readRaw(req);
    if ((req.headers['content-type'] || '').includes('text/csv')) return { csv: data };
    try { return data ? JSON.parse(data) : {}; } catch { return {}; }
  };
  // Simple per-IP rate limit for public + webhook routes
  const hits = new Map();
  const rateLimited = (req) => {
    const key = req.socket.remoteAddress || 'unknown';
    const now = Date.now();
    const list = (hits.get(key) || []).filter((ts) => now - ts < 60000);
    list.push(now); hits.set(key, list);
    return list.length > Number(process.env.RATE_LIMIT_PER_MIN || 120);
  };

  return http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    const p = url.pathname;
    try {
      if (p === '/' || p === '/index.html') return send(res, 200, fs.readFileSync(path.join(__dirname, '..', 'public', 'index.html'), 'utf8'), 'text/html; charset=utf-8');
      if (p === '/app.js') return send(res, 200, fs.readFileSync(path.join(__dirname, '..', 'public', 'app.js'), 'utf8'), 'text/javascript; charset=utf-8');
      if (p === '/styles.css') return send(res, 200, fs.readFileSync(path.join(__dirname, '..', 'public', 'styles.css'), 'utf8'), 'text/css; charset=utf-8');
      if (p === '/api/health') return send(res, 200, { ok: true,
        bots: Object.fromEntries(Object.keys(BOT_PROVIDERS).map((k) => [k, createBotClient(k, opts).configured])),
        instagram: Boolean(process.env.INSTAGRAM_ACCESS_TOKEN) });
      // Instagram webhook: GET verification handshake + POST events (official Meta API).
      // Signature checked with INSTAGRAM_APP_SECRET from .env when set.
      if (p === '/api/webhooks/instagram' && req.method === 'GET') {
        const v = ig.verifyWebhook(Object.fromEntries(url.searchParams), opts.env || process.env);
        return v.ok ? send(res, 200, v.challenge, 'text/plain; charset=utf-8')
          : send(res, 403, { error: 'verify token mismatch' });
      }
      if (p === '/api/webhooks/instagram' && req.method === 'POST') {
        if (rateLimited(req)) return send(res, 429, { error: 'rate limited' });
        const raw = await readRaw(req);
        const env = opts.env || process.env;
        if (env.INSTAGRAM_APP_SECRET) {
          const sig = ig.verifySignature(raw, req.headers['x-hub-signature-256'], env);
          if (!sig.ok) return send(res, 401, { error: 'bad signature' });
        }
        let parsed = {}; try { parsed = JSON.parse(raw || '{}'); } catch { return send(res, 400, { error: 'bad json' }); }
        const client = opts.igClient || ig.createIgClient({ env, fetchFn: opts.igFetch });
        return send(res, 200, await ig.handleIgWebhook(d, shopId, parsed, client, { env, llmFetch: opts.llmFetch }));
      }
      // Optional admin token: when ADMIN_TOKEN is set, every /api route except
      // health, public form and webhooks requires it (header x-admin-token).
      const adminToken = opts.adminToken ?? process.env.ADMIN_TOKEN;
      if (adminToken && p.startsWith('/api/') && p !== '/api/health'
          && p !== '/api/public/order' && !p.startsWith('/api/webhooks/')
          && req.headers['x-admin-token'] !== adminToken) return send(res, 401, { error: 'admin token required' });
      if (p === '/api/dashboard' && req.method === 'GET') return send(res, 200, d.dashboard(shopId));
      if (p === '/api/instagram' && req.method === 'GET') return send(res, 200, ig.igStatus(d, shopId, opts.env || process.env));
      // LLM management: keys stay in .env; panel only sees configured status
      if (p === '/api/llm' && req.method === 'GET') return send(res, 200, llmStatus(d, shopId));
      if (p === '/api/stt' && req.method === 'GET') return send(res, 200, sttStatus(d, shopId));
      if (p === '/api/reminders' && req.method === 'GET') return send(res, 200, d.generateReminders(shopId));
      if (p === '/api/audit' && req.method === 'GET') return send(res, 200, d.financialAudit(shopId));
      if (p === '/api/report' && req.method === 'GET') return send(res, 200, d.report(shopId));
      if (p === '/api/export.csv' && req.method === 'GET') return send(res, 200, d.exportCsv(shopId), 'text/csv; charset=utf-8');
      const body = req.method === 'POST' ? await readBody(req) : {};
      const m = (re) => p.match(re);
      let match;
      if (p === '/api/orders' && req.method === 'POST') return send(res, 201, d.createOrder(shopId, body));
      // Manual entry: paste order text / source link, no Telegram/Instagram needed
      if (p === '/api/orders/manual' && req.method === 'POST') return send(res, 201, d.manualEntry(shopId, body));
      if ((match = m(/^\/api\/orders\/(\d+)\/meta$/))) return send(res, 200, d.updateOrderMeta(shopId, +match[1], body));
      if (p === '/api/llm/config' && req.method === 'POST') return send(res, 200, setLlmConfig(d, shopId, body));
      if (p === '/api/llm/test' && req.method === 'POST') return send(res, 200, await testLlmConnection(d, shopId, opts.llmFetch));
      // AI analysis of pasted order text, offline fallback when no key
      if (p === '/api/orders/analyze' && req.method === 'POST') return send(res, 200, await analyzeOrderText(d, shopId, body.text || '', opts.llmFetch));
      // Optional STT (TinyASR local / Whisper API): voice -> transcript -> order draft, manual fallback
      if (p === '/api/stt/config' && req.method === 'POST') return send(res, 200, setSttConfig(d, shopId, body));
      if (p === '/api/stt/test' && req.method === 'POST') return send(res, 200, await testSttConnection(d, shopId, opts.sttFetch));
      if (p === '/api/orders/transcribe' && req.method === 'POST') {
        const t = await transcribeAudio(d, shopId, body, opts.sttFetch, opts.sttExec);
        const draft = t.text ? await analyzeOrderText(d, shopId, t.text, opts.llmFetch) : null;
        return send(res, 200, { ...t, draft });
      }
      if ((match = m(/^\/api\/orders\/(\d+)\/repeat$/))) return send(res, 201, d.repeatOrder(shopId, +match[1]));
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
      // Integrations: catalog import + price inquiry, WooCommerce CSV import
      if (p === '/api/catalog/import' && req.method === 'POST') return send(res, 200, importCatalog(d, shopId, body));
      if (p === '/api/catalog/search' && req.method === 'GET') return send(res, 200, { results: searchCatalog(d, shopId, url.searchParams.get('q') || '') });
      if (p === '/api/price-inquiry' && req.method === 'POST') return send(res, 200, priceInquiryReply(d, shopId, body.query || ''));
      if (p === '/api/import/woocommerce' && req.method === 'POST') return send(res, 200, importWooCommerceOrders(d, shopId, body));
      // Instagram automation panel API (tokens never leave .env)
      if (p === '/api/instagram/rules' && req.method === 'POST') return send(res, 201, ig.saveRule(d, shopId, body));
      if ((match = m(/^\/api\/instagram\/rules\/(\d+)\/delete$/))) return send(res, 200, ig.deleteRule(d, shopId, +match[1]));
      if (p === '/api/instagram/flows' && req.method === 'POST') return send(res, 201, ig.saveFlow(d, shopId, body));
      if ((match = m(/^\/api\/instagram\/flows\/(\d+)\/delete$/))) return send(res, 200, ig.deleteFlow(d, shopId, +match[1]));
      if (p === '/api/instagram/settings' && req.method === 'POST') return send(res, 200, ig.setIgSettings(d, shopId, body));
      if ((match = m(/^\/api\/instagram\/conversations\/(\d+)\/(pause|resume)$/)))
        return send(res, 200, ig.setAutomationPaused(d, shopId, +match[1], match[2] === 'pause'));
      if (p === '/api/instagram/simulate' && req.method === 'POST')
        return send(res, 200, await ig.simulate(d, shopId, body, { llmFetch: opts.llmFetch }));
      // Bot webhooks (Telegram / Bale). Secret header checked when WEBHOOK_SECRET is set.
      if ((match = m(/^\/api\/webhooks\/(telegram|bale)$/)) && req.method === 'POST') {
        if (rateLimited(req)) return send(res, 429, { error: 'rate limited' });
        const secret = process.env.WEBHOOK_SECRET;
        if (secret && req.headers['x-telegram-bot-api-secret-token'] !== secret
            && req.headers['x-webhook-secret'] !== secret) return send(res, 401, { error: 'bad webhook secret' });
        const client = opts.botClients?.[match[1]] || createBotClient(match[1], opts);
        return send(res, 200, await handleBotUpdate(d, shopId, match[1], body, client));
      }
      // Public customer order form (no account): creates a conversation + order in review queue
      if (p === '/api/public/order' && req.method === 'POST') {
        if (rateLimited(req)) return send(res, 429, { error: 'rate limited' });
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
  const host = process.env.HOST || '0.0.0.0';
  const server = createServer();
  server.listen(port, host, () => console.log(`Sefaresh Yar: http://${host}:${port}`));
  for (const sig of ['SIGTERM', 'SIGINT']) process.on(sig, () => server.close(() => process.exit(0)));
}
module.exports = { createServer };
