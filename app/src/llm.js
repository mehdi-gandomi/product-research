'use strict';
// LLM management for the panel. API keys live ONLY in .env (never in DB, never
// returned to the panel — only configured/not-configured status). All providers
// speak the OpenAI-compatible API, so switching provider/model is just config.
const { parsePastedOrder, DomainError } = require('./domain');

const PROVIDERS = {
  avalai: { label: 'AvalAI (پیش‌فرض، پرداخت ریالی)', baseUrl: 'https://api.avalai.ir/v1', keyEnv: 'AVALAI_API_KEY', defaultModel: 'deepseek-flash' },
  openai: { label: 'OpenAI', baseUrl: 'https://api.openai.com/v1', keyEnv: 'OPENAI_API_KEY', defaultModel: 'gpt-4o-mini' },
  nvidia: { label: 'NVIDIA', baseUrl: 'https://integrate.api.nvidia.com/v1', keyEnv: 'NVIDIA_API_KEY', defaultModel: 'meta/llama-3.3-70b-instruct' },
  ollama: { label: 'Ollama محلی (بدون کلید)', baseUrl: 'http://localhost:11434/v1', keyEnv: null, defaultModel: 'llama3.1' },
  custom: { label: 'OpenAI-compatible سفارشی', baseUrl: '', keyEnv: 'LLM_API_KEY', defaultModel: '' },
};

function llmConfig(d, shopId) {
  const provider = d.getSetting(shopId, 'llm_provider', 'avalai');
  const p = PROVIDERS[provider] || PROVIDERS.avalai;
  return {
    provider,
    model: d.getSetting(shopId, 'llm_model', '') || p.defaultModel,
    baseUrl: provider === 'custom'
      ? (d.getSetting(shopId, 'llm_base_url', '') || process.env.LLM_BASE_URL || '')
      : (provider === 'ollama' ? (process.env.OLLAMA_BASE_URL || p.baseUrl) : p.baseUrl),
    keyEnv: p.keyEnv,
    configured: p.keyEnv ? Boolean(process.env[p.keyEnv]) : true,
  };
}

// Panel view: status only, NEVER the key itself.
function llmStatus(d, shopId) {
  const cfg = llmConfig(d, shopId);
  return {
    selected: { provider: cfg.provider, model: cfg.model, baseUrl: cfg.baseUrl, configured: cfg.configured },
    providers: Object.entries(PROVIDERS).map(([id, p]) => ({
      id, label: p.label, defaultModel: p.defaultModel, keyEnv: p.keyEnv,
      configured: p.keyEnv ? Boolean(process.env[p.keyEnv]) : true,
    })),
  };
}

function setLlmConfig(d, shopId, { provider, model, baseUrl } = {}) {
  if (provider !== undefined) {
    if (!PROVIDERS[provider]) throw new DomainError('unknown LLM provider');
    d.setSetting(shopId, 'llm_provider', provider);
  }
  if (model !== undefined) d.setSetting(shopId, 'llm_model', String(model).trim());
  if (baseUrl !== undefined) {
    const u = String(baseUrl).trim();
    if (u && !/^https?:\/\/[^\s]+$/i.test(u)) throw new DomainError('base URL must be http(s)');
    d.setSetting(shopId, 'llm_base_url', u.replace(/\/$/, ''));
  }
  return llmStatus(d, shopId);
}

async function llmFetch(cfg, path, opts, fetchImpl) {
  const doFetch = fetchImpl || globalThis.fetch;
  const headers = { 'Content-Type': 'application/json' };
  if (cfg.keyEnv && process.env[cfg.keyEnv]) headers.Authorization = `Bearer ${process.env[cfg.keyEnv]}`;
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), 20000);
  try {
    return await doFetch(`${cfg.baseUrl.replace(/\/$/, '')}${path}`, { ...opts, headers, signal: ctrl.signal });
  } finally { clearTimeout(timer); }
}

async function testLlmConnection(d, shopId, fetchImpl) {
  const cfg = llmConfig(d, shopId);
  if (!cfg.baseUrl) return { ok: false, provider: cfg.provider, error: 'آدرس پایه (Base URL) تنظیم نشده است' };
  if (cfg.keyEnv && !cfg.configured) return { ok: false, provider: cfg.provider, error: `کلید ${cfg.keyEnv} در .env نیست` };
  try {
    const r = await llmFetch(cfg, '/models', { method: 'GET' }, fetchImpl);
    if (!r.ok) return { ok: false, provider: cfg.provider, model: cfg.model, error: `پاسخ ${r.status} از ارائه‌دهنده` };
    const j = await r.json().catch(() => ({}));
    const models = (j.data || []).map((m) => m.id).slice(0, 50);
    return { ok: true, provider: cfg.provider, model: cfg.model, modelAvailable: models.length ? models.includes(cfg.model) : null, models };
  } catch (e) {
    return { ok: false, provider: cfg.provider, model: cfg.model, error: e.name === 'AbortError' ? 'مهلت اتصال تمام شد' : e.message };
  }
}

// Smart extraction of a pasted order. Falls back to the offline parser when no
// key is configured or the provider fails — manual entry always keeps working.
async function analyzeOrderText(d, shopId, text, fetchImpl) {
  const offline = parsePastedOrder(text);
  const cfg = llmConfig(d, shopId);
  if (!cfg.baseUrl || (cfg.keyEnv && !cfg.configured) || !cfg.model) {
    return { source: 'offline', provider: cfg.provider, ...offline };
  }
  try {
    const r = await llmFetch(cfg, '/chat/completions', {
      method: 'POST',
      body: JSON.stringify({
        model: cfg.model, temperature: 0,
        messages: [
          { role: 'system', content: 'از متن سفارش فارسی اطلاعات را استخراج کن و فقط JSON برگردان: {"title":"","customerName":"","mobile":"","amount":0,"category":"","tags":[]} مبلغ به تومان و عددی باشد.' },
          { role: 'user', content: String(text).slice(0, 4000) },
        ],
      }),
    }, fetchImpl);
    if (!r.ok) throw new Error(`provider ${r.status}`);
    const j = await r.json();
    const content = j.choices?.[0]?.message?.content || '';
    const parsed = JSON.parse(content.slice(content.indexOf('{'), content.lastIndexOf('}') + 1));
    return {
      source: 'ai', provider: cfg.provider, model: cfg.model,
      title: parsed.title || offline.title,
      customerName: parsed.customerName || null,
      mobile: parsed.mobile || offline.mobile,
      amount: Number(parsed.amount) || offline.amount,
      category: parsed.category || null,
      tags: Array.isArray(parsed.tags) ? parsed.tags : [],
      sourceUrl: offline.sourceUrl, sourceText: offline.sourceText,
    };
  } catch (e) {
    return { source: 'offline', provider: cfg.provider, aiError: e.message, ...offline };
  }
}

// Grounded chat for Instagram DM fallback. Returns null when no provider/key
// is configured or the call fails, so callers fall back to offline behaviour.
async function llmChat(d, shopId, messages, fetchImpl) {
  const cfg = llmConfig(d, shopId);
  if (!cfg.baseUrl || (cfg.keyEnv && !cfg.configured) || !cfg.model) return null;
  try {
    const r = await llmFetch(cfg, '/chat/completions', {
      method: 'POST',
      body: JSON.stringify({ model: cfg.model, temperature: 0, messages }),
    }, fetchImpl);
    if (!r.ok) return null;
    const j = await r.json().catch(() => ({}));
    const content = j.choices?.[0]?.message?.content;
    return content ? String(content).trim() : null;
  } catch { return null; }
}

module.exports = { PROVIDERS, llmConfig, llmStatus, setLlmConfig, testLlmConnection, analyzeOrderText, llmChat };
