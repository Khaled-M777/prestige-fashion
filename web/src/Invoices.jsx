import React, { useCallback, useEffect, useState } from 'react';
import { api, money, getBranch } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { printReceipt } from './Pos.jsx';
import { VariantPicker, vn } from './stockui.jsx';
import { Pager } from './ui.jsx';
import { useOffline } from './OfflineBar.jsx';

const ymd = (d) => d.toLocaleDateString('en-CA');
const dayOff = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d); };

const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : Date.now() + '-' + Math.random().toString(16).slice(2));
const c = (v) => Math.round(Number(v || 0) * 100);

const METHODS = [['cash', 'كاش'], ['card', 'كارت'], ['wallet', 'محفظة'], ['transfer', 'تحويل'], ['credit', 'آجل']];

export default function Invoices({ shift }) {
  const { can } = useAuth();
  const [list, setList] = useState([]);
  const [number, setNumber] = useState('');
  const [mine, setMine] = useState(!!shift);
  const [cust, setCust] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const [meta, setMeta] = useState(null);
  const { user } = useAuth();
  const multi = (user?.branches?.length || 0) > 1;
  const [allBr, setAllBr] = useState(false); // افتراضي: فواتير الفرع الحالي بس
  const net = useOffline(); // لما النت يرجع والفواتير الأوفلاين تتبعت القايمة بتتحدث لوحدها
  const [sel, setSel] = useState(null);
  const [error, setError] = useState('');

  const load = useCallback(() => {
    api('/sales', { query: { number, customer: cust.trim(), from, to, page, branch_id: multi && !allBr ? getBranch() || '' : '', shift_id: mine && shift ? shift.id : '', per_page: 30 } })
      .then((r) => { setList(r.data); setMeta(r.meta); setError(''); }).catch((e) => setError(e.message));
  }, [number, cust, from, to, page, mine, shift?.id, allBr, net.online, net.pending]);
  // أي فلتر جديد يرجّع لأول صفحة، والبحث بالتاريخ أو بالعميل بيلغي فلتر "ورديتي"
  const range = (f, t) => { setFrom(f); setTo(t); setPage(1); if (f || t) setMine(false); };
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);

  const open = (id) => api('/sales/' + id).then(setSel).catch((e) => setError(e.message));

  return (
    <div className="page">
      <h2>الفواتير</h2>
      <div className="bar">
        <input placeholder="رقم الفاتورة" value={number} onChange={(e) => { setNumber(e.target.value); setPage(1); }} dir="ltr" style={{ maxWidth: 170 }} />
        <input placeholder="اسم العميل أو رقمه" value={cust} onChange={(e) => { setCust(e.target.value); setPage(1); if (e.target.value) setMine(false); }} style={{ maxWidth: 200 }} />
        <label className="small mut" htmlFor="inv-from">من</label>
        <input id="inv-from" type="date" value={from} max={to || undefined} onChange={(e) => range(e.target.value, to)} style={{ width: 'auto' }} />
        <label className="small mut" htmlFor="inv-to">إلى</label>
        <input id="inv-to" type="date" value={to} min={from || undefined} onChange={(e) => range(from, e.target.value)} style={{ width: 'auto' }} />
        <div className="chips">
          <button className={'cp' + (from && from === to && from === dayOff(0) ? ' on' : '')} onClick={() => range(dayOff(0), dayOff(0))}>النهارده</button>
          <button className={'cp' + (from && from === to && from === dayOff(-1) ? ' on' : '')} onClick={() => range(dayOff(-1), dayOff(-1))}>امبارح</button>
          {(from || to) && <button className="cp" onClick={() => range('', '')}>كل التواريخ</button>}
        </div>
        {multi && <label className="chk"><input type="checkbox" checked={allBr} onChange={(e) => { setAllBr(e.target.checked); setPage(1); }} /> كل الفروع</label>}
        {shift && <label className="chk"><input type="checkbox" checked={mine} onChange={(e) => { setMine(e.target.checked); setPage(1); if (e.target.checked) { setFrom(''); setTo(''); setCust(''); } }} /> الوردية الحالية بس</label>}
      </div>
      {meta && (from || to || number || cust) && <div className="mut small" style={{ margin: '-4px 0 8px' }}>{meta.total} فاتورة</div>}
      {error && <div className="err">{error}</div>}
      <div className="panel"><table>
        <thead><tr><th>الرقم</th><th>الوقت</th><th>العميل</th><th>الإجمالي</th><th>الحالة</th><th /></tr></thead>
        <tbody>
          {list.map((s) => (
            <tr key={s.id}>
              <td>{s.number}{s.offline_ref && s.offline_ref !== s.number && <div className="mut small">{s.offline_ref}</div>}{s.offline && <div className="mut small">لسه ماتزامنتش</div>}</td>
              <td>{new Date(s.created_at).toLocaleString('ar-EG')}</td>
              <td>{s.customer?.name || '-'}{s.customer?.phone && <div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{s.customer.phone}</div>}</td>
              <td>{money(s.total)}</td>
              <td>{s.status === 'voided' ? <span className="chip danger">ملغاة</span> : <span className="chip">تمت</span>}
                {(s.exchanges || []).map((x) => (
                  <div key={x.number} className="mut small">
                    {x.shift_id === shift?.id && s.shift_id !== shift?.id
                      ? `استبدال على الفاتورة ${s.number} من ${new Date(s.created_at).toLocaleDateString('ar-EG')} (وردية #${s.shift_id})`
                      : `استبدال ${x.number} يوم ${new Date(x.created_at).toLocaleDateString('ar-EG')}`}
                    {Number(x.difference) !== 0 && ` · ${Number(x.difference) > 0 ? '+' : ''}${money(x.difference)}`}
                  </div>
                ))}
              </td>
              <td><button onClick={() => open(s.id)}>تفاصيل</button></td>
            </tr>
          ))}
          {!list.length && <tr><td colSpan="6" className="mut">مفيش فواتير.</td></tr>}
        </tbody>
      </table></div>
      <Pager meta={meta} onPage={setPage} />
      {sel && <SaleModal sale={sel} shift={shift} can={can} onClose={() => setSel(null)} onChanged={() => { setSel(null); load(); }} />}
    </div>
  );
}

function SaleModal({ sale, shift, can, onClose, onChanged }) {
  const [mode, setMode] = useState(null); // 'void' | 'refund' | 'exchange'
  const [reason, setReason] = useState('');
  const [qty, setQty] = useState({});
  const [bad, setBad] = useState({}); // القطع البايظة: بتروح للديفوهات مش للرف
  const [method, setMethod] = useState('cash');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const voided = sale.status === 'voided';
  const sameBranch = !!shift && shift.branch_id === sale.branch_id;

  const run = async () => {
    setBusy(true); setError('');
    try {
      if (mode === 'void') await api(`/sales/${sale.id}/void`, { method: 'POST', body: { reason } });
      else {
        const items = Object.entries(qty).filter(([, q]) => Number(q) > 0).map(([id, q]) => ({ sale_item_id: Number(id), quantity: Number(q), defective: !!bad[id] }));
        await api(`/sales/${sale.id}/refund`, { method: 'POST', body: { refund_method: method, reason: reason || undefined, items } });
      }
      onChanged();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  return (
    <div className="modal"><div className="card" style={{ maxWidth: mode === 'exchange' ? 720 : 560 }}>
      <h1>فاتورة {sale.number}</h1>
      {voided && <div className="err">ملغاة: {sale.void_reason}</div>}
      <table><tbody>
        {sale.items.map((i) => (
          <tr key={i.id}>
            <td>{[i.variant?.product, i.variant?.size, i.variant?.color].filter(Boolean).join(' - ')}</td>
            <td>{i.quantity}{i.returned_quantity > 0 && <span className="mut"> (مرتجع {i.returned_quantity})</span>}</td>
            <td>{money(i.line_total)}</td>
            {mode === 'refund' && <td><input type="number" min="0" max={i.quantity - i.returned_quantity} style={{ width: 70 }} value={qty[i.id] || ''} onChange={(e) => setQty({ ...qty, [i.id]: e.target.value })} dir="ltr" />
              {Number(qty[i.id]) > 0 && <label className="chk small" style={{ display: 'flex', marginTop: 4 }}><input type="checkbox" checked={!!bad[i.id]} onChange={(e) => setBad({ ...bad, [i.id]: e.target.checked })} /> بايظة (ديفوه)</label>}</td>}
          </tr>
        ))}
      </tbody></table>
      <div className="row"><span>الإجمالي</span><b>{money(sale.total)}</b></div>
      {sale.tax_rate != null && Number(sale.tax_total) > 0 && <div className="row mut"><span>منها ضريبة قيمة مضافة {Number(sale.tax_rate)}%</span><span>{money(sale.tax_total)}</span></div>}
      <div className="row mut"><span>الدفع</span><span>{sale.payments.map((p) => `${METHODS.find(([m]) => m === p.method)?.[1] || p.method} ${money(p.amount)}`).join(' + ')}</span></div>
      {(sale.exchanges || []).length > 0 && (
        <div className="hintbox" style={{ marginTop: 8 }}>
          {sale.exchanges.map((x) => (
            <div key={x.number}>استبدال {x.number} · {x.date} · {x.user || ''}{x.shift_id ? ` · وردية #${x.shift_id}` : ''} · {Number(x.difference) === 0 ? 'بدون فرق' : `${Number(x.difference) > 0 ? 'دفع' : 'رجعله'} ${money(Math.abs(Number(x.difference)))}${x.method ? ' ' + (METHODS.find(([m]) => m === x.method)?.[1] || x.method) : ''}`}{x.reason ? ` — ${x.reason}` : ''}</div>
          ))}
        </div>
      )}
      {error && <div className="err">{error}</div>}
      {mode === 'exchange' && <Exchange sale={sale} onCancel={() => setMode(null)} onDone={onChanged} />}
      {mode && mode !== 'exchange' && (
        <div className="field">
          {mode === 'refund' && <select value={method} onChange={(e) => setMethod(e.target.value)}>{METHODS.map(([m, n]) => <option key={m} value={m}>رد بـ {n}</option>)}</select>}
          <input style={{ marginTop: 8 }} placeholder={mode === 'void' ? 'سبب الإلغاء (مطلوب)' : 'سبب المرتجع (اختياري)'} value={reason} onChange={(e) => setReason(e.target.value)} />
          <div className="actions"><button className="primary" disabled={busy || (mode === 'void' && !reason.trim())} onClick={run}>تأكيد</button><button onClick={() => setMode(null)}>رجوع</button></div>
        </div>
      )}
      {!mode && (
        <div className="actions">
          <button onClick={() => printReceipt(sale.id).catch((e) => setError(e.message))}>طباعة</button>
          {!voided && can('sales.return') && sameBranch && <button onClick={() => setMode('refund')}>مرتجع</button>}
          {!voided && can('sales.return') && can('sales.create') && sameBranch && <button onClick={() => setMode('exchange')}>استبدال</button>}
          {!voided && can('sales.return') && !sameBranch && <span className="mut small" style={{ alignSelf: 'center' }}>{shift ? 'المرتجع من وردية في نفس فرع الفاتورة' : 'المرتجع محتاج وردية مفتوحة'}</span>}
          {!voided && can('sales.void') && <button className="danger" onClick={() => setMode('void')}>إلغاء الفاتورة</button>}
          <button onClick={onClose}>إغلاق</button>
        </div>
      )}
    </div></div>
  );
}

/** استبدال: اختار القطع اللي راجعة، وضيف البديل، والسيستم يحسب الفرق (يدفعه العميل أو يرجعله كاش) */
function Exchange({ sale, onCancel, onDone }) {
  const [qty, setQty] = useState({});
  const [bad, setBad] = useState({});
  const [lines, setLines] = useState([]); // {variant, quantity}
  const [method, setMethod] = useState('cash');
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [key] = useState(uuid);

  // نفس حساب السيرفر: القطعة بقيمتها بعد الخصم، وآخر قطع في السطر بتاخد الباقي بالظبط (عشان التقريب)
  const refunded = (id) => (sale.returns || []).flatMap((r) => r.items).filter((x) => x.sale_item_id === id).reduce((t, x) => t + c(x.amount), 0);
  const back = sale.items.reduce((sum, i) => {
    const q = Number(qty[i.id] || 0);
    if (q <= 0) return sum;
    const avail = i.quantity - i.returned_quantity;
    const left = c(i.line_total) - refunded(i.id);
    return sum + (q === avail ? left : Math.round(left * q / avail));
  }, 0);
  const gross = lines.reduce((sum, l) => sum + c(l.variant.sale_price) * Number(l.quantity || 0), 0);
  const newTotal = gross;
  const diff = newTotal - back; // موجب: العميل يدفع، سالب: يرجعله
  const add = (v) => setLines((ls) => (ls.some((l) => l.variant.id === v.id) ? ls.map((l) => (l.variant.id === v.id ? { ...l, quantity: Number(l.quantity) + 1 } : l)) : [...ls, { variant: v, quantity: 1 }]));

  const go = async () => {
    setBusy(true); setError('');
    try {
      const res = await api(`/sales/${sale.id}/exchange`, {
        method: 'POST', query: { receipt: 1 },
        body: {
          client_uuid: key, reason: reason.trim() || undefined,
          items: Object.entries(qty).filter(([, q]) => Number(q) > 0).map(([id, q]) => ({ sale_item_id: Number(id), quantity: Number(q), defective: !!bad[id] })),
          new_items: lines.map((l) => ({ variant_id: l.variant.id, quantity: Number(l.quantity) })),
          method: diff !== 0 ? method : undefined,
        },
      });
      printReceipt(res.id, res.receipt_html).catch(() => {});
      onDone();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  const ok = Object.values(qty).some((q) => Number(q) > 0) && lines.length > 0 && lines.every((l) => Number(l.quantity) > 0);
  return (
    <div className="panel" style={{ padding: 12, marginTop: 10 }}>
      <h3 style={{ marginTop: 0 }}>1. القطع اللي راجعة</h3>
      <table><tbody>{sale.items.filter((i) => i.quantity > i.returned_quantity).map((i) => (
        <tr key={i.id}>
          <td>{[i.variant?.product, i.variant?.size, i.variant?.color].filter(Boolean).join(' - ')}<div className="mut small">متاح {i.quantity - i.returned_quantity}</div></td>
          <td><input type="number" min="0" max={i.quantity - i.returned_quantity} style={{ width: 70 }} dir="ltr" value={qty[i.id] || ''} onChange={(e) => setQty({ ...qty, [i.id]: e.target.value })} />
            {Number(qty[i.id]) > 0 && <label className="chk small" style={{ display: 'flex', marginTop: 4 }}><input type="checkbox" checked={!!bad[i.id]} onChange={(e) => setBad({ ...bad, [i.id]: e.target.checked })} /> بايظة (ديفوه)</label>}</td>
        </tr>
      ))}</tbody></table>

      <h3>2. البديل</h3>
      <VariantPicker onPick={add} placeholder="امسح باركود القطعة الجديدة أو اكتب اسمها" />
      {lines.length > 0 && (
        <table style={{ marginTop: 8 }}><tbody>{lines.map((l) => (
          <tr key={l.variant.id}>
            <td>{vn(l.variant)}<div className="mut small">{money(l.variant.sale_price)}</div></td>
            <td><input type="number" min="1" style={{ width: 70 }} dir="ltr" value={l.quantity} onChange={(e) => setLines((ls) => ls.map((x) => (x.variant.id === l.variant.id ? { ...x, quantity: e.target.value } : x)))} /></td>
            <td><button className="x danger" onClick={() => setLines((ls) => ls.filter((x) => x.variant.id !== l.variant.id))} aria-label="شيل">✕</button></td>
          </tr>
        ))}</tbody></table>
      )}

      <div style={{ marginTop: 10 }}>
        <div className="row"><span>قيمة القطع الراجعة</span><b>{money(back / 100)}</b></div>
        <div className="row"><span>البديل</span><b>{money(newTotal / 100)}</b></div>
        <div className="row" style={{ fontSize: 17 }}>
          <span>{diff > 0 ? 'العميل يدفع الفرق' : diff < 0 ? 'يرجع للعميل' : (back || newTotal ? 'نفس السعر، مفيش فلوس' : 'اختار القطع الراجعة والبديل')}</span>
          <b style={{ color: diff < 0 ? 'var(--bad)' : 'var(--ok)' }}>{money(Math.abs(diff) / 100)}</b>
        </div>
        {diff !== 0 && <select value={method} onChange={(e) => setMethod(e.target.value)} style={{ marginTop: 6 }}>{METHODS.filter(([m]) => m !== 'credit' || sale.customer).map(([m, n]) => <option key={m} value={m}>{diff > 0 ? 'يدفع الفرق' : 'يرجعله الفرق'} {n}</option>)}</select>}
        <div className="mut small" style={{ marginTop: 6 }}>الاستبدال بيتسجّل على نفس الفاتورة {sale.number}، والفرق بيتحسب على ورديتك الحالية.</div>
      </div>
      <input style={{ marginTop: 8 }} placeholder="سبب الاستبدال (اختياري): مقاس، لون..." value={reason} onChange={(e) => setReason(e.target.value)} />
      {error && <div className="err">{error}</div>}
      <div className="actions"><button className="primary" disabled={busy || !ok} onClick={go}>{busy ? '...' : 'تأكيد الاستبدال وطباعة'}</button><button onClick={onCancel}>رجوع</button></div>
    </div>
  );
}
