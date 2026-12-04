import React from 'react';
import { createRoot } from 'react-dom/client';
import App from './App.jsx';
import { applyTheme } from './theme.jsx';
import './styles.css';

applyTheme();
createRoot(document.getElementById('root')).render(<App />);

// ملفات الواجهة بتتحفظ على الجهاز عشان السيستم يفتح من غير نت (برنامج الكاشير والمتصفح)
if ('serviceWorker' in navigator && (window.location.protocol === 'https:' || window.location.hostname === 'localhost')) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js')
      .then(() => navigator.serviceWorker.ready)
      .then((r) => { if (navigator.onLine) r.active?.postMessage('precache'); }) // نسخة الواجهة الجديدة بعد أي تحديث
      .catch(() => {});
  });
}
