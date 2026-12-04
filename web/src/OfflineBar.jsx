import React, { useEffect, useState } from 'react';
import { discardOp, onOffline, pendingOps, retryOp, sync } from './offline.js';
import { Modal } from './ui.jsx';

// مؤشر الاتصال في الشريط العلوي + قايمة العمليات اللي اتعملت أوفلاين ولسه ماتبعتتش
export function useOffline() {
  const [s, setS] = useState({ online: true, pending: 0, failed: 0, syncing: false });
  useEffect(() => onOffline(setS), []);
  return s;
}

export function ConnBadge() {
  const s = useOffline();
  const [open, setOpen] = useState(false);
  const label = !s.online ? (s.pending ? `أوفلاين · ${s.pending} مستنية` : 'أوفلاين')
    : s.syncing ? 'بيزامن...' : s.pending ? `${s.pending} مستنية` : s.failed ? `${s.failed} محتاجة مراجعة` : 'متصل';
  const bad = !s.online || s.failed > 0;
  return (
    <>
      <button type="button" className={'conn' + (bad ? ' off' : '') + (s.pending || s.failed ? ' q' : '')} onClick={() => setOpen(true)} title="حالة الاتصال والمزامنة"><i />{label}</button>
      {open && <SyncModal s={s} onClose={() => setOpen(false)} />}
    </>
  );
}

const fmt = (iso) => new Date(iso).toLocaleString('ar-EG', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

function SyncModal({ s, onClose }) {
  const [ops, setOps] = useState([]);
  const load = () => pendingOps().then(setOps);
  useEffect(() => { load(); }, [s.pending, s.failed]);
  return (
    <Modal title="الاتصال والمزامنة" onClose={onClose}
      actions={<><button onClick={onClose}>قفل</button>{s.online && (s.pending > 0) && <button className="primary" disabled={s.syncing} onClick={() => sync().then(load)}>{s.syncing ? '...' : 'زامن دلوقتي'}</button>}</>}>
      <p className="mut" style={{ marginTop: 0 }}>
        {s.online ? 'متصل بالسيرفر.' : 'مفيش نت دلوقتي. البيع والمرتجع والاستبدال والعملاء والورديات والمصروفات والحضور شغالين، وبيتبعتوا لوحدهم أول ما النت يرجع.'}
        {s.snapshotAt ? ` آخر نسخة بيانات: ${fmt(s.snapshotAt)}.` : ''}
      </p>
      {!s.online && <div className="hintbox">تعديل المنتجات والأسعار والمخزون والتحويلات والإعدادات محتاج نت.</div>}
      {ops.length === 0 ? <div className="mut">كل العمليات اتبعتت.</div> : (
        <table><tbody>{ops.map((o) => (
          <tr key={o.seq}>
            <td>{o.label || o.path}<div className="mut small">{fmt(o.at)}</div>{o.error && <div className="err small" style={{ margin: '4px 0 0' }}>{o.error}</div>}</td>
            <td>{o.status === 'failed' ? <span className="chip danger">اترفضت</span> : <span className="chip">مستنية</span>}</td>
            <td style={{ whiteSpace: 'nowrap', textAlign: 'end' }}>
              {o.status === 'failed' && <button className="x" onClick={() => retryOp(o.seq).then(load)}>إعادة</button>}
              {o.status === 'failed' && <button className="x danger" onClick={() => { if (window.confirm('شيل العملية دي من الطابور؟ مش هتتسجل على السيرفر.')) discardOp(o.seq).then(load); }}>شيل</button>}
            </td>
          </tr>
        ))}</tbody></table>
      )}
    </Modal>
  );
}
