import React, { useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal } from './ui.jsx';

// حسابي: تغيير كلمة السر بمعرفة المستخدم نفسه + الخروج من كل الأجهزة
export default function AccountModal({ onClose }) {
  const { user, logout } = useAuth();
  const [f, setF] = useState({ current: '', next: '', confirm: '' });
  const [show, setShow] = useState(false);
  const [error, setError] = useState('');
  const [ok, setOk] = useState('');
  const [busy, setBusy] = useState(false);
  const [sure, setSure] = useState(false);
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }));

  const strong = f.next.length >= 8 && /[a-zA-Z؀-ۿ]/.test(f.next) && /\d/.test(f.next);
  const match = f.next === f.confirm;
  const valid = f.current && strong && match && f.next !== f.current;

  const save = async (e) => {
    e.preventDefault();
    setBusy(true); setError(''); setOk('');
    try {
      const r = await api('/auth/change-password', { method: 'POST', body: { current_password: f.current, password: f.next, password_confirmation: f.confirm } });
      setOk(r.message || 'تم تغيير كلمة السر.');
      setF({ current: '', next: '', confirm: '' });
    } catch (er) { setError(er.message); } finally { setBusy(false); }
  };

  const logoutAll = async () => {
    setBusy(true); setError('');
    try { await api('/auth/logout-all', { method: 'POST' }); } catch { /* التوكن اتمسح أصلاً */ }
    await logout();
  };

  const type = show ? 'text' : 'password';
  return (
    <Modal title="حسابي" onClose={onClose}>
      <div className="row"><span className="mut">الاسم</span><b>{user.name}</b></div>
      <div className="row"><span className="mut">اسم المستخدم</span><b dir="ltr">{user.username}</b></div>

      <form onSubmit={save} style={{ marginTop: 14 }}>
        <h3 style={{ margin: '0 0 8px', fontSize: 15 }}>تغيير كلمة السر</h3>
        {error && <div className="err">{error}</div>}
        {ok && <div className="okbox">{ok}</div>}
        <div className="field"><label>كلمة السر الحالية</label><input type={type} dir="ltr" autoComplete="current-password" value={f.current} onChange={(e) => set('current', e.target.value)} /></div>
        <div className="field"><label>كلمة السر الجديدة</label><input type={type} dir="ltr" autoComplete="new-password" value={f.next} onChange={(e) => set('next', e.target.value)} />
          <div className="mut small" style={{ marginTop: 4, color: f.next && !strong ? 'var(--bad)' : undefined }}>8 حروف على الأقل، فيها حروف وأرقام.</div>
        </div>
        <div className="field"><label>تأكيد كلمة السر الجديدة</label><input type={type} dir="ltr" autoComplete="new-password" value={f.confirm} onChange={(e) => set('confirm', e.target.value)} />
          {f.confirm && !match && <div className="mut small" style={{ marginTop: 4, color: 'var(--bad)' }}>مش زي كلمة السر الجديدة.</div>}
        </div>
        <label className="chk"><input type="checkbox" checked={show} onChange={(e) => setShow(e.target.checked)} /> إظهار كلمات السر</label>
        <div className="mut small" style={{ marginTop: 6 }}>بعد التغيير هيتعمل تسجيل خروج من أي جهاز تاني داخل بحسابك.</div>
        <div className="actions" style={{ position: 'static' }}><button className="primary" disabled={!valid || busy}>{busy ? '...' : 'تغيير كلمة السر'}</button></div>
      </form>

      <div className="panel" style={{ marginTop: 14, background: 'var(--card2)' }}>
        <b>الخروج من كل الأجهزة</b>
        <div className="mut small" style={{ margin: '4px 0 8px' }}>لو موبايل أو جهاز اتسرق أو حد عرف كلمة السر. هيطلّعك من كل مكان، والجهاز ده كمان.</div>
        {!sure
          ? <button className="danger" onClick={() => setSure(true)}>خروج من كل الأجهزة</button>
          : <div className="actions" style={{ position: 'static', marginTop: 0 }}><button className="primary danger-solid" disabled={busy} onClick={logoutAll}>أيوه، اخرج من كل الأجهزة</button><button onClick={() => setSure(false)}>رجوع</button></div>}
      </div>
    </Modal>
  );
}
