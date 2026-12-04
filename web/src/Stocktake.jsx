import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm, Pager } from './ui.jsx';
import { vn, dt, parseLoc, locName, useLocations, LocSelect, VariantPicker } from './stockui.jsx';

const ST = { open: ['مفتوح', ''], applied: ['معتمد', ''], cancelled: ['ملغي', 'danger'] };
const K = ({ label, value, tone }) => <div className="panel tile"><div className="mut small">{label}</div><div className="tile-v" style={tone ? { color: `var(--${tone})` } : undefined}>{value}</div></div>;

function NewModal({ locs, onClose, onDone }) {
  const [loc, setLoc] = useState('');
  const [cat, setCat] = useState('');
  const [cats, setCats] = useState([]);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  useEffect(() => { api('/lookups/categories').then(setCats).catch(() => {}); }, []);
  const go = async () => {
    setBusy(true); setError('');
    try { onDone(await api('/stocktakes', { method: 'POST', body: { location: parseLoc(loc), category_id: cat ? Number(cat) : null, note: note.trim() || null } })); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title="جرد جديد" onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={!loc || busy} onClick={go}>{busy ? '...' : 'ابدأ الجرد'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>المكان *</label><LocSelect style={{ width: '100%' }} locs={locs} value={loc} onChange={setLoc} /></div>
      <div className="field"><label>قسم معين بس (اختياري)</label>
        <select value={cat} onChange={(e) => setCat(e.target.value)}><option value="">كل الأقسام</option>{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>
      </div>
      <div className="field"><label>ملاحظة</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
      <div className="hintbox">الجرد بياخد قايمة الأصناف اللي ليها رصيد في المكان. عدّ الأصناف بالمسح أو بالكمية، وبعدين اعتمد، والفروقات بتتسجل كحركة تسوية.</div>
    </Modal>
  );
}

function Session({ id, can, onBack }) {
  const [d, setD] = useState(null);
  const [only, setOnly] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [error, setError] = useState('');
  const [msg, setMsg] = useState('');
  const [confirm, setConfirm] = useState(null);
  const [busy, setBusy] = useState(false);
  const load = useCallback(() => api('/stocktakes/' + id, { query: { only, search, page, per_page: 100 } }).then((r) => { setD(r); setError(''); }).catch((e) => setError(e.message)), [id, only, search, page]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);
  const open = d?.status === 'open';
  const count = async (variantId, quantity, mode) => {
    setError(''); setMsg('');
    try { await api(`/stocktakes/${id}/count`, { method: 'POST', body: { mode, items: [{ variant_id: variantId, quantity: Number(quantity) }] } }); load(); } catch (e) { setError(e.message); }
  };
  const scan = (v) => { count(v.id, 1, 'add'); setMsg(`+1 ${vn(v)}`); };
  const apply = async (uncounted) => {
    setBusy(true);
    try { const r = await api(`/stocktakes/${id}/apply`, { method: 'POST', body: { uncounted } }); setConfirm(null); setMsg(`اتعتمد الجرد: ${r.lines_adjusted} صنف اتعدّل (نقص ${r.units_short} قطعة · زيادة ${r.units_over} قطعة).`); load(); }
    catch (e) { setError(e.message); setConfirm(null); } finally { setBusy(false); }
  };
  const cancel = async () => { setBusy(true); try { await api(`/stocktakes/${id}/cancel`, { method: 'POST' }); setConfirm(null); load(); } catch (e) { setError(e.message); setConfirm(null); } finally { setBusy(false); } };
  if (!d) return <div>{error ? <div className="err">{error}</div> : <div className="mut">جاري التحميل...</div>}<button onClick={onBack}>رجوع</button></div>;
  const s = d.summary;
  return (
    <>
      <div className="bar">
        <button onClick={onBack}>→ رجوع</button>
        <h3 style={{ margin: 0 }}>{d.number}</h3><span className={'chip ' + ST[d.status][1]}>{ST[d.status][0]}</span>
        <span className="mut small">{locName(d.location)} · بدأ {dt(d.created_at)}{d.note ? ` · ${d.note}` : ''}</span>
        <span className="grow" />
        {open && can('inventory.adjust') && <button className="primary" onClick={() => setConfirm('apply')}>اعتماد الجرد</button>}
        {open && can('inventory.count') && <button className="danger" onClick={() => setConfirm('cancel')}>إلغاء الجرد</button>}
      </div>
      {error && <div className="err">{error}</div>}
      {msg && <div className="okbox">{msg}</div>}
      <div className="tiles">
        <K label="إجمالي الأصناف" value={s.items} /><K label="اتعدّ" value={s.counted} tone="ok" /><K label="لسه ما اتعدّش" value={s.uncounted} />
        <K label="نقص (قطعة)" value={s.units_short} tone={s.units_short ? 'bad' : undefined} /><K label="زيادة (قطعة)" value={s.units_over} />
        {s.value_short !== undefined && <K label="قيمة النقص" value={money(s.value_short)} tone={Number(s.value_short) ? 'bad' : undefined} />}
      </div>
      {open && can('inventory.count') && <div className="panel"><div className="field" style={{ marginBottom: 0 }}><label>امسح الباركود (كل مسحة = +1 على الكمية المعدودة)</label><VariantPicker onPick={scan} /></div></div>}
      <div className="bar">
        <div className="chips">{[['', 'الكل'], ['uncounted', 'ما اتعدّش'], ['differences', 'فيه فروقات'], ['counted', 'اتعدّ']].map(([k, n]) => <button key={k} className={'cp' + (only === k ? ' on' : '')} onClick={() => { setOnly(k); setPage(1); }}>{n}</button>)}</div>
        <input style={{ maxWidth: 240 }} placeholder="بحث" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
      </div>
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الصنف</th><th>رصيد النظام</th><th>المعدود</th><th>الفرق</th></tr></thead>
          <tbody>
            {d.items.map((i) => (
              <tr key={i.variant.id}>
                <td>{vn(i.variant)}<div className="mut small" dir="ltr" style={{ textAlign: 'start' }}>{i.variant.barcode}</div></td>
                <td>{i.system_quantity}</td>
                <td>{open && can('inventory.count')
                  ? <input type="number" min="0" style={{ width: 90 }} defaultValue={i.counted_quantity ?? ''} key={i.variant.id + ':' + i.counted_quantity} onBlur={(e) => { if (e.target.value !== '' && Number(e.target.value) !== i.counted_quantity) count(i.variant.id, e.target.value, 'set'); }} />
                  : (i.counted_quantity ?? '—')}</td>
                <td>{i.difference == null ? '—' : <b style={{ color: i.difference < 0 ? 'var(--bad)' : i.difference > 0 ? 'var(--ok)' : undefined }}>{i.difference > 0 ? '+' : ''}{i.difference}</b>}</td>
              </tr>
            ))}
            {!d.items.length && <tr><td colSpan={4} className="mut" style={{ textAlign: 'center' }}>مفيش أصناف.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={d.meta} onPage={setPage} />
      {confirm === 'apply' && (
        <Modal title="اعتماد الجرد" onClose={() => setConfirm(null)}>
          <p>هيتم تعديل رصيد المخزون بالفروقات. {s.uncounted > 0 ? `في ${s.uncounted} صنف لسه ما اتعدّش، تحب نعمل فيهم إيه؟` : ''}</p>
          <div className="actions" style={{ flexWrap: 'wrap' }}>
            <button onClick={() => setConfirm(null)}>رجوع</button>
            {s.uncounted > 0 && <button className="danger" disabled={busy} onClick={() => apply('zero')}>اعتبرهم صفر (جرد شامل)</button>}
            <button className="primary" disabled={busy} onClick={() => apply('ignore')}>{s.uncounted > 0 ? 'سيبهم زي ما هم' : 'اعتماد'}</button>
          </div>
        </Modal>
      )}
      {confirm === 'cancel' && <Confirm danger busy={busy} text="إلغاء الجرد من غير ما يتغير أي رصيد؟" confirmLabel="إلغاء الجرد" onNo={() => setConfirm(null)} onYes={cancel} />}
    </>
  );
}

export default function Stocktake() {
  const { can } = useAuth();
  const locs = useLocations();
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState(null);
  const [page, setPage] = useState(1);
  const [st, setSt] = useState('');
  const [nw, setNw] = useState(false);
  const [sel, setSel] = useState(null);
  const [error, setError] = useState('');
  const load = useCallback(() => api('/stocktakes', { query: { status: st, page } }).then((r) => { setRows(r.data); setMeta(r.meta); setError(''); }).catch((e) => setError(e.message)), [st, page]);
  useEffect(() => { if (!sel) load(); }, [load, sel]);
  if (sel) return <Session id={sel} can={can} onBack={() => setSel(null)} />;
  return (
    <>
      <div className="bar">
        <div className="chips">{[['', 'الكل'], ['open', 'مفتوحة'], ['applied', 'معتمدة'], ['cancelled', 'ملغية']].map(([k, n]) => <button key={k} className={'cp' + (st === k ? ' on' : '')} onClick={() => { setSt(k); setPage(1); }}>{n}</button>)}</div>
        <span className="grow" />
        {can('inventory.count') && <button className="primary" onClick={() => setNw(true)}>+ جرد جديد</button>}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الرقم</th><th>المكان</th><th>الحالة</th><th>بدأ</th><th>اعتُمد</th><th /></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}><td><b>{r.number}</b>{r.note && <div className="mut small">{r.note}</div>}</td><td>{locName(r.location)}</td>
                <td><span className={'chip ' + ST[r.status][1]}>{ST[r.status][0]}</span></td><td className="small mut">{dt(r.created_at)}</td><td className="small mut">{dt(r.applied_at)}</td>
                <td><button className="x" onClick={() => setSel(r.id)}>{r.status === 'open' ? 'كمّل العد' : 'عرض'}</button></td></tr>
            ))}
            {!rows.length && <tr><td colSpan={6} className="mut" style={{ textAlign: 'center' }}>مفيش جرد.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={meta} onPage={setPage} />
      {nw && <NewModal locs={locs} onClose={() => setNw(false)} onDone={(r) => { setNw(false); setSel(r.id); }} />}
    </>
  );
}
