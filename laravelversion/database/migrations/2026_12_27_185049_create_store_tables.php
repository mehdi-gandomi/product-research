<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'

CREATE TABLE IF NOT EXISTS shops(
  id INTEGER PRIMARY KEY, name TEXT NOT NULL, business_type TEXT NOT NULL DEFAULT 'retail',
  brand_color TEXT NOT NULL DEFAULT '#0f766e', theme TEXT NOT NULL DEFAULT 'light',
  created_at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS shop_agents(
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
ALTER TABLE products ADD COLUMN sku TEXT;
ALTER TABLE orders ADD COLUMN external_id TEXT;
ALTER TABLE conversations ADD COLUMN external_id TEXT;
ALTER TABLE conversations ADD COLUMN automation_paused INTEGER NOT NULL DEFAULT 0;
ALTER TABLE conversations ADD COLUMN ig_flow_id INTEGER;
ALTER TABLE conversations ADD COLUMN ig_flow_step TEXT;
ALTER TABLE conversations ADD COLUMN last_customer_at TEXT;
ALTER TABLE conversations ADD COLUMN ig_username TEXT;
ALTER TABLE conversations ADD COLUMN ig_following INTEGER;
ALTER TABLE products ADD COLUMN unit TEXT;
ALTER TABLE products ADD COLUMN catalog_source TEXT;
ALTER TABLE products ADD COLUMN catalog_date TEXT;
CREATE UNIQUE INDEX IF NOT EXISTS orders_external ON orders(shop_id,channel_kind,external_id) WHERE external_id IS NOT NULL;
           CREATE UNIQUE INDEX IF NOT EXISTS conversations_external ON conversations(shop_id,channel_kind,external_id) WHERE external_id IS NOT NULL;
           CREATE INDEX IF NOT EXISTS products_sku ON products(shop_id,sku);
ALTER TABLE users ADD COLUMN shop_id INTEGER;
ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT 'sales';
INSERT INTO shops(name) VALUES('فروشگاه من');
UPDATE users SET shop_id=1,role='admin' WHERE id=1;
CREATE UNIQUE INDEX proof_once ON payments(shop_id,receipt_hash) WHERE receipt_hash IS NOT NULL AND status!='rejected';
CREATE TABLE inbox_events(id INTEGER PRIMARY KEY,shop_id INTEGER,channel TEXT,external_id TEXT,conversation_id INTEGER,body TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(shop_id,channel,external_id));
SQL);
    }

    public function down(): void
    {
        Schema::table('users', fn ($table) => $table->dropColumn(['shop_id', 'role']));
        foreach (['inbox_events', 'ig_message_log', 'ig_events', 'ig_flows', 'ig_rules', 'idempotency_keys', 'outbox', 'events', 'settings', 'reply_templates', 'capacity_slots', 'reservations', 'payments', 'order_versions', 'orders', 'product_variants', 'products', 'conversations', 'customers', 'channels', 'shop_agents', 'shops'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
