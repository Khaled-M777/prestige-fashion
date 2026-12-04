import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm } from './ui.jsx';

/* الأقسام والمقاسات والألوان: إضافة / تعديل / إيقاف / ترتيب / حذف */

const TABS = [
  ['categories', 'الأقسام', 'قسم'],
  ['sizes', 'المقاسات', 'مقاس'],
  ['colors', 'الألوان', 'لون'],
];

// ألوان جاهزة: لما تكتب الاسم بيتملى اللون لوحده
const PRESETS = [
  ['أسود', '#111111'], ['أبيض', '#FFFFFF'], ['رمادي', '#8A8A8A'], ['فحمي', '#36454F'], ['كحلي', '#1F2A44'],
  ['أزرق', '#2563EB'], ['لبني', '#9CC3E6'], ['بيج', '#D8C8A8'], ['كريمي', '#F3E9D2'], ['بني', '#6B4226'],
  ['جملي', '#C19A6B'], ['زيتي', '#556B2F'], ['أخضر', '#2E7D32'], ['نبيتي', '#6D1A2A'], ['أحمر', '#C62828'],
  ['وردي', '#F4A7B9'], ['موف', '#7E57C2'], ['أصفر', '#F2C94C'], ['برتقالي', '#EF6C00'], ['منت', '#98D7C2'],
];
const norm = (s) => String(s || '').trim().replace(/[أإآ]/g, 'ا').replace(/ى/g, 'ي').replace(/ة/g, 'ه').toLowerCase();
const presetHex = (name) => PRESETS.find(([n]) => norm(n) === norm(name))?.[1] || '';

const Swatch = ({ hex, size = 18 }) => (
  <i className="swatch" style={{ width: size, height: size, background: hex || 'transparent', borderStyle: hex ? 'solid' : 'dashed' }} />
);

/* ---------- نموذج الإضافة / التعديل ---------- */
function ItemForm({ type, row, all, onClose, onSaved }) {
  const noun = TABS.find((x) => x[0] === type)[2];
  const [f, setF] = useState({
    name: row?.name || '',
    code: row?.code || '',
    hex: row?.hex || '',
    parent_id: row?.parent_id || '',
    is_active: row ? row.is_active !== false : true,
  });
  const [hexTouched, setHexTouched] = useState(!!row?.hex);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));

  const onName = (v) => {
    set('name', v);
    if (type === 'colors' && !hexTouched) set('hex', presetHex(v));
  };

  // الأب مايبقاش القسم نفسه أو حد من تحته
  const parents = useMemo(() => {
    if (type !== 'categories') return [];
    const banned = new Set(row ? [row.id] : []);
    let grew = true;
    while (grew) {
      grew = false;
      for (const c of all) if (c.parent_id && banned.has(c.parent_id) && !banned.has(c.id)) { banned.add(c.id); grew = true; }
    }
    return all.filter((c) => !banned.has(c.id));
  }, [type, all, row]);

  const save = async () => {
    setBusy(true); setError('');
    const body = { name: f.name.trim(), is_active: f.is_active };
    if (type !== 'categories') body.code = f.code.trim().toUpperCase() || null;
    if (type === 'colors') body.hex = f.hex || null;
    if (type === 'categories') body.parent_id = f.parent_id ? Number(f.parent_id) : null;
    try {
      await api(row ? `/lookups/${type}/${row.id}` : `/lookups/${type}`, { method: row ? 'PUT' : 'POST', body });
      onSaved();
    } catch (e) { setError(e.message); setBusy(false); }
  };

  return (
    <Modal title={row ? `تعديل ${noun}: ${row.name}` : `${noun} جديد`} onClose={onClose}
      actions={<><button onClick={onClose}>إلغاء</button><button className="primary" disabled={busy || !f.name.trim()} onClick={save}>{busy ? '...' : 'حفظ'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="field">
        <label>الاسم *</label>
        <input autoFocus value={f.name} maxLength={type === 'categories' ? 100 : 50} placeholder={type === 'sizes' ? 'مثلاً XL أو 42' : type === 'colors' ? 'مثلاً زيتي' : 'مثلاً تيشرتات'}
          onChange={(e) => onName(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && f.name.trim() && save()} />
      </div>

      {type === 'colors' && (
        <div className="field">
          <label>درجة اللون (بتظهر في الكاشير والموقع)</label>
          <div className="hexrow">
            <input type="color" value={f.hex || '#000000'} onChange={(e) => { setHexTouched(true); set('hex', e.target.value.toUpperCase()); }} aria-label="اختار اللون" />
            <input dir="ltr" value={f.hex} placeholder="#RRGGBB" maxLength={7} onChange={(e) => { setHexTouched(true); set('hex', e.target.value.toUpperCase()); }} />
            {f.hex && <button type="button" className="x" onClick={() => { setHexTouched(true); set('hex', ''); }}>بدون</button>}
          </div>
          <div className="presets">
            {PRESETS.map(([n, h]) => (
              <button type="button" key={n} title={n} className={f.hex === h ? 'on' : ''} onClick={() => { setHexTouched(true); set('hex', h); if (!f.name.trim()) set('name', n); }}>
                <Swatch hex={h} size={16} /><span>{n}</span>
              </button>
            ))}
          </div>
        </div>
      )}

      {type !== 'categories' && (
        <div className="field">
          <label>الكود (اختياري، بيدخل في الـ SKU)</label>
          <input dir="ltr" style={{ textAlign: 'right' }} maxLength={10} value={f.code} placeholder={row ? '' : 'لو سبته فاضي هيتعمل لوحده'} onChange={(e) => set('code', e.target.value.replace(/[^A-Za-z0-9-]/g, '').toUpperCase())} />
          {row && f.code !== row.code && <div className="mut small" style={{ marginTop: 4 }}>الأصناف القديمة هتفضل بالـ SKU بتاعها، الكود الجديد للأصناف الجديدة بس.</div>}
        </div>
      )}

      {type === 'categories' && (
        <div className="field">
          <label>تابع لقسم (اختياري)</label>
          <select value={f.parent_id} onChange={(e) => set('parent_id', e.target.value)}>
            <option value="">قسم رئيسي</option>
            {parents.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </div>
      )}

      <label className="chk"><input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> نشط (يظهر في الاختيارات وأنت بتضيف منتج)</label>
    </Modal>
  );
}

/* ---------- الحذف: نقل منتجات القسم أو إيقاف المقاس/اللون ---------- */
function DeleteFlow({ type, row, all, onClose, onDone }) {
  const noun = TABS.find((x) => x[0] === type)[2];
  const used = row.products_count || 0;
  const [target, setTarget] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const run = async (fn) => {
    setBusy(true); setError('');
    try { await fn(); onDone(); } catch (e) { setError(e.message); setBusy(false); }
  };
  const del = (body) => run(() => api(`/lookups/${type}/${row.id}`, { method: 'DELETE', body }));
  const disable = () => run(() => api(`/lookups/${type}/${row.id}`, { method: 'PUT', body: { is_active: false } }));

  if (!used && !row.children_count) {
    return <Confirm danger busy={busy} text={`حذف ${noun} «${row.name}»؟`} confirmLabel="حذف" onNo={onClose} onYes={() => del()} />;
  }

  if (type === 'categories' && row.children_count) {
    return (
      <Modal title={`حذف «${row.name}»`} onClose={onClose} actions={<button onClick={onClose}>تمام</button>}>
        <p>القسم ده تحته {row.children_count} قسم فرعي. انقلهم لقسم تاني (من «تعديل») أو احذفهم الأول.</p>
      </Modal>
    );
  }

  if (type === 'categories') {
    const others = all.filter((c) => c.id !== row.id);
    return (
      <Modal title={`حذف «${row.name}»`} onClose={onClose}
        actions={<><button onClick={onClose} disabled={busy}>إلغاء</button>
          {row.is_active !== false && <button onClick={disable} disabled={busy}>إيقاف بس</button>}
          <button className="primary danger-solid" disabled={busy || !target} onClick={() => del(target === 'none' ? { uncategorize: true } : { move_to: Number(target) })}>{busy ? '...' : 'انقل واحذف'}</button></>}>
        {error && <div className="err">{error}</div>}
        <p>القسم ده فيه <b>{used}</b> منتج. اختار هتروح فين قبل الحذف:</p>
        <div className="field">
          <select value={target} onChange={(e) => setTarget(e.target.value)} autoFocus>
            <option value="">اختار قسم…</option>
            {others.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            <option value="none">بدون قسم</option>
          </select>
        </div>
      </Modal>
    );
  }

  return (
    <Modal title={`مينفعش حذف «${row.name}»`} onClose={onClose}
      actions={<><button onClick={onClose} disabled={busy}>إغلاق</button>{row.is_active !== false && <button className="primary" disabled={busy} onClick={disable}>{busy ? '...' : `وقّف ال${noun}`}</button>}</>}>
      {error && <div className="err">{error}</div>}
      <p>ال{noun} ده مستخدم في <b>{used}</b> منتج، وحذفه هيبوّظ الفواتير والمخزون القديم.</p>
      <p className="mut">الإيقاف بيخفيه من الاختيارات وأنت بتضيف منتج أو صنف جديد، والأصناف الموجودة بتفضل زي ما هي. لو عايز تشيله من منتج معيّن، وقّف الصنف ده من صفحة المنتج.</p>
    </Modal>
  );
}

/* ---------- قايمة نوع واحد ---------- */
function List({ type, manage, onCount }) {
  const noun = TABS.find((x) => x[0] === type)[2];
  const [rows, setRows] = useState(null);
  const [q, setQ] = useState('');
  const [form, setForm] = useState(null); // {row|null}
  const [del, setDel] = useState(null);
  const [error, setError] = useState('');
  const [moving, setMoving] = useState(false);
  const sortable = type !== 'categories';

  const load = useCallback(() => api(`/lookups/${type}`, { query: { counts: 1 } })
    .then((r) => { setRows(r); onCount(type, r.length); setError(''); })
    .catch((e) => setError(e.message)), [type, onCount]);
  useEffect(() => { setRows(null); load(); }, [load]);

  // إظهار/إخفاء القسم من شاشة البيع (منتجاته بتفضل بتتباع بالباركود والبحث)
  const togglePos = async (r) => {
    const v = r.show_in_pos === false;
    setRows((rs) => rs.map((x) => (x.id === r.id ? { ...x, show_in_pos: v } : x)));
    try { await api(`/lookups/${type}/${r.id}`, { method: 'PUT', body: { show_in_pos: v } }); } catch (e) { setError(e.message); load(); }
  };
  const toggle = async (r) => {
    setRows((rs) => rs.map((x) => (x.id === r.id ? { ...x, is_active: !r.is_active } : x)));
    try { await api(`/lookups/${type}/${r.id}`, { method: 'PUT', body: { is_active: !r.is_active } }); } catch (e) { setError(e.message); load(); }
  };

  const move = async (i, dir) => {
    const j = i + dir;
    if (j < 0 || j >= rows.length || moving) return;
    const next = [...rows];
    [next[i], next[j]] = [next[j], next[i]];
    setRows(next);
    setMoving(true);
    try { await api(`/lookups/${type}/reorder`, { method: 'POST', body: { ids: next.map((r) => r.id) } }); } catch (e) { setError(e.message); load(); } finally { setMoving(false); }
  };

  // الأقسام: الرئيسي وتحته الفرعي
  const ordered = useMemo(() => {
    if (!rows) return [];
    if (type !== 'categories') return rows.map((r) => ({ r, depth: 0 }));
    const kids = new Map();
    for (const r of rows) { const k = r.parent_id || 0; if (!kids.has(k)) kids.set(k, []); kids.get(k).push(r); }
    const out = [];
    const ids = new Set(rows.map((r) => r.id));
    const walk = (pid, depth) => (kids.get(pid) || []).forEach((r) => { out.push({ r, depth }); if (depth < 6) walk(r.id, depth + 1); });
    walk(0, 0);
    rows.filter((r) => r.parent_id && !ids.has(r.parent_id)).forEach((r) => out.push({ r, depth: 0 }));
    return out;
  }, [rows, type]);

  const term = norm(q);
  const shown = term ? ordered.filter(({ r }) => norm(r.name).includes(term) || norm(r.code).includes(term)) : ordered;
  const parentName = (id) => rows?.find((c) => c.id === id)?.name;

  return (
    <div className="panel">
      <div className="bar" style={{ marginBottom: 10 }}>
        <input style={{ maxWidth: 260 }} placeholder={`ابحث في ${TABS.find((x) => x[0] === type)[1]}`} value={q} onChange={(e) => setQ(e.target.value)} />
        <span className="grow" />
        {manage && <button className="primary" onClick={() => setForm({ row: null })}>+ {noun} جديد</button>}
      </div>
      {sortable && manage && rows?.length > 1 && !term && <div className="mut small" style={{ marginBottom: 8 }}>الترتيب هنا هو ترتيب الظهور في الكاشير والموقع، غيّره بالأسهم.</div>}
      {error && <div className="err">{error}</div>}
      <div style={{ overflowX: 'auto' }}>
        <table className="lk-table">
          <thead>
            <tr>
              {sortable && manage && <th style={{ width: 64 }}>ترتيب</th>}
              <th>الاسم</th>
              {type === 'categories' && <th className="hide-sm">تابع لـ</th>}
              {type === 'colors' && <th className="hide-sm">الدرجة</th>}
              {type !== 'categories' && <th className="hide-sm">الكود</th>}
              <th>المنتجات</th>
              <th>الحالة</th>
              {type === 'categories' && <th title="القسم المخفي مايظهرش في شاشة البيع، ومنتجاته بتتباع بالباركود والبحث عادي">شاشة البيع</th>}
              {manage && <th />}
            </tr>
          </thead>
          <tbody>
            {shown.map(({ r, depth }, idx) => {
              const i = rows.indexOf(r);
              return (
                <tr key={r.id} className={r.is_active === false ? 'off' : ''}>
                  {sortable && manage && (
                    <td className="ord">
                      {!term && <>
                        <button className="x" disabled={i === 0 || moving} onClick={() => move(i, -1)} aria-label="لفوق">▲</button>
                        <button className="x" disabled={i === rows.length - 1 || moving} onClick={() => move(i, 1)} aria-label="لتحت">▼</button>
                      </>}
                    </td>
                  )}
                  <td>
                    <span style={{ paddingInlineStart: depth * 18 }} className="lk-name">
                      {depth > 0 && <span className="mut" style={{ marginInlineEnd: 6 }}>↳</span>}
                      {type === 'colors' && <Swatch hex={r.hex} />}
                      <b>{r.name}</b>
                    </span>
                  </td>
                  {type === 'categories' && <td className="mut small hide-sm">{r.parent_id ? parentName(r.parent_id) || '—' : '—'}</td>}
                  {type === 'colors' && <td dir="ltr" style={{ textAlign: 'right' }} className="small mut hide-sm">{r.hex || 'مش محدد'}</td>}
                  {type !== 'categories' && <td dir="ltr" style={{ textAlign: 'right' }} className="small hide-sm">{r.code}</td>}
                  <td>{r.products_count ? <span className="chip">{r.products_count} منتج</span> : <span className="mut small">مش مستخدم</span>}</td>
                  <td>
                    {manage
                      ? <label className="switch" title={r.is_active === false ? 'موقوف' : 'نشط'}><input type="checkbox" checked={r.is_active !== false} onChange={() => toggle(r)} /><span /></label>
                      : r.is_active === false ? <span className="chip danger">موقوف</span> : <span className="chip">نشط</span>}
                  </td>
                  {type === 'categories' && (
                    <td>
                      {manage
                        ? <label className="switch" title={r.show_in_pos === false ? 'مخفي من شاشة البيع' : 'ظاهر في شاشة البيع'}><input type="checkbox" checked={r.show_in_pos !== false} onChange={() => togglePos(r)} /><span /></label>
                        : r.show_in_pos === false ? <span className="chip">مخفي</span> : <span className="chip">ظاهر</span>}
                    </td>
                  )}
                  {manage && (
                    <td style={{ whiteSpace: 'nowrap' }}>
                      <button className="x" onClick={() => setForm({ row: r })}>تعديل</button>
                      <button className="x danger" onClick={() => setDel(r)}>حذف</button>
                    </td>
                  )}
                </tr>
              );
            })}
            {rows && shown.length === 0 && (
              <tr><td colSpan={8} className="empty">{term ? 'مفيش نتايج.' : `مفيش ${TABS.find((x) => x[0] === type)[1]} لسه.`}{manage && !term && <> <button className="linkbtn" onClick={() => setForm({ row: null })}>أضف أول {noun}</button></>}</td></tr>
            )}
            {!rows && <tr><td colSpan={8} className="empty">...</td></tr>}
          </tbody>
        </table>
      </div>
      {form && <ItemForm type={type} row={form.row} all={rows || []} onClose={() => setForm(null)} onSaved={() => { setForm(null); load(); }} />}
      {del && <DeleteFlow type={type} row={del} all={rows || []} onClose={() => setDel(null)} onDone={() => { setDel(null); load(); }} />}
    </div>
  );
}

export default function Catalog() {
  const { can } = useAuth();
  const manage = can('products.update');
  const [tab, setTab] = useState(() => { try { return localStorage.getItem('pos_catalog_tab') || 'categories'; } catch { return 'categories'; } });
  const [counts, setCounts] = useState({});
  const onCount = useCallback((type, n) => setCounts((c) => (c[type] === n ? c : { ...c, [type]: n })), []);
  const pick = (k) => { setTab(k); try { localStorage.setItem('pos_catalog_tab', k); } catch { /* ignore */ } };

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>الأقسام والمقاسات والألوان</h2>
        <span className="grow" />
        <div className="tabs-top" role="tablist">
          {TABS.map(([k, label]) => (
            <button key={k} role="tab" aria-selected={tab === k} className={tab === k ? 'on' : ''} onClick={() => pick(k)}>
              {label}{counts[k] != null && <span className="mut small"> ({counts[k]})</span>}
            </button>
          ))}
        </div>
      </div>
      {!manage && <div className="hintbox" style={{ marginBottom: 12 }}>عندك صلاحية عرض بس. التعديل محتاج صلاحية «تعديل المنتجات».</div>}
      <List key={tab} type={tab} manage={manage} onCount={onCount} />
    </div>
  );
}
