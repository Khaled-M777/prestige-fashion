import React, { useCallback, useEffect, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Pager } from './ui.jsx';
import { vn, dt, locKey, parseLoc, locName, useLocations, LocSelect, VariantPicker, Lines, addLine } from './stockui.jsx';

const ST = { in_transit: ['في الطريق', ''], received: ['اتسلّم', ''], cancelled: ['ملغي', 'danger'] };

function NewTransfer({ locs, onClose, onDone }) {
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [note, setNote] = useState('');
  const [lines, setLines] = useState([]);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const send = async () => {
    setBusy(true); setError('');
    try {
      await api('/transfers', { method: 'POST', body: { from: parseLoc(from), to: parseLoc(to), note: note.trim() || null, items: lines.map((l) => ({ variant_id: l.variant.id, quantity: Number(l.quantity) })) } });
      onDone();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const ok = from && to && from !== to && lines.length && lines.every((l) => Number(l.quantity) > 0);
  return (
    <Modal wide title="تحويل جديد" onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={!ok || busy} onClick={send}>{busy ? '...' : 'إرسال التحويل'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="g2">
        <div className="field"><label>من (بيتخصم الرصيد فوراً)</label><LocSelect style={{ width: '100%' }} locs={locs} value={from} onChange={setFrom} /></div>
        <div className="field"><label>إلى (بيتضاف لما يتم الاستلام)</label><LocSelect style={{ width: '100%' }} locs={locs.filter((l) => locKey(l) !== from)} value={to} onChange={setTo} /></div>
      </div>
      <div className="field"><label>ملاحظة</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
      <div className="field"><label>الأصناف</label><VariantPicker onPick={addLine(setLines)} /></div>
      <Lines lines={lines} setLines={setLines} />
    </Modal>
  );
}

function Detail({ id, can, onClose, onChanged }) {
  const [t, setT] = useState(null);
  const [rec, setRec] = useState({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  useEffect(() => { api('/transfers/' + id).then((r) => { setT(r); setRec(Object.fromEntries(r.items.map((i) => [i.variant.id, i.quantity]))); }).catch((e) => setError(e.message)); }, [id]);
  const act = async (fn) => { setBusy(true); setError(''); try { await fn(); onChanged(); } catch (e) { setError(e.message); } finally { setBusy(false); } };
  if (!t) return <Modal title="تحويل" onClose={onClose}>{error ? <div className="err">{error}</div> : <div className="mut">جاري التحميل...</div>}</Modal>;
  const transit = t.status === 'in_transit';
  return (
    <Modal wide title={`تحويل ${t.number}`} onClose={onClose}
      actions={transit ? <>
        {can('inventory.transfer') && <button className="danger" disabled={busy} onClick={() => act(() => api(`/transfers/${id}/cancel`, { method: 'POST' }))}>إلغاء التحويل (يرجّع الكمية للمصدر)</button>}
        {can('inventory.receive') && <button className="primary" disabled={busy} onClick={() => act(() => api(`/transfers/${id}/receive`, { method: 'POST', body: { items: t.items.map((i) => ({ variant_id: i.variant.id, received_quantity: Number(rec[i.variant.id] ?? i.quantity) })) } }))}>تأكيد الاستلام</button>}
      </> : null}>
      {error && <div className="err">{error}</div>}
      <div className="bar">
        <span className={'chip ' + ST[t.status][1]}>{ST[t.status][0]}</span>
        <span>{locName(t.from)} ← {locName(t.to)}</span>
        {t.has_discrepancy && <span className="chip danger">في فرق في الكميات</span>}
      </div>
      <div className="mut small" style={{ margin: '4px 0 8px' }}>أُرسل {dt(t.sent_at)}{t.received_at ? ` · اتسلّم ${dt(t.received_at)}` : ''}{t.cancelled_at ? ` · اتلغى ${dt(t.cancelled_at)}` : ''}{t.note ? ` · ${t.note}` : ''}</div>
      <table>
        <thead><tr><th>الصنف</th><th>المُرسل</th><th>{transit ? 'المستلم فعلاً' : 'المستلم'}</th></tr></thead>
        <tbody>
          {t.items.map((i) => (
            <tr key={i.variant.id}>
              <td>{vn(i.variant)}</td><td>{i.quantity}</td>
              <td>{transit && can('inventory.receive') ? <input type="number" min="0" style={{ width: 90 }} value={rec[i.variant.id] ?? ''} onChange={(e) => setRec({ ...rec, [i.variant.id]: e.target.value })} />
                : <b style={i.received_quantity != null && i.received_quantity !== i.quantity ? { color: 'var(--bad)' } : undefined}>{i.received_quantity ?? '—'}</b>}</td>
            </tr>
          ))}
        </tbody>
      </table>
      {transit && can('inventory.receive') && <div className="hintbox">لو الكمية اللي وصلت أقل من المُرسلة اكتب الكمية الفعلية، والفرق بيتسجل في التحويل.</div>}
    </Modal>
  );
}

export default function Transfers() {
  const { can } = useAuth();
  const locs = useLocations();
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState(null);
  const [page, setPage] = useState(1);
  const [st, setSt] = useState('');
  const [nw, setNw] = useState(false);
  const [det, setDet] = useState(null);
  const [error, setError] = useState('');
  const load = useCallback(() => api('/transfers', { query: { status: st, page } }).then((r) => { setRows(r.data); setMeta(r.meta); setError(''); }).catch((e) => setError(e.message)), [st, page]);
  useEffect(() => { load(); }, [load]);
  return (
    <>
      <div className="bar">
        <div className="chips">{[['', 'الكل'], ['in_transit', 'في الطريق'], ['received', 'اتسلّمت'], ['cancelled', 'ملغية']].map(([k, n]) => <button key={k} className={'cp' + (st === k ? ' on' : '')} onClick={() => { setSt(k); setPage(1); }}>{n}</button>)}</div>
        <span className="grow" />
        {can('inventory.transfer') && <button className="primary" onClick={() => setNw(true)}>+ تحويل جديد</button>}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الرقم</th><th>من</th><th>إلى</th><th>الأصناف</th><th>الحالة</th><th>التاريخ</th><th /></tr></thead>
          <tbody>
            {rows.map((t) => (
              <tr key={t.id}>
                <td><b>{t.number}</b></td><td>{locName(t.from)}</td><td>{locName(t.to)}</td><td>{t.items_count}</td>
                <td><span className={'chip ' + ST[t.status][1]}>{ST[t.status][0]}</span>{t.has_discrepancy && <span className="chip danger" style={{ marginInlineStart: 4 }}>فرق</span>}</td>
                <td className="small mut">{dt(t.sent_at)}</td>
                <td><button className="x" onClick={() => setDet(t.id)}>{t.status === 'in_transit' && can('inventory.receive') ? 'استلام / تفاصيل' : 'تفاصيل'}</button></td>
              </tr>
            ))}
            {!rows.length && <tr><td colSpan={7} className="mut" style={{ textAlign: 'center' }}>مفيش تحويلات.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={meta} onPage={setPage} />
      {nw && <NewTransfer locs={locs} onClose={() => setNw(false)} onDone={() => { setNw(false); load(); }} />}
      {det && <Detail id={det} can={can} onClose={() => setDet(null)} onChanged={() => { setDet(null); load(); }} />}
    </>
  );
}
