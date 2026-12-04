import React, { useEffect, useState } from 'react';

const KEY = 'pos_theme'; // 'light' | 'dark' | 'system'
const mq = () => window.matchMedia && window.matchMedia('(prefers-color-scheme: light)');

export function getMode() {
  try { return localStorage.getItem(KEY) || 'system'; } catch { return 'system'; }
}
export function applyTheme(mode = getMode()) {
  const m = mq();
  const eff = mode === 'system' ? (m && m.matches ? 'light' : 'dark') : mode;
  document.documentElement.setAttribute('data-theme', eff);
}
export function setMode(mode) {
  try { localStorage.setItem(KEY, mode); } catch {}
  applyTheme(mode);
}

const OPTS = [['light', 'فاتح'], ['dark', 'غامق'], ['system', 'تلقائي']];

export function ThemeToggle({ floating = false }) {
  const [mode, setM] = useState(getMode());
  useEffect(() => {
    const m = mq();
    const h = () => getMode() === 'system' && applyTheme('system');
    m && m.addEventListener && m.addEventListener('change', h);
    return () => m && m.removeEventListener && m.removeEventListener('change', h);
  }, []);
  const pick = (k) => { setM(k); setMode(k); };
  return (
    <div className={'themebtn' + (floating ? ' themefloat' : '')} title="شكل البرنامج">
      {OPTS.map(([k, n]) => <button key={k} className={mode === k ? 'on' : ''} onClick={() => pick(k)}>{n}</button>)}
    </div>
  );
}
