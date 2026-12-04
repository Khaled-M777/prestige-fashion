import React, { useCallback, useEffect, useState } from 'react';
import { api, money, getBranch } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm, Pager } from './ui.jsx';
import { vn, dt, parseLoc, useLocations, LocSelect, VariantPicker, Lines, addLine } from './stockui.jsx';
import ReceiveForm from './ReceiveForm.jsx';

const METHODS = [['cash', 'كاش'], ['card', 'كارت'], ['wallet', 'محفظة'], ['transfer', 'تحويل']];
const MLAB = Object.fromEntries(METHODS);
const TYPES = { sale: 'فاتورة', sale_credit: 'بيع آجل', payment: 'دفعة', adjustment: 'تسوية', refund_credit: 'مرتجع (رصيد)', sale_return: 'مرتجع بيع', sale_void: 'إلغاء فاتورة', purchase: 'فاتورة شراء', return: 'مرتجع للمورد', exchange_credit: 'فرق استبدال' };

const K = ({ label, value, tone, sub }) => <div className="panel tile"><div className="mut small">{label}</div><div className="tile-v" style={tone ? { color: `var(--${tone})` } : undefined}>{value}</div>{sub && <div className="mut small">{sub}</div>}</div>;

// ---- نموذج البيانات ----
function Form({ cfg, row, onClose, onSaved }) {
  const { user } = useAuth();
  // فصل الفروع: المالك يحدد المورد تبع أنهي فرع (أو مشترك)
  const pickBranch = !cfg.customer && !!user?.tenant?.branch_isolation && user?.is_owner && (user?.branches?.length || 0) > 1;
  const [scope, setScope] = useState(String(row ? row.branch_scope ?? 0 : getBranch() || 0));
  const [f, setF] = useState({ name: row?.name || '', phone: row?.phone || '', email: row?.email || '', address: row?.address || '', notes: row?.notes || '', credit_limit: row && Number(row.credit_limit) ? row.credit_limit : '', is_active: row ? row.is_active : true });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const save = async () => {
    setBusy(true); setError('');
    const body = { name: f.name.trim(), phone: f.phone.trim() || null, email: f.email.trim() || null, address: f.address.trim() || null, notes: f.notes.trim() || null, is_active: f.is_active };
    if (cfg.customer) body.credit_limit = f.credit_limit === '' ? 0 : Number(f.credit_limit);
    if (pickBranch) body.branch_scope = Number(scope);
    try { await api(row ? `/${cfg.path}/${row.id}` : `/${cfg.path}`, { method: row ? 'PUT' : 'POST', body }); onSaved(); } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title={row ? `تعديل ${cfg.one}` : `${cfg.one} جديد`} onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.name.trim()} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>الاسم *</label><input autoFocus value={f.name} onChange={(e) => set('name', e.target.value)} /></div>
      <div className="g2">
        <div className="field"><label>التليفون</label><input dir="ltr" style={{ textAlign: 'right' }} value={f.phone} onChange={(e) => set('phone', e.target.value)} /></div>
        <div className="field"><label>الإيميل (اختياري)</label><input dir="ltr" style={{ textAlign: 'right' }} value={f.email} onChange={(e) => set('email', e.target.value)} /></div>
      </div>
      <div className="field"><label>العنوان</label><input value={f.address} onChange={(e) => set('address', e.target.value)} /></div>
      {pickBranch && (
        <div className="field"><label>تبع فرع</label>
          <select value={scope} onChange={(e) => setScope(e.target.value)}>
            {user.branches.map((b) => <option key={b.id} value={b.id}>{b.name} بس</option>)}
            <option value="0">كل الفروع (مشترك)</option>
          </select></div>
      )}
      {cfg.customer && <div className="field"><label>حد الائتمان للبيع الآجل (0 = مفيش آجل)</label><input type="number" min="0" dir="ltr" style={{ textAlign: 'right' }} value={f.credit_limit} onChange={(e) => set('credit_limit', e.target.value)} /></div>}
      <div className="field"><label>ملاحظات</label><input value={f.notes} onChange={(e) => set('notes', e.target.value)} /></div>
      <label className="chk"><input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> نشط</label>
    </Modal>
  );
}

// ---- دفعة (تحصيل / سداد) ----
function PayModal({ cfg, p, onClose, onSaved }) {
  const [amount, setAmount] = useState(p.balance);
  const [method, setMethod] = useState('cash');
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const go = async () => {
    setBusy(true); setError('');
    try { await api(`/${cfg.path}/${p.id}/payments`, { method: 'POST', body: { amount: Number(amount), method, note: note.trim() || null } }); onSaved(); } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title={`${cfg.payVerb} ${p.name}`} onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !(Number(amount) > 0)} onClick={go}>{busy ? '...' : cfg.payShort}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="mut" style={{ marginBottom: 8 }}>{cfg.balLabel}: <b>{money(p.balance)}</b></div>
      <div className="g2">
        <div className="field"><label>المبلغ</label><input autoFocus type="number" min="0.01" step="0.01" dir="ltr" style={{ textAlign: 'right' }} value={amount} onChange={(e) => setAmount(e.target.value)} /></div>
        <div className="field"><label>طريقة الدفع</label><select value={method} onChange={(e) => setMethod(e.target.value)}>{METHODS.map(([k, n]) => <option key={k} value={k}>{n}</option>)}</select></div>
      </div>
      <div className="field"><label>ملاحظة</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
      {cfg.customer && method === 'cash' && <div className="hintbox">التحصيل الكاش بيدخل درج وردية الكاشير المفتوحة حالياً.</div>}
    </Modal>
  );
}

function AdjustModal({ p, onClose, onSaved }) {
  const [amount, setAmount] = useState('');
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const go = async () => { try { await api(`/customers/${p.id}/adjust`, { method: 'POST', body: { amount: Number(amount), note: note.trim() } }); onSaved(); } catch (e) { setError(e.message); } };
  return (
    <Modal title={`تسوية رصيد ${p.name}`} onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={!Number(amount) || !note.trim()} onClick={go}>تطبيق</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="mut">الرصيد الحالي: <b>{money(p.balance)}</b></div>
      <div className="field"><label>المبلغ (موجب = يزوّد الدين، سالب = يقلله)</label><input type="number" step="0.01" dir="ltr" style={{ textAlign: 'right' }} value={amount} onChange={(e) => setAmount(e.target.value)} /></div>
      <div className="field"><label>السبب * (بيتسجل في كشف الحساب)</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
    </Modal>
  );
}

// ---- مرتجع لمورد ----
function ReturnModal({ p, locs, onClose, onSaved }) {
  const [loc, setLoc] = useState('');
  const [note, setNote] = useState('');
  const [lines, setLines] = useState([]);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const total = lines.reduce((a, l) => a + Number(l.quantity || 0) * Number(l.unit_cost || 0), 0);
  const go = async () => {
    setBusy(true); setError('');
    try { await api(`/suppliers/${p.id}/returns`, { method: 'POST', body: { location: parseLoc(loc), note: note.trim() || null, items: lines.map((l) => ({ variant_id: l.variant.id, quantity: Number(l.quantity), unit_cost: Number(l.unit_cost) })) } }); onSaved(); } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const ok = loc && lines.length && lines.every((l) => Number(l.quantity) > 0 && l.unit_cost !== '' && l.unit_cost != null);
  return (
    <Modal wide title={`مرتجع بضاعة إلى ${p.name}`} onClose={onClose} actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={!ok || busy} onClick={go}>{busy ? '...' : `تأكيد المرتجع (${money(total)})`}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="hintbox" style={{ marginTop: 0 }}>الكمية بتتخصم من المخزون، وقيمتها بتقلل اللي علينا للمورد.</div>
      <div className="g2">
        <div className="field"><label>من مخزون *</label><LocSelect style={{ width: '100%' }} locs={locs} value={loc} onChange={setLoc} /></div>
        <div className="field"><label>ملاحظة</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
      </div>
      <div className="field"><label>الأصناف</label><VariantPicker onPick={addLine(setLines)} /></div>
      <Lines lines={lines} setLines={setLines} cost />
    </Modal>
  );
}

// ---- صفحة التفاصيل + كشف الحساب ----
function Detail({ cfg, id, can, locs, onBack, onChanged }) {
  const [d, setD] = useState(null);
  const [info, setInfo] = useState(null);
  const [led, setLed] = useState(null);
  const [page, setPage] = useState(1);
  const [modal, setModal] = useState('');
  const [error, setError] = useState('');
  const load = useCallback(() => {
    api(`/${cfg.path}/${id}/ledger`, { query: { page, per_page: 30 } }).then((r) => { setLed(r); setD(r[cfg.one === 'عميل' ? 'customer' : 'supplier']); setError(''); }).catch((e) => setError(e.message));
    if (cfg.customer) api(`/customers/${id}`).then(setInfo).catch(() => {});
  }, [cfg, id, page]);
  useEffect(() => { load(); }, [load]);
  const done = () => { setModal(''); load(); onChanged(); };
  if (!d) return <div>{error ? <div className="err">{error}</div> : <div className="mut">جاري التحميل...</div>}<button onClick={onBack}>رجوع</button></div>;
  const bal = Number(d.balance);
  return (
    <>
      <div className="bar">
        <button onClick={onBack}>→ رجوع</button>
        <h3 style={{ margin: 0 }}>{d.name}</h3>{!d.is_active && <span className="chip danger">موقوف</span>}
        <span className="mut small" dir="ltr">{d.phone}</span>
        <span className="grow" />
        {cfg.customer ? <>
          {can('customers.collect') && bal > 0 && <button className="primary" onClick={() => setModal('pay')}>تحصيل</button>}
          {can('customers.manage') && <button onClick={() => setModal('adjust')}>تسوية رصيد</button>}
        </> : <>
          {can('suppliers.manage') && <button className="primary" onClick={() => setModal('buy')}>+ فاتورة شراء</button>}
          {can('suppliers.pay') && bal > 0 && <button onClick={() => setModal('pay')}>سداد</button>}
          {can('suppliers.manage') && <button onClick={() => setModal('return')}>مرتجع لمورد</button>}
        </>}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="tiles">
        <K label={cfg.balLabel} value={money(bal)} tone={bal > 0 ? 'bad' : bal < 0 ? 'ok' : undefined} sub={bal < 0 ? 'رصيد دائن (ليه فلوس)' : undefined} />
        {cfg.customer && <K label="حد الائتمان" value={money(d.credit_limit)} />}
        {info && <K label="عدد الفواتير" value={info.invoices} />}
        {info && <K label="إجمالي مشترياته" value={money(info.total_spent)} />}
      </div>
      {(d.address || d.email || d.notes) && <div className="hintbox" style={{ marginTop: 0 }}>{[d.address, d.email, d.notes].filter(Boolean).join(' · ')}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <h3 style={{ marginTop: 0 }}>كشف الحساب</h3>
        <table>
          <thead><tr><th>التاريخ</th><th>النوع</th><th>المبلغ</th><th>الرصيد بعده</th><th>الدفع</th><th>بواسطة</th><th>ملاحظة</th></tr></thead>
          <tbody>
            {led.data.map((t) => (
              <tr key={t.id}><td className="small mut">{dt(t.created_at)}</td><td><span className="chip">{TYPES[t.type] || t.type}</span></td>
                <td><b dir="ltr" style={{ color: Number(t.amount) > 0 ? 'var(--bad)' : 'var(--ok)' }}>{Number(t.amount) > 0 ? '+' : ''}{money(t.amount)}</b></td>
                <td>{money(t.balance_after)}</td><td className="small">{MLAB[t.method] || ''}</td><td className="small">{t.user || '—'}</td><td className="small mut">{t.note || ''}</td></tr>
            ))}
            {!led.data.length && <tr><td colSpan={7} className="mut" style={{ textAlign: 'center' }}>مفيش حركات.</td></tr>}
          </tbody>
        </table>
        <div className="mut small" style={{ marginTop: 6 }}>الأحمر = بيزوّد {cfg.customer ? 'مديونية العميل' : 'اللي علينا'} · الأخضر = بيقلله</div>
      </div>
      <Pager meta={led.meta} onPage={setPage} />
      {info?.recent_sales?.length > 0 && (
        <div className="panel"><h3 style={{ marginTop: 0 }}>آخر فواتيره</h3>
          <table><tbody>{info.recent_sales.map((s) => <tr key={s.id}><td><b>{s.number}</b></td><td className="small mut">{dt(s.created_at)}</td><td>{money(s.total)}</td><td>{s.status === 'voided' ? <span className="chip danger">ملغاة</span> : <span className="chip">تمت</span>}</td></tr>)}</tbody></table>
        </div>
      )}
      {modal === 'pay' && <PayModal cfg={cfg} p={d} onClose={() => setModal('')} onSaved={done} />}
      {modal === 'adjust' && <AdjustModal p={d} onClose={() => setModal('')} onSaved={done} />}
      {modal === 'return' && <ReturnModal p={d} locs={locs} onClose={() => setModal('')} onSaved={done} />}
      {modal === 'buy' && <Modal wide title={`فاتورة شراء من ${d.name}`} onClose={() => setModal('')}><ReceiveForm locs={locs} supplier={d} onDone={() => load()} /></Modal>}
    </>
  );
}

function Page({ cfg }) {
  const { can } = useAuth();
  const locs = useLocations();
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState(null);
  const [page, setPage] = useState(1);
  const [s, setS] = useState('');
  const [only, setOnly] = useState(false);
  const [form, setForm] = useState(null);
  const [del, setDel] = useState(null);
  const [sel, setSel] = useState(null);
  const [pay, setPay] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const load = useCallback(() => api('/' + cfg.path, { query: { search: s, page, per_page: 30, [cfg.onlyKey]: only ? 1 : '' } }).then((r) => { setRows(r.data); setMeta(r.meta); setError(''); }).catch((e) => setError(e.message)), [cfg, s, page, only]);
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  const remove = async () => { setBusy(true); try { await api(`/${cfg.path}/${del.id}`, { method: 'DELETE' }); setDel(null); load(); } catch (e) { setError(e.message); setDel(null); } finally { setBusy(false); } };
  const payOk = cfg.customer ? can('customers.collect') : can('suppliers.pay');
  const manage = can(cfg.manage);
  if (sel) return <div className="page"><Detail cfg={cfg} id={sel} can={can} locs={locs} onBack={() => { setSel(null); load(); }} onChanged={() => {}} /></div>;
  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>{cfg.title}</h2><span className="grow" />
        {manage && <button className="primary" onClick={() => setForm({ row: null })}>+ {cfg.one} جديد</button>}
      </div>
      <div className="panel bar">
        <input style={{ maxWidth: 280 }} placeholder="بحث بالاسم أو التليفون" value={s} onChange={(e) => { setS(e.target.value); setPage(1); }} />
        <label className="chk"><input type="checkbox" checked={only} onChange={(e) => { setOnly(e.target.checked); setPage(1); }} /> {cfg.onlyLabel}</label>
        <span className="grow" />
        {meta && <div style={{ textAlign: 'end' }}><div className="mut small">{cfg.totalLabel}</div><b style={{ fontSize: 20, color: Number(meta[cfg.totalKey]) > 0 ? 'var(--bad)' : undefined }}>{money(meta[cfg.totalKey])}</b></div>}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الاسم</th><th>التليفون</th>{cfg.customer && <th>حد الائتمان</th>}<th>{cfg.balLabel}</th><th /></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} style={!r.is_active ? { opacity: 0.6 } : undefined}>
                <td><b>{r.name}</b>{!r.is_active && <span className="chip danger" style={{ marginInlineStart: 6 }}>موقوف</span>}{r.notes && <div className="mut small">{r.notes}</div>}</td>
                <td dir="ltr" style={{ textAlign: 'start' }} className="small">{r.phone || '—'}</td>
                {cfg.customer && <td className="small">{Number(r.credit_limit) ? money(r.credit_limit) : '—'}</td>}
                <td><b style={{ color: Number(r.balance) > 0 ? 'var(--bad)' : Number(r.balance) < 0 ? 'var(--ok)' : undefined }}>{money(r.balance)}</b></td>
                <td style={{ whiteSpace: 'nowrap' }}>
                  <button className="x" onClick={() => setSel(r.id)}>كشف الحساب</button>
                  {payOk && Number(r.balance) > 0 && <button className="x" onClick={() => setPay(r)}>{cfg.payShort}</button>}
                  {manage && <button className="x" onClick={() => setForm({ row: r })}>تعديل</button>}
                  {manage && <button className="x danger" onClick={() => setDel(r)}>حذف</button>}
                </td>
              </tr>
            ))}
            {!rows.length && <tr><td colSpan={5} className="mut" style={{ textAlign: 'center' }}>مفيش نتائج.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={meta} onPage={setPage} />
      {form && <Form cfg={cfg} row={form.row} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} />}
      {pay && <PayModal cfg={cfg} p={pay} onClose={() => setPay(null)} onSaved={() => { setPay(null); load(); }} />}
      {del && <Confirm danger busy={busy} text={`حذف ${cfg.one} «${del.name}»؟ (مش هيتحذف لو له رصيد.)`} confirmLabel="حذف" onNo={() => setDel(null)} onYes={remove} />}
    </div>
  );
}

const CUST = { customer: true, path: 'customers', one: 'عميل', title: 'العملاء', manage: 'customers.manage', onlyKey: 'has_debt', onlyLabel: 'المدينين فقط', totalLabel: 'إجمالي المديونيات', totalKey: 'total_debt', balLabel: 'المديونية', payVerb: 'تحصيل من', payShort: 'تحصيل' };
const SUPP = { customer: false, path: 'suppliers', one: 'مورد', title: 'الموردين', manage: 'suppliers.manage', onlyKey: 'has_balance', onlyLabel: 'اللي ليهم مستحقات فقط', totalLabel: 'إجمالي المستحق للموردين', totalKey: 'total_owed', balLabel: 'المستحق للمورد', payVerb: 'سداد إلى', payShort: 'سداد' };
export const Customers = () => <Page cfg={CUST} />;
export const Suppliers = () => <Page cfg={SUPP} />;
