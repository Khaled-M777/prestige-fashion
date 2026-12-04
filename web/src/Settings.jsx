import React, { useEffect, useMemo, useRef, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { ThemeToggle } from './theme.jsx';
import OnlineSettings from './OnlineSettings.jsx';
import { UnlockForm } from './SettingsLock.jsx';
import { printHtml } from './print.js';

const SECTIONS = [
  ['store', 'بيانات المنشأة'],
  ['receipt', 'الفاتورة والإيصال'],
  ['tax', 'الضريبة (القيمة المضافة)'],
  ['stock', 'خيارات التشغيل'],
  ['online', 'ربط الموقع'],
  ['look', 'المظهر والاختصارات'],
  ['account', 'حسابي'],
];
// الأقسام اللي بتتقفل بكلمة سر الإعدادات (المظهر وحسابي شخصيين)
const LOCKED = new Set(['store', 'receipt', 'tax', 'stock', 'online']);
const CURRENCIES = [['EGP', 'جنيه مصري (EGP)'], ['SAR', 'ريال سعودي (SAR)'], ['AED', 'درهم إماراتي (AED)'], ['USD', 'دولار (USD)']];
const ZONES = [['Africa/Cairo', 'القاهرة'], ['Asia/Riyadh', 'الرياض'], ['Asia/Dubai', 'دبي'], ['Europe/London', 'لندن'], ['UTC', 'UTC']];
const KEYS = [['F2', 'الذهاب لخانة البحث والباركود'], ['F4', 'إتمام الدفع'], ['F8', 'تعليق الفاتورة'], ['F9', 'الفواتير المعلّقة'], ['Esc', 'إغلاق النافذة المفتوحة']];

const Toggle = ({ on, onChange, disabled }) => (
  <button type="button" className={'tg' + (on ? ' on' : '')} disabled={disabled} onClick={() => onChange(!on)} aria-pressed={on}><i /></button>
);
const Switch = ({ title, desc, ...p }) => (
  <div className="sw"><div className="t"><b>{title}</b>{desc && <span>{desc}</span>}</div><Toggle {...p} /></div>
);
const Field = ({ label, children }) => <div className="field"><label>{label}</label>{children}</div>;

// نسخة مسطّحة قابلة للتعديل من استجابة /settings
const toForm = (r) => ({
  name: r.name || '',
  currency: r.currency || 'EGP',
  timezone: r.timezone || 'Africa/Cairo',
  phone: r.settings.store_phone || '',
  address: r.settings.store_address || '',
  tax: r.settings.tax_number || '',
  vatOn: !!r.settings.tax?.enabled,
  vatRate: String(r.settings.tax?.rate ?? 14),
  header: [...(r.settings.receipt.header || [])],
  footer: r.settings.receipt.footer || '',
  barcode: !!r.settings.receipt.show_barcode,
  paper: Number(r.settings.receipt.paper_width_mm) || 80,
  logo: r.settings.receipt.logo || null,
  logoW: Number(r.settings.receipt.logo_width) || 60,
  showName: r.settings.receipt.show_name !== false,
  fontSize: Number(r.settings.receipt.font_size) || 12,
  titleSize: Number(r.settings.receipt.title_size) || 16,
  totalSize: Number(r.settings.receipt.total_size) || 14,
  bold: !!r.settings.receipt.bold,
  printW: r.settings.receipt.print_width ?? null,
  offset: Number(r.settings.receipt.offset) || 0,
  negative: !!r.settings.allow_negative_stock,
  offNegative: !!r.settings.offline_allow_negative,
  reqCustomer: !!r.settings.require_customer,
  perBranch: !!r.settings.customers_per_branch,
  isolate: !!r.settings.branch_isolation,
  attendance: !!r.settings.employees?.attendance,
  payrollExp: !!r.settings.employees?.payroll_expense,
  low: String(r.settings.low_stock_threshold ?? 3),
});

// بيانات الإيصال اللي بتتبعت للسيرفر (للحفظ وللمعاينة)
const receiptBody = (f) => ({
  header: f.header.map((x) => x.trim()).filter(Boolean),
  footer: f.footer.trim() || null,
  show_barcode: f.barcode,
  paper_width_mm: f.paper,
  logo: f.logo,
  logo_width: f.logoW,
  show_name: f.showName,
  font_size: f.fontSize,
  title_size: f.titleSize,
  total_size: f.totalSize,
  bold: f.bold,
  print_width: f.printW,
  offset: f.offset,
});

// معاينة حقيقية: نفس الإيصال اللي بيطلع من الطابعة، بفاتورة تجريبية
// مسطرة قياس: بتبيّن الطابعة بتطبع من مم كام لمم كام، عشان نظبط التحريك والعرض بالأرقام
function rulerHtml(w) {
  let t = '';
  for (let mm = 0; mm <= w; mm++) {
    const h = mm % 10 === 0 ? 8 : mm % 5 === 0 ? 5 : 3;
    t += `<line x1="${mm}" y1="0" x2="${mm}" y2="${h}" stroke="#000" stroke-width="${mm % 10 === 0 ? 0.5 : 0.25}"/>`;
    if (mm % 10 === 0) t += `<text x="${mm}" y="13" font-size="4" font-weight="bold" text-anchor="${mm === 0 ? 'start' : mm === w ? 'end' : 'middle'}">${mm}</text>`;
  }
  const bar = (y) => `<rect x="0" y="${y}" width="${w}" height="2" fill="#000"/>`;
  return `<!doctype html><html><head><meta charset="utf-8"><style>@page{size:${w}mm auto;margin:0}html,body{margin:0;padding:0}svg{display:block;width:${w}mm;height:40mm}</style></head><body>`
    + `<svg viewBox="0 0 ${w} 40" xmlns="http://www.w3.org/2000/svg" font-family="Arial">${bar(15.5)}<g transform="translate(0,19)">${t}</g><rect x="${w / 2 - 0.4}" y="0" width="0.8" height="15" fill="#000"/>${bar(34)}</svg>`
    + `<div style="font:12px Arial;text-align:center;padding:2mm 0 6mm">مسطرة ${w} مم - صوّرها وابعتها</div></body></html>`;
}

function RulerPrint({ paper, disabled, onApply }) {
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const [v, setV] = useState({ a: '', b: '', c: '' });
  const go = async () => {
    setBusy(true); setErr('');
    try { await printHtml(rulerHtml(paper), 'receipt'); } catch (e) { setErr(e.message); } finally { setBusy(false); }
  };
  // من أرقام المسطرة: نص الورقة الحقيقي (c) وأبعد رقم ظاهر على كل ناحية (a شمال، b يمين)
  // بنحط الكلام في نص الورقة بالظبط، وبعرض المنطقة اللي الطابعة بتطبعها
  const apply = () => {
    const a = Number(v.a); const b = Number(v.b); const c = Number(v.c);
    if (![a, b, c].every((x) => Number.isFinite(x)) || v.a === '' || v.b === '' || v.c === '') { setErr('اكتب التلات أرقام.'); return; }
    if (!(a < c && c < b) || b > paper || a < 0) { setErr(`الأرقام لازم تكون بين 0 و${paper}، ورقم النص بين رقم الشمال ورقم اليمين.`); return; }
    const half = Math.min(c - a, b - c);
    const pw = Math.max(30, Math.min(paper, Math.floor(2 * half - 2)));
    const off = Math.round(c - pw / 2 - (paper - pw) / 2);
    if (Math.abs(off) > 30) { setErr('الأرقام دي بعيدة أوي عن بعض. اطبع المسطرة تاني واتأكد منها.'); return; }
    setErr('');
    onApply(off, pw);
  };
  const inp = (k, label) => (
    <label className="field" style={{ margin: 0, minWidth: 110 }}><span className="small mut">{label}</span>
      <input type="number" inputMode="numeric" min="0" max={paper} value={v[k]} disabled={disabled} onChange={(e) => setV({ ...v, [k]: e.target.value })} />
    </label>
  );
  return (
    <div className="panel" style={{ marginTop: 12, padding: 12 }}>
      <b>ظبط مكان الطباعة بالمسطرة</b>
      <ol className="small" style={{ margin: '6px 0 10px', paddingInlineStart: 18, lineHeight: 1.8 }}>
        <li>اطبع المسطرة. <button type="button" className="small" disabled={busy} onClick={go}>{busy ? '...' : 'طباعة مسطرة القياس'}</button></li>
        <li>اكتب أول رقم ظاهر على شمال الورقة، وآخر رقم ظاهر على يمينها.</li>
        <li>اطوي الورقة نصين بالطول، واكتب الرقم اللي عند خط الطي.</li>
      </ol>
      <div className="rep-fields">
        {inp('a', 'أول رقم شمال')}
        {inp('c', 'الرقم عند خط الطي')}
        {inp('b', 'آخر رقم يمين')}
        <button type="button" className="primary" disabled={disabled} onClick={apply}>ظبّط</button>
      </div>
      {err && <div className="err small" style={{ marginTop: 6 }}>{err}</div>}
      <div className="hint" style={{ marginTop: 6 }}>بعد «ظبّط» دوس «حفظ» تحت، واطبع إيصال تجربة.</div>
    </div>
  );
}

function ReceiptPreview({ f, canEdit }) {
  const [html, setHtml] = useState('');
  const [err, setErr] = useState('');
  const [printing, setPrinting] = useState(false);
  const key = JSON.stringify([f.name, f.phone, f.address, f.tax, receiptBody(f)]);
  useEffect(() => {
    if (!canEdit) return undefined;
    let alive = true;
    const t = setTimeout(() => {
      api('/settings/receipt-preview', {
        method: 'POST',
        raw: true,
        body: { name: f.name.trim() || undefined, settings: { store_phone: f.phone.trim() || null, store_address: f.address.trim() || null, tax_number: f.tax.trim() || null, receipt: receiptBody(f) } },
      })
        .then(async (r) => {
          if (!alive) return;
          if (!r.ok) { const d = await r.json().catch(() => ({})); setErr(d.errors ? Object.values(d.errors)[0][0] : d.message || 'المعاينة مش متاحة'); return; }
          setErr(''); setHtml(await r.text());
        })
        .catch((e) => alive && setErr(e.message));
    }, 350);
    return () => { alive = false; clearTimeout(t); };
  }, [key, canEdit]);

  if (!canEdit) return <div className="mut small">المعاينة متاحة لصاحب صلاحية تعديل الإعدادات.</div>;
  const testPrint = async () => {
    setPrinting(true);
    try { await printHtml(html, 'receipt'); } catch (e) { setErr(e.message); } finally { setPrinting(false); }
  };
  return (
    <div className="rcpt-prev">
      <div className={'rcpt-paper' + (f.paper === 58 ? ' w58' : '')}>
        {html ? <iframe title="معاينة الإيصال" srcDoc={html} sandbox="allow-same-origin" onLoad={(e) => { try { const d = e.target.contentDocument; e.target.style.height = Math.max(200, d.documentElement.scrollHeight + 8) + 'px'; } catch { /* sandbox */ } }} /> : <div className="mut small" style={{ padding: 20 }}>...</div>}
      </div>
      {err && <div className="err small" style={{ marginTop: 8 }}>{err}</div>}
      <button type="button" style={{ marginTop: 10, width: '100%' }} disabled={!html || printing} onClick={testPrint}>{printing ? '...' : 'طباعة إيصال تجربة'}</button>
    </div>
  );
}

// تجهيز اللوجو: تصغير لعرض الطابعة (576 نقطة = 80مم) وتحويله لأبيض وأسود عشان يطلع واضح على الطابعة الحرارية
export function prepareLogo(file) {
  return new Promise((resolve, reject) => {
    if (!/^image\/(png|jpeg|jpg|webp|gif|bmp)$/i.test(file.type)) { reject(new Error('اختار صورة (PNG أو JPG).')); return; }
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      const scale = Math.min(1, 576 / img.width, 360 / img.height);
      const w = Math.max(1, Math.round(img.width * scale));
      const h = Math.max(1, Math.round(img.height * scale));
      const c = document.createElement('canvas');
      c.width = w; c.height = h;
      const x = c.getContext('2d');
      x.fillStyle = '#fff'; x.fillRect(0, 0, w, h);
      x.drawImage(img, 0, 0, w, h);
      const d = x.getImageData(0, 0, w, h);
      for (let i = 0; i < d.data.length; i += 4) {
        const g = 0.299 * d.data[i] + 0.587 * d.data[i + 1] + 0.114 * d.data[i + 2];
        d.data[i] = d.data[i + 1] = d.data[i + 2] = g;
      }
      x.putImageData(d, 0, 0);
      URL.revokeObjectURL(url);
      let out = c.toDataURL('image/png');
      if (out.length > 270000) out = c.toDataURL('image/jpeg', 0.85);
      if (out.length > 270000) { reject(new Error('الصورة كبيرة أوي، جرّب صورة أصغر.')); return; }
      resolve(out);
    };
    img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('مش قادر أفتح الصورة دي.')); };
    img.src = url;
  });
}

const Size = ({ label, value, min, max, onChange, disabled }) => (
  <div className="sizerow">
    <span>{label}</span>
    <button type="button" className="x" disabled={disabled || value <= min} onClick={() => onChange(value - 1)} aria-label="أصغر">−</button>
    <b dir="ltr">{value}</b>
    <button type="button" className="x" disabled={disabled || value >= max} onClick={() => onChange(value + 1)} aria-label="أكبر">+</button>
  </div>
);

export default function Settings() {
  const { user, can, has, logout } = useAuth();
  const canEdit = can('settings.manage');
  const [sec, setSec] = useState('store');
  const [orig, setOrig] = useState(null);
  const [f, setF] = useState(null);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);

  const [lock, setLock] = useState(null); // {enabled, unlocked, can_change}
  const loadLock = () => { if (canEdit) api('/settings/lock').then(setLock).catch(() => setLock(null)); };
  useEffect(() => {
    api('/settings').then((r) => { const x = toForm(r); setOrig(x); setF(x); }).catch((e) => setError(e.message));
    loadLock();
    // لو اتقفلت تاني (التصريح خلص) أو اتفتحت من الشباك اللي بيطلع لوحده
    const relock = () => loadLock();
    window.addEventListener('pos:settings-locked', relock);
    window.addEventListener('pos:settings-unlocked', relock);
    return () => { window.removeEventListener('pos:settings-locked', relock); window.removeEventListener('pos:settings-unlocked', relock); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const locked = !!(lock && lock.enabled && !lock.unlocked);

  const dirty = useMemo(() => f && orig && JSON.stringify(f) !== JSON.stringify(orig), [f, orig]);
  const set = (k, v) => { setF((p) => ({ ...p, [k]: v })); setSaved(false); };
  const setHeader = (i, v) => set('header', f.header.map((x, j) => (j === i ? v : x)));

  const save = async () => {
    setBusy(true); setError(''); setSaved(false);
    try {
      const r = await api('/settings', {
        method: 'PUT',
        body: {
          name: f.name.trim(),
          currency: f.currency,
          timezone: f.timezone,
          settings: {
            allow_negative_stock: f.negative,
            offline_allow_negative: f.offNegative,
            require_customer: f.reqCustomer,
            customers_per_branch: f.perBranch,
            branch_isolation: f.isolate,
            employees: { attendance: f.attendance, payroll_expense: f.payrollExp },
            low_stock_threshold: Math.max(0, parseInt(f.low, 10) || 0),
            store_phone: f.phone.trim() || null,
            store_address: f.address.trim() || null,
            tax_number: f.tax.trim() || null,
            tax: { enabled: f.vatOn, rate: Math.min(100, Math.max(0, Number(f.vatRate) || 0)) },
            receipt: receiptBody(f),
          },
        },
      });
      const x = toForm(r); setOrig(x); setF(x); setSaved(true);
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  if (!f) return <div className="page">{error ? <div className="err">{error}</div> : <div className="mut">...</div>}</div>;
  const dis = !canEdit;
  const zones = ZONES.some(([z]) => z === f.timezone) ? ZONES : [...ZONES, [f.timezone, f.timezone]];
  const showSave = ['store', 'receipt', 'tax', 'stock'].includes(sec);

  return (
    <div className="page">
      <h2>الإعدادات</h2>
      {dis && <div className="chip" style={{ marginBottom: 14 }}>للعرض فقط — تعديل الإعدادات محتاج صلاحية «إدارة الإعدادات»</div>}
      <div className="stg">
        <nav className="stg-nav">
          {SECTIONS.filter(([k]) => k !== 'online' || (canEdit && has('online'))).map(([k, n]) => <button key={k} className={sec === k ? 'on' : ''} onClick={() => setSec(k)}>{n}</button>)}
        </nav>

        <div className="stg-body">
          {locked && canEdit && LOCKED.has(sec) && (
            <div className="panel lockpanel">
              <h3 style={{ marginTop: 0 }}>🔒 الإعدادات مقفولة</h3>
              <p className="mut">اكتب كلمة سر الإعدادات عشان تشوف وتعدّل القسم ده.</p>
              <UnlockForm onUnlocked={loadLock} />
            </div>
          )}
          {!(locked && canEdit && LOCKED.has(sec)) && (<>
          {sec === 'store' && (
            <div className="panel">
              <h3>بيانات المنشأة</h3>
              <p className="hint">بتظهر على الفاتورة المطبوعة وفي التقارير.</p>
              <div className="g2">
                <Field label="اسم المنشأة"><input value={f.name} disabled={dis} onChange={(e) => set('name', e.target.value)} /></Field>
                <Field label="رقم التليفون"><input value={f.phone} disabled={dis} dir="ltr" style={{ textAlign: 'right' }} onChange={(e) => set('phone', e.target.value)} /></Field>
                <Field label="العنوان"><input value={f.address} disabled={dis} onChange={(e) => set('address', e.target.value)} /></Field>
                <Field label="الرقم الضريبي (اختياري)"><input value={f.tax} disabled={dis} dir="ltr" style={{ textAlign: 'right' }} onChange={(e) => set('tax', e.target.value)} /></Field>
                <Field label="العملة">
                  <select value={f.currency} disabled={dis} onChange={(e) => set('currency', e.target.value)}>
                    {CURRENCIES.some(([c]) => c === f.currency) ? null : <option value={f.currency}>{f.currency}</option>}
                    {CURRENCIES.map(([c, n]) => <option key={c} value={c}>{n}</option>)}
                  </select>
                </Field>
                <Field label="المنطقة الزمنية">
                  <select value={f.timezone} disabled={dis} onChange={(e) => set('timezone', e.target.value)}>
                    {zones.map(([z, n]) => <option key={z} value={z}>{n}</option>)}
                  </select>
                </Field>
              </div>
              <div className="small mut">العملة مش بتتغير بعد أول عملية بيع.</div>
            </div>
          )}

          {sec === 'receipt' && (
            <div className="panel" style={{ display: 'flex', gap: 28, flexWrap: 'wrap' }}>
              <div style={{ flex: '1 1 320px', minWidth: 0 }}>
                <h3>الفاتورة والإيصال</h3>
                <p className="hint">شكل الإيصال اللي بيتطبع للعميل.</p>
                <Field label="أسطر أعلى الإيصال (حتى 5)">
                  {f.header.map((h, i) => (
                    <div key={i} className="hl">
                      <input value={h} maxLength={60} disabled={dis} onChange={(e) => setHeader(i, e.target.value)} />
                      <button type="button" className="x" disabled={dis} onClick={() => set('header', f.header.filter((_, j) => j !== i))}>✕</button>
                    </div>
                  ))}
                  {f.header.length < 5 && <button type="button" disabled={dis} onClick={() => set('header', [...f.header, ''])}>+ إضافة سطر</button>}
                </Field>
                <Field label="رسالة أسفل الإيصال">
                  <input value={f.footer} maxLength={200} disabled={dis} placeholder="شكراً لزيارتكم" onChange={(e) => set('footer', e.target.value)} />
                </Field>
                <Field label="عرض الورق">
                  <div className="seg">
                    {[58, 80].map((w) => <button key={w} type="button" disabled={dis} className={f.paper === w ? 'on' : ''} onClick={() => set('paper', w)}>{w} مم</button>)}
                  </div>
                </Field>
                <Switch title="طباعة الباركود" desc="باركود رقم الفاتورة أسفل الإيصال" on={f.barcode} disabled={dis} onChange={(v) => set('barcode', v)} />

                <h3 style={{ marginTop: 22 }}>اللوجو</h3>
                <div className="logo-pick">
                  {f.logo ? <img src={f.logo} alt="اللوجو" /> : <div className="mut small">مفيش لوجو</div>}
                  <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                    <label className={'btnlike' + (dis ? ' dis' : '')}>{f.logo ? 'تغيير اللوجو' : 'رفع لوجو'}
                      <input type="file" accept="image/png,image/jpeg,image/webp" hidden disabled={dis}
                        onChange={async (e) => { const file = e.target.files?.[0]; e.target.value = ''; if (!file) return; try { set('logo', await prepareLogo(file)); setError(''); } catch (err) { setError(err.message); } }} />
                    </label>
                    {f.logo && <button type="button" disabled={dis} onClick={() => set('logo', null)}>شيل اللوجو</button>}
                  </div>
                </div>
                <div className="hint" style={{ marginTop: 6 }}>الأفضل لوجو أسود على خلفية بيضا. بيتحوّل لأبيض وأسود عشان يطلع واضح على الطابعة.</div>
                {f.logo && (
                  <>
                    <Field label={`عرض اللوجو: ${f.logoW}% من عرض الورق`}>
                      <input type="range" min="20" max="100" step="5" value={f.logoW} disabled={dis} onChange={(e) => set('logoW', Number(e.target.value))} />
                    </Field>
                    <Switch title="اسم المحل تحت اللوجو" desc="اقفلها لو اللوجو فيه اسم المحل" on={f.showName} disabled={dis} onChange={(v) => set('showName', v)} />
                  </>
                )}

                <h3 style={{ marginTop: 22 }}>حجم الخط</h3>
                <Size label="الكلام العادي" value={f.fontSize} min={9} max={18} disabled={dis} onChange={(v) => set('fontSize', v)} />
                <Size label="اسم المحل" value={f.titleSize} min={10} max={32} disabled={dis} onChange={(v) => set('titleSize', v)} />
                <Size label="الإجمالي" value={f.totalSize} min={10} max={28} disabled={dis} onChange={(v) => set('totalSize', v)} />
                <Switch title="خط عريض" desc="كل الكلام بالبولد، أوضح على الطابعات الحرارية" on={f.bold} disabled={dis} onChange={(v) => set('bold', v)} />

                <h3 style={{ marginTop: 22 }}>مكان الطباعة على الورق</h3>
                <p className="hint">لو الإيصال طالع مزاح لناحية، أو فيه فراغ في جنب، اطبع إيصال تجربة وظبطه من هنا.</p>
                <Size label="تحريك (− شمال / + يمين) مم" value={f.offset} min={-30} max={30} disabled={dis} onChange={(v) => set('offset', v)} />
                <Size label="عرض الكلام مم" value={f.printW ?? (f.paper === 58 ? 48 : 72)} min={30} max={f.paper} disabled={dis} onChange={(v) => set('printW', v)} />
                {f.printW !== null && <button type="button" className="linkbtn small" disabled={dis} onClick={() => set('printW', null)}>رجّع العرض للتلقائي</button>}
                <RulerPrint paper={f.paper} disabled={dis} onApply={(off, pw) => { set('offset', off); set('printW', pw); }} />
              </div>
              <div style={{ flex: '0 0 auto' }}>
                <div className="small mut" style={{ marginBottom: 8 }}>معاينة (زي اللي هيطلع من الطابعة)</div>
                <ReceiptPreview f={f} canEdit={canEdit} />
              </div>
            </div>
          )}

          {sec === 'tax' && (
            <div className="panel">
              <h3>ضريبة القيمة المضافة</h3>
              <p className="hint">لو المنشأة مسجّلة في الضريبة فعّلها، والإيصال هيطلع عليه المبلغ المتضمَّن فيه.</p>
              <Switch title="تفعيل ضريبة القيمة المضافة" desc="الأسعار بتفضل شاملة الضريبة، والبيع مش هيتغير: النظام بس بيحسب الضريبة اللي جوه الإجمالي ويسجّلها" on={f.vatOn} disabled={dis} onChange={(v) => set('vatOn', v)} />
              <div style={{ maxWidth: 260 }}>
                <Field label="نسبة الضريبة %">
                  <input type="number" min="0" max="100" step="0.01" value={f.vatRate} disabled={dis || !f.vatOn} dir="ltr" style={{ textAlign: 'right' }} onChange={(e) => set('vatRate', e.target.value)} />
                </Field>
              </div>
              {f.vatOn && (
                <div className="hintbox">
                  مثال: صنف بـ 114.00 ونسبة 14% ← الضريبة المتضمَّنة = 14.00 والسعر قبل الضريبة 100.00.
                  {!f.tax.trim() && <div style={{ color: 'var(--bad)', marginTop: 6 }}>اكتب الرقم الضريبي في «بيانات المنشأة» علشان يظهر على الإيصال.</div>}
                </div>
              )}
              <div className="small mut">الفواتير القديمة بتحتفظ بنسبتها وقت البيع حتى لو غيّرت النسبة بعدين. التقرير الضريبي في صفحة التقارير.</div>
              <div className="hintbox">ده حساب وتسجيل للضريبة بس. الربط مع مصلحة الضرائب (الإيصال الإلكتروني) مش جزء من الإعداد ده.</div>
            </div>
          )}

          {sec === 'stock' && (
            <>
            <div className="panel">
              <h3>البيع والمخزون</h3>
              <p className="hint">كل الاختيارات اللي بتتحكم في شغل السيستم في مكان واحد.</p>
              <Switch title="السماح بالبيع بدون رصيد" desc="لو مقفول، الكاشير مش هيقدر يبيع قطعة رصيدها صفر" on={f.negative} disabled={dis} onChange={(v) => set('negative', v)} />
              <Switch title="السماح بالبيع بدون رصيد وقت انقطاع النت" desc="مقفول: الجهاز مايبيعش أكتر من الرصيد اللي عنده. مفتوح: البيع يكمّل والرصيد ممكن ينزل تحت الصفر ويتعلّم في سجل العمليات للمراجعة" on={f.offNegative} disabled={dis} onChange={(v) => set('offNegative', v)} />
              <Switch title="العميل إجباري في كل فاتورة" desc="قبل إنهاء الفاتورة لازم يتختار عميل أو يتكتب اسمه ورقمه، وبيتسجل في العملاء لوحده" on={f.reqCustomer} disabled={dis} onChange={(v) => set('reqCustomer', v)} />
              <div style={{ maxWidth: 260 }}>
                <Field label="حد التنبيه بنفاد الصنف (عدد القطع)">
                  <input type="number" min="0" max="1000" value={f.low} disabled={dis} onChange={(e) => set('low', e.target.value)} />
                </Field>
              </div>
            </div>
            <div className="panel">
              <h3>الفروع</h3>
              <Switch title="فصل الفروع بالكامل" desc="كل فرع يشوف منتجاته وأقسامه وعروضه وعملاؤه ومورديه ومصروفاته وموظفينه بس، ومفيش حاجة تختلط. المنتج اللي رصيده كله في فرع واحد بيبقى تبعه، والباقي يفضل مشترك وتقدر تحدد فرعه من تعديل المنتج. التقارير فيها اختيار «كل الفروع» للمالك" on={f.isolate} disabled={dis} onChange={(v) => set('isolate', v)} />
              <Switch title="عملاء منفصلين لكل فرع" desc="كل فرع يشوف عملاؤه بس. أول ما تفعّلها كل عميل قديم بيتربط بفرع أول فاتورة ليه. مقفولة: كل العملاء مشتركين بين الفروع" on={f.perBranch || f.isolate} disabled={dis || f.isolate} onChange={(v) => set('perBranch', v)} />
              <p className="hint" style={{ marginTop: 6 }}>الفواتير دايماً بتظهر في فرعها بس. اسم ولوجو الإيصال لكل فرع من «الفروع والمخازن» ← تعديل الفرع. إخفاء أقسام من شاشة البيع من «الأقسام».</p>
            </div>
            <div className="panel">
              <h3>الموظفين</h3>
              <Switch title="تسجيل الحضور والانصراف" desc="بيظهر تبويب الحضور في صفحة الموظفين" on={f.attendance} disabled={dis} onChange={(v) => set('attendance', v)} />
              <Switch title="المرتبات والسلف تتسجّل مصروفات" desc="أي مرتب أو سلفة أو مكافأة بتتصرف بيتعمل لها مصروف «مرتبات وسلف» تلقائي" on={f.payrollExp} disabled={dis} onChange={(v) => set('payrollExp', v)} />
            </div>
            </>
          )}

          {sec === 'online' && canEdit && has('online') && <OnlineSettings />}
          {sec === 'look' && (
            <>
              <div className="panel">
                <h3>المظهر</h3>
                <p className="hint">الاختيار ده على الجهاز ده بس ومش بيأثر على باقي المستخدمين.</p>
                <ThemeToggle />
              </div>
              <div className="panel">
                <h3>اختصارات لوحة المفاتيح</h3>
                <p className="hint">في شاشة البيع.</p>
                <div className="kbd-list">
                  {KEYS.map(([k, d]) => <React.Fragment key={k}><kbd>{k}</kbd><span>{d}</span></React.Fragment>)}
                </div>
              </div>
            </>
          )}

          {sec === 'account' && (
            <div className="panel">
              <h3>حسابي</h3>
              <div className="row"><span className="mut">الاسم</span><b>{user.name}</b></div>
              <div className="row"><span className="mut">اسم المستخدم</span><b dir="ltr">{user.username}</b></div>
              <div className="row"><span className="mut">الدور</span><b>{user.is_owner ? 'مالك' : (can('reports.view') ? 'مدير' : 'كاشير')}</b></div>
              <div className="row"><span className="mut">الفروع</span><b>{user.branches.map((b) => b.name).join('، ') || '—'}</b></div>
              <div className="actions" style={{ maxWidth: 240 }}><button className="danger" onClick={logout}>تسجيل الخروج</button></div>
            </div>
          )}

          </>)}
          {error && <div className="err">{error}</div>}
          {showSave && !dis && !locked && (
            <div className="savebar">
              <button className="primary" disabled={!dirty || busy} onClick={save}>{busy ? '...' : 'حفظ التغييرات'}</button>
              <button disabled={!dirty || busy} onClick={() => { setF(orig); setError(''); }}>تراجع</button>
              {saved && !dirty && <span style={{ color: 'var(--ok)' }}>اتحفظت ✓</span>}
              {dirty && <span className="mut small">فيه تغييرات لسه ما اتحفظتش</span>}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
