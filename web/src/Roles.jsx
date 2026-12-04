import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm } from './ui.jsx';
import { permLabel, groupLabel } from './perms.js';

function NameModal({ role, onClose, onDone }) {
  const [name, setName] = useState(role ? role.name : '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const save = async () => {
    setBusy(true); setError('');
    try {
      const r = await api(role ? `/roles/${role.id}` : '/roles', { method: role ? 'PUT' : 'POST', body: role ? { name: name.trim() } : { name: name.trim(), permissions: [] } });
      onDone(r);
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title={role ? 'تغيير اسم الدور' : 'دور جديد'} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !name.trim()} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>اسم الدور (مثلاً: كاشير، مدير فرع، مسؤول مخزن)</label><input autoFocus value={name} onChange={(e) => setName(e.target.value)} /></div>
      {!role && <div className="hintbox">بعد الإنشاء اختار الصلاحيات من القائمة وبعدين اضغط «حفظ الصلاحيات».</div>}
    </Modal>
  );
}

export default function Roles() {
  const { can, user } = useAuth();
  const [roles, setRoles] = useState([]);
  const [catalog, setCatalog] = useState({});
  const [sel, setSel] = useState(null);
  const [draft, setDraft] = useState([]);
  const [error, setError] = useState('');
  const [ok, setOk] = useState('');
  const [busy, setBusy] = useState(false);
  const [nameM, setNameM] = useState(null);
  const [del, setDel] = useState(null);

  const load = useCallback(async (keepId) => {
    try {
      const r = await api('/roles');
      setRoles(r); setError('');
      const cur = r.find((x) => x.id === (keepId ?? sel?.id)) || r[0] || null;
      setSel(cur); setDraft(cur ? cur.permissions : []);
    } catch (e) { setError(e.message); }
  }, [sel?.id]);
  useEffect(() => { load(); api('/permissions').then(setCatalog).catch((e) => setError(e.message)); /* eslint-disable-next-line */ }, []);

  const pick = (r) => { setSel(r); setDraft(r.permissions); setOk(''); setError(''); };
  const dirty = useMemo(() => sel && [...draft].sort().join() !== [...sel.permissions].sort().join(), [sel, draft]);
  // اللي مسموح للمستخدم الحالي يديه (مفيش تصعيد صلاحيات)
  const grantable = (p) => user.is_owner || can(p);
  const toggle = (p) => { if (!grantable(p)) return; setOk(''); setDraft((d) => (d.includes(p) ? d.filter((x) => x !== p) : [...d, p])); };
  const toggleGroup = (perms) => {
    const g = perms.filter(grantable);
    const all = g.every((p) => draft.includes(p));
    setOk(''); setDraft((d) => (all ? d.filter((x) => !g.includes(x)) : [...new Set([...d, ...g])]));
  };

  const save = async () => {
    setBusy(true); setError(''); setOk('');
    try { await api(`/roles/${sel.id}`, { method: 'PUT', body: { permissions: draft } }); await load(sel.id); setOk('تم حفظ الصلاحيات.'); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const remove = async () => {
    setBusy(true);
    try { await api(`/roles/${del.id}`, { method: 'DELETE' }); setDel(null); setSel(null); await load(null); }
    catch (e) { setError(e.message); setDel(null); } finally { setBusy(false); }
  };

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>الأدوار والصلاحيات</h2>
        <span className="grow" />
        <button className="primary" onClick={() => setNameM({ role: null })}>+ دور جديد</button>
      </div>
      <div className="hintbox" style={{ marginBottom: 10 }}>الدور = مجموعة صلاحيات (زي «كاشير»). اربط الموظف بدور من صفحة الموظفين. المالك عنده كل الصلاحيات دايماً.</div>
      {error && <div className="err">{error}</div>}
      {ok && <div className="okbox">{ok}</div>}
      <div className="roles-grid">
        <div className="panel roles-list">
          {roles.map((r) => (
            <button key={r.id} className={'role-item' + (sel?.id === r.id ? ' on' : '')} onClick={() => pick(r)}>
              <b>{r.name}</b><span className="mut small">{r.permissions.length} صلاحية</span>
            </button>
          ))}
          {!roles.length && <div className="mut small">لسه مفيش أدوار.</div>}
        </div>
        <div className="panel">
          {!sel ? <div className="mut">اختار دور من القائمة أو اعمل دور جديد.</div> : (
            <>
              <div className="bar" style={{ marginBottom: 8 }}>
                <h3 style={{ margin: 0 }}>{sel.name}</h3>
                <button className="x" onClick={() => setNameM({ role: sel })}>تغيير الاسم</button>
                <button className="x danger" onClick={() => setDel(sel)}>حذف</button>
                <span className="grow" />
                <span className="mut small">{draft.length} صلاحية مختارة</span>
              </div>
              {Object.entries(catalog).map(([g, perms]) => {
                const n = perms.filter((p) => draft.includes(p)).length;
                return (
                  <div key={g} className="pgroup">
                    <div className="pgroup-h">
                      <b>{groupLabel(g)}</b><span className="mut small">{n}/{perms.length}</span>
                      <span className="grow" />
                      <button className="x" onClick={() => toggleGroup(perms)}>{perms.filter(grantable).every((p) => draft.includes(p)) ? 'إلغاء الكل' : 'اختيار الكل'}</button>
                    </div>
                    <div className="pgrid">
                      {perms.map((p) => (
                        <label key={p} className={'chk pitem' + (grantable(p) ? '' : ' dis')} title={grantable(p) ? '' : 'مش معاك الصلاحية دي علشان تدّيها'}>
                          <input type="checkbox" checked={draft.includes(p)} disabled={!grantable(p)} onChange={() => toggle(p)} /> {permLabel(p)}
                        </label>
                      ))}
                    </div>
                  </div>
                );
              })}
              <div className="savebar">
                <button disabled={!dirty || busy} onClick={() => { setDraft(sel.permissions); setOk(''); }}>تراجع</button>
                <button className="primary" disabled={!dirty || busy} onClick={save}>{busy ? '...' : 'حفظ الصلاحيات'}</button>
              </div>
            </>
          )}
        </div>
      </div>
      {nameM && <NameModal role={nameM.role} onClose={() => setNameM(null)} onDone={(r) => { setNameM(null); load(r.id); }} />}
      {del && <Confirm danger busy={busy} text={`حذف الدور «${del.name}»؟ (لو مربوط بموظفين مش هيتحذف.)`} confirmLabel="حذف" onNo={() => setDel(null)} onYes={remove} />}
    </div>
  );
}
