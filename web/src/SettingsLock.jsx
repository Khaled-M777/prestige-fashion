import React, { useEffect, useRef, useState } from 'react';
import { api, setUnlock } from './api.js';
import { Modal } from './ui.jsx';

// خانة كلمة سر الإعدادات + زرار فتح. بتستخدم في صفحة الإعدادات وفي الشباك اللي بيطلع لوحده.
export function UnlockForm({ onUnlocked, autoFocus = true }) {
  const [pin, setPin] = useState('');
  const [err, setErr] = useState('');
  const [busy, setBusy] = useState(false);
  const ref = useRef(null);
  useEffect(() => { if (autoFocus) ref.current?.focus(); }, [autoFocus]);
  const go = async (e) => {
    e?.preventDefault();
    if (!pin) return;
    setBusy(true); setErr('');
    try {
      const r = await api('/settings/unlock', { method: 'POST', body: { pin } });
      setUnlock(r); setPin(''); onUnlocked?.();
    } catch (x) { setErr(x.message); setPin(''); ref.current?.focus(); } finally { setBusy(false); }
  };
  return (
    <form onSubmit={go} className="lockform">
      <div className="field" style={{ margin: 0 }}>
        <label>كلمة سر الإعدادات</label>
        <div style={{ display: 'flex', gap: 8 }}>
          <input ref={ref} type="password" dir="ltr" autoComplete="off" value={pin} onChange={(e) => setPin(e.target.value)} />
          <button className="primary" disabled={busy || !pin}>{busy ? '...' : 'فتح'}</button>
        </div>
      </div>
      {err && <div className="err small" style={{ marginTop: 8 }}>{err}</div>}
    </form>
  );
}

// شباك بيظهر لوحده لما أي طلب يرجع "الإعدادات مقفولة" (زي صفحة الأدوار)
export function SettingsLockPrompt() {
  const [open, setOpen] = useState(false);
  useEffect(() => {
    const on = () => setOpen(true);
    window.addEventListener('pos:settings-locked', on);
    return () => window.removeEventListener('pos:settings-locked', on);
  }, []);
  if (!open) return null;
  return (
    <Modal title="🔒 الإعدادات مقفولة" onClose={() => setOpen(false)}>
      <p className="mut" style={{ marginTop: 0 }}>التعديل ده محتاج كلمة سر الإعدادات. بعد ما تفتح، دوس حفظ تاني.</p>
      <UnlockForm onUnlocked={() => { setOpen(false); window.dispatchEvent(new CustomEvent('pos:settings-unlocked')); }} />
    </Modal>
  );
}

// قسم «قفل الإعدادات» في صفحة الإعدادات (للمالك)
export function LockSection({ status, onChange }) {
  const [pin, setPin] = useState('');
  const [pin2, setPin2] = useState('');
  const [cur, setCur] = useState('');
  const [useAccount, setUseAccount] = useState(false);
  const [err, setErr] = useState('');
  const [ok, setOk] = useState('');
  const [busy, setBusy] = useState(false);
  const on = status?.enabled;

  const send = async (newPin) => {
    setErr(''); setOk('');
    if (newPin !== null && newPin.length < 4) { setErr('كلمة السر لازم تكون 4 حروف أو أرقام على الأقل.'); return; }
    if (newPin !== null && newPin !== pin2) { setErr('كلمتين السر مش زي بعض.'); return; }
    if (on && !cur) { setErr(useAccount ? 'اكتب باسوورد حسابك.' : 'اكتب كلمة السر الحالية.'); return; }
    setBusy(true);
    try {
      const r = await api('/settings/lock', { method: 'PUT', body: { pin: newPin, ...(on ? (useAccount ? { password: cur } : { current_pin: cur }) : {}) } });
      setUnlock(r.enabled ? r : null);
      setPin(''); setPin2(''); setCur('');
      setOk(r.enabled ? 'اتحفظت ✓ الإعدادات بقت مقفولة بكلمة السر دي.' : 'اتشال القفل.');
      onChange?.();
    } catch (x) { setErr(x.message); } finally { setBusy(false); }
  };

  if (!status) return <div className="mut">...</div>;
  if (!status.can_change) {
    return <div className="panel"><h3>قفل الإعدادات</h3><p className="mut">{on ? 'الإعدادات مقفولة بكلمة سر.' : 'الإعدادات مش مقفولة.'} كلمة السر بتتغيّر من مزوّد الخدمة (إدارة المنصة).</p></div>;
  }
  return (
    <div className="panel" style={{ maxWidth: 520 }}>
      <h3>قفل الإعدادات</h3>
      <p className="hint">
        {on
          ? 'الإعدادات مقفولة: أي تعديل في الإعدادات أو الأدوار والصلاحيات محتاج كلمة السر دي، حتى لو حد فاتح بحساب المالك.'
          : 'حط كلمة سر تعرفها انت بس. بعدها مفيش حد يقدر يعدّل الإعدادات أو الأدوار والصلاحيات من غيرها.'}
      </p>
      {on && (
        <div className="field">
          <label>{useAccount ? 'باسوورد حسابك (اللي بتدخل بيه)' : 'كلمة سر الإعدادات الحالية'}</label>
          <input type="password" dir="ltr" autoComplete="off" value={cur} onChange={(e) => setCur(e.target.value)} />
          <button type="button" className="linkbtn small" onClick={() => { setUseAccount(!useAccount); setCur(''); }}>
            {useAccount ? 'افتكرت كلمة سر الإعدادات' : 'نسيتها؟ استخدم باسوورد حسابك'}
          </button>
        </div>
      )}
      <div className="field"><label>{on ? 'كلمة السر الجديدة' : 'كلمة السر'}</label><input type="password" dir="ltr" autoComplete="new-password" maxLength={32} value={pin} onChange={(e) => setPin(e.target.value)} /></div>
      <div className="field"><label>اكتبها تاني</label><input type="password" dir="ltr" autoComplete="new-password" maxLength={32} value={pin2} onChange={(e) => setPin2(e.target.value)} /></div>
      {err && <div className="err small">{err}</div>}
      {ok && <div className="small" style={{ color: 'var(--ok)', marginBottom: 8 }}>{ok}</div>}
      <div className="actions" style={{ justifyContent: 'flex-start' }}>
        <button className="primary" disabled={busy || !pin} onClick={() => send(pin)}>{busy ? '...' : on ? 'غيّر كلمة السر' : 'اقفل الإعدادات'}</button>
        {on && <button className="danger" disabled={busy} onClick={() => send(null)}>شيل القفل</button>}
      </div>
      <p className="hint" style={{ marginTop: 10 }}>لو نسيتها انت وباسوورد الحساب، تقدر تغيّرها أو تشيلها من «إدارة المنصة».</p>
    </div>
  );
}
