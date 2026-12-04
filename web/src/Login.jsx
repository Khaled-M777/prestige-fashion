import React, { useEffect, useRef, useState } from 'react';
import { useAuth } from './AuthContext.jsx';
import { api } from './api.js';
import { ThemeToggle } from './theme.jsx';
import Mark from './Mark.jsx';

// كود المحل بيتحفظ على الجهاز. بعد أول دخول ناجح الجهاز بياخد "مفتاح جهاز"،
// ومن بعدها الكاشير بيختار اسمه من القايمة ويكتب كلمة السر بس.
const SKEY = 'pos_store';
const DKEY = 'pos_device';
const LAST = 'pos_last_user';
const read = (k) => { try { return localStorage.getItem(k) || ''; } catch { return ''; } };
const write = (k, v) => { try { v ? localStorage.setItem(k, v) : localStorage.removeItem(k); } catch { /* ignore */ } };
const initials = (n) => String(n || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('');

export default function Login() {
  const { login } = useAuth();
  const saved = read(SKEY);
  const [store, setStore] = useState(saved);
  const [editStore, setEditStore] = useState(!saved);
  const [admin, setAdmin] = useState(false);
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [staff, setStaff] = useState(null); // null = مفيش قايمة (الكتابة العادية)
  const [typeName, setTypeName] = useState(false);
  const passRef = useRef(null);

  // قايمة الموظفين (لو الجهاز ده دخل على المحل قبل كده)
  useEffect(() => {
    const key = read(DKEY);
    if (!saved || !key || editStore) { setStaff(null); return; }
    let alive = true;
    api('/auth/staff', { method: 'POST', body: { store: saved, device_key: key } })
      .then((r) => {
        if (!alive) return;
        write('pos_staff_cache', JSON.stringify(r.data || []));
        setStaff(r.data || []);
        const last = read(LAST);
        if (last && (r.data || []).some((u) => u.username === last)) setUsername(last);
      })
      .catch((e) => {
        if (!alive) return;
        // من غير نت: آخر قايمة موظفين اتحفظت على الجهاز (الدخول بيتأكد من كلمة السر على الجهاز)
        if (e.status === 0) { try { const c = JSON.parse(read('pos_staff_cache') || 'null'); if (c?.length) { setStaff(c); return; } } catch { /* ignore */ } }
        setStaff(null); if (e.status === 403) write(DKEY, '');
      });
    return () => { alive = false; };
  }, [saved, editStore]);

  // لما الموظف يختار اسمه من القايمة بننقله لكلمة السر على طول.
  // (بس في وضع القايمة: لو بيكتب اسمه بإيده أو داخل إدارة المنصة مانحركش المؤشر)
  const listMode = !admin && !editStore && !!staff && staff.length > 0 && !typeName;
  useEffect(() => { if (username && listMode) passRef.current?.focus(); }, [username, listMode]);

  const submit = async (e) => {
    e.preventDefault();
    setBusy(true); setError('');
    const code = admin ? '' : store.trim().toLowerCase();
    try {
      await login(code, username.trim(), password);
      if (code) { write(SKEY, code); write(LAST, username.trim().toLowerCase()); }
    } catch (err) { setError(err.message); setPassword(''); passRef.current?.focus(); } finally { setBusy(false); }
  };

  const picking = !admin && !editStore && staff && staff.length > 0 && !typeName;
  const chosen = picking ? staff.find((u) => u.username === username) : null;

  return (
    <div className="center">
      <ThemeToggle floating />
      <form className={'card' + (picking ? ' login-wide' : '')} onSubmit={submit}>
        <h1 className="login-mark" style={{ margin: 0 }}><Mark size={72} stack /></h1>
        <div className="core-sub">{admin ? 'إدارة المنصة' : 'نظام إدارة المحلات'}</div>
        <p className="mut">{picking ? (chosen ? `أهلاً ${chosen.name}، اكتب كلمة السر` : 'اختار اسمك') : 'سجّل دخولك للبدء'}</p>
        {error && <div className="err">{error}</div>}
        {!admin && (editStore ? (
          <div className="field"><label>كود المحل</label>
            <input value={store} onChange={(e) => setStore(e.target.value)} required dir="ltr" autoCapitalize="none" autoComplete="organization" placeholder="مثلاً: samy" autoFocus={!saved} />
            <div className="mut small" style={{ marginTop: 4 }}>بيتحفظ على الجهاز ده، مش هتكتبه تاني.</div>
          </div>
        ) : (
          <div className="row" style={{ marginBottom: 10 }}>
            <span className="mut">المحل: <b dir="ltr" style={{ color: 'var(--txt)' }}>{store}</b></span>
            <button type="button" className="linkbtn" onClick={() => { setEditStore(true); setStaff(null); setUsername(''); }}>تغيير</button>
          </div>
        ))}

        {picking ? (
          <div className="staff-grid" role="radiogroup" aria-label="الموظفين">
            {staff.map((u) => (
              <button type="button" key={u.username} role="radio" aria-checked={u.username === username}
                className={'staff' + (u.username === username ? ' on' : '')}
                onClick={() => { setUsername(u.username); setPassword(''); setError(''); }}>
                <span className="av">{initials(u.name)}</span>
                <span className="nm">{u.name}</span>
                {u.is_owner && <span className="tag">المالك</span>}
              </button>
            ))}
          </div>
        ) : (
          <div className="field"><label>اسم المستخدم</label><input value={username} onChange={(e) => setUsername(e.target.value)} required dir="ltr" autoCapitalize="none" autoComplete="username" autoFocus={!!saved || admin} /></div>
        )}

        {(!picking || chosen) && (
          <div className="field"><label>كلمة السر</label><input ref={passRef} type="password" value={password} onChange={(e) => setPassword(e.target.value)} required dir="ltr" autoComplete="current-password" /></div>
        )}
        <button className="primary" style={{ width: '100%' }} disabled={busy || (picking && !chosen)}>{busy ? '...' : 'دخول'}</button>

        <div style={{ textAlign: 'center', marginTop: 14, display: 'flex', gap: 16, justifyContent: 'center', flexWrap: 'wrap' }}>
          {!admin && staff && staff.length > 0 && !editStore && (
            <button type="button" className="linkbtn mut small" onClick={() => { setTypeName(!typeName); setUsername(''); setPassword(''); }}>{typeName ? 'اختار من القايمة' : 'اكتب اسم المستخدم'}</button>
          )}
          <button type="button" className="linkbtn mut small" onClick={() => { setAdmin(!admin); setError(''); setUsername(''); }}>{admin ? '← دخول محل' : 'دخول إدارة المنصة'}</button>
        </div>
      </form>
    </div>
  );
}
