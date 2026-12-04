import React, { useCallback, useEffect, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm } from './ui.jsx';
import { prepareLogo } from './Settings.jsx';

const EMPTY = { name: '', code: '', phone: '', city: '', address: '', is_active: true, is_main: false, receipt_name: '', receipt_footer: '', receipt_logo: null };

function Form({ kind, row, onClose, onSaved }) {
  const isWh = kind === 'warehouses';
  const [f, setF] = useState(row ? { ...EMPTY, ...row, phone: row.phone || '', city: row.city || '', address: row.address || '', receipt_name: row.receipt_name || '', receipt_footer: row.receipt_footer || '' } : EMPTY);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const save = async () => {
    setBusy(true); setError('');
    const body = { name: f.name.trim(), code: f.code.trim(), phone: f.phone.trim() || null, city: f.city.trim() || null, address: f.address.trim() || null, is_active: f.is_active };
    if (isWh) body.is_main = f.is_main;
    else Object.assign(body, { receipt_name: f.receipt_name.trim() || null, receipt_footer: f.receipt_footer.trim() || null, receipt_logo: f.receipt_logo || null });
    try {
      await api(row ? `/${kind}/${row.id}` : `/${kind}`, { method: row ? 'PUT' : 'POST', body });
      onSaved();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const label = isWh ? 'المخزن' : 'الفرع';
  return (
    <Modal title={row ? `تعديل ${label}` : `${isWh ? 'مخزن' : 'فرع'} جديد`} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.name.trim() || !f.code.trim()} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>اسم {label} *</label><input value={f.name} onChange={(e) => set('name', e.target.value)} /></div>
      <div className="field"><label>الكود * (قصير ومش بيتكرر، مثلاً MAADI)</label><input dir="ltr" style={{ textAlign: 'right' }} maxLength={20} value={f.code} onChange={(e) => set('code', e.target.value)} /></div>
      <div className="g2">
        <div className="field"><label>المدينة</label><input value={f.city} onChange={(e) => set('city', e.target.value)} /></div>
        <div className="field"><label>التليفون</label><input dir="ltr" style={{ textAlign: 'right' }} value={f.phone} onChange={(e) => set('phone', e.target.value)} /></div>
      </div>
      <div className="field"><label>العنوان</label><input value={f.address} onChange={(e) => set('address', e.target.value)} /></div>
      <label className="chk"><input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> نشط</label>
      {isWh && <label className="chk"><input type="checkbox" checked={f.is_main} onChange={(e) => set('is_main', e.target.checked)} /> المخزن الرئيسي</label>}
      {!isWh && (
        <>
          <h3 style={{ marginTop: 18 }}>إيصال الفرع</h3>
          <div className="hint">لو سبتهم فاضيين، الإيصال بيطلع باسم ولوجو المحل من الإعدادات.</div>
          <div className="field"><label>الاسم على الإيصال</label><input value={f.receipt_name} maxLength={100} placeholder="مثلاً: سامي - فرع المعادي" onChange={(e) => set('receipt_name', e.target.value)} /></div>
          <div className="field"><label>آخر الإيصال (رسالة أو سياسة الاستبدال)</label><input value={f.receipt_footer} maxLength={200} onChange={(e) => set('receipt_footer', e.target.value)} /></div>
          <div className="logo-pick">
            {f.receipt_logo ? <img src={f.receipt_logo} alt="لوجو الفرع" /> : <div className="mut small">لوجو المحل</div>}
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <label className="btnlike">{f.receipt_logo ? 'تغيير لوجو الفرع' : 'رفع لوجو للفرع'}
                <input type="file" accept="image/png,image/jpeg,image/webp" hidden
                  onChange={async (e) => { const file = e.target.files?.[0]; e.target.value = ''; if (!file) return; try { set('receipt_logo', await prepareLogo(file)); setError(''); } catch (err) { setError(err.message); } }} />
              </label>
              {f.receipt_logo && <button type="button" onClick={() => set('receipt_logo', null)}>رجّع لوجو المحل</button>}
            </div>
          </div>
        </>
      )}
    </Modal>
  );
}

function List({ kind, title, perm }) {
  const { can, has } = useAuth();
  const [rows, setRows] = useState([]);
  const [form, setForm] = useState(null);
  const [del, setDel] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const isWh = kind === 'warehouses';
  const manage = can(perm);
  const load = useCallback(() => api(`/${kind}`).then((r) => { setRows(r); setError(''); }).catch((e) => setError(e.message)), [kind]);
  useEffect(() => { load(); }, [load]);
  const remove = async () => {
    setBusy(true);
    try { await api(`/${kind}/${del.id}`, { method: 'DELETE' }); setDel(null); load(); } catch (e) { setError(e.message); setDel(null); } finally { setBusy(false); }
  };
  return (
    <div className="panel">
      <div className="bar" style={{ marginBottom: 8 }}>
        <h3 style={{ margin: 0 }}>{title} ({rows.length})</h3>
        <span className="grow" />
        {manage && (isWh || has('multi_branch') || rows.filter((r) => r.is_active !== false).length === 0) && <button className="primary" onClick={() => setForm({ row: null })}>+ {isWh ? 'مخزن جديد' : 'فرع جديد'}</button>}
      </div>
      {error && <div className="err">{error}</div>}
      <div style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الاسم</th><th>الكود</th><th>المدينة</th><th>التليفون</th><th>العنوان</th><th>الحالة</th>{manage && <th />}</tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} style={!r.is_active ? { opacity: 0.6 } : undefined}>
                <td><b>{r.name}</b> {isWh && r.is_main && <span className="chip">رئيسي</span>}</td>
                <td dir="ltr" style={{ textAlign: 'right' }} className="small">{r.code}</td>
                <td>{r.city || '—'}</td>
                <td dir="ltr" style={{ textAlign: 'right' }}>{r.phone || '—'}</td>
                <td className="small">{r.address || '—'}</td>
                <td>{r.is_active ? <span className="chip">نشط</span> : <span className="chip danger">موقوف</span>}</td>
                {manage && <td style={{ whiteSpace: 'nowrap' }}><button className="x" onClick={() => setForm({ row: r })}>تعديل</button><button className="x danger" onClick={() => setDel(r)}>حذف</button></td>}
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan={7} className="mut" style={{ textAlign: 'center', padding: 24 }}>مفيش {isWh ? 'مخازن' : 'فروع'} لسه.</td></tr>}
          </tbody>
        </table>
      </div>
      {form && <Form kind={kind} row={form.row} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} />}
      {del && <Confirm danger busy={busy} text={`حذف «${del.name}»؟ لو عليه رصيد أو حركة مش هيتحذف، وتقدر توقفه بدل الحذف.`} confirmLabel="حذف" onNo={() => setDel(null)} onYes={remove} />}
    </div>
  );
}

export default function Branches() {
  const { can } = useAuth();
  const showB = can('branches.view') || can('branches.manage');
  const showW = can('warehouses.view') || can('warehouses.manage');
  return (
    <div className="page">
      <div className="bar"><h2 style={{ margin: 0 }}>الفروع والمخازن</h2></div>
      <div style={{ display: 'grid', gap: 16 }}>
        {showB && <List kind="branches" title="الفروع" perm="branches.manage" />}
        {showW && <List kind="warehouses" title="المخازن" perm="warehouses.manage" />}
      </div>
    </div>
  );
}
