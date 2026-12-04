// طباعة موحّدة: في برنامج الكاشير (Prestige) بتطلع على الطابعة على طول من غير شباك الطباعة،
// وفي المتصفح العادي بتفتح شباك الطباعة زي الأول.
// kind: 'receipt' إيصال البيع | 'label' ملصقات الباركود | 'slip' إيصال تجهيز طلب أونلاين
export const isDesktop = () => typeof window !== 'undefined' && !!window.posDesktop?.printHtml;

export async function printHtml(html, kind = 'receipt') {
  if (isDesktop()) {
    const r = await window.posDesktop.printHtml(html, kind);
    if (r && r.ok === false) throw new Error(r.error || 'الطباعة فشلت. اتأكد إن الطابعة شغالة ومتوصلة.');
    return;
  }
  const f = document.createElement('iframe');
  f.style.cssText = 'position:fixed;width:0;height:0;border:0;right:0;bottom:0';
  document.body.appendChild(f);
  f.srcdoc = html;
  await new Promise((resolve) => {
    f.onload = () => {
      // نستنى الخطوط/الرسومات تتحمّل قبل الطباعة
      setTimeout(() => { f.contentWindow.focus(); f.contentWindow.print(); setTimeout(() => f.remove(), 60000); resolve(); }, kind === 'label' ? 300 : 50);
    };
  });
}

// طباعة الصفحة اللي على الشاشة (تقارير / وردية): mode = 'a4' أو 'thermal'
// في البرنامج: بتطلع على الطابعة على طول من غير شباك (A4 على طابعة التقارير، والحراري على طابعة الإيصالات).
// في المتصفح: شباك الطباعة العادي.
export async function printPage(mode = 'a4', paperMm = 80) {
  const pageCss = mode === 'thermal' ? `@page{size:${paperMm}mm auto;margin:0}` : '@page{size:A4;margin:12mm}';
  if (isDesktop()) {
    await printHtml(pageHtml(mode, paperMm, pageCss), mode === 'thermal' ? 'receipt' : 'report');
    return;
  }
  const st = document.createElement('style');
  st.textContent = mode === 'thermal' ? `@page{size:${paperMm}mm auto;margin:2mm}` : pageCss;
  document.head.appendChild(st);
  document.body.classList.add('pm-' + mode);
  const done = () => { document.body.classList.remove('pm-' + mode); st.remove(); window.removeEventListener('afterprint', done); };
  window.addEventListener('afterprint', done);
  setTimeout(() => window.print(), 60);
}

// نسخة من الصفحة فيها الستايل كله ومن غير سكريبتات، عشان البرنامج يطبعها في الخلفية
function pageHtml(mode, paperMm, pageCss) {
  let css = '';
  for (const sh of document.styleSheets) {
    try { css += [...sh.cssRules].map((r) => r.cssText).join('\n') + '\n'; } catch { /* ستايل من برّه */ }
  }
  let body;
  if (mode === 'thermal') {
    const el = document.querySelector('.thermal');
    const pw = paperMm === 58 ? 48 : 72;
    // الغلاف شمال-ليمين عشان الهامش الشمال يتطبق (في صفحة RTL المتصفح بيتجاهله ويلزق الكلام في اليمين)
    css += '.thermal{display:block!important;width:auto!important;margin:0!important;padding:1mm 0 3mm!important;direction:rtl}';
    body = el ? `<div style="direction:ltr;width:${pw - 2}mm;margin:0 0 0 ${(paperMm - pw) / 2 + 1}mm">${el.outerHTML}</div>` : '';
  } else {
    const root = document.getElementById('root').cloneNode(true);
    root.querySelectorAll('script,iframe,.noprint,.top,.sidebar').forEach((n) => n.remove());
    body = root.outerHTML;
  }
  const h = document.documentElement;
  return `<!doctype html><html lang="${h.lang || 'ar'}" dir="${mode === 'thermal' ? 'ltr' : h.dir || 'rtl'}" data-theme="light"><head><meta charset="utf-8"><base href="${location.origin}/"><style>${css}</style><style>${pageCss}html,body{background:#fff!important}</style></head><body class="${mode === 'thermal' ? '' : 'pm-a4'}">${body}</body></html>`;
}
