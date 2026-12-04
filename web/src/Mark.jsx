import React from 'react';

// لوجو Prestige: إطار مربع مزدوج (الخارجي بلون النص والداخلي دهبي) وجواه حرف P
export function Monogram({ size = 28 }) {
  return (
    <svg width={size} height={size} viewBox="0 0 200 200" aria-hidden="true">
      <rect x="8" y="8" width="184" height="184" fill="none" stroke="currentColor" strokeWidth={size < 40 ? 10 : 4} />
      {size >= 40 && <rect x="20" y="20" width="160" height="160" fill="none" stroke="var(--acc)" strokeWidth="2" />}
      <path d="M76 150 V52 H112 A30 30 0 0 1 112 112 H76" fill="none" stroke="currentColor" strokeWidth={size < 40 ? 20 : 14} strokeLinecap="square" />
    </svg>
  );
}

export default function Mark({ size = 28, stack = false, word = true }) {
  return (
    <span className={'pmark' + (stack ? ' stack' : '')} role="img" aria-label="Prestige Fashion">
      <Monogram size={size} />
      {word && <span className="pm-word">PRESTIGE</span>}
      {stack && <span className="pm-rule" aria-hidden="true" />}
    </span>
  );
}
