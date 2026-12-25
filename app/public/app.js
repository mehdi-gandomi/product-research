'use strict';
const fa = (n) => Number(n || 0).toLocaleString('fa-IR');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const CHANNEL_LABEL = { instagram: 'اینستاگرام', whatsapp: 'واتساپ', telegram: 'تلگرام', bale: 'بله', eitaa: 'ایتا', website: 'سایت', phone: 'تلفن' };
const CHANNEL_COLOR = { instagram: 'linear-gradient(145deg,#f472b6,#9333ea)', whatsapp: 'linear-gradient(145deg,#4ade80,#15803d)', telegram: 'linear-gradient(145deg,#38bdf8,#0369a1)', bale: 'linear-gradient(145deg,#2dd4bf,#0f766e)', eitaa: 'linear-gradient(145deg,#fb923c,#c2410c)', website: 'linear-gradient(145deg,#818cf8,#4338ca)', phone: 'linear-gradient(145deg,#94a3b8,#475569)' };
const STAGE_LABEL = { new: 'جدید', review: 'در حال بررسی', confirmed: 'تأییدشده', preparing: 'آماده‌سازی', baking: 'پخت', decorating: 'تزئین', ready: 'آماده', scheduled: 'زمان‌بندی', doing: 'در حال انجام', done: 'انجام‌شده', delivering: 'تحویل', shipped: 'ارسال‌شده', delivered: 'تحویل‌شده', cancelled: 'لغوشده' };
let data = null; let tab = 'today';
const main = document.getElementById('main');
const channelBadge = (kind) => `<span class="badge">${CHANNEL_LABEL[kind] || esc(kind)}</span>`;
const head = (title, sub) => `<div class="page-head"><div><h2>${title}</h2><p>${sub}</p></div></div>`;
const empty = (text) => `<div class="card empty"><span class="logo3d" aria-hidden="true">✓</span>${text}</div>`;
function toast(msg) {
  const t = document.getElementById('toast');
  t.innerHTML = `<span>✓ ${esc(msg)}</span>`;
  clearTimeout(toast._timer);
  toast._timer = setTimeout(() => { t.innerHTML = ''; }, 2600);
}
async function api(path, body) {
  const headers = { 'Content-Type': 'application/json' };
  const token = localStorage.getItem('sefareshyar_admin_token');
  if (token) headers['x-admin-token'] = token;
  const r = await fetch(path, body ? { method: 'POST', headers, body: JSON.stringify(body) } : { headers });
  if (r.status === 401) {
    const entered = prompt('توکن مدیریت را وارد کنید');
    if (entered) { localStorage.setItem('sefareshyar_admin_token', entered); return api(path, body); }
  }
  const j = await r.json(); if (!r.ok) throw new Error(j.error || 'خطا'); return j;
}
async function load() {
  data = await api('/api/dashboard');
  document.getElementById('shopName').textContent = data.shop.name;
  render();
}
function primaryAction(o) {
  if (o.payments.some((p) => p.status === 'pending_review')) return '';
  if (['new', 'review'].includes(o.stage)) return `<button class="primary" onclick="stage(${o.id},'confirmed')">تأیید سفارش</button>`;
  if (o.stage === 'confirmed') return `<button class="primary" onclick="stage(${o.id},'preparing')">شروع آماده‌سازی</button>`;
  if (['preparing', 'baking', 'decorating', 'doing'].includes(o.stage)) return `<button class="primary" onclick="ship(${o.id})">ثبت ارسال</button>`;
  if (!['delivered', 'cancelled'].includes(o.stage)) return `<button class="primary" onclick="stage(${o.id},'delivered')">تحویل شد</button>`;
  return '';
}
function orderCard(o) {
  const f = o.financials;
  const pending = o.payments.filter((p) => p.status === 'pending_review');
  return `<article class="card">
    <div class="order-top">
      <div><div class="order-title">${esc(o.title)}</div>
      <p class="next-action">اقدام بعدی: ${esc(o.next_action || '—')}</p></div>
      <div class="row">${channelBadge(o.channel_kind)}<span class="badge">${STAGE_LABEL[o.stage] || esc(o.stage)}</span>${o.category ? `<span class="badge">${esc(o.category)}</span>` : ''}${(o.tags || []).map((t) => `<span class="badge">#${esc(t)}</span>`).join('')}</div>
    </div>
    <div class="money">
      <div><span>مبلغ کل</span><b>${fa(f.total)} تومان</b></div>
      <div><span>پرداخت‌شده</span><b>${fa(f.paid)}</b></div>
      <div><span>مانده</span><b class="balance ${f.balance > 0 ? '' : 'paid'}">${f.balance > 0 ? fa(f.balance) + ' تومان' : 'تسویه ✓'}</b></div>
      <div><span>نسخه سفارش</span><b>${fa(o.current_version)}</b></div>
    </div>
    ${pending.map((p) => `<div class="receipt"><span>رسید ${fa(p.amount)} تومان منتظر بررسی است</span><button class="primary" onclick="review(${p.id},'approved')">تأیید رسید</button><button class="ghost" onclick="review(${p.id},'rejected')">رد</button></div>`).join('')}
    <div class="actions">${primaryAction(o)}<button onclick="pay(${o.id})">ثبت پرداخت</button>${o.source_url ? `<a class="btn-link" href="${esc(o.source_url)}" target="_blank" rel="noopener noreferrer">مشاهدهٔ منبع ↗</a>` : ''}</div>
    <details class="more"><summary>اقدام‌های بیشتر</summary>
      <div class="actions">
        <button onclick="stage(${o.id},'confirmed')">تأیید</button>
        <button onclick="stage(${o.id},'preparing')">آماده‌سازی</button>
        <button onclick="ship(${o.id})">ثبت ارسال</button>
        <button onclick="stage(${o.id},'delivered')">تحویل شد</button>
        <button onclick="stage(${o.id},'cancelled')">لغو سفارش</button>
        <button onclick="editMeta(${o.id},'${esc(o.category || '')}','${esc((o.tags || []).join('، '))}','${esc(o.source_url || '')}')">ویرایش دسته/برچسب/منبع</button>
        <span class="badge">ارسال: ${esc(o.shipping_status)}</span>
      </div>
    </details>
  </article>`;
}
function render() {
  if (!data) return;
  main.style.animation = 'none'; void main.offsetWidth; main.style.animation = '';
  if (tab === 'today') {
    const q = data.queues;
    const attention = q.review + q.overdue;
    main.innerHTML = `
      <section class="hero"><div><h2>${attention ? `${fa(attention)} مورد نیازمند توجه` : 'همه‌چیز مرتب است ✓'}</h2>
      <p>سفارش‌های همهٔ کانال‌ها، در یک صف واحد.</p></div>
      <div class="hero-num">${fa(q.today)}<small>کار امروز</small></div></section>
      <div class="queues">
        ${[['سفارش جدید', q.new, ''], ['نیازمند بررسی', q.review, 'hot'], ['کار امروز', q.today, ''], ['دیرکرد', q.overdue, 'hot'], ['بدهکاران', q.debtors, '']]
          .map(([t, n, cls]) => `<div class="queue ${cls}"><b>${fa(n)}</b><span>${t}</span></div>`).join('')}
      </div>
      <div class="section-title"><h3>کانال‌ها</h3><span class="line"></span></div>
      <div class="channels">${Object.entries(data.byChannel).map(([kind, c]) => `
        <div class="channel"><span class="dot" style="background:${CHANNEL_COLOR[kind] || CHANNEL_COLOR.website}">${esc((c.label || '?').slice(0, 1))}</span>
        <div><strong>${esc(c.label)}</strong><small>${fa(c.orders)} سفارش · ${fa(c.sales)} تومان</small></div></div>`).join('')}</div>
      <div class="section-title"><h3>آخرین سفارش‌ها</h3><span class="line"></span></div>
      <div class="list">${data.orders.slice(0, 6).map(orderCard).join('') || empty('هنوز سفارشی ثبت نشده است.')}</div>`;
  } else if (tab === 'conversations') {
    main.innerHTML = `${head('گفت‌وگوها', 'همهٔ کانال‌ها در یک صندوق؛ هر گفت‌وگو یک مالک و یک اقدام بعدی دارد.')}
      <div class="list">${data.conversations.map((c) => `<article class="card">
        <div class="order-top"><div class="order-title">${esc(c.customer_name || 'مشتری')}</div>
        <div class="row">${channelBadge(c.channel_kind)}${c.unread ? '<span class="badge warn">خوانده‌نشده</span>' : ''}</div></div>
        <p>${esc(c.last_message || '')}</p>
        <p class="next-action">اقدام بعدی: ${esc(c.next_action || '—')}</p>
        <div class="actions"><button class="primary" onclick="convert(${c.id})">تبدیل به سفارش</button></div>
      </article>`).join('') || empty('گفت‌وگویی نیست.')}</div>
      <div class="section-title"><h3>پاسخ‌های آماده</h3><span class="line"></span></div>
      <div class="grid">${data.templates.map((t) => `<div class="card"><strong>${esc(t.title)}</strong><p class="muted">${esc(t.body)}</p></div>`).join('')}</div>`;
  } else if (tab === 'orders') {
    main.innerHTML = `${head('سفارش‌ها', 'وضعیت اجرا، پرداخت و ارسال جدا از هم دیده می‌شوند.')}
      <div class="list">${data.orders.map(orderCard).join('') || empty('سفارشی نیست.')}</div>`;
  } else if (tab === 'products') {
    main.innerHTML = `${head('محصولات', 'موجودی قابل فروش، بعد از رزرو سفارش‌های در انتظار پرداخت.')}
      <div class="grid">${data.products.map((p) => `<div class="card">
        <div class="order-title">${esc(p.name)}</div>
        <p><strong>${fa(p.price)} تومان</strong></p>
        <p class="${p.low_stock ? 'danger' : 'muted'}">${p.stock == null ? 'بدون محدودیت موجودی' : `قابل فروش: ${fa(p.available)} از ${fa(p.stock)}${p.low_stock ? ' · کمبود موجودی' : ''}`}</p>
        <div class="row">${p.variants.map((v) => `<span class="badge">${esc(v.label)}</span>`).join('')}</div>
      </div>`).join('') || empty('محصولی نیست.')}</div>`;
  } else if (tab === 'shipping') {
    const list = data.orders.filter((o) => !['delivered', 'cancelled'].includes(o.stage));
    main.innerHTML = `${head('ارسال', 'ثبت ارسال، کد رهگیری و چاپ برچسب.')}
      <div class="list">${list.map((o) => `<article class="card">
        <div class="order-top"><div class="order-title">${esc(o.title)}</div>${channelBadge(o.channel_kind)}</div>
        <p class="next-action">وضعیت: ${esc(o.shipping_status)} · کد رهگیری: ${esc(o.tracking_code || 'ثبت نشده')}</p>
        <div class="actions"><button class="primary" onclick="ship(${o.id})">ثبت ارسال</button>
        <button onclick="window.print()">چاپ برچسب</button></div>
      </article>`).join('') || empty('موردی برای ارسال نیست.')}</div>`;
  } else if (tab === 'report') {
    main.innerHTML = `${head('گزارش', 'خلاصهٔ فروش، دریافتی و مانده‌ها.')}<div class="skeleton short"></div>`;
    api('/api/report').then((r) => {
      if (tab !== 'report') return;
      main.innerHTML = `${head('گزارش', 'خلاصهٔ فروش، دریافتی و مانده‌ها.')}
        <div class="grid">
          <div class="card"><div class="big">${fa(r.orders)}</div><span class="muted">سفارش فعال</span></div>
          <div class="card"><div class="big">${fa(r.sales)}</div><span class="muted">فروش (تومان)</span></div>
          <div class="card"><div class="big">${fa(r.received)}</div><span class="muted">دریافتی خالص</span></div>
          <div class="card"><div class="big">${fa(r.debt)}</div><span class="muted">مانده بدهکاران</span></div>
        </div>
        <p style="margin:20px 2px"><a href="/api/export.csv">دانلود خروجی CSV سفارش‌ها ↓</a></p>
        <div class="section-title"><h3>به تفکیک کانال</h3><span class="line"></span></div>
        <table><tr><th>کانال</th><th>سفارش</th><th>فروش</th></tr>
        ${Object.values(r.byChannel).map((c) => `<tr><td>${esc(c.label)}</td><td>${fa(c.orders)}</td><td>${fa(c.sales)} تومان</td></tr>`).join('')}</table>`;
    }).catch((e) => { main.innerHTML = `<p class="danger">${esc(e.message)}</p>`; });
  } else if (tab === 'settings') {
    main.innerHTML = `${head('تنظیمات', 'قالب کسب‌وکار، مرحله‌ها و تیم.')}
      <div class="card">
        <p>نوع کسب‌وکار: <strong>${esc(data.shop.business_type)}</strong></p>
        <p>مرحله‌ها<br><span class="row" style="margin-top:8px">${data.settings.stages.map((s) => `<span class="badge">${STAGE_LABEL[s] || esc(s)}</span>`).join('')}</span></p>
        <p>فیلدهای سفارشی<br><span class="row" style="margin-top:8px">${data.settings.customFields.map((f) => `<span class="badge">${esc(f.label)}</span>`).join('') || '<span class="muted">—</span>'}</span></p>
      </div>
      <div class="section-title"><h3>تیم و نقش‌ها</h3><span class="line"></span></div>
      <div class="grid">${data.team.map((u) => `<div class="card"><strong>${esc(u.name)}</strong><p><span class="badge">${esc(u.role)}</span></p></div>`).join('')}</div>
      <div class="section-title"><h3>مشتریان یکپارچه</h3><span class="line"></span></div>
      <div class="grid">${data.customers.map((c) => `<div class="card"><strong>${esc(c.name)}</strong><p class="muted" dir="ltr" style="text-align:right">${esc(c.mobile)}</p></div>`).join('')}</div>
      <div class="section-title"><h3>مدیریت LLM و STT</h3><span class="line"></span></div>
      <div id="llmCard"><div class="skeleton short"></div></div>
      <div id="sttCard" style="margin-top:12px"><div class="skeleton short"></div></div>`;
    loadLlm(); loadStt();
  }
}
window.stage = async (id, stage) => { await api(`/api/orders/${id}/stage`, { stage }); toast('وضعیت به‌روز شد'); load(); };
window.review = async (id, decision) => { await api(`/api/payments/${id}/review`, { decision }); toast(decision === 'approved' ? 'رسید تأیید شد' : 'رسید رد شد'); load(); };
window.pay = async (id) => { const amount = Number(prompt('مبلغ پرداخت (تومان)')); if (!amount) return; await api(`/api/orders/${id}/payments`, { amount, method: 'card_to_card' }); toast('پرداخت در صف بررسی رسید ثبت شد'); load(); };
window.ship = async (id) => { const trackingCode = prompt('کد رهگیری'); if (trackingCode === null) return; await api(`/api/orders/${id}/shipping`, { status: 'shipped', trackingCode }); toast('ارسال ثبت شد'); load(); };
window.editMeta = async (id, category, tags, sourceUrl) => {
  const c = prompt('دستهٔ سفارش', category); if (c === null) return;
  const t = prompt('برچسب‌ها (با ویرگول جدا کن)', tags); if (t === null) return;
  const u = prompt('لینک منبع (خالی = حذف)', sourceUrl); if (u === null) return;
  await api(`/api/orders/${id}/meta`, { category: c, tags: t, sourceUrl: u || null });
  toast('دسته و برچسب به‌روز شد'); load();
};
window.convert = async (id) => { const title = prompt('عنوان سفارش'); if (!title) return; const amount = Number(prompt('مبلغ (تومان)')); await api(`/api/conversations/${id}/convert`, { title, amount }); toast('گفت‌وگو به سفارش تبدیل شد'); load(); };
document.getElementById('tabs').addEventListener('click', (e) => {
  const btn = e.target.closest('[data-tab]');
  if (!btn) return;
  tab = btn.dataset.tab;
  document.querySelectorAll('#tabs button').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
  window.scrollTo({ top: 0, behavior: 'smooth' });
  render();
});
const themeBtn = document.getElementById('themeBtn');
function applyTheme(theme) {
  document.documentElement.dataset.theme = theme;
  themeBtn.textContent = theme === 'dark' ? '☀' : '◐';
  try { localStorage.setItem('sefareshyar-theme', theme); } catch { /* private mode */ }
}
applyTheme((() => { try { return localStorage.getItem('sefareshyar-theme'); } catch { return null; } })()
  || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'));
themeBtn.onclick = () => applyTheme(document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark');
const dialog = document.getElementById('orderDialog');
document.getElementById('newOrderBtn').onclick = () => { dialog.showModal(); dialog.querySelector('input[name=title]').focus(); };
document.getElementById('saveOrder').onclick = async (e) => {
  e.preventDefault();
  const btn = e.currentTarget;
  btn.disabled = true; btn.textContent = 'در حال ثبت…';
  try {
    const f = new FormData(document.getElementById('orderForm'));
    const base = { title: f.get('title') || undefined, customerName: f.get('customerName') || undefined, mobile: f.get('mobile') || undefined,
      channelKind: f.get('channelKind'), amount: f.get('amount') ? Number(f.get('amount')) : undefined,
      shippingFee: Number(f.get('shippingFee') || 0), sourceUrl: f.get('sourceUrl') || undefined,
      category: f.get('category') || undefined, tags: f.get('tags') || undefined };
    const paste = (f.get('pasteText') || '').trim();
    if (paste) await api('/api/orders/manual', { ...base, text: paste });
    else {
      if (!base.title || base.amount === undefined) throw new Error('عنوان و مبلغ را وارد کن، یا متن سفارش را بچسبان');
      await api('/api/orders', base);
    }
    dialog.close(); document.getElementById('orderForm').reset();
    toast('سفارش ثبت شد'); tab = 'orders';
    document.querySelectorAll('#tabs button').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
    load();
  } catch (err) { toast(err.message); }
  finally { btn.disabled = false; btn.textContent = 'ثبت سفارش'; }
};
load().catch((e) => { main.innerHTML = `<div class="card empty"><p class="danger">${esc(e.message)}</p></div>`; });

async function loadLlm() {
  const el = document.getElementById('llmCard');
  if (!el) return;
  try {
    const s = await api('/api/llm');
    el.innerHTML = `<div class="card">
      <p class="muted">ارائه‌دهنده و مدل از اینجا انتخاب می‌شود؛ کلیدها فقط در فایل <code dir="ltr">.env</code> روی سیستم/سرور خودت می‌مانند و پنل فقط وضعیت تنظیم‌شده یا نشده را نشان می‌دهد.</p>
      <div class="form-grid">
        <label>ارائه‌دهنده<select id="llmProvider">${s.providers.map((p) => `<option value="${p.id}" ${p.id === s.selected.provider ? 'selected' : ''}>${esc(p.label)} ${p.configured ? '· کلید تنظیم شده ✓' : '· کلید نیست'}</option>`).join('')}</select></label>
        <label>مدل<input id="llmModel" dir="ltr" value="${esc(s.selected.model)}" placeholder="deepseek-flash"></label>
        <label>آدرس پایه (فقط سفارشی)<input id="llmBaseUrl" dir="ltr" value="${esc(s.selected.provider === 'custom' ? s.selected.baseUrl : '')}" placeholder="https://…/v1"></label>
      </div>
      <p>${s.providers.map((p) => `<span class="badge">${esc(p.label.split(' ')[0])}: ${p.keyEnv ? (p.configured ? 'تنظیم شده ✓' : `نیاز به ${p.keyEnv} در .env`) : 'بدون کلید'}</span>`).join(' ')}</p>
      <div class="actions"><button class="primary" onclick="saveLlm()">ذخیرهٔ تنظیمات LLM</button>
      <button onclick="testLlm()">تست اتصال</button><span id="llmResult" class="muted"></span></div>
    </div>`;
  } catch (e) { el.innerHTML = `<p class="danger">${esc(e.message)}</p>`; }
}
window.saveLlm = async () => {
  await api('/api/llm/config', { provider: document.getElementById('llmProvider').value,
    model: document.getElementById('llmModel').value, baseUrl: document.getElementById('llmBaseUrl').value });
  toast('تنظیمات LLM ذخیره شد'); loadLlm();
};
window.testLlm = async () => {
  const out = document.getElementById('llmResult'); out.textContent = 'در حال تست…';
  const r = await api('/api/llm/test', {});
  out.textContent = r.ok ? `اتصال سالم ✓ (${r.provider} · ${r.model}${r.modelAvailable === false ? ' · مدل در فهرست ارائه‌دهنده نیست' : ''})` : `اتصال نشد: ${r.error}`;
};
document.getElementById('aiAnalyzeBtn').onclick = async () => {
  const form = document.getElementById('orderForm');
  const text = form.pasteText.value.trim();
  const hint = document.getElementById('aiHint');
  if (!text) { hint.textContent = 'اول متن سفارش را بچسبان.'; return; }
  hint.textContent = 'در حال تحلیل…';
  try {
    const r = await api('/api/orders/analyze', { text });
    if (r.title) form.title.value = r.title;
    if (r.customerName) form.customerName.value = r.customerName;
    if (r.mobile) form.mobile.value = r.mobile;
    if (r.amount) form.amount.value = r.amount;
    if (r.sourceUrl) form.sourceUrl.value = r.sourceUrl;
    if (r.category) form.category.value = r.category;
    if (r.tags && r.tags.length) form.tags.value = r.tags.join('، ');
    hint.textContent = r.source === 'ai' ? `با AI استخراج شد (${r.provider})؛ قبل از ثبت بررسی کن.` : 'استخراج آفلاین انجام شد (کلید LLM تنظیم نیست یا ارائه‌دهنده جواب نداد).';
  } catch (e) { hint.textContent = e.message; }
};

async function loadStt() {
  const el = document.getElementById('sttCard');
  if (!el) return;
  try {
    const s = await api('/api/stt');
    el.innerHTML = `<div class="card">
      <p><strong>تبدیل صوت به متن (STT)</strong></p>
      <p class="muted">سفارش صوتی تلفنی و ویس پیام‌رسان به پیش‌نویس سفارش تبدیل می‌شود. TinyASR/شنوا محلی بدون کلید روی CPU کار می‌کند؛ اگر خاموش باشد ورود دستی همیشه هست.</p>
      <div class="form-grid">
        <label>ارائه‌دهنده<select id="sttProvider">${s.providers.map((p) => `<option value="${p.id}" ${p.id === s.selected.provider ? 'selected' : ''}>${esc(p.label)}</option>`).join('')}</select></label>
        <label>مدل<input id="sttModel" dir="ltr" value="${esc(s.selected.model)}"></label>
        <label>آدرس سرویس محلی TinyASR<input id="sttEndpoint" dir="ltr" value="${esc(s.selected.endpoint)}" placeholder="http://127.0.0.1:8765/transcribe"></label>
      </div>
      <div class="actions"><button class="primary" onclick="saveStt()">ذخیرهٔ تنظیمات STT</button>
      <button onclick="testStt()">تست اتصال</button><span id="sttResult" class="muted"></span></div>
    </div>`;
  } catch (e) { el.innerHTML = `<p class="danger">${esc(e.message)}</p>`; }
}
window.saveStt = async () => {
  await api('/api/stt/config', { provider: document.getElementById('sttProvider').value,
    model: document.getElementById('sttModel').value, endpoint: document.getElementById('sttEndpoint').value });
  toast('تنظیمات STT ذخیره شد'); loadStt();
};
window.testStt = async () => {
  const out = document.getElementById('sttResult'); out.textContent = 'در حال تست…';
  const r = await api('/api/stt/test', {});
  out.textContent = r.ok ? `اتصال سالم ✓ (${r.provider} · ${r.model})` : `اتصال نشد: ${r.error}`;
};
document.getElementById('voiceBtn').onclick = async () => {
  const form = document.getElementById('orderForm');
  const file = document.getElementById('voiceFile').files[0];
  const hint = document.getElementById('aiHint');
  if (!file) { hint.textContent = 'اول فایل ویس سفارش را انتخاب کن.'; return; }
  hint.textContent = 'در حال تبدیل صوت به متن…';
  try {
    const buf = await file.arrayBuffer();
    let bin = ''; const bytes = new Uint8Array(buf);
    for (let i = 0; i < bytes.length; i += 8192) bin += String.fromCharCode(...bytes.subarray(i, i + 8192));
    const r = await api('/api/orders/transcribe', { audioBase64: btoa(bin), mime: file.type || 'audio/wav' });
    if (!r.text) { hint.textContent = `تبدیل صوت نشد (${r.error || 'STT خاموش'}). متن را دستی وارد کن.`; return; }
    form.pasteText.value = r.text;
    const d = r.draft || {};
    if (d.title) form.title.value = d.title;
    if (d.customerName) form.customerName.value = d.customerName;
    if (d.mobile) form.mobile.value = d.mobile;
    if (d.amount) form.amount.value = d.amount;
    hint.textContent = `ویس به متن تبدیل شد (${r.provider})؛ پیش‌نویس را قبل از ثبت بررسی کن.`;
  } catch (e) { hint.textContent = e.message; }
};
