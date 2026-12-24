'use strict';
const { priceInquiryReply } = require('./integrations');
const { parseNumber } = require('./csv');

// Telegram / Bale bot clients. Tokens come from the environment only;
// fetch is injectable so tests run against a mock and no real token is needed.
const BOT_PROVIDERS = {
  telegram: { label: 'تلگرام', tokenEnv: 'TELEGRAM_BOT_TOKEN', baseEnv: 'TELEGRAM_API_BASE', defaultBase: 'https://api.telegram.org' },
  bale: { label: 'بله', tokenEnv: 'BALE_BOT_TOKEN', baseEnv: 'BALE_API_BASE', defaultBase: 'https://tapi.bale.ai' },
};

function createBotClient(kind, { env = process.env, fetchFn = globalThis.fetch } = {}) {
  const cfg = BOT_PROVIDERS[kind];
  if (!cfg) throw new Error(`unknown bot provider: ${kind}`);
  const token = env[cfg.tokenEnv] || '';
  const base = (env[cfg.baseEnv] || cfg.defaultBase).replace(/\/$/, '');
  async function call(method, payload = {}) {
    if (!token) return { ok: false, skipped: true, reason: `${cfg.tokenEnv} not set` };
    const res = await fetchFn(`${base}/bot${token}/${method}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.ok === false) throw new Error(`${kind} ${method} failed: ${data.description || res.status}`);
    return data;
  }
  return {
    kind, configured: Boolean(token),
    sendMessage: (chatId, text) => call('sendMessage', { chat_id: chatId, text }),
    getUpdates: (offset) => call('getUpdates', { offset, timeout: 0, allowed_updates: ['message'] }),
    setWebhook: (url, secret) => call('setWebhook', { url, secret_token: secret || undefined, allowed_updates: ['message'] }),
    getMe: () => call('getMe'),
  };
}

const HELP = [
  'سلام! به سفارش‌یار خوش آمدید.',
  '• قیمت یک محصول را بپرسید، مثلاً: قیمت مانتو',
  '• برای ثبت سفارش بنویسید: سفارش <نام محصول> <مبلغ>',
  '• رسید پرداخت را همین‌جا بفرستید تا به سفارش شما بچسبد.',
].join('\n');

// Handle one Telegram/Bale update: inquiry -> catalog answer, order -> order,
// anything else -> conversation in the unified queue with next action.
async function handleBotUpdate(d, shopId, kind, update, client) {
  const msg = update?.message || update?.edited_message;
  if (!msg || !msg.chat) return { handled: false, reason: 'no message' };
  const chatId = msg.chat.id;
  const fromName = [msg.from?.first_name, msg.from?.last_name].filter(Boolean).join(' ') || msg.from?.username || 'مشتری';
  const text = String(msg.text || msg.caption || '').trim();
  const conv = d.addConversation(shopId, {
    channelKind: kind, customerName: fromName, title: `گفت‌وگوی ${BOT_PROVIDERS[kind].label}`,
    lastMessage: text || '[پیام بدون متن]', externalId: chatId, nextAction: 'پاسخ به مشتری',
  });
  let reply = null, action = 'conversation', orderId = null;

  const orderMatch = text.match(/^(?:\/order|سفارش)\s+(.+?)(?:\s+([0-9۰-۹,٬]+))?$/);
  if (!text || /^\/(start|help)/.test(text)) {
    reply = HELP; action = 'help';
  } else if (orderMatch) {
    const order = d.convertConversation(shopId, conv.id, {
      title: orderMatch[1].trim(), amount: orderMatch[2] ? parseNumber(orderMatch[2]) : 0,
      customerName: fromName, nextAction: 'تأیید سفارش ربات و اعلام مبلغ و روش پرداخت',
    });
    orderId = order.id; action = 'order';
    reply = `سفارش شما ثبت شد (شماره ${order.id}). فروشنده مبلغ نهایی و روش پرداخت را همین‌جا اعلام می‌کند.`;
  } else if (/قیمت|price|موجود/.test(text) || !msg.photo) {
    const inquiry = priceInquiryReply(d, shopId, text.replace(/^(قیمت|price)\s*/, ''));
    reply = inquiry.reply; action = inquiry.results.length ? 'price_inquiry' : 'conversation';
    if (!inquiry.results.length) {
      d.run('UPDATE conversations SET next_action=? WHERE id=?', 'پاسخ دستی به استعلام بدون نتیجهٔ کاتالوگ', conv.id);
    }
  }
  if (msg.photo?.length) {
    // Receipt photo: attach as pending-review payment on the customer's latest open order
    const latest = d.one(
      "SELECT o.id FROM orders o JOIN conversations c ON c.id=o.conversation_id WHERE o.shop_id=? AND c.external_id=? AND o.stage<>'cancelled' ORDER BY o.id DESC",
      shopId, String(chatId));
    if (latest) {
      const fileId = msg.photo[msg.photo.length - 1].file_id;
      const amountMatch = text.match(/([0-9۰-۹,٬]{4,})/);
      const pay = d.addPayment(shopId, latest.id, {
        amount: amountMatch ? parseNumber(amountMatch[1]) : 1,
        method: kind === 'bale' ? 'bale_wallet' : 'card_to_card',
        receiptHash: d.receiptHash(Buffer.from(`${kind}:${fileId}`)),
        idempotencyKey: `${kind}-receipt:${fileId}`,
      });
      action = 'receipt'; orderId = latest.id;
      reply = pay.duplicateReceipt
        ? 'این رسید قبلاً برای سفارش دیگری ثبت شده و برای بررسی فروشنده علامت خورد.'
        : 'رسید شما به سفارش چسبید و در صف بررسی فروشنده قرار گرفت.';
    } else {
      reply = 'رسید رسید؛ اما سفارش بازی برای شما پیدا نشد. اول سفارش را ثبت کنید تا رسید به آن بچسبد.';
      action = 'receipt_no_order';
    }
  }
  let sent = null;
  if (reply && client) sent = await client.sendMessage(chatId, reply);
  d.event(shopId, 'conversation', conv.id, 'bot_update', { kind, action, orderId });
  return { handled: true, action, conversationId: conv.id, orderId, reply, sent };
}

// Long-polling loop step (one batch); used by src/bot-poll.js in production
async function pollOnce(d, shopId, kind, client, offset) {
  const data = await client.getUpdates(offset);
  if (data.skipped) return { skipped: true, nextOffset: offset, handled: 0 };
  let nextOffset = offset, handled = 0;
  for (const update of data.result || []) {
    await handleBotUpdate(d, shopId, kind, update, client);
    nextOffset = Math.max(nextOffset || 0, update.update_id + 1);
    handled++;
  }
  return { nextOffset, handled };
}

module.exports = { BOT_PROVIDERS, createBotClient, handleBotUpdate, pollOnce, HELP };
