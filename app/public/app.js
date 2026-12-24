'use strict';
const fa = (n) => Number(n || 0).toLocaleString('fa-IR');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const CHANNEL_LABEL = { instagram: 'اینستاگرام', whatsapp: 'واتساپ', telegram: 'تلگرام', bale: 'بله', eitaa: 'ایتا', website: 'سایت', phone: 'تلفن' };
const STAGE_LABEL = { new: 'جدید', review: 'در حال بررسی', confirmed: 'تأییدشده', preparing: 'آماده‌سازی', baking: 'پخت', decorating: 'تزئین', ready: 'آماده', scheduled: 'زمان‌بندی', doing: 'در حال انجام', done: 'انجام‌شده', delivering: 'تحویل', shipped: 'ارسال‌شده', delivered: 'تحویل‌شده', cancelled: 'لغوشده' };
let data = null; let tab = 'today';
const main = document.getElementById('main');
function toast(msg) { document.getElementById('toast').innerHTML = `<span>${esc(msg)}</span>`; setTimeout(() => document.getElementById('toast').innerHTML = '', 2600); }
async function api(path, body) {
  const r = await fetch(path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : undefined);
  const j = await r.json(); if (!r.ok) throw new Error(j.error || 'خطا'); return j;
}
async function load() { data = await api('/api/dashboard'); document.getElementById('shopName').textContent = data.shop.name; render(); }
function orderCard(o) {
  const f = o.financials;
  return `<article class="card">
    <div class="row"><strong>${esc(o.title)}</strong><span class="badge">${CHANNEL_LABEL[o.channel_kind] || o.channel_kind}</span>
    <span class="badge">${STAGE_LABEL[o.stage] || o.stage}</span><span class="badge">ارسال: ${esc(o.shipping_status)}</span></div>
    <p class="muted">اقدام بعدی: ${esc(o.next_action || '—')} · نسخه ${fa(o.current_version)}</p>
    <p>مبلغ کل ${fa(f.total)} تومان · پرداخت‌شده ${fa(f.paid)} · <strong class="${f.balance > 0 ? 'warn' : ''}">مانده ${fa(f.balance)}</strong></p>
    <div class="row">
      <button onclick="stage(${o.id},'confirmed')">تأیید</button>
      <button onclick="stage(${o.id},'preparing')">آماده‌سازی</button>
      <button onclick="pay(${o.id})">ثبت پرداخت</button>
      <button onclick="ship(${o.id})">ثبت ارسال</button>
      <button onclick="stage(${o.id},'delivered')">تحویل شد</button>
      <button onclick="stage(${o.id},'cancelled')">لغو</button>
    </div>
    ${o.payments.filter((p) => p.status === 'pending_review').map((p) => `<p class="warn">رسید ${fa(p.amount)} تومان در صف بررسی <button onclick="review(${p.id},'approved')">تأیید رسید</button> <button onclick="review(${p.id},'rejected')">رد</button></p>`).join('')}
  </article>`;
}
function render() {
  if (!data) return;
  if (tab === 'today') {
    const q = data.queues;
    main.innerHTML = `<div class="grid">
      ${[['سفارش جدید', q.new], ['نیازمند بررسی', q.review], ['کار امروز', q.today], ['دیرکرد', q.overdue], ['بدهکاران', q.debtors]].map(([t, n]) => `<div class="card"><div class="big">${fa(n)}</div>${t}</div>`).join('')}
      </div><h2>کانال‌ها</h2><div class="grid">${Object.values(data.byChannel).map((c) => `<div class="card"><strong>${c.label}</strong><p class="muted">${fa(c.orders)} سفارش · ${fa(c.conversations)} گفت‌وگو</p><p>${fa(c.sales)} تومان</p></div>`).join('')}</div>
      <h2>آخرین سفارش‌ها</h2><div class="list">${data.orders.slice(0, 6).map(orderCard).join('') || '<p class="muted">سفارشی نیست</p>'}</div>`;
  } else if (tab === 'conversations') {
    main.innerHTML = `<h2>صندوق گفت‌وگوی یکپارچه</h2><div class="list">${data.conversations.map((c) => `<article class="card">
      <div class="row"><strong>${esc(c.customer_name || 'مشتری')}</strong><span class="badge">${CHANNEL_LABEL[c.channel_kind]}</span>${c.unread ? '<span class="badge warn">خوانده‌نشده</span>' : ''}<span class="badge">${esc(c.status)}</span></div>
      <p>${esc(c.last_message || '')}</p><p class="muted">اقدام بعدی: ${esc(c.next_action || '—')}</p>
      <button onclick="convert(${c.id})">تبدیل به سفارش</button></article>`).join('')}</div>
      <h3>پاسخ‌های آماده</h3>${data.templates.map((t) => `<div class="card"><strong>${esc(t.title)}</strong><p>${esc(t.body)}</p></div>`).join('')}`;
  } else if (tab === 'orders') {
    main.innerHTML = `<h2>سفارش‌ها</h2><div class="list">${data.orders.map(orderCard).join('')}</div>`;
  } else if (tab === 'products') {
    main.innerHTML = `<h2>محصولات و موجودی</h2><div class="grid">${data.products.map((p) => `<div class="card"><strong>${esc(p.name)}</strong>
      <p>${fa(p.price)} تومان</p><p class="${p.low_stock ? 'danger' : 'muted'}">${p.stock == null ? 'بدون محدودیت موجودی' : `موجودی قابل فروش: ${fa(p.available)} از ${fa(p.stock)}`}</p>
      ${p.variants.map((v) => `<span class="badge">${esc(v.label)}</span>`).join('')}</div>`).join('')}</div>`;
  } else if (tab === 'shipping') {
    const list = data.orders.filter((o) => !['delivered', 'cancelled'].includes(o.stage));
    main.innerHTML = `<h2>ارسال و برچسب</h2><div class="list">${list.map((o) => `<article class="card"><strong>${esc(o.title)}</strong>
      <p class="muted">وضعیت ارسال: ${esc(o.shipping_status)} · کد رهگیری: ${esc(o.tracking_code || 'ثبت نشده')}</p>
      <button onclick="ship(${o.id})">ثبت ارسال و کد رهگیری</button> <button onclick="window.print()">چاپ برچسب</button></article>`).join('') || '<p class="muted">موردی برای ارسال نیست</p>'}</div>`;
  } else if (tab === 'report') {
    api('/api/report').then((r) => {
      main.innerHTML = `<h2>گزارش</h2><div class="grid">
        <div class="card"><div class="big">${fa(r.orders)}</div>سفارش فعال</div>
        <div class="card"><div class="big">${fa(r.sales)}</div>فروش (تومان)</div>
        <div class="card"><div class="big">${fa(r.received)}</div>دریافتی خالص</div>
        <div class="card"><div class="big">${fa(r.debt)}</div>مانده بدهکاران</div></div>
        <p><a href="/api/export.csv">دانلود خروجی CSV سفارش‌ها</a></p>
        <h3>به تفکیک کانال</h3><table><tr><th>کانال</th><th>سفارش</th><th>فروش</th></tr>
        ${Object.values(r.byChannel).map((c) => `<tr><td>${c.label}</td><td>${fa(c.orders)}</td><td>${fa(c.sales)}</td></tr>`).join('')}</table>`;
    });
  } else if (tab === 'settings') {
    main.innerHTML = `<h2>تنظیمات</h2><div class="card"><p>نوع کسب‌وکار: ${esc(data.shop.business_type)}</p>
      <p>مرحله‌ها: ${data.settings.stages.map((s) => `<span class="badge">${STAGE_LABEL[s] || s}</span>`).join('')}</p>
      <p>فیلدهای سفارشی: ${data.settings.customFields.map((f) => `<span class="badge">${esc(f.label)}</span>`).join('') || '—'}</p></div>
      <h3>تیم و نقش‌ها</h3><div class="list">${data.team.map((u) => `<div class="card">${esc(u.name)} <span class="badge">${esc(u.role)}</span></div>`).join('')}</div>
      <h3>مشتریان یکپارچه</h3><div class="list">${data.customers.map((c) => `<div class="card">${esc(c.name)} <span class="muted">${esc(c.mobile)}</span></div>`).join('')}</div>`;
  }
}
window.stage = async (id, stage) => { await api(`/api/orders/${id}/stage`, { stage }); toast('وضعیت به‌روز شد'); load(); };
window.review = async (id, decision) => { await api(`/api/payments/${id}/review`, { decision }); toast('رسید بررسی شد'); load(); };
window.pay = async (id) => { const amount = Number(prompt('مبلغ پرداخت (تومان)')); if (!amount) return; await api(`/api/orders/${id}/payments`, { amount, method: 'card_to_card' }); toast('پرداخت در صف بررسی رسید ثبت شد'); load(); };
window.ship = async (id) => { const trackingCode = prompt('کد رهگیری'); await api(`/api/orders/${id}/shipping`, { status: 'shipped', trackingCode }); toast('ارسال ثبت شد'); load(); };
window.convert = async (id) => { const title = prompt('عنوان سفارش'); const amount = Number(prompt('مبلغ (تومان)')); if (!title) return; await api(`/api/conversations/${id}/convert`, { title, amount }); toast('گفت‌وگو به سفارش تبدیل شد'); load(); };
document.getElementById('tabs').addEventListener('click', (e) => {
  if (e.target.dataset.tab) { tab = e.target.dataset.tab; document.querySelectorAll('#tabs button').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab)); render(); }
});
document.getElementById('themeBtn').onclick = () => {
  const dark = document.documentElement.dataset.theme !== 'dark';
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
  document.getElementById('themeBtn').textContent = dark ? 'تم روشن' : 'تم تیره';
};
const dialog = document.getElementById('orderDialog');
document.getElementById('newOrderBtn').onclick = () => dialog.showModal();
document.getElementById('saveOrder').onclick = async (e) => {
  e.preventDefault();
  const f = new FormData(document.getElementById('orderForm'));
  await api('/api/orders', { title: f.get('title'), customerName: f.get('customerName'), mobile: f.get('mobile'),
    channelKind: f.get('channelKind'), amount: Number(f.get('amount')), shippingFee: Number(f.get('shippingFee') || 0) });
  dialog.close(); toast('سفارش ثبت شد'); load();
};
load().catch((e) => { main.innerHTML = `<p class="danger">${esc(e.message)}</p>`; });
