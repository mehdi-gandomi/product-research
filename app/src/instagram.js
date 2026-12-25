'use strict';
// Instagram automation module for Sefaresh Yar — official Meta API only.
// Comment keyword -> private-reply DM, story rules, DM flows with quick
// replies, catalog-grounded price/stock answers, order-from-DM into the
// existing order core, human handoff, 24h window awareness, simulator.
// Secrets (access token, app secret, verify token) live ONLY in .env and are
// never returned to the panel — status shows set/not-set only.
const crypto = require('node:crypto');
const { normalizeText } = require('./csv');
const { searchCatalog } = require('./integrations');
const { llmChat } = require('./llm');
const { DomainError } = require('./domain');

// ---------- Persian normalization for keyword matching ----------
function normalizeFa(s) {
  return normalizeText(s)
    .replace(/[ً-ٰٟ]/g, '')            // Arabic diacritics
    .replace(/ؤ/g, 'و').replace(/ئ/g, 'ی').replace(/أ|إ|آ/g, 'ا')
    .replace(/[.,!?؟،؛:«»"'()[\]{}<>|/\\@#$%^&*+=~`_-]/g, ' ')
    .replace(/\s+/g, ' ').trim();
}
function keywordMatches(text, keyword, matchType = 'contains') {
  const t = normalizeFa(text); const k = normalizeFa(keyword);
  if (!k || !t) return false;
  if (matchType === 'exact') return t === k;
  return t === k || t.split(' ').includes(k) || t.includes(k);
}

// ---------- Webhook verification + signature ----------
function verifyWebhook(query, env = process.env) {
  const mode = query['hub.mode']; const token = query['hub.verify_token'];
  const challenge = query['hub.challenge'];
  const expected = env.INSTAGRAM_VERIFY_TOKEN || '';
  if (mode === 'subscribe' && expected && token === expected && challenge !== undefined) {
    return { ok: true, challenge: String(challenge) };
  }
  return { ok: false };
}
function verifySignature(rawBody, header, env = process.env) {
  const secret = env.INSTAGRAM_APP_SECRET || '';
  if (!secret) return { ok: false, reason: 'app_secret_not_set' };
  if (!header || !String(header).startsWith('sha256=')) return { ok: false, reason: 'bad_header' };
  const expected = 'sha256=' + crypto.createHmac('sha256', secret)
    .update(Buffer.isBuffer(rawBody) ? rawBody : Buffer.from(String(rawBody))).digest('hex');
  const a = Buffer.from(expected); const b = Buffer.from(String(header));
  return { ok: a.length === b.length && crypto.timingSafeEqual(a, b) };
}

// ---------- Event parsing (messages, comments, story, postbacks) ----------
function parseInstagramEvents(body) {
  const out = [];
  for (const entry of (body && body.entry) || []) {
    for (const ev of entry.messaging || []) {
      const senderId = ev.sender?.id ? String(ev.sender.id) : '';
      const ts = ev.timestamp ? new Date(ev.timestamp).toISOString() : null;
      if (ev.postback) {
        out.push({ key: `ig:pb:${senderId}:${ev.postback.mid || ev.timestamp}:${ev.postback.payload}`,
          type: 'postback', senderId, text: ev.postback.title || '', payload: ev.postback.payload || '', timestamp: ts });
        continue;
      }
      const msg = ev.message;
      if (!msg || msg.is_echo) continue;
      const attachments = msg.attachments || [];
      const story = attachments.find((a) => a.type === 'story_mention')
        || (msg.reply_to?.story ? { type: 'story_reply', payload: msg.reply_to.story } : null);
      const image = attachments.find((a) => a.type === 'image');
      out.push({
        key: msg.mid ? `ig:msg:${msg.mid}` : `ig:msg:${senderId}:${ev.timestamp}`,
        type: story ? (story.type === 'story_mention' ? 'story_mention' : 'story_reply') : 'message',
        senderId, username: ev.sender?.username || null,
        text: msg.text || '', payload: msg.quick_reply?.payload || '',
        attachments, imageUrl: image?.payload?.url || null,
        storyId: story?.payload?.id || null, timestamp: ts,
        following: typeof ev.following === 'boolean' ? ev.following : null,
      });
    }
    for (const change of entry.changes || []) {
      const v = change.value || {};
      if (change.field === 'comments' || v.comment_id || v.id && v.text && v.media) {
        const commentId = String(v.comment_id || v.id || '');
        if (!commentId) continue;
        out.push({ key: `ig:comment:${commentId}`, type: 'comment',
          senderId: v.from?.id ? String(v.from.id) : '', username: v.from?.username || null,
          text: v.text || '', commentId, mediaId: v.media?.id ? String(v.media.id) : null,
          timestamp: v.created_time ? new Date(v.created_time * 1000).toISOString() : null,
          following: typeof v.following === 'boolean' ? v.following : null });
      }
    }
  }
  return out;
}

// ---------- Official Graph API client (injectable fetch for tests) ----------
function igEnv(env = process.env) {
  return {
    token: env.INSTAGRAM_ACCESS_TOKEN || '',
    accountId: env.INSTAGRAM_ACCOUNT_ID || 'me',
    base: String(env.INSTAGRAM_GRAPH_BASE_URL || 'https://graph.instagram.com').replace(/\/+$/, ''),
    version: String(env.INSTAGRAM_GRAPH_VERSION || 'v25.0').replace(/^\/+|\/+$/g, ''),
  };
}
function createIgClient({ env = process.env, fetchFn = globalThis.fetch } = {}) {
  const cfg = igEnv(env);
  async function call(path, payload, method = 'POST') {
    if (!cfg.token) return { sent: false, skipped: true, reason: 'INSTAGRAM_ACCESS_TOKEN not set' };
    try {
      const res = await fetchFn(`${cfg.base}/${cfg.version}${path}`, {
        method,
        headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${cfg.token}` },
        body: method === 'GET' ? undefined : JSON.stringify(payload),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) return { sent: false, error: data?.error?.message || `HTTP ${res.status}` };
      return { sent: true, data };
    } catch (e) { return { sent: false, error: e.message }; }
  }
  const message = (recipient, msg) => call(`/${encodeURIComponent(cfg.accountId)}/messages`, { recipient, message: msg });
  return {
    configured: Boolean(cfg.token),
    sendText: (igsid, text) => message({ id: String(igsid) }, { text: String(text).slice(0, 950) }),
    sendQuickReplies: (igsid, text, replies) => message({ id: String(igsid) }, {
      text: String(text).slice(0, 950),
      quick_replies: replies.slice(0, 13).map((r) => ({ content_type: 'text', title: String(r.title).slice(0, 20), payload: r.payload })),
    }),
    sendButton: (igsid, text, buttonText, url) => message({ id: String(igsid) }, {
      attachment: { type: 'template', payload: { template_type: 'button', text: String(text).slice(0, 640),
        buttons: [{ type: 'web_url', url, title: String(buttonText || 'مشاهده').slice(0, 20) }] } },
    }),
    // Private reply to a comment: official path, allowed within 7 days of the comment.
    privateReply: (commentId, text) => message({ comment_id: String(commentId) }, { text: String(text).slice(0, 950) }),
    async isFollowing(igsid) {
      const r = await call(`/${encodeURIComponent(igsid)}?fields=is_user_follow_business`, null, 'GET');
      if (!r.sent) return null;
      return typeof r.data?.is_user_follow_business === 'boolean' ? r.data.is_user_follow_business : null;
    },
  };
}
// Fake client for simulator/tests: records every send, never touches Meta.
function createFakeIgClient() {
  const sent = [];
  const rec = (kind) => async (...args) => { sent.push({ kind, args }); return { sent: true, simulated: true }; };
  return { configured: false, simulated: true, sent,
    sendText: rec('text'), sendQuickReplies: rec('quick_replies'),
    sendButton: rec('button'), privateReply: rec('private_reply'),
    isFollowing: async () => null };
}

// Token refresh (ported from Tarfandyar): token never printed or logged.
async function refreshInstagramToken({ env = process.env, fetchFn = globalThis.fetch } = {}) {
  const token = env.INSTAGRAM_ACCESS_TOKEN;
  if (!token) return { ok: false, skipped: true, reason: 'no_token' };
  const base = String(env.INSTAGRAM_GRAPH_BASE_URL || 'https://graph.instagram.com').replace(/\/+$/, '');
  try {
    const res = await fetchFn(`${base}/refresh_access_token?grant_type=ig_refresh_token&access_token=${encodeURIComponent(token)}`, { method: 'GET' });
    const data = await res.json().catch(() => null);
    if (!res.ok || !data?.access_token) {
      const msg = data?.error?.message || `HTTP ${res.status}`;
      return { ok: false, error: String(msg).split(token).join('<token>') };
    }
    return { ok: true, accessToken: data.access_token, expiresIn: data.expires_in ?? null };
  } catch (e) { return { ok: false, error: String(e.message).split(token).join('<token>') }; }
}
function updateEnvText(text, key, value) {
  const line = `${key}=${value}`;
  const re = new RegExp(`^\\s*#?\\s*${key}\\s*=.*$`, 'm');
  return re.test(text) ? text.replace(re, line) : text.replace(/\s*$/, '\n') + line + '\n';
}

// ---------- Rules / flows CRUD + stats ----------
const RULE_KINDS = ['keyword', 'story', 'welcome'];
function listRules(d, shopId) { return d.q('SELECT * FROM ig_rules WHERE shop_id=? ORDER BY id', shopId); }
function saveRule(d, shopId, input = {}) {
  const kind = RULE_KINDS.includes(input.kind) ? input.kind : 'keyword';
  const name = String(input.name || '').trim(); if (!name) throw new DomainError('نام قانون لازم است');
  if (kind !== 'welcome' && !String(input.keyword || '').trim() && kind === 'keyword')
    throw new DomainError('کلمهٔ کلیدی لازم است');
  const vals = [kind, name, String(input.keyword || '').trim(),
    input.matchType === 'exact' ? 'exact' : 'contains',
    input.mediaId ? String(input.mediaId) : null,
    String(input.replyText || ''), input.linkUrl || null, input.buttonText || null,
    input.followGate ? 1 : 0, input.active === false ? 0 : 1];
  if (input.id) {
    d.scoped('ig_rules', shopId, input.id);
    d.run(`UPDATE ig_rules SET kind=?,name=?,keyword=?,match_type=?,media_id=?,reply_text=?,link_url=?,button_text=?,follow_gate=?,active=? WHERE id=? AND shop_id=?`,
      ...vals, input.id, shopId);
    return d.one('SELECT * FROM ig_rules WHERE id=?', input.id);
  }
  const id = Number(d.run(`INSERT INTO ig_rules(shop_id,kind,name,keyword,match_type,media_id,reply_text,link_url,button_text,follow_gate,active)
    VALUES(?,?,?,?,?,?,?,?,?,?,?)`, shopId, ...vals).lastInsertRowid);
  return d.one('SELECT * FROM ig_rules WHERE id=?', id);
}
function deleteRule(d, shopId, id) { d.scoped('ig_rules', shopId, id); d.run('DELETE FROM ig_rules WHERE id=? AND shop_id=?', id, shopId); return { ok: true }; }
function listFlows(d, shopId) {
  return d.q('SELECT * FROM ig_flows WHERE shop_id=? ORDER BY id', shopId)
    .map((f) => ({ ...f, steps: JSON.parse(f.steps || '[]') }));
}
function saveFlow(d, shopId, input = {}) {
  const name = String(input.name || '').trim(); if (!name) throw new DomainError('نام فلو لازم است');
  const steps = Array.isArray(input.steps) ? input.steps : [];
  if (!steps.length) throw new DomainError('فلو حداقل یک مرحله می‌خواهد');
  for (const s of steps) if (!s.id || !s.text) throw new DomainError('هر مرحله id و متن می‌خواهد');
  const vals = [name, String(input.triggerKeyword || '').trim(), JSON.stringify(steps), input.active === false ? 0 : 1];
  if (input.id) {
    d.scoped('ig_flows', shopId, input.id);
    d.run('UPDATE ig_flows SET name=?,trigger_keyword=?,steps=?,active=? WHERE id=? AND shop_id=?', ...vals, input.id, shopId);
  } else {
    input.id = Number(d.run('INSERT INTO ig_flows(shop_id,name,trigger_keyword,steps,active) VALUES(?,?,?,?,?)', shopId, ...vals).lastInsertRowid);
  }
  return listFlows(d, shopId).find((f) => f.id === input.id);
}
function deleteFlow(d, shopId, id) { d.scoped('ig_flows', shopId, id); d.run('DELETE FROM ig_flows WHERE id=? AND shop_id=?', id, shopId); return { ok: true }; }
function campaignStats(d, shopId) {
  return listRules(d, shopId).map((r) => ({
    ruleId: r.id, name: r.name, kind: r.kind, keyword: r.keyword,
    hits: d.one('SELECT COUNT(*) c FROM ig_events WHERE shop_id=? AND rule_id=?', shopId, r.id).c,
    sent: d.one("SELECT COUNT(*) c FROM ig_events WHERE shop_id=? AND rule_id=? AND action IN ('dm_sent','private_reply','story_reply')", shopId, r.id).c,
  }));
}

// ---------- Conversation state helpers ----------
function igConversation(d, shopId, event) {
  const externalId = event.senderId || event.username || 'unknown';
  const existing = d.one("SELECT * FROM conversations WHERE shop_id=? AND channel_kind='instagram' AND external_id=?", shopId, String(externalId));
  const conv = d.addConversation(shopId, { channelKind: 'instagram',
    customerName: event.username ? `@${event.username}` : 'مشتری اینستاگرام',
    title: 'گفت‌وگوی اینستاگرام', lastMessage: event.text || '[بدون متن]',
    externalId, nextAction: 'پاسخ اتوماسیون/فروشنده' });
  const isNew = !existing;
  if (event.username) d.run('UPDATE conversations SET ig_username=? WHERE id=?', event.username, conv.id);
  if (typeof event.following === 'boolean') d.run('UPDATE conversations SET ig_following=? WHERE id=?', event.following ? 1 : 0, conv.id);
  if (['message', 'postback', 'story_reply', 'story_mention'].includes(event.type)) {
    d.run('UPDATE conversations SET last_customer_at=? WHERE id=?',
      event.timestamp || new Date().toISOString(), conv.id);
  }
  return { conv: d.one('SELECT * FROM conversations WHERE id=?', conv.id), isNew };
}
function logMsg(d, shopId, conversationId, direction, text, kind = 'text') {
  d.run('INSERT INTO ig_message_log(shop_id,conversation_id,direction,kind,text) VALUES(?,?,?,?,?)',
    shopId, conversationId || null, direction, kind, String(text || '').slice(0, 1000));
}
// 24h messaging window: free-form sends only within 24h of the customer's
// last message. Private replies to comments are exempt (7-day rule).
function withinWindow(conv, now = new Date()) {
  if (!conv?.last_customer_at) return false;
  return now - new Date(conv.last_customer_at) < 24 * 3600 * 1000;
}
function rateLimitHit(d, shopId, senderId, env = process.env) {
  const perSender = Number(env.INSTAGRAM_RATE_PER_MIN || 20);
  const since = new Date(Date.now() - 60000).toISOString().replace('T', ' ').slice(0, 19);
  const c = d.one('SELECT COUNT(*) c FROM ig_events WHERE shop_id=? AND sender_id=? AND created_at>=?', shopId, String(senderId), since).c;
  return c > perSender;
}

// ---------- Catalog-grounded answering (never invent a price) ----------
const PRICE_INTENT = /(قیمت|چنده|چند|موجود|هزینه|مبلغ|price|stock)/;
const ORDER_INTENT = /(سفارش|میخوام|می‌خوام|خرید|ثبت کن|بخرم|order)/;
function catalogAnswer(d, shopId, text) {
  const results = searchCatalog(d, shopId, text, 4).filter((r) => r.score >= 10);
  if (!results.length) return { kind: 'none', results };
  const top = results[0];
  const ambiguous = results.length > 1 && results[1].score >= top.score - 5 && results[1].id !== top.id;
  if (ambiguous) return { kind: 'ambiguous', results };
  const src = [top.sku ? `کد ${top.sku}` : null, top.unit ? `واحد: ${top.unit}` : null,
    top.catalogDate ? `لیست ${top.catalogDate}` : null, top.catalogSource ? `منبع: ${top.catalogSource}` : null]
    .filter(Boolean).join(' · ');
  return { kind: 'exact', product: top, results,
    reply: `${top.name}: ${top.price.toLocaleString('fa-IR')} تومان${top.inStock ? ' · موجود است' : ' · فعلاً ناموجود'}${src ? `\n(${src})` : ''}` };
}
async function answerDm(d, shopId, text, opts = {}) {
  const cat = catalogAnswer(d, shopId, text);
  if (cat.kind === 'exact') return { ...cat, source: 'catalog' };
  if (cat.kind === 'ambiguous') return { ...cat, source: 'catalog',
    reply: 'کدام مورد را می‌خواهید؟',
    quickReplies: cat.results.map((r) => ({ title: r.name.slice(0, 20), payload: `PRODUCT:${r.id}` })) };
  // LLM fallback, grounded ONLY in catalog rows; instructed never to invent.
  const catalog = d.q('SELECT id FROM products WHERE shop_id=? AND active=1 LIMIT 50', shopId)
    .map((p) => d.getProduct(shopId, p.id))
    .map((p) => `- ${p.name}: ${p.price} تومان${p.stock != null ? `، موجودی ${p.available}` : ''}`).join('\n');
  const llm = await llmChat(d, shopId, [
    { role: 'system', content: `تو دستیار فروش فروشگاهی. فقط بر اساس کاتالوگ زیر جواب بده. اگر قیمت یا موجودی در کاتالوگ نیست، هرگز عدد نساز؛ بگو برای بررسی به فروشنده ارجاع می‌دهی و سؤال روشن‌کننده بپرس. کوتاه و فارسی جواب بده.\nکاتالوگ:\n${catalog || '(خالی)'}` },
    { role: 'user', content: String(text).slice(0, 1000) },
  ], opts.llmFetch);
  if (llm && !/\d{4,}/.test(llm.replace(/[۰-۹]/g, ''))) return { kind: 'llm', reply: llm, source: 'llm', results: [] };
  if (llm) return { kind: 'llm', reply: llm, source: 'llm', results: [] };
  return { kind: 'unknown', source: 'none', results: [],
    reply: 'برای این مورد در کاتالوگ چیزی پیدا نکردم تا قیمت اشتباه ندهم. نام دقیق محصول را می‌فرمایید، یا با فروشنده صحبت کنید؟',
    quickReplies: [{ title: 'صحبت با فروشنده', payload: 'HUMAN' }, { title: 'مشاهده محصولات', payload: 'PRODUCTS' }] };
}

// ---------- Order from DM ----------
function paymentText(d, shopId, order) {
  const template = d.getSetting(shopId, 'ig_payment_link_template', '');
  const cardText = d.getSetting(shopId, 'ig_card_text', '');
  const total = order.financials.total;
  const lines = [`سفارش شما ثبت شد ✅`, `«${order.title}»`, `مبلغ: ${total.toLocaleString('fa-IR')} تومان`];
  if (template) lines.push('لینک پرداخت: ' + template.replace('{orderId}', order.id).replace('{amount}', total));
  else if (cardText) lines.push(cardText, 'بعد از پرداخت، عکس رسید را همین‌جا بفرستید تا سفارش قطعی شود.');
  else lines.push('برای پرداخت، فروشنده همین‌جا راهنمایی‌تان می‌کند؛ رسید را در همین گفت‌وگو بفرستید.');
  return lines.join('\n');
}
function orderFromDm(d, shopId, conv, product, qty = 1) {
  const order = d.createOrder(shopId, {
    title: product.name, amount: product.price * qty, channelKind: 'instagram',
    conversationId: conv.id, customerName: conv.customer_name,
    items: product.kind === 'service' ? [] : [{ productId: product.id, qty }],
    nextAction: 'بررسی سفارش دایرکت و رسید پرداخت',
    custom: { source: 'instagram_dm', productId: product.id, qty },
    idempotencyKey: undefined,
  });
  d.run("UPDATE conversations SET status='converted', unread=0 WHERE id=?", conv.id);
  return order;
}

// ---------- Main event handler ----------
async function handleIgEvent(d, shopId, event, client, opts = {}) {
  const now = opts.now || new Date();
  // Idempotency: same Meta event never replies/orders twice.
  const inserted = d.run(`INSERT OR IGNORE INTO ig_events(shop_id,event_key,type,sender_id,payload)
    VALUES(?,?,?,?,?)`, shopId, event.key, event.type, event.senderId || null,
    JSON.stringify({ text: event.text || '', mediaId: event.mediaId || null, payload: event.payload || '' }));
  if (!Number(inserted.changes)) return { handled: false, duplicate: true, action: 'duplicate' };
  const eventRowId = Number(inserted.lastInsertRowid);
  const finish = (action, extra = {}) => {
    d.run('UPDATE ig_events SET action=?, rule_id=COALESCE(?,rule_id) WHERE id=?', action, extra.ruleId || null, eventRowId);
    return { handled: true, action, ...extra };
  };
  if (rateLimitHit(d, shopId, event.senderId, opts.env)) return finish('rate_limited');

  const { conv, isNew } = igConversation(d, shopId, event);
  if (event.text) logMsg(d, shopId, conv.id, 'in', event.text, event.type);
  const send = async (fn, text, kind = 'text') => {
    const r = await fn();
    logMsg(d, shopId, conv.id, 'out', text, kind);
    return r;
  };
  const sendDm = async (text, quickReplies) => {
    if (!withinWindow(d.one('SELECT * FROM conversations WHERE id=?', conv.id), now)
        && event.type !== 'comment') {
      logMsg(d, shopId, conv.id, 'out', `[بلاک پنجره ۲۴ ساعته] ${text}`, 'blocked_window');
      return { sent: false, blocked: 'outside_24h_window' };
    }
    return quickReplies?.length
      ? send(() => client.sendQuickReplies(event.senderId, text, quickReplies), text, 'quick_replies')
      : send(() => client.sendText(event.senderId, text), text);
  };

  // Human handoff pause: automation stays silent until panel resumes it.
  const fresh = d.one('SELECT * FROM conversations WHERE id=?', conv.id);
  if (fresh.automation_paused) {
    d.run("UPDATE conversations SET next_action='پاسخ دستی فروشنده (اتوماسیون متوقف)' WHERE id=?", conv.id);
    return finish('paused_handoff', { conversationId: conv.id });
  }

  // --- Comment keyword -> DM (lead magnet) ---
  if (event.type === 'comment') {
    const rules = listRules(d, shopId).filter((r) => r.active && r.kind === 'keyword'
      && (!r.media_id || r.media_id === event.mediaId)
      && keywordMatches(event.text, r.keyword, r.match_type));
    rules.sort((a, b) => (b.media_id ? 1 : 0) - (a.media_id ? 1 : 0));
    const rule = rules[0];
    if (!rule) return finish('comment_no_rule', { conversationId: conv.id });
    if (rule.follow_gate) {
      const following = typeof event.following === 'boolean' ? event.following
        : (fresh.ig_following != null ? Boolean(fresh.ig_following) : await client.isFollowing(event.senderId));
      if (following !== true) {
        const text = 'سلام! برای دریافتش اول پیج رو فالو کن، بعد دکمهٔ «فالو کردم» رو بزن 👇';
        await send(() => client.privateReply(event.commentId, text), text, 'private_reply');
        await sendDm(text, [{ title: 'فالو کردم ✓', payload: `FOLLOWED:${rule.id}` }]);
        return finish('follow_gate_prompt', { ruleId: rule.id, conversationId: conv.id });
      }
    }
    const text = rule.reply_text || 'سلام! این هم چیزی که خواسته بودی 👇';
    const full = rule.link_url && !rule.button_text ? `${text}\n${rule.link_url}` : text;
    await send(() => client.privateReply(event.commentId, full), full, 'private_reply');
    if (rule.link_url && rule.button_text) {
      await send(() => client.sendButton(event.senderId, text, rule.button_text, rule.link_url), text, 'button');
    }
    return finish('private_reply', { ruleId: rule.id, conversationId: conv.id });
  }

  // --- Story reply / mention rules ---
  if (event.type === 'story_reply' || event.type === 'story_mention') {
    const rule = listRules(d, shopId).find((r) => r.active && r.kind === 'story'
      && (!r.keyword || keywordMatches(event.text, r.keyword, r.match_type)));
    if (rule) {
      const text = rule.link_url ? `${rule.reply_text}\n${rule.link_url}` : rule.reply_text;
      await sendDm(text);
      return finish('story_reply', { ruleId: rule.id, conversationId: conv.id });
    }
    // fall through to normal DM answering
  }

  const payload = event.payload || '';
  const text = String(event.text || '').trim();

  // --- Payload actions (quick replies / postbacks) ---
  if (payload.startsWith('FOLLOWED:')) {
    const rule = listRules(d, shopId).find((r) => r.id === Number(payload.split(':')[1]));
    const following = typeof event.following === 'boolean' ? event.following
      : (fresh.ig_following != null ? Boolean(fresh.ig_following) : await client.isFollowing(event.senderId));
    if (following === false) {
      await sendDm('هنوز فالو دیده نمی‌شه؛ فالو کن و دوباره بزن 🙏',
        [{ title: 'فالو کردم ✓', payload }]);
      return finish('follow_gate_wait', { ruleId: rule?.id, conversationId: conv.id });
    }
    if (rule) {
      const full = rule.link_url ? `${rule.reply_text}\n${rule.link_url}` : rule.reply_text;
      await sendDm(full);
      return finish('dm_sent', { ruleId: rule.id, conversationId: conv.id });
    }
  }
  if (payload === 'HUMAN' || /^(فروشنده|پشتیبانی|انسان)$/.test(normalizeFa(text))) {
    d.run("UPDATE conversations SET automation_paused=1, next_action='تحویل به فروشنده' WHERE id=?", conv.id);
    await sendDm('حتماً؛ پیام‌تون رو به فروشنده رسوندم و به‌زودی همین‌جا جواب می‌ده 🙏');
    return finish('handoff', { conversationId: conv.id });
  }
  if (payload === 'PRODUCTS') {
    const products = d.q('SELECT id FROM products WHERE shop_id=? AND active=1 LIMIT 10', shopId)
      .map((p) => d.getProduct(shopId, p.id));
    await sendDm(products.length
      ? 'محصولات:\n' + products.map((p) => `• ${p.name}: ${p.price.toLocaleString('fa-IR')} تومان`).join('\n')
      : 'فعلاً محصولی در کاتالوگ نیست.',
      products.slice(0, 5).map((p) => ({ title: `سفارش ${p.name}`.slice(0, 20), payload: `ORDER:${p.id}` })));
    return finish('products_list', { conversationId: conv.id });
  }
  if (payload.startsWith('PRODUCT:') || payload.startsWith('ORDER:')) {
    const product = d.getProduct(shopId, Number(payload.split(':')[1]));
    if (payload.startsWith('PRODUCT:')) {
      const cat = catalogAnswer(d, shopId, product.name);
      await sendDm(cat.reply || product.name,
        [{ title: 'ثبت سفارش', payload: `ORDER:${product.id}` }, { title: 'صحبت با فروشنده', payload: 'HUMAN' }]);
      return finish('product_info', { conversationId: conv.id, productId: product.id });
    }
    try {
      const order = orderFromDm(d, shopId, fresh, product);
      await sendDm(paymentText(d, shopId, order));
      return finish('order_created', { conversationId: conv.id, orderId: order.id });
    } catch (e) {
      await sendDm(`ثبت سفارش نشد: ${e.message}. فروشنده بررسی می‌کند.`);
      return finish('order_failed', { conversationId: conv.id, error: e.message });
    }
  }

  // --- Receipt photo attached to latest open order ---
  if (event.imageUrl) {
    const order = d.one(`SELECT * FROM orders WHERE shop_id=? AND conversation_id=? AND stage NOT IN ('delivered','cancelled')
      ORDER BY id DESC LIMIT 1`, shopId, conv.id)
      || d.one(`SELECT o.* FROM orders o JOIN conversations c ON c.id=o.conversation_id
        WHERE o.shop_id=? AND c.external_id=? AND o.stage NOT IN ('delivered','cancelled') ORDER BY o.id DESC LIMIT 1`,
        shopId, String(event.senderId));
    if (order) {
      const f = d.financials(shopId, order.id);
      const hash = crypto.createHash('sha256').update(event.imageUrl).digest('hex');
      const r = d.addPayment(shopId, order.id, { amount: Math.max(f.balance, 1), method: 'card_to_card',
        receiptHash: hash, idempotencyKey: `ig-receipt:${event.key}` });
      await sendDm('رسید رسید ✅ برای تأیید فروشنده ثبت شد؛ بعد از بررسی خبرتان می‌کنیم.');
      return finish('receipt_attached', { conversationId: conv.id, orderId: order.id, paymentId: r.payment.id });
    }
    await sendDm('عکس رسید را گرفتم، ولی سفارش بازی برایتان پیدا نکردم؛ فروشنده بررسی می‌کند.');
    return finish('receipt_no_order', { conversationId: conv.id });
  }

  // --- Active flow step ---
  if (fresh.ig_flow_id && fresh.ig_flow_step) {
    const flow = listFlows(d, shopId).find((f) => f.id === fresh.ig_flow_id && f.active);
    const step = flow?.steps.find((s) => s.id === fresh.ig_flow_step);
    if (flow && step) {
      const choice = (step.choices || []).find((c) =>
        payload === `FLOW:${flow.id}:${c.next}` || normalizeFa(text) === normalizeFa(c.label));
      if (choice) {
        if (choice.next === 'human') {
          d.run("UPDATE conversations SET automation_paused=1, ig_flow_id=NULL, ig_flow_step=NULL, next_action='تحویل به فروشنده' WHERE id=?", conv.id);
          await sendDm('به فروشنده وصل‌تون کردم 🙏');
          return finish('flow_handoff', { conversationId: conv.id });
        }
        if (choice.next === 'products' || choice.next === 'end') {
          d.run('UPDATE conversations SET ig_flow_id=NULL, ig_flow_step=NULL WHERE id=?', conv.id);
          if (choice.next === 'end') { await sendDm('ممنون! هر وقت خواستید همین‌جا پیام بدهید.'); return finish('flow_end', { conversationId: conv.id }); }
          return handleIgEvent(d, shopId, { ...event, key: event.key + ':products', payload: 'PRODUCTS', text: '' }, client, opts);
        }
        const next = flow.steps.find((s) => s.id === choice.next);
        if (next) {
          d.run('UPDATE conversations SET ig_flow_step=? WHERE id=?', next.id, conv.id);
          await sendDm(next.text, (next.choices || []).map((c) => ({ title: c.label, payload: `FLOW:${flow.id}:${c.next}` })));
          return finish('flow_step', { conversationId: conv.id, step: next.id });
        }
      }
      await sendDm(step.text, (step.choices || []).map((c) => ({ title: c.label, payload: `FLOW:${flow.id}:${c.next}` })));
      return finish('flow_repeat', { conversationId: conv.id, step: step.id });
    }
  }

  // --- Flow trigger / welcome ---
  const flow = listFlows(d, shopId).find((f) => f.active && f.trigger_keyword
    && keywordMatches(text, f.trigger_keyword, 'contains'));
  if (flow && flow.steps.length) {
    const first = flow.steps[0];
    d.run('UPDATE conversations SET ig_flow_id=?, ig_flow_step=? WHERE id=?', flow.id, first.id, conv.id);
    await sendDm(first.text, (first.choices || []).map((c) => ({ title: c.label, payload: `FLOW:${flow.id}:${c.next}` })));
    return finish('flow_start', { conversationId: conv.id, flowId: flow.id });
  }
  if (isNew) {
    const welcome = listRules(d, shopId).find((r) => r.active && r.kind === 'welcome');
    if (welcome && !PRICE_INTENT.test(normalizeFa(text)) && !ORDER_INTENT.test(normalizeFa(text))) {
      await sendDm(welcome.reply_text, [
        { title: 'مشاهده محصولات', payload: 'PRODUCTS' },
        { title: 'صحبت با فروشنده', payload: 'HUMAN' }]);
      return finish('welcome', { ruleId: welcome.id, conversationId: conv.id });
    }
  }

  // --- Price/stock/order intent from catalog ---
  if (PRICE_INTENT.test(normalizeFa(text)) || ORDER_INTENT.test(normalizeFa(text)) || text) {
    const ans = await answerDm(d, shopId, text, opts);
    if (ans.kind === 'exact' && ORDER_INTENT.test(normalizeFa(text))) {
      try {
        const order = orderFromDm(d, shopId, fresh, d.getProduct(shopId, ans.product.id));
        await sendDm(`${ans.reply}\n${paymentText(d, shopId, order)}`);
        return finish('order_created', { conversationId: conv.id, orderId: order.id });
      } catch (e) {
        await sendDm(`${ans.reply}\nثبت سفارش نشد: ${e.message}`);
        return finish('order_failed', { conversationId: conv.id, error: e.message });
      }
    }
    const qr = ans.quickReplies || (ans.kind === 'exact'
      ? [{ title: 'ثبت سفارش', payload: `ORDER:${ans.product.id}` }, { title: 'صحبت با فروشنده', payload: 'HUMAN' }]
      : undefined);
    await sendDm(ans.reply, qr);
    return finish(ans.kind === 'unknown' ? 'unknown_handoff_offer' : 'catalog_answer',
      { conversationId: conv.id, source: ans.source });
  }
  return finish('ignored', { conversationId: conv.id });
}
async function handleIgWebhook(d, shopId, body, client, opts = {}) {
  const results = [];
  for (const event of parseInstagramEvents(body)) {
    results.push(await handleIgEvent(d, shopId, event, client, opts));
  }
  return { ok: true, results };
}

// ---------- Status / settings / panel data ----------
function igStatus(d, shopId, env = process.env) {
  return {
    connected: Boolean(env.INSTAGRAM_ACCESS_TOKEN),
    env: {
      INSTAGRAM_ACCESS_TOKEN: Boolean(env.INSTAGRAM_ACCESS_TOKEN),
      INSTAGRAM_APP_SECRET: Boolean(env.INSTAGRAM_APP_SECRET),
      INSTAGRAM_VERIFY_TOKEN: Boolean(env.INSTAGRAM_VERIFY_TOKEN),
      INSTAGRAM_ACCOUNT_ID: Boolean(env.INSTAGRAM_ACCOUNT_ID),
    },
    webhookPath: '/api/webhooks/instagram',
    settings: {
      paymentLinkTemplate: d.getSetting(shopId, 'ig_payment_link_template', ''),
      cardText: d.getSetting(shopId, 'ig_card_text', ''),
    },
    rules: listRules(d, shopId), flows: listFlows(d, shopId), stats: campaignStats(d, shopId),
    conversations: d.q(`SELECT * FROM conversations WHERE shop_id=? AND channel_kind='instagram'
      ORDER BY updated_at DESC, id DESC LIMIT 50`, shopId),
    log: d.q('SELECT * FROM ig_message_log WHERE shop_id=? ORDER BY id DESC LIMIT 50', shopId).reverse(),
  };
}
function setIgSettings(d, shopId, { paymentLinkTemplate, cardText } = {}) {
  if (paymentLinkTemplate !== undefined) d.setSetting(shopId, 'ig_payment_link_template', String(paymentLinkTemplate).trim());
  if (cardText !== undefined) d.setSetting(shopId, 'ig_card_text', String(cardText).trim());
  return igStatus(d, shopId).settings;
}
function setAutomationPaused(d, shopId, conversationId, paused) {
  d.scoped('conversations', shopId, conversationId);
  d.run('UPDATE conversations SET automation_paused=?, next_action=? WHERE id=?',
    paused ? 1 : 0, paused ? 'پاسخ دستی فروشنده' : 'پاسخ اتوماسیون/فروشنده', conversationId);
  return d.one('SELECT * FROM conversations WHERE id=?', conversationId);
}

// ---------- Simulator (local proof without Meta) ----------
function fakeWebhook(scenario, input = {}) {
  const sender = input.senderId || 'sim-user-1';
  const username = input.username || 'moshtari_test';
  const now = Date.now();
  const msg = (message, extra = {}) => ({ object: 'instagram', entry: [{ id: 'sim-account',
    messaging: [{ sender: { id: sender, username }, recipient: { id: 'sim-account' },
      timestamp: now, message, ...extra }] }] });
  switch (scenario) {
    case 'comment_keyword': return { object: 'instagram', entry: [{ id: 'sim-account', changes: [{
      field: 'comments', value: { id: input.commentId || `sim-comment-${now}`, text: input.text || 'قیمت',
        from: { id: sender, username }, media: { id: input.mediaId || 'sim-post-1' },
        following: input.following } }] }] };
    case 'dm_price': return msg({ mid: `sim-${now}`, text: input.text || 'قیمت مانتو تابستانی چنده؟ موجوده؟' });
    case 'dm_order': return msg({ mid: `sim-${now}`, text: input.text || 'سفارش مانتو تابستانی میخوام' });
    case 'dm_text': return msg({ mid: `sim-${now}`, text: input.text || 'سلام' });
    case 'story_reply': return msg({ mid: `sim-${now}`, text: input.text || 'قیمت این چنده؟',
      reply_to: { story: { id: 'sim-story-1', url: 'https://example.invalid/story' } } });
    case 'quick_reply': return msg({ mid: `sim-${now}`, text: input.text || '',
      quick_reply: { payload: input.payload || 'PRODUCTS' } }, { following: input.following });
    case 'receipt': return msg({ mid: `sim-${now}`, attachments: [{ type: 'image',
      payload: { url: input.imageUrl || `https://example.invalid/receipt-${now}.jpg` } }] });
    default: throw new DomainError(`سناریوی نامعلوم: ${scenario}`);
  }
}
async function simulate(d, shopId, { scenario, ...input } = {}, opts = {}) {
  const client = createFakeIgClient();
  const body = fakeWebhook(scenario, input);
  const before = d.one('SELECT COALESCE(MAX(id),0) m FROM ig_message_log WHERE shop_id=?', shopId).m;
  const r = await handleIgWebhook(d, shopId, body, client, opts);
  const transcript = d.q('SELECT * FROM ig_message_log WHERE shop_id=? AND id>? ORDER BY id', shopId, before);
  return { scenario, results: r.results, sends: client.sent, transcript };
}

module.exports = { normalizeFa, keywordMatches, verifyWebhook, verifySignature,
  parseInstagramEvents, createIgClient, createFakeIgClient, refreshInstagramToken,
  updateEnvText, listRules, saveRule, deleteRule, listFlows, saveFlow, deleteFlow,
  campaignStats, catalogAnswer, answerDm, paymentText, orderFromDm, withinWindow,
  handleIgEvent, handleIgWebhook, igStatus, setIgSettings, setAutomationPaused,
  fakeWebhook, simulate };
