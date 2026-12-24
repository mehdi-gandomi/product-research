'use strict';
const zlib = require('node:zlib');

// Persian/Arabic digit + letter normalization for matching and numbers
function normalizeText(s) {
  return String(s ?? '')
    .replace(/[۰-۹]/g, (c) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c))
    .replace(/[٠-٩]/g, (c) => '٠١٢٣٤٥٦٧٨٩'.indexOf(c))
    .replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/ة/g, 'ه')
    .replace(/‌/g, ' ').replace(/\s+/g, ' ').trim().toLowerCase();
}
function parseNumber(s) {
  if (typeof s === 'number') return s;
  const clean = normalizeText(s).replace(/[,٬\s]/g, '').replace(/[^0-9.\-]/g, '');
  const n = Number(clean);
  return Number.isFinite(n) ? Math.round(n) : 0;
}

// Minimal RFC4180 CSV/TSV parser (quotes, embedded newlines, BOM, delimiter sniffing)
function parseCsv(text) {
  const src = String(text).replace(/^﻿/, '');
  const firstLine = src.split(/\r?\n/, 1)[0] || '';
  const delim = ['\t', ';', ','].sort((a, b) =>
    firstLine.split(b).length - firstLine.split(a).length)[0];
  const rows = [];
  let row = [], field = '', inQuotes = false;
  for (let i = 0; i < src.length; i++) {
    const c = src[i];
    if (inQuotes) {
      if (c === '"') { if (src[i + 1] === '"') { field += '"'; i++; } else inQuotes = false; }
      else field += c;
    } else if (c === '"') inQuotes = true;
    else if (c === delim) { row.push(field); field = ''; }
    else if (c === '\n' || c === '\r') {
      if (c === '\r' && src[i + 1] === '\n') i++;
      row.push(field); field = '';
      if (row.some((v) => v.trim() !== '')) rows.push(row);
      row = [];
    } else field += c;
  }
  row.push(field);
  if (row.some((v) => v.trim() !== '')) rows.push(row);
  if (!rows.length) return { headers: [], records: [] };
  const headers = rows[0].map((h) => h.trim());
  const records = rows.slice(1).map((r) => {
    const rec = {};
    headers.forEach((h, i) => { rec[h] = (r[i] ?? '').trim(); });
    return rec;
  });
  return { headers, records };
}

// Minimal XLSX reader (stored/deflated zip entries, shared strings, first sheet)
function unzipEntries(buffer) {
  const entries = {};
  let off = 0;
  while (off + 30 <= buffer.length && buffer.readUInt32LE(off) === 0x04034b50) {
    const method = buffer.readUInt16LE(off + 8);
    const compSize = buffer.readUInt32LE(off + 18);
    const nameLen = buffer.readUInt16LE(off + 26);
    const extraLen = buffer.readUInt16LE(off + 28);
    const name = buffer.toString('utf8', off + 30, off + 30 + nameLen);
    const start = off + 30 + nameLen + extraLen;
    const data = buffer.subarray(start, start + compSize);
    entries[name] = method === 8 ? zlib.inflateRawSync(data) : Buffer.from(data);
    off = start + compSize;
  }
  return entries;
}
const xmlUnescape = (s) => s.replace(/&lt;/g, '<').replace(/&gt;/g, '>')
  .replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&amp;/g, '&');
function parseXlsx(buffer) {
  const entries = unzipEntries(buffer);
  const shared = [];
  if (entries['xl/sharedStrings.xml']) {
    const xml = entries['xl/sharedStrings.xml'].toString('utf8');
    for (const m of xml.matchAll(/<si>([\s\S]*?)<\/si>/g)) {
      shared.push([...m[1].matchAll(/<t[^>]*>([\s\S]*?)<\/t>/g)].map((t) => xmlUnescape(t[1])).join(''));
    }
  }
  const sheetName = Object.keys(entries).find((n) => /^xl\/worksheets\/sheet\d+\.xml$/.test(n));
  if (!sheetName) throw new Error('xlsx: no worksheet found');
  const xml = entries[sheetName].toString('utf8');
  const rows = [];
  for (const rowMatch of xml.matchAll(/<row[^>]*>([\s\S]*?)<\/row>/g)) {
    const cells = [];
    for (const cell of rowMatch[1].matchAll(/<c\s+([^>]*)>([\s\S]*?)<\/c>|<c\s+([^>]*)\/>/g)) {
      const attrs = cell[1] || cell[3] || '';
      const ref = /r="([A-Z]+)\d+"/.exec(attrs);
      let col = 0;
      if (ref) for (const ch of ref[1]) col = col * 26 + (ch.charCodeAt(0) - 64);
      const inner = cell[2] || '';
      const type = /t="(\w+)"/.exec(attrs)?.[1];
      let value = '';
      if (type === 'inlineStr') value = [...inner.matchAll(/<t[^>]*>([\s\S]*?)<\/t>/g)].map((t) => xmlUnescape(t[1])).join('');
      else {
        const v = /<v>([\s\S]*?)<\/v>/.exec(inner)?.[1] ?? '';
        value = type === 's' ? (shared[Number(v)] ?? '') : xmlUnescape(v);
      }
      cells[col - 1] = value;
    }
    rows.push(Array.from({ length: cells.length }, (_, i) => cells[i] ?? ''));
  }
  if (!rows.length) return { headers: [], records: [] };
  const headers = rows[0].map((h) => String(h).trim());
  const records = rows.slice(1).filter((r) => r.some((v) => String(v).trim() !== ''))
    .map((r) => { const rec = {}; headers.forEach((h, i) => { rec[h] = String(r[i] ?? '').trim(); }); return rec; });
  return { headers, records };
}

// Accept CSV/TSV text or base64 XLSX; returns {headers, records}
function parseSpreadsheet({ csv, xlsxBase64 }) {
  if (xlsxBase64) return parseXlsx(Buffer.from(xlsxBase64, 'base64'));
  if (csv) return parseCsv(csv);
  throw new Error('csv or xlsxBase64 required');
}
module.exports = { parseCsv, parseXlsx, parseSpreadsheet, normalizeText, parseNumber };
