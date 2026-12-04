import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { ThemeToggle } from './theme.jsx';
import { Modal, Confirm } from './ui.jsx';
import { dt } from './stockui.jsx';
import { PERIODS, PAY_METHODS, priceText, today, Renew, StorePayments, MoneyPage } from './AdminMoney.jsx';
import Mark from './Mark.jsx';

// ===== إدارة المنصة (ليك أنت كصاحب النظام): المتاجر والاشتراكات =====

const STATES = {
  active: ['شغال', ''],
  unlimited: ['مفتوح', ''],
  expiring: ['قرّب يخلص', 'warn'],
  grace: ['فترة سماح', 'danger'],
  expired: ['منتهي', 'danger'],
  suspended: ['موقوف', 'danger'],
};
const CURRENCIES = ['EGP', 'SAR', 'AED', 'KWD', 'QAR', 'BHD', 'OMR', 'JOD', 'USD', 'EUR'];
const ymd = (d) => d.toLocaleDateString('en-CA');
const plusMonths = (n) => { const d = new Date(); d.setMonth(d.getMonth() + n); return ymd(d); };
const genPass = () => {
  const a = 'abcdefghjkmnpqrstuvwxyz', n = '23456789';
  const pick = (s, k) => Array.from({ length: k }, () => s[Math.floor(Math.random() * s.length)]).join('');
  return pick(a, 5) + pick(n, 4);
};
const unOk = (u) => /^[a-z0-9][a-z0-9._-]{2,29}$/.test(u);
const slugOk = (s) => /^[a-z0-9]+(-[a-z0-9]+)*$/.test(s);
const copy = (t) => { try { navigator.clipboard.writeText(t); } catch { /* ignore */ } };

function StateChip({ s }) {
  const [label, tone] = STATES[s.state] || [s.state, ''];
  return <span className={'chip' + (tone ? ' ' + tone : '')}>{label}</span>;
}

function Ends({ s }) {
  if (!s.ends_at) return <span className="mut">بدون تاريخ</span>;
  const d = s.days_left;
  const txt = d > 0 ? `باقي ${d} يوم` : d === 0 ? 'بينتهي النهارده' : `انتهى من ${-d} يوم`;
  return <><b dir="ltr" style={{ whiteSpace: 'nowrap' }}>{s.ends_at}</b><div className="mut small" style={d <= 7 ? { color: 'var(--bad)' } : undefined}>{txt}</div></>;
}

function Tile({ label, value, sub, tone, on, onClick }) {
  return (
    <button className={'panel tile tile-btn' + (on ? ' tile-on' : '')} onClick={onClick}>
      <div className="mut small">{label}</div>
      <div className="tile-v" style={tone ? { color: `var(--${tone})` } : undefined}>{value}</div>
      {sub && <div className="mut small">{sub}</div>}
    </button>
  );
}

/* ---------- متجر جديد ---------- */
function NewStore({ onClose, onCreated }) {
  const [f, setF] = useState({
    name: '', slug: '', currency: 'EGP', plan: '', ends: plusMonths(1), max_branches: '', price: '', billing_months: 1, contact_phone: '', notes: '',
    owner_name: '', owner_username: '', owner_phone: '', owner_password: genPass(), branches: ['الفرع الرئيسي'], warehouse: 'المخزن الرئيسي',
  });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }));
  const setBranch = (i, v) => set('branches', f.branches.map((b, k) => (k === i ? v : b)));

  const branches = f.branches.map((b) => b.trim()).filter(Boolean);
  const valid = f.name.trim() && f.owner_name.trim() && unOk(f.owner_username) && slugOk(f.slug) && f.owner_password.length >= 8 && branches.length > 0
    && (!f.max_branches || branches.length <= Number(f.max_branches));

  const save = async () => {
    setBusy(true); setError('');
    try {
      const r = await api('/admin/tenants', {
        method: 'POST',
        body: {
          name: f.name.trim(), slug: f.slug.trim(), currency: f.currency, plan: f.plan.trim() || null,
          subscription_ends_at: f.ends || null, max_branches: f.max_branches ? Number(f.max_branches) : null,
          price: f.price === '' ? null : Number(f.price), billing_months: f.price === '' ? null : Number(f.billing_months),
          contact_phone: f.contact_phone.trim() || null, notes: f.notes.trim() || null,
          owner: { name: f.owner_name.trim(), username: f.owner_username, phone: f.owner_phone.trim() || null, password: f.owner_password },
          branches, warehouse: f.warehouse.trim() || null,
        },
      });
      onCreated(r, { store: r.slug, username: f.owner_username, password: f.owner_password });
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  return (
    <Modal wide title="متجر جديد" onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={!valid || busy} onClick={save}>{busy ? '...' : 'إنشاء المتجر'}</button></>}>
      {error && <div className="err">{error}</div>}
      <h3 className="sec">بيانات المتجر</h3>
      <div className="g2">
        <div className="field"><label>اسم المتجر *</label><input value={f.name} onChange={(e) => set('name', e.target.value)} autoFocus /></div>
        <div className="field"><label>كود المحل (للدخول) *</label><input dir="ltr" autoCapitalize="none" placeholder="مثلاً: nour" value={f.slug} onChange={(e) => set('slug', e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''))} />
          <div className="mut small" style={{ marginTop: 4 }}>إنجليزي وأرقام وشرطة (-). كل موظفين المحل بيكتبوه مرة واحدة على كل جهاز.</div></div>
        <div className="field"><label>العملة</label><select value={f.currency} onChange={(e) => set('currency', e.target.value)}>{CURRENCIES.map((c) => <option key={c}>{c}</option>)}</select></div>
        <div className="field"><label>موبايل للتواصل</label><input dir="ltr" value={f.contact_phone} onChange={(e) => set('contact_phone', e.target.value)} /></div>
      </div>
      <h3 className="sec">الاشتراك</h3>
      <div className="g2">
        <div className="field"><label>الباقة</label><input placeholder="مثلاً: أساسية" value={f.plan} onChange={(e) => set('plan', e.target.value)} /></div>
        <div className="field"><label>سعر الاشتراك</label>
          <div style={{ display: 'flex', gap: 8 }}>
            <input type="number" min="0" dir="ltr" placeholder="مثلاً 1500" value={f.price} onChange={(e) => set('price', e.target.value)} />
            <select style={{ width: 'auto' }} value={f.billing_months} onChange={(e) => set('billing_months', e.target.value)}>{PERIODS.map(([k, n]) => <option key={k} value={k}>كل {n}</option>)}</select>
          </div>
        </div>
        <div className="field"><label>أقصى عدد فروع (فاضي = بدون حد)</label><input type="number" min="1" dir="ltr" value={f.max_branches} onChange={(e) => set('max_branches', e.target.value)} /></div>
        <div className="field"><label>ينتهي في</label><input type="date" value={f.ends} onChange={(e) => set('ends', e.target.value)} />
          <div className="chips" style={{ marginTop: 6 }}>
            {[[1, 'شهر'], [3, '3 شهور'], [6, '6 شهور'], [12, 'سنة']].map(([n, l]) => <button type="button" key={n} className="cp" onClick={() => set('ends', plusMonths(n))}>{l}</button>)}
            <button type="button" className="cp" onClick={() => set('ends', '')}>بدون تاريخ</button>
          </div>
        </div>
        <div className="field"><label>ملاحظات (ليك بس)</label><textarea rows="3" value={f.notes} onChange={(e) => set('notes', e.target.value)} /></div>
      </div>
      <h3 className="sec">حساب صاحب المتجر (الأونر)</h3>
      <div className="g2">
        <div className="field"><label>الاسم *</label><input value={f.owner_name} onChange={(e) => set('owner_name', e.target.value)} /></div>
        <div className="field"><label>اسم المستخدم (للدخول) *</label><input dir="ltr" autoCapitalize="none" placeholder="مثلاً: owner" value={f.owner_username} onChange={(e) => set('owner_username', e.target.value.toLowerCase().replace(/\s/g, ''))} />
          {f.owner_username && !unOk(f.owner_username) && <div className="mut small" style={{ marginTop: 4, color: 'var(--bad)' }}>حروف إنجليزي صغيرة وأرقام (3 على الأقل)، من غير مسافات.</div>}</div>
        <div className="field"><label>الموبايل</label><input dir="ltr" value={f.owner_phone} onChange={(e) => set('owner_phone', e.target.value)} /></div>
        <div className="field"><label>كلمة السر *</label>
          <div style={{ display: 'flex', gap: 8 }}>
            <input dir="ltr" value={f.owner_password} onChange={(e) => set('owner_password', e.target.value)} />
            <button type="button" onClick={() => set('owner_password', genPass())}>توليد</button>
          </div>
          <div className="mut small" style={{ marginTop: 4 }}>8 حروف على الأقل فيها حروف وأرقام. هيقدر يغيّرها بنفسه بعد الدخول.</div>
        </div>
      </div>
      <h3 className="sec">الفروع والمخزن</h3>
      {f.branches.map((b, i) => (
        <div key={i} style={{ display: 'flex', gap: 8, marginBottom: 8 }}>
          <input placeholder={`اسم الفرع ${i + 1}`} value={b} onChange={(e) => setBranch(i, e.target.value)} />
          {f.branches.length > 1 && <button type="button" className="x danger" onClick={() => set('branches', f.branches.filter((_, k) => k !== i))}>✕</button>}
        </div>
      ))}
      <button type="button" onClick={() => set('branches', [...f.branches, ''])}>+ فرع</button>
      {f.max_branches && branches.length > Number(f.max_branches) && <div className="err" style={{ marginTop: 8 }}>عدد الفروع أكبر من الحد ({f.max_branches}).</div>}
      <div className="field" style={{ marginTop: 10 }}><label>اسم المخزن الرئيسي</label><input value={f.warehouse} onChange={(e) => set('warehouse', e.target.value)} /></div>
      <div className="hintbox">هيتعمل المتجر جاهز: الفروع، المخزن، الأدوار الجاهزة (مدير فرع، كاشير، أمين مخزن، محاسب)، وحساب الأونر بكل الصلاحيات. بعد كده الأونر يضيف منتجاته وموظفينه بنفسه.</div>
    </Modal>
  );
}

/* ---------- تعديل الاشتراك ---------- */
function EditStore({ t, onClose, onSaved }) {
  const [f, setF] = useState({
    name: t.name, slug: t.slug, plan: t.subscription.plan || '', ends: t.subscription.ends_at || '', max_branches: t.subscription.max_branches ?? '', price: t.subscription.price ?? '', billing_months: t.subscription.billing_months || 1,
    contact_name: t.contact_name || '', contact_phone: t.contact_phone || '', notes: t.notes || '',
  });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }));
  const save = async () => {
    setBusy(true); setError('');
    try {
      onSaved(await api(`/admin/tenants/${t.id}`, {
        method: 'PUT',
        body: {
          name: f.name.trim(), slug: f.slug, plan: f.plan.trim() || null, subscription_ends_at: f.ends || null,
          max_branches: f.max_branches === '' ? null : Number(f.max_branches),
          price: f.price === '' || f.price === null ? null : Number(f.price), billing_months: f.price === '' || f.price === null ? null : Number(f.billing_months),
          contact_name: f.contact_name.trim() || null, contact_phone: f.contact_phone.trim() || null, notes: f.notes.trim() || null,
        },
      }));
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal wide title={`تعديل: ${t.name}`} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.name.trim() || !slugOk(f.slug)} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="g2">
        <div className="field"><label>اسم المتجر</label><input value={f.name} onChange={(e) => set('name', e.target.value)} /></div>
        <div className="field"><label>كود المحل (للدخول)</label><input dir="ltr" value={f.slug} onChange={(e) => set('slug', e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''))} />
          {f.slug !== t.slug && <div className="mut small" style={{ marginTop: 4, color: 'var(--bad)' }}>تغيير الكود معناه إن كل موظفين المحل لازم يكتبوا الكود الجديد على أجهزتهم.</div>}</div>
        <div className="field"><label>الباقة</label><input value={f.plan} onChange={(e) => set('plan', e.target.value)} /></div>
        <div className="field"><label>سعر الاشتراك (فاضي = مش محدد)</label>
          <div style={{ display: 'flex', gap: 8 }}>
            <input type="number" min="0" dir="ltr" value={f.price ?? ''} onChange={(e) => set('price', e.target.value)} />
            <select style={{ width: 'auto' }} value={f.billing_months} onChange={(e) => set('billing_months', e.target.value)}>{PERIODS.map(([k, n]) => <option key={k} value={k}>كل {n}</option>)}</select>
          </div>
        </div>
        <div className="field"><label>ينتهي في (فاضي = بدون تاريخ)</label><input type="date" value={f.ends} onChange={(e) => set('ends', e.target.value)} /></div>
        <div className="field"><label>أقصى عدد فروع نشطة (فاضي = بدون حد)</label><input type="number" min="1" dir="ltr" value={f.max_branches} onChange={(e) => set('max_branches', e.target.value)} />
          <div className="mut small" style={{ marginTop: 4 }}>شغال دلوقتي: {t.branches_count} فرع. تقليل الحد مابيقفلش فروع موجودة، بس بيمنع إضافة جديد.</div>
        </div>
        <div className="field"><label>اسم المسؤول</label><input value={f.contact_name} onChange={(e) => set('contact_name', e.target.value)} /></div>
        <div className="field"><label>موبايل للتواصل</label><input dir="ltr" value={f.contact_phone} onChange={(e) => set('contact_phone', e.target.value)} /></div>
      </div>
      <div className="field"><label>ملاحظات</label><textarea rows="3" value={f.notes} onChange={(e) => set('notes', e.target.value)} /></div>
    </Modal>
  );
}

/* ---------- كلمة سر الأونر ---------- */
function OwnerPassword({ t, onClose }) {
  const [pw, setPw] = useState(genPass());
  const [done, setDone] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const save = async () => {
    setBusy(true); setError('');
    try { setDone((await api(`/admin/tenants/${t.id}/owner-password`, { method: 'POST', body: { password: pw } })).message); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title="كلمة سر جديدة للأونر" onClose={onClose}
      actions={done ? <button className="primary" onClick={onClose}>تمام</button>
        : <><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || pw.length < 8} onClick={save}>{busy ? '...' : 'تغيير'}</button></>}>
      {error && <div className="err">{error}</div>}
      <p className="mut">للمتجر <b style={{ color: 'var(--txt)' }}>{t.name}</b> — الأونر: <span dir="ltr">{t.owner?.username || '—'}</span></p>
      {done ? (
        <>
          <div className="okbox">{done}</div>
          <div className="cred"><span>كلمة السر الجديدة</span><b dir="ltr">{pw}</b><button onClick={() => copy(pw)}>نسخ</button></div>
          <div className="mut small">ابعتها للأونر، وقوله يغيّرها من «حسابي» بعد ما يدخل.</div>
        </>
      ) : (
        <div className="field"><label>كلمة السر الجديدة</label>
          <div style={{ display: 'flex', gap: 8 }}><input dir="ltr" value={pw} onChange={(e) => setPw(e.target.value)} /><button type="button" onClick={() => setPw(genPass())}>توليد</button></div>
          <div className="mut small" style={{ marginTop: 4 }}>هيتعمله تسجيل خروج من كل أجهزته.</div>
        </div>
      )}
    </Modal>
  );
}

/* ---------- حساب إدارة المنصة (الاسم واسم المستخدم وكلمة السر) ---------- */
function AdminAccount({ user, onClose }) {
  const [f, setF] = useState({ name: user.name || '', username: user.username || '', current: '', pw: '', pw2: '' });
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }));
  const pwOk = !f.pw || (f.pw.length >= 12 && /[A-Za-z]/.test(f.pw) && /\d/.test(f.pw));
  const save = async () => {
    setError('');
    if (f.pw && f.pw !== f.pw2) { setError('كلمتين السر الجديدة مش زي بعض.'); return; }
    if (!pwOk) { setError('كلمة السر الجديدة لازم 12 حرف على الأقل، فيها حروف إنجليزي وأرقام.'); return; }
    setBusy(true);
    try {
      const r = await api('/admin/account', {
        method: 'PUT',
        body: { current_password: f.current, name: f.name.trim(), username: f.username.trim().toLowerCase(), ...(f.pw ? { password: f.pw, password_confirmation: f.pw2 } : {}) },
      });
      setDone(r.message + (r.username !== user.username ? ` اسم المستخدم الجديد: ${r.username}` : ''));
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  // بعد الحفظ بنعيد تحميل الصفحة عشان الاسم الجديد يظهر فوق
  const close = () => { if (done) window.location.reload(); else onClose(); };
  return (
    <Modal title="حسابي في إدارة المنصة" onClose={close}
      actions={done ? <button className="primary" onClick={close}>تمام</button>
        : <><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.current || !f.username.trim()} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      {done ? <div className="okbox">{done}</div> : (
        <>
          <div className="g2">
            <div className="field"><label>الاسم</label><input value={f.name} onChange={(e) => set('name', e.target.value)} /></div>
            <div className="field"><label>اسم المستخدم (للدخول)</label><input dir="ltr" value={f.username} onChange={(e) => set('username', e.target.value.toLowerCase().replace(/\s/g, ''))} /></div>
            <div className="field"><label>كلمة السر الجديدة (سيبها فاضية لو مش هتغيرها)</label><input type="password" dir="ltr" autoComplete="new-password" value={f.pw} onChange={(e) => set('pw', e.target.value)} />
              <div className="mut small" style={{ marginTop: 4 }}>12 حرف على الأقل، فيها حروف إنجليزي وأرقام.</div></div>
            <div className="field"><label>اكتبها تاني</label><input type="password" dir="ltr" autoComplete="new-password" value={f.pw2} onChange={(e) => set('pw2', e.target.value)} /></div>
          </div>
          <div className="field" style={{ marginTop: 6 }}><label>كلمة السر الحالية (لازم عشان تحفظ)</label><input type="password" dir="ltr" autoComplete="current-password" value={f.current} onChange={(e) => set('current', e.target.value)} /></div>
          <div className="mut small">لو غيّرت كلمة السر أو اسم المستخدم، أي جهاز تاني داخل على المنصة هيخرج، والجهاز ده هيفضل داخل.</div>
        </>
      )}
    </Modal>
  );
}

/* ---------- مزايا المتجر (حسب الباقة / الاتفاق) ---------- */
let featureCatalog = null;
function StoreFeatures({ t, onClose, onSaved }) {
  const [cat, setCat] = useState(featureCatalog);
  const [on, setOn] = useState(() => new Set(t.features || []));
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!cat) api('/admin/features').then((r) => { featureCatalog = r; setCat(r); }).catch((e) => setError(e.message));
  }, [cat]);
  const toggle = (k) => setOn((s) => { const n = new Set(s); n.has(k) ? n.delete(k) : n.add(k); return n; });
  const plan = cat?.plans.find((p) => p.features.length === on.size && p.features.every((k) => on.has(k)));
  const save = async () => {
    setBusy(true); setError('');
    try { onSaved(await api(`/admin/tenants/${t.id}`, { method: 'PUT', body: { features: [...on] } })); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal wide title={`مزايا: ${t.name}`} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !cat} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      {!cat ? <div className="mut">...</div> : (
        <>
          <p className="mut" style={{ marginTop: 0 }}>الميزة المقفولة بتختفي من شاشات المحل كلها، والسيرفر بيرفضها حتى لو حد وصل لرابطها. البيع والمنتجات والمخزون والورديات والموظفين أساسيين ومش بيتقفلوا.</p>
          <div className="chips" style={{ marginBottom: 14 }}>
            {cat.plans.map((p) => (
              <button key={p.key} type="button" className={'cp' + (plan?.key === p.key ? ' on' : '')} onClick={() => setOn(new Set(p.features))}>باقة {p.name}</button>
            ))}
            {!plan && <span className="cp on">مخصصة</span>}
          </div>
          <div className="feat-grid">
            {cat.features.map((f) => (
              <label key={f.key} className={'feat' + (on.has(f.key) ? ' on' : '')}>
                <input type="checkbox" checked={on.has(f.key)} onChange={() => toggle(f.key)} />
                <span><b>{f.name}</b><small>{f.desc}</small></span>
              </label>
            ))}
          </div>
          <div className="mut small" style={{ marginTop: 10 }}>{on.size} من {cat.features.length} ميزة مفتوحة. التغيير بيظهر عند المحل أول ما الموظف يفتح البرنامج أو يعمل تحديث للصفحة.</div>
        </>
      )}
    </Modal>
  );
}

/* ---------- قفل إعدادات المتجر ---------- */
function SettingsPin({ t, onClose, onDone }) {
  const [pin, setPin] = useState('');
  const [done, setDone] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const send = async (value) => {
    setBusy(true); setError('');
    try { setDone((await api(`/admin/tenants/${t.id}/settings-pin`, { method: 'POST', body: { pin: value } })).message); onDone?.(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title="قفل إعدادات المتجر" onClose={onClose}
      actions={done ? <button className="primary" onClick={onClose}>تمام</button> : (
        <>
          <button onClick={onClose}>إلغاء</button>
          {t.settings_locked && <button className="danger" disabled={busy} onClick={() => send(null)}>شيل القفل</button>}
          <button className="primary" disabled={busy || pin.length < 4} onClick={() => send(pin)}>{busy ? '...' : t.settings_locked ? 'غيّر كلمة السر' : 'اقفل'}</button>
        </>
      )}>
      {error && <div className="err">{error}</div>}
      <p className="mut">للمتجر <b style={{ color: 'var(--txt)' }}>{t.name}</b> — {t.settings_locked ? 'الإعدادات مقفولة دلوقتي.' : 'الإعدادات مش مقفولة.'}</p>
      {done ? (
        <>
          <div className="okbox">{done}</div>
          {pin && <div className="cred"><span>كلمة سر الإعدادات</span><b dir="ltr">{pin}</b><button onClick={() => copy(pin)}>نسخ</button></div>}
        </>
      ) : (
        <div className="field"><label>كلمة سر الإعدادات الجديدة</label>
          <input dir="ltr" value={pin} maxLength={32} onChange={(e) => setPin(e.target.value)} />
          <div className="mut small" style={{ marginTop: 4 }}>من 4 لـ 32 حرف أو رقم. أي تعديل في إعدادات المتجر أو الأدوار هيحتاجها، حتى من حساب الأونر.</div>
        </div>
      )}
    </Modal>
  );
}

/* ---------- الصفحة ---------- */
export default function AdminApp() {
  const { user, logout } = useAuth();
  const [ov, setOv] = useState(null);
  const [rows, setRows] = useState([]);
  const [state, setState] = useState('');
  const [search, setSearch] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [modal, setModal] = useState(null); // {type, t}
  const [created, setCreated] = useState(null);
  const [busy, setBusy] = useState(false);
  const [page, setPage] = useState('stores');
  const [tick, setTick] = useState(0);

  const load = useCallback(() => {
    setLoading(true);
    return Promise.all([
      api('/admin/overview').then(setOv),
      api('/admin/tenants', { query: { state, search: search.trim() } }).then((r) => setRows(r.data)),
    ]).then(() => setError('')).catch((e) => setError(e.message)).finally(() => setLoading(false));
  }, [state, search]);
  useEffect(() => { const t = setTimeout(load, search ? 300 : 0); return () => clearTimeout(t); }, [load, search]);

  const act = async (fn) => { setBusy(true); setError(''); try { await fn(); await load(); } catch (e) { setError(e.message); } finally { setBusy(false); } };
  const toggle = (t) => act(async () => { await api(`/admin/tenants/${t.id}`, { method: 'PUT', body: { status: t.status === 'active' ? 'suspended' : 'active' } }); setModal(null); });

  const s = ov?.by_state || {};
  const pick = (k) => setState(state === k ? '' : k);

  return (
    <>
      <div className="top">
        <div style={{ display: 'flex', gap: 14, alignItems: 'center' }}><Mark size={30} /><span className="core-sub">إدارة المنصة</span></div>
        <div className="vsep" />
        <div className="tabs-top">
          <button className={page === 'stores' ? 'on' : ''} onClick={() => setPage('stores')}>المتاجر</button>
          <button className={page === 'money' ? 'on' : ''} onClick={() => setPage('money')}>الفلوس</button>
        </div>
        <span className="grow" />
        <ThemeToggle />
        <div className="user" title={user.username}><div className="avatar">{user.name.slice(0, 1)}</div><div>{user.name}</div></div>
        <button className="ghost" onClick={() => setModal({ type: 'account' })}>حسابي</button>
        <button className="ghost" onClick={logout}>خروج</button>
      </div>
      <main className="main" style={{ maxWidth: 1400, margin: '0 auto' }}>
        {page === 'money' && <MoneyPage key={tick} onRenew={(t) => setModal({ type: 'renew', t })} />}
        {page === 'stores' && <div className="page">
          <div className="bar">
            <h2 style={{ margin: 0 }}>المتاجر</h2>
            <span className="grow" />
            <button onClick={load} disabled={loading}>{loading ? '...' : 'تحديث'}</button>
            <button className="primary" onClick={() => setModal({ type: 'new' })}>+ متجر جديد</button>
          </div>
          {error && <div className="err">{error}</div>}
          {ov && (
            <div className="tiles" style={{ gridTemplateColumns: 'repeat(auto-fit,minmax(165px,1fr))' }}>
              <Tile label="كل المتاجر" value={ov.tenants} sub={`${ov.branches} فرع · ${ov.users} مستخدم`} on={state === ''} onClick={() => setState('')} />
              <Tile label="شغالة" value={s.active} tone="ok" on={state === 'active'} onClick={() => pick('active')} />
              <Tile label="قرّبت تخلص (7 أيام)" value={s.expiring} tone={s.expiring ? 'acc' : undefined} on={state === 'expiring'} onClick={() => pick('expiring')} />
              <Tile label="فترة سماح" value={s.grace} tone={s.grace ? 'bad' : undefined} sub="انتهت وشغالة مؤقتاً" on={state === 'grace'} onClick={() => pick('grace')} />
              <Tile label="منتهية / موقوفة" value={`${s.expired} / ${s.suspended}`} tone={s.expired + s.suspended ? 'bad' : undefined} on={state === 'expired' || state === 'suspended'} onClick={() => pick(state === 'expired' ? 'suspended' : 'expired')} />
              <Tile label="مبيعات كل المتاجر (30 يوم)" value={money(ov.sales_30d.total)} sub={`${ov.sales_30d.invoices} فاتورة`} />
            </div>
          )}
          <div className="bar">
            <input style={{ maxWidth: 320 }} placeholder="ابحث باسم المتجر أو الموبايل" value={search} onChange={(e) => setSearch(e.target.value)} />
            {state && <span className="chip">فلتر: {state === 'active' ? 'شغالة' : STATES[state]?.[0]} <button className="x" onClick={() => setState('')}>×</button></span>}
          </div>
          <div className="panel" style={{ overflowX: 'auto' }}>
            <table>
              <thead><tr><th>المتجر</th><th>الأونر</th><th>الباقة</th><th>الاشتراك</th><th>الفروع</th><th>النشاط</th><th>الحالة</th><th /></tr></thead>
              <tbody>
                {rows.map((t) => (
                  <tr key={t.id}>
                    <td><b>{t.name}</b><div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{t.slug}</div>{t.notes && <div className="mut small" title={t.notes}>📝 {t.notes.slice(0, 40)}{t.notes.length > 40 ? '…' : ''}</div>}</td>
                    <td>{t.owner ? <>{t.owner.name}<div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{t.owner.username}</div><div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{t.contact_phone || t.owner.phone || ''}</div></> : <span className="mut">—</span>}</td>
                    <td>{t.subscription.plan || <span className="mut">—</span>}{t.subscription.price && <div className="small">{priceText(t.subscription)}</div>}<div className="mut small">اتدفع: {money(t.payments.total)}{t.payments.last_on ? ` · آخر دفعة ${t.payments.last_on}` : ''}</div></td>
                    <td><Ends s={t.subscription} /></td>
                    <td>{t.branches_count}{t.subscription.max_branches ? <span className="mut"> / {t.subscription.max_branches}</span> : ''}<div className="mut small">{t.users_count} مستخدم</div></td>
                    <td className="small">
                      <div>{money(t.sales_30d.total)} <span className="mut">({t.sales_30d.invoices} فاتورة/30 يوم)</span></div>
                      <div className="mut">آخر بيع: {t.last_sale_at ? dt(t.last_sale_at) : '—'}</div>
                      <div className="mut">آخر دخول للأونر: {t.owner?.last_login_at ? dt(t.owner.last_login_at) : '—'}</div>
                    </td>
                    <td><StateChip s={t.subscription} /></td>
                    <td style={{ whiteSpace: 'nowrap', position: 'relative' }}>
                      <button className="x" onClick={() => setModal({ type: 'renew', t })}>تجديد</button>
                      <button className="x" onClick={() => setModal({ type: 'pay', t })}>الفلوس</button>
                      <button className="x" onClick={() => setModal({ type: 'edit', t })}>تعديل</button>
                      <button className="x" onClick={() => setModal({ type: 'pw', t })}>كلمة السر</button>
                      <button className="x" onClick={() => setModal({ type: 'features', t })}>المزايا{Array.isArray(t.features) ? ` (${t.features.length})` : ''}</button>
                      <button className="x" onClick={() => setModal({ type: 'lock', t })}>{t.settings_locked ? '🔒 قفل الإعدادات' : 'قفل الإعدادات'}</button>
                      <button className={'x' + (t.status === 'active' ? ' danger' : '')} onClick={() => setModal({ type: 'toggle', t })}>{t.status === 'active' ? 'إيقاف' : 'تفعيل'}</button>
                    </td>
                  </tr>
                ))}
                {!loading && !rows.length && <tr><td colSpan={8} className="mut" style={{ textAlign: 'center', padding: 32 }}>{state || search ? 'مفيش متاجر بالفلتر ده.' : 'مفيش متاجر لسه. اضغط «+ متجر جديد».'}</td></tr>}
              </tbody>
            </table>
          </div>
        </div>}
      </main>

      {modal?.type === 'new' && <NewStore onClose={() => setModal(null)} onCreated={(t, cred) => { setModal(null); setCreated({ t, cred }); load(); }} />}
      {modal?.type === 'edit' && <EditStore t={modal.t} onClose={() => setModal(null)} onSaved={() => { setModal(null); load(); }} />}
      {modal?.type === 'renew' && <Renew t={modal.t} onClose={() => setModal(null)} onDone={() => { setModal(null); load(); setTick((n) => n + 1); }} />}
      {modal?.type === 'pay' && <StorePayments t={modal.t} onClose={() => { setModal(null); load(); setTick((n) => n + 1); }} />}
      {modal?.type === 'pw' && <OwnerPassword t={modal.t} onClose={() => setModal(null)} />}
      {modal?.type === 'account' && <AdminAccount user={user} onClose={() => setModal(null)} />}
      {modal?.type === 'features' && <StoreFeatures t={modal.t} onClose={() => setModal(null)} onSaved={() => { setModal(null); load(); }} />}
      {modal?.type === 'lock' && <SettingsPin t={modal.t} onClose={() => setModal(null)} onDone={load} />}
      {modal?.type === 'toggle' && (
        <Confirm danger={modal.t.status === 'active'} busy={busy}
          text={modal.t.status === 'active'
            ? `إيقاف «${modal.t.name}»؟ كل موظفينه هيتقفل عليهم البرنامج فوراً (الداتا محفوظة ومش هتتمسح).`
            : `تفعيل «${modal.t.name}» تاني؟`}
          confirmLabel={modal.t.status === 'active' ? 'إيقاف' : 'تفعيل'} onNo={() => setModal(null)} onYes={() => toggle(modal.t)} />
      )}
      {created && (
        <Modal title="المتجر اتعمل" onClose={() => setCreated(null)} actions={<button className="primary" onClick={() => setCreated(null)}>تمام</button>}>
          <div className="okbox">«{created.t.name}» جاهز. ابعت بيانات الدخول دي لصاحب المتجر:</div>
          <div className="cred"><span>الرابط</span><b dir="ltr">{window.location.origin}</b><button onClick={() => copy(window.location.origin)}>نسخ</button></div>
          <div className="cred"><span>كود المحل</span><b dir="ltr">{created.cred.store}</b><button onClick={() => copy(created.cred.store)}>نسخ</button></div>
          <div className="cred"><span>اسم المستخدم</span><b dir="ltr">{created.cred.username}</b><button onClick={() => copy(created.cred.username)}>نسخ</button></div>
          <div className="cred"><span>كلمة السر</span><b dir="ltr">{created.cred.password}</b><button onClick={() => copy(created.cred.password)}>نسخ</button></div>
          <button style={{ width: '100%', marginTop: 8 }} onClick={() => copy(`الرابط: ${window.location.origin}\nكود المحل: ${created.cred.store}\nاسم المستخدم: ${created.cred.username}\nكلمة السر: ${created.cred.password}`)}>نسخ الكل في رسالة واحدة</button>
          <div className="mut small" style={{ marginTop: 8 }}>كلمة السر مش هتظهر تاني. لو اتنست غيّرها من «كلمة السر».</div>
        </Modal>
      )}
    </>
  );
}
