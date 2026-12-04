import React, { useCallback, useEffect, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm, Pager } from './ui.jsx';

const EMPTY = { name: '', username: '', phone: '', password: '', is_active: true, role_ids: [], branch_ids: [], warehouse_ids: [] };
const dt = (v) => (v ? new Date(v).toLocaleString('ar-EG', { dateStyle: 'medium', timeStyle: 'short' }) : 'لسه ما دخلش');

function Chips({ items, selected, onToggle }) {
  if (!items.length) return <span className="mut small">مفيش عناصر.</span>;
  return (
    <div className="chips">
      {items.map((i) => <button type="button" key={i.id} className={'cp' + (selected.includes(i.id) ? ' on' : '')} onClick={() => onToggle(i.id)}>{i.name}</button>)}
    </div>
  );
}

const unOk = (u) => /^[a-z0-9][a-z0-9._-]{2,29}$/.test(u);
function Form({ user, roles, rolesDenied, branches, warehouses, onClose, onSaved }) {
  const isNew = !user;
  const [f, setF] = useState(user ? { ...EMPTY, name: user.name, username: user.username || '', phone: user.phone || '', is_active: user.is_active,
    role_ids: roles.filter((r) => user.roles.includes(r.name)).map((r) => r.id), branch_ids: user.branch_ids, warehouse_ids: user.warehouse_ids } : EMPTY);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const tog = (k, id) => set(k, f[k].includes(id) ? f[k].filter((x) => x !== id) : [...f[k], id]);

  const save = async () => {
    setBusy(true); setError('');
    const body = { name: f.name.trim(), username: f.username.trim().toLowerCase(), phone: f.phone.trim() || null, is_active: f.is_active, branch_ids: f.branch_ids, warehouse_ids: f.warehouse_ids };
    if (!rolesDenied) body.role_ids = f.role_ids;
    if (f.password) body.password = f.password;
    try {
      await api(isNew ? '/users' : `/users/${user.id}`, { method: isNew ? 'POST' : 'PUT', body });
      onSaved();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const locked = user?.is_owner;

  return (
    <Modal wide title={isNew ? 'موظف جديد' : `تعديل: ${user.name}`} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.name.trim() || !unOk(f.username.trim().toLowerCase()) || (isNew && !f.password)} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="g2">
        <div className="field"><label>الاسم *</label><input value={f.name} onChange={(e) => set('name', e.target.value)} /></div>
        <div className="field"><label>اسم المستخدم (للدخول) *</label><input dir="ltr" autoCapitalize="none" autoComplete="off" style={{ textAlign: 'right' }} placeholder="مثلاً: ahmed" value={f.username} onChange={(e) => set('username', e.target.value.toLowerCase().replace(/\s/g, ''))} />
          <div className="mut small" style={{ marginTop: 4, color: f.username && !unOk(f.username) ? 'var(--bad)' : undefined }}>حروف إنجليزي وأرقام (3 على الأقل). بيدخل بيه مع كود المحل.</div></div>
        <div className="field"><label>التليفون</label><input dir="ltr" style={{ textAlign: 'right' }} value={f.phone} onChange={(e) => set('phone', e.target.value)} /></div>
        <div className="field">
          <label>{isNew ? 'كلمة السر *' : 'كلمة سر جديدة (سيبها فاضية لو مش هتغيرها)'}</label>
          <input type="text" dir="ltr" autoComplete="new-password" style={{ textAlign: 'right' }} value={f.password} onChange={(e) => set('password', e.target.value)} />
          <div className="mut small" style={{ marginTop: 4 }}>8 حروف على الأقل، فيها حروف وأرقام.{!isNew && ' تغيير الباسورد بيخرّج الموظف من أجهزته.'}</div>
        </div>
      </div>
      {!locked && (
        <>
          <div className="field"><label>الدور (بيحدد الصلاحيات)</label>
            {rolesDenied ? <div className="mut small">ما عندكش صلاحية إدارة الأدوار، فمش هتقدر تغيّر الدور.</div> : <Chips items={roles} selected={f.role_ids} onToggle={(id) => tog('role_ids', id)} />}
          </div>
          <div className="field"><label>الفروع المسموح له بيها</label><Chips items={branches} selected={f.branch_ids} onToggle={(id) => tog('branch_ids', id)} /></div>
          <div className="field"><label>المخازن المسموح له بيها</label><Chips items={warehouses} selected={f.warehouse_ids} onToggle={(id) => tog('warehouse_ids', id)} /></div>
        </>
      )}
      {locked && <div className="hintbox">ده حساب المالك: بيشوف كل الفروع وعنده كل الصلاحيات.</div>}
      {!locked && <label className="chk"><input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> الحساب شغّال (لو اتقفل مش هيعرف يدخل)</label>}
    </Modal>
  );
}

export default function Staff() {
  const { user: me, can } = useAuth();
  const manage = can('users.manage');
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState(null);
  const [page, setPage] = useState(1);
  const [roles, setRoles] = useState([]);
  const [rolesDenied, setRolesDenied] = useState(false);
  const [branches, setBranches] = useState([]);
  const [whs, setWhs] = useState([]);
  const [form, setForm] = useState(null);
  const [del, setDel] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => api('/users', { query: { page } }).then((r) => { setRows(r.data); setMeta(r.meta); setError(''); }).catch((e) => setError(e.message)), [page]);
  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    api('/roles').then(setRoles).catch(() => setRolesDenied(true));
    api('/branches').then(setBranches).catch(() => {});
    api('/warehouses').then(setWhs).catch(() => {});
  }, []);

  const bName = (ids) => ids.map((i) => branches.find((b) => b.id === i)?.name).filter(Boolean).join('، ');
  const wName = (ids) => ids.map((i) => whs.find((b) => b.id === i)?.name).filter(Boolean).join('، ');
  const toggleActive = async (u) => { try { await api(`/users/${u.id}`, { method: 'PUT', body: { is_active: !u.is_active } }); load(); } catch (e) { setError(e.message); } };
  const remove = async () => {
    setBusy(true);
    try { await api(`/users/${del.id}`, { method: 'DELETE' }); setDel(null); load(); } catch (e) { setError(e.message); setDel(null); } finally { setBusy(false); }
  };

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>الموظفون</h2>
        <span className="grow" />
        {manage && <button className="primary" onClick={() => setForm({ user: null })}>+ موظف جديد</button>}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الموظف</th><th>الدور</th><th>الفروع</th><th>المخازن</th><th>آخر دخول</th><th>الحالة</th>{manage && <th />}</tr></thead>
          <tbody>
            {rows.map((u) => (
              <tr key={u.id} style={!u.is_active ? { opacity: 0.6 } : undefined}>
                <td><b>{u.name}</b>{u.id === me.id && <span className="chip" style={{ marginInlineStart: 6 }}>أنت</span>}<div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{u.username}</div></td>
                <td>{u.is_owner ? <span className="chip">مالك</span> : (u.roles.length ? u.roles.map((r) => <span key={r} className="chip" style={{ marginInlineEnd: 4 }}>{r}</span>) : <span className="mut small">بدون دور</span>)}</td>
                <td className="small">{u.is_owner ? 'كل الفروع' : (bName(u.branch_ids) || '—')}</td>
                <td className="small">{u.is_owner ? 'كل المخازن' : (wName(u.warehouse_ids) || '—')}</td>
                <td className="small mut">{dt(u.last_login_at)}</td>
                <td>{u.is_active ? <span className="chip">شغّال</span> : <span className="chip danger">موقوف</span>}</td>
                {manage && (
                  <td style={{ whiteSpace: 'nowrap' }}>
                    {(!u.is_owner || me.is_owner) && <button className="x" onClick={() => setForm({ user: u })}>تعديل</button>}
                    {!u.is_owner && u.id !== me.id && <button className="x" onClick={() => toggleActive(u)}>{u.is_active ? 'إيقاف' : 'تفعيل'}</button>}
                    {!u.is_owner && u.id !== me.id && <button className="x danger" onClick={() => setDel(u)}>حذف</button>}
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <Pager meta={meta} onPage={setPage} />
      {form && <Form user={form.user} roles={roles} rolesDenied={rolesDenied} branches={branches} warehouses={whs} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} />}
      {del && <Confirm danger busy={busy} text={`حذف الموظف «${del.name}»؟ لو عايز تمنعه من الدخول بس، استخدم «إيقاف».`} confirmLabel="حذف" onNo={() => setDel(null)} onYes={remove} />}
    </div>
  );
}
