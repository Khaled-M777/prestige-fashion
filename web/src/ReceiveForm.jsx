import React, { useEffect, useState } from 'react';
import { api, money } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { parseLoc, LocSelect, VariantPicker, Lines, addLine } from './stockui.jsx';
import LabelsModal from './Labels.jsx';

const METHODS = [['cash', 'كاش'], ['card', 'كارت'], ['wallet', 'محفظة'], ['transfer', 'تحويل']];

// استلام بضاعة: بسيط (من غير مورد) أو فاتورة شراء على مورد (بتسجل مديونية، والمدفوع بيتخصم منها)
export default function ReceiveForm({ locs, supplier, onDone }) {
  const { can, user } = useAuth();
  const suppliersOk = can('suppliers.manage');
  const [sups, setSups] = useState([]);
  const [sid, setSid] = useState(supplier ? String(supplier.id) : '');
  const [loc, setLoc] = useState('');
  const [name, setName] = useState('');
  const [ref, setRef] = useState('');
  const [note, setNote] = useState('');
  const [paid, setPaid] = useState('');
  const [method, setMethod] = useState('cash');
  const [updCost, setUpdCost] = useState(false);
  const [lines, setLines] = useState([]);
  const [error, setError] = useState('');
  const [ok, setOk] = useState('');
  const [busy, setBusy] = useState(false);
  const [lastLines, setLastLines] = useState([]); // البضاعة اللي لسه مستلمة (لطباعة ملصقاتها)
  const [labels, setLabels] = useState(false);
  useEffect(() => { if (!supplier && suppliersOk) api('/suppliers', { query: { per_page: 100 } }).then((r) => setSups(r.data.filter((s) => s.is_active))).catch(() => {}); }, [supplier, suppliersOk]);

  const total = lines.reduce((a, l) => a + Number(l.quantity || 0) * Number(l.unit_cost || 0), 0);
  const costsOk = !sid || lines.every((l) => l.unit_cost !== '' && l.unit_cost != null);
  const valid = loc && lines.length && lines.every((l) => Number(l.quantity) > 0) && costsOk && (!sid || Number(paid || 0) <= total);

  const save = async () => {
    setBusy(true); setError(''); setOk(''); setLastLines([]);
    try {
      const body = {
        location: parseLoc(loc), invoice_ref: ref.trim() || null, note: note.trim() || null,
        items: lines.map((l) => ({ variant_id: l.variant.id, quantity: Number(l.quantity), unit_cost: l.unit_cost === '' || l.unit_cost == null ? null : Number(l.unit_cost) })),
      };
      if (sid) { body.supplier_id = Number(sid); if (Number(paid) > 0) { body.paid_amount = Number(paid); body.payment_method = method; } } else body.supplier_name = name.trim() || null;
      if (updCost && can('products.update')) body.update_cost = true;
      const r = await api('/inventory/receive', { method: 'POST', body });
      setOk(`تم الاستلام (${r.number}) وزاد الرصيد.${r.supplier_balance != null ? ` رصيد المورد دلوقتي: ${money(r.supplier_balance)}` : ''}`);
      setLastLines(lines.map((l) => ({ variant: l.variant, copies: Number(l.quantity) })));
      setLines([]); setRef(''); setNote(''); setPaid(''); setName('');
      onDone && onDone(r);
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  };

  return (
    <div className="panel">
      <div className="hintbox" style={{ marginTop: 0 }}>{sid ? 'فاتورة شراء من مورد: الإجمالي بيتسجل عليك كمديونية للمورد، والمدفوع بيتخصم منها. تكلفة كل صنف مطلوبة.' : 'استلام بضاعة من غير مورد مسجّل (تصنيع أو بضاعة جاية من بره). لو عايز تسجّلها كمديونية على مورد اختاره من القايمة.'}</div>
      {error && <div className="err">{error}</div>}
      {ok && (
        <div className="okbox">{ok}
          {lastLines.length > 0 && can('products.print_labels') && <button style={{ marginInlineStart: 10 }} onClick={() => setLabels(true)}>اطبع باركود للبضاعة دي ({lastLines.reduce((a, l) => a + l.copies, 0)} ملصق)</button>}
        </div>
      )}
      {labels && <LabelsModal title="ملصقات البضاعة المستلمة" initial={lastLines} onClose={() => setLabels(false)} />}
      <div className="g2">
        <div className="field"><label>استلام في *</label><LocSelect style={{ width: '100%' }} locs={locs} value={loc} onChange={setLoc} /></div>
        {supplier ? <div className="field"><label>المورد</label><input disabled value={supplier.name} /></div>
          : suppliersOk ? <div className="field"><label>المورد</label><select value={sid} onChange={(e) => setSid(e.target.value)}><option value="">بدون مورد مسجّل</option>{sups.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></div> : null}
        {!sid && <div className="field"><label>اسم المورد (اختياري)</label><input value={name} onChange={(e) => setName(e.target.value)} /></div>}
        <div className="field"><label>رقم فاتورة المورد</label><input value={ref} onChange={(e) => setRef(e.target.value)} /></div>
        <div className="field"><label>ملاحظة</label><input value={note} onChange={(e) => setNote(e.target.value)} /></div>
      </div>
      <div className="field"><label>الأصناف</label><VariantPicker onPick={addLine(setLines)} /></div>
      <Lines lines={lines} setLines={setLines} cost />
      {lines.length > 0 && sid && (
        <div className="panel" style={{ marginTop: 12, background: 'var(--card2)' }}>
          <div className="bar"><b>إجمالي الفاتورة: {money(total)}</b></div>
          <div className="g2">
            <div className="field"><label>المدفوع للمورد دلوقتي (اختياري)</label><input type="number" min="0" step="0.01" dir="ltr" style={{ textAlign: 'right' }} value={paid} onChange={(e) => setPaid(e.target.value)} /></div>
            <div className="field"><label>طريقة الدفع</label><select value={method} onChange={(e) => setMethod(e.target.value)}>{METHODS.map(([k, n]) => <option key={k} value={k}>{n}</option>)}</select></div>
          </div>
          <div className="mut small">المتبقي على الفاتورة (يتضاف لرصيد المورد): <b>{money(Math.max(0, total - Number(paid || 0)))}</b></div>
          {Number(paid || 0) > total && <div className="err">المدفوع أكبر من إجمالي الفاتورة.</div>}
        </div>
      )}
      {can('products.update') && lines.length > 0 && <label className="chk" style={{ marginTop: 10 }}><input type="checkbox" checked={updCost} onChange={(e) => setUpdCost(e.target.checked)} /> حدّث سعر تكلفة الأصناف دي بالتكلفة الجديدة</label>}
      <div className="actions" style={{ marginTop: 12 }}><button className="primary" disabled={busy || !valid} onClick={save}>{busy ? '...' : 'تأكيد الاستلام'}</button></div>
    </div>
  );
}
