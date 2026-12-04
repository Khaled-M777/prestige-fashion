import React from 'react';

export function Modal({ title, onClose, wide, children, actions }) {
  return (
    <div className="modal" onMouseDown={(e) => e.target === e.currentTarget && onClose && onClose()}>
      <div className={'card' + (wide ? ' wide xl' : '')}>
        <div className="mhead">
          <h1>{title}</h1>
          {onClose && <button className="x" onClick={onClose} aria-label="إغلاق">✕</button>}
        </div>
        {children}
        {actions && <div className="actions">{actions}</div>}
      </div>
    </div>
  );
}

export function Confirm({ text, confirmLabel = 'تأكيد', danger, onYes, onNo, busy }) {
  return (
    <Modal title="تأكيد" onClose={onNo}>
      <p>{text}</p>
      <div className="actions">
        <button onClick={onNo} disabled={busy}>إلغاء</button>
        <button className={danger ? 'primary danger-solid' : 'primary'} onClick={onYes} disabled={busy}>{busy ? '...' : confirmLabel}</button>
      </div>
    </Modal>
  );
}

export function Pager({ meta, onPage }) {
  if (!meta || meta.last_page <= 1) return null;
  return (
    <div className="pager">
      <button disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>السابق</button>
      <span className="mut small">صفحة {meta.current_page} من {meta.last_page} · {meta.total} نتيجة</span>
      <button disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>التالي</button>
    </div>
  );
}

export const Dot = ({ hex }) => <i className="cdot" style={{ background: hex || 'var(--line3)' }} />;
