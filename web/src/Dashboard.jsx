import React, { useEffect, useMemo, useState } from 'react';
import { api, money, getBranch } from './api.js';
import { useAuth } from './AuthContext.jsx';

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
const SAVE_KEY = 'pos_dash_range';
const loadRange = () => {
  try {
    const s = JSON.parse(localStorage.getItem(SAVE_KEY) || 'null');
    const p = s && PRESETS.find((x) => x[0] === s.preset);
    if (p) return { preset: p[0], range: p[2]() };
    if (s && s.preset === 'c' && Array.isArray(s.range) && s.range.length === 2) return s;
  } catch { /* تخزين المتصفح مش متاح */ }
  return { preset: 'today', range: PRESETS[0][2]() };
};

const dayLabel = (d) => new Date(d + 'T12:00:00').toLocaleDateString('ar-EG', { weekday: 'short', day: 'numeric' });
const monthLabel = (m) => new Date(m + '-15T12:00:00').toLocaleDateString('ar-EG', { month: 'short', year: '2-digit' });
const fmtDate = (d) => new Date(d + 'T12:00:00').toLocaleDateString('ar-EG', { day: 'numeric', month: 'long', year: 'numeric' });
const nm = (v) => (v ? [v.product, v.size, v.color].filter(Boolean).join(' · ') : '—');

function Tile({ label, value, sub, tone }) {
  return (
    <div className="panel tile">
      <div className="mut small">{label}</div>
      <div className="tile-v" style={tone ? { color: `var(--${tone})` } : undefined}>{value}</div>
      {sub && <div className="mut small">{sub}</div>}
    </div>
  );
}

// أعمدة المبيعات: يوم بيوم، ولو الفترة أطول من شهرين بتتجمع بالشهر
function Bars({ rows }) {
  const cols = useMemo(() => {
    if (rows.length <= 62) return rows.map((r) => ({ key: r.key, label: dayLabel(r.key), sales: Number(r.net), invoices: r.invoices }));
    const m = new Map();
    rows.forEach((r) => {
      const k = r.key.slice(0, 7);
      const c = m.get(k) || { key: k, label: monthLabel(k), sales: 0, invoices: 0 };
      c.sales += Number(r.net); c.invoices += r.invoices; m.set(k, c);
    });
    return [...m.values()];
  }, [rows]);
  const max = Math.max(1, ...cols.map((r) => r.sales));
  const dense = cols.length > 14;
  const step = cols.length > 31 ? 3 : 1;
  return (
    <div className={'bars' + (dense ? ' dense' : '')}>
      {cols.map((r, i) => (
        <div key={r.key} className="bar-col" title={`${r.label}: ${money(r.sales)} — ${r.invoices} فاتورة`}>
          {!dense && <div className="bar-val small mut">{r.sales ? money(r.sales).replace(/\.00$/, '') : ''}</div>}
          <div className="bar-fill" style={{ height: Math.max(2, (Math.max(0, r.sales) / max) * 160) }} />
          <div className="bar-lbl small">{dense && r.key.length === 10 ? ((i % step === 0) ? Number(r.key.slice(8)) : '') : r.label}</div>
        </div>
      ))}
    </div>
  );
}

export default function Dashboard({ go }) {
  const { user, can } = useAuth();
  const [branches, setBranches] = useState([]);
  // فصل الفروع: الافتراضي الفرع الحالي، و«كل الفروع» للتقرير المجمّع
  const [branch, setBranch] = useState(() => (user?.tenant?.branch_isolation && getBranch() ? String(getBranch()) : ''));
  const [{ preset, range }, setSel] = useState(loadRange);
  const [ov, setOv] = useState(null);
  const [top, setTop] = useState([]);
  const [exp, setExp] = useState(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const fin = user.is_owner || can('reports.financial');
  const all = user.is_owner || can('sales.view_all_branches');
  const canExp = can('expenses.view');

  const choose = (p, r) => {
    setSel({ preset: p, range: r });
    try { localStorage.setItem(SAVE_KEY, JSON.stringify({ preset: p, range: r })); } catch { /* مش مهم */ }
  };

  useEffect(() => { api('/branches').then(setBranches).catch(() => {}); }, []);
  useEffect(() => {
    const [from, to] = range;
    if (!from || !to || from > to) return undefined;
    let alive = true;
    const q = { ...(branch ? { branch_id: branch } : {}), from, to };
    setLoading(true);
    // الطلبات بتتبعت مع بعض مش ورا بعض
    Promise.allSettled([
      api('/reports/overview', { query: q }),
      api('/reports/products', { query: { ...q, sort: 'revenue', limit: 5 } }),
      canExp ? api('/expenses', { query: { ...q, per_page: 1 } }) : Promise.resolve(null),
    ]).then(([o, p, e]) => {
      if (!alive) return;
      if (o.status === 'fulfilled') { setOv(o.value); setError(''); } else setError(o.reason?.message || 'تعذر تحميل الأرقام');
      setTop(p.status === 'fulfilled' ? p.value.data : []);
      setExp(e.status === 'fulfilled' && e.value ? Number(e.value.meta.amount_total) : null);
      setLoading(false);
    });
    return () => { alive = false; };
  }, [branch, range, canExp]);

  const r = ov?.range;
  const t = r?.totals;
  const oneDay = range[0] === range[1];
  const presetName = PRESETS.find((p) => p[0] === preset)?.[1];
  const period = presetName || (oneDay ? fmtDate(range[0]) : `${fmtDate(range[0])} - ${fmtDate(range[1])}`);
  const badRange = !range[0] || !range[1] || range[0] > range[1];
  const afterExp = t && exp !== null ? Number(t.profit) - exp : null;

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>لوحة المالك</h2>
        <span className="grow" />
        {branches.length > 1 && (
          <select style={{ width: 'auto', minWidth: 180 }} value={branch} onChange={(e) => setBranch(e.target.value)}>
            {all && <option value="">كل الفروع</option>}
            {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </select>
        )}
      </div>

      <div className="panel rep-filter">
        <div className="chips">{PRESETS.map((p) => <button key={p[0]} className={'cp' + (preset === p[0] ? ' on' : '')} onClick={() => choose(p[0], p[2]())}>{p[1]}</button>)}</div>
        <div className="rep-fields">
          <div className="field" style={{ margin: 0 }}><label>من</label><input type="date" value={range[0]} max={range[1] || undefined} onChange={(e) => choose('c', [e.target.value, range[1]])} /></div>
          <div className="field" style={{ margin: 0 }}><label>إلى</label><input type="date" value={range[1]} min={range[0] || undefined} onChange={(e) => choose('c', [range[0], e.target.value])} /></div>
        </div>
      </div>

      {badRange && <div className="err">اختار تاريخ «من» و«إلى»، و«من» يكون قبل «إلى».</div>}
      {error && <div className="err">{error}</div>}
      {!r && !error && !badRange && <div className="mut">جاري التحميل...</div>}
      {r && (
        <div style={{ opacity: loading ? 0.55 : 1, transition: 'opacity .15s' }}>
          <div className="tiles">
            <Tile label={`المبيعات بعد المرتجعات (${period})`} value={money(t.net)} sub={`${t.invoices} فاتورة · متوسط ${money(t.avg_invoice)}`} />
            {fin && <Tile label="الربح" value={money(t.profit)} tone="ok" sub={`تكلفة ${money(t.cogs)}`} />}
            {exp !== null && <Tile label="المصروفات" value={money(exp)} />}
            {fin && afterExp !== null && <Tile label="الصافي بعد المصروفات" value={money(afterExp)} tone={afterExp < 0 ? 'bad' : 'ok'} />}
            <Tile label="الخصومات" value={money(t.discount)} sub={`مرتجعات ${money(t.returns)}`} />
          </div>
          <div className="tiles">
            <button className="panel tile tile-btn" onClick={() => go('shift')}>
              <div className="mut small">ورديات مفتوحة الآن</div><div className="tile-v">{ov.open_shifts}</div><div className="mut small">افتح صفحة الوردية</div>
            </button>
            <button className="panel tile tile-btn" onClick={() => go('stock')}>
              <div className="mut small">أصناف مخزونها قليل</div><div className="tile-v" style={ov.low_stock_count ? { color: 'var(--bad)' } : undefined}>{ov.low_stock_count}</div><div className="mut small">افتح المخزون</div>
            </button>
          </div>
          <div className="dash-grid">
            <div className="panel">
              <h3 style={{ marginTop: 0 }}>{r.rows.length > 62 ? 'المبيعات بالشهر' : 'المبيعات باليوم'}</h3>
              {oneDay
                ? <div className="mut small">اختار فترة أكتر من يوم عشان يظهر الرسم.</div>
                : <Bars rows={r.rows} />}
            </div>
            <div className="panel">
              <h3 style={{ marginTop: 0 }}>الأكثر مبيعاً</h3>
              {!top.length && <div className="mut small">مفيش مبيعات في الفترة دي.</div>}
              <table><tbody>
                {top.map((x, i) => (
                  <tr key={x.variant?.id ?? i}><td className="mut">{i + 1}</td><td>{nm(x.variant)}</td><td className="small mut">{x.net_qty} قطعة</td><td style={{ textAlign: 'end' }}><b>{money(x.revenue)}</b></td></tr>
                ))}
              </tbody></table>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
