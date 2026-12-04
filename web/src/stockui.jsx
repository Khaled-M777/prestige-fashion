import React, { useEffect, useRef, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';

export const vn = (v) => (v ? [v.product || v.product_name, v.size?.name ?? (typeof v.size === 'string' ? v.size : null), v.color?.name ?? (typeof v.color === 'string' ? v.color : null)].filter(Boolean).join(' · ') : '—');
export const dt = (v) => (v ? new Date(v).toLocaleString('ar-EG', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
export const locKey = (l) => (l ? `${l.type}:${l.id}` : '');
export const parseLoc = (k) => { const [type, id] = k.split(':'); return { type, id: Number(id) }; };
export const locName = (l) => (l ? `${l.type === 'warehouse' ? 'مخزن' : 'فرع'}: ${l.name || '—'}` : '—');

// كل الأماكن (فروع + مخازن) المتاحة للمستخدم، بصيغة قابلة للاختيار
export function useLocations() {
  const { user } = useAuth();
  const [locs, setLocs] = useState([]);
  useEffect(() => {
    Promise.all([api('/branches').catch(() => user.branches || []), api('/warehouses').catch(() => user.warehouses || [])]).then(([b, w]) => {
      setLocs([
        ...b.filter((x) => x.is_active !== false).map((x) => ({ type: 'branch', id: x.id, name: x.name })),
        ...w.filter((x) => x.is_active !== false).map((x) => ({ type: 'warehouse', id: x.id, name: x.name })),
      ]);
    });
  }, [user]);
  return locs;
}

export function LocSelect({ locs, value, onChange, all, style }) {
  return (
    <select style={{ width: 'auto', minWidth: 170, ...style }} value={value} onChange={(e) => onChange(e.target.value)}>
      {all && <option value="">{all}</option>}
      {!all && !value && <option value="">اختار المكان...</option>}
      {locs.map((l) => <option key={locKey(l)} value={locKey(l)}>{locName(l)}</option>)}
    </select>
  );
}

// بحث/مسح صنف: Enter على باركود مطابق بيضيفه علطول
export function VariantPicker({ onPick, placeholder = 'امسح الباركود أو اكتب اسم الصنف واضغط Enter' }) {
  const [q, setQ] = useState('');
  const [res, setRes] = useState([]);
  const [msg, setMsg] = useState('');
  const ref = useRef(null);
  const search = async (e) => {
    e?.preventDefault();
    const term = q.trim(); if (!term) return;
    setMsg('');
    try {
      const r = (await api('/variants/search', { query: { q: term } })).data;
      if (r.length === 1) { onPick(r[0]); setQ(''); setRes([]); ref.current?.focus(); } else if (!r.length) setMsg('مفيش صنف بالاسم أو الباركود ده.'); else setRes(r);
    } catch (er) { setMsg(er.message); }
  };
  return (
    <form onSubmit={search} style={{ position: 'relative' }}>
      <input ref={ref} autoFocus placeholder={placeholder} value={q} onChange={(e) => setQ(e.target.value)} />
      {msg && <div className="mut small" style={{ color: 'var(--bad)', marginTop: 4 }}>{msg}</div>}
      {res.length > 0 && (
        <div className="panel" style={{ position: 'absolute', zIndex: 5, insetInline: 0, top: '100%', maxHeight: 260, overflow: 'auto', padding: 6 }}>
          {res.map((v) => (
            <button type="button" key={v.id} className="role-item" onClick={() => { onPick(v); setRes([]); setQ(''); ref.current?.focus(); }}>
              <b>{vn(v)}</b><span className="mut small" dir="ltr">{v.barcode || v.sku}</span>
            </button>
          ))}
        </div>
      )}
    </form>
  );
}

// جدول أصناف بكمية (وتكلفة اختيارية)
export function Lines({ lines, setLines, cost }) {
  const upd = (id, k, v) => setLines((ls) => ls.map((l) => (l.variant.id === id ? { ...l, [k]: v } : l)));
  if (!lines.length) return <div className="mut small" style={{ padding: '10px 0' }}>لسه ما ضفتش أصناف.</div>;
  return (
    <table>
      <thead><tr><th>الصنف</th><th style={{ width: 110 }}>الكمية</th>{cost && <th style={{ width: 120 }}>سعر التكلفة</th>}<th /></tr></thead>
      <tbody>
        {lines.map((l) => (
          <tr key={l.variant.id}>
            <td>{vn(l.variant)}<div className="mut small" dir="ltr" style={{ textAlign: 'start' }}>{l.variant.barcode}</div></td>
            <td><input type="number" min="1" value={l.quantity} onChange={(e) => upd(l.variant.id, 'quantity', e.target.value)} /></td>
            {cost && <td><input type="number" min="0" step="0.01" placeholder="اختياري" value={l.unit_cost ?? ''} onChange={(e) => upd(l.variant.id, 'unit_cost', e.target.value)} /></td>}
            <td><button type="button" className="x danger" onClick={() => setLines((ls) => ls.filter((x) => x.variant.id !== l.variant.id))}>✕</button></td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
export const addLine = (setLines) => (v) => setLines((ls) => (ls.some((l) => l.variant.id === v.id) ? ls.map((l) => (l.variant.id === v.id ? { ...l, quantity: Number(l.quantity) + 1 } : l)) : [...ls, { variant: v, quantity: 1 }]));
