'use strict';
const { DatabaseSync } = require('node:sqlite');
const fs = require('node:fs');
const path = require('node:path');

const SCHEMA = `
CREATE TABLE IF NOT EXISTS shops(
  id INTEGER PRIMARY KEY, name TEXT NOT NULL, business_type TEXT NOT NULL DEFAULT 'retail',
  brand_color TEXT NOT NULL DEFAULT '#0f766e', theme TEXT NOT NULL DEFAULT 'light',
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS users(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL REFERENCES shops(id),
  name TEXT NOT NULL, mobile TEXT, role TEXT NOT NULL DEFAULT 'admin',
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS channels(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, kind TEXT NOT NULL,
  label TEXT NOT NULL, mode TEXT NOT NULL DEFAULT 'manual', UNIQUE(shop_id,kind));
CREATE TABLE IF NOT EXISTS customers(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, name TEXT NOT NULL,
  mobile TEXT NOT NULL, tags TEXT NOT NULL DEFAULT '[]', note TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(shop_id,mobile));
CREATE TABLE IF NOT EXISTS conversations(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, channel_kind TEXT NOT NULL,
  customer_id INTEGER, customer_name TEXT, title TEXT, last_message TEXT,
  unread INTEGER NOT NULL DEFAULT 1, owner_user_id INTEGER, next_action TEXT,
  tags TEXT NOT NULL DEFAULT '[]', status TEXT NOT NULL DEFAULT 'open',
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS products(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, name TEXT NOT NULL,
  kind TEXT NOT NULL DEFAULT 'product', price INTEGER NOT NULL DEFAULT 0,
  stock INTEGER, min_stock INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS product_variants(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, product_id INTEGER NOT NULL,
  label TEXT NOT NULL, price INTEGER, stock INTEGER);
CREATE TABLE IF NOT EXISTS orders(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, customer_id INTEGER,
  conversation_id INTEGER, channel_kind TEXT NOT NULL DEFAULT 'instagram',
  title TEXT NOT NULL, amount INTEGER NOT NULL DEFAULT 0, shipping_fee INTEGER NOT NULL DEFAULT 0,
  stage TEXT NOT NULL DEFAULT 'new', shipping_status TEXT NOT NULL DEFAULT 'pending',
  owner_user_id INTEGER, next_action TEXT, due_at TEXT, custom TEXT NOT NULL DEFAULT '{}',
  current_version INTEGER NOT NULL DEFAULT 1, tracking_code TEXT,
  source_url TEXT, source_text TEXT, category TEXT, tags TEXT NOT NULL DEFAULT '[]',
  created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS order_versions(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, order_id INTEGER NOT NULL,
  version INTEGER NOT NULL, snapshot TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending',
  created_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(order_id,version));
CREATE TABLE IF NOT EXISTS payments(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, order_id INTEGER NOT NULL,
  amount INTEGER NOT NULL, method TEXT NOT NULL DEFAULT 'card_to_card',
  status TEXT NOT NULL DEFAULT 'pending_review', receipt_hash TEXT,
  idempotency_key TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE UNIQUE INDEX IF NOT EXISTS payments_idem ON payments(shop_id,idempotency_key) WHERE idempotency_key IS NOT NULL;
CREATE TABLE IF NOT EXISTS reservations(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, order_id INTEGER NOT NULL,
  product_id INTEGER, variant_id INTEGER, qty INTEGER NOT NULL DEFAULT 1,
  stage TEXT, expires_at TEXT, status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS capacity_slots(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, stage TEXT NOT NULL,
  day TEXT NOT NULL, capacity INTEGER NOT NULL, UNIQUE(shop_id,stage,day));
CREATE TABLE IF NOT EXISTS reply_templates(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS settings(
  shop_id INTEGER NOT NULL, key TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY(shop_id,key));
CREATE TABLE IF NOT EXISTS events(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, entity TEXT NOT NULL, entity_id INTEGER,
  type TEXT NOT NULL, payload TEXT NOT NULL DEFAULT '{}',
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS outbox(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, kind TEXT NOT NULL,
  entity_id INTEGER, dedupe_key TEXT NOT NULL, payload TEXT NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'pending', created_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE(shop_id,dedupe_key));
CREATE TABLE IF NOT EXISTS idempotency_keys(
  shop_id INTEGER NOT NULL, key TEXT NOT NULL, result TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now')), PRIMARY KEY(shop_id,key));
-- Instagram automation module (official Meta API only)
CREATE TABLE IF NOT EXISTS ig_rules(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL,
  kind TEXT NOT NULL DEFAULT 'keyword', name TEXT NOT NULL,
  keyword TEXT NOT NULL DEFAULT '', match_type TEXT NOT NULL DEFAULT 'contains',
  media_id TEXT, reply_text TEXT NOT NULL DEFAULT '', link_url TEXT, button_text TEXT,
  follow_gate INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS ig_flows(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, name TEXT NOT NULL,
  trigger_keyword TEXT NOT NULL DEFAULT '', steps TEXT NOT NULL DEFAULT '[]',
  active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS ig_events(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, event_key TEXT NOT NULL,
  type TEXT NOT NULL, sender_id TEXT, rule_id INTEGER, action TEXT,
  status TEXT NOT NULL DEFAULT 'processed', payload TEXT NOT NULL DEFAULT '{}',
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE(shop_id,event_key));
CREATE TABLE IF NOT EXISTS ig_message_log(
  id INTEGER PRIMARY KEY, shop_id INTEGER NOT NULL, conversation_id INTEGER,
  direction TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'text', text TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE INDEX IF NOT EXISTS ig_events_sender ON ig_events(shop_id,sender_id,created_at);
CREATE INDEX IF NOT EXISTS ig_log_conv ON ig_message_log(shop_id,conversation_id,id);
`;

function openDb(file) {
  if (file && file !== ':memory:') fs.mkdirSync(path.dirname(file), { recursive: true });
  const db = new DatabaseSync(file || ':memory:');
  // WAL + busy_timeout: panel and bot-polling processes/containers share one DB file safely.
  db.exec('PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
  db.exec(SCHEMA);
  // Additive migrations for integrations (WooCommerce import, catalog, bots)
  const addColumn = (table, column, type) => {
    const cols = db.prepare(`PRAGMA table_info(${table})`).all().map((c) => c.name);
    if (!cols.includes(column)) db.exec(`ALTER TABLE ${table} ADD COLUMN ${column} ${type}`);
  };
  addColumn('products', 'sku', 'TEXT');
  addColumn('orders', 'external_id', 'TEXT');
  addColumn('conversations', 'external_id', 'TEXT');
  // Manual entry (paste text/link) + manual category/tags, like Tarfandyar panel controls
  addColumn('orders', 'source_url', 'TEXT');
  addColumn('orders', 'source_text', 'TEXT');
  addColumn('orders', 'category', 'TEXT');
  addColumn('orders', 'tags', "TEXT NOT NULL DEFAULT '[]'");
  // Instagram automation state on conversations + catalog source on products
  addColumn('conversations', 'automation_paused', 'INTEGER NOT NULL DEFAULT 0');
  addColumn('conversations', 'ig_flow_id', 'INTEGER');
  addColumn('conversations', 'ig_flow_step', 'TEXT');
  addColumn('conversations', 'last_customer_at', 'TEXT');
  addColumn('conversations', 'ig_username', 'TEXT');
  addColumn('conversations', 'ig_following', 'INTEGER');
  addColumn('products', 'unit', 'TEXT');
  addColumn('products', 'catalog_source', 'TEXT');
  addColumn('products', 'catalog_date', 'TEXT');
  db.exec(`CREATE UNIQUE INDEX IF NOT EXISTS orders_external ON orders(shop_id,channel_kind,external_id) WHERE external_id IS NOT NULL;
           CREATE UNIQUE INDEX IF NOT EXISTS conversations_external ON conversations(shop_id,channel_kind,external_id) WHERE external_id IS NOT NULL;
           CREATE INDEX IF NOT EXISTS products_sku ON products(shop_id,sku);`);
  return db;
}
module.exports = { openDb, SCHEMA };
