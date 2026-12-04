import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { Modal, Confirm } from './ui.jsx';

// ===== فلوس المنصة: التجديد بدفعة، مدفوعات كل متجر، وصفحة الإيراد =====

export const PERIODS = [[1, 'شهر'], [3, '3 شهور'], [6, '6 شهور'], [12, 'سنة']];
export const PAY_METHODS = [['cash', 'كاش'], ['instapay', 'إنستاباي'], ['wallet', 'محفظة (فودافون كاش...)'], ['transfer', 'تحويل بنكي'], ['card', 'كارت'], ['other', 'أخرى']];
const ymd = (d) => d.toLocaleDateString('en-CA');
export const today = () => ymd(new Date());
const periodName = (m) => PERIODS.find(([k]) => k === Number(m))?.[1] || (m ? `${m} شهور` : '');
export const priceText = (s) => (s.price ? `${money(s.price)} / ${periodName(s.billing_months || 1)}` : '');
const methodName = (m) => PAY_METHODS.find(([k]) => k === m)?.[1] || m;
const addMonths = (dateStr, n) => {
  const [y, m, d] = dateStr.split('-').map(Number);
  const last = new Date(y, m - 1 + n + 1, 0).getDate(); // من غير ما يعدّي آخر الشهر
  return ymd(new Date(y, m - 1 + n, Math.min(d, last)));
};
const monthName = (k) => new Date(k + '-01T00:00:00').toLocaleDateString('ar-EG', { month: 'short', year: '2-digit' });

/* ---------- بيانات دفعة (مشتركة بين التجديد والدفعة المنفصلة) ---------- */
function PayFields({ p, set }) {
  return (
    <div className="g2">
      <div className="field"><label>المبلغ *</label><input type="number" min="0" step="0.01" dir="ltr" value={p.amount} onChange={(e) => set('amount', e.target.value)} /></div>
      <div className="field"><label>طريقة الدفع</label><select value={p.method} onChange={(e) => set('method', e.target.value)}>{PAY_METHODS.map(([k, n]) => <option key={k} value={k}>{n}</option>)}</select></div>
      <div className="field"><label>تاريخ الدفع</label><input type="date" max={today()} value={p.paid_on} onChange={(e) => set('paid_on', e.target.value)} /></div>
      <div className="field"><label>رقم العملية / المرجع</label><input dir="ltr" value={p.reference} onChange={(e) => set('reference', e.target.value)} /></div>
    </div>
  );
}
const emptyPay = (amount = '') => ({ amount, method: 'cash', paid_on: today(), reference: '', note: '' });
const payBody = (p) => ({ amount: Number(p.amount), method: p.method, paid_on: p.paid_on || undefined, reference: p.reference.trim() || undefined, note: p.note?.trim() || undefined });

/* ---------- تجديد + تسجيل الدفعة ---------- */
export function Renew({ t, onClose, onDone }) {
  const s = t.subscription;
  const per = s.billing_months || 1;
  const priceFor = (m) => (s.price ? String(Math.round((Number(s.price) * m / per) * 100) / 100) : '');
  const [months, setMonths] = useState(per);
  const [withPay, setWithPay] = useState(!!s.price);
  const [p, setP] = useState(emptyPay(priceFor(per)));
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const setPay = (k, v) => setP((x) => ({ ...x, [k]: v }));
  const pickMonths = (m) => { setMonths(m); setPay('amount', priceFor(m)); };

  const base = s.ends_at && s.days_left >= 0 ? s.ends_at : today();
  const newEnd = addMonths(base, months);
  const valid = !withPay || Number(p.amount) > 0;

  const save = async () => {
    setBusy(true); setError('');
    try {
      await api(`/admin/tenants/${t.id}/extend`, { method: 'POST', body: { months, ...(withPay ? { payment: payBody(p) } : {}) } });
      onDone();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  return (
    <Modal title={`تجديد: ${t.name}`} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={!valid || busy} onClick={save}>{busy ? '...' : withPay ? `تجديد واستلام ${money(p.amount || 0)}` : 'تجديد بدون دفعة'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>مدة التجديد</label>
        <div className="chips">{PERIODS.map(([k, n]) => <button type="button" key={k} className={'cp' + (months === k ? ' on' : '')} onClick={() => pickMonths(k)}>{n}</button>)}</div>
      </div>
      <div className="row"><span className="mut">ينتهي حالياً</span><b dir="ltr">{s.ends_at || '—'}</b></div>
      <div className="row"><span className="mut">هينتهي بعد التجديد</span><b dir="ltr" style={{ color: 'var(--ok)' }}>{newEnd}</b></div>
      {s.days_left < 0 && <div className="mut small">كان منتهي، فالتجديد بيبدأ من النهارده.</div>}
      <label className="chk" style={{ margin: '12px 0 6px' }}><input type="checkbox" checked={withPay} onChange={(e) => setWithPay(e.target.checked)} /> استلمت فلوس التجديد ده</label>
      {withPay && <PayFields p={p} set={setPay} />}
      {withPay && !s.price && <div className="mut small">مفيش سعر محدد للمتجر ده. تقدر تحدده من «تعديل» عشان يتكتب هنا لوحده.</div>}
    </Modal>
  );
}

/* ---------- مدفوعات متجر واحد ---------- */
export function StorePayments({ t, onClose }) {
  const [d, setD] = useState(null);
  const [adding, setAdding] = useState(false);
  const [p, setP] = useState(emptyPay());
  const [del, setDel] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const load = useCallback(() => api('/admin/payments', { query: { tenant_id: t.id, from: '2020-01-01' } }).then(setD).catch((e) => setError(e.message)), [t.id]);
  useEffect(() => { load(); }, [load]);
  const setPay = (k, v) => setP((x) => ({ ...x, [k]: v }));

  const add = async () => {
    setBusy(true); setError('');
    try { await api(`/admin/tenants/${t.id}/payments`, { method: 'POST', body: { ...payBody(p), note: p.note.trim() || undefined } }); setAdding(false); setP(emptyPay()); await load(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const remove = async () => {
    setBusy(true);
    try { await api(`/admin/payments/${del.id}`, { method: 'DELETE' }); setDel(null); await load(); } catch (e) { setError(e.message); setDel(null); } finally { setBusy(false); }
  };

  return (
    <Modal wide title={`فلوس: ${t.name}`} onClose={onClose}>
      {error && <div className="err">{error}</div>}
      <div className="bar">
        <div><span className="mut">إجمالي اللي اتدفع: </span><b>{d ? money(d.total) : '...'}</b>{t.subscription.price && <span className="mut small"> · السعر {priceText(t.subscription)}</span>}</div>
        <span className="grow" />
        {!adding && <button onClick={() => setAdding(true)}>+ تسجيل دفعة</button>}
      </div>
      {adding && (
        <div className="panel" style={{ background: 'var(--card2)' }}>
          <div className="mut small" style={{ marginBottom: 8 }}>دفعة من غير تجديد (قسط، فلوس متأخرة، تركيب...). للتجديد استخدم زرار «تجديد».</div>
          <PayFields p={p} set={setPay} />
          <div className="field"><label>ملاحظة</label><input value={p.note} onChange={(e) => setPay('note', e.target.value)} /></div>
          <div className="actions" style={{ position: 'static' }}><button className="primary" disabled={busy || !(Number(p.amount) > 0)} onClick={add}>حفظ الدفعة</button><button onClick={() => setAdding(false)}>إلغاء</button></div>
        </div>
      )}
      <table>
        <thead><tr><th>التاريخ</th><th>المبلغ</th><th>الطريقة</th><th>عن</th><th /></tr></thead>
        <tbody>
          {d?.data.map((x) => (
            <tr key={x.id}>
              <td dir="ltr" style={{ textAlign: 'right' }}>{x.paid_on}</td>
              <td><b>{money(x.amount)}</b></td>
              <td>{methodName(x.method)}{x.reference && <div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{x.reference}</div>}</td>
              <td className="small">{x.months ? <>تجديد {periodName(x.months)}<div className="mut" dir="ltr" style={{ textAlign: 'right' }}>{x.period_from} → {x.period_to}</div></> : (x.note || <span className="mut">دفعة</span>)}</td>
              <td><button className="x danger" onClick={() => setDel(x)}>حذف</button></td>
            </tr>
          ))}
          {d && !d.data.length && <tr><td colSpan={5} className="mut" style={{ textAlign: 'center', padding: 20 }}>مفيش مدفوعات متسجلة.</td></tr>}
        </tbody>
      </table>
      {del && <Confirm danger busy={busy} text={`حذف دفعة ${money(del.amount)} بتاريخ ${del.paid_on}؟ (حذف الدفعة مابيرجّعش تاريخ الاشتراك)`} confirmLabel="حذف" onNo={() => setDel(null)} onYes={remove} />}
    </Modal>
  );
}

/* ---------- صفحة الفلوس ---------- */
export function MoneyPage({ onRenew }) {
  const [f, setF] = useState(null);
  const [list, setList] = useState(null);
  const [from, setFrom] = useState(() => `${new Date().getFullYear()}-01-01`);
  const [to, setTo] = useState(today());
  const [error, setError] = useState('');

  const loadSummary = useCallback(() => api('/admin/finance').then(setF).catch((e) => setError(e.message)), []);
  const loadList = useCallback(() => api('/admin/payments', { query: { from, to } }).then(setList).catch((e) => setError(e.message)), [from, to]);
  useEffect(() => { loadSummary(); }, [loadSummary]);
  useEffect(() => { loadList(); }, [loadList]);

  const exportCsv = () => {
    const rows = [['التاريخ', 'المتجر', 'المبلغ', 'الطريقة', 'المرجع', 'عن'], ...list.data.map((x) => [x.paid_on, x.tenant?.name || '', x.amount, methodName(x.method), x.reference || '', x.months ? `تجديد ${periodName(x.months)} (${x.period_from} - ${x.period_to})` : (x.note || '')])];
    const csv = '﻿' + rows.map((r) => r.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\n');
    const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' })); a.download = `payments-${from}-${to}.csv`; a.click();
  };

  if (!f) return <div className="page">{error ? <div className="err">{error}</div> : <div className="mut">...</div>}</div>;
  const max = Math.max(1, ...f.months.map((m) => Number(m.total)));

  return (
    <div className="page">
      <div className="bar"><h2 style={{ margin: 0 }}>الفلوس</h2><span className="grow" /><button onClick={() => { loadSummary(); loadList(); }}>تحديث</button></div>
      {error && <div className="err">{error}</div>}
      <div className="tiles" style={{ gridTemplateColumns: 'repeat(auto-fit,minmax(165px,1fr))' }}>
        <div className="panel tile"><div className="mut small">الشهر ده</div><div className="tile-v" style={{ color: 'var(--ok)' }}>{money(f.this_month)}</div><div className="mut small">الشهر اللي فات {money(f.last_month)}</div></div>
        <div className="panel tile"><div className="mut small">السنة دي</div><div className="tile-v">{money(f.this_year)}</div></div>
        <div className="panel tile"><div className="mut small">من الأول</div><div className="tile-v">{money(f.all_time)}</div></div>
        <div className="panel tile"><div className="mut small">دخل شهري متوقع</div><div className="tile-v" style={{ color: 'var(--acc)' }}>{money(f.monthly_recurring)}</div><div className="mut small">من المتاجر الشغالة{f.without_price ? ` · ${f.without_price} من غير سعر` : ''}</div></div>
        <div className="panel tile"><div className="mut small">مستحق تحصيله</div><div className="tile-v" style={{ color: f.due.length ? 'var(--bad)' : undefined }}>{money(f.due_expected)}</div><div className="mut small">{f.due.length} متجر قرّب يخلص أو انتهى</div></div>
      </div>

      <div className="dash-grid">
        <div className="panel">
          <h3 style={{ margin: '0 0 12px' }}>الإيراد آخر 12 شهر</h3>
          <div className="bars" style={{ gap: 6 }}>
            {f.months.map((m, i) => (
              <div key={m.month} className="bar-col" title={`${m.month}: ${money(m.total)}`}>
                <div className="bar-val small mut">{Number(m.total) ? Math.round(Number(m.total)).toLocaleString('en-US') : ''}</div>
                <div className="bar-fill" style={{ height: Math.max(2, (Number(m.total) / max) * 160), opacity: i === f.months.length - 1 ? 1 : 0.55 }} />
                <div className="bar-lbl small">{monthName(m.month)}</div>
              </div>
            ))}
          </div>
        </div>
        <div className="panel">
          <h3 style={{ margin: '0 0 12px' }}>مستحق التجديد</h3>
          {f.due.length ? (
            <table><tbody>
              {f.due.map((x) => (
                <tr key={x.id}>
                  <td><b>{x.name}</b><div className="mut small">{x.contact}{x.phone ? <> · <span dir="ltr">{x.phone}</span></> : ''}</div></td>
                  <td className="small" style={{ color: x.subscription.days_left < 0 ? 'var(--bad)' : 'var(--acc)' }}>{x.subscription.days_left < 0 ? `انتهى من ${-x.subscription.days_left} يوم` : x.subscription.days_left === 0 ? 'النهارده' : `باقي ${x.subscription.days_left} يوم`}</td>
                  <td>{x.subscription.price ? money(x.subscription.price) : <span className="mut">—</span>}</td>
                  <td><button className="x" onClick={() => onRenew(x)}>تجديد</button></td>
                </tr>
              ))}
            </tbody></table>
          ) : <div className="mut">مفيش متاجر قرّبت تخلص. 👌</div>}
        </div>
      </div>

      <div className="panel">
        <div className="bar">
          <h3 style={{ margin: 0 }}>المدفوعات</h3>
          <span className="grow" />
          <input type="date" style={{ width: 'auto' }} value={from} max={to} onChange={(e) => setFrom(e.target.value)} />
          <span className="mut">إلى</span>
          <input type="date" style={{ width: 'auto' }} value={to} min={from} onChange={(e) => setTo(e.target.value)} />
          <button disabled={!list?.data.length} onClick={exportCsv}>تصدير Excel</button>
        </div>
        {list && (
          <>
            <div className="mut small" style={{ marginBottom: 8 }}>
              الإجمالي <b style={{ color: 'var(--txt)' }}>{money(list.total)}</b> في {list.count} دفعة
              {Object.entries(list.by_method).map(([k, v]) => <span key={k}> · {methodName(k)} {money(v)}</span>)}
            </div>
            <table>
              <thead><tr><th>التاريخ</th><th>المتجر</th><th>المبلغ</th><th>الطريقة</th><th>عن</th></tr></thead>
              <tbody>
                {list.data.map((x) => (
                  <tr key={x.id}>
                    <td dir="ltr" style={{ textAlign: 'right' }}>{x.paid_on}</td>
                    <td>{x.tenant?.name || '—'}</td>
                    <td><b>{money(x.amount)}</b></td>
                    <td>{methodName(x.method)}{x.reference && <span className="mut small" dir="ltr"> {x.reference}</span>}</td>
                    <td className="small">{x.months ? `تجديد ${periodName(x.months)}` : (x.note || 'دفعة')}</td>
                  </tr>
                ))}
                {!list.data.length && <tr><td colSpan={5} className="mut" style={{ textAlign: 'center', padding: 20 }}>مفيش مدفوعات في الفترة دي.</td></tr>}
              </tbody>
            </table>
          </>
        )}
      </div>
    </div>
  );
}
