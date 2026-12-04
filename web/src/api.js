// طبقة الاتصال بالـ API: التوكن متخزن في localStorage، وأي 401 بيطلّع المستخدم
// لو النت قطع: الردود بتيجي من نسخة الجهاز والعمليات اليومية بتتسجّل في طابور (offline.js)
import { configureOffline, handleOffline, isOffline, noteOnlineSale, offlineState, refreshSnapshot, remember, rememberMe, setOnline, sync as offlineSync } from './offline.js';
const KEY = 'pos_token';
let onUnauthorized = () => {};

export const setUnauthorizedHandler = (fn) => { onUnauthorized = fn; };
// في برنامج الكاشير (Prestige) الدخول بيتمسح أول ما البرنامج يتقفل (sessionStorage)،
// فلازم يوزر وباسوورد كل مرة يفتح. في المتصفح العادي بيفضل محفوظ زي الأول.
const isDesktopApp = () => typeof window !== 'undefined' && !!window.posDesktop;
const tokenStore = () => (isDesktopApp() ? sessionStorage : localStorage);
export const getToken = () => {
  try {
    if (isDesktopApp() && localStorage.getItem(KEY)) localStorage.removeItem(KEY); // دخول قديم من قبل التحديث
    return tokenStore().getItem(KEY);
  } catch { return null; }
};
export const setToken = (t) => { try { t ? tokenStore().setItem(KEY, t) : tokenStore().removeItem(KEY); } catch { /* ignore */ } };

// تصريح فتح الإعدادات المقفولة بكلمة سر (بيتمسح لما البرنامج/التاب يتقفل، وبيخلص بعد ساعة)
const UNLOCK_KEY = 'pos_settings_unlock';
export const getUnlock = () => {
  try {
    const x = JSON.parse(sessionStorage.getItem(UNLOCK_KEY) || 'null');
    // بنقارن بوقت محلي اتحسب لحظة الفتح (مش بساعة السيرفر)، عشان لو ساعة الجهاز غلط التصريح مايتلغيش على طول.
    // السيرفر هو اللي بيتأكد من صلاحية التصريح فعلاً.
    return x && (x.local_exp || 0) > Date.now() ? x.token : null;
  } catch { return null; }
};
export const setUnlock = (r) => {
  try {
    if (!r || !r.token) { sessionStorage.removeItem(UNLOCK_KEY); return; }
    const ttl = Math.max(60, Math.min(3600, Number(r.expires_in) || 3600)) - 60; // دقيقة احتياطي
    sessionStorage.setItem(UNLOCK_KEY, JSON.stringify({ token: r.token, local_exp: Date.now() + ttl * 1000 }));
  } catch { /* ignore */ }
};

export class ApiError extends Error {
  constructor(message, status, errors, data) { super(message); this.status = status; this.errors = errors; this.data = data || {}; }
}

// الفرع اللي شغال عليه الجهاز دلوقتي (المالك يقدر يتنقل بين الفروع بحرية)
const BRANCH_KEY = 'pos.branch';
export const getBranch = () => { try { return Number(localStorage.getItem(BRANCH_KEY)) || null; } catch { return null; } };
export const setBranch = (id) => { try { if (id) localStorage.setItem(BRANCH_KEY, String(id)); else localStorage.removeItem(BRANCH_KEY); } catch {} };

configureOffline({ getToken: () => getToken(), getBranch: () => getBranch() });

// العمليات اليومية اللي بتتسجّل في طابور الجهاز لو النت قاطع
const OFFLINE_WRITES = [/^\/sales$/, /^\/sales\/[^/]+\/(refund|exchange)$/, /^\/shifts\/open$/, /^\/shifts\/[^/]+\/close$/, /^\/customers$/, /^\/expenses$/, /^\/attendance$/];
const queueable = (m, p) => m === 'POST' && OFFLINE_WRITES.some((r) => r.test(p));
const NO_OFFLINE = /^\/(auth\/(login|logout)|offline\/)/;

async function offlineReply(method, path, query, body, raw) {
  try {
    const r = await handleOffline(method, path, query || {}, body || null, raw);
    if (method !== 'GET' && !isOffline()) offlineSync().catch(() => {}); // أونلاين بس الطابور فيه حاجات: يتبعت على طول
    return r;
  } catch (e) {
    throw new ApiError(e.message || 'مفيش اتصال', 0, null, { offline: true });
  }
}

export async function api(path, { method = 'GET', body, query, raw } = {}) {
  const qs = query ? '?' + new URLSearchParams(Object.entries(query).filter(([, v]) => v !== '' && v != null)) : '';
  const offlineOk = !!getToken() && !NO_OFFLINE.test(path) && !(body instanceof FormData);
  const tmpRef = /tmp_/.test(path + qs) || (body && JSON.stringify(body).includes('"tmp_'));
  if (offlineOk) {
    // طلب على حاجة لسه متسجلة على الجهاز بس (زي وردية اتفتحت أوفلاين): من الجهاز
    if (tmpRef && (method === 'GET' || queueable(method, path))) return offlineReply(method, path, query, body, raw);
    // القراءة وقت انقطاع النت من الجهاز على طول (البحث في شاشة البيع مايستناش)
    if (isOffline() && method === 'GET') return offlineReply(method, path, query, body, raw);
    // فيه عمليات أوفلاين لسه ماتبعتتش: تتبعت الأول عشان الترتيب (مثلاً فواتير قبل قفل الوردية)
    // (عمليات المستخدم ده بس؛ عمليات مستخدم تاني على نفس الجهاز مابتعطلوش)
    if (method !== 'GET' && offlineState().mine > 0) {
      await offlineSync().catch(() => {});
      if (offlineState().mine > 0 && isOffline() && queueable(method, path)) return offlineReply(method, path, query, body, raw);
    }
  }
  // حتى لو الجهاز فاكر إن النت قاطع، بنجرب السيرفر الأول (بمهلة قصيرة) وبعدين نرجع للنسخة المحلية
  const ctl = offlineOk && isOffline() ? new AbortController() : null;
  const timer = ctl ? setTimeout(() => ctl.abort(), 8000) : null;
  let res;
  try {
    res = await fetch('/api' + path + qs, {
      method,
      signal: ctl?.signal,
      headers: {
        Accept: 'application/json',
        ...(body && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}),
        ...(getToken() ? { Authorization: 'Bearer ' + getToken() } : {}),
        ...(getUnlock() ? { 'X-Settings-Unlock': getUnlock() } : {}),
        ...(getBranch() ? { 'X-Branch-Id': String(getBranch()) } : {}),
      },
      body: body ? (body instanceof FormData ? body : JSON.stringify(body)) : undefined,
    });
  } catch {
    if (timer) clearTimeout(timer);
    if (offlineOk && (method === 'GET' || queueable(method, path))) { setOnline(false); return offlineReply(method, path, query, body, raw); }
    if (offlineOk) setOnline(false);
    throw new ApiError('تعذر الاتصال بالسيرفر. اتأكد من النت.', 0);
  }
  if (timer) clearTimeout(timer);
  if (res.status === 401 && getToken()) onUnauthorized();
  if (res.status === 423) {
    // الإعدادات مقفولة: نطلب كلمة سر الإعدادات (شباك بيظهر من App)
    setUnlock(null);
    try { window.dispatchEvent(new CustomEvent('pos:settings-locked')); } catch { /* ignore */ }
  }
  // أي رد من السيرفر = النت شغال (حتى لو فحص الاتصال فشل لأي سبب)
  if (offlineOk && res.status < 500) setOnline(true);
  // السيرفر واقع (مش رد طبيعي): نعامله زي النت القاطع
  if (offlineOk && (res.status === 502 || res.status === 503 || res.status === 504) && (method === 'GET' || queueable(method, path))) {
    setOnline(false); return offlineReply(method, path, query, body, raw);
  }
  if (raw) {
    if (res.ok && method === 'GET' && offlineOk) res.clone().text().then((t) => remember(path, qs, t)).catch(() => {});
    return res;
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
    throw new ApiError(first || data.message || 'حصل خطأ (' + res.status + ')', res.status, data.errors, data);
  }
  // الوردية اتفتحت/اتقفلت أونلاين: النسخة المحفوظة على الجهاز تتحدث على طول (لو النت قطع بعدها بثانية)
  if (offlineOk && method === 'POST' && /^\/shifts\/(open|[^/]+\/close)$/.test(path)) {
    remember('/shifts/current', '', { shift: path.endsWith('/close') ? null : data }).catch(() => {});
    refreshSnapshot().catch(() => {});
  }
  if (offlineOk && method === 'POST' && /^\/sales(\/[^/]+\/(refund|exchange|void))?$/.test(path) && data?.id && data?.items) noteOnlineSale(data).catch(() => {});
  if (method === 'GET' && offlineOk) {
    remember(path, qs, data).catch(() => {});
    if (path === '/auth/me') rememberMe(data).catch(() => {});
  }
  return data;
}

export const money = (n) => Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
export const cents = (n) => Math.round(Number(n || 0) * 100);
export const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'u' + Date.now() + Math.random().toString(16).slice(2));
