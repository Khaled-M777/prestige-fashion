import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Pager } from './ui.jsx';
import { printPage } from './print.js';

const M = { cash: 'كاش', card: 'كارت', wallet: 'محفظة', transfer: 'تحويل', credit: 'آجل' };
const ymd = (d) => d.toLocaleDateString('en-CA');
const addDays = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return d; };
const PRESETS = [
  ['today', 'اليوم', () => [ymd(new Date()), ymd(new Date())]],
  ['yesterday', 'امبارح', () => [ymd(addDays(-1)), ymd(addDays(-1))]],
  ['7', 'آخر 7 أيام', () => [ymd(addDays(-6)), ymd(new Date())]],
  ['30', 'آخر 30 يوم', () => [ymd(addDays(-29)), ymd(new Date())]],
  ['month', 'الشهر ده', () => { const n = new Date(); return [ymd(new Date(n.getFullYear(), n.getMonth(), 1)), ymd(n)]; }],
  ['pmonth', 'الشهر اللي فات', () => { const n = new Date(); return [ymd(new Date(n.getFullYear(), n.getMonth() - 1, 1)), ymd(new Date(n.getFullYear(), n.getMonth(), 0))]; }],
];
const dt = (v) => (v ? new Date(v).toLocaleString('ar-EG', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
const vname = (v) => (v ? [v.product, v.size, v.color].filter(Boolean).join(' · ') : '—');

// ---- أدوات مشتركة ----
function useData(path, query, enabled = true) {
  const [s, setS] = useState({ data: null, error: '', loading: true });
  const key = JSON.stringify([path, query, enabled]);
  useEffect(() => {
    if (!enabled) return undefined;
    let dead = false;
    setS((p) => ({ ...p, loading: true }));
    api(path, { query }).then((data) => !dead && setS({ data, error: '', loading: false })).catch((e) => !dead && setS({ data: null, error: e.message, loading: false }));
    return () => { dead = true; };
    // eslint-disable-next-line
  }, [key]);
  return s;
}

function Table({ head, rows, foot, empty = 'مفيش بيانات في الفترة دي.' }) {
  return (
    <div className="panel" style={{ overflowX: 'auto' }}>
      <table>
        <thead><tr>{head.map((h) => <th key={h}>{h}</th>)}</tr></thead>
        <tbody>
          {rows.map((r, i) => <tr key={i}>{r.map((c, j) => <td key={j}>{c}</td>)}</tr>)}
          {!rows.length && <tr><td colSpan={head.length} className="mut" style={{ textAlign: 'center' }}>{empty}</td></tr>}
        </tbody>
        {foot && rows.length > 0 && <tfoot><tr>{foot.map((c, j) => <td key={j}><b>{c}</b></td>)}</tr></tfoot>}
      </table>
    </div>
  );
}
const K = ({ label, value, sub, tone }) => (
  <div className="panel tile"><div className="mut small">{label}</div><div className="tile-v" style={tone ? { color: `var(--${tone})` } : undefined}>{value}</div>{sub && <div className="mut small">{sub}</div>}</div>
);
const Wrap = ({ s, children }) => (
  <>
    {s.error && <div className="err">{s.error}</div>}
    {s.loading && !s.data && <div className="mut">جاري التحميل...</div>}
    {s.data && children(s.data)}
  </>
);

// كل تقرير بيعرّف ملف التصدير (CSV) بتاعه عن طريق setExp
function useExp(setExp, head, rows, name) {
  const sig = JSON.stringify([head, rows, name]);
  useEffect(() => { setExp({ head, rows, name }); return () => setExp(null); /* eslint-disable-next-line */ }, [sig]);
}

// ---------------- التقارير ----------------
function Profit({ q, setExp }) {
  const s = useData('/reports/profit-loss', q);
  const d = s.data;
  const rows = d ? [['صافي المبيعات', d.net_sales], ['(المبيعات)', d.sales], ['(المرتجعات)', d.returns], ['تكلفة البضاعة', d.cogs], ['مجمل الربح', d.gross_profit], ['المصروفات', d.expenses], ...d.expenses_by_category.map((c) => ['  مصروفات: ' + c.name, c.total]), ['صافي الربح', d.net_profit]] : [];
  useExp(setExp, ['البند', 'المبلغ'], rows, 'الارباح-والخسائر');
  return (
    <Wrap s={s}>{(d) => (
      <>
        <div className="tiles">
          <K label="صافي المبيعات" value={money(d.net_sales)} sub={`مبيعات ${money(d.sales)} − مرتجعات ${money(d.returns)}`} />
          <K label="تكلفة البضاعة" value={money(d.cogs)} />
          <K label="مجمل الربح" value={money(d.gross_profit)} tone="ok" />
          <K label="المصروفات" value={money(d.expenses)} />
          <K label="صافي الربح" value={money(d.net_profit)} tone={Number(d.net_profit) >= 0 ? 'ok' : 'bad'} />
        </div>
        {d.lines_without_cost > 0 && <div className="hintbox">في {d.lines_without_cost} صنف اتباع من غير سعر تكلفة، فالربح ممكن يبقى أعلى من الحقيقي. حدّد التكلفة من صفحة المنتجات.</div>}
        <Table head={['المصروفات حسب التصنيف', 'المبلغ']} rows={d.expenses_by_category.map((c) => [c.name, money(c.total)])} foot={['الإجمالي', money(d.expenses)]} empty="مفيش مصروفات." />
      </>
    )}</Wrap>
  );
}

function Sales({ q, setExp, fin }) {
  const [g, setG] = useState('day');
  const s = useData('/reports/sales', { ...q, group_by: g });
  const d = s.data;
  const isM = g === 'method';
  const hasP = !isM && fin && d?.totals?.profit !== undefined;
  const head = isM ? ['طريقة الدفع', 'المستلم', 'المرتجع', 'الصافي'] : [{ day: 'اليوم', branch: 'الفرع', cashier: 'الكاشير' }[g], 'الفواتير', 'قبل الخصم', 'الخصم', 'المبيعات', 'المرتجعات', 'الصافي', ...(hasP ? ['التكلفة', 'الربح'] : [])];
  const body = d ? d.rows.map((r) => (isM ? [M[r.key] || r.key, r.received, r.refunded, r.net]
    : [r.label, r.invoices, r.subtotal, r.discount, r.sales, r.returns, r.net, ...(hasP ? [r.cogs, r.profit] : [])])) : [];
  const tot = d ? (isM ? ['الإجمالي', d.totals.received, d.totals.refunded, d.totals.net]
    : ['الإجمالي', d.totals.invoices, d.totals.subtotal, d.totals.discount, d.totals.sales, d.totals.returns, d.totals.net, ...(hasP ? [d.totals.cogs, d.totals.profit] : [])]) : null;
  useExp(setExp, head, d ? [...body, tot] : [], 'المبيعات');
  const fmt = (r) => r.map((c, i) => (i === 0 || (!isM && i === 1) ? c : money(c)));
  return (
    <>
      <div className="chips" style={{ marginBottom: 10 }}>
        {[['day', 'حسب اليوم'], ['branch', 'حسب الفرع'], ['cashier', 'حسب الكاشير'], ['method', 'حسب طريقة الدفع']].map(([k, n]) => <button key={k} className={'cp' + (g === k ? ' on' : '')} onClick={() => setG(k)}>{n}</button>)}
      </div>
      <Wrap s={s}>{() => (
        <>
          {!isM && <div className="tiles">
            <K label="عدد الفواتير" value={d.totals.invoices} />
            <K label="المبيعات" value={money(d.totals.sales)} sub={`خصومات ${money(d.totals.discount)}`} />
            <K label="المرتجعات" value={money(d.totals.returns)} />
            <K label="الصافي" value={money(d.totals.net)} tone="ok" />
            {hasP && <K label="الربح" value={money(d.totals.profit)} tone="ok" />}
          </div>}
          <Table head={head} rows={body.map(fmt)} foot={tot && fmt(tot)} />
        </>
      )}</Wrap>
    </>
  );
}

function Invoices({ q, branchSel, setExp }) {
  const [st, setSt] = useState('');
  const [num, setNum] = useState('');
  const [page, setPage] = useState(1);
  const [det, setDet] = useState(null);
  const [err, setErr] = useState('');
  const query = { from: q.from, to: q.to, branch_id: q.branch_id, status: st, number: num, per_page: 30, page };
  useEffect(() => { setPage(1); }, [q.from, q.to, q.branch_id, st, num]);
  const [dd, setDd] = useState(null);
  useEffect(() => {
    const t = setTimeout(() => api('/sales', { query }).then((r) => { setDd(r); setErr(''); }).catch((e) => setErr(e.message)), 250);
    return () => clearTimeout(t);
    // eslint-disable-next-line
  }, [JSON.stringify(query)]);
  const rows = dd ? dd.data : [];
  useExp(setExp, ['الرقم', 'الوقت', 'الكاشير', 'العميل', 'قبل الخصم', 'الخصم', 'الإجمالي', 'الحالة'],
    rows.map((s) => [s.number, dt(s.created_at), s.cashier || '', s.customer?.name || '', s.subtotal, s.discount_total, s.total, s.status === 'voided' ? 'ملغاة' : 'تمت']), 'الفواتير-صفحة-' + page);
  return (
    <>
      <div className="bar noprint" style={{ marginBottom: 8 }}>
        <input placeholder="رقم الفاتورة" dir="ltr" style={{ maxWidth: 200 }} value={num} onChange={(e) => setNum(e.target.value)} />
        <select style={{ width: 'auto' }} value={st} onChange={(e) => setSt(e.target.value)}><option value="">كل الحالات</option><option value="completed">تمت</option><option value="voided">ملغاة</option></select>
        <span className="mut small">{branchSel}</span>
      </div>
      {err && <div className="err">{err}</div>}
      <Table head={['الرقم', 'الوقت', 'الكاشير', 'العميل', 'الخصم', 'الإجمالي', 'الحالة', '']}
        rows={rows.map((s) => [s.number, dt(s.created_at), s.cashier || '—', s.customer?.name || '—', money(s.discount_total), <b key="t">{money(s.total)}</b>,
          s.status === 'voided' ? <span key="s" className="chip danger">ملغاة</span> : <span key="s" className="chip">تمت</span>,
          <button key="b" className="x noprint" onClick={() => api('/sales/' + s.id).then(setDet).catch((e) => setErr(e.message))}>تفاصيل</button>])} />
      <Pager meta={dd?.meta} onPage={setPage} />
      {det && (
        <Modal wide title={`فاتورة ${det.number}`} onClose={() => setDet(null)}>
          <div className="mut small" style={{ marginBottom: 8 }}>{dt(det.created_at)} · الكاشير: {det.cashier || '—'}{det.customer ? ` · العميل: ${det.customer.name}` : ''}{det.status === 'voided' ? ` · ملغاة (${det.void_reason || ''})` : ''}</div>
          <Table head={['الصنف', 'الكمية', 'السعر', 'الخصم', 'الإجمالي']} rows={det.items.map((i) => [vname(i.variant), i.quantity + (i.returned_quantity ? ` (مرتجع ${i.returned_quantity})` : ''), money(i.unit_price), money(i.discount), money(i.line_total)])}
            foot={['الإجمالي', '', '', money(det.discount_total), money(det.total)]} />
          <div className="bar">{det.payments.map((p, i) => <span key={i} className="chip">{M[p.method] || p.method}: {money(p.amount)}</span>)}{Number(det.change_due) > 0 && <span className="chip">الباقي: {money(det.change_due)}</span>}</div>
          {det.returns.length > 0 && <div className="hintbox">مرتجعات: {det.returns.map((r) => `${r.number} (${money(r.refund_total)} ${M[r.refund_method] || ''})`).join('، ')}</div>}
        </Modal>
      )}
    </>
  );
}

function Products({ q, setExp, fin }) {
  const [sort, setSort] = useState('qty');
  const [order, setOrder] = useState('desc');
  const s = useData('/reports/products', { ...q, sort, order, limit: 50 });
  const rows = s.data ? s.data.data : [];
  const head = ['الصنف', 'اتباع', 'مرتجع', 'الصافي (قطعة)', 'الإيراد', ...(fin ? ['الربح'] : [])];
  const body = rows.map((r) => [vname(r.variant), r.sold, r.returned, r.net_qty, r.revenue, ...(fin ? [r.profit] : [])]);
  useExp(setExp, head, body, 'الاصناف');
  return (
    <>
      <div className="bar noprint" style={{ marginBottom: 8 }}>
        <div className="chips">{[['qty', 'الكمية'], ['revenue', 'الإيراد'], ...(fin ? [['profit', 'الربح']] : [])].map(([k, n]) => <button key={k} className={'cp' + (sort === k ? ' on' : '')} onClick={() => setSort(k)}>حسب {n}</button>)}</div>
        <div className="chips">{[['desc', 'الأكثر'], ['asc', 'الأقل']].map(([k, n]) => <button key={k} className={'cp' + (order === k ? ' on' : '')} onClick={() => setOrder(k)}>{n}</button>)}</div>
      </div>
      <Wrap s={s}>{() => <Table head={head} rows={rows.map((r, i) => [vname(r.variant), r.sold, r.returned, r.net_qty, money(r.revenue), ...(fin ? [money(r.profit)] : [])])} />}</Wrap>
    </>
  );
}

function Expenses({ q, setExp }) {
  const s = useData('/reports/expenses', q);
  const d = s.data;
  const rows = d ? [...d.by_category.map((c) => ['تصنيف: ' + c.name, c.count, c.total]), ...d.by_branch.map((b) => ['فرع: ' + (b.name === 'general' ? 'عام' : b.name), '', b.total]), ...d.by_method.map((m) => ['دفع: ' + (M[m.method] || m.method), '', m.total])] : [];
  useExp(setExp, ['البند', 'العدد', 'المبلغ'], rows, 'المصروفات');
  return (
    <Wrap s={s}>{(d) => (
      <>
        <div className="tiles"><K label="إجمالي المصروفات" value={money(d.total)} /></div>
        <div className="dash-grid">
          <Table head={['حسب التصنيف', 'العدد', 'المبلغ']} rows={d.by_category.map((c) => [c.name, c.count, money(c.total)])} foot={['الإجمالي', '', money(d.total)]} />
          <div>
            <Table head={['حسب الفرع', 'المبلغ']} rows={d.by_branch.map((b) => [b.name === 'general' ? 'عام (مش على فرع)' : b.name, money(b.total)])} />
            <Table head={['حسب طريقة الدفع', 'المبلغ']} rows={d.by_method.map((m) => [M[m.method] || m.method, money(m.total)])} />
          </div>
        </div>
      </>
    )}</Wrap>
  );
}

function Stock({ setExp, fin }) {
  const [thr, setThr] = useState(3);
  const [days, setDays] = useState(30);
  const s = useData('/reports/stock', { low_threshold: thr, slow_days: days });
  const d = s.data;
  const rows = d ? [...d.low.map((r) => ['قليل', vname(r.variant), r.location?.name || '', r.quantity]), ...d.slow.map((r) => ['راكد', vname(r.variant), '', r.quantity])] : [];
  useExp(setExp, ['النوع', 'الصنف', 'المكان', 'الكمية'], rows, 'المخزون');
  return (
    <>
      <div className="bar noprint" style={{ marginBottom: 8 }}>
        <label className="mut small">حد النقص (قطع)</label><input type="number" min="0" style={{ width: 80 }} value={thr} onChange={(e) => setThr(Math.max(0, Number(e.target.value)))} />
        <label className="mut small">راكد لو ما اتباعش في (يوم)</label><input type="number" min="1" style={{ width: 80 }} value={days} onChange={(e) => setDays(Math.max(1, Number(e.target.value)))} />
      </div>
      <Wrap s={s}>{(d) => (
        <>
          <div className="tiles">
            <K label="إجمالي القطع في المخزون" value={d.total_units} />
            {d.stock_value !== undefined && fin && <K label="قيمة المخزون (بسعر التكلفة)" value={money(d.stock_value)} />}
            <K label="أصناف قليلة" value={d.low.length} tone={d.low.length ? 'bad' : undefined} />
            <K label="أصناف راكدة" value={d.slow.length} />
          </div>
          <div className="dash-grid">
            <Table head={['مخزون قليل', 'المكان', 'الكمية']} rows={d.low.map((r) => [vname(r.variant), r.location?.name || '—', <b key="q" style={{ color: r.quantity <= 0 ? 'var(--bad)' : undefined }}>{r.quantity}</b>])} empty="مفيش أصناف قليلة." />
            <Table head={[`راكد (من ${d.slow_days} يوم)`, 'الكمية']} rows={d.slow.map((r) => [vname(r.variant), r.quantity])} empty="مفيش أصناف راكدة." />
          </div>
        </>
      )}</Wrap>
    </>
  );
}

function Shifts({ q, setExp }) {
  const s = useData('/reports/shifts', q);
  const d = s.data;
  const head = ['الفرع', 'الكاشير', 'فُتحت', 'قُفلت', 'افتتاحي', 'المتوقع', 'الفعلي', 'الفرق'];
  const body = d ? d.rows.map((r) => [r.branch, r.cashier, dt(r.opened_at), dt(r.closed_at), r.opening_cash, r.expected_cash, r.closing_cash, r.difference]) : [];
  useExp(setExp, head, body, 'الورديات');
  const col = (v) => <b style={{ color: Number(v) < 0 ? 'var(--bad)' : Number(v) > 0 ? 'var(--ok)' : undefined }}>{money(v)}</b>;
  return (
    <Wrap s={s}>{(d) => (
      <>
        <div className="tiles">
          <K label="الورديات المقفولة" value={d.totals.shifts} />
          <K label="إجمالي العجز" value={money(d.totals.shortage)} tone={Number(d.totals.shortage) < 0 ? 'bad' : undefined} />
          <K label="إجمالي الزيادة" value={money(d.totals.overage)} tone={Number(d.totals.overage) > 0 ? 'ok' : undefined} />
          <K label="صافي الفروقات" value={money(d.totals.net_difference)} />
        </div>
        <Table head={head} rows={d.rows.map((r) => [r.branch, r.cashier, dt(r.opened_at), dt(r.closed_at), money(r.opening_cash), money(r.expected_cash), money(r.closing_cash), col(r.difference)])} />
      </>
    )}</Wrap>
  );
}

function Debts({ setExp }) {
  const s = useData('/reports/debts', { limit: 100 });
  const d = s.data;
  const rows = d ? [...d.customers.map((c) => ['عميل', c.name, c.phone || '', c.balance]), ...d.suppliers.map((c) => ['مورد', c.name, c.phone || '', c.balance])] : [];
  useExp(setExp, ['النوع', 'الاسم', 'التليفون', 'الرصيد'], rows, 'المديونيات');
  return (
    <Wrap s={s}>{(d) => (
      <>
        <div className="tiles">
          <K label="لينا عند العملاء" value={money(d.receivable_total)} tone="ok" />
          <K label="علينا للموردين" value={money(d.payable_total)} tone={Number(d.payable_total) ? 'bad' : undefined} />
          <K label="الصافي" value={money(d.net_position)} />
        </div>
        <div className="dash-grid">
          <Table head={['العملاء المدينين', 'التليفون', 'الرصيد']} rows={d.customers.map((c) => [c.name, c.phone || '—', money(c.balance)])} empty="مفيش مديونيات على عملاء." />
          <Table head={['الموردين (علينا)', 'التليفون', 'الرصيد']} rows={d.suppliers.map((c) => [c.name, c.phone || '—', money(c.balance)])} empty="مفيش مستحقات للموردين." />
        </div>
      </>
    )}</Wrap>
  );
}

function VatReport({ q, setExp }) {
  const s = useData('/reports/tax', q);
  const d = s.data;
  const head = ['اليوم', 'المبيعات', 'المرتجعات', 'الصافي', 'ضريبة المبيعات', 'ضريبة المرتجعات', 'صافي الضريبة', 'الصافي قبل الضريبة'];
  const row = (r) => [r.sales, r.returns, r.net_sales, r.tax, r.tax_returned, r.net_tax, r.net_sales_excl_tax];
  useExp(setExp, head, d ? [...d.rows.map((r) => [r.day, ...row(r)]), ['الإجمالي', ...row(d.totals)]] : [], 'ضريبة-القيمة-المضافة');
  return (
    <Wrap s={s}>{(d) => (
      <>
        <div className="tiles">
          <K label="صافي المبيعات (شامل الضريبة)" value={money(d.totals.net_sales)} />
          <K label="صافي الضريبة المستحقة" value={money(d.totals.net_tax)} tone="bad" sub={`ضريبة المبيعات ${money(d.totals.tax)} − المرتجعات ${money(d.totals.tax_returned)}`} />
          <K label="الصافي قبل الضريبة" value={money(d.totals.net_sales_excl_tax)} />
        </div>
        <div className="hintbox">الحسابات على الفواتير اللي اتعملت والضريبة مفعّلة. الفواتير القديمة قبل التفعيل ما فيهاش ضريبة.</div>
        <Table head={head} rows={d.rows.map((r) => [r.day, ...row(r).map(money)])} foot={['الإجمالي', ...row(d.totals).map(money)]} />
      </>
    )}</Wrap>
  );
}

const SERVER = [['sales', 'الفواتير (ملف)', true], ['sale_items', 'الأصناف المباعة بالتفصيل', true], ['expenses', 'المصروفات', true], ['products', 'المنتجات والتكلفة', false], ['stock', 'أرصدة المخزون', false], ['customers', 'العملاء وأرصدتهم', false], ['suppliers', 'الموردين وأرصدتهم', false]];
function Exports({ q }) {
  const { has } = useAuth();
  const NEED = { expenses: 'expenses', customers: 'customers', suppliers: 'suppliers' };
  const [busy, setBusy] = useState('');
  const [err, setErr] = useState('');
  const go = async (t, dated) => {
    setBusy(t); setErr('');
    try {
      const res = await api('/exports/' + t, { query: dated ? { from: q.from, to: q.to, branch_id: q.branch_id } : {}, raw: true });
      if (!res.ok) { const j = await res.json().catch(() => ({})); throw new Error(j.message || 'تعذر التصدير'); }
      const url = URL.createObjectURL(await res.blob());
      const a = document.createElement('a'); a.href = url; a.download = `${t}-${q.from}_${q.to}.csv`; a.click(); URL.revokeObjectURL(url);
    } catch (e) { setErr(e.message); } finally { setBusy(''); }
  };
  return (
    <>
      <div className="hintbox">الملفات دي CSV بتفتح في Excel بالعربي. اللي عليه «بالفترة» بيتحدد بالتاريخ والفرع فوق.</div>
      {err && <div className="err">{err}</div>}
      <div className="tiles">
        {SERVER.filter(([t]) => !NEED[t] || has(NEED[t])).map(([t, n, dated]) => (
          <button key={t} className="panel tile tile-btn" disabled={!!busy} onClick={() => go(t, dated)}>
            <b>{n}</b><span className="mut small">{dated ? 'بالفترة المختارة' : 'الوضع الحالي'}</span><span className="small">{busy === t ? 'جاري التحميل...' : '⬇ تحميل CSV'}</span>
          </button>
        ))}
      </div>
    </>
  );
}

// ---------------- الصفحة ----------------
const LIST = [
  { g: 'المالية', items: [['profit', 'الأرباح والخسائر', 'fin'], ['expenses', 'المصروفات', ''], ['debts', 'المديونيات', 'fin'], ['tax', 'ضريبة القيمة المضافة', 'fin'], ['shifts', 'الورديات وفروقات الكاش', '']] },
  { g: 'المبيعات', items: [['sales', 'تقرير المبيعات', ''], ['invoices', 'الفواتير', ''], ['products', 'الأصناف الأكثر/الأقل مبيعاً', '']] },
  { g: 'المخزون', items: [['stock', 'المخزون (قليل / راكد / قيمة)', '']] },
  { g: 'أخرى', items: [['exports', 'تصدير ملفات Excel', 'export']] },
];
const DATED = new Set(['tax', 'profit', 'expenses', 'shifts', 'sales', 'invoices', 'products', 'exports']);

const csv = (head, rows) => '﻿' + [head, ...rows].map((r) => r.map((c) => `"${String(c ?? '').replace(/"/g, '""')}"`).join(',')).join('\r\n');

export default function Reports() {
  const { user, can, has } = useAuth();
  const fin = user.is_owner || can('reports.financial');
  const exportOk = can('reports.export');
  const [tab, setTab] = useState('sales');
  const [preset, setPreset] = useState('7');
  const [range, setRange] = useState(PRESETS[2][2]());
  const [branch, setBranch] = useState('');
  const [branches, setBranches] = useState([]);
  const [exp, setExp] = useState(null);
  const setExpS = useCallback((v) => setExp(v), []);
  useEffect(() => { api('/branches').then(setBranches).catch(() => setBranches(user.branches || [])); }, [user.branches]);

  const featureOk = (k) => (k === 'expenses' ? has('expenses') : k === 'debts' ? has('customers') || has('suppliers') : true);
  const groups = useMemo(() => LIST.map((g) => ({ ...g, items: g.items.filter(([k, , need]) => featureOk(k) && (need === 'fin' ? fin : need === 'export' ? exportOk : true)) })).filter((g) => g.items.length), [fin, exportOk]);
  const title = groups.flatMap((g) => g.items).find(([k]) => k === tab)?.[1] || '';
  const q = { from: range[0], to: range[1], branch_id: branch };
  const branchName = branch ? branches.find((b) => String(b.id) === String(branch))?.name : 'كل الفروع';

  const pick = (p) => { setPreset(p[0]); setRange(p[2]()); };
  const [printErr, setPrintErr] = useState('');
  const print = () => { setPrintErr(''); printPage('a4').catch((e) => setPrintErr(e.message)); };
  const download = () => {
    const blob = new Blob([csv(exp.head, exp.rows)], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob); const a = document.createElement('a');
    a.href = url; a.download = `${exp.name}-${range[0]}_${range[1]}.csv`; a.click(); URL.revokeObjectURL(url);
  };
  const common = { q, setExp: setExpS, fin };

  return (
    <div className="page">
      <div className="bar noprint">
        <h2 style={{ margin: 0 }}>التقارير</h2>
        <span className="grow" />
        <button disabled={!exp || !exp.rows.length || !exportOk} onClick={download} title={exportOk ? '' : 'محتاج صلاحية تصدير التقارير'}>⬇ تصدير Excel (CSV)</button>
        <button onClick={print}>طباعة</button>
      </div>
      {printErr && <div className="err noprint">{printErr}</div>}
      <div className="rep-grid">
        <nav className="panel rep-nav noprint">
          {groups.map((g) => (
            <div key={g.g}>
              <div className="sb-title">{g.g}</div>
              {g.items.map(([k, n]) => <button key={k} className={'role-item' + (tab === k ? ' on' : '')} onClick={() => setTab(k)}><b>{n}</b></button>)}
            </div>
          ))}
        </nav>
        <div style={{ minWidth: 0 }}>
          {DATED.has(tab) && (
            <div className="panel noprint rep-filter">
              <div className="chips">{PRESETS.map((p) => <button key={p[0]} className={'cp' + (preset === p[0] ? ' on' : '')} onClick={() => pick(p)}>{p[1]}</button>)}</div>
              <div className="rep-fields">
              <div className="field" style={{ margin: 0 }}><label>من</label><input type="date" value={range[0]} max={range[1]} onChange={(e) => { setPreset('c'); setRange([e.target.value, range[1]]); }} /></div>
              <div className="field" style={{ margin: 0 }}><label>إلى</label><input type="date" value={range[1]} min={range[0]} onChange={(e) => { setPreset('c'); setRange([range[0], e.target.value]); }} /></div>
              <div className="field" style={{ margin: 0 }}><label>الفرع</label>
                <select value={branch} onChange={(e) => setBranch(e.target.value)}><option value="">كل الفروع</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>
              </div>
              </div>
            </div>
          )}
          <div className="rep-title"><h3 style={{ margin: '4px 0 10px' }}>{title}</h3>{DATED.has(tab) && tab !== 'exports' && <span className="mut small">{range[0]} → {range[1]} · {branchName}</span>}</div>
          {tab === 'profit' && <Profit {...common} />}
          {tab === 'sales' && <Sales {...common} />}
          {tab === 'invoices' && <Invoices {...common} branchSel={branchName} />}
          {tab === 'products' && <Products {...common} />}
          {tab === 'expenses' && <Expenses {...common} />}
          {tab === 'stock' && <Stock {...common} />}
          {tab === 'shifts' && <Shifts {...common} />}
          {tab === 'debts' && <Debts {...common} />}
          {tab === 'tax' && <VatReport {...common} />}
          {tab === 'exports' && <Exports q={q} />}
        </div>
      </div>
    </div>
  );
}
