// Service worker: بيحفظ ملفات الواجهة على الجهاز عشان السيستم يفتح حتى لو النت قاطع.
// الـ API مش بيعدي من هنا (offline.js في الواجهة هو اللي بيتعامل مع البيانات).
const SHELL = 'prestige-shell-v1';
const RUNTIME = 'prestige-runtime-v1';

// الصفحة + كل ملفات الواجهة اللي بتطلبها (عشان أول مرة يقفل فيها النت تكون كلها موجودة)
async function precache() {
  const shell = await caches.open(SHELL);
  const res = await fetch('/', { cache: 'no-store' });
  if (!res.ok) return;
  const html = await res.clone().text();
  await shell.put('/', res);
  const assets = [...new Set([...html.matchAll(/(?:src|href)="(\/assets\/[^"]+)"/g)].map((m) => m[1]))];
  const rt = await caches.open(RUNTIME);
  await Promise.all(['/favicon.svg', ...assets].map((u) => fetch(u).then((r) => (r.ok ? rt.put(u, r) : null)).catch(() => null)));
}

self.addEventListener('install', (e) => {
  self.skipWaiting();
  e.waitUntil(precache().catch(() => {}));
});
// الواجهة بتطلب تحديث النسخة المحفوظة بعد أي تحديث للسيستم
self.addEventListener('message', (e) => { if (e.data === 'precache') e.waitUntil(precache().catch(() => {})); });

self.addEventListener('activate', (e) => {
  e.waitUntil((async () => {
    for (const k of await caches.keys()) if (k !== SHELL && k !== RUNTIME) await caches.delete(k);
    await self.clients.claim();
  })());
});

const put = async (cache, req, res) => { try { if (res && (res.ok || res.type === 'opaque')) await (await caches.open(cache)).put(req, res.clone()); } catch { /* مساحة */ } return res; };

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);

  if (url.origin === self.location.origin) {
    if (url.pathname.startsWith('/api/') || url.pathname === '/sw.js') return; // البيانات من الواجهة نفسها
    // الصفحة نفسها: من النت الأول (عشان التحديثات توصل على طول)، ولو مفيش نت من النسخة المحفوظة
    if (req.mode === 'navigate') {
      e.respondWith(fetch(req).then((r) => put(SHELL, '/', r)).catch(async () => (await caches.match('/', { ignoreSearch: true })) || Response.error()));
      return;
    }
    // ملفات الواجهة (أسماؤها بتتغيّر مع كل تحديث): من الجهاز الأول
    if (url.pathname.startsWith('/assets/')) {
      e.respondWith(caches.match(req).then((hit) => hit || fetch(req).then((r) => put(RUNTIME, req, r))));
      return;
    }
    e.respondWith(fetch(req).then((r) => put(RUNTIME, req, r)).catch(async () => (await caches.match(req)) || Response.error()));
    return;
  }

  // الخطوط من جوجل: النسخة المحفوظة وبتتحدث في الخلفية
  if (url.hostname === 'fonts.googleapis.com' || url.hostname === 'fonts.gstatic.com') {
    e.respondWith(caches.match(req).then((hit) => {
      const net = fetch(req).then((r) => put(RUNTIME, req, r)).catch(() => hit);
      return hit || net;
    }));
  }
});
