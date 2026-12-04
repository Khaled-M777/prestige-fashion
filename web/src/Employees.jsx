import React, { useCallback, useEffect, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm } from './ui.jsx';

// الموظفين (منفصلين عن حسابات الدخول): البيانات، المرتبات والسلف، والحضور لو مفعّل من الإعدادات
const TYPES = { salary: 'صرف مرتب', advance: 'سلفة', deduction: 'خصم', bonus: 'مكافأة' };
const METHODS = { cash: 'كاش', card: 'كارت', wallet: 'محفظة', transfer: 'تحويل' };
const STATUS = { present: 'حاضر', absent: 'غايب', leave: 'إجازة' };
const thisMonth = () => new Date().toLocaleDateString('en-CA').slice(0, 7);
const today = () => new Date().toLocaleDateString('en-CA');
const tm = (v) => (v ? new Date(v).toLocaleTimeString('ar-EG', { hour: '2-digit', minute: '2-digit' }) : '—');
const n = (v) => Number(v || 0);

const EMPTY = { name: '', phone: '', branch_id: '', job_title: '', salary: '', hired_on: '', address: '', national_id: '', notes: '', is_active: true };

function EmployeeForm({ row, branches, onClose, onSaved }) {
  const [f, setF] = useState(row ? Object.fromEntries(Object.entries({ ...EMPTY, ...row }).map(([k, v]) => [k, v ?? ''])) : { ...EMPTY, branch_id: branches[0]?.id || '' });
  const [more, setMore] = useState(!!row);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const save = async () => {
    setBusy(true); setError('');
    const t = (v) => (String(v).trim() || null);
    const body = {
      name: f.name.trim(), phone: f.phone.trim(), branch_id: f.branch_id ? Number(f.branch_id) : null,
      job_title: t(f.job_title), salary: f.salary === '' ? 0 : Number(f.salary), hired_on: t(f.hired_on),
      address: t(f.address), national_id: t(f.national_id), notes: t(f.notes), is_active: !!f.is_active,
    };
    try { await api(row ? `/employees/${row.id}` : '/employees', { method: row ? 'PUT' : 'POST', body }); onSaved(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title={row ? 'تعديل بيانات الموظف' : 'موظف جديد'} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.name.trim() || !f.phone.trim()} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="g2">
        <div className="field"><label>الاسم *</label><input value={f.name} onChange={(e) => set('name', e.target.value)} autoFocus /></div>
        <div className="field"><label>التليفون *</label><input dir="ltr" style={{ textAlign: 'right' }} value={f.phone} onChange={(e) => set('phone', e.target.value)} /></div>
      </div>
      <div className="g2">
        <div className="field"><label>الفرع</label>
          <select value={f.branch_id} onChange={(e) => set('branch_id', e.target.value)}>
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </select></div>
        <div className="field"><label>المرتب الشهري</label><input type="number" min="0" step="0.01" dir="ltr" value={f.salary} onChange={(e) => set('salary', e.target.value)} /></div>
      </div>
      {!more ? <button type="button" className="mini" onClick={() => setMore(true)}>+ بيانات إضافية (اختياري)</button> : (
        <>
          <div className="g2">
            <div className="field"><label>الوظيفة</label><input value={f.job_title} placeholder="بائع، كاشير، أمن..." onChange={(e) => set('job_title', e.target.value)} /></div>
            <div className="field"><label>تاريخ التعيين</label><input type="date" value={f.hired_on} onChange={(e) => set('hired_on', e.target.value)} /></div>
          </div>
          <div className="g2">
            <div className="field"><label>الرقم القومي</label><input dir="ltr" value={f.national_id} onChange={(e) => set('national_id', e.target.value)} /></div>
            <div className="field"><label>العنوان</label><input value={f.address} onChange={(e) => set('address', e.target.value)} /></div>
          </div>
          <div className="field"><label>ملاحظات</label><input value={f.notes} onChange={(e) => set('notes', e.target.value)} /></div>
          {row && <label className="chk"><input type="checkbox" checked={!!f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> لسه شغال</label>}
        </>
      )}
    </Modal>
  );
}

function EntryForm({ emp, month, settings, onClose, onSaved }) {
  const [f, setF] = useState({ type: 'advance', amount: '', method: 'cash', from_drawer: false, entry_date: today(), period: month, note: '' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const out = f.type !== 'deduction';
  useEffect(() => { if (f.type === 'salary' && !f.amount && n(emp.month?.remaining) > 0) set('amount', String(n(emp.month.remaining))); }, [f.type]); // eslint-disable-line react-hooks/exhaustive-deps
  const save = async () => {
    setBusy(true); setError('');
    try {
      await api(`/employees/${emp.id}/payroll`, { method: 'POST', body: {
        type: f.type, amount: Number(f.amount), period: f.period, entry_date: f.entry_date, note: f.note.trim() || null,
        ...(out ? { method: f.method, from_drawer: f.method === 'cash' && !!f.from_drawer } : {}),
      } });
      onSaved();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  return (
    <Modal title={`${emp.name}: تسجيل حركة`} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !(Number(f.amount) > 0)} onClick={save}>{busy ? '...' : 'تسجيل'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="chips" style={{ marginBottom: 10 }}>
        {Object.entries(TYPES).map(([k, v]) => <button key={k} type="button" className={'cp' + (f.type === k ? ' on' : '')} onClick={() => set('type', k)}>{v}</button>)}
      </div>
      <div className="g2">
        <div className="field"><label>المبلغ</label><input type="number" min="0" step="0.01" dir="ltr" value={f.amount} onChange={(e) => set('amount', e.target.value)} autoFocus /></div>
        <div className="field"><label>على شهر</label><input type="month" value={f.period} onChange={(e) => set('period', e.target.value)} /></div>
      </div>
      {out && (
        <div className="g2">
          <div className="field"><label>طريقة الدفع</label>
            <select value={f.method} onChange={(e) => set('method', e.target.value)}>{Object.entries(METHODS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></div>
          <div className="field"><label>التاريخ</label><input type="date" value={f.entry_date} onChange={(e) => set('entry_date', e.target.value)} /></div>
        </div>
      )}
      {out && f.method === 'cash' && <label className="chk"><input type="checkbox" checked={f.from_drawer} onChange={(e) => set('from_drawer', e.target.checked)} /> اتدفع من درج الوردية (بيقلّل نقدية الدرج)</label>}
      <div className="field"><label>ملاحظة</label><input value={f.note} onChange={(e) => set('note', e.target.value)} /></div>
      <div className="hint">{out
        ? (settings.payroll_expense ? 'هيتسجّل كمصروف «مرتبات وسلف» تلقائي.' : 'مش هيتسجّل في المصروفات (تقدر تفعّلها من الإعدادات).')
        : 'الخصم بيقلّل المستحق للموظف ومش بيطلع فلوس.'}</div>
    </Modal>
  );
}

function Details({ id, month, settings, canManage, onClose, onChanged }) {
  const [d, setD] = useState(null);
  const [error, setError] = useState('');
  const [del, setDel] = useState(null);
  const load = useCallback(() => api(`/employees/${id}`, { query: { month } }).then(setD).catch((e) => setError(e.message)), [id, month]);
  useEffect(() => { load(); }, [load]);
  if (!d) return <Modal title="..." onClose={onClose}>{error ? <div className="err">{error}</div> : <div className="mut">...</div>}</Modal>;
  const s = d.summary;
  return (
    <Modal wide title={`${d.name}${d.job_title ? ' · ' + d.job_title : ''}`} onClose={onClose}>
      <div className="mut small" style={{ marginBottom: 10 }}><span dir="ltr">{d.phone}</span>{d.branch ? ` · ${d.branch}` : ''}{d.hired_on ? ` · من ${d.hired_on}` : ''}</div>
      <div className="emp-sum">
        <div><span>الأساسي</span><b>{money(s.base)}</b></div>
        <div><span>+ مكافآت</span><b>{money(s.bonus)}</b></div>
        <div><span>− خصومات</span><b>{money(s.deduction)}</b></div>
        <div><span>− سلف</span><b>{money(s.advance)}</b></div>
        <div><span>− اتصرف</span><b>{money(s.salary_paid)}</b></div>
        <div className="hl"><span>الباقي له</span><b>{money(s.remaining)}</b></div>
      </div>
      <h3>حركات شهر {month}</h3>
      {d.entries.length === 0 ? <div className="mut">مفيش حركات الشهر ده.</div> : (
        <table>
          <thead><tr><th>التاريخ</th><th>النوع</th><th>المبلغ</th><th>الدفع</th><th>ملاحظة</th><th /></tr></thead>
          <tbody>{d.entries.map((e) => (
            <tr key={e.id}>
              <td>{e.entry_date}</td>
              <td>{TYPES[e.type]}</td>
              <td><b>{money(e.amount)}</b></td>
              <td className="small">{e.method ? METHODS[e.method] : '—'}{e.from_drawer ? ' · من الدرج' : ''}{e.as_expense ? ' · مصروف' : ''}</td>
              <td className="small">{e.note || ''}</td>
              <td>{canManage && <button className="x danger" onClick={() => setDel(e)}>حذف</button>}</td>
            </tr>
          ))}</tbody>
        </table>
      )}
      {settings.attendance && d.attendance && (
        <>
          <h3>الحضور ({d.attendance.filter((a) => a.status === 'present').length} يوم)</h3>
          {d.attendance.length === 0 ? <div className="mut">مفيش تسجيل حضور الشهر ده.</div> : (
            <table><tbody>{d.attendance.map((a) => (
              <tr key={a.id}><td>{a.date}</td><td>{STATUS[a.status]}</td><td dir="ltr">{tm(a.check_in)} - {tm(a.check_out)}</td><td>{a.hours != null ? `${a.hours} ساعة` : ''}</td></tr>
            ))}</tbody></table>
          )}
        </>
      )}
      {del && <Confirm danger text={`حذف ${TYPES[del.type]} ${money(del.amount)}؟${del.as_expense ? ' (المصروف المرتبط هيتحذف كمان)' : ''}`} confirmLabel="حذف"
        onNo={() => setDel(null)} onYes={async () => { try { await api(`/payroll/${del.id}`, { method: 'DELETE' }); setDel(null); load(); onChanged(); } catch (e) { setError(e.message); setDel(null); } }} />}
      {error && <div className="err">{error}</div>}
    </Modal>
  );
}

function AttendanceView({ branches }) {
  const [date, setDate] = useState(today());
  const [branch, setBranch] = useState('');
  const [rows, setRows] = useState([]);
  const [error, setError] = useState('');
  const load = useCallback(() => api('/attendance', { query: { date, branch_id: branch } }).then((r) => { setRows(r.data); setError(''); }).catch((e) => setError(e.message)), [date, branch]);
  useEffect(() => { load(); }, [load]);
  const mark = async (emp, action) => {
    try {
      const r = await api('/attendance', { method: 'POST', body: { employee_id: emp.id, date, action } });
      setRows((rs) => rs.map((x) => (x.employee.id === emp.id ? { ...x, record: r.record } : x)));
    } catch (e) { setError(e.message); }
  };
  const isToday = date === today();
  return (
    <div>
      <div className="bar">
        <input type="date" value={date} max={today()} onChange={(e) => setDate(e.target.value)} style={{ width: 'auto' }} />
        {branches.length > 1 && <select value={branch} onChange={(e) => setBranch(e.target.value)} style={{ width: 'auto' }}><option value="">كل الفروع</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>}
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel"><table>
        <thead><tr><th>الموظف</th><th>الحالة</th><th>حضور</th><th>انصراف</th><th /></tr></thead>
        <tbody>{rows.map(({ employee: e, record: r }) => (
          <tr key={e.id}>
            <td>{e.name}{e.job_title && <div className="mut small">{e.job_title}</div>}</td>
            <td>{r ? <span className={'chip' + (r.status === 'absent' ? ' danger' : '')}>{STATUS[r.status]}</span> : <span className="mut small">لسه</span>}</td>
            <td dir="ltr">{tm(r?.check_in)}</td>
            <td dir="ltr">{tm(r?.check_out)}</td>
            <td style={{ whiteSpace: 'nowrap', textAlign: 'end' }}>
              {isToday && !r?.check_in && <button className="primary mini" onClick={() => mark(e, 'in')}>حضور</button>}
              {isToday && r?.check_in && !r?.check_out && <button className="mini" onClick={() => mark(e, 'out')}>انصراف</button>}
              {!r?.check_in && <button className="x" onClick={() => mark(e, 'absent')}>غياب</button>}
              {!r?.check_in && <button className="x" onClick={() => mark(e, 'leave')}>إجازة</button>}
              {r && <button className="x danger" onClick={() => mark(e, 'clear')} title="مسح التسجيل">↺</button>}
            </td>
          </tr>
        ))}</tbody>
      </table>{!rows.length && <div className="mut" style={{ padding: 12 }}>مفيش موظفين شغالين. ضيف موظفين الأول.</div>}</div>
    </div>
  );
}

export default function Employees() {
  const { user, can } = useAuth();
  const canManage = can('employees.manage');
  const [view, setView] = useState('list');
  const [month, setMonth] = useState(thisMonth());
  const [search, setSearch] = useState('');
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [form, setForm] = useState(null); // 'new' | row
  const [entry, setEntry] = useState(null);
  const [open, setOpen] = useState(null);
  const [del, setDel] = useState(null);
  const branches = user.branches || [];

  const load = useCallback(() => api('/employees', { query: { month, search: search.trim() } }).then((r) => { setData(r); setError(''); }).catch((e) => setError(e.message)), [month, search]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);

  const settings = data?.settings || {};
  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>الموظفين والمرتبات</h2>
        <span className="grow" />
        {canManage && view === 'list' && <button className="primary" onClick={() => setForm('new')}>+ موظف جديد</button>}
      </div>
      {settings.attendance && can('employees.attendance') && (
        <div className="chips" style={{ marginBottom: 12 }}>
          <button className={'cp' + (view === 'list' ? ' on' : '')} onClick={() => setView('list')}>المرتبات</button>
          <button className={'cp' + (view === 'att' ? ' on' : '')} onClick={() => setView('att')}>الحضور والانصراف</button>
        </div>
      )}
      {view === 'att' ? <AttendanceView branches={branches} /> : (
        <>
          <div className="bar">
            <input placeholder="بحث بالاسم أو الرقم أو الوظيفة" value={search} onChange={(e) => setSearch(e.target.value)} style={{ maxWidth: 260 }} />
            <label className="small mut" htmlFor="emp-month">شهر</label>
            <input id="emp-month" type="month" value={month} onChange={(e) => setMonth(e.target.value || thisMonth())} style={{ width: 'auto' }} />
          </div>
          {error && <div className="err">{error}</div>}
          {data && (
            <div className="emp-kpis">
              <div><span>موظفين شغالين</span><b>{data.summary.employees}</b></div>
              <div><span>إجمالي المرتبات</span><b>{money(data.summary.salaries)}</b></div>
              <div><span>اتصرف الشهر ده</span><b>{money(data.summary.paid)}</b></div>
              <div><span>الباقي عليك</span><b>{money(data.summary.remaining)}</b></div>
            </div>
          )}
          <div className="panel"><table>
            <thead><tr><th>الموظف</th><th>الفرع</th><th>المرتب</th><th>سلف</th><th>خصم/مكافأة</th><th>الباقي له</th><th /></tr></thead>
            <tbody>{(data?.data || []).map((e) => (
              <tr key={e.id} style={e.is_active ? undefined : { opacity: 0.55 }}>
                <td><button className="linkish" onClick={() => setOpen(e.id)}>{e.name}</button>{e.job_title && <div className="mut small">{e.job_title}</div>}<div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{e.phone}</div></td>
                <td>{e.branch || '—'}</td>
                <td>{money(e.salary)}</td>
                <td>{n(e.month.advance) ? money(e.month.advance) : '—'}</td>
                <td className="small">{n(e.month.deduction) ? '−' + money(e.month.deduction) : ''}{n(e.month.deduction) && n(e.month.bonus) ? ' / ' : ''}{n(e.month.bonus) ? '+' + money(e.month.bonus) : ''}{!n(e.month.deduction) && !n(e.month.bonus) ? '—' : ''}</td>
                <td><b>{money(e.month.remaining)}</b></td>
                <td style={{ whiteSpace: 'nowrap', textAlign: 'end' }}>
                  {canManage && e.is_active && <button className="mini" onClick={() => setEntry(e)}>سلفة / صرف</button>}
                  {canManage && <button className="x" onClick={() => setForm(e)}>تعديل</button>}
                  {canManage && <button className="x danger" onClick={() => setDel(e)}>حذف</button>}
                </td>
              </tr>
            ))}</tbody>
          </table>
          {data && !data.data.length && <div className="mut" style={{ padding: 14 }}>{search ? 'مفيش نتايج.' : 'لسه مفيش موظفين. الاسم والتليفون بس هما الإجباري.'}</div>}
          </div>
          <div className="hint" style={{ marginTop: 8 }}>
            الموظفين هنا غير حسابات الدخول للسيستم (دي في «المستخدمين»).
            {settings.payroll_expense ? ' المرتبات والسلف بتتسجّل مصروفات تلقائي.' : ' المرتبات مش بتتسجّل مصروفات (تقدر تفعّلها من الإعدادات).'}
          </div>
        </>
      )}
      {form && <EmployeeForm row={form === 'new' ? null : form} branches={branches} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} />}
      {entry && <EntryForm emp={entry} month={month} settings={settings} onClose={() => setEntry(null)} onSaved={() => { setEntry(null); load(); }} />}
      {open && <Details id={open} month={month} settings={settings} canManage={canManage} onClose={() => setOpen(null)} onChanged={load} />}
      {del && <Confirm danger text={`حذف ${del.name}؟ سجل مرتباته بيفضل محفوظ في المصروفات.`} confirmLabel="حذف"
        onNo={() => setDel(null)} onYes={async () => { try { await api(`/employees/${del.id}`, { method: 'DELETE' }); setDel(null); load(); } catch (e) { setError(e.message); setDel(null); } }} />}
    </div>
  );
}
