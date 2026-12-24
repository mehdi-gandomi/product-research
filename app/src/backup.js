'use strict';
const fs = require('node:fs');
const path = require('node:path');
const { DatabaseSync } = require('node:sqlite');

// Consistent SQLite backup via VACUUM INTO, with retention pruning.
function backupDb(dbFile, backupDir, { keep = 14, now = new Date() } = {}) {
  if (!dbFile || dbFile === ':memory:') throw new Error('backup needs a file database');
  fs.mkdirSync(backupDir, { recursive: true });
  const stamp = now.toISOString().replace(/[:.]/g, '-');
  const target = path.join(backupDir, `sefareshyar-${stamp}.db`);
  const db = new DatabaseSync(dbFile);
  try { db.exec(`VACUUM INTO '${target.replace(/'/g, "''")}'`); } finally { db.close(); }
  const files = fs.readdirSync(backupDir)
    .filter((f) => /^sefareshyar-.*\.db$/.test(f)).sort().reverse();
  const pruned = files.slice(keep);
  for (const f of pruned) fs.rmSync(path.join(backupDir, f));
  return { target, size: fs.statSync(target).size, pruned: pruned.length };
}

if (require.main === module) {
  const dbFile = process.env.DB_FILE || path.join(__dirname, '..', 'data', 'sefareshyar.db');
  const dir = process.env.BACKUP_DIR || path.join(__dirname, '..', 'data', 'backups');
  const keep = Number(process.env.BACKUP_KEEP || 14);
  console.log(JSON.stringify(backupDb(dbFile, dir, { keep })));
}
module.exports = { backupDb };
