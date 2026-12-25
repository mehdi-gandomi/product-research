'use strict';
// Optional speech-to-text adapter (TinyASR/Shenava local, VajLabs, or a
// Whisper-compatible API). No key needed for the local TinyASR
// endpoint/command; VajLabs reads its key only from the server-side
// VAJLABS_API_KEY env var (never DB settings/UI/logs). When STT is off or
// fails, callers fall back to manual entry — voice is an accelerator only,
// and its transcript is a draft for review, never an auto-registered order.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFile } = require('node:child_process');
const { DomainError } = require('./domain');

const STT_PROVIDERS = {
  off: { label: 'خاموش (ورود دستی)', keyEnv: null },
  tinyasr: { label: 'TinyASR / شنوا محلی (بدون کلید، CPU)', keyEnv: null },
  vajlabs: { label: 'واج‌لبز (شور Sync / ماهور Async)', keyEnv: 'VAJLABS_API_KEY' },
  whisper: { label: 'Whisper سازگار با OpenAI (API)', keyEnv: 'STT_API_KEY' },
};

// VajLabs (https://vajlabs.ir/docs): shur-sync-stt for short voice notes
// (sync, <=2min/25MB), mahur-async-stt for long/specialized audio (async
// upload + poll). Model is chosen with the existing stt_model setting.
const VAJLABS_MODELS = ['shur-sync-stt', 'mahur-async-stt'];
const VAJLABS_DEFAULT_BASE = 'https://api.vajlabs.ir/v1';

function sttConfig(d, shopId) {
  const provider = d.getSetting(shopId, 'stt_provider', 'off');
  const p = STT_PROVIDERS[provider] || STT_PROVIDERS.off;
  const endpoint = d.getSetting(shopId, 'stt_endpoint', '') || process.env.STT_ENDPOINT || 'http://127.0.0.1:8765/transcribe';
  const command = process.env.STT_COMMAND || '';
  const storedModel = d.getSetting(shopId, 'stt_model', '');
  // A model left over from another provider must not leak into VajLabs:
  // anything but the two VajLabs models falls back to shur-sync-stt.
  const model = provider === 'vajlabs'
    ? (VAJLABS_MODELS.includes(storedModel) ? storedModel : 'shur-sync-stt')
    : storedModel || (provider === 'whisper' ? 'whisper-1' : 'shenava-rizeh-v1.6');
  return {
    provider, endpoint, command: Boolean(command), model,
    keyEnv: p.keyEnv,
    configured: provider === 'off' ? false
      : provider === 'tinyasr' ? Boolean(endpoint || command)
      : provider === 'vajlabs' ? Boolean(process.env.VAJLABS_API_KEY)
      : Boolean(process.env.STT_API_KEY),
  };
}

function sttStatus(d, shopId) {
  const cfg = sttConfig(d, shopId);
  return {
    selected: { provider: cfg.provider, model: cfg.model, endpoint: cfg.endpoint, configured: cfg.configured },
    providers: Object.entries(STT_PROVIDERS).map(([id, p]) => ({ id, label: p.label, keyEnv: p.keyEnv })),
    note: 'TinyASR محلی بدون کلید روی CPU کار می‌کند؛ واج‌لبز گزینهٔ دوم است و کلیدش فقط از VAJLABS_API_KEY سمت سرور خوانده می‌شود. اگر STT خاموش یا در دسترس نباشد، ورود دستی همیشه کار می‌کند.',
  };
}

function setSttConfig(d, shopId, { provider, model, endpoint } = {}) {
  if (provider !== undefined) {
    if (!STT_PROVIDERS[provider]) throw new DomainError('unknown STT provider');
    d.setSetting(shopId, 'stt_provider', provider);
  }
  if (model !== undefined) d.setSetting(shopId, 'stt_model', String(model).trim());
  if (endpoint !== undefined) {
    const u = String(endpoint).trim();
    if (u && !/^https?:\/\/[^\s]+$/i.test(u)) throw new DomainError('STT endpoint must be http(s)');
    d.setSetting(shopId, 'stt_endpoint', u);
  }
  return sttStatus(d, shopId);
}

async function testSttConnection(d, shopId, fetchImpl) {
  const cfg = sttConfig(d, shopId);
  if (cfg.provider === 'off') return { ok: false, provider: cfg.provider, error: 'STT خاموش است؛ ورود دستی فعال است' };
  if (cfg.provider === 'tinyasr' && cfg.command && !process.env.STT_ENDPOINT) {
    return { ok: true, provider: cfg.provider, model: cfg.model, mode: 'command' };
  }
  if (cfg.provider === 'vajlabs') {
    // No billed/live call just to test: only report whether the server-side
    // key is configured. A real check needs an actual (synthetic) voice.
    return process.env.VAJLABS_API_KEY
      ? { ok: true, provider: cfg.provider, model: cfg.model, mode: 'configured', note: 'کلید VAJLABS_API_KEY تنظیم است؛ تست زنده انجام نشد (بدون فراخوانی پولی).' }
      : { ok: false, provider: cfg.provider, model: cfg.model, error: 'کلید VAJLABS_API_KEY در .env سمت سرور تنظیم نیست' };
  }
  const doFetch = fetchImpl || globalThis.fetch;
  try {
    const healthUrl = cfg.provider === 'tinyasr'
      ? cfg.endpoint.replace(/\/transcribe\/?$/, '/health')
      : (process.env.STT_BASE_URL || 'https://api.openai.com/v1') + '/models';
    const headers = {};
    if (cfg.provider === 'whisper' && process.env.STT_API_KEY) headers.Authorization = `Bearer ${process.env.STT_API_KEY}`;
    const r = await doFetch(healthUrl, { method: 'GET', headers });
    return r.ok
      ? { ok: true, provider: cfg.provider, model: cfg.model }
      : { ok: false, provider: cfg.provider, error: `پاسخ ${r.status} از سرویس STT` };
  } catch (e) {
    return { ok: false, provider: cfg.provider, error: e.message };
  }
}

function runCommand(command, file, execImpl) {
  const run = execImpl || ((cmd, args, opts, cb) => execFile(cmd, args, opts, cb));
  const parts = command.split(/\s+/).filter(Boolean).map((a) => a.replace('{file}', file));
  return new Promise((resolve, reject) => {
    run(parts[0], parts.slice(1), { timeout: 120000 }, (err, stdout) =>
      err ? reject(err) : resolve(String(stdout).trim()));
  });
}

function vajlabsBase() {
  return (process.env.VAJLABS_BASE_URL || VAJLABS_DEFAULT_BASE).replace(/\/+$/, '');
}

// The key must never surface in errors/logs/UI, even if an upstream message
// echoes it back.
function sanitizeSecret(text, secret) {
  const out = String(text || '');
  return secret ? out.split(secret).join('<key>') : out;
}

function audioExt(mime) {
  const m = String(mime || '').toLowerCase();
  if (m.includes('ogg') || m.includes('opus')) return 'ogg';
  if (m.includes('mp3') || m.includes('mpeg')) return 'mp3';
  if (m.includes('mp4') || m.includes('m4a') || m.includes('aac')) return 'm4a';
  if (m.includes('webm')) return 'webm';
  if (m.includes('flac')) return 'flac';
  return 'wav';
}

async function readJsonSafe(r) {
  try { return await r.json(); } catch { return null; }
}

// VajLabs errors: {error:{code,message,request_id}} with 401/402/403/413/
// 415/429/5xx. Surface status + code, sanitized; caller falls back to manual.
function vajlabsHttpError(r, j, key) {
  const e = (j && j.error) || {};
  const detail = [e.code, e.message].filter(Boolean).join(': ');
  return new Error(sanitizeSecret(`واج‌لبز خطا داد: HTTP ${r.status}${detail ? ` (${detail})` : ''}`, key));
}

async function transcribeVajlabs(cfg, { audioBase64, mime }, doFetch) {
  const key = process.env.VAJLABS_API_KEY;
  const base = vajlabsBase();
  const headers = { Authorization: `Bearer ${key}` };
  const file = new Blob([Buffer.from(audioBase64, 'base64')], { type: mime || 'audio/wav' });
  const filename = `voice.${audioExt(mime)}`;

  if (cfg.model !== 'mahur-async-stt') {
    // Shur Sync: one multipart call, transcript in the response.
    const form = new FormData();
    form.append('file', file, filename);
    form.append('model', 'shur-sync-stt');
    const r = await doFetch(`${base}/transcriptions/sync`, { method: 'POST', headers, body: form });
    const j = await readJsonSafe(r);
    if (!r.ok) throw vajlabsHttpError(r, j, key);
    return {
      source: 'vajlabs', provider: cfg.provider, model: (j && j.model) || 'shur-sync-stt',
      text: (j && j.text) || '',
      tokens: j && Array.isArray(j.tokens) ? j.tokens : undefined,
      audioSeconds: j && j.audio_duration_ms ? j.audio_duration_ms / 1000 : undefined,
    };
  }

  // Mahur Async: upload file -> create job -> poll until completed/failed.
  const upload = new FormData();
  upload.append('file', file, filename);
  const up = await doFetch(`${base}/files`, { method: 'POST', headers, body: upload });
  const upJson = await readJsonSafe(up);
  if (!up.ok) throw vajlabsHttpError(up, upJson, key);
  if (!upJson || !upJson.id) throw new Error('واج‌لبز: شناسهٔ فایل در پاسخ آپلود نیست');

  const payload = { file_id: upJson.id, model: 'mahur-async-stt', language_hints: ['fa'] };
  // Optional shop vocabulary (product/brand names) from server env only.
  if (process.env.VAJLABS_CONTEXT) payload.context = process.env.VAJLABS_CONTEXT;
  const created = await doFetch(`${base}/transcriptions`, {
    method: 'POST',
    headers: { ...headers, 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const createdJson = await readJsonSafe(created);
  if (!created.ok) throw vajlabsHttpError(created, createdJson, key);
  if (!createdJson || !createdJson.id) throw new Error('واج‌لبز: شناسهٔ کار رونویسی در پاسخ نیست');

  const intervalMs = Math.max(0, Number(process.env.VAJLABS_POLL_INTERVAL_MS || 2000) || 0);
  const timeoutMs = Math.max(0, Number(process.env.VAJLABS_TIMEOUT_MS || 300000) || 0);
  const deadline = Date.now() + timeoutMs;
  for (;;) {
    const r = await doFetch(`${base}/transcriptions/${encodeURIComponent(createdJson.id)}`, { method: 'GET', headers });
    const j = await readJsonSafe(r);
    if (!r.ok) throw vajlabsHttpError(r, j, key);
    const status = j && j.status;
    if (status === 'completed') {
      const transcript = (j && j.transcript) || {};
      return {
        source: 'vajlabs', provider: cfg.provider, model: 'mahur-async-stt',
        text: transcript.text || '',
        segments: Array.isArray(transcript.segments) ? transcript.segments : undefined,
      };
    }
    if (status === 'failed') {
      const e = (j && j.error) || {};
      const detail = [e.code, e.message].filter(Boolean).join(': ');
      throw new Error(sanitizeSecret(`واج‌لبز: کار رونویسی ناموفق شد${detail ? ` (${detail})` : ''}`, key));
    }
    if (Date.now() >= deadline) throw new Error('واج‌لبز: رونویسی ماهور در مهلت مقرر تمام نشد');
    if (intervalMs) await new Promise((resolve) => setTimeout(resolve, intervalMs));
  }
}

// audioBase64: voice message / phone recording. Returns transcript, or a
// manual-fallback result (never throws for provider problems).
async function transcribeAudio(d, shopId, { audioBase64, mime } = {}, fetchImpl, execImpl) {
  const cfg = sttConfig(d, shopId);
  const manual = (error) => ({ source: 'manual', provider: cfg.provider, text: '', error: error || null,
    hint: 'متن ویس را دستی در فرم سفارش وارد کن.' });
  if (cfg.provider === 'off') return manual('STT خاموش است');
  if (!audioBase64) return manual('فایل صوتی ارسال نشده است');
  try {
    if (cfg.provider === 'tinyasr' && process.env.STT_COMMAND) {
      const ext = (mime || '').includes('ogg') ? 'ogg' : (mime || '').includes('mp3') ? 'mp3' : 'wav';
      const file = path.join(os.tmpdir(), `sefareshyar-voice-${Date.now()}.${ext}`);
      fs.writeFileSync(file, Buffer.from(audioBase64, 'base64'));
      try {
        const text = await runCommand(process.env.STT_COMMAND, file, execImpl);
        return { source: 'tinyasr', provider: cfg.provider, model: cfg.model, text };
      } finally { try { fs.unlinkSync(file); } catch { /* tmp cleanup */ } }
    }
    const doFetch = fetchImpl || globalThis.fetch;
    if (cfg.provider === 'tinyasr') {
      const r = await doFetch(cfg.endpoint, {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ audioBase64, mime: mime || 'audio/wav', language: 'fa' }),
      });
      if (!r.ok) throw new Error(`STT endpoint ${r.status}`);
      const j = await r.json();
      return { source: 'tinyasr', provider: cfg.provider, model: cfg.model, text: j.text || '' };
    }
    if (cfg.provider === 'vajlabs') {
      if (!process.env.VAJLABS_API_KEY) return manual('کلید VAJLABS_API_KEY در .env سمت سرور تنظیم نیست');
      return await transcribeVajlabs(cfg, { audioBase64, mime }, doFetch);
    }
    // Whisper-compatible API (multipart)
    if (!process.env.STT_API_KEY) return manual('کلید STT_API_KEY در .env نیست');
    const form = new FormData();
    form.append('file', new Blob([Buffer.from(audioBase64, 'base64')], { type: mime || 'audio/wav' }), 'voice.wav');
    form.append('model', cfg.model);
    form.append('language', 'fa');
    const r = await doFetch(`${(process.env.STT_BASE_URL || 'https://api.openai.com/v1').replace(/\/$/, '')}/audio/transcriptions`, {
      method: 'POST', headers: { Authorization: `Bearer ${process.env.STT_API_KEY}` }, body: form,
    });
    if (!r.ok) throw new Error(`Whisper API ${r.status}`);
    const j = await r.json();
    return { source: 'whisper', provider: cfg.provider, model: cfg.model, text: j.text || '' };
  } catch (e) {
    return manual(sanitizeSecret(e && e.message, process.env.VAJLABS_API_KEY));
  }
}

module.exports = { STT_PROVIDERS, sttConfig, sttStatus, setSttConfig, testSttConnection, transcribeAudio };
