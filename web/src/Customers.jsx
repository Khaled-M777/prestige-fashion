import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';

export default function Customers() {
  const { can } = useAuth();
  const [list, setList] = useState([]);
  const [s, setS] = useState('');
  const [debt, setDebt] = useState(null);
  const [form, setForm] = useState(null);
  const [pay, setPay] = useState(null);
  const [error, setError] = useState('');

  const load = useCallback(() => {
    api('/customers', { query: { search: s, per_page: 50 } })
      .then((r) => { setList(r.data); setDebt(r.meta?.total_debt); setError(''); }).catch((e) => setError(e.message));
  }, [s]);
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);

  return (
    <div className="page">
      <h2>العملاء</h2>
      <div className="bar">
        <input placeholder="بحث بالاسم أو التليفون" value={s} onChange={(e) => setS(e.target.value)} style={{ maxWidth: 280 }} />
        {can('customers.manage') && <button className="primary" onClick={() => setForm({ name: '', phone: '', credit_limit: '' })}>عميل جديد</button>}
        {debt != null && <span className="mut">إجمالي المديونيات: <b>{money(debt)}</b></span>}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel"><table>
        <thead><tr><th>الاسم</th><th>التليفون</th><th>الرصيد (مديونية)</th><th /></tr></thead>
        <tbody>
          {list.map((c) => (
            <tr key={c.id}>
              <td>{c.name}</td><td dir="ltr" style={{ textAlign: 'start' }}>{c.phone}</td>
              <td style={{ color: Number(c.balance) > 0 ? 'var(--bad)' : undefined }}>{money(c.balance)}</td>
              <td>{can('customers.collect') && Number(c.balance) > 0 && <button onClick={() => setPay(c)}>تحصيل</button>}</td>
            </tr>
          ))}
          {!list.length && <tr><td colSpan="4" className="mut">مفيش عملاء.</td></tr>}
        </tbody>
      </table></div>
      {form && <CustomerForm init={form} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} />}
      {pay && <PayModal c={pay} onClose={() => setPay(null)} onSaved={() => { setPay(null); load(); }} />}
    </div>
  );
}

function CustomerForm({ init, onClose, onSaved }) {
  const [f, setF] = useState(init);
  const [error, setError] = useState('');
  const submit = async (e) => {
    e.preventDefault(); setError('');
    try {
      await api('/customers', { method: 'POST', body: { name: f.name, phone: f.phone || undefined, credit_limit: f.credit_limit === '' ? undefined : Number(f.credit_limit) } });
      onSaved();
    } catch (err) { setError(err.message); }
  };
  return (
    <div className="modal"><form className="card" onSubmit={submit}>
      <h1>عميل جديد</h1>{error && <div className="err">{error}</div>}
      <div className="field"><label>الاسم</label><input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} required autoFocus /></div>
      <div className="field"><label>التليفون</label><input value={f.phone} onChange={(e) => setF({ ...f, phone: e.target.value })} dir="ltr" /></div>
      <div className="field"><label>حد الائتمان للآجل (اختياري)</label><input type="number" min="0" value={f.credit_limit} onChange={(e) => setF({ ...f, credit_limit: e.target.value })} dir="ltr" /></div>
      <div className="actions"><button className="primary">حفظ</button><button type="button" onClick={onClose}>إلغاء</button></div>
    </form></div>
  );
}

function PayModal({ c, onClose, onSaved }) {
  const [amount, setAmount] = useState(c.balance);
  const [method, setMethod] = useState('cash');
  const [error, setError] = useState('');
  const submit = async (e) => {
    e.preventDefault(); setError('');
    try { await api(`/customers/${c.id}/payments`, { method: 'POST', body: { amount: Number(amount), method } }); onSaved(); }
    catch (err) { setError(err.message); }
  };
  return (
    <div className="modal"><form className="card" onSubmit={submit}>
      <h1>تحصيل من {c.name}</h1><p className="mut">المديونية: {money(c.balance)}</p>{error && <div className="err">{error}</div>}
      <div className="field"><label>المبلغ</label><input type="number" min="0.01" step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} dir="ltr" autoFocus /></div>
      <div className="field"><select value={method} onChange={(e) => setMethod(e.target.value)}>
        <option value="cash">كاش</option><option value="card">كارت</option><option value="wallet">محفظة</option><option value="transfer">تحويل</option></select></div>
      <div className="actions"><button className="primary">تحصيل</button><button type="button" onClick={onClose}>إلغاء</button></div>
    </form></div>
  );
}
