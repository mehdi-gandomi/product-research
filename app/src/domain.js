'use strict';
const crypto = require('node:crypto');

const CHANNELS = [
  ['instagram', 'اینستاگرام'], ['whatsapp', 'واتساپ'], ['telegram', 'تلگرام'],
  ['bale', 'بله'], ['eitaa', 'ایتا'], ['website', 'سایت'], ['phone', 'تلفن/حضوری'],
];
const BUSINESS_TYPES = {
  retail: { label: 'فروشگاه کالایی/پوشاک', stages: ['new', 'review', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled'], fields: ['color', 'size'] },
  custom_food: { label: 'خوراکی و سفارش سفارشی', stages: ['new', 'review', 'confirmed', 'baking', 'decorating', 'ready', 'delivered', 'cancelled'], fields: ['flavor', 'weight', 'text_on_cake'] },
  services: { label: 'خدمات و نوبت', stages: ['new', 'review', 'confirmed', 'scheduled', 'doing', 'done', 'cancelled'], fields: ['appointment_at', 'provider'] },
  digital: { label: 'دیجیتال/اشتراک', stages: ['new', 'review', 'confirmed', 'delivering', 'delivered', 'cancelled'], fields: ['delivery_email'] },
  wholesale: { label: 'عمده‌فروشی/B2B', stages: ['new', 'review', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled'], fields: ['company', 'tax_id'] },
  other: { label: 'سایر', stages: ['new', 'review', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled'], fields: [] },
};
const STAGE_LABELS = { new: 'جدید', review: 'در حال بررسی', confirmed: 'تأییدشده', preparing: 'آماده‌سازی', baking: 'پخت', decorating: 'تزئین', ready: 'آماده', scheduled: 'زمان‌بندی‌شده', doing: 'در حال انجام', done: 'انجام‌شده', delivering: 'در حال تحویل', shipped: 'ارسال‌شده', delivered: 'تحویل‌شده', cancelled: 'لغوشده' };
const ROLES = { owner: ['*'], admin: ['orders', 'conversations', 'customers', 'products', 'shipping', 'reports'], finance: ['payments', 'reports'], production: ['orders', 'capacity'], support: ['conversations', 'customers'] };

class DomainError extends Error { constructor(msg, code) { super(msg); this.code = code || 'domain'; } }

const normalizeDigits = (s) => String(s || '').replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
function cleanSourceUrl(url) {
  if (!url) return null;
  const u = String(url).trim();
  if (!/^https?:\/\/[^\s]+$/i.test(u)) throw new DomainError('source link must be http(s)', 'source_url');
  return u;
}
function cleanTags(tags) {
  const list = Array.isArray(tags) ? tags : String(tags || '').split(/[,،]/);
  return [...new Set(list.map((t) => String(t).trim()).filter(Boolean))].slice(0, 20);
}
// Parse a pasted order message (from Instagram/WhatsApp/Telegram DM, or typed by hand):
// extracts source link, Iranian mobile, amount (تومان) and a title. No platform access needed.
function parsePastedOrder(text) {
  const raw = String(text || '').trim();
  if (!raw) throw new DomainError('متن سفارش خالی است', 'manual_entry');
  const norm = normalizeDigits(raw);
  const urlMatch = norm.match(/https?:\/\/[^\s]+/i);
  const mobileMatch = norm.replace(/[\s-]/g, '').match(/(?:\+98|0098|0)?(9\d{9})/);
  const amountMatch = norm.match(/([\d][\d,٬.]*)\s*(?:تومان|تومن)/) || norm.match(/(?:مبلغ|قیمت)[:：]?\s*([\d][\d,٬.]*)/);
  const amount = amountMatch ? Number(amountMatch[1].replace(/[,٬.]/g, '')) : 0;
  const titleLine = raw.split(/\n/).map((l) => l.trim()).find((l) => l && !/^https?:\/\//i.test(l)) || 'سفارش دستی';
  return { title: titleLine.slice(0, 120), amount: Number.isFinite(amount) ? amount : 0,
    mobile: mobileMatch ? `0${mobileMatch[1]}` : null,
    sourceUrl: urlMatch ? urlMatch[0].replace(/[).,،]+$/, '') : null, sourceText: raw };
}

function createDomain(db) {
  const q = (sql, ...p) => db.prepare(sql).all(...p);
  const one = (sql, ...p) => db.prepare(sql).get(...p);
  const run = (sql, ...p) => db.prepare(sql).run(...p);
  const tx = (fn) => { db.exec('BEGIN IMMEDIATE'); try { const r = fn(); db.exec('COMMIT'); return r; } catch (e) { db.exec('ROLLBACK'); throw e; } };
  const event = (shopId, entity, entityId, type, payload) =>
    run('INSERT INTO events(shop_id,entity,entity_id,type,payload) VALUES(?,?,?,?,?)', shopId, entity, entityId, type, JSON.stringify(payload || {}));
  const needShop = (shopId) => { const s = one('SELECT * FROM shops WHERE id=?', shopId); if (!s) throw new DomainError('shop not found', 'not_found'); return s; };
  const scoped = (table, shopId, id) => {
    const row = one(`SELECT * FROM ${table} WHERE id=? AND shop_id=?`, id, shopId);
    if (!row) throw new DomainError(`${table} not found in shop`, 'not_found');
    return row;
  };

  function createShop({ name, businessType = 'retail', ownerName = 'مالک' }) {
    if (!BUSINESS_TYPES[businessType]) throw new DomainError('unknown business type');
    return tx(() => {
      const shopId = Number(run('INSERT INTO shops(name,business_type) VALUES(?,?)', name, businessType).lastInsertRowid);
      const ownerId = Number(run('INSERT INTO users(shop_id,name,role) VALUES(?,?,?)', shopId, ownerName, 'owner').lastInsertRowid);
      for (const [kind, label] of CHANNELS) run('INSERT INTO channels(shop_id,kind,label) VALUES(?,?,?)', shopId, kind, label);
      setSetting(shopId, 'stages', BUSINESS_TYPES[businessType].stages);
      setSetting(shopId, 'custom_fields', BUSINESS_TYPES[businessType].fields.map((f) => ({ key: f, label: f })));
      event(shopId, 'shop', shopId, 'created', { businessType });
      return { shop: needShop(shopId), ownerId };
    });
  }
  function setSetting(shopId, key, value) {
    run('INSERT INTO settings(shop_id,key,value) VALUES(?,?,?) ON CONFLICT(shop_id,key) DO UPDATE SET value=excluded.value', shopId, key, JSON.stringify(value));
  }
  function getSetting(shopId, key, fallback) {
    const r = one('SELECT value FROM settings WHERE shop_id=? AND key=?', shopId, key);
    return r ? JSON.parse(r.value) : fallback;
  }
  function can(user, permission) {
    const perms = ROLES[user.role] || [];
    return perms.includes('*') || perms.includes(permission);
  }
  function addTeamMember(shopId, { name, mobile, role = 'admin' }) {
    needShop(shopId); if (!ROLES[role]) throw new DomainError('unknown role');
    const id = Number(run('INSERT INTO users(shop_id,name,mobile,role) VALUES(?,?,?,?)', shopId, name, mobile || null, role).lastInsertRowid);
    return one('SELECT * FROM users WHERE id=?', id);
  }

  // Customers: unified by mobile across channels
  function upsertCustomer(shopId, { name, mobile, tags }) {
    needShop(shopId);
    const clean = String(mobile || '').replace(/\D/g, '');
    if (!clean) throw new DomainError('mobile required');
    const existing = one('SELECT * FROM customers WHERE shop_id=? AND mobile=?', shopId, clean);
    if (existing) {
      run('UPDATE customers SET name=?, tags=? WHERE id=?', name || existing.name, JSON.stringify(tags || JSON.parse(existing.tags)), existing.id);
      return one('SELECT * FROM customers WHERE id=?', existing.id);
    }
    const id = Number(run('INSERT INTO customers(shop_id,name,mobile,tags) VALUES(?,?,?,?)', shopId, name, clean, JSON.stringify(tags || [])).lastInsertRowid);
    event(shopId, 'customer', id, 'created', {});
    return one('SELECT * FROM customers WHERE id=?', id);
  }

  function addConversation(shopId, { channelKind, customerName, mobile, title, lastMessage, ownerUserId, nextAction, tags, externalId }) {
    needShop(shopId);
    if (!CHANNELS.some(([k]) => k === channelKind)) throw new DomainError('unknown channel');
    let customerId = null;
    if (mobile) customerId = upsertCustomer(shopId, { name: customerName || 'مشتری', mobile }).id;
    if (externalId) {
      const existing = one('SELECT * FROM conversations WHERE shop_id=? AND channel_kind=? AND external_id=?', shopId, channelKind, String(externalId));
      if (existing) {
        run("UPDATE conversations SET last_message=?, unread=unread+1, status='open', updated_at=datetime('now') WHERE id=?", lastMessage || existing.last_message, existing.id);
        return scoped('conversations', shopId, existing.id);
      }
    }
    const id = Number(run(`INSERT INTO conversations(shop_id,channel_kind,customer_id,customer_name,title,last_message,owner_user_id,next_action,tags,external_id)
      VALUES(?,?,?,?,?,?,?,?,?,?)`, shopId, channelKind, customerId, customerName || null, title || null, lastMessage || null, ownerUserId || null, nextAction || 'پاسخ به مشتری', JSON.stringify(tags || []), externalId ? String(externalId) : null).lastInsertRowid);
    event(shopId, 'conversation', id, 'created', { channelKind });
    return scoped('conversations', shopId, id);
  }
  function assignConversation(shopId, conversationId, userId, nextAction) {
    scoped('conversations', shopId, conversationId); scoped('users', shopId, userId);
    run('UPDATE conversations SET owner_user_id=?, next_action=COALESCE(?,next_action), unread=0, updated_at=datetime(\'now\') WHERE id=?', userId, nextAction || null, conversationId);
    event(shopId, 'conversation', conversationId, 'assigned', { userId });
    return scoped('conversations', shopId, conversationId);
  }

  function addProduct(shopId, { name, kind = 'product', price = 0, stock = null, minStock = 0, variants = [], sku = null }) {
    needShop(shopId);
    return tx(() => {
      const id = Number(run('INSERT INTO products(shop_id,name,kind,price,stock,min_stock,sku) VALUES(?,?,?,?,?,?,?)', shopId, name, kind, price, kind === 'service' ? null : stock, minStock, sku).lastInsertRowid);
      for (const v of variants) run('INSERT INTO product_variants(shop_id,product_id,label,price,stock) VALUES(?,?,?,?,?)', shopId, id, v.label, v.price ?? null, v.stock ?? null);
      return getProduct(shopId, id);
    });
  }
  function getProduct(shopId, id) {
    const p = scoped('products', shopId, id);
    p.variants = q('SELECT * FROM product_variants WHERE shop_id=? AND product_id=?', shopId, id);
    p.reserved = one("SELECT COALESCE(SUM(qty),0) s FROM reservations WHERE shop_id=? AND product_id=? AND status='active'", shopId, id).s;
    p.available = p.stock == null ? null : p.stock - p.reserved;
    p.low_stock = p.stock != null && p.available <= p.min_stock;
    return p;
  }

  function setCapacity(shopId, stage, day, capacity) {
    needShop(shopId);
    run('INSERT INTO capacity_slots(shop_id,stage,day,capacity) VALUES(?,?,?,?) ON CONFLICT(shop_id,stage,day) DO UPDATE SET capacity=excluded.capacity', shopId, stage, day, capacity);
    return capacityStatus(shopId, stage, day);
  }
  function capacityStatus(shopId, stage, day) {
    const slot = one('SELECT * FROM capacity_slots WHERE shop_id=? AND stage=? AND day=?', shopId, stage, day);
    const used = one("SELECT COALESCE(SUM(qty),0) s FROM reservations WHERE shop_id=? AND stage=? AND status='active' AND date(expires_at)>=date(?)", shopId, stage, day).s;
    return { stage, day, capacity: slot ? slot.capacity : null, used, free: slot ? slot.capacity - used : null };
  }

  function financials(shopId, orderId) {
    const o = scoped('orders', shopId, orderId);
    const paid = one("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE shop_id=? AND order_id=? AND status='approved'", shopId, orderId).s;
    const refunded = one("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE shop_id=? AND order_id=? AND status='refunded'", shopId, orderId).s;
    const total = o.amount + o.shipping_fee;
    const balance = total - paid + refunded;
    const status = o.stage === 'cancelled' && balance < 0 ? 'refund_due'
      : paid === 0 ? 'unpaid' : balance <= 0 ? 'settled' : 'partial';
    return { total, paid, refunded, balance, status };
  }
  function decorateOrder(shopId, o) {
    return { ...o, custom: JSON.parse(o.custom || '{}'), tags: JSON.parse(o.tags || '[]'), financials: financials(shopId, o.id),
      versions: q('SELECT * FROM order_versions WHERE shop_id=? AND order_id=? ORDER BY version', shopId, o.id),
      payments: q('SELECT * FROM payments WHERE shop_id=? AND order_id=? ORDER BY id', shopId, o.id) };
  }

  function createOrder(shopId, input) {
    needShop(shopId);
    const { title, amount = 0, shippingFee = 0, channelKind = 'instagram', customerName, mobile,
      conversationId = null, ownerUserId = null, nextAction = 'بررسی سفارش', dueAt = null,
      custom = {}, items = [], capacityStage = null, capacityDay = null, reserveMinutes = 120, idempotencyKey = null, externalId = null,
      sourceUrl = null, sourceText = null, category = null, tags = [] } = input;
    if (idempotencyKey) {
      const prev = one('SELECT result FROM idempotency_keys WHERE shop_id=? AND key=?', shopId, idempotencyKey);
      if (prev) return decorateOrder(shopId, scoped('orders', shopId, JSON.parse(prev.result).orderId));
    }
    return tx(() => {
      let customerId = null;
      if (mobile) customerId = upsertCustomer(shopId, { name: customerName || 'مشتری', mobile }).id;
      if (conversationId) scoped('conversations', shopId, conversationId);
      // reserve stock first: only one winner for the last item
      for (const item of items) {
        const p = getProduct(shopId, item.productId);
        if (p.stock != null && p.available < (item.qty || 1)) throw new DomainError(`insufficient stock: ${p.name}`, 'stock');
      }
      if (capacityStage && capacityDay) {
        const c = capacityStatus(shopId, capacityStage, capacityDay);
        if (c.capacity != null && c.free < 1) throw new DomainError(`capacity full: ${capacityStage}`, 'capacity');
      }
      const orderId = Number(run(`INSERT INTO orders(shop_id,customer_id,conversation_id,channel_kind,title,amount,shipping_fee,owner_user_id,next_action,due_at,custom,external_id,source_url,source_text,category,tags)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)`, shopId, customerId, conversationId, channelKind, title, amount, shippingFee, ownerUserId, nextAction, dueAt, JSON.stringify(custom), externalId ? String(externalId) : null, cleanSourceUrl(sourceUrl), sourceText || null, category || null, JSON.stringify(cleanTags(tags))).lastInsertRowid);
      run('INSERT INTO order_versions(shop_id,order_id,version,snapshot,status) VALUES(?,?,?,?,?)',
        shopId, orderId, 1, JSON.stringify({ title, amount, shippingFee, custom }), 'confirmed');
      const expires = new Date(Date.now() + reserveMinutes * 60000).toISOString();
      for (const item of items) run('INSERT INTO reservations(shop_id,order_id,product_id,variant_id,qty,expires_at) VALUES(?,?,?,?,?,?)',
        shopId, orderId, item.productId, item.variantId || null, item.qty || 1, expires);
      if (capacityStage) run('INSERT INTO reservations(shop_id,order_id,stage,qty,expires_at) VALUES(?,?,?,?,?)',
        shopId, orderId, capacityStage, 1, capacityDay ? `${capacityDay}T23:59:59.000Z` : expires);
      if (idempotencyKey) run('INSERT INTO idempotency_keys(shop_id,key,result) VALUES(?,?,?)', shopId, idempotencyKey, JSON.stringify({ orderId }));
      event(shopId, 'order', orderId, 'created', { channelKind });
      return decorateOrder(shopId, scoped('orders', shopId, orderId));
    });
  }

  function convertConversation(shopId, conversationId, orderInput) {
    const conv = scoped('conversations', shopId, conversationId);
    const order = createOrder(shopId, { ...orderInput, conversationId, channelKind: conv.channel_kind,
      customerName: orderInput.customerName || conv.customer_name });
    run("UPDATE conversations SET status='converted', unread=0 WHERE id=?", conversationId);
    event(shopId, 'conversation', conversationId, 'converted', { orderId: order.id });
    return order;
  }

  function changeOrder(shopId, orderId, changes) {
    const o = scoped('orders', shopId, orderId);
    return tx(() => {
      const version = o.current_version + 1;
      const snapshot = { title: changes.title ?? o.title, amount: changes.amount ?? o.amount,
        shippingFee: changes.shippingFee ?? o.shipping_fee, custom: changes.custom ?? JSON.parse(o.custom) };
      run('INSERT INTO order_versions(shop_id,order_id,version,snapshot,status) VALUES(?,?,?,?,?)',
        shopId, orderId, version, JSON.stringify(snapshot), 'pending');
      event(shopId, 'order', orderId, 'change_proposed', { version });
      return decorateOrder(shopId, scoped('orders', shopId, orderId));
    });
  }
  function confirmVersion(shopId, orderId, version) {
    const v = one('SELECT * FROM order_versions WHERE shop_id=? AND order_id=? AND version=?', shopId, orderId, version);
    if (!v) throw new DomainError('version not found', 'not_found');
    const s = JSON.parse(v.snapshot);
    return tx(() => {
      run("UPDATE order_versions SET status='superseded' WHERE shop_id=? AND order_id=? AND status='confirmed'", shopId, orderId);
      run("UPDATE order_versions SET status='confirmed' WHERE id=?", v.id);
      run('UPDATE orders SET title=?, amount=?, shipping_fee=?, custom=?, current_version=?, updated_at=datetime(\'now\') WHERE id=?',
        s.title, s.amount, s.shippingFee, JSON.stringify(s.custom || {}), version, orderId);
      event(shopId, 'order', orderId, 'version_confirmed', { version });
      return decorateOrder(shopId, scoped('orders', shopId, orderId));
    });
  }

  function addPayment(shopId, orderId, { amount, method = 'card_to_card', receiptHash = null, idempotencyKey = null, approve = false }) {
    scoped('orders', shopId, orderId);
    if (!(amount > 0)) throw new DomainError('amount must be positive');
    if (idempotencyKey) {
      const prev = one('SELECT * FROM payments WHERE shop_id=? AND idempotency_key=?', shopId, idempotencyKey);
      if (prev) return { payment: prev, duplicate: true, financials: financials(shopId, orderId) };
    }
    const dupReceipt = receiptHash
      ? one('SELECT * FROM payments WHERE shop_id=? AND receipt_hash=? AND order_id<>?', shopId, receiptHash, orderId) : null;
    const id = Number(run('INSERT INTO payments(shop_id,order_id,amount,method,status,receipt_hash,idempotency_key) VALUES(?,?,?,?,?,?,?)',
      shopId, orderId, amount, method, approve ? 'approved' : 'pending_review', receiptHash, idempotencyKey).lastInsertRowid);
    event(shopId, 'payment', id, 'created', { orderId, amount, method, duplicateReceipt: !!dupReceipt });
    return { payment: one('SELECT * FROM payments WHERE id=?', id), duplicateReceipt: !!dupReceipt, financials: financials(shopId, orderId) };
  }
  function reviewPayment(shopId, paymentId, decision) {
    const p = scoped('payments', shopId, paymentId);
    if (!['approved', 'rejected', 'refunded'].includes(decision)) throw new DomainError('bad decision');
    run('UPDATE payments SET status=? WHERE id=?', decision, paymentId);
    event(shopId, 'payment', paymentId, decision, { orderId: p.order_id });
    return { payment: one('SELECT * FROM payments WHERE id=?', paymentId), financials: financials(shopId, p.order_id) };
  }
  function refund(shopId, orderId, amount, method = 'card_to_card') {
    const f = financials(shopId, orderId);
    if (amount > f.paid - f.refunded) throw new DomainError('refund exceeds paid', 'finance');
    const id = Number(run('INSERT INTO payments(shop_id,order_id,amount,method,status) VALUES(?,?,?,?,?)',
      shopId, orderId, amount, method, 'refunded').lastInsertRowid);
    event(shopId, 'payment', id, 'refunded', { orderId, amount });
    return { payment: one('SELECT * FROM payments WHERE id=?', id), financials: financials(shopId, orderId) };
  }

  function setStage(shopId, orderId, stage, nextAction) {
    const stages = getSetting(shopId, 'stages', []);
    if (stages.length && !stages.includes(stage)) throw new DomainError('unknown stage');
    scoped('orders', shopId, orderId);
    return tx(() => {
      run('UPDATE orders SET stage=?, next_action=COALESCE(?,next_action), updated_at=datetime(\'now\') WHERE id=?', stage, nextAction || null, orderId);
      if (stage === 'cancelled') run("UPDATE reservations SET status='released' WHERE shop_id=? AND order_id=? AND status='active'", shopId, orderId);
      if (stage === 'delivered') run("UPDATE reservations SET status='consumed' WHERE shop_id=? AND order_id=? AND status='active'", shopId, orderId);
      event(shopId, 'order', orderId, 'stage', { stage });
      return decorateOrder(shopId, scoped('orders', shopId, orderId));
    });
  }
  function setShipping(shopId, orderId, { status, trackingCode }) {
    scoped('orders', shopId, orderId);
    run('UPDATE orders SET shipping_status=?, tracking_code=COALESCE(?,tracking_code) WHERE id=?', status, trackingCode || null, orderId);
    event(shopId, 'order', orderId, 'shipping', { status, trackingCode });
    return decorateOrder(shopId, scoped('orders', shopId, orderId));
  }
  function releaseExpiredReservations(shopId, now = new Date().toISOString()) {
    const r = run("UPDATE reservations SET status='expired' WHERE shop_id=? AND status='active' AND expires_at IS NOT NULL AND expires_at<?", shopId, now);
    return Number(r.changes);
  }

  function dashboard(shopId) {
    needShop(shopId);
    releaseExpiredReservations(shopId);
    const orders = q('SELECT * FROM orders WHERE shop_id=? ORDER BY id DESC', shopId).map((o) => decorateOrder(shopId, o));
    const today = new Date().toISOString().slice(0, 10);
    const queues = {
      new: orders.filter((o) => o.stage === 'new'),
      review: orders.filter((o) => o.stage === 'review' || o.payments.some((p) => p.status === 'pending_review')),
      today: orders.filter((o) => o.due_at && o.due_at.slice(0, 10) === today && !['delivered', 'cancelled'].includes(o.stage)),
      overdue: orders.filter((o) => o.due_at && o.due_at.slice(0, 10) < today && !['delivered', 'cancelled'].includes(o.stage)),
      debtors: orders.filter((o) => o.financials.balance > 0 && o.stage !== 'cancelled'),
    };
    const byChannel = {};
    for (const [kind, label] of CHANNELS) {
      const list = orders.filter((o) => o.channel_kind === kind);
      byChannel[kind] = { label, orders: list.length, sales: list.filter((o) => o.stage !== 'cancelled').reduce((s, o) => s + o.financials.total, 0),
        conversations: one('SELECT COUNT(*) c FROM conversations WHERE shop_id=? AND channel_kind=?', shopId, kind).c };
    }
    return { queues: Object.fromEntries(Object.entries(queues).map(([k, v]) => [k, v.length])),
      orders, byChannel,
      conversations: q('SELECT * FROM conversations WHERE shop_id=? ORDER BY unread DESC, id DESC', shopId),
      products: q('SELECT id FROM products WHERE shop_id=? AND active=1', shopId).map((p) => getProduct(shopId, p.id)),
      customers: q('SELECT * FROM customers WHERE shop_id=? ORDER BY id DESC', shopId),
      team: q('SELECT * FROM users WHERE shop_id=?', shopId),
      templates: q('SELECT * FROM reply_templates WHERE shop_id=?', shopId),
      settings: { stages: getSetting(shopId, 'stages', []), customFields: getSetting(shopId, 'custom_fields', []) },
      shop: needShop(shopId) };
  }
  function report(shopId) {
    const d = dashboard(shopId);
    const active = d.orders.filter((o) => o.stage !== 'cancelled');
    const byAdmin = {};
    for (const o of active) { const k = o.owner_user_id || 'unassigned'; byAdmin[k] = (byAdmin[k] || 0) + 1; }
    const convTotal = d.conversations.length;
    const converted = d.conversations.filter((c) => c.status === 'converted').length;
    return { orders: active.length, sales: active.reduce((s, o) => s + o.financials.total, 0),
      received: active.reduce((s, o) => s + o.financials.paid - o.financials.refunded, 0),
      debt: d.orders.filter((o) => o.financials.balance > 0).reduce((s, o) => s + o.financials.balance, 0),
      byChannel: d.byChannel, byAdmin, conversionRate: convTotal ? converted / convTotal : 0 };
  }
  function exportCsv(shopId) {
    const rows = [['id', 'channel', 'title', 'stage', 'total', 'paid', 'balance', 'tracking']];
    for (const o of dashboard(shopId).orders) rows.push([o.id, o.channel_kind, o.title, o.stage, o.financials.total, o.financials.paid, o.financials.balance, o.tracking_code || '']);
    return rows.map((r) => r.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\n');
  }
  function addTemplate(shopId, title, body) {
    const id = Number(run('INSERT INTO reply_templates(shop_id,title,body) VALUES(?,?,?)', shopId, title, body).lastInsertRowid);
    return one('SELECT * FROM reply_templates WHERE id=?', id);
  }

  // Manual entry without Telegram/Instagram: paste order text and/or source link.
  // Explicit fields in input override parsed values; manual category/tags are kept as set.
  function manualEntry(shopId, input = {}) {
    const parsed = input.text ? parsePastedOrder(input.text) : {};
    const order = createOrder(shopId, {
      title: input.title || parsed.title || 'سفارش دستی',
      amount: input.amount ?? parsed.amount ?? 0,
      shippingFee: input.shippingFee || 0,
      channelKind: input.channelKind || 'phone',
      customerName: input.customerName, mobile: input.mobile || parsed.mobile,
      sourceUrl: input.sourceUrl || parsed.sourceUrl, sourceText: parsed.sourceText || input.text || null,
      category: input.category || null, tags: input.tags || [],
      nextAction: input.nextAction || 'بررسی سفارش دستی', custom: input.custom || {},
    });
    event(shopId, 'order', order.id, 'manual_entry', { hasSource: !!order.source_url });
    return order;
  }
  // Manual panel controls: edit category/tags/source link by hand (never overwritten by bots/imports).
  function updateOrderMeta(shopId, orderId, { category, tags, sourceUrl } = {}) {
    const o = scoped('orders', shopId, orderId);
    run("UPDATE orders SET category=?, tags=?, source_url=?, updated_at=datetime('now') WHERE id=?",
      category === undefined ? o.category : (category || null),
      JSON.stringify(tags === undefined ? JSON.parse(o.tags || '[]') : cleanTags(tags)),
      sourceUrl === undefined ? o.source_url : cleanSourceUrl(sourceUrl), orderId);
    event(shopId, 'order', orderId, 'meta_edited', { category: category ?? o.category });
    return decorateOrder(shopId, scoped('orders', shopId, orderId));
  }

  function repeatOrder(shopId, orderId) {
    const o = scoped('orders', shopId, orderId);
    const customer = o.customer_id ? one('SELECT * FROM customers WHERE shop_id=? AND id=?', shopId, o.customer_id) : null;
    const order = createOrder(shopId, { title: o.title, amount: o.amount, shippingFee: o.shipping_fee,
      channelKind: o.channel_kind, customerName: customer?.name, mobile: customer?.mobile,
      ownerUserId: o.owner_user_id, nextAction: 'تأیید سفارش تکراری', custom: JSON.parse(o.custom || '{}'),
      sourceUrl: o.source_url, sourceText: o.source_text, category: o.category, tags: JSON.parse(o.tags || '[]') });
    event(shopId, 'order', order.id, 'repeated_from', { fromOrderId: orderId });
    return order;
  }
  // Reminders/outbox: one row per order+kind+day, so a reminder never goes twice.
  function generateReminders(shopId, today = new Date().toISOString().slice(0, 10)) {
    needShop(shopId); releaseExpiredReservations(shopId);
    const orders = q('SELECT * FROM orders WHERE shop_id=?', shopId);
    let created = 0;
    for (const o of orders) {
      if (['delivered', 'cancelled'].includes(o.stage)) continue;
      const f = financials(shopId, o.id);
      const kinds = [];
      if (o.due_at && o.due_at.slice(0, 10) < today) kinds.push('overdue');
      else if (o.due_at && o.due_at.slice(0, 10) === today) kinds.push('due_today');
      if (f.balance > 0) kinds.push('balance_due');
      if (o.payments?.some?.((x) => x.status === 'pending_review')) kinds.push('receipt_review');
      const pending = one("SELECT COUNT(*) c FROM payments WHERE shop_id=? AND order_id=? AND status='pending_review'", shopId, o.id).c;
      if (pending && !kinds.includes('receipt_review')) kinds.push('receipt_review');
      for (const kind of kinds) {
        const r = run('INSERT OR IGNORE INTO outbox(shop_id,kind,entity_id,dedupe_key,payload) VALUES(?,?,?,?,?)',
          shopId, kind, o.id, `${kind}:${o.id}:${today}`,
          JSON.stringify({ orderId: o.id, title: o.title, balance: f.balance, dueAt: o.due_at, nextAction: o.next_action }));
        created += Number(r.changes);
      }
    }
    return { created, pending: q("SELECT * FROM outbox WHERE shop_id=? AND status='pending' ORDER BY id", shopId) };
  }
  // Daily financial audit: recompute every balance from payments; flag anomalies.
  function financialAudit(shopId) {
    needShop(shopId);
    const issues = [];
    for (const o of q('SELECT * FROM orders WHERE shop_id=?', shopId)) {
      const f = financials(shopId, o.id);
      if (f.paid - f.refunded > f.total) issues.push({ orderId: o.id, kind: 'overpaid', ...f });
      if (f.refunded > f.paid) issues.push({ orderId: o.id, kind: 'refund_exceeds_paid', ...f });
      if (o.stage === 'delivered' && f.balance > 0) issues.push({ orderId: o.id, kind: 'delivered_with_balance', ...f });
    }
    const dupReceipts = q(`SELECT receipt_hash, COUNT(*) c FROM payments WHERE shop_id=? AND receipt_hash IS NOT NULL
      GROUP BY receipt_hash HAVING c>1`, shopId);
    for (const d of dupReceipts) issues.push({ kind: 'duplicate_receipt', receiptHash: d.receipt_hash, count: d.c });
    return { ok: issues.length === 0, issues, checkedAt: new Date().toISOString() };
  }
  function receiptHash(buffer) { return crypto.createHash('sha256').update(buffer).digest('hex'); }

  return { db, q, one, run, tx, event, needShop, scoped, createShop, setSetting, getSetting, can, addTeamMember, upsertCustomer, addConversation,
    assignConversation, addProduct, getProduct, setCapacity, capacityStatus, createOrder,
    convertConversation, changeOrder, confirmVersion, addPayment, reviewPayment, refund,
    setStage, setShipping, releaseExpiredReservations, dashboard, report, exportCsv, addTemplate,
    financials, receiptHash, repeatOrder, manualEntry, updateOrderMeta, generateReminders, financialAudit, CHANNELS, BUSINESS_TYPES, STAGE_LABELS };
}
module.exports = { createDomain, DomainError, CHANNELS, BUSINESS_TYPES, STAGE_LABELS, parsePastedOrder };
