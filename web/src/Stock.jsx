import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Pager } from './ui.jsx';
import Transfers from './Transfers.jsx';
import Stocktake from './Stocktake.jsx';
import ReceiveForm from './ReceiveForm.jsx';
import { vn, dt, locKey, parseLoc, locName, useLocations, LocSelect, VariantPicker, Lines, addLine } from './stockui.jsx';

const REASONS = [['damaged', 'تالف'], ['lost', 'فقد / سرقة'], ['found', 'لقيته زيادة'], ['count', 'تصحيح جرد'], ['other', 'سبب آخر']];
const MV = { receipt: 'استلام بضاعة', adjustment: 'تسوية', sale: 'بيع', sale_return: 'مرتجع بيع', sale_void: 'إلغاء فاتورة', transfer_out: 'تحويل خارج', transfer_in: 'تحويل داخل', transfer: 'تحويل', transfer_cancel: 'إلغاء تحويل', stocktake: 'جرد', import: 'استيراد', supplier_return: 'مرتجع لمورد', defect: 'ديفوه (بايظ)', defect_restock: 'ديفوه رجع للرف', exchange_in: 'استبدال (رجعت)', exchange_out: 'استبدال (خرجت)' };

function Adjust({ row, onClose, onDone }) {
  const [mode, setMode] = useState('set');
  const [qty, setQty] = useState('');
  const [reason, setReason] = useState('count');
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true); setError('');
    try { await api('/inventory/adjust', { method: 'POST', body: { location: { type: row.location.type, id: row.location.id }, variant_id: row.variant.id, mode, quantity: Number(qty), reason, note: note.trim() || null } }); onDone(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const after = mode === 'set' ? Number(qty) : row.quantity + Number(qty);
  return (
    <Modal title="تسوية رصيد" onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || qty === '' || Number.isNaN(Number(qty))} onClick={go}>{busy ? '...' : 'تطبيق'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div><b>{vn(row.variant)}</b><div className="mut small">{locName(row.location)} · الرصيد الحالي: <b>{row.quantity}</b></div></div>
      <div className="chips" style={{ margin: '10px 0' }}>
        <button className={'cp' + (mode === 'set' ? ' on' : '')} onClick={() => setMode('set')}>ضبط الرصيد على رقم</button>
        <button className={'cp' + (mode === 'change' ? ' on' : '')} onClick={() => setMode('change')}>زيادة / نقص</button>
      </div>
      <div className="g2">
        <div className="field"><label>{mode === 'set' ? 'الرصيد الصحيح' : 'الكمية (سالب = نقص)'}</label><input type="number" value={qty} onChange={(e) => setQty(e.target.value)} dir="ltr" style={{ textAlign: 'right' }} /></div>
        <div className="field"><label>السبب</label><select value={reason} onChange={(e) => setReason(e.target.value)}>{REASONS.map(([k, n]) => <option key={k} value={k}>{n}</option>)}</select></div>
      </div>
      <div className="field"><label>ملاحظة</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
      {qty !== '' && !Number.isNaN(after) && <div className="hintbox">الرصيد بعد التسوية: <b>{after}</b></div>}
    </Modal>
  );
}

/** ملخص المخزون: عدد القطع، وقيمة البضاعة بالتكلفة وبسعر البيع والمكسب (لمن يشوف الأرقام المالية) */
function StockSummary({ loc, s }) {
  const [d, setD] = useState(null);
  const [open, setOpen] = useState(false);
  useEffect(() => {
    const l = loc ? parseLoc(loc) : {};
    const t = setTimeout(() => api('/inventory/summary', { query: { search: s, location_type: l.type, location_id: l.id } }).then(setD).catch(() => setD(null)), 300);
    return () => clearTimeout(t);
  }, [loc, s]);
  if (!d) return null;
  const t = d.total;
  return (
    <div className="panel" style={{ marginBottom: 12 }}>
      <div className="tiles" style={{ margin: 0 }}>
        <div className="tile"><div className="mut small">عدد القطع</div><div className="tile-v">{t.units.toLocaleString('en-US')}</div><div className="mut small">{t.variants} صنف (مقاس/لون)</div></div>
        {d.financial && <>
          <div className="tile"><div className="mut small">قيمة البضاعة بالتكلفة</div><div className="tile-v">{money(t.cost_value)}</div><div className="mut small">اتشترت بكام</div></div>
          <div className="tile"><div className="mut small">قيمتها بسعر البيع</div><div className="tile-v">{money(t.retail_value)}</div><div className="mut small">هتتباع بكام</div></div>
          <div className="tile"><div className="mut small">المكسب المتوقع</div><div className="tile-v" style={{ color: 'var(--ok)' }}>{money(t.profit)}</div><div className="mut small">هامش {t.margin}% · قبل الخصومات</div></div>
        </>}
      </div>
      {d.locations.length > 1 && (
        <>
          <button className="linkbtn" style={{ marginTop: 10 }} onClick={() => setOpen(!open)}>{open ? 'إخفاء التفاصيل لكل مكان' : 'التفاصيل لكل فرع ومخزن'}</button>
          {open && (
            <div style={{ overflowX: 'auto', marginTop: 8 }}>
              <table>
                <thead><tr><th>المكان</th><th>القطع</th><th>الأصناف</th>{d.financial && <><th>بالتكلفة</th><th>بسعر البيع</th><th>المكسب</th></>}</tr></thead>
                <tbody>{d.locations.map((x, i) => (
                  <tr key={i}><td>{locName(x.location)}</td><td><b>{x.units}</b></td><td>{x.variants}</td>
                    {d.financial && <><td>{money(x.cost_value)}</td><td>{money(x.retail_value)}</td><td style={{ color: 'var(--ok)' }}>{money(x.profit)}</td></>}</tr>
                ))}</tbody>
              </table>
            </div>
          )}
        </>
      )}
      {d.financial && Number(t.cost_value) === 0 && t.units > 0 && <div className="hintbox" style={{ marginTop: 10 }}>قيمة التكلفة صفر: اكتب <b>سعر التكلفة</b> للمنتجات عشان المكسب يتحسب صح.</div>}
    </div>
  );
}

function Balances({ locs }) {
  const { can } = useAuth();
  const [loc, setLoc] = useState('');
  const [s, setS] = useState('');
  const [low, setLow] = useState(false);
  const [page, setPage] = useState(1);
  const [d, setD] = useState(null);
  const [adj, setAdj] = useState(null);
  const [error, setError] = useState('');
  const load = useCallback(() => {
    const l = loc ? parseLoc(loc) : {};
    api('/inventory', { query: { search: s, per_page: 50, page, include_zero: 1, location_type: l.type, location_id: l.id, max_quantity: low ? 3 : '' } })
      .then((r) => { setD(r); setError(''); }).catch((e) => setError(e.message));
  }, [loc, s, low, page]);
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  return (
    <>
      <div className="bar">
        <LocSelect locs={locs} all="كل الأماكن" value={loc} onChange={(v) => { setLoc(v); setPage(1); }} />
        <input style={{ maxWidth: 300 }} placeholder="ابحث بالاسم أو الباركود أو الكود" value={s} onChange={(e) => { setS(e.target.value); setPage(1); }} />
        <label className="chk"><input type="checkbox" checked={low} onChange={(e) => { setLow(e.target.checked); setPage(1); }} /> الناقص فقط (٣ أو أقل)</label>
      </div>
      {error && <div className="err">{error}</div>}
      <StockSummary loc={loc} s={s} />
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الصنف</th><th>الباركود</th><th>المكان</th><th>الكمية</th>{can('inventory.adjust') && <th />}</tr></thead>
          <tbody>
            {(d?.data || []).map((r, i) => (
              <tr key={i}>
                <td>{vn(r.variant)}</td><td dir="ltr" style={{ textAlign: 'start' }} className="small">{r.variant.barcode}</td><td>{locName(r.location)}</td>
                <td><b style={{ color: r.quantity <= 0 ? 'var(--bad)' : r.quantity <= 3 ? 'var(--acc)' : undefined }}>{r.quantity}</b></td>
                {can('inventory.adjust') && <td><button className="x" onClick={() => setAdj(r)}>تسوية</button></td>}
              </tr>
            ))}
            {d && !d.data.length && <tr><td colSpan={5} className="mut" style={{ textAlign: 'center' }}>مفيش نتائج.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={d?.meta} onPage={setPage} />
      {adj && <Adjust row={adj} onClose={() => setAdj(null)} onDone={() => { setAdj(null); load(); }} />}
    </>
  );
}

function Movements({ locs }) {
  const [loc, setLoc] = useState('');
  const [type, setType] = useState('');
  const [page, setPage] = useState(1);
  const [d, setD] = useState(null);
  const [error, setError] = useState('');
  useEffect(() => {
    const l = loc ? parseLoc(loc) : {};
    api('/inventory/movements', { query: { type, location_type: l.type, location_id: l.id, per_page: 50, page } }).then((r) => { setD(r); setError(''); }).catch((e) => setError(e.message));
  }, [loc, type, page]);
  return (
    <>
      <div className="bar">
        <LocSelect locs={locs} all="كل الأماكن" value={loc} onChange={(v) => { setLoc(v); setPage(1); }} />
        <select style={{ width: 'auto' }} value={type} onChange={(e) => { setType(e.target.value); setPage(1); }}><option value="">كل الأنواع</option>{Object.entries(MV).map(([k, n]) => <option key={k} value={k}>{n}</option>)}</select>
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الوقت</th><th>الصنف</th><th>المكان</th><th>النوع</th><th>التغيير</th><th>الرصيد بعد</th><th>بواسطة</th><th>ملاحظة</th></tr></thead>
          <tbody>
            {(d?.data || []).map((m) => (
              <tr key={m.id}><td className="small mut">{dt(m.created_at)}</td><td>{vn(m.variant)}</td><td className="small">{locName(m.location)}</td><td><span className="chip">{MV[m.type] || m.type}</span></td>
                <td><b style={{ color: m.quantity_change < 0 ? 'var(--bad)' : 'var(--ok)' }} dir="ltr">{m.quantity_change > 0 ? '+' : ''}{m.quantity_change}</b></td><td>{m.quantity_after}</td><td className="small">{m.user || '—'}</td><td className="small mut">{m.note || ''}</td></tr>
            ))}
            {d && !d.data.length && <tr><td colSpan={8} className="mut" style={{ textAlign: 'center' }}>مفيش حركات.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={d?.meta} onPage={setPage} />
    </>
  );
}

const DSTATUS = { pending: ['مستني قرار', 'warn'], sent: ['اترجع للمصنع', ''], scrapped: ['اتعدم', 'danger'], restocked: ['رجع للرف', 'ok'] };

/** الديفوهات: قطع بايظة اتشالت من الرف لحد ما ترجع للمصنع أو تتعدم أو تتصلح */
function Defects({ locs }) {
  const { can } = useAuth();
  const manage = can('inventory.adjust');
  const [status, setStatus] = useState('pending');
  const [page, setPage] = useState(1);
  const [d, setD] = useState(null);
  const [sel, setSel] = useState([]);
  const [modal, setModal] = useState(null); // 'new' | 'send' | {act, row}
  const [error, setError] = useState('');
  const load = useCallback(() => {
    api('/defects', { query: { status, page } }).then((r) => { setD(r); setError(''); }).catch((e) => setError(e.message));
  }, [status, page]);
  useEffect(() => { load(); }, [load]);
  const done = () => { setModal(null); setSel([]); load(); };
  const toggle = (id) => setSel((x) => (x.includes(id) ? x.filter((y) => y !== id) : [...x, id]));
  const sm = d?.summary;
  return (
    <>
      <div className="bar">
        <div className="chips">{[['pending', 'مستنية قرار'], ['sent', 'اترجعت للمصنع'], ['scrapped', 'اتعدمت'], ['restocked', 'رجعت للرف'], ['', 'الكل']].map(([k, n]) => <button key={k} className={'cp' + (status === k ? ' on' : '')} onClick={() => { setStatus(k); setPage(1); setSel([]); }}>{n}</button>)}</div>
        <span className="grow" />
        {manage && sel.length > 0 && <button className="primary" onClick={() => setModal('send')}>إرجاع {sel.length} للمصنع</button>}
        {manage && <button className={sel.length ? '' : 'primary'} onClick={() => setModal('new')}>+ تسجيل ديفوه</button>}
      </div>
      {sm && sm.pending_units > 0 && (
        <div className="hintbox" style={{ marginBottom: 10 }}>مستني قرار: <b>{sm.pending_units}</b> قطعة{sm.pending_cost != null && <> بتكلفة <b>{money(sm.pending_cost)}</b></>}. اختار القطع وارجعها للمصنع، أو قرر لكل واحدة (اتعدمت أو اتصلحت).</div>
      )}
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr>{manage && status === 'pending' && <th style={{ width: 36 }} />}<th>الرقم</th><th>الصنف</th><th>الكمية</th><th>المكان</th><th>جاي منين</th><th>الحالة</th><th>ملاحظة</th>{manage && <th />}</tr></thead>
          <tbody>
            {(d?.data || []).map((x) => (
              <tr key={x.id}>
                {manage && status === 'pending' && <td>{x.status === 'pending' && <input type="checkbox" checked={sel.includes(x.id)} onChange={() => toggle(x.id)} aria-label={'اختيار ' + x.number} />}</td>}
                <td className="small">{x.number}<div className="mut small">{dt(x.created_at)}</div></td>
                <td>{vn(x.variant)}</td>
                <td><b>{x.quantity}</b>{x.unit_cost != null && <div className="mut small">{money(Number(x.unit_cost) * x.quantity)}</div>}</td>
                <td>{locName(x.location)}</td>
                <td className="small">{x.source === 'return' ? 'مرتجع عميل' : 'من الرف'}</td>
                <td><span className={'chip ' + (DSTATUS[x.status]?.[1] || '')}>{DSTATUS[x.status]?.[0]}</span>{x.supplier && <div className="mut small">{x.supplier.name}{x.supplier_credited ? ' · اتخصم من حسابه' : ''}</div>}</td>
                <td className="small mut">{x.note || '—'}{x.resolve_note && <div>{x.resolve_note}</div>}</td>
                {manage && <td style={{ whiteSpace: 'nowrap' }}>{x.status === 'pending' && <>
                  <button className="x" onClick={() => setModal({ act: 'restock', row: x })}>اتصلح</button>
                  <button className="x danger" onClick={() => setModal({ act: 'scrap', row: x })}>إعدام</button>
                </>}</td>}
              </tr>
            ))}
            {d && !d.data.length && <tr><td colSpan={9} className="empty">{status === 'pending' ? 'مفيش ديفوهات مستنية. لما قطعة تبوظ، سجّلها من "+ تسجيل ديفوه" أو من مرتجع الفاتورة.' : 'مفيش حاجة هنا.'}</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={d?.meta} onPage={setPage} />
      {modal === 'new' && <NewDefect locs={locs} onClose={() => setModal(null)} onDone={done} />}
      {modal === 'send' && <SendDefects ids={sel} onClose={() => setModal(null)} onDone={done} />}
      {modal?.act && <ResolveDefect act={modal.act} row={modal.row} onClose={() => setModal(null)} onDone={done} />}
    </>
  );
}

function NewDefect({ locs, onClose, onDone }) {
  const [loc, setLoc] = useState(locs.length === 1 ? locKey(locs[0]) : '');
  const [lines, setLines] = useState([]);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true); setError('');
    try {
      await api('/defects', { method: 'POST', body: { location: parseLoc(loc), note: note.trim() || null, items: lines.map((l) => ({ variant_id: l.variant.id, quantity: Number(l.quantity) })) } });
      onDone();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title="تسجيل ديفوه" wide onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !loc || !lines.length} onClick={go}>{busy ? '...' : 'تسجيل وشيل من الرصيد'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>القطع دي موجودة فين؟</label><LocSelect locs={locs} value={loc} onChange={setLoc} /></div>
      <div className="field"><label>القطع البايظة</label><VariantPicker onPick={addLine(setLines)} /></div>
      <Lines lines={lines} setLines={setLines} />
      <div className="field"><label>العيب (اختياري)</label><input value={note} onChange={(e) => setNote(e.target.value)} placeholder="مثلاً: خياطة مفكوكة، بقعة، سوستة بايظة" /></div>
      <div className="hintbox">القطع هتتشال من رصيد المكان ومش هتظهر للبيع، وهتفضل في الديفوهات لحد ما تقرر: ترجع للمصنع، أو تتعدم، أو تتصلح وترجع للرف.</div>
    </Modal>
  );
}

function SendDefects({ ids, onClose, onDone }) {
  const { can } = useAuth();
  const [sups, setSups] = useState([]);
  const [sup, setSup] = useState('');
  const [credit, setCredit] = useState(true);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const canCredit = can('suppliers.manage');
  useEffect(() => { api('/suppliers', { query: { per_page: 100 } }).then((r) => setSups(r.data || r)).catch(() => setSups([])); }, []);
  const go = async () => {
    setBusy(true); setError('');
    try { await api('/defects/send', { method: 'POST', body: { ids, supplier_id: Number(sup), credit_supplier: canCredit && credit, note: note.trim() || null } }); onDone(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title={`إرجاع ${ids.length} ديفوه للمصنع`} onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !sup} onClick={go}>{busy ? '...' : 'تأكيد الإرجاع'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>المصنع / المورد</label>
        <select value={sup} onChange={(e) => setSup(e.target.value)}><option value="">اختار...</option>{sups.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select>
        {!sups.length && <div className="mut small" style={{ marginTop: 6 }}>مفيش موردين. ضيف المصنع من صفحة الموردين الأول.</div>}
      </div>
      {canCredit && <label className="chk"><input type="checkbox" checked={credit} onChange={(e) => setCredit(e.target.checked)} /> اخصم تمنهم (بالتكلفة) من حساب المورد</label>}
      <div className="field" style={{ marginTop: 10 }}><label>ملاحظة (اختياري)</label><input value={note} onChange={(e) => setNote(e.target.value)} placeholder="مثلاً: اتسلمت للمندوب" /></div>
    </Modal>
  );
}

function ResolveDefect({ act, row, onClose, onDone }) {
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true); setError('');
    try { await api(`/defects/${row.id}/${act}`, { method: 'POST', body: { note: note.trim() || null } }); onDone(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title={act === 'restock' ? 'القطعة اتصلحت' : 'إعدام القطعة'} onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className={act === 'scrap' ? 'danger' : 'primary'} disabled={busy} onClick={go}>{busy ? '...' : act === 'restock' ? 'رجّعها للرف' : 'إعدام'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div><b>{vn(row.variant)}</b> × {row.quantity}<div className="mut small">{locName(row.location)} · {row.number}</div></div>
      <div className="hintbox" style={{ margin: '10px 0' }}>{act === 'restock' ? 'الكمية هترجع لرصيد نفس المكان وتتباع عادي.' : 'القطعة هتتقفل كخسارة ومش هترجع للرصيد.'}</div>
      <div className="field"><label>ملاحظة (اختياري)</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
    </Modal>
  );
}

export default function Stock() {
  const { can, has } = useAuth();
  const locs = useLocations();
  // التحويلات محتاجة أكتر من مكان (فروع متعددة أو مخازن)، والجرد ميزة لوحدها
  const transfersOk = has('transfers') && (has('multi_branch') || has('warehouses'));
  const tabs = [['bal', 'الأرصدة', true], ['transfers', 'التحويلات', transfersOk], ['receive', 'استلام / مشتريات', can('inventory.receive')], ['count', 'الجرد', has('stocktake')], ['defects', 'الديفوهات', true], ['mv', 'سجل الحركات', true]].filter((t) => t[2]);
  const [tab, setTab] = useState('bal');
  return (
    <div className="page">
      <h2>المخزون</h2>
      <div className="chips" style={{ marginBottom: 12 }}>{tabs.map(([k, n]) => <button key={k} className={'cp' + (tab === k ? ' on' : '')} onClick={() => setTab(k)}>{n}</button>)}</div>
      {tab === 'bal' && <Balances locs={locs} />}
      {tab === 'transfers' && <Transfers />}
      {tab === 'receive' && <ReceiveForm locs={locs} />}
      {tab === 'count' && <Stocktake />}
      {tab === 'defects' && <Defects locs={locs} />}
      {tab === 'mv' && <Movements locs={locs} />}
    </div>
  );
}
