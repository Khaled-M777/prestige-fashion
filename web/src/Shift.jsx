import React, { useEffect, useState } from 'react';
import { api, money, getBranch, setBranch } from './api.js';
import { ThemeToggle } from './theme.jsx';
import { useAuth } from './AuthContext.jsx';

// فتح وردية. onManage (اختياري): دخول بدون وردية لشغل الإدارة (تقارير/مخزون/منتجات...)
// embedded: جوه صفحة (من غير شاشة كاملة وزرار خروج)
export function OpenShift({ onOpened, onManage, embedded }) {
  const { user, logout } = useAuth();
  const [branch, setBranchSel] = useState(() => (user.branches.some((b) => b.id === getBranch()) ? getBranch() : user.branches[0]?.id || ''));
  const [openOne, setOpenOne] = useState(null); // وردية مفتوحة بالفعل في الفرع ده

  useEffect(() => {
    if (!branch) return;
    setOpenOne(null);
    api('/shifts/current', { query: { branch_id: branch } }).then((r) => setOpenOne(r.shift)).catch(() => {});
  }, [branch]);
  const [cash, setCash] = useState('0');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const submit = async (e) => {
    e.preventDefault(); setBusy(true); setError('');
    try {
      const s = await api('/shifts/open', { method: 'POST', body: { branch_id: Number(branch), opening_cash: openOne ? 0 : Number(cash) } });
      setBranch(s.branch_id);
      onOpened(s);
    }
    catch (err) { setError(err.message); } finally { setBusy(false); }
  };

  const wrap = (child) => (embedded ? <div className="center-in">{child}</div> : <div className="center"><ThemeToggle floating />{child}</div>);

  if (!user.branches.length) {
    return wrap(
      <div className="card">
        <div className="err">مفيش فرع مربوط بحسابك عشان تفتح وردية. كلّم المدير.</div>
        <div className="actions">{onManage && <button className="primary" onClick={onManage}>دخول بدون وردية</button>}{!embedded && <button onClick={logout}>خروج</button>}</div>
      </div>
    );
  }

  return wrap(
    <form className="card" onSubmit={submit}>
      <h1>{openOne ? 'الدخول على الوردية' : 'فتح وردية'}</h1>
      <p className="mut">{embedded ? 'لازم تفتح وردية عشان تبيع.' : `أهلاً ${user.name}`}</p>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>الفرع</label>
        <select value={branch} onChange={(e) => setBranchSel(Number(e.target.value))}>{user.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select></div>
      {openOne ? (
        <div className="hintbox">فيه وردية مفتوحة في الفرع ده{openOne.user ? ` (فتحها ${openOne.user}` : ' ('}{' '}الساعة {new Date(openOne.opened_at).toLocaleTimeString('ar-EG', { hour: '2-digit', minute: '2-digit' })}). كل اللي في الفرع بيشتغلوا على نفس الوردية لحد ما تتقفل.</div>
      ) : (
        <div className="field"><label>النقدية في الدرج (رصيد افتتاحي)</label><input type="number" min="0" step="0.01" value={cash} onChange={(e) => setCash(e.target.value)} dir="ltr" /></div>
      )}
      <div className="actions">
        <button className="primary" disabled={busy}>{openOne ? 'دخول على الوردية' : 'فتح الوردية'}</button>
        {onManage && <button type="button" onClick={onManage}>دخول بدون وردية</button>}
        {!embedded && <button type="button" onClick={logout}>خروج</button>}
      </div>
      {onManage && !embedded && <div className="mut small" style={{ marginTop: 10 }}>«دخول بدون وردية» للمتابعة والإدارة بس (التقارير، المخزون، المنتجات...). البيع محتاج وردية.</div>}
    </form>
  );
}

export function CloseShift({ shift, onClosed, onCancel }) {
  const [cash, setCash] = useState('');
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [result, setResult] = useState(null);
  const [busy, setBusy] = useState(false);

  const submit = async (e) => {
    e.preventDefault(); setBusy(true); setError('');
    try { setResult(await api(`/shifts/${shift.id}/close`, { method: 'POST', body: { closing_cash: Number(cash), note: note || undefined } })); }
    catch (err) { setError(err.message); } finally { setBusy(false); }
  };

  if (result) {
    const diff = Number(result.difference);
    return (
      <div className="modal"><div className="card">
        <h1>تم قفل الوردية</h1>
        <div className="row"><span>المتوقع</span><b>{money(result.expected_cash)}</b></div>
        <div className="row"><span>الفعلي</span><b>{money(result.closing_cash)}</b></div>
        <div className="row"><span>الفرق</span><b style={{ color: diff === 0 ? 'var(--ok)' : 'var(--bad)' }}>{money(diff)}</b></div>
        <div className="actions"><button className="primary" onClick={onClosed}>تمام</button></div>
      </div></div>
    );
  }

  return (
    <div className="modal"><form className="card" onSubmit={submit}>
      <h1>قفل الوردية</h1>
      <p className="mut">عُدّ النقدية اللي في الدرج وادخل المبلغ. المتوقع بيظهر بعد القفل.</p>
      {error && <div className="err">{error}</div>}
      <div className="field"><label>النقدية الفعلية</label><input type="number" min="0" step="0.01" value={cash} onChange={(e) => setCash(e.target.value)} required autoFocus dir="ltr" /></div>
      <div className="field"><label>ملاحظة (اختياري)</label><input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></div>
      <div className="actions"><button className="primary" disabled={busy || cash === ''}>قفل</button><button type="button" onClick={onCancel}>رجوع</button></div>
    </form></div>
  );
}
