import React, { useEffect, useMemo, useRef, useState } from 'react';
import { api } from './api.js';
import { printHtml } from './print.js';
import { Modal } from './ui.jsx';
import { VariantPicker, vn } from './stockui.jsx';

// مقاسات الملصقات الشائعة (بالملّي). آخر مقاس اتستخدم بيتحفظ على الجهاز.
const PRESETS = [
  ['50x30', 'ملصق 50×30 مم (الأشهر)'],
  ['40x30', 'ملصق 40×30 مم'],
  ['38x25', 'ملصق 38×25 مم'],
  ['60x40', 'ملصق 60×40 مم'],
  ['72x40', 'ورق الإيصال 80 مم (من غير طابعة ملصقات)'],
];
const SKEY = 'pos_label_size';
const loadSize = () => { try { return localStorage.getItem(SKEY) || '50x30'; } catch { return '50x30'; } };
const MAX_TOTAL = 2000;
const MAX_LINES = 200;

async function fetchLabels(lines, w, h) {
  const res = await api('/labels', {
    method: 'POST', raw: true,
    body: { width_mm: w, height_mm: h, items: lines.map((l) => ({ variant_id: l.variant.id, copies: Number(l.copies) })) },
  });
  if (!res.ok) {
    const d = await res.json().catch(() => ({}));
    throw new Error((d.errors && Object.values(d.errors)[0]?.[0]) || d.message || 'تعذر تجهيز الملصقات');
  }
  return res.text();
}

/**
 * طباعة ملصقات باركود.
 * initial: [{variant, copies}] — مثلاً كل مقاسات منتج، أو البضاعة اللي لسه مستلمة بكمياتها
 */
export default function LabelsModal({ initial = [], title = 'طباعة ملصقات الباركود', onClose }) {
  const [lines, setLines] = useState(() => initial.filter((l) => l.variant).map((l) => ({ variant: l.variant, copies: Math.max(1, Number(l.copies) || 1) })));
  const [size, setSize] = useState(loadSize);
  const [custom, setCustom] = useState({ w: 50, h: 30 });
  const [all, setAll] = useState('');
  const [preview, setPreview] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const frame = useRef(null);

  const [w, h] = size === 'custom' ? [Number(custom.w), Number(custom.h)] : size.split('x').map(Number);
  const total = lines.reduce((a, l) => a + (Number(l.copies) || 0), 0);
  const sizeOk = w >= 20 && w <= 200 && h >= 15 && h <= 200;
  const valid = lines.length > 0 && lines.length <= MAX_LINES && lines.every((l) => Number(l.copies) >= 1 && Number(l.copies) <= 500) && total <= MAX_TOTAL && sizeOk;

  useEffect(() => { try { localStorage.setItem(SKEY, size); } catch { /* ignore */ } }, [size]);
  useEffect(() => { setPreview(''); }, [lines, w, h]);

  const add = (v) => setLines((ls) => (ls.some((l) => l.variant.id === v.id)
    ? ls.map((l) => (l.variant.id === v.id ? { ...l, copies: Number(l.copies) + 1 } : l))
    : [...ls, { variant: v, copies: 1 }]));
  const upd = (id, copies) => setLines((ls) => ls.map((l) => (l.variant.id === id ? { ...l, copies } : l)));
  const del = (id) => setLines((ls) => ls.filter((l) => l.variant.id !== id));
  const applyAll = () => { const n = Number(all); if (n >= 1) setLines((ls) => ls.map((l) => ({ ...l, copies: n }))); };

  const showPreview = async () => {
    setBusy(true); setError('');
    // المعاينة بأول 6 ملصقات بس عشان تبقى سريعة
    const sample = [];
    let left = 6;
    for (const l of lines) { if (left <= 0) break; const c = Math.min(left, Number(l.copies)); sample.push({ ...l, copies: c }); left -= c; }
    try { setPreview(await fetchLabels(sample, w, h)); } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  const print = async () => {
    setBusy(true); setError('');
    try {
      await printHtml(await fetchLabels(lines, w, h), 'label');
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  const previewDoc = useMemo(() => (preview
    ? preview.replace('</style>', 'body{display:flex;flex-wrap:wrap;gap:6px;padding:6px;background:#eee}.label{background:#fff;outline:1px dashed #999;page-break-after:auto}</style>')
    : ''), [preview]);

  return (
    <Modal wide title={title} onClose={onClose}
      actions={<>
        <button onClick={onClose}>إغلاق</button>
        <button disabled={!valid || busy} onClick={showPreview}>معاينة</button>
        <button className="primary" disabled={!valid || busy} onClick={print}>{busy ? '...' : `طباعة ${total} ملصق`}</button>
      </>}>
      {error && <div className="err">{error}</div>}
      <div className="g2">
        <div className="field"><label>مقاس الملصق</label>
          <select value={size} onChange={(e) => setSize(e.target.value)}>
            {PRESETS.map(([k, n]) => <option key={k} value={k}>{n}</option>)}
            <option value="custom">مقاس تاني...</option>
          </select>
        </div>
        {size === 'custom' ? (
          <div className="field"><label>العرض × الارتفاع (مم)</label>
            <div style={{ display: 'flex', gap: 8 }}>
              <input type="number" min="20" max="200" dir="ltr" value={custom.w} onChange={(e) => setCustom({ ...custom, w: e.target.value })} />
              <input type="number" min="15" max="200" dir="ltr" value={custom.h} onChange={(e) => setCustom({ ...custom, h: e.target.value })} />
            </div>
            {!sizeOk && <div className="mut small" style={{ color: 'var(--bad)' }}>العرض من 20 لـ 200 والارتفاع من 15 لـ 200.</div>}
          </div>
        ) : (
          <div className="field"><label>عدد واحد لكل الأصناف</label>
            <div style={{ display: 'flex', gap: 8 }}>
              <input type="number" min="1" max="500" dir="ltr" placeholder="مثلاً 3" value={all} onChange={(e) => setAll(e.target.value)} />
              <button type="button" disabled={!lines.length || !(Number(all) >= 1)} onClick={applyAll}>تطبيق</button>
            </div>
          </div>
        )}
      </div>
      <div className="hintbox" style={{ marginTop: 0 }}>
        في إعدادات الطابعة اختار نفس مقاس الملصق، وخلّي الهوامش <b>بلا (None)</b> والمقياس <b>100%</b>. طابعة الإيصالات 80 مم بتطبع الملصقات على ورق الإيصال العادي، لكن عشان ملصقات لازقة محتاج طابعة ملصقات.
      </div>
      <div className="field"><label>الأصناف</label><VariantPicker onPick={add} /></div>
      {lines.length ? (
        <table>
          <thead><tr><th>الصنف</th><th style={{ width: 120 }}>عدد الملصقات</th><th /></tr></thead>
          <tbody>
            {lines.map((l) => (
              <tr key={l.variant.id}>
                <td>{vn(l.variant)}<div className="mut small" dir="ltr" style={{ textAlign: 'start' }}>{l.variant.barcode}</div></td>
                <td><input type="number" min="1" max="500" dir="ltr" value={l.copies} onChange={(e) => upd(l.variant.id, e.target.value)} /></td>
                <td><button type="button" className="x danger" onClick={() => del(l.variant.id)}>✕</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : <div className="mut small" style={{ padding: '10px 0' }}>امسح باركود أو دوّر على صنف عشان تضيفه.</div>}
      {lines.length > 0 && (
        <div className="mut small" style={{ marginTop: 8 }}>
          الإجمالي: <b>{total}</b> ملصق لـ <b>{lines.length}</b> صنف.
          {total > MAX_TOTAL && <span style={{ color: 'var(--bad)' }}> الحد الأقصى {MAX_TOTAL} ملصق في المرة، قسّمهم على مرتين.</span>}
          {lines.some((l) => Number(l.copies) > 500) && <span style={{ color: 'var(--bad)' }}> أقصى عدد للصنف الواحد 500 ملصق.</span>}
          {lines.length > MAX_LINES && <span style={{ color: 'var(--bad)' }}> الحد الأقصى {MAX_LINES} صنف في المرة.</span>}
        </div>
      )}
      {previewDoc && (
        <div className="field" style={{ marginTop: 12 }}><label>معاينة (أول 6 ملصقات)</label>
          <iframe ref={frame} title="معاينة الملصقات" srcDoc={previewDoc} style={{ width: '100%', height: 230, border: '1px solid var(--line)', borderRadius: 10, background: '#fff' }} />
        </div>
      )}
    </Modal>
  );
}
