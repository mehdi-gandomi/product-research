'use strict';
// Optional long-polling runner when webhooks are not reachable.
// Usage: TELEGRAM_BOT_TOKEN=... BALE_BOT_TOKEN=... npm run bots
const path = require('node:path');
const { openDb } = require('./db');
const { createDomain } = require('./domain');
const { seed } = require('./seed');
const { createBotClient, pollOnce, BOT_PROVIDERS } = require('./bots');

async function main() {
  const db = openDb(process.env.DB_FILE || path.join(__dirname, '..', 'data', 'sefareshyar.db'));
  const shopId = seed(db);
  const d = createDomain(db);
  const clients = Object.keys(BOT_PROVIDERS)
    .map((kind) => createBotClient(kind)).filter((c) => c.configured);
  if (!clients.length) {
    console.log('No bot token configured (TELEGRAM_BOT_TOKEN / BALE_BOT_TOKEN); nothing to poll.');
    return;
  }
  const offsets = {};
  console.log(`Polling: ${clients.map((c) => c.kind).join(', ')}`);
  for (;;) {
    for (const client of clients) {
      try {
        const r = await pollOnce(d, shopId, client.kind, client, offsets[client.kind]);
        offsets[client.kind] = r.nextOffset;
        if (r.handled) console.log(client.kind, 'handled', r.handled);
      } catch (e) { console.error(client.kind, e.message); }
    }
    await new Promise((r) => setTimeout(r, Number(process.env.BOT_POLL_MS || 3000)));
  }
}
if (require.main === module) main();
module.exports = { main };
