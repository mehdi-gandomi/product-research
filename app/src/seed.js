'use strict';
const path = require('node:path');
const { openDb } = require('./db');
const { createDomain } = require('./domain');

function seed(db) {
  const d = createDomain(db);
  const existing = db.prepare('SELECT id FROM shops LIMIT 1').get();
  if (existing) return existing.id;
  const { shop, ownerId } = d.createShop({ name: 'فروشگاه من', businessType: 'retail', ownerName: 'مهدی' });
  const admin = d.addTeamMember(shop.id, { name: 'ادمین فروش', role: 'admin' });
  const p1 = d.addProduct(shop.id, { name: 'مانتو تابستانی', price: 1450000, stock: 12, minStock: 2, variants: [{ label: 'مشکی / M', stock: 5 }, { label: 'کرم / L', stock: 7 }] });
  d.addProduct(shop.id, { name: 'کیک سفارشی', kind: 'product', price: 980000, stock: null });
  d.addProduct(shop.id, { name: 'مشاوره تخصصی', kind: 'service', price: 500000 });
  const conv = d.addConversation(shop.id, { channelKind: 'instagram', customerName: 'سارا محمدی', mobile: '09123456789', title: 'سؤال موجودی مانتو', lastMessage: 'رنگ مشکی سایز M دارید؟', ownerUserId: admin.id, nextAction: 'ارسال قیمت و فرم سفارش' });
  d.addConversation(shop.id, { channelKind: 'whatsapp', customerName: 'رضا کریمی', mobile: '09351234567', title: 'پیگیری ارسال', lastMessage: 'کد رهگیری رو می‌فرستید؟', nextAction: 'ارسال کد رهگیری' });
  const order = d.createOrder(shop.id, { title: 'مانتو مشکی سایز M', amount: 1450000, shippingFee: 80000, channelKind: 'instagram', customerName: 'سارا محمدی', mobile: '09123456789', conversationId: conv.id, ownerUserId: admin.id, nextAction: 'بررسی رسید بیعانه', items: [{ productId: p1.id, qty: 1 }] });
  d.addPayment(shop.id, order.id, { amount: 500000, method: 'card_to_card', receiptHash: 'demo-receipt-1' });
  d.addTemplate(shop.id, 'اعلام مبلغ', 'مبلغ سفارش با هزینه ارسال مشخص شد؛ لطفاً رسید را همین‌جا بفرستید تا سفارش قطعی شود.');
  // Instagram automation samples so the simulator works out of the box
  const { saveRule, saveFlow } = require('./instagram');
  saveRule(d, shop.id, { kind: 'welcome', name: 'خوش‌آمد دایرکت',
    replyText: 'سلام! به فروشگاه ما خوش آمدید 🌸 قیمت و موجودی هر محصول را همین‌جا بپرسید یا از دکمه‌ها انتخاب کنید.' });
  saveRule(d, shop.id, { kind: 'keyword', name: 'لیدمگنت قیمت', keyword: 'قیمت',
    replyText: 'سلام! لیست قیمت و لینک سفارش رو برات فرستادم 👇', linkUrl: 'https://example.com/price-list', buttonText: 'مشاهده لیست قیمت' });
  saveRule(d, shop.id, { kind: 'story', name: 'پاسخ استوری', keyword: 'قیمت',
    replyText: 'سلام! قیمت و موجودی محصول استوری رو همین‌جا بپرس تا از کاتالوگ دقیق بگم.' });
  saveFlow(d, shop.id, { name: 'شروع خرید', triggerKeyword: 'شروع', steps: [
    { id: 'start', text: 'سلام! چی لازم داری؟', choices: [
      { label: 'مشاهده محصولات', next: 'products' }, { label: 'سؤال دارم', next: 'ask' },
      { label: 'صحبت با فروشنده', next: 'human' }] },
    { id: 'ask', text: 'سؤالت رو بپرس؛ قیمت و موجودی رو از کاتالوگ جواب می‌دم.', choices: [
      { label: 'مشاهده محصولات', next: 'products' }, { label: 'تمام', next: 'end' }] },
  ] });
  d.addTemplate(shop.id, 'کد رهگیری', 'سفارش شما ارسال شد و کد رهگیری در خلاصه سفارش قابل مشاهده است.');
  return shop.id;
}
if (require.main === module) {
  const file = process.env.DB_FILE || path.join(__dirname, '..', 'data', 'sefareshyar.db');
  const db = openDb(file);
  console.log('seeded shop', seed(db));
}
module.exports = { seed };
