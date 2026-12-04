import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm, Pager } from './ui.jsx';

const METHODS = { cash: 'كاش', card: 'كارت', wallet: 'محفظة', transfer: 'تحويل' };
const today = () => new Date().toLocaleDateString('en-CA');

function CategoriesModal({ cats, onClose, onChanged }) {
  const [name, setName] = useState('');
  const [edit, setEdit] = useState(null);
  const [error, setError] = useState('');
  const run = async (fn) => { setError(''); try { await fn(); onChanged(); } catch (e) { setError(e.message); } };
  return (
    <Modal title="تصنيفات المصروفات" onClose={onClose}>
      {error && <div className="err">{error}</div>}
      <div className="bar">
        <input style={{ flex: 1 }} placeholder="تصنيف جديد (إيجار، كهرباء، مرتبات...)" value={name} onChange={(e) => setName(e.target.value)} />
        <button className="primary" disabled={!name.trim()} onClick={() => run(async () => { await api('/expense-categories', { method: 'POST', body: { name: name.trim() } }); setName(''); })}>إضافة</button>
      </div>
      <table>
        <tbody>
          {cats.map((c) => (
            <tr key={c.id}>
              <td>{edit?.id === c.id ? <input value={edit.name} onChange={(e) => setEdit({ ...edit, name: e.target.value })} /> : c.name}</td>
              <td style={{ whiteSpace: 'nowrap', textAlign: 'end' }}>
                {edit?.id === c.id ? (
                  <><button className="x" onClick={() => run(async () => { await api(`/expense-categories/${c.id}`, { method: 'PUT', body: { name: edit.name.trim() } }); setEdit(null); })}>حفظ</button><button className="x" onClick={() => setEdit(null)}>إلغاء</button></>
                ) : (
                  <><button className="x" onClick={() => setEdit({ id: c.id, name: c.name })}>تعديل</button><button className="x danger" onClick={() => run(() => api(`/expense-categories/${c.id}`, { method: 'DELETE' }))}>حذف</button></>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      {!cats.length && <div className="mut small">لسه مفيش تصنيفات.</div>}
    </Modal>
  );
}

function Form({ row, cats, branches, canAll, hasShift, shiftBranch, onClose, onSaved, onManageCats }) {
  const isNew = !row;
  const [f, setF] = useState(row
    ? { category_id: row.category?.id || '', spent_on: row.spent_on, description: row.description || '', reference: row.reference || '' }
    : { category_id: '', branch_id: shiftBranch || branches[0]?.id || '', amount: '', method: 'cash', from_drawer: false, spent_on: today(), description: '', reference: '' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const drawerOk = f.method === 'cash' && f.branch_id && hasShift && Number(f.branch_id) === Number(shiftBranch);
  const save = async () => {
    setBusy(true); setError('');
    const body = isNew
      ? { category_id: Number(f.category_id), branch_id: f.branch_id ? Number(f.branch_id) : null, amount: Number(f.amount), method: f.method, from_drawer: !!f.from_drawer && drawerOk, spent_on: f.spent_on, description: f.description.trim() || null, reference: f.reference.trim() || null }
      : { category_id: Number(f.category_id), spent_on: f.spent_on, description: f.description.trim() || null, reference: f.reference.trim() || null };
    try { await api(isNew ? '/expenses' : `/expenses/${row.id}`, { method: isNew ? 'POST' : 'PUT', body }); onSaved(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const valid = f.category_id && (!isNew || Number(f.amount) > 0);
  return (
    <Modal title={isNew ? 'مصروف جديد' : 'تعديل مصروف'} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !valid} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      {!isNew && <div className="hintbox">المبلغ والفرع مابيتعدلوش. لو غلط، احذف المصروف وسجّله من جديد.</div>}
      <div className="field">
        <label>التصنيف *</label>
        <div className="bar">
          <select style={{ flex: 1 }} value={f.category_id} onChange={(e) => set('category_id', e.target.value)}>
            <option value="">اختار...</option>
            {cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
          <button type="button" className="x" onClick={onManageCats}>إدارة التصنيفات</button>
        </div>
      </div>
      {isNew && (
        <>
          <div className="g2">
            <div className="field"><label>المبلغ *</label><input type="number" min="0" step="0.01" inputMode="decimal" dir="ltr" style={{ textAlign: 'right' }} value={f.amount} onChange={(e) => set('amount', e.target.value)} /></div>
            <div className="field"><label>طريقة الدفع</label>
              <select value={f.method} onChange={(e) => set('method', e.target.value)}>{Object.entries(METHODS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select>
            </div>
          </div>
          <div className="field"><label>الفرع</label>
            <select value={f.branch_id} onChange={(e) => set('branch_id', e.target.value)}>
              {canAll && <option value="">مصروف عام (مش على فرع)</option>}
              {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
          <label className={'chk' + (drawerOk ? '' : ' dis')}>
            <input type="checkbox" disabled={!drawerOk} checked={!!f.from_drawer && drawerOk} onChange={(e) => set('from_drawer', e.target.checked)} />
            اتدفع من درج الكاشير (بيتخصم من نقدية الوردية)
          </label>
          {!drawerOk && <div className="mut small" style={{ marginBottom: 8 }}>الدفع من الدرج محتاج: كاش + وردية مفتوحة في نفس الفرع.</div>}
        </>
      )}
      <div className="g2">
        <div className="field"><label>التاريخ</label><input type="date" value={f.spent_on} onChange={(e) => set('spent_on', e.target.value)} /></div>
        <div className="field"><label>رقم المرجع / الإيصال</label><input value={f.reference} onChange={(e) => set('reference', e.target.value)} /></div>
      </div>
      <div className="field"><label>الوصف</label><input value={f.description} onChange={(e) => set('description', e.target.value)} /></div>
    </Modal>
  );
}

export default function Expenses({ shift }) {
  const { user, can } = useAuth();
  const manage = can('expenses.manage');
  const canAll = user.is_owner || can('sales.view_all_branches');
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState(null);
  const [page, setPage] = useState(1);
  const [cats, setCats] = useState([]);
  const [branches, setBranches] = useState([]);
  const [flt, setFlt] = useState({ from: '', to: '', branch_id: '', category_id: '' });
  const [form, setForm] = useState(null);
  const [catsOpen, setCatsOpen] = useState(false);
  const [del, setDel] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const loadCats = useCallback(() => api('/expense-categories').then(setCats).catch(() => {}), []);
  const load = useCallback(() => {
    const query = { page }; Object.entries(flt).forEach(([k, v]) => { if (v) query[k] = v; });
    return api('/expenses', { query }).then((r) => { setRows(r.data); setMeta(r.meta); setError(''); }).catch((e) => setError(e.message));
  }, [page, flt]);
  useEffect(() => { load(); }, [load]);
  useEffect(() => { loadCats(); api('/branches').then(setBranches).catch(() => setBranches(user.branches || [])); }, [loadCats, user.branches]);

  const setF = (k, v) => { setPage(1); setFlt((p) => ({ ...p, [k]: v })); };
  const remove = async () => {
    setBusy(true);
    try { await api(`/expenses/${del.id}`, { method: 'DELETE' }); setDel(null); load(); } catch (e) { setError(e.message); setDel(null); } finally { setBusy(false); }
  };
  const activeBranches = branches.filter((b) => b.is_active !== false);

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>المصروفات</h2>
        <span className="grow" />
        {manage && <button onClick={() => setCatsOpen(true)}>التصنيفات</button>}
        {manage && <button className="primary" onClick={() => setForm({ row: null })}>+ مصروف جديد</button>}
      </div>
      <div className="panel bar" style={{ flexWrap: 'wrap' }}>
        <div className="field" style={{ margin: 0 }}><label>من</label><input type="date" value={flt.from} onChange={(e) => setF('from', e.target.value)} /></div>
        <div className="field" style={{ margin: 0 }}><label>إلى</label><input type="date" value={flt.to} onChange={(e) => setF('to', e.target.value)} /></div>
        <div className="field" style={{ margin: 0 }}><label>الفرع</label>
          <select value={flt.branch_id} onChange={(e) => setF('branch_id', e.target.value)}><option value="">كل الفروع</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>
        </div>
        <div className="field" style={{ margin: 0 }}><label>التصنيف</label>
          <select value={flt.category_id} onChange={(e) => setF('category_id', e.target.value)}><option value="">كل التصنيفات</option>{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>
        </div>
        <span className="grow" />
        <div style={{ textAlign: 'end' }}><div className="mut small">إجمالي النتائج</div><b style={{ fontSize: 20 }}>{meta ? money(meta.amount_total) : '—'}</b></div>
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>التاريخ</th><th>التصنيف</th><th>الوصف</th><th>الفرع</th><th>الدفع</th><th>المبلغ</th>{manage && <th />}</tr></thead>
          <tbody>
            {rows.map((e) => (
              <tr key={e.id}>
                <td className="small">{e.spent_on}</td>
                <td><span className="chip">{e.category?.name || '—'}</span></td>
                <td>{e.description || <span className="mut">—</span>}{e.reference && <div className="mut small">مرجع: {e.reference}</div>}</td>
                <td className="small">{e.branch?.name || 'عام'}</td>
                <td className="small">{METHODS[e.method] || e.method}{e.from_drawer && <span className="chip" style={{ marginInlineStart: 4 }}>من الدرج</span>}</td>
                <td><b>{money(e.amount)}</b></td>
                {manage && <td style={{ whiteSpace: 'nowrap' }}><button className="x" onClick={() => setForm({ row: e })}>تعديل</button><button className="x danger" onClick={() => setDel(e)}>حذف</button></td>}
              </tr>
            ))}
            {!rows.length && <tr><td colSpan={7} className="mut" style={{ textAlign: 'center' }}>مفيش مصروفات في الفترة دي.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={meta} onPage={setPage} />
      {form && <Form row={form.row} cats={cats} branches={activeBranches} canAll={canAll} hasShift={!!shift} shiftBranch={shift?.branch_id} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} onManageCats={() => setCatsOpen(true)} />}
      {catsOpen && <CategoriesModal cats={cats} onClose={() => setCatsOpen(false)} onChanged={loadCats} />}
      {del && <Confirm danger busy={busy} text={`حذف مصروف ${money(del.amount)} (${del.category?.name || ''})؟`} confirmLabel="حذف" onNo={() => setDel(null)} onYes={remove} />}
    </div>
  );
}
