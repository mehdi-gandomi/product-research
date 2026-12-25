'use strict';
const { parseSpreadsheet, normalizeText, parseNumber } = require('./csv');

// Header alias lookup: records may use English (WooCommerce) or Persian headers
function pick(rec, aliases) {
  const byNorm = {};
  for (const k of Object.keys(rec)) byNorm[normalizeText(k)] = rec[k];
  for (const a of aliases) {
    const v = byNorm[normalizeText(a)];
    if (v !== undefined && String(v).trim() !== '') return String(v).trim();
  }
  return '';
}

const CATALOG_ALIASES = {
  name: ['name', 'product', 'title', 'نام', 'نام محصول', 'محصول', 'کالا', 'عنوان'],
  sku: ['sku', 'code', 'کد', 'کد محصول', 'شناسه'],
  price: ['price', 'regular price', 'sale price', 'قیمت', 'قیمت فروش', 'مبلغ'],
  stock: ['stock', 'inventory', 'quantity', 'موجودی', 'تعداد'],
  kind: ['kind', 'type', 'نوع'],
  unit: ['unit', 'واحد'],
  source: ['source', 'supplier', 'منبع', 'تأمین‌کننده', 'تامین کننده'],
  date: ['date', 'list date', 'تاریخ', 'تاریخ لیست'],
};

// Import a price catalog from Excel/CSV; upsert by SKU when present, else by name
function importCatalog(d, shopId, input) {
  const { records } = parseSpreadsheet(input);
  let created = 0, updated = 0, skipped = 0;
  const errors = [];
  records.forEach((rec, i) => {
    const name = pick(rec, CATALOG_ALIASES.name);
    if (!name) { skipped++; errors.push({ row: i + 2, error: 'missing name' }); return; }
    const sku = pick(rec, CATALOG_ALIASES.sku) || null;
    const price = parseNumber(pick(rec, CATALOG_ALIASES.price));
    const stockRaw = pick(rec, CATALOG_ALIASES.stock);
    const stock = stockRaw === '' ? null : parseNumber(stockRaw);
    const kind = /service|خدمت/.test(normalizeText(pick(rec, CATALOG_ALIASES.kind))) ? 'service' : 'product';
    const unit = pick(rec, CATALOG_ALIASES.unit) || null;
    const source = pick(rec, CATALOG_ALIASES.source) || null;
    const listDate = pick(rec, CATALOG_ALIASES.date) || null;
    const existing = sku
      ? d.one('SELECT * FROM products WHERE shop_id=? AND sku=?', shopId, sku)
      : d.q('SELECT * FROM products WHERE shop_id=? AND active=1', shopId)
          .find((p) => normalizeText(p.name) === normalizeText(name));
    if (existing) {
      d.run('UPDATE products SET name=?, price=?, stock=?, kind=?, unit=COALESCE(?,unit), catalog_source=COALESCE(?,catalog_source), catalog_date=COALESCE(?,catalog_date) WHERE id=?',
        name, price, kind === 'service' ? null : stock, kind, unit, source, listDate, existing.id);
      updated++;
    } else {
      const createdP = d.addProduct(shopId, { name, sku, price, stock, kind });
      d.run('UPDATE products SET unit=?, catalog_source=?, catalog_date=? WHERE id=?', unit, source, listDate, createdP.id);
      created++;
    }
  });
  d.event(shopId, 'catalog', null, 'imported', { created, updated, skipped });
  return { created, updated, skipped, errors, total: records.length };
}

// Price inquiry over the catalog: token-scored fuzzy match on normalized Persian text
function searchCatalog(d, shopId, query, limit = 5) {
  const qNorm = normalizeText(query);
  const tokens = qNorm.split(' ').filter(Boolean);
  const products = d.q('SELECT id FROM products WHERE shop_id=? AND active=1', shopId)
    .map((p) => d.getProduct(shopId, p.id));
  const scored = products.map((p) => {
    const name = normalizeText(p.name);
    const sku = normalizeText(p.sku || '');
    let score = 0;
    if (sku && qNorm.includes(sku)) score += 100;
    if (name && qNorm.includes(name)) score += 50;
    for (const t of tokens) if (t.length > 1 && name.includes(t)) score += 10;
    return { product: p, score };
  }).filter((s) => s.score > 0).sort((a, b) => b.score - a.score).slice(0, limit);
  return scored.map(({ product: p, score }) => ({
    id: p.id, name: p.name, sku: p.sku, price: p.price, kind: p.kind,
    unit: p.unit || null, catalogSource: p.catalog_source || null, catalogDate: p.catalog_date || null,
    available: p.available, inStock: p.stock == null || p.available > 0, score,
  }));
}
function priceInquiryReply(d, shopId, query) {
  const results = searchCatalog(d, shopId, query);
  if (!results.length) {
    return { results, reply: 'برای این مورد در کاتالوگ چیزی پیدا نکردم؛ پیام شما برای بررسی فروشنده ثبت شد.' };
  }
  const lines = results.map((r) =>
    `• ${r.name}: ${r.price.toLocaleString('fa-IR')} تومان${r.inStock ? '' : ' (ناموجود)'}`);
  return { results, reply: `قیمت‌های کاتالوگ:\n${lines.join('\n')}\nبرای ثبت سفارش همین‌جا پیام بدهید.` };
}

const WOO_ALIASES = {
  externalId: ['order id', 'order number', 'id', 'شماره سفارش', 'شناسه سفارش'],
  firstName: ['billing first name', 'first name', 'نام'],
  lastName: ['billing last name', 'last name', 'نام خانوادگی'],
  phone: ['billing phone', 'phone', 'موبایل', 'تلفن', 'شماره تماس'],
  total: ['order total', 'total', 'مبلغ کل', 'جمع کل', 'مبلغ'],
  shipping: ['shipping total', 'shipping', 'هزینه ارسال'],
  status: ['order status', 'status', 'وضعیت'],
  items: ['line items', 'items', 'products', 'اقلام', 'محصولات'],
  date: ['order date', 'date', 'تاریخ'],
};
const WOO_STATUS_STAGE = {
  pending: 'new', 'on-hold': 'review', processing: 'confirmed', completed: 'delivered',
  cancelled: 'cancelled', refunded: 'cancelled', failed: 'review',
  'در انتظار پرداخت': 'new', 'در حال انجام': 'confirmed', 'تکمیل شده': 'delivered', 'لغو شده': 'cancelled',
};

// Import WooCommerce orders CSV (export from WooCommerce / order-export plugins).
// Idempotent per external order id: re-importing the same file creates nothing new.
function importWooCommerceOrders(d, shopId, input) {
  const { records } = parseSpreadsheet(input);
  let created = 0, duplicates = 0, skipped = 0;
  const errors = [];
  records.forEach((rec, i) => {
    const externalId = pick(rec, WOO_ALIASES.externalId);
    const phone = pick(rec, WOO_ALIASES.phone);
    const total = parseNumber(pick(rec, WOO_ALIASES.total));
    if (!externalId && !phone) { skipped++; errors.push({ row: i + 2, error: 'missing order id and phone' }); return; }
    if (externalId && d.one("SELECT id FROM orders WHERE shop_id=? AND channel_kind='website' AND external_id=?", shopId, externalId)) {
      duplicates++; return;
    }
    const name = [pick(rec, WOO_ALIASES.firstName), pick(rec, WOO_ALIASES.lastName)].filter(Boolean).join(' ') || 'مشتری سایت';
    const items = pick(rec, WOO_ALIASES.items);
    const shipping = parseNumber(pick(rec, WOO_ALIASES.shipping));
    try {
      const order = d.createOrder(shopId, {
        title: items || `سفارش سایت ${externalId || ''}`.trim(),
        amount: Math.max(total - shipping, 0), shippingFee: shipping,
        channelKind: 'website', customerName: name, mobile: phone || undefined,
        externalId: externalId || undefined,
        idempotencyKey: externalId ? `woo:${externalId}` : undefined,
        nextAction: 'بررسی سفارش واردشده از ووکامرس',
        custom: { source: 'woocommerce_csv', woo_status: pick(rec, WOO_ALIASES.status), woo_date: pick(rec, WOO_ALIASES.date) },
      });
      const stage = WOO_STATUS_STAGE[normalizeText(pick(rec, WOO_ALIASES.status))];
      const stages = d.getSetting(shopId, 'stages', []);
      if (stage && stages.includes(stage) && stage !== 'new') d.setStage(shopId, order.id, stage);
      created++;
    } catch (e) {
      skipped++; errors.push({ row: i + 2, error: e.message });
    }
  });
  d.event(shopId, 'import', null, 'woocommerce_csv', { created, duplicates, skipped });
  return { created, duplicates, skipped, errors, total: records.length };
}

module.exports = { importCatalog, searchCatalog, priceInquiryReply, importWooCommerceOrders, pick };
