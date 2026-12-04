// الشغل من غير نت (أوفلاين):
//  - وهو أونلاين: الجهاز بينزّل نسخة من بيانات الفرع (snapshot) ويحفظ آخر رد لكل صفحة اتفتحت.
//  - لو النت قطع: الصفحات بتتعرض من النسخة دي، والعمليات اليومية (بيع، مرتجع، استبدال، عملاء، ورديات،
//    مصروفات، حضور) بتتسجّل في طابور على الجهاز وبيطلع إيصال برقم مؤقت OFF-0012.
//  - أول ما النت يرجع (حتى بعد أيام): الطابور بيتبعت بالترتيب، وكل عملية ليها رقم مميز
//    فالسيرفر مابينفذهاش مرتين، وبتتسجّل بوقتها الحقيقي.
//  - التعديلات الإدارية (منتجات/أسعار/مخزون/تحويلات/إعدادات) محتاجة نت.

let cfg = { getToken: () => null, getBranch: () => null };
export const configureOffline = (c) => { cfg = { ...cfg, ...c }; };

// ---------------- IndexedDB صغيرة ----------------
const DBN = 'prestige-offline';
let dbp = null;
function db() {
  if (dbp) return dbp;
  dbp = new Promise((res, rej) => {
    const r = indexedDB.open(DBN, 1);
    r.onupgradeneeded = () => {
      const d = r.result;
      if (!d.objectStoreNames.contains('kv')) d.createObjectStore('kv');
      if (!d.objectStoreNames.contains('outbox')) d.createObjectStore('outbox', { keyPath: 'seq', autoIncrement: true });
    };
    r.onsuccess = () => res(r.result);
    r.onerror = () => rej(r.error);
  });
  return dbp;
}
const tx = async (store, mode, fn) => {
  const d = await db();
  return new Promise((res, rej) => {
    const t = d.transaction(store, mode);
    const s = t.objectStore(store);
    let out;
    Promise.resolve(fn(s)).then((v) => { out = v; });
    t.oncomplete = () => res(out);
    t.onerror = () => rej(t.error);
    t.onabort = () => rej(t.error);
  });
};
const req = (r) => new Promise((res, rej) => { r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
export const kvGet = (k) => tx('kv', 'readonly', (s) => req(s.get(k))).catch(() => undefined);
export const kvSet = (k, v) => tx('kv', 'readwrite', (s) => { s.put(v, k); }).catch(() => {});
const kvDel = (k) => tx('kv', 'readwrite', (s) => { s.delete(k); }).catch(() => {});
const kvKeys = () => tx('kv', 'readonly', (s) => req(s.getAllKeys())).catch(() => []);
const obAll = () => tx('outbox', 'readonly', (s) => req(s.getAll())).catch(() => []);
const obAdd = (op) => tx('outbox', 'readwrite', (s) => req(s.add(op)));
const obPut = (op) => tx('outbox', 'readwrite', (s) => { s.put(op); });
const obDel = (seq) => tx('outbox', 'readwrite', (s) => { s.delete(seq); });

// ---------------- الحالة (للمؤشر في الشاشة) ----------------
const state = { online: typeof navigator === 'undefined' ? true : navigator.onLine, pending: 0, mine: 0, failed: 0, syncing: false, lastSync: null, snapshotAt: null };
const subs = new Set();
const emit = () => subs.forEach((f) => { try { f({ ...state }); } catch { /* ignore */ } });
export const offlineState = () => ({ ...state });
export const onOffline = (fn) => { subs.add(fn); fn({ ...state }); return () => subs.delete(fn); };
export const isOffline = () => !state.online;

const tokenTag = () => (cfg.getToken() || '').slice(-16);
const uid = () => (crypto.randomUUID ? crypto.randomUUID() : 'u' + Date.now().toString(16) + Math.random().toString(16).slice(2));
const c = (n) => Math.round(Number(n || 0) * 100);
const f2 = (x) => (x / 100).toFixed(2);

// المستخدم الحالي (عشان عملياته تتبعت حتى لو دخل بتوكن جديد بعد ما النت رجع)
async function meId() { return (await kvGet('me|' + tokenTag()))?.id ?? null; }
// العملية تبع المستخدم الحالي؟ نفس التوكن، أو نفس المستخدم بتوكن جديد، أو عملية قديمة مش متسجل عليها مستخدم
const isMine = (o, uid) => o.token === tokenTag() || (o.user != null ? (uid != null && o.user === uid) : true);

async function refreshCounts() {
  const all = await obAll();
  const uid = await meId();
  state.pending = all.filter((o) => o.status !== 'failed').length;
  state.mine = all.filter((o) => o.status !== 'failed' && isMine(o, uid)).length;
  state.failed = all.filter((o) => o.status === 'failed').length;
  emit();
}

export function setOnline(v) {
  if (state.online === v) return;
  state.online = v;
  emit();
  if (v) { sync().then(() => refreshSnapshot()).catch(() => {}); }
}

// فحص النت كل شوية (navigator.onLine مش دايماً صادق)
let pingT = null;
async function ping() {
  try {
    const ctl = new AbortController();
    const t = setTimeout(() => ctl.abort(), 6000);
    const r = await fetch('/api/ping', { cache: 'no-store', signal: ctl.signal });
    clearTimeout(t);
    setOnline(r.ok);
    if (r.ok && state.pending && !syncing) sync().catch(() => {});
  } catch { setOnline(false); }
}
export function startOffline() {
  if (pingT) return;
  window.addEventListener('online', ping);
  window.addEventListener('offline', () => setOnline(false));
  pingT = setInterval(() => { if (!state.online || state.pending) ping(); }, 15000);
  // نسخة البيانات بتتحدث كل 10 دقايق وهو أونلاين
  setInterval(() => { if (state.online && cfg.getToken()) refreshSnapshot().catch(() => {}); }, 10 * 60 * 1000);
  refreshCounts();
  ping();
}

// ---------------- النسخة (snapshot) ----------------
const snapKey = () => 'snap|' + tokenTag();
let snapMem = null;
async function snap() {
  if (snapMem && snapMem.tag === tokenTag()) return snapMem.data;
  const d = await kvGet(snapKey());
  if (d) snapMem = { tag: tokenTag(), data: d };
  return d || null;
}
let snapBusy = false;
export async function refreshSnapshot() {
  if (snapBusy || !cfg.getToken() || !state.online) return;
  snapBusy = true;
  try {
    const all = await obAll();
    const uid = await meId();
    if (all.some((o) => o.status !== 'failed' && isMine(o, uid))) return; // لسه فيه عمليات مستنية تتبعت: النسخة القديمة + التعديلات المحلية أدق
    const r = await fetch('/api/offline/snapshot', { headers: headers() });
    if (!r.ok) return;
    const data = await r.json();
    await kvSet(snapKey(), data);
    await kvSet('local|' + tokenTag(), emptyLocal());
    snapMem = { tag: tokenTag(), data };
    state.snapshotAt = data.generated_at;
    emit();
  } catch { /* نحاول المرة الجاية */ } finally { snapBusy = false; }
}

// التعديلات المحلية اللي حصلت أوفلاين فوق النسخة (فواتير، رصيد، عملاء جداد، وردية، حضور)
const emptyLocal = () => ({ sales: [], stock: {}, customers: [], shift: undefined, attendance: {}, seq: 0 });
async function local() { return (await kvGet('local|' + tokenTag())) || emptyLocal(); }
async function saveLocal(l) { await kvSet('local|' + tokenTag(), l); }

// ---------------- كاش ردود GET ----------------
const NO_BRANCH = new Set(['/auth/me', '/lookups/categories']);
const cacheKey = (path, qs) => 'get|' + tokenTag() + '|' + (NO_BRANCH.has(path) ? '' : (cfg.getBranch() || '')) + '|' + path + qs;
export async function remember(path, qs, data) {
  if (!cfg.getToken()) return;
  // الإيصال والتقارير الكبيرة بتتحفظ برضه؛ بنقص الكاش لو كبر
  await kvSet(cacheKey(path, qs), { at: Date.now(), data });
  if (Math.random() < 0.03) prune();
}
async function prune() {
  const keys = (await kvKeys()).filter((k) => String(k).startsWith('get|'));
  if (keys.length < 600) return;
  const rows = await Promise.all(keys.map(async (k) => [k, (await kvGet(k))?.at || 0]));
  rows.sort((a, b) => a[1] - b[1]);
  for (const [k] of rows.slice(0, rows.length - 450)) await kvDel(k);
}

// ---------------- الطابور ----------------
function headers(extra = {}) {
  const h = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const t = cfg.getToken(); if (t) h.Authorization = 'Bearer ' + t;
  const b = cfg.getBranch(); if (b) h['X-Branch-Id'] = String(b);
  return { ...h, ...extra };
}
async function enqueue(method, path, body, extra = {}) {
  const op = { id: 'off-' + uid(), method, path, body, at: new Date().toISOString(), token: tokenTag(), user: await meId(), branch: cfg.getBranch(), status: 'pending', tries: 0, ...extra };
  await obAdd(op);
  await refreshCounts();
  return op;
}

// أرقام مؤقتة (tmp_...) لحاجات اتعملت أوفلاين وبيتشار ليها بعدين (زي وردية اتفتحت أوفلاين واتقفلت)
async function idMap() { return (await kvGet('idmap')) || {}; }
function resolveTmp(v, map) {
  const s = JSON.stringify(v ?? null).replace(/"?tmp_[a-z0-9-]+"?/gi, (m) => { const k = m.replace(/"/g, ''); return map[k] != null ? JSON.stringify(map[k]) : m; });
  return JSON.parse(s);
}
const hasTmp = (v) => /tmp_[a-z0-9-]+/i.test(JSON.stringify(v ?? ''));

let syncing = null;
export function sync() {
  if (syncing) return syncing;
  syncing = (async () => {
    if (!cfg.getToken()) return;
    state.syncing = true; emit();
    try {
      const ops = (await obAll()).filter((o) => o.status !== 'failed').sort((a, b) => a.seq - b.seq);
      const me = await meId();
      for (const op of ops) {
        if (!isMine(op, me)) continue; // عملية مستخدم تاني: بتستنى لما هو يدخل
        const map = await idMap();
        const path = resolveTmp(op.path, map);
        const body = resolveTmp(op.body, map);
        if (hasTmp(path) || hasTmp(body)) { op.status = 'failed'; op.error = 'مرتبطة بعملية تانية ماتسجلتش.'; await obPut(op); continue; }
        let r;
        try {
          r = await fetch('/api' + path, {
            method: op.method,
            headers: headers({ 'X-Offline-Op': op.id, 'X-Offline-At': op.at, ...(op.ref ? { 'X-Offline-Ref': op.ref } : {}), ...(op.branch ? { 'X-Branch-Id': String(op.branch) } : {}) }),
            body: body == null ? undefined : JSON.stringify(body),
          });
        } catch { setOnline(false); break; } // النت قطع تاني: نكمّل بعدين
        if (r.status === 401) break; // محتاج يدخل تاني
        setOnline(true);
        if (r.status >= 500 || r.status === 429) { op.tries += 1; await obPut(op); break; }
        const data = await r.json().catch(() => ({}));
        if (r.ok) {
          if (op.tmp && data && data.id != null) { const m = await idMap(); m[op.tmp] = data.id; await kvSet('idmap', m); }
          await obDel(op.seq);
        } else {
          const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
          op.status = 'failed'; op.error = first || data.message || 'اترفضت (' + r.status + ')'; op.code = r.status;
          await obPut(op);
        }
      }
      state.lastSync = new Date().toISOString();
    } finally {
      state.syncing = false;
      await refreshCounts();
      syncing = null;
      if (!state.mine && state.online) refreshSnapshot().catch(() => {});
    }
  })();
  return syncing;
}

export async function pendingOps() { return (await obAll()).sort((a, b) => a.seq - b.seq); }
export async function retryOp(seq) { const op = (await obAll()).find((o) => o.seq === seq); if (op) { op.status = 'pending'; op.error = null; await obPut(op); await refreshCounts(); sync(); } }
export async function discardOp(seq) { await obDel(seq); await refreshCounts(); }

// ---------------- دخول من غير نت ----------------
// بعد أي دخول ناجح أونلاين: التوكن بيتشفّر بكلمة السر ويتحفظ، فيقدر يدخل بنفس اليوزر والباسوورد لو النت قاطع
const CRED = 'pos_offline_creds';
const credKey = (store, username) => (String(store || '').trim().toLowerCase() + '/' + String(username || '').trim().toLowerCase());
async function derive(password, salt) {
  const base = await crypto.subtle.importKey('raw', new TextEncoder().encode(password), 'PBKDF2', false, ['deriveKey']);
  return crypto.subtle.deriveKey({ name: 'PBKDF2', salt, iterations: 150000, hash: 'SHA-256' }, base, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}
const b64 = (u8) => btoa(String.fromCharCode(...new Uint8Array(u8)));
const unb64 = (s) => Uint8Array.from(atob(s), (ch) => ch.charCodeAt(0));
export async function saveOfflineLogin(store, username, password, token, user) {
  try {
    if (!crypto.subtle) return;
    const salt = crypto.getRandomValues(new Uint8Array(16));
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const key = await derive(password, salt);
    const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode(JSON.stringify({ token, user })));
    const all = JSON.parse(localStorage.getItem(CRED) || '{}');
    all[credKey(store, username)] = { salt: b64(salt), iv: b64(iv), ct: b64(ct), at: Date.now(), tag: String(token).slice(-16) };
    localStorage.setItem(CRED, JSON.stringify(all));
  } catch { /* الدخول الأوفلاين مش متاح على الجهاز ده */ }
}
export async function offlineLogin(store, username, password) {
  const all = JSON.parse(localStorage.getItem(CRED) || '{}');
  const rec = all[credKey(store, username)];
  if (!rec) throw new Error('مفيش نت، والحساب ده مادخلش على الجهاز ده قبل كده وهو أونلاين.');
  try {
    const key = await derive(password, unb64(rec.salt));
    const plain = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(rec.iv) }, key, unb64(rec.ct));
    return JSON.parse(new TextDecoder().decode(plain));
  } catch { throw new Error('اسم المستخدم أو كلمة السر غلط.'); }
}
export function forgetOfflineLogin(token) {
  try {
    // لما يخرج وهو أونلاين التوكن بيتلغي على السيرفر، فبنمسح النسخة المحفوظة بتاعته
    const tag = String(token || '').slice(-16);
    const all = JSON.parse(localStorage.getItem(CRED) || '{}');
    for (const k of Object.keys(all)) if (all[k].tag === tag) delete all[k];
    localStorage.setItem(CRED, JSON.stringify(all));
  } catch { /* ignore */ }
}

// ---------------- الإيصال المحلي ----------------
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
const n = (v) => '<bdi dir="ltr">' + esc(v) + '</bdi>';
const row = (a, b, cls = '') => '<div class="r' + (cls ? ' ' + cls : '') + '"><span>' + a + '</span><span class="v">' + b + '</span></div>';
const MNAME = { cash: 'كاش', card: 'كارت', wallet: 'محفظة', transfer: 'تحويل', credit: 'آجل' };
export function renderReceipt(t, sale) {
  if (!t) return null;
  const meta = (sale.status === 'voided' ? '<div class="void">*** فاتورة ملغاة ***</div>' : '')
    + row('فاتورة رقم', '<b>' + n(sale.number) + '</b>')
    + row('التاريخ', n(new Date(sale.created_at).toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })))
    + (sale.cashier ? row('الكاشير', esc(sale.cashier)) : '')
    + (sale.customer?.name ? row('العميل', esc(sale.customer.name)) : '')
    + (sale.customer?.phone ? row('تليفون العميل', n(sale.customer.phone)) : '')
    + (sale.offline ? row('', '<small>مؤقت لحد المزامنة</small>') : '');
  let count = 0;
  const items = sale.items.map((i) => {
    count += i.quantity;
    const at = [i.variant?.size, i.variant?.color].filter(Boolean).join(' - ');
    return '<div class="it"><div class="in">' + esc(i.variant?.product || '') + (at ? '<span class="at"> (<bdi>' + esc(at) + '</bdi>)</span>' : '') + '</div>'
      + row(n(i.quantity + ' × ' + i.unit_price), '<b>' + n(i.line_total) + '</b>', 's2')
      + (Number(i.discount) > 0 ? row('خصم', n('-' + i.discount), 's2') : '') + '</div>';
  }).join('');
  let tot = row('عدد القطع', n(count), 's');
  if (Number(sale.discount_total) > 0) tot += row('الإجمالي قبل الخصم', n(sale.subtotal)) + row('الخصم', n('-' + sale.discount_total));
  if (sale.tax_rate && Number(sale.tax_total) > 0) tot += row('شامل ضريبة ' + n(Number(sale.tax_rate) + '%'), n(sale.tax_total), 's');
  const total = '<div class="total" style="font-size:' + (t.total_size || 14) + 'px"><span>الإجمالي</span><span>' + n(sale.total) + ' <small>' + esc(t.currency) + '</small></span></div>';
  let pay = sale.payments.map((p) => row('المدفوع ' + esc(MNAME[p.method] || p.method), n(p.amount))).join('');
  if (Number(sale.change_due) > 0) pay += row('الباقي', '<b>' + n(sale.change_due) + '</b>');
  return '<!doctype html><html lang="ar" dir="ltr"><head><meta charset="utf-8"><title>' + esc(sale.number) + '</title><style>' + t.css + '</style></head><body><main dir="rtl">'
    + t.head + '<div class="sep2"></div>' + meta + '<div class="sep"></div>' + items + '<div class="sep"></div>'
    + tot + total + pay + '<div class="sep"></div>' + (t.footer || '') + '</main></body></html>';
}

// ---------------- الردود المحلية وهو أوفلاين ----------------
export class OfflineError extends Error {}
const NEED_NET = 'العملية دي محتاجة نت. هتشتغل أول ما الاتصال يرجع.';
const norm = (s) => String(s || '').toLowerCase().replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).trim();

function variantsOf(s) {
  const out = [];
  for (const p of s?.products || []) for (const v of p.variants || []) if (v.is_active !== false) out.push({ ...v, product: v.product || p.name, product_id: p.id, sale_price: v.sale_price ?? p.sale_price, category: p.category });
  return out;
}
function saleSummary(x) { return { ...x, cashier: x.cashier }; }

// آخر رد اتحفظ لطلب معيّن، لو أحدث من النسخة (snapshot)
async function fresher(s, path, qs = '') {
  const hit = await kvGet(cacheKey(path, qs));
  if (!hit) return null;
  return !s?.generated_at || hit.at > Date.parse(s.generated_at) ? hit.data : null;
}

async function currentShift(s, l) {
  if (l.shift !== undefined) return l.shift;
  const f = await fresher(s, '/shifts/current');
  if (f) return f.shift || null;
  return s?.shift || null;
}

/**
 * بيرجع رد محلي (زي رد السيرفر) لو الطلب ينفع يتعمل أوفلاين، أو بيرمي OfflineError.
 * kind: 'get' | 'write'
 */
export async function handleOffline(method, path, query = {}, body = null, raw = false) {
  const s = await snap();
  const l = await local();
  const qs = query && Object.keys(query).length ? '?' + new URLSearchParams(Object.entries(query).filter(([, v]) => v !== '' && v != null)) : '';
  const user = s ? { id: s.user_id } : null;
  void user;

  if (method === 'GET') {
    // ---- شاشة البيع ----
    if (path === '/shifts/current' && s) {
      const sh = await currentShift(s, l);
      return { shift: sh ? { ...sh, expected_cash_now: null } : null };
    }
    if (path === '/pos/stock' && s) {
      const f = await fresher(s, '/pos/stock');
      const levels = { ...((f && f.levels) || s.stock || {}) };
      for (const [k, d] of Object.entries(l.stock || {})) levels[k] = (levels[k] || 0) + d;
      return { branch_id: s.branch_id, allow_negative: !!(s.allow_negative || s.offline_allow_negative), levels, offline: true };
    }
    if (path === '/variants/search' && s) {
      const q = norm(query.q);
      const vs = variantsOf(s);
      const exact = vs.filter((v) => v.barcode === q || norm(v.sku) === q);
      const data = exact.length ? exact : vs.filter((v) => norm(v.product).includes(q) || norm(v.product_code).includes(q)).slice(0, 20);
      return { data };
    }
    if (path === '/products' && query.pos && s) {
      const q = norm(query.search);
      let ps = s.products || [];
      const hidden = new Set((s.categories || []).filter((x) => x.show_in_pos === false).map((x) => x.id));
      if (q) ps = ps.filter((p) => norm(p.name).includes(q) || norm(p.code).includes(q) || (p.variants || []).some((v) => v.barcode === q));
      else if (query.category_id) ps = ps.filter((p) => String(p.category?.id ?? p.category_id) === String(query.category_id));
      else ps = ps.filter((p) => !hidden.has(p.category?.id ?? p.category_id));
      const page = Number(query.page) || 1;
      const per = 30;
      return { data: ps.slice((page - 1) * per, page * per), meta: { current_page: page, last_page: Math.max(1, Math.ceil(ps.length / per)), total: ps.length } };
    }
    if (path === '/lookups/categories' && s) return { data: s.categories || [] };
    if (path === '/pos/customers' && s) {
      const q = norm(query.search);
      const all = [...(l.customers || []), ...(s.customers || [])];
      return { data: all.filter((x) => !q || norm(x.name).includes(q) || norm(x.phone).includes(q)).slice(0, 15) };
    }
    // ---- الفواتير ----
    const m = path.match(/^\/sales\/([^/]+)(\/receipt)?$/);
    if (m && s) {
      const all = [...(l.sales || []), ...(s.sales || [])];
      const sale = all.find((x) => String(x.id) === m[1]);
      if (sale) {
        if (m[2]) {
          const html = sale.receipt_html || renderReceipt(s.receipt, sale);
          return raw ? new Response(html, { status: 200, headers: { 'Content-Type': 'text/html' } }) : { html };
        }
        return sale;
      }
    }
    if (path === '/sales' && s) {
      let all = [...(l.sales || []), ...(s.sales || [])];
      const num = norm(query.number); const cust = norm(query.customer);
      if (num) all = all.filter((x) => norm(x.number).includes(num) || norm(x.offline_ref).includes(num));
      if (cust) all = all.filter((x) => norm(x.customer?.name).includes(cust) || norm(x.customer?.phone).includes(cust));
      if (query.shift_id) all = all.filter((x) => String(x.shift_id) === String(query.shift_id));
      if (query.from) all = all.filter((x) => new Date(x.created_at).toLocaleDateString('en-CA') >= query.from);
      if (query.to) all = all.filter((x) => new Date(x.created_at).toLocaleDateString('en-CA') <= query.to);
      const per = Number(query.per_page) || 30; const page = Number(query.page) || 1;
      return { data: all.slice((page - 1) * per, page * per).map(saleSummary), meta: { current_page: page, last_page: Math.max(1, Math.ceil(all.length / per)), total: all.length }, offline: true };
    }
    if (path === '/attendance' && s && s.employees?.length) {
      const date = query.date || new Date().toLocaleDateString('en-CA');
      const recs = (l.attendance || {})[date] || {};
      return { date, data: s.employees.map((e) => ({ employee: e, record: recs[e.id] || null })), offline: true };
    }
    // ---- أي صفحة اتفتحت قبل كده ----
    const hit = await kvGet(cacheKey(path, qs));
    if (hit) return raw ? new Response(typeof hit.data === 'string' ? hit.data : JSON.stringify(hit.data), { status: 200 }) : { ...(Array.isArray(hit.data) ? { data: hit.data } : hit.data), _offline_at: hit.at };
    throw new OfflineError('مفيش نت، والصفحة دي ماتفتحتش قبل كده على الجهاز ده.');
  }

  // ---------------- العمليات ----------------
  if (!s) throw new OfflineError(NEED_NET);

  if (method === 'POST' && path === '/sales') return offlineSale(s, l, body);

  if (method === 'POST' && path === '/shifts/open') {
    const cur = await currentShift(s, l);
    if (cur && Number(cur.branch_id) === Number(body.branch_id)) return { ...cur, joined: true };
    const tmp = 'tmp_' + uid();
    await enqueue('POST', path, body, { tmp, label: 'فتح وردية' });
    l.shift = { id: tmp, branch_id: Number(body.branch_id), status: 'open', opening_cash: Number(body.opening_cash || 0).toFixed(2), opened_at: new Date().toISOString(), offline: true };
    await saveLocal(l);
    return l.shift;
  }
  const close = path.match(/^\/shifts\/([^/]+)\/close$/);
  if (method === 'POST' && close) {
    await enqueue('POST', path, body, { label: 'قفل الوردية' });
    l.shift = null;
    await saveLocal(l);
    return { id: close[1], status: 'closed', closing_cash: body.closing_cash, expected_cash: null, difference: null, offline: true };
  }
  const ret = path.match(/^\/sales\/([^/]+)\/(refund|exchange)$/);
  if (method === 'POST' && ret) {
    if (String(ret[1]).startsWith('tmp_')) throw new OfflineError('الفاتورة دي لسه ماتزامنتش. استنى النت يرجع وبعدين اعمل المرتجع/الاستبدال.');
    const op = await enqueue('POST', path, ret[2] === 'exchange' ? { ...body, client_uuid: body.client_uuid || uid() } : body, { label: ret[2] === 'refund' ? 'مرتجع' : 'استبدال' });
    if (ret[2] === 'exchange') {
      for (const it of body.new_items || []) l.stock[it.variant_id] = (l.stock[it.variant_id] || 0) - Number(it.quantity);
      await saveLocal(l);
    }
    return { id: Number(ret[1]), offline: true, queued: op.id, number: 'OFF', items: [], payments: [], returns: [], exchanges: [] };
  }
  if (method === 'POST' && path === '/customers') {
    const tmp = 'tmp_' + uid();
    await enqueue('POST', path, body, { tmp, label: 'عميل جديد' });
    const cst = { id: tmp, name: body.name, phone: body.phone, balance: '0.00', offline: true };
    l.customers = [cst, ...(l.customers || [])];
    await saveLocal(l);
    return cst;
  }
  if (method === 'POST' && path === '/expenses') {
    await enqueue('POST', path, body, { label: 'مصروف' });
    return { id: null, ...body, offline: true };
  }
  if (method === 'POST' && path === '/attendance') {
    const at = new Date().toISOString();
    const date = body.date || new Date().toLocaleDateString('en-CA');
    await enqueue('POST', path, { ...body, date, at }, { label: 'حضور وانصراف' });
    const day = (l.attendance[date] = l.attendance[date] || {});
    const prev = day[body.employee_id] || {};
    const rec = body.action === 'clear' ? null
      : body.action === 'in' ? { ...prev, status: 'present', check_in: prev.check_in || at }
        : body.action === 'out' ? { ...prev, status: 'present', check_in: prev.check_in || at, check_out: at }
          : { status: body.action, check_in: null, check_out: null };
    day[body.employee_id] = rec;
    await saveLocal(l);
    return { record: rec };
  }
  throw new OfflineError(NEED_NET);
}

async function offlineSale(s, l, body) {
  const sh = await currentShift(s, l);
  if (!sh) throw new OfflineError('لازم تفتح وردية الأول قبل البيع.');
  const vs = Object.fromEntries(variantsOf(s).map((v) => [v.id, v]));
  const items = [];
  let subtotal = 0; let disc = 0;
  for (const it of body.items || []) {
    const v = vs[it.variant_id];
    if (!v) throw new OfflineError('صنف مش موجود في النسخة اللي على الجهاز.');
    const price = it.unit_price != null ? c(it.unit_price) : c(v.sale_price);
    const gross = price * it.quantity;
    const d = Math.min(gross, c(it.discount || 0));
    subtotal += gross; disc += d;
    items.push({ id: 'tmp_' + uid(), variant: { id: v.id, product: v.product, size: v.size?.name || v.size || null, color: v.color?.name || v.color || null, barcode: v.barcode }, quantity: it.quantity, returned_quantity: 0, unit_price: f2(price), discount: f2(d), line_total: f2(gross - d) });
  }
  // الرصيد: مقفول افتراضياً، إلا لو المالك سمح بالبيع بدون رصيد (أونلاين أو أوفلاين) من الإعدادات
  if (!s.allow_negative && !s.offline_allow_negative) {
    const f = await fresher(s, '/pos/stock');
    const levels = (f && f.levels) || s.stock || {};
    const need = {};
    for (const it of body.items || []) need[it.variant_id] = (need[it.variant_id] || 0) + Number(it.quantity);
    for (const [vid, q] of Object.entries(need)) {
      const have = (levels[vid] || 0) + (l.stock[vid] || 0);
      if (q > have) throw new OfflineError(`الرصيد مش كفاية لـ ${vs[vid]?.product || 'صنف'} (المتاح ${Math.max(0, have)}).`);
    }
  }
  const total = subtotal - disc;
  const paid = (body.payments || []).reduce((t, p) => t + c(p.amount), 0);
  const cash = (body.payments || []).filter((p) => p.method === 'cash').reduce((t, p) => t + c(p.amount), 0);
  if (paid < total) throw new OfflineError('المبلغ المدفوع أقل من إجمالي الفاتورة.');
  if (paid - total > cash) throw new OfflineError('الباقي لا يمكن أن يزيد عن المدفوع كاش.');
  if ((body.payments || []).some((p) => p.method === 'credit')) throw new OfflineError('البيع الآجل محتاج نت.');
  const rate = s.receipt?.tax || null;
  const tax = rate ? Math.round(total * rate / (100 + rate)) : 0;

  // رقم الإيصال المؤقت: عدّاد على الجهاز ده
  const seq = (Number(localStorage.getItem('pos_off_seq')) || 0) + 1;
  try { localStorage.setItem('pos_off_seq', String(seq)); } catch { /* ignore */ }
  // حرف مميز للجهاز عشان لو جهازين في نفس الفرع اشتغلوا أوفلاين مايطلعش نفس الرقم
  let dev = localStorage.getItem('pos_off_dev');
  if (!dev) { dev = 'ABCDEFGHJKLMNPQRSTUVWXYZ'[Math.floor(Math.random() * 24)]; try { localStorage.setItem('pos_off_dev', dev); } catch { /* ignore */ } }
  const ref = 'OFF-' + dev + String(seq).padStart(4, '0');

  let customer = null;
  let payload = { ...body };
  if (body.customer_id) {
    const cst = [...(l.customers || []), ...(s.customers || [])].find((x) => String(x.id) === String(body.customer_id));
    customer = cst ? { id: cst.id, name: cst.name, phone: cst.phone } : null;
    // عميل اتعمل أوفلاين: بيتبعت بالاسم والرقم (السيرفر بيلاقيه أو يسجله)
    if (cst && String(cst.id).startsWith('tmp_')) { payload = { ...payload, customer_id: undefined, customer: { name: cst.name, phone: cst.phone } }; }
  } else if (body.customer) customer = { name: body.customer.name, phone: body.customer.phone };
  if (!payload.client_uuid) payload.client_uuid = uid();
  delete payload.coupon; // الكوبونات والعروض محتاجة نت

  const sale = {
    id: 'tmp_' + uid(), number: ref, offline_ref: ref, offline: true, status: 'completed', branch_id: sh.branch_id, shift_id: sh.id,
    cashier: (await kvGet('me|' + tokenTag()))?.name || null, customer,
    subtotal: f2(subtotal), discount_total: f2(disc), total: f2(total), tax_rate: rate, tax_total: f2(tax),
    paid_total: f2(paid), change_due: f2(paid - total), created_at: new Date().toISOString(),
    items, payments: (body.payments || []).map((p) => ({ method: p.method, amount: f2(c(p.amount)) })), returns: [], exchanges: [], promotions: [],
  };
  sale.receipt_html = renderReceipt(s.receipt, sale);
  await enqueue('POST', '/sales', payload, { ref, label: 'فاتورة ' + ref });
  for (const it of body.items || []) l.stock[it.variant_id] = (l.stock[it.variant_id] || 0) - Number(it.quantity);
  l.sales = [sale, ...(l.sales || [])].slice(0, 2000);
  await saveLocal(l);
  return sale;
}

// فاتورة اتعملت أونلاين: بتتضاف لنسخة الجهاز على طول (عشان تظهر لو النت قطع قبل التحديث الجاي)
export async function noteOnlineSale(detail) {
  const s = await snap();
  if (!s || !detail?.id) return;
  const { receipt_html: html, ...d } = detail;
  s.sales = [{ ...d, receipt_html: html || undefined }, ...(s.sales || []).filter((x) => x.id !== d.id)].slice(0, 300);
  await kvSet(snapKey(), s);
  snapMem = { tag: tokenTag(), data: s };
}

// اسم المستخدم للإيصال الأوفلاين
export async function rememberMe(me) { if (me) await kvSet('me|' + tokenTag(), { id: me.id, name: me.name }); }
