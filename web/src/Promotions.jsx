import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm } from './ui.jsx';

// أنواع العروض: كلها قدام الأدمن في شاشة واحدة
const TYPES = [
  { id: 'item_discount', icon: '🏷️', title: 'خصم على منتجات', sub: 'نسبة أو مبلغ على كل المنتجات أو قسم أو منتجات معينة' },
  { id: 'bxgy', icon: '🎁', title: 'اشتري X وخد Y', sub: 'مثلاً اشتري 2 والتالتة ببلاش، أو التانية بنص التمن' },
  { id: 'bundle', icon: '📦', title: 'باكدج (طقم)', sub: 'منتجات لو اتباعت مع بعض: خصم على الطقم أو سعر ثابت له' },
  { id: 'order_discount', icon: '🧾', title: 'خصم على الفاتورة', sub: 'نسبة أو مبلغ على إجمالي الطلب، مع حد أدنى لو عايز' },
  { id: 'free_shipping', icon: '🚚', title: 'شحن مجاني', sub: 'للموقع: الشحن ببلاش للطلبات فوق مبلغ معيّن' },
];
const T = Object.fromEntries(TYPES.map((t) => [t.id, t]));
const STATE = { active: ['شغال', 'ok'], scheduled: ['مجدول', 'warn'], ended: ['خلص', ''], off: ['موقوف', 'danger'] };

const toLocal = (iso) => (iso ? new Date(new Date(iso).getTime() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16) : '');
const fromLocal = (v) => (v ? new Date(v).toISOString() : null);
const fmtDate = (iso) => (iso ? new Date(iso).toLocaleDateString('ar-EG', { day: 'numeric', month: 'short' }) : '');

/** وصف العرض بجملة واحدة (في القائمة وفي الفورم) */
export function describe(p) {
  const val = p.value_type === 'percent' ? `${Number(p.value)}%` : `${money(p.value)}`;
  const names = (p.products || []).map((x) => x.name).join(' + ');
  const on = p.scope === 'categories' ? `قسم ${(p.categories || []).map((c) => c.name).join('، ') || '…'}`
    : p.scope === 'products' ? `${(p.products || p.product_ids || []).length} منتج` : 'كل المنتجات';
  const min = Number(p.min_subtotal) > 0 ? ` للطلبات فوق ${money(p.min_subtotal)}` : '';
  switch (p.type) {
    case 'item_discount': return `خصم ${val} على ${on}${min}`;
    case 'bxgy': return `اشتري ${p.buy_qty || '?'} وخد ${p.get_qty || '?'} ${Number(p.get_percent) >= 100 ? 'مجاناً' : `بخصم ${p.get_percent || '?'}%`} — ${on}`;
    case 'bundle': return p.value_type === 'price' ? `الطقم (${names || '…'}) بـ ${money(p.value)}` : `خصم ${val} لو اتباعوا مع بعض: ${names || '…'}`;
    case 'order_discount': return `خصم ${val} على الفاتورة${min}${Number(p.max_discount) > 0 ? ` (بحد أقصى ${money(p.max_discount)})` : ''}`;
    case 'free_shipping': return `شحن مجاني${min || ' لكل الطلبات'}`;
    default: return '';
  }
}

function ProductPicker({ selected, onChange }) {
  const [q, setQ] = useState('');
  const [list, setList] = useState([]);
  useEffect(() => {
    const t = setTimeout(() => api('/promotions/products', { query: { q } }).then((r) => setList(r.data)).catch(() => {}), 250);
    return () => clearTimeout(t);
  }, [q]);
  const ids = new Set(selected.map((p) => p.id));
  return (
    <div>
      <div className="chips" style={{ marginBottom: 8 }}>
        {selected.map((p) => <span key={p.id} className="chip">{p.name} <button className="x" onClick={() => onChange(selected.filter((x) => x.id !== p.id))}>×</button></span>)}
        {!selected.length && <span className="mut small">لسه مااخترتش منتجات.</span>}
      </div>
      <input placeholder="دوّر بالاسم أو الكود..." value={q} onChange={(e) => setQ(e.target.value)} />
      <div className="plist" style={{ maxHeight: 180, overflow: 'auto', marginTop: 6 }}>
        {list.filter((p) => !ids.has(p.id)).map((p) => (
          <button key={p.id} type="button" onClick={() => onChange([...selected, { id: p.id, name: p.name, code: p.code }])}>
            <b>{p.name}</b><span className="mut">{p.code}</span><span className="price">{money(p.sale_price)}</span>
          </button>
        ))}
      </div>
    </div>
  );
}

function PromoForm({ row, meta, onClose, onSaved }) {
  const [f, setF] = useState(() => row ? {
    ...row, value: row.value ?? '', min_subtotal: row.min_subtotal ?? '', max_discount: row.max_discount ?? '', code: row.code || '',
    usage_limit: row.usage_limit ?? '', per_customer_limit: row.per_customer_limit ?? '', starts_at: toLocal(row.starts_at), ends_at: toLocal(row.ends_at),
    products: row.products || [], useCode: !!row.code, allBranches: !(row.branch_ids || []).length,
  } : {
    name: '', label: '', type: 'item_discount', value_type: 'percent', value: '', scope: 'all', category_ids: [], products: [],
    buy_qty: 2, get_qty: 1, get_percent: 100, min_subtotal: '', max_discount: '', code: '', useCode: false, usage_limit: '', per_customer_limit: '',
    channel_pos: true, channel_online: true, branch_ids: [], allBranches: true, starts_at: '', ends_at: '', is_active: true,
  });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const t = f.type;
  const needsScope = t === 'item_discount' || t === 'bxgy';
  const needsValue = t === 'item_discount' || t === 'order_discount' || t === 'bundle';

  const save = async () => {
    setBusy(true); setError('');
    const num = (v) => (v === '' || v === null || v === undefined ? null : Number(v));
    const body = {
      name: f.name.trim(), label: f.label?.trim() || null, type: t,
      value_type: needsValue ? f.value_type : null, value: needsValue ? num(f.value) : null,
      scope: needsScope ? f.scope : null,
      category_ids: needsScope && f.scope === 'categories' ? f.category_ids.map(Number) : null,
      product_ids: t === 'bundle' ? f.products.map((p) => p.id) : needsScope && f.scope === 'products' ? f.products.map((p) => p.id) : null,
      buy_qty: t === 'bxgy' ? num(f.buy_qty) : null, get_qty: t === 'bxgy' ? num(f.get_qty) : null, get_percent: t === 'bxgy' ? num(f.get_percent) : null,
      min_subtotal: t === 'free_shipping' ? (num(f.min_subtotal) ?? 0) : t === 'bundle' ? null : num(f.min_subtotal),
      max_discount: t === 'order_discount' && f.value_type === 'percent' ? num(f.max_discount) : null,
      code: f.useCode ? f.code.trim() : null,
      usage_limit: num(f.usage_limit), per_customer_limit: num(f.per_customer_limit),
      channel_pos: t === 'free_shipping' ? false : !!f.channel_pos, channel_online: t === 'free_shipping' ? true : !!f.channel_online,
      branch_ids: f.channel_pos && !f.allBranches ? f.branch_ids.map(Number) : null,
      starts_at: fromLocal(f.starts_at), ends_at: fromLocal(f.ends_at), is_active: !!f.is_active,
    };
    try {
      await api(row ? `/promotions/${row.id}` : '/promotions', { method: row ? 'PUT' : 'POST', body });
      onSaved();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  const preview = describe({ ...f, categories: meta.categories.filter((c) => f.category_ids.map(Number).includes(c.id)) });
  const toggleId = (k, id) => set(k, f[k].map(Number).includes(id) ? f[k].filter((x) => Number(x) !== id) : [...f[k], id]);

  return (
    <Modal title={row ? 'تعديل عرض' : 'عرض جديد'} onClose={onClose} wide
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.name.trim()} onClick={save}>{busy ? '...' : 'حفظ العرض'}</button></>}>
      {error && <div className="err">{error}</div>}

      <div className="field"><label>نوع العرض</label>
        <div className="promo-types">
          {TYPES.map((x) => (
            <button key={x.id} type="button" className={'promo-type' + (t === x.id ? ' on' : '')} onClick={() => setF((p) => ({ ...p, type: x.id, value_type: x.id !== 'bundle' && p.value_type === 'price' ? 'percent' : p.value_type }))}>
              <span className="pi">{x.icon}</span><b>{x.title}</b><span className="mut small">{x.sub}</span>
            </button>
          ))}
        </div>
      </div>

      <div className="g2">
        <div className="field"><label>اسم العرض (للإدارة) *</label><input value={f.name} onChange={(e) => set('name', e.target.value)} placeholder="مثلاً: عرض الشتا هوديز" /></div>
        <div className="field"><label>اللي يظهر للعميل (اختياري)</label><input value={f.label || ''} onChange={(e) => set('label', e.target.value)} placeholder="مثلاً: خصم 20% على الهوديز" /></div>
      </div>

      {t === 'bundle' && (
        <div className="field"><label>منتجات الطقم (قطعة من كل منتج، أي مقاس أو لون)</label>
          <ProductPicker selected={f.products} onChange={(v) => set('products', v)} />
          {f.products.length === 1 && <div className="mut small" style={{ marginTop: 6 }}>اختار منتج تاني على الأقل.</div>}
        </div>
      )}

      {t === 'bundle' && (
        <div className="field"><label>الخصم على الطقم</label>
          <div className="bar" style={{ margin: 0 }}>
            <input type="number" min="0" dir="ltr" style={{ flex: 1 }} value={f.value} onChange={(e) => set('value', e.target.value)} placeholder={f.value_type === 'price' ? 'سعر الطقم كله' : ''} />
            <div className="seg">
              {[['percent', '% خصم'], ['fixed', 'خصم ج.م'], ['price', 'سعر الطقم']].map(([k, n]) => <button key={k} type="button" className={f.value_type === k ? 'on' : ''} onClick={() => set('value_type', k)}>{n}</button>)}
            </div>
          </div>
          <div className="hintbox" style={{ margin: '8px 0 0' }}>الخصم بيتطبق تلقائي في الكاشير والموقع لما كل منتجات الطقم تبقى في الفاتورة، وبيتوزع على القطع عشان التقارير والمرتجع يتحسبوا صح.</div>
        </div>
      )}

      {needsValue && t !== 'bundle' && (
        <div className="g2">
          <div className="field"><label>{t === 'order_discount' ? 'قيمة الخصم على الفاتورة' : 'قيمة الخصم على القطعة'}</label>
            <div className="bar" style={{ margin: 0 }}>
              <input type="number" min="0" dir="ltr" style={{ flex: 1 }} value={f.value} onChange={(e) => set('value', e.target.value)} />
              <div className="seg"><button type="button" className={f.value_type === 'percent' ? 'on' : ''} onClick={() => set('value_type', 'percent')}>%</button><button type="button" className={f.value_type === 'fixed' ? 'on' : ''} onClick={() => set('value_type', 'fixed')}>ج.م</button></div>
            </div>
          </div>
          {t === 'order_discount' && f.value_type === 'percent' && <div className="field"><label>أقصى خصم (اختياري)</label><input type="number" min="0" dir="ltr" value={f.max_discount} onChange={(e) => set('max_discount', e.target.value)} placeholder="مثلاً 200" /></div>}
        </div>
      )}

      {t === 'bxgy' && (
        <div className="g3">
          <div className="field"><label>اشتري (عدد)</label><input type="number" min="1" max="50" dir="ltr" value={f.buy_qty} onChange={(e) => set('buy_qty', e.target.value)} /></div>
          <div className="field"><label>وخد (عدد)</label><input type="number" min="1" max="50" dir="ltr" value={f.get_qty} onChange={(e) => set('get_qty', e.target.value)} /></div>
          <div className="field"><label>بخصم %</label>
            <select value={f.get_percent} onChange={(e) => set('get_percent', e.target.value)}>
              <option value="100">مجاناً (100%)</option><option value="50">بنص التمن (50%)</option>
              {![100, 50].includes(Number(f.get_percent)) && <option value={f.get_percent}>{f.get_percent}%</option>}
              {[10, 20, 25, 30, 40, 60, 70, 75].map((n) => <option key={n} value={n}>{n}%</option>)}
            </select>
          </div>
          <div className="hintbox" style={{ gridColumn: '1 / -1', margin: 0 }}>الأرخص في كل مجموعة هو اللي بياخد الخصم.</div>
        </div>
      )}

      {needsScope && (
        <div className="field"><label>على إيه؟</label>
          <div className="seg" style={{ marginBottom: 10 }}>
            {[['all', 'كل المنتجات'], ['categories', 'أقسام'], ['products', 'منتجات معيّنة']].map(([k, n]) => <button key={k} type="button" className={f.scope === k ? 'on' : ''} onClick={() => set('scope', k)}>{n}</button>)}
          </div>
          {f.scope === 'categories' && (
            <div className="chips">{meta.categories.map((c) => (
              <label key={c.id} className={'chk chip' + (f.category_ids.map(Number).includes(c.id) ? ' ok' : '')}><input type="checkbox" checked={f.category_ids.map(Number).includes(c.id)} onChange={() => toggleId('category_ids', c.id)} /> {c.name}</label>
            ))}{!meta.categories.length && <span className="mut small">مفيش أقسام. ضيفها من المنتجات.</span>}</div>
          )}
          {f.scope === 'products' && <ProductPicker selected={f.products} onChange={(v) => set('products', v)} />}
        </div>
      )}

      {t !== 'bxgy' && t !== 'bundle' && (
        <div className="field"><label>{t === 'free_shipping' ? 'للطلبات فوق (ج.م)' : 'حد أدنى للمشتريات (اختياري)'}</label>
          <input type="number" min="0" dir="ltr" value={f.min_subtotal} onChange={(e) => set('min_subtotal', e.target.value)} placeholder={t === 'free_shipping' ? '0 = كل الطلبات' : 'مثلاً 1000'} />
        </div>
      )}

      <div className="panel" style={{ padding: 14, marginTop: 6 }}>
        <label className="chk"><input type="checkbox" checked={f.useCode} onChange={(e) => set('useCode', e.target.checked)} /> <b>بكود (كوبون)</b> <span className="mut small">— العرض مايشتغلش غير لما العميل يكتب الكود</span></label>
        {f.useCode && (
          <div className="g3" style={{ marginTop: 8 }}>
            <div className="field"><label>الكود</label><input dir="ltr" value={f.code} onChange={(e) => set('code', e.target.value.toUpperCase().replace(/\s/g, ''))} placeholder="SAMY10" /></div>
            <div className="field"><label>عدد مرات الاستخدام (الكل)</label><input type="number" min="1" dir="ltr" value={f.usage_limit} onChange={(e) => set('usage_limit', e.target.value)} placeholder="بلا حدود" /></div>
            <div className="field"><label>لكل عميل</label><input type="number" min="1" dir="ltr" value={f.per_customer_limit} onChange={(e) => set('per_customer_limit', e.target.value)} placeholder="بلا حدود" /></div>
          </div>
        )}
        {!f.useCode && (
          <div className="g2" style={{ marginTop: 8 }}>
            <div className="field"><label>أقصى عدد استخدام (اختياري)</label><input type="number" min="1" dir="ltr" value={f.usage_limit} onChange={(e) => set('usage_limit', e.target.value)} placeholder="بلا حدود" /></div>
          </div>
        )}
      </div>

      <div className="g2">
        <div className="field"><label>يبدأ</label><input type="datetime-local" value={f.starts_at} onChange={(e) => set('starts_at', e.target.value)} /></div>
        <div className="field"><label>ينتهي</label><input type="datetime-local" value={f.ends_at} onChange={(e) => set('ends_at', e.target.value)} /></div>
      </div>

      {t !== 'free_shipping' && (
        <div className="field"><label>يشتغل فين؟</label>
          <div className="chips">
            <label className="chk"><input type="checkbox" checked={f.channel_pos} onChange={(e) => set('channel_pos', e.target.checked)} /> الفروع (الكاشير)</label>
            <label className="chk"><input type="checkbox" checked={f.channel_online} onChange={(e) => set('channel_online', e.target.checked)} /> الموقع</label>
          </div>
          {f.channel_pos && meta.branches.length > 1 && (
            <div style={{ marginTop: 8 }}>
              <label className="chk"><input type="checkbox" checked={f.allBranches} onChange={(e) => set('allBranches', e.target.checked)} /> كل الفروع</label>
              {!f.allBranches && <div className="chips" style={{ marginTop: 6 }}>{meta.branches.map((b) => (
                <label key={b.id} className={'chk chip' + (f.branch_ids.map(Number).includes(b.id) ? ' ok' : '')}><input type="checkbox" checked={f.branch_ids.map(Number).includes(b.id)} onChange={() => toggleId('branch_ids', b.id)} /> {b.name}</label>
              ))}</div>}
            </div>
          )}
        </div>
      )}

      <label className="chk" style={{ margin: '8px 0' }}><input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> العرض شغال</label>
      <div className="hintbox"><b>ملخص: </b>{preview}{f.useCode && f.code ? ` — بالكود ${f.code}` : ''}. لو القطعة عليها عرضين بتاخد الأحسن بس.</div>
    </Modal>
  );
}

export default function Promotions() {
  const { can } = useAuth();
  const manage = can('promotions.manage');
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState({ categories: [], branches: [] });
  const [flt, setFlt] = useState('');
  const [form, setForm] = useState(null);
  const [del, setDel] = useState(null);
  const [error, setError] = useState('');

  const load = useCallback(() => api('/promotions').then((r) => { setRows(r.data); setMeta({ categories: r.categories, branches: r.branches }); setError(''); }).catch((e) => setError(e.message)), []);
  useEffect(() => { load(); }, [load]);

  const counts = useMemo(() => rows.reduce((a, r) => ({ ...a, [r.state]: (a[r.state] || 0) + 1 }), {}), [rows]);
  const shown = rows.filter((r) => !flt || r.state === flt);
  const toggle = async (r) => { try { await api(`/promotions/${r.id}/toggle`, { method: 'POST' }); load(); } catch (e) { setError(e.message); } };
  const remove = async () => { try { await api(`/promotions/${del.id}`, { method: 'DELETE' }); setDel(null); load(); } catch (e) { setError(e.message); setDel(null); } };

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>العروض</h2>
        <span className="grow" />
        {manage && <button className="primary" onClick={() => setForm({ row: null })}>+ عرض جديد</button>}
      </div>
      <div className="tabs-top" style={{ display: 'inline-flex', marginBottom: 14 }}>
        {[['', 'الكل', rows.length], ['active', 'شغالة', counts.active || 0], ['scheduled', 'مجدولة', counts.scheduled || 0], ['ended', 'خلصت', counts.ended || 0], ['off', 'موقوفة', counts.off || 0]].map(([k, n, c]) => (
          <button key={k} className={flt === k ? 'on' : ''} onClick={() => setFlt(k)}>{n} <span className="mut small">{c}</span></button>
        ))}
      </div>
      {error && <div className="err">{error}</div>}
      {!rows.length && !error && (
        <div className="panel" style={{ textAlign: 'center', padding: 40 }}>
          <div style={{ fontSize: 40 }}>🎁</div>
          <h3>لسه مفيش عروض</h3>
          <p className="mut">اعمل خصم على قسم، أو اشتري 2 وخد 1، أو كوبون للإعلانات — والعرض بيتطبق لوحده في الكاشير والموقع.</p>
          {manage && <button className="primary" onClick={() => setForm({ row: null })}>+ أول عرض</button>}
        </div>
      )}
      <div className="promo-grid">
        {shown.map((r) => (
          <div key={r.id} className={'panel promo-card' + (r.state !== 'active' ? ' dim' : '')}>
            <div className="bar" style={{ marginBottom: 6 }}>
              <span style={{ fontSize: 22 }}>{T[r.type]?.icon}</span>
              <b style={{ fontSize: 16 }}>{r.name}</b>
              <span className="grow" />
              <span className={'chip ' + (STATE[r.state]?.[1] || '')}>{STATE[r.state]?.[0]}</span>
            </div>
            <div style={{ margin: '4px 0 10px' }}>{describe(r)}</div>
            <div className="chips" style={{ marginBottom: 10 }}>
              {r.code && <span className="chip warn" dir="ltr">🎟 {r.code}</span>}
              {r.channel_pos && <span className="chip">الفروع{r.branch_ids.length ? ` (${r.branch_ids.length})` : ''}</span>}
              {r.channel_online && <span className="chip">الموقع</span>}
              {(r.starts_at || r.ends_at) && <span className="chip">{r.starts_at ? `من ${fmtDate(r.starts_at)}` : ''} {r.ends_at ? `لـ ${fmtDate(r.ends_at)}` : ''}</span>}
            </div>
            <div className="bar" style={{ margin: 0 }}>
              <span className="mut small">استُخدم {r.uses}{r.usage_limit ? ` من ${r.usage_limit}` : ''} مرة · خصم {money(r.total_discount)}</span>
              <span className="grow" />
              {manage && <>
                <button className="x" onClick={() => toggle(r)}>{r.is_active ? 'إيقاف' : 'تشغيل'}</button>
                <button className="x" onClick={() => setForm({ row: r })}>تعديل</button>
                <button className="x danger" onClick={() => setDel(r)}>حذف</button>
              </>}
            </div>
          </div>
        ))}
      </div>
      {form && <PromoForm row={form.row} meta={meta} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} />}
      {del && <Confirm text={`حذف العرض «${del.name}»؟ الفواتير القديمة مش هتتأثر.`} confirmLabel="حذف" danger onYes={remove} onNo={() => setDel(null)} />}
    </div>
  );
}
