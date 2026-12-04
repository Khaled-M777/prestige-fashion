import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { api, money, getBranch } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Modal, Confirm, Pager, Dot } from './ui.jsx';
import LabelsModal from './Labels.jsx';

const EMPTY = { name: '', code: '', category_id: '', season: '', sale_price: '', cost_price: '', description: '', is_active: true, size_ids: [], color_ids: [] };

/* ---------- اختيار متعدد بشرائح + إضافة سريعة ---------- */
function Chips({ items, selected, onToggle, render, onAdd, addPlaceholder }) {
  const [v, setV] = useState('');
  return (
    <div>
      <div className="chips">
        {items.map((i) => (
          <button type="button" key={i.id} className={'cp' + (selected.includes(i.id) ? ' on' : '')} onClick={() => onToggle(i.id)}>{render(i)}</button>
        ))}
        {items.length === 0 && <span className="mut small">مفيش عناصر لسه، أضف من تحت.</span>}
      </div>
      {onAdd && (
        <div className="quickadd">
          <input value={v} placeholder={addPlaceholder} onChange={(e) => setV(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); if (v.trim()) { onAdd(v.trim()); setV(''); } } }} />
          <button type="button" disabled={!v.trim()} onClick={() => { onAdd(v.trim()); setV(''); }}>+ إضافة</button>
        </div>
      )}
    </div>
  );
}

/* ---------- نموذج المنتج (جديد / تعديل) ---------- */
function ProductForm({ product, lookups, reloadLookups, onClose, onSaved }) {
  const { can, user } = useAuth();
  // فصل الفروع: المالك يحدد المنتج تبع أنهي فرع (أو مشترك)
  const pickBranch = !!user?.tenant?.branch_isolation && user?.is_owner && (user?.branches?.length || 0) > 1;
  const [scope, setScope] = useState(product ? String(product.branch_scope ?? 0) : String(getBranch() || 0));
  const isNew = !product;
  const [f, setF] = useState(product ? {
    ...EMPTY, name: product.name, code: product.code, category_id: product.category?.id || '', season: product.season || '',
    sale_price: product.sale_price, cost_price: product.cost_price ?? '', description: product.description || '', is_active: product.is_active,
  } : EMPTY);
  const [cur, setCur] = useState(product);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [nv, setNv] = useState({ size_id: '', color_id: '' });
  const [delVar, setDelVar] = useState(null);
  const showCost = isNew || (product && 'cost_price' in product);
  const set = (k, v) => setF((p) => ({ ...p, [k]: v }));
  const toggle = (k, id) => set(k, f[k].includes(id) ? f[k].filter((x) => x !== id) : [...f[k], id]);
  const count = Math.max(1, f.size_ids.length) * Math.max(1, f.color_ids.length);

  const body = () => ({
    name: f.name.trim(), category_id: f.category_id || null, season: f.season.trim() || null,
    sale_price: Number(f.sale_price), cost_price: f.cost_price === '' ? null : Number(f.cost_price),
    description: f.description.trim() || null, is_active: f.is_active,
    ...(pickBranch ? { branch_scope: Number(scope) } : {}),
  });

  const save = async () => {
    setBusy(true); setError('');
    try {
      if (isNew) {
        const b = body();
        if (f.size_ids.length) b.size_ids = f.size_ids;
        if (f.color_ids.length) b.color_ids = f.color_ids;
        await api('/products', { method: 'POST', body: b });
      } else {
        await api(`/products/${product.id}`, { method: 'PUT', body: body() });
      }
      onSaved();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  const refresh = async () => setCur(await api(`/products/${product.id}`));
  const act = async (fn) => { setError(''); try { await fn(); await refresh(); } catch (e) { setError(e.message); } };
  const addLookup = (type) => async (name) => {
    try {
      const r = await api(`/lookups/${type}`, { method: 'POST', body: { name } }); // الكود بيتعمل تلقائي
      await reloadLookups();
      if (isNew && type !== 'categories') toggle(type === 'sizes' ? 'size_ids' : 'color_ids', r.id);
      if (type === 'categories') set('category_id', r.id);
    } catch (e) { setError(e.message); }
  };

  return (
    <Modal wide title={isNew ? 'منتج جديد' : `تعديل: ${product.name}`} onClose={onClose}
      actions={<><button onClick={onClose}>{isNew ? 'إلغاء' : 'إغلاق'}</button><button className="primary" disabled={busy || !f.name.trim() || f.sale_price === ''} onClick={save}>{busy ? '...' : isNew ? 'حفظ المنتج' : 'حفظ التعديلات'}</button></>}>
      {error && <div className="err">{error}</div>}
      <div className="g2">
        <div className="field"><label>اسم المنتج *</label><input value={f.name} onChange={(e) => set('name', e.target.value)} /></div>
        <div className="field"><label>كود الموديل</label><input dir="ltr" style={{ textAlign: 'right' }} value={isNew ? '' : f.code} placeholder={isNew ? 'بيتعمل تلقائي بعد الحفظ' : ''} readOnly tabIndex={-1} className="ro" title="السيستم بيعمل الكود لوحده ومش بيتغير" /></div>
        <div className="field"><label>سعر البيع *</label><input type="number" min="0" step="0.01" value={f.sale_price} onChange={(e) => set('sale_price', e.target.value)} /></div>
        {pickBranch && (
          <div className="field"><label>تبع فرع</label>
            <select value={scope} onChange={(e) => setScope(e.target.value)}>
              {user.branches.map((b) => <option key={b.id} value={b.id}>{b.name} بس</option>)}
              <option value="0">كل الفروع (مشترك)</option>
            </select></div>
        )}
        {showCost && <div className="field"><label>سعر التكلفة</label><input type="number" min="0" step="0.01" value={f.cost_price} onChange={(e) => set('cost_price', e.target.value)} /></div>}
        <div className="field">
          <label>التصنيف</label>
          <select value={f.category_id} onChange={(e) => set('category_id', e.target.value ? Number(e.target.value) : '')}>
            <option value="">بدون تصنيف</option>
            {lookups.categories.filter((c) => c.is_active !== false || c.id === f.category_id).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </div>
        <div className="field"><label>الموسم</label><input value={f.season} placeholder="صيفي / شتوي" onChange={(e) => set('season', e.target.value)} /></div>
      </div>
      <div className="field"><label>وصف (اختياري)</label><input value={f.description} onChange={(e) => set('description', e.target.value)} /></div>
      <label className="chk"><input type="checkbox" checked={f.is_active} onChange={(e) => set('is_active', e.target.checked)} /> المنتج نشط (يظهر في الكاشير)</label>

      {isNew ? (
        <>
          <div className="field"><label>المقاسات</label>
            <Chips items={lookups.sizes.filter((x) => x.is_active !== false || f.size_ids.includes(x.id))} selected={f.size_ids} onToggle={(id) => toggle('size_ids', id)} render={(s) => s.name} onAdd={addLookup('sizes')} addPlaceholder="مقاس جديد (مثلاً XL)" />
          </div>
          <div className="field"><label>الألوان</label>
            <Chips items={lookups.colors.filter((x) => x.is_active !== false || f.color_ids.includes(x.id))} selected={f.color_ids} onToggle={(id) => toggle('color_ids', id)} render={(c) => <><Dot hex={c.hex} />{c.name}</>} onAdd={addLookup('colors')} addPlaceholder="لون جديد (مثلاً أسود)" />
          </div>
          <div className="hintbox">هيتعمل <b>{count}</b> صنف (كل مقاس × كل لون)، وكل صنف ليه باركود تلقائي. الأرصدة بتتضاف بعدين من المخزون.</div>
        </>
      ) : (
        <div className="field">
          <label>الأصناف (مقاس / لون)</label>
          <div style={{ overflowX: 'auto' }}>
            <table>
              <thead><tr><th>المقاس</th><th>اللون</th><th>SKU</th><th>الباركود</th><th>السعر</th><th>نشط</th>{can('products.update') && <th />}</tr></thead>
              <tbody>
                {cur.variants.map((v) => (
                  <tr key={v.id} style={!v.is_active ? { opacity: 0.55 } : undefined}>
                    <td>{v.size?.name || '—'}</td>
                    <td>{v.color ? <><Dot hex={lookups.colors.find((c) => c.id === v.color.id)?.hex} />{v.color.name}</> : '—'}</td>
                    <td dir="ltr" style={{ textAlign: 'right' }} className="small">{v.sku}</td>
                    <td dir="ltr" style={{ textAlign: 'right' }} className="small">{v.barcode}</td>
                    <td>{money(v.sale_price)}</td>
                    <td><input type="checkbox" style={{ width: 'auto' }} checked={v.is_active} onChange={(e) => act(() => api(`/variants/${v.id}`, { method: 'PUT', body: { is_active: e.target.checked } }))} /></td>
                    <td><button className="x danger" onClick={() => setDelVar(v)}>حذف</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="quickadd" style={{ marginTop: 10 }}>
            <select value={nv.size_id} onChange={(e) => setNv({ ...nv, size_id: e.target.value })}><option value="">مقاس</option>{lookups.sizes.filter((x) => x.is_active !== false).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
            <select value={nv.color_id} onChange={(e) => setNv({ ...nv, color_id: e.target.value })}><option value="">لون</option>{lookups.colors.filter((x) => x.is_active !== false).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>
            <button disabled={!nv.size_id && !nv.color_id} onClick={() => act(async () => { await api(`/products/${product.id}/variants`, { method: 'POST', body: { size_id: nv.size_id ? Number(nv.size_id) : null, color_id: nv.color_id ? Number(nv.color_id) : null } }); setNv({ size_id: '', color_id: '' }); })}>+ إضافة صنف</button>
          </div>
        </div>
      )}
      {delVar && <Confirm danger text={`حذف الصنف ${delVar.size?.name || ''} ${delVar.color?.name || ''}؟ لو عليه رصيد أو مبيعات مش هيتحذف.`} confirmLabel="حذف" onNo={() => setDelVar(null)} onYes={() => { const id = delVar.id; setDelVar(null); act(() => api(`/variants/${id}`, { method: 'DELETE' })); }} />}
    </Modal>
  );
}

/* ---------- استيراد CSV ---------- */
function ImportModal({ onClose, onDone }) {
  const [file, setFile] = useState(null);
  const [branches, setBranches] = useState([]);
  const [whs, setWhs] = useState([]);
  const [loc, setLoc] = useState('');
  const [createLookups, setCreateLookups] = useState(true);
  const [res, setRes] = useState(null);
  const [errs, setErrs] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api('/branches').then(setBranches).catch(() => {});
    api('/warehouses').then(setWhs).catch(() => {});
  }, []);

  const run = async (dry) => {
    setBusy(true); setError(''); setErrs(null); if (dry) setRes(null);
    try {
      const fd = new FormData();
      fd.append('file', file);
      fd.append('dry_run', dry ? '1' : '0');
      fd.append('create_lookups', createLookups ? '1' : '0');
      if (loc) { const [t, id] = loc.split(':'); fd.append('location[type]', t); fd.append('location[id]', id); }
      const r = await api('/products/import', { method: 'POST', body: fd });
      setRes(r);
      if (!dry) onDone();
    } catch (e) {
      setError(e.message);
      if (e.errors && Array.isArray(e.errors)) setErrs(e.errors);
    } finally { setBusy(false); }
  };

  const template = async () => {
    const r = await api('/products/import-template', { raw: true });
    const blob = await r.blob();
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob); a.download = 'products-template.csv'; a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 5000);
  };

  return (
    <Modal wide title="استيراد منتجات من CSV" onClose={onClose}
      actions={<><button onClick={onClose}>إغلاق</button><button disabled={!file || busy} onClick={() => run(true)}>{busy ? '...' : 'معاينة'}</button><button className="primary" disabled={!file || busy || !res || !res.dry_run} onClick={() => run(false)}>استيراد فعلي</button></>}>
      <div className="hintbox">
        الملف سطر لكل صنف (مقاس/لون): <b dir="ltr">code, name, category, size, color, sale_price, cost_price, barcode, quantity</b>.
        عمود <b dir="ltr">code</b> اختياري: سيبه فاضي للمنتجات الجديدة والسيستم يعمل الكود لوحده، والسطور اللي ليها نفس الاسم بتبقى منتج واحد. احفظ ملف Excel بصيغة <b>CSV UTF-8</b>. لو في خطأ في أي سطر مفيش حاجة بتتسجل. رفع نفس الملف تاني آمن (الأصناف الموجودة بتتخطى).
        <div style={{ marginTop: 8 }}><button type="button" onClick={template}>تحميل ملف نموذج</button></div>
      </div>
      <div className="field"><label>ملف CSV</label><input type="file" accept=".csv,text/csv" onChange={(e) => { setFile(e.target.files[0] || null); setRes(null); setErrs(null); setError(''); }} /></div>
      <div className="field">
        <label>مكان الرصيد (لو الملف فيه عمود quantity)</label>
        <select value={loc} onChange={(e) => { setLoc(e.target.value); setRes(null); }}>
          <option value="">من غير رصيد</option>
          {whs.map((w) => <option key={'w' + w.id} value={`warehouse:${w.id}`}>مخزن: {w.name}</option>)}
          {branches.map((b) => <option key={'b' + b.id} value={`branch:${b.id}`}>فرع: {b.name}</option>)}
        </select>
      </div>
      <label className="chk"><input type="checkbox" checked={createLookups} onChange={(e) => { setCreateLookups(e.target.checked); setRes(null); }} /> إنشاء التصنيفات والمقاسات والألوان الجديدة تلقائيًا</label>
      {error && <div className="err">{error}</div>}
      {errs && (
        <div className="errlist">
          {errs.slice(0, 50).map((e, i) => <div key={i}><b>سطر {e.line}:</b> {e.error}</div>)}
          {errs.length > 50 && <div className="mut small">... و{errs.length - 50} خطأ تاني</div>}
        </div>
      )}
      {res && (
        <div className={res.dry_run ? 'hintbox' : 'ok'}>
          <b>{res.dry_run ? 'المعاينة سليمة — لسه ما اتسجلش حاجة:' : 'تم الاستيراد:'}</b>
          <div className="sumgrid">
            <span>الصفوف: {res.rows}</span><span>منتجات جديدة: {res.new_products}</span><span>أصناف جديدة: {res.new_variants}</span>
            <span>أصناف متخطاة: {res.skipped_variants}</span><span>تصنيفات جديدة: {res.new_categories}</span><span>مقاسات جديدة: {res.new_sizes}</span>
            <span>ألوان جديدة: {res.new_colors}</span><span>قطع في الرصيد: {res.stock_units}</span>
          </div>
        </div>
      )}
    </Modal>
  );
}

/* ---------- الصفحة ---------- */
export default function Products({ go }) {
  const { can } = useAuth();
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState(null);
  const [q, setQ] = useState('');
  const [cat, setCat] = useState('');
  const [act, setAct] = useState('');
  const [page, setPage] = useState(1);
  const [lookups, setLookups] = useState({ categories: [], sizes: [], colors: [] });
  const [form, setForm] = useState(null); // {product|null}
  const [imp, setImp] = useState(false);
  const [labels, setLabels] = useState(null); // {initial,title}
  const [del, setDel] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);

  const reloadLookups = useCallback(async () => {
    const [categories, sizes, colors] = await Promise.all(['categories', 'sizes', 'colors'].map((t) => api(`/lookups/${t}`)));
    setLookups({ categories, sizes, colors });
  }, []);
  useEffect(() => { reloadLookups().catch((e) => setError(e.message)); }, [reloadLookups]);

  const load = useCallback(() => {
    setLoading(true);
    return api('/products', { query: { search: q, category_id: cat, active: act, page } })
      .then((r) => { setRows(r.data); setMeta(r.meta); setError(''); })
      .catch((e) => setError(e.message)).finally(() => setLoading(false));
  }, [q, cat, act, page]);
  useEffect(() => { const t = setTimeout(load, q ? 250 : 0); return () => clearTimeout(t); }, [load, q]);
  useEffect(() => { setPage(1); }, [q, cat, act]);

  const openEdit = async (p) => { try { setForm({ product: await api(`/products/${p.id}`) }); } catch (e) { setError(e.message); } };
  const remove = async () => {
    setBusy(true);
    try { await api(`/products/${del.id}`, { method: 'DELETE' }); setDel(null); load(); } catch (e) { setError(e.message); setDel(null); } finally { setBusy(false); }
  };
  const sizesOf = (p) => [...new Set(p.variants.map((v) => v.size?.name).filter(Boolean))];
  const colorsOf = (p) => [...new Set(p.variants.map((v) => v.color?.name).filter(Boolean))];
  const hasCost = useMemo(() => rows.some((p) => 'cost_price' in p), [rows]);

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>المنتجات</h2>
        <span className="grow" />
        {go && <button onClick={() => go('catalog')}>الأقسام والمقاسات والألوان</button>}
        {can('products.print_labels') && <button onClick={() => setLabels({ initial: [] })}>طباعة باركود</button>}
        {can('products.import') && <button onClick={() => setImp(true)}>استيراد CSV</button>}
        {can('products.create') && <button className="primary" onClick={() => setForm({ product: null })}>+ منتج جديد</button>}
      </div>
      <div className="bar">
        <input style={{ maxWidth: 320 }} placeholder="ابحث بالاسم أو الكود" value={q} onChange={(e) => setQ(e.target.value)} />
        <select style={{ width: 'auto' }} value={cat} onChange={(e) => setCat(e.target.value)}>
          <option value="">كل التصنيفات</option>
          {lookups.categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
        </select>
        <select style={{ width: 'auto' }} value={act} onChange={(e) => setAct(e.target.value)}>
          <option value="">الكل</option><option value="1">نشط</option><option value="0">موقوف</option>
        </select>
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>المنتج</th><th>التصنيف</th><th>المقاسات</th><th>الألوان</th><th>سعر البيع</th>{hasCost && <th>التكلفة</th>}<th>الحالة</th><th /></tr></thead>
          <tbody>
            {rows.map((p) => (
              <tr key={p.id} style={!p.is_active ? { opacity: 0.6 } : undefined}>
                <td><b>{p.name}</b><div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{p.code}</div></td>
                <td>{p.category?.name || '—'}</td>
                <td className="small">{sizesOf(p).join(' · ') || '—'}</td>
                <td className="small">{colorsOf(p).join(' · ') || '—'}</td>
                <td><b>{money(p.sale_price)}</b></td>
                {hasCost && <td className="mut">{'cost_price' in p ? money(p.cost_price) : '—'}</td>}
                <td>{p.is_active ? <span className="chip">نشط</span> : <span className="chip danger">موقوف</span>}</td>
                <td style={{ whiteSpace: 'nowrap' }}>
                  {can('products.print_labels') && <button className="x" title="ملصق لكل مقاس/لون" onClick={() => setLabels({ title: `باركود: ${p.name}`, initial: p.variants.filter((v) => v.is_active).map((v) => ({ variant: { ...v, product_name: p.name }, copies: 1 })) })}>باركود</button>}
                  {can('products.update') && <button className="x" onClick={() => openEdit(p)}>تعديل</button>}
                  {can('products.delete') && <button className="x danger" onClick={() => setDel(p)}>حذف</button>}
                </td>
              </tr>
            ))}
            {!loading && rows.length === 0 && <tr><td colSpan={8} className="mut" style={{ textAlign: 'center', padding: 32 }}>مفيش منتجات. أضف منتج أو استورد من ملف CSV.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={meta} onPage={setPage} />
      {form && <ProductForm product={form.product} lookups={lookups} reloadLookups={reloadLookups} onClose={() => { setForm(null); load(); }} onSaved={() => { setForm(null); load(); }} />}
      {labels && <LabelsModal initial={labels.initial} title={labels.title} onClose={() => setLabels(null)} />}
      {imp && <ImportModal onClose={() => setImp(false)} onDone={load} />}
      {del && <Confirm danger busy={busy} text={`حذف المنتج «${del.name}» بكل أصنافه؟ لو عليه رصيد أو مبيعات مش هيتحذف.`} confirmLabel="حذف" onNo={() => setDel(null)} onYes={remove} />}
    </div>
  );
}
