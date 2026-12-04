import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { printHtml } from './print.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Pager } from './ui.jsx';
import { dt } from './stockui.jsx';

export const ORDER_STATUS = {
  new: ['جديد', 'warn'],
  confirmed: ['مؤكد', ''],
  shipped: ['اتشحن', ''],
  delivered: ['اتسلّم', 'ok'],
  cancelled: ['ملغي', 'danger'],
  returned: ['مرتجع', 'danger'],
};
const TABS = [['', 'الكل'], ['new', 'جديد'], ['confirmed', 'مؤكد'], ['shipped', 'اتشحن'], ['delivered', 'اتسلّم'], ['cancelled', 'ملغي'], ['returned', 'مرتجع']];
const PAY = { cod: 'كاش عند الاستلام', online: 'دفع أونلاين', transfer: 'تحويل', wallet: 'محفظة', other: 'أخرى' };
const PAY_ST = { pending: ['مش مدفوع', 'warn'], paid: ['مدفوع', 'ok'], refunded: ['اترد', 'danger'] };
const EVENTS = { created: 'وصل من الموقع', confirmed: 'اتأكد', branch: 'تحديد الفرع', shipped: 'اتشحن', delivered: 'اتسلّم', cancelled: 'اتلغى', returned: 'مرتجع', payment: 'تحديث الدفع' };

/* ---------- رسالة واتساب جاهزة حسب حالة الطلب ---------- */
function waLink(o, store) {
  let d = String(o.customer_phone || '').replace(/[^\d]/g, '');
  if (d.startsWith('00')) d = d.slice(2);
  if (d.startsWith('0')) d = '2' + d; // 01xxxxxxxxx → 201xxxxxxxxx
  if (d.length < 10) return null;
  const name = String(o.customer_name || '').split(' ')[0];
  const no = o.external_id || o.number;
  const shop = store || 'المحل';
  const total = `${money(o.total)} ج.م`;
  const cod = o.payment_method === 'cod' && o.payment_status !== 'paid';
  const T = {
    new: `أهلاً ${name} 👋\nمعاك ${shop}، طلبك رقم ${no} وصلنا بإجمالي ${total}.\nممكن تأكدلنا العنوان: ${o.address || ''}؟`,
    confirmed: `أهلاً ${name}، طلبك رقم ${no} اتأكد ✅ وبيتجهز دلوقتي.`,
    shipped: `أهلاً ${name}، طلبك رقم ${no} اتشحن 🚚 وهيوصلك قريب.${cod ? `\nالمطلوب للمندوب: ${total}.` : ''}`,
    delivered: `أهلاً ${name}، طلبك رقم ${no} اتسلّم. شكراً إنك اخترت ${shop} 🤍\nلو عندك أي ملاحظة ابعتلنا هنا.`,
    cancelled: `أهلاً ${name}، طلبك رقم ${no} اتلغى. لو ده حصل بالغلط أو محتاج مساعدة ابعتلنا هنا.`,
    returned: `أهلاً ${name}، استلمنا المرتجع بتاع طلب رقم ${no}، وهنكلمك بخصوص الاستبدال أو الاسترداد.`,
  };
  return `https://wa.me/${d}?text=${encodeURIComponent(T[o.status] || T.new)}`;
}

const Chip = ({ map, k }) => { const [l, t] = map[k] || [k, '']; return <span className={'chip' + (t ? ' ' + t : '')}>{l}</span>; };

/* ---------- إيصال تجهيز الطلب (للتغليف والمندوب) ---------- */
function printSlip(o, storeName) {
  const rows = o.items.map((i) => `<tr><td>${esc(i.product)}<br><small>${esc([i.size, i.color].filter(Boolean).join(' · '))} · ${esc(i.barcode || '')}</small></td><td>${i.quantity}</td><td>${money(i.line_total)}</td></tr>`).join('');
  // الصفحة شمال-ليمين والكلام جوه يمين-لشمال، عشان الكلام يقع في منطقة الطباعة (72مم في نص ورق 80)
  const html = `<!doctype html><html dir="ltr" lang="ar"><head><meta charset="utf-8"><title>${esc(o.number)}</title><style>
    @page{size:80mm auto;margin:0}*{box-sizing:border-box}body{font-family:Tahoma,Arial,sans-serif;font-size:12px;width:70mm;margin:0 0 0 5mm;padding:2mm 0 4mm}h2{text-align:center;margin:4px 0}
    table{width:100%;border-collapse:collapse}td,th{padding:3px 0;border-bottom:1px dashed #999;text-align:right;vertical-align:top}
    .r{display:flex;justify-content:space-between}.b{font-weight:bold;font-size:14px}.box{border:1px solid #000;padding:6px;margin:6px 0}
  </style></head><body><main dir="rtl">
    <h2>${esc(storeName || '')}</h2><div class="r"><span>طلب أونلاين ${esc(o.number)}</span><span>${esc(o.external_id)}</span></div>
    <div class="box"><div class="b">${esc(o.customer_name)}</div><div>${esc(o.customer_phone)}</div><div>${esc([o.city, o.address].filter(Boolean).join(' - '))}</div>${o.customer_note ? `<div>ملاحظة: ${esc(o.customer_note)}</div>` : ''}</div>
    <table><tr><th>الصنف</th><th>ك</th><th>الإجمالي</th></tr>${rows}</table>
    <div class="r"><span>المجموع</span><span>${money(o.subtotal)}</span></div>
    ${Number(o.discount) ? `<div class="r"><span>خصم${o.coupon ? ' (' + esc(o.coupon) + ')' : ''}</span><span>-${money(o.discount)}</span></div>` : ''}
    <div class="r"><span>الشحن</span><span>${money(o.shipping_fee)}</span></div>
    <div class="r b"><span>${o.payment_status === 'paid' ? 'الإجمالي (مدفوع)' : 'المطلوب تحصيله'}</span><span>${o.payment_status === 'paid' ? money(o.total) : money(o.total)}</span></div>
    <div>${esc(PAY[o.payment_method] || o.payment_method)}</div>
  </main></body></html>`;
  return printHtml(html, 'slip');
}
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

/* ---------- تفاصيل الطلب ---------- */
function OrderModal({ id, onClose, onChanged }) {
  const { can, user } = useAuth();
  const manage = can('online_orders.manage');
  const [o, setO] = useState(null);
  const [branch, setBranch] = useState('');
  const [note, setNote] = useState('');
  const [ask, setAsk] = useState(null); // 'cancel' | 'return'
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const apply = (r) => { setO(r); setBranch(r.branch ? String(r.branch.id) : ''); setNote(r.staff_note || ''); };
  useEffect(() => { api(`/online-orders/${id}`).then(apply).catch((e) => setError(e.message)); }, [id]);

  const run = async (path, body) => {
    setBusy(true); setError('');
    try { apply(await api(`/online-orders/${id}${path}`, { method: path ? 'POST' : 'PUT', body })); onChanged(); setAsk(null); setReason(''); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  if (!o) return <Modal title="طلب أونلاين" onClose={onClose}>{error ? <div className="err">{error}</div> : <div className="mut">...</div>}</Modal>;
  const open = o.status === 'new' || o.status === 'confirmed';
  const chosen = o.branches.find((b) => String(b.id) === branch);
  const myBranch = (b) => user.is_owner || user.branches.some((x) => x.id === b.id);

  return (
    <Modal wide title={`طلب ${o.number}`} onClose={onClose}
      actions={<>
        <button onClick={() => printSlip(o, user.tenant?.name).catch((e) => setError(e.message))}>طباعة إيصال التجهيز</button>
        {manage && o.status === 'new' && <button disabled={busy} onClick={() => run('/confirm')}>تأكيد الطلب</button>}
        {manage && open && <button className="primary" disabled={busy || !branch} title={!branch ? 'اختار الفرع الأول' : ''} onClick={() => run('/ship', { branch_id: Number(branch) })}>شحن من {chosen?.name || 'الفرع'}</button>}
        {manage && o.status === 'shipped' && <button className="primary" disabled={busy} onClick={() => run('/deliver', { paid: o.payment_method === 'cod' || o.payment_status === 'paid' })}>اتسلّم{o.payment_method === 'cod' && o.payment_status !== 'paid' ? ' واتحصّل' : ''}</button>}
        {manage && open && <button className="danger" disabled={busy} onClick={() => setAsk('cancel')}>إلغاء</button>}
        {manage && (o.status === 'shipped' || o.status === 'delivered') && <button className="danger" disabled={busy} onClick={() => setAsk('return')}>مرتجع</button>}
        <button onClick={onClose}>إغلاق</button>
      </>}>
      {error && <div className="err">{error}</div>}
      <div className="bar" style={{ gap: 8 }}>
        <Chip map={ORDER_STATUS} k={o.status} />
        <Chip map={PAY_ST} k={o.payment_status} />
        <span className="mut small">{PAY[o.payment_method] || o.payment_method}{o.payment_reference ? ` · ${o.payment_reference}` : ''}</span>
        <span className="grow" />
        <span className="mut small">رقم الموقع: <b dir="ltr">{o.external_id}</b> · {dt(o.created_at)}{o.source && o.source !== 'website' ? <> · المصدر: <b>{o.source}</b></> : null}</span>
      </div>

      <div className="g2">
        <div className="panel" style={{ margin: 0 }}>
          <div className="mut small">العميل</div>
          <b>{o.customer_name}</b>
          <div className="bar" style={{ gap: 8, margin: '2px 0' }}>
            <a dir="ltr" href={`tel:${o.customer_phone}`}>{o.customer_phone}</a>
            {waLink(o, user.tenant?.name) && <a className="wa-btn" href={waLink(o, user.tenant?.name)} target="_blank" rel="noopener noreferrer" title="بيفتح واتساب برسالة جاهزة حسب حالة الطلب">واتساب</a>}
          </div>
          <div className="small">{[o.city, o.address].filter(Boolean).join(' - ')}</div>
          {o.customer_note && <div className="hintbox" style={{ margin: '6px 0 0' }}>ملاحظة العميل: {o.customer_note}</div>}
        </div>
        <div className="panel" style={{ margin: 0 }}>
          <div className="row"><span className="mut">المجموع</span><span>{money(o.subtotal)}</span></div>
          {Number(o.discount) > 0 && <div className="row"><span className="mut">خصم{o.coupon ? ` (كوبون ${o.coupon})` : ''}</span><span>-{money(o.discount)}</span></div>}
          {(o.promotions || []).map((p, i) => <div key={i} className="row small"><span style={{ color: 'var(--ok)' }}>🎁 {p.name}{p.code ? ` · ${p.code}` : ''}</span><span className="mut">{Number(p.amount) > 0 ? `-${money(p.amount)}` : ''}</span></div>)}
          <div className="row"><span className="mut">الشحن</span><span>{money(o.shipping_fee)}</span></div>
          <div className="row"><b>الإجمالي</b><b>{money(o.total)}</b></div>
          {manage && o.status !== 'cancelled' && (
            <div className="chips" style={{ marginTop: 6 }}>
              {o.payment_status !== 'paid' && <button className="cp" disabled={busy} onClick={() => run('/payment', { payment_status: 'paid' })}>علّمه مدفوع</button>}
              {o.payment_status === 'paid' && <button className="cp" disabled={busy} onClick={() => run('/payment', { payment_status: 'refunded' })}>اترد للعميل</button>}
            </div>
          )}
        </div>
      </div>

      <table style={{ marginTop: 12 }}>
        <thead><tr><th>الصنف</th><th>الكمية</th><th>السعر</th><th>الإجمالي</th>{open && <th>رصيد الفرع</th>}</tr></thead>
        <tbody>
          {o.items.map((i) => {
            const have = chosen?.stock.find((s) => s.variant_id === i.variant_id)?.qty ?? null;
            return (
              <tr key={i.id}>
                <td>{i.product}<div className="mut small">{[i.size, i.color].filter(Boolean).join(' · ')} · <span dir="ltr">{i.barcode}</span></div></td>
                <td><b>{i.quantity}</b></td>
                <td>{money(i.unit_price)}</td>
                <td>{money(i.line_total)}</td>
                {open && <td style={{ color: have !== null && have < i.quantity ? 'var(--bad)' : undefined }}>{have === null ? '—' : have}</td>}
              </tr>
            );
          })}
        </tbody>
      </table>

      {open && manage && (
        <div className="field" style={{ marginTop: 12 }}><label>الفرع اللي هيجهّز الطلب (الكمية بتتخصم منه وقت الشحن)</label>
          <div className="chips">
            {o.branches.filter(myBranch).map((b) => (
              <button type="button" key={b.id} className={'cp' + (String(b.id) === branch ? ' on' : '')} onClick={() => { setBranch(String(b.id)); run('', { branch_id: b.id }); }}>
                {b.name} {b.can_fulfill ? '✓' : <span style={{ color: 'var(--bad)' }}>(ناقص)</span>}
              </button>
            ))}
          </div>
          {chosen && !chosen.can_fulfill && <div className="mut small" style={{ color: 'var(--bad)', marginTop: 4 }}>الفرع ده مش عنده كل الكمية. حوّل له البضاعة الأول أو اختار فرع تاني.</div>}
        </div>
      )}
      {o.branch && !open && <div className="mut small" style={{ marginTop: 8 }}>اتجهّز من: <b>{o.branch.name}</b></div>}

      {manage && (
        <div className="field" style={{ marginTop: 12 }}><label>ملاحظة داخلية (للموظفين)</label>
          <div style={{ display: 'flex', gap: 8 }}>
            <input value={note} onChange={(e) => setNote(e.target.value)} placeholder="مثلاً: اتصلت بيها وأكدت المقاس" />
            <button disabled={busy || note === (o.staff_note || '')} onClick={() => run('', { staff_note: note || null })}>حفظ</button>
          </div>
        </div>
      )}

      {ask && (
        <div className="panel" style={{ background: 'var(--card2)', marginTop: 12 }}>
          <b>{ask === 'cancel' ? 'إلغاء الطلب' : 'مرتجع (الكمية هترجع لمخزون الفرع)'}</b>
          <input style={{ marginTop: 8 }} placeholder="السبب" value={reason} onChange={(e) => setReason(e.target.value)} />
          <div className="actions" style={{ position: 'static' }}>
            <button className="primary danger-solid" disabled={busy} onClick={() => run(`/${ask}`, { reason: reason || undefined })}>تأكيد</button>
            <button onClick={() => setAsk(null)}>رجوع</button>
          </div>
        </div>
      )}

      <div style={{ marginTop: 14 }}>
        <div className="mut small" style={{ marginBottom: 4 }}>سجل الطلب</div>
        {o.events.map((e, k) => (
          <div key={k} className="small" style={{ display: 'flex', gap: 10, padding: '3px 0' }}>
            <span className="mut" style={{ minWidth: 150 }}>{dt(e.at)}</span>
            <b>{EVENTS[e.event] || e.event}</b>
            {e.note && <span>— {e.note}</span>}
            <span className="mut">{e.user || (e.event === 'created' ? 'الموقع' : '')}</span>
          </div>
        ))}
        {o.webhook_status && o.webhook_status !== 'ok' && <div className="mut small" style={{ color: 'var(--bad)' }}>آخر إبلاغ للموقع ماوصلش: {o.webhook_status}</div>}
      </div>
    </Modal>
  );
}

/* ---------- الصفحة ---------- */
export default function OnlineOrders({ onCounts }) {
  const [status, setStatus] = useState('new');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [d, setD] = useState(null);
  const [counts, setCounts] = useState({});
  const [sel, setSel] = useState(null);
  const [error, setError] = useState('');

  const load = useCallback(() => {
    api('/online-orders', { query: { status, search: search.trim(), page } }).then((r) => { setD(r); setError(''); }).catch((e) => setError(e.message));
    api('/online-orders/counts').then((c) => { setCounts(c); onCounts && onCounts(c); }).catch(() => {});
  }, [status, search, page, onCounts]);
  useEffect(() => { const t = setTimeout(load, search ? 300 : 0); return () => clearTimeout(t); }, [load, search]);
  useEffect(() => { setPage(1); }, [status, search]);
  useEffect(() => { const t = setInterval(load, 60000); return () => clearInterval(t); }, [load]);

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>طلبات الأونلاين</h2>
        <span className="grow" />
        <input style={{ maxWidth: 280 }} placeholder="رقم الطلب أو اسم/موبايل العميل" value={search} onChange={(e) => setSearch(e.target.value)} />
        <button onClick={load}>تحديث</button>
      </div>
      <div className="chips" style={{ marginBottom: 12 }}>
        {TABS.map(([k, n]) => (
          <button key={k} className={'cp' + (status === k ? ' on' : '')} onClick={() => setStatus(k)}>
            {n}{k && counts[k] ? ` (${counts[k]})` : ''}
          </button>
        ))}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الطلب</th><th>العميل</th><th>الأصناف</th><th>الإجمالي</th><th>الدفع</th><th>الفرع</th><th>الحالة</th></tr></thead>
          <tbody>
            {d?.data.map((o) => (
              <tr key={o.id} className="clickable" onClick={() => setSel(o.id)}>
                <td><b>{o.number}</b><div className="mut small">{dt(o.created_at)}</div></td>
                <td>{o.customer_name}<div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{o.customer_phone}{o.city ? ` · ${o.city}` : ''}</div></td>
                <td>{o.items_count}</td>
                <td><b>{money(o.total)}</b></td>
                <td className="small">{PAY[o.payment_method] || o.payment_method}<div><Chip map={PAY_ST} k={o.payment_status} /></div></td>
                <td className="small">{o.branch?.name || <span className="mut">لسه</span>}</td>
                <td><Chip map={ORDER_STATUS} k={o.status} /></td>
              </tr>
            ))}
            {d && !d.data.length && <tr><td colSpan={7} className="mut" style={{ textAlign: 'center', padding: 30 }}>{status === 'new' ? 'مفيش طلبات جديدة. 👌' : 'مفيش طلبات.'}</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={d?.meta} onPage={setPage} />
      {sel && <OrderModal id={sel} onClose={() => setSel(null)} onChanged={load} />}
    </div>
  );
}
