import React, { useCallback, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { printPage } from './print.js';

const METHOD = { cash: 'كاش', card: 'كارت', wallet: 'محفظة', transfer: 'تحويل', credit: 'آجل', other: 'أخرى' };
const tm = (v) => (v ? new Date(v).toLocaleTimeString('ar-EG', { hour: '2-digit', minute: '2-digit' }) : '—');
const dt = (v) => (v ? new Date(v).toLocaleString('ar-EG', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
const hour = (h) => `${h % 12 || 12} ${h < 12 ? 'ص' : 'م'}`;
const dur = (m) => (m >= 60 ? `${Math.floor(m / 60)} س ${m % 60} د` : `${m} د`);
const num = (v) => Number(v || 0);


const variantLabel = (i) => [i.size, i.color].filter(Boolean).join(' / ');

// إيصال الوردية الحراري (58 أو 80 مم): بيتطبع من غير الصفحة كلها
function Thermal({ d, store, paper }) {
  const { shift: sh, sales, discounts, payments, returns, expenses, collections, drawer, net, profit, items_sold: items, voided } = d;
  const L = ({ a, b, bold }) => <div className={'tl' + (bold ? ' tb' : '')}><span>{a}</span><span dir="ltr">{b}</span></div>;
  return createPortal(
    <div className={'thermal w' + paper}>
      <div className="tc tb">{store || ''}</div>
      <div className="tc">تقرير الوردية #{sh.id}</div>
      <hr />
      <L a="الكاشير" b={sh.cashier} />
      <L a="الفرع" b={sh.branch} />
      <L a="فُتحت" b={dt(sh.opened_at)} />
      <L a={sh.status === 'open' ? 'الطباعة' : 'قُفلت'} b={dt(sh.status === 'open' ? new Date().toISOString() : sh.closed_at)} />
      <hr />
      <div className="tc tb">ملخص المبيعات</div>
      <L a="عدد الفواتير" b={sales.invoices} />
      <L a="عدد القطع" b={sales.items_qty} />
      <L a="الإجمالي قبل الخصم" b={money(sales.gross)} />
      <L a="الخصومات" b={'-' + money(sales.discounts)} />
      <L bold a="إجمالي المبيعات" b={money(sales.total)} />
      <L a="المرتجعات" b={'-' + money(returns.total)} />
      <L bold a="صافي المبيعات" b={money(net.net_sales)} />
      {d.tax && Number(d.tax.collected) > 0 && <L a="منها ضريبة قيمة مضافة" b={money(d.tax.net)} />}
      <L a="المصروفات" b={'-' + money(expenses.total)} />
      <L bold a="الصافي بعد المصروفات" b={money(net.net_after_expenses)} />
      {profit && <L a="صافي الربح" b={money(profit.net_profit)} />}
      <L a="فواتير ملغاة" b={`${voided.count} (${money(voided.total)})`} />
      <hr />
      <div className="tc tb">طرق الدفع</div>
      {Object.entries(payments).filter(([, p]) => num(p.amount) > 0).map(([k, p]) => <L key={k} a={`${METHOD[k] || k} (${p.count})`} b={money(p.amount)} />)}
      <hr />
      <div className="tc tb">حساب الدرج</div>
      <L a="الافتتاحي" b={money(drawer.opening)} />
      <L a="+ مبيعات كاش" b={money(drawer.cash_sales)} />
      <L a="- الباقي" b={money(drawer.change_given)} />
      <L a="- مرتجعات كاش" b={money(drawer.cash_refunds)} />
      <L a="+ تحصيل ديون" b={money(drawer.collections_cash)} />
      <L a="- مصروفات" b={money(drawer.expenses)} />
      {num(drawer.exchanges_cash || 0) !== 0 && <L a="± فروق استبدال كاش" b={money(drawer.exchanges_cash)} />}
      <L bold a="المتوقع" b={money(drawer.expected)} />
      {drawer.closing != null && <L a="الفعلي" b={money(drawer.closing)} />}
      {drawer.difference != null && <L bold a="الفرق" b={money(drawer.difference)} />}
      {expenses.list.length > 0 && (<><hr /><div className="tc tb">المصروفات</div>{expenses.list.map((e, i) => <L key={i} a={e.description || e.category} b={money(e.amount)} />)}</>)}
      {collections.list.length > 0 && (<><hr /><div className="tc tb">تحصيل ديون</div>{collections.list.map((c, i) => <L key={i} a={c.customer} b={money(c.amount)} />)}</>)}
      <hr />
      <div className="tc tb">الأصناف المباعة</div>
      {items.length === 0 && <div className="tc">—</div>}
      {items.map((i, k) => (
        <div key={k} className="ti">
          <div>{i.name}{variantLabel(i) ? ` (${variantLabel(i)})` : ''}</div>
          <L a={`× ${i.qty}${i.returned ? `  مرتجع ${i.returned}` : ''}`} b={money(i.total)} />
        </div>
      ))}
      <hr />
      <div className="tc small">طُبع {dt(new Date().toISOString())}</div>
    </div>,
    document.body,
  );
}

// الطباعة: في البرنامج بتطلع على الطابعة على طول، وفي المتصفح بشباك الطباعة
function printAs(mode, paperMm) {
  printPage(mode, paperMm).catch((e) => window.alert(e.message));
}

const Kpi = ({ label, value, sub, tone, big }) => (
  <div className={'kpi' + (big ? ' big' : '')}>
    <div className="kl">{label}</div>
    <div className="kv" style={tone ? { color: `var(--${tone})` } : undefined}>{value}</div>
    {sub && <div className="ks">{sub}</div>}
  </div>
);
const Row = ({ label, value, sign, strong, tone }) => (
  <div className={'drow' + (strong ? ' strong' : '')}>
    <span>{sign && <i className="sg">{sign}</i>}{label}</span>
    <b style={tone ? { color: `var(--${tone})` } : undefined}>{value}</b>
  </div>
);
const Panel = ({ title, children, extra, wide }) => (
  <div className={'panel sp' + (wide ? ' wide' : '')}>
    <div className="sp-h"><h3>{title}</h3>{extra}</div>
    {children}
  </div>
);
const Empty = ({ children }) => <div className="mut small" style={{ padding: '10px 0' }}>{children}</div>;

export default function ShiftPage({ shift, onClose }) {
  const { can } = useAuth();
  const [shifts, setShifts] = useState([]);
  const [sel, setSel] = useState(shift?.id ?? null);
  const [d, setD] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [store, setStore] = useState({ name: '', paper: 80 });

  const load = useCallback(() => {
    if (!sel) return Promise.resolve();
    setBusy(true); setError('');
    return api(`/shifts/${sel}/summary`).then(setD).catch((e) => setError(e.message)).finally(() => setBusy(false));
  }, [sel]);
  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    api('/settings').then((r) => setStore({ name: r.name, paper: Number(r.settings.receipt.paper_width_mm) || 80 })).catch(() => {});
  }, []);
  useEffect(() => {
    if (can('shifts.view')) api('/shifts?per_page=30').then((r) => { setShifts(r.data); setSel((v) => v ?? r.data[0]?.id ?? null); }).catch(() => {});
  }, [can]);

  const isCurrent = !!shift && sel === shift.id;
  if (!sel && !shift) return <div className="page"><h2>تقارير الورديات</h2><div className="mut">{shifts.length ? '...' : 'مفيش ورديات لسه.'}</div></div>;
  if (!d) return <div className="page">{error ? <div className="err">{error}</div> : <div className="mut">...</div>}</div>;
  const { shift: sh, sales, discounts, voided, payments, returns, expenses, collections, drawer, net, profit, hourly, top_products: top, items_sold: itemsSold, invoices, exchanges } = d;
  const maxH = Math.max(1, ...hourly.map((h) => num(h.sales)));
  const totalPay = Object.values(payments).reduce((a, p) => a + num(p.amount), 0) || 1;
  const diff = drawer.difference == null ? null : num(drawer.difference);

  return (
    <div className="page shiftpage">
      <div className="bar noprint">
        <h2 style={{ margin: 0 }}>تقرير الوردية</h2>
        <span className="grow" />
        {shifts.length > 0 && (
          <select style={{ width: 'auto', minWidth: 240 }} value={sel} onChange={(e) => setSel(Number(e.target.value))}>
            {shift && !shifts.some((s) => s.id === shift.id) && <option value={shift.id}>الوردية الحالية #{shift.id}</option>}
            {shifts.map((s) => (
              <option key={s.id} value={s.id}>#{s.id} — {s.user || '—'} — {dt(s.opened_at)}{s.status === 'open' ? ' (مفتوحة)' : ''}</option>
            ))}
          </select>
        )}
        <button onClick={load} disabled={busy}>{busy ? '...' : 'تحديث'}</button>
        <button onClick={() => printAs('thermal', store.paper)}>طباعة إيصال ({store.paper} مم)</button>
        <button onClick={() => printAs('a4')}>طباعة تقرير كامل</button>
        {isCurrent && sh.status === 'open' && <button className="primary" onClick={onClose}>قفل الوردية</button>}
      </div>
      {error && <div className="err">{error}</div>}

      <div className="panel metastrip">
        <div><span className="mut small">الكاشير</span><b>{sh.cashier}</b></div>
        <div><span className="mut small">الفرع</span><b>{sh.branch}</b></div>
        <div><span className="mut small">فُتحت</span><b>{dt(sh.opened_at)}</b></div>
        <div><span className="mut small">{sh.status === 'open' ? 'المدة حتى الآن' : 'قُفلت'}</span><b>{sh.status === 'open' ? dur(sh.duration_minutes) : dt(sh.closed_at)}</b></div>
        {sh.status === 'closed' && <div><span className="mut small">مدة الوردية</span><b>{dur(sh.duration_minutes)}</b></div>}
        <div><span className="mut small">الحالة</span><span className={'chip' + (sh.status === 'open' ? '' : ' danger')}>{sh.status === 'open' ? 'مفتوحة' : 'مقفولة'}</span></div>
        {sh.note && <div style={{ flexBasis: '100%' }}><span className="mut small">ملاحظة القفل: </span>{sh.note}</div>}
      </div>

      <div className="kpis">
        <Kpi label="عدد الفواتير" value={sales.invoices} sub={`${sales.items_qty} قطعة · متوسط ${sales.avg_items} قطعة/فاتورة`} />
        <Kpi label="إجمالي قبل الخصم" value={money(sales.gross)} />
        <Kpi label="الخصومات" value={money(sales.discounts)} tone="bad" sub={`${discounts.invoices} فاتورة · ${discounts.percent_of_gross}% من الإجمالي`} />
        <Kpi label="إجمالي المبيعات" value={money(sales.total)} sub={`متوسط الفاتورة ${money(sales.avg_invoice)}`} />
        <Kpi label="المرتجعات" value={money(returns.total)} tone="bad" sub={`${returns.count} عملية · ${returns.items_qty} قطعة`} />
        <Kpi label="الملغي" value={voided.count} sub={`بقيمة ${money(voided.total)}`} />
        <Kpi label="المصروفات (من الدرج)" value={money(expenses.total)} tone="bad" sub={`${expenses.count} بند`} />
        <Kpi label="تحصيل ديون العملاء" value={money(collections.total)} sub={`${collections.count} دفعة`} />
        <Kpi big label="صافي المبيعات (بعد المرتجعات)" value={money(net.net_sales)} sub={d.tax && Number(d.tax.collected) > 0 ? `منها ضريبة ${money(d.tax.net)} · قبل الضريبة ${money(d.tax.sales_excl_tax)}` : undefined} />
        <Kpi big label="الصافي بعد المصروفات" value={money(net.net_after_expenses)} tone="acc" />
        {profit && <Kpi big label="صافي الربح" value={money(profit.net_profit)} tone="ok" sub={`ربح إجمالي ${money(profit.gross_profit)} · هامش ${profit.margin_percent}%`} />}
        {profit && <Kpi big label="تكلفة البضاعة المباعة" value={money(profit.cogs)} />}
      </div>

      <div className="sgrid">
        <Panel title="حساب الدرج (النقدية)">
          <Row label="النقدية الافتتاحية" value={money(drawer.opening)} />
          <Row sign="+" label="مبيعات كاش" value={money(drawer.cash_sales)} />
          <Row sign="−" label="الباقي المرتجع للعملاء" value={money(drawer.change_given)} />
          <Row sign="−" label="مرتجعات كاش" value={money(drawer.cash_refunds)} />
          <Row sign="+" label="تحصيل ديون كاش" value={money(drawer.collections_cash)} />
          <Row sign="−" label="مصروفات من الدرج" value={money(drawer.expenses)} />
          <Row strong label="المتوقع في الدرج" value={money(drawer.expected)} tone="acc" />
          {drawer.closing != null && <Row label="الفعلي عند القفل" value={money(drawer.closing)} />}
          {diff != null && <Row strong label={diff === 0 ? 'مفيش فرق' : diff > 0 ? 'زيادة' : 'عجز'} value={money(Math.abs(diff))} tone={diff === 0 ? 'ok' : 'bad'} />}
        </Panel>

        <Panel title="طرق الدفع">
          {Object.entries(payments).filter(([k, p]) => num(p.amount) > 0 || ['cash', 'card'].includes(k)).map(([k, p]) => (
            <div key={k} className="pbar">
              <div className="drow"><span>{METHOD[k] || k} <span className="mut small">({p.count})</span></span><b>{money(p.amount)}</b></div>
              <div className="track"><i style={{ width: `${(num(p.amount) * 100) / totalPay}%` }} /></div>
            </div>
          ))}
          <div className="small mut" style={{ marginTop: 8 }}>الكاش هنا قبل خصم الباقي ({money(drawer.change_given)}).</div>
        </Panel>

        <Panel title="المبيعات بالساعة" wide>
          {hourly.length === 0 ? <Empty>مفيش مبيعات لسه.</Empty> : (
            <div className="hbars">
              {hourly.map((h) => (
                <div key={h.hour} className="hb" title={`${h.invoices} فاتورة`}>
                  <span className="hv">{money(h.sales).replace('.00', '')}</span>
                  <i style={{ height: `${Math.max(4, (num(h.sales) * 100) / maxH)}%` }} />
                  <span className="hl2">{hour(h.hour)}</span>
                </div>
              ))}
            </div>
          )}
        </Panel>

        <Panel title="الأكثر مبيعًا">
          {top.length === 0 ? <Empty>—</Empty> : top.map((p, i) => (
            <div key={i} className="drow"><span>{i + 1}. {p.name}</span><span><b>{money(p.total)}</b> <span className="mut small">· {p.qty} قطعة</span></span></div>
          ))}
        </Panel>

        <Panel title="الخصومات">
          <Row label="إجمالي الخصومات" value={money(discounts.total)} tone="bad" />
          <Row label="عدد الفواتير بخصم" value={discounts.invoices} />
          <Row label="نسبة الخصم من إجمالي المبيعات" value={`${discounts.percent_of_gross}%`} />
          <Row label="أكبر خصم في فاتورة" value={money(discounts.max_invoice)} />
        </Panel>

        <Panel title="المرتجعات">
          {returns.list.length === 0 ? <Empty>مفيش مرتجعات.</Empty> : returns.list.map((r) => (
            <div key={r.number} className="drow"><span>{r.number} <span className="mut small">(فاتورة {r.sale_number || '—'} · {METHOD[r.method] || r.method} · {tm(r.at)}){r.reason ? ' — ' + r.reason : ''}</span></span><b>{money(r.total)}</b></div>
          ))}
        </Panel>

        <Panel title="الاستبدالات في الوردية دي">
          {!exchanges?.list?.length ? <Empty>مفيش استبدالات.</Empty> : exchanges.list.map((x) => (
            <div key={x.number} className="drow">
              <span>{x.number} <span className="mut small">(استبدال على الفاتورة {x.sale} · من {x.sale_date ? new Date(x.sale_date).toLocaleDateString('ar-EG') : '—'}{x.sale_shift_id ? ` · وردية #${x.sale_shift_id}` : ''} · {tm(x.at)}{x.method ? ' · ' + (METHOD[x.method] || x.method) : ''})</span></span>
              <b>{num(x.difference) === 0 ? 'بدون فرق' : (num(x.difference) > 0 ? '+' : '') + money(x.difference)}</b>
            </div>
          ))}
        </Panel>

        <Panel title="الفواتير الملغاة">
          {voided.list.length === 0 ? <Empty>مفيش فواتير ملغاة.</Empty> : voided.list.map((v) => (
            <div key={v.number} className="drow"><span>{v.number} <span className="mut small">({tm(v.at)}){v.reason ? ' — ' + v.reason : ''}</span></span><b>{money(v.total)}</b></div>
          ))}
        </Panel>

        <Panel title="المصروفات">
          {expenses.list.length === 0 ? <Empty>مفيش مصروفات من الدرج.</Empty> : (
            <>
              {expenses.by_category.map((c) => <div key={c.name} className="drow strong"><span>{c.name}</span><b>{money(c.amount)}</b></div>)}
              {expenses.list.map((e, i) => (
                <div key={i} className="drow"><span className="mut small">{tm(e.at)} · {e.description || e.category}</span><span>{money(e.amount)}</span></div>
              ))}
            </>
          )}
        </Panel>

        <Panel title="تحصيل ديون العملاء">
          {collections.list.length === 0 ? <Empty>مفيش تحصيلات.</Empty> : collections.list.map((c, i) => (
            <div key={i} className="drow"><span>{c.customer} <span className="mut small">({METHOD[c.method] || c.method} · {tm(c.at)})</span></span><b>{money(c.amount)}</b></div>
          ))}
        </Panel>

        <Panel title={`الأصناف المباعة (${itemsSold.reduce((a, i) => a + i.qty, 0)} قطعة)`} wide>
          {itemsSold.length === 0 ? <Empty>مفيش أصناف اتباعت.</Empty> : (
            <div style={{ overflowX: 'auto' }}>
              <table>
                <thead><tr><th>الصنف</th><th>المقاس</th><th>اللون</th><th>الكمية</th><th>مرتجع</th><th>الإجمالي</th></tr></thead>
                <tbody>
                  {itemsSold.map((i, k) => (
                    <tr key={k}>
                      <td>{i.name} <span className="mut small" dir="ltr">{i.sku}</span></td>
                      <td>{i.size || '—'}</td><td>{i.color || '—'}</td>
                      <td><b>{i.qty}</b></td><td>{i.returned || '—'}</td><td><b>{money(i.total)}</b></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Panel>

        <Panel title={`كل الفواتير (${invoices.length})`} wide>
          {invoices.length === 0 ? <Empty>مفيش فواتير.</Empty> : (
            <div style={{ overflowX: 'auto' }}>
              <table>
                <thead><tr><th>الرقم</th><th>الوقت</th><th>الدفع</th><th>الخصم</th><th>الإجمالي</th><th>الحالة</th></tr></thead>
                <tbody>
                  {invoices.map((v) => (
                    <tr key={v.number} style={v.status !== 'completed' ? { opacity: 0.55 } : undefined}>
                      <td dir="ltr" style={{ textAlign: 'right' }}>{v.number}</td>
                      <td>{tm(v.at)}</td>
                      <td>{v.methods.map((m) => METHOD[m] || m).join(' + ') || '—'}</td>
                      <td>{num(v.discount) ? money(v.discount) : '—'}</td>
                      <td><b>{money(v.total)}</b></td>
                      <td>{v.status === 'completed' ? 'مكتملة' : <span className="chip danger">ملغاة</span>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Panel>
      </div>
      <Thermal d={d} store={store.name} paper={store.paper} />
    </div>
  );
}
