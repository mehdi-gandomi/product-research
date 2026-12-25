'use strict';
// Optional speech-to-text adapter (TinyASR/Shenava local, or Whisper-compatible
// API). No key needed for the local TinyASR endpoint/command. When STT is off
// or fails, callers fall back to manual entry — voice is an accelerator only.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFile } = require('node:child_process');
const { DomainError } = require('./domain');

const STT_PROVIDERS = {
  off: { label: 'خاموش (ورود دستی)', keyEnv: null },
  tinyasr: { label: 'TinyASR / شنوا محلی (بدون کلید، CPU)', keyEnv: null },
  whisper: { label: 'Whisper سازگار با OpenAI (API)', keyEnv: 'STT_API_KEY' },
};

function sttConfig(d, shopId) {
  const provider = d.getSetting(shopId, 'stt_provider', 'off');
  const p = STT_PROVIDERS[provider] || STT_PROVIDERS.off;
  const endpoint = d.getSetting(shopId, 'stt_endpoint', '') || process.env.STT_ENDPOINT || 'http://127.0.0.1:8765/transcribe';
  const command = process.env.STT_COMMAND || '';
  return {
    provider, endpoint, command: Boolean(command),
    model: d.getSetting(shopId, 'stt_model', '') || (provider === 'whisper' ? 'whisper-1' : 'shenava-rizeh-v1.6'),
    keyEnv: p.keyEnv,
    configured: provider === 'off' ? false
      : provider === 'tinyasr' ? Boolean(endpoint || command)
      : Boolean(process.env.STT_API_KEY),
  };
}

function sttStatus(d, shopId) {
  const cfg = sttConfig(d, shopId);
  return {
    selected: { provider: cfg.provider, model: cfg.model, endpoint: cfg.endpoint, configured: cfg.configured },
    providers: Object.entries(STT_PROVIDERS).map(([id, p]) => ({ id, label: p.label, keyEnv: p.keyEnv })),
    note: 'TinyASR محلی بدون کلید روی CPU کار می‌کند؛ اگر خاموش یا در دسترس نباشد، ورود دستی همیشه کار می‌کند.',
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
    return manual(e.message);
  }
}

module.exports = { STT_PROVIDERS, sttConfig, sttStatus, setSttConfig, testSttConnection, transcribeAudio };
