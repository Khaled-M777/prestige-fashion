import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api, money, cents, uuid } from './api.js';
import { printHtml } from './print.js';
import { useAuth } from './AuthContext.jsx';

const METHODS = [['cash', 'كاش'], ['card', 'كارت'], ['wallet', 'محفظة'], ['transfer', 'تحويل'], ['credit', 'آجل']];
const QUICK3 = ['cash', 'card', 'wallet'];
const label = (v) => [v.product_name, v.size?.name, v.color?.name].filter(Boolean).join(' - ');
const HELD_KEY = 'pos_held_carts';
const loadHeld = () => { try { return JSON.parse(localStorage.getItem(HELD_KEY) || '[]'); } catch { return []; } };
const saveHeld = (a) => { try { localStorage.setItem(HELD_KEY, JSON.stringify(a)); } catch { /* ignore */ } };

const SearchIcon = () => (
  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--icon)" strokeWidth="1.8" strokeLinecap="round"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
);
const Minus = () => <svg width="12" height="12" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round"><path d="M5 12h14" /></svg>;
const Plus = () => <svg width="12" height="12" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round"><path d="M12 5v14M5 12h14" /></svg>;

// طباعة الإيصال: بنجيب HTML من السيرفر (بالتوكن) ونطبعه من iframe مخفي
// لو الـ HTML جاي مع الفاتورة بنطبعه على طول من غير ما نطلبه تاني
export async function printReceipt(saleId, html) {
  if (html) { await printHtml(html, 'receipt'); return; }
  const res = await api(`/sales/${saleId}/receipt`, { query: { format: 'html' }, raw: true });
  if (!res.ok) throw new Error('تعذر تحميل الإيصال');
  await printHtml(await res.text(), 'receipt');
}

// صوت تأكيد: "تيت" لما الصنف يتضاف، وصوت واطي لما يكون فيه مشكلة
let audioCtx = null;
function beep(ok = true) {
  try {
    audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
    const o = audioCtx.createOscillator();
    const g = audioCtx.createGain();
    o.type = ok ? 'sine' : 'square';
    o.frequency.value = ok ? 1250 : 220;
    g.gain.value = ok ? 0.08 : 0.06;
    o.connect(g); g.connect(audioCtx.destination);
    o.start();
    o.stop(audioCtx.currentTime + (ok ? 0.08 : 0.25));
  } catch { /* مفيش صوت عادي */ }
}

export default function Pos({ shift }) {
  const { user, can, has } = useAuth();
  // العميل إجباري (من إعدادات المحل): مايتقفلش فاتورة من غير اسم ورقم
  const reqCust = !!user?.tenant?.require_customer && has('customers');
  const [q, setQ] = useState('');
  const [cart, setCart] = useState([]); // {variant, qty, price, discount}
  const [editQty, setEditQty] = useState(null);
  const [editDisc, setEditDisc] = useState(null);
  const [invDisc, setInvDisc] = useState({ type: 'pct', value: '' });
  const [showInvDisc, setShowInvDisc] = useState(false);
  const [method, setMethod] = useState('cash');
  const [customer, setCustomer] = useState(null);
  const [msg, setMsg] = useState(null);
  const [modal, setModal] = useState(null); // 'pay' | 'customer' | 'held' | {list}
  const [held, setHeld] = useState(loadHeld);
  const [busy, setBusy] = useState(false);
  const [last, setLast] = useState(null); // آخر فاتورة اتباعت: رقمها والباقي للعميل (من غير ما توقف الشغل)
  const [stock, setStock] = useState(null); // {variantId: qty} لفرع الوردية (الصنف اللي مش موجود = صفر)، أو null لو ماتحمّلش
  const [neg, setNeg] = useState(false); // البيع بالسالب مسموح من الإعدادات
  const [stockTick, setStockTick] = useState(0);
  // العروض: بتتحسب على السيرفر (نفس حساب البيع) كل ما السلة تتغير
  const [coupon, setCoupon] = useState('');
  const [couponIn, setCouponIn] = useState('');
  const [promo, setPromo] = useState(null);
  const [promoBusy, setPromoBusy] = useState(false);
  const uuidRef = useRef(uuid());
  const inputRef = useRef(null);
  const canDiscount = can('sales.discount');

  const flash = useCallback((type, text) => { setMsg({ type, text }); if (type === 'ok') setTimeout(() => setMsg(null), 2500); }, []);
  useEffect(() => { if (!modal) setTimeout(() => inputRef.current?.focus(), 0); }, [modal]);

  // أرصدة الفرع (بتحدد المقاسات الخالصة)
  useEffect(() => {
    api('/pos/stock')
      .then((r) => { setStock(r.levels || {}); setNeg(!!r.allow_negative); })
      .catch(() => setStock(null));
  }, [shift.branch_id, stockTick]);

  const inCart = (id) => cart.find((l) => l.variant.id === id)?.qty || 0;
  const avail = (id) => (stock ? (stock[id] ?? 0) : null);
  // null = مسموح، رقم = أقصى كمية متاحة
  const limit = (id) => (neg || stock === null ? null : avail(id));

  const add = (v) => {
    const max = limit(v.id);
    if (max !== null && inCart(v.id) + 1 > max) { flash('err', max > 0 ? `المتاح من الصنف ده ${max} قطعة بس.` : 'الصنف ده خلصان في الفرع.'); return false; }
    setCart((c) => {
      const i = c.findIndex((l) => l.variant.id === v.id);
      if (i >= 0) return c.map((l, k) => (k === i ? { ...l, qty: l.qty + 1 } : l));
      return [...c, { variant: v, qty: 1, price: v.sale_price, discount: '' }];
    });
    return true;
  };
  const setLine = (id, patch) => setCart((c) => c.map((l) => (l.variant.id === id ? { ...l, ...patch } : l)));
  const remove = (id) => setCart((c) => c.filter((l) => l.variant.id !== id));
  const clearAll = () => { setCart([]); setCustomer(null); setInvDisc({ type: 'pct', value: '' }); setShowInvDisc(false); setMethod('cash'); setCoupon(''); setCouponIn(''); setPromo(null); };

  const cartKey = cart.map((l) => `${l.variant.id}:${l.qty}:${l.price}`).join('|');
  useEffect(() => {
    if (!cart.length) { setPromo(null); return undefined; }
    let alive = true;
    setPromoBusy(true);
    const t = setTimeout(() => {
      api('/pos/promotions', { method: 'POST', body: { items: cart.map((l) => ({ variant_id: l.variant.id, quantity: l.qty, unit_price: Number(l.price) })), coupon: coupon || undefined, customer_id: customer?.id || undefined } })
        .then((r) => { if (alive) setPromo(r); })
        .catch(() => { if (alive) setPromo(null); })
        .finally(() => { if (alive) setPromoBusy(false); });
    }, 250);
    return () => { alive = false; clearTimeout(t); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cartKey, coupon, customer?.id]);
  const couponOk = !!(promo?.coupon?.valid);

  // ---- الحسابات (بالقرش) ----
  // الترتيب: عروض الأصناف ← خصم الفاتورة من العروض ← الخصم اليدوي (صنف ثم فاتورة)
  const calc = useMemo(() => {
    const pmap = Object.fromEntries((promo?.lines || []).map((x) => [x.variant_id, cents(x.discount)]));
    const lines = cart.map((l) => {
      const gross = cents(l.price) * l.qty;
      const pd = Math.min(gross, pmap[l.variant.id] || 0);
      const ld = Math.min(gross - pd, cents(l.discount));
      return { id: l.variant.id, gross, pd, ld, net: gross - pd - ld };
    });
    const gross = lines.reduce((s, l) => s + l.gross, 0);
    const net = lines.reduce((s, l) => s + l.net, 0);
    const od = Math.min(net, cents(promo?.order_discount || 0));
    const base = net - od;
    const v = Number(invDisc.value) || 0;
    let inv = invDisc.type === 'pct' ? Math.round((base * Math.min(v, 100)) / 100) : cents(v);
    inv = Math.max(0, Math.min(inv, base));
    const promoTotal = lines.reduce((s, l) => s + l.pd, 0) + od;
    return { lines, gross, net, od, inv, promoTotal, total: base - inv, disc: gross - base + inv };
  }, [cart, invDisc, promo]);

  // الخصم على الفاتورة بيتوزع على الأصناف بالنسبة (الباك إند بيحسب الخصم لكل صنف)
  const buildItems = () => {
    let left = calc.inv;
    const withNet = calc.lines.filter((l) => l.net > 0);
    const lastId = withNet.length ? withNet[withNet.length - 1].id : null;
    return cart.map((l, i) => {
      const cl = calc.lines[i];
      let share = 0;
      if (calc.inv > 0 && cl.net > 0) {
        share = cl.id === lastId ? left : Math.min(cl.net, Math.floor((calc.inv * cl.net) / calc.net));
        left -= share;
      }
      const d = cl.ld + share; // الخصم اليدوي بس — السيرفر بيضيف العروض لوحده
      return { variant_id: l.variant.id, quantity: l.qty, unit_price: Number(l.price), discount: d > 0 ? d / 100 : undefined };
    });
  };

  // ---- بحث/باركود ----
  const scan = async (e) => {
    e.preventDefault();
    const term = q.replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).trim();
    if (!term) return;
    setMsg(null);
    try {
      const r = await api('/variants/search', { query: { q: term } });
      if (r.data.length === 1) { beep(add(r.data[0])); setQ(''); }
      else if (r.data.length === 0) { beep(false); flash('err', 'مفيش منتج بالكود/الاسم ده.'); }
      else setModal({ list: r.data });
    } catch (err) { beep(false); flash('err', err.message); }
  };

  // باركود من السكانر وأي حاجة تانية عليها التركيز: بيتضاف للفاتورة على طول
  const scanCode = async (raw) => {
    const code = String(raw).replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).trim();
    setMsg(null);
    try {
      const r = await api('/variants/search', { query: { q: code } });
      const hit = r.data.find((v) => v.barcode === code || v.sku === code) || (r.data.length === 1 ? r.data[0] : null);
      if (hit) beep(add(hit));
      else { beep(false); flash('err', `الباركود ${code} مش متسجل.`); }
    } catch (err) { beep(false); flash('err', err.message); }
    inputRef.current?.focus();
  };

  // ---- تعليق / استرجاع ----
  const hold = () => {
    if (!cart.length) return;
    const next = [{ id: uuid(), at: Date.now(), cart, customer, invDisc, coupon }, ...held].slice(0, 20);
    setHeld(next); saveHeld(next); clearAll(); flash('ok', 'اتعلّقت الفاتورة.');
  };
  const resume = (h) => {
    if (cart.length) { flash('err', 'فيه فاتورة شغالة. علّقها أو امسحها الأول.'); return; }
    const next = held.filter((x) => x.id !== h.id);
    setHeld(next); saveHeld(next);
    setCart(h.cart); setCustomer(h.customer); setInvDisc(h.invDisc); setCoupon(h.coupon || ''); setCouponIn(h.coupon || ''); setModal(null);
  };
  const dropHeld = (id) => { const next = held.filter((x) => x.id !== id); setHeld(next); saveHeld(next); };

  const openPay = () => {
    if (!cart.length || calc.total <= 0 || promoBusy) return;
    setModal(reqCust && !customer ? 'customer-req' : 'pay');
  };

  // ---- اختصارات الكيبورد ----
  const keyRef = useRef();
  keyRef.current = { openPay, hold, modal };
  useEffect(() => {
    const onKey = (e) => {
      const k = keyRef.current;
      if (k.modal && e.key !== 'Escape') return;
      if (e.key === 'F2') { e.preventDefault(); inputRef.current?.focus(); inputRef.current?.select(); }
      else if (e.key === 'F4') { e.preventDefault(); k.openPay(); }
      else if (e.key === 'F8') { e.preventDefault(); k.hold(); }
      else if (e.key === 'F9') { e.preventDefault(); setModal('held'); }
      else if (e.key === 'Escape') setModal(null);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  // ---- السكانر من أي مكان في الشاشة ----
  // السكانر بيكتب الحروف ورا بعض بسرعة جداً (أقل من 50ms بين كل حرف) وبعدها Enter.
  // لو التركيز مش في خانة كتابة، بنجمع الحروف دي ونضيف الصنف على طول، ونمنع الـ Enter يدوس أي زرار.
  const scanRef = useRef();
  scanRef.current = { scanCode, modal };
  useEffect(() => {
    let buf = '';
    let last = 0;
    let fast = 0;
    const typing = (el) => el && (el.isContentEditable || (el.tagName === 'INPUT' && !['checkbox', 'radio', 'button', 'submit'].includes(el.type)) || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT');
    const onKey = (e) => {
      const k = scanRef.current;
      if (k.modal || e.ctrlKey || e.altKey || e.metaKey) return;
      if (typing(document.activeElement)) { buf = ''; return; }
      const now = performance.now();
      const gap = now - last;
      last = now;
      if (e.key === 'Enter') {
        if (buf.length >= 4 && fast >= buf.length - 1) {
          e.preventDefault();
          e.stopPropagation();
          k.scanCode(buf);
        }
        buf = ''; fast = 0;
        return;
      }
      if (e.key.length !== 1) return;
      if (gap > 80) { buf = ''; fast = 0; } // كتابة بإيد البني آدم مش سكانر
      else fast += 1;
      buf = (buf + e.key).slice(0, 64);
      // الحرف الأول مش معروف إنه سكانر لسه؛ لو الحروف بقت سريعة نمنعها توصل لأي حاجة تانية
      if (fast >= 1) e.preventDefault();
    };
    window.addEventListener('keydown', onKey, true);
    return () => window.removeEventListener('keydown', onKey, true);
  }, []);

  const checkout = async (pays) => {
    setBusy(true);
    try {
      const sale = await api('/sales', {
        method: 'POST',
        query: { receipt: 1 },
        body: {
          client_uuid: uuidRef.current,
          customer_id: customer?.id || undefined,
          customer: customer && !customer.id ? { name: customer.name, phone: customer.phone } : undefined,
          coupon: couponOk ? coupon : undefined,
          items: buildItems(),
          payments: pays.filter((p) => cents(p.amount) > 0).map((p) => ({ method: p.method, amount: Number(p.amount) })),
        },
      });
      uuidRef.current = uuid();
      setModal(null); clearAll(); setQ(''); setStockTick((t) => t + 1);
      setLast({ id: sale.id, number: sale.number, total: sale.total, change: sale.change_due, promotions: sale.promotions || [], html: sale.receipt_html, err: '' });
      // الطباعة بتبدأ لوحدها في الخلفية، والكاشير يكمّل الفاتورة اللي بعدها على طول
      printReceipt(sale.id, sale.receipt_html).catch((e) => setLast((l) => (l && l.id === sale.id ? { ...l, err: e.message || 'الإيصال ماطلعش' } : l)));
    } catch (err) {
      flash('err', err.message);
      setModal(err.errors?.customer_id || err.errors?.['customer.phone'] || err.errors?.['customer.name'] ? 'customer-req' : null);
    } finally { setBusy(false); }
  };

  return (
    <div className="pos2">
      {/* ===== الأصناف ===== */}
      <section className="catalog">
        <form onSubmit={scan} className="searchbar">
          <SearchIcon />
          <input ref={inputRef} value={q} onChange={(e) => setQ(e.target.value)} placeholder="امسح الباركود أو اكتب اسم الصنف" autoComplete="off" />
          <kbd>F2</kbd>
        </form>
        {msg && <div className={msg.type === 'ok' ? 'ok' : 'err'}>{msg.text}</div>}
        <Catalog q={q} stock={stock} neg={neg} inCart={inCart} onAdd={add} />
      </section>

      {/* ===== السلة ===== */}
      <aside className="cartpane">
        <div className="cart-head">
          <div className="t">الفاتورة</div>
          <span className="grow" />
          <button className="mini" onClick={() => setModal('held')}>المعلّقة{held.length ? ` (${held.length})` : ''} <kbd>F9</kbd></button>
          <button className="mini" onClick={hold} disabled={!cart.length}>تعليق <kbd>F8</kbd></button>
        </div>

        {last && !cart.length && (
          <div className={'last-sale' + (last.err ? ' bad' : '')} role="status">
            <div><span className="mut">✔ {last.number}</span> · {money(last.total)}</div>
            {Number(last.change) > 0 && <div className="chg">الباقي للعميل <b>{money(last.change)}</b></div>}
            {last.err && <div className="small">الإيصال ماطلعش: {last.err} <button className="linkbtn" onClick={() => { setLast((l) => ({ ...l, err: '' })); printReceipt(last.id, last.html).catch((e) => setLast((l) => ({ ...l, err: e.message }))); }}>حاول تاني</button></div>}
          </div>
        )}

        {(can('customers.view') || reqCust) && <div className="custrow">
          <span>العميل</span>
          {customer
            ? <span style={{ color: 'var(--txt)' }}>{customer.name}{customer.id ? '' : ' (جديد)'} <span className="mut small" dir="ltr">{customer.phone}</span> <button className="x" onClick={() => setCustomer(null)} aria-label="شيل العميل">×</button></span>
            : <button className="linkbtn" onClick={() => setModal('customer')}>{reqCust ? 'اختيار عميل (إجباري)' : 'اختيار عميل'}</button>}
        </div>}

        <div className="cart">
          {!cart.length && <div className="empty">السلة فاضية<br /><span className="small">امسح باركود أو اختار مقاس من الأصناف</span></div>}
          {cart.map((l, i) => {
            const cl = calc.lines[i];
            const id = l.variant.id;
            return (
              <div key={id} className="line">
                <div className="info">
                  <div className="nm">{l.variant.product_name}</div>
                  <div className="meta">
                    <span>{[l.variant.color?.name, l.variant.size?.name].filter(Boolean).join(' - ')}</span>
                    {cl.pd > 0 && <span className="promo-tag">🎁 -{money(cl.pd / 100)}</span>}
                    {canDiscount && (editDisc === id
                      ? <input className="ldisc" type="number" min="0" autoFocus placeholder="خصم" value={l.discount} dir="ltr"
                          onChange={(e) => setLine(id, { discount: e.target.value })} onBlur={() => setEditDisc(null)} onKeyDown={(e) => e.key === 'Enter' && setEditDisc(null)} />
                      : <button className="linkbtn" onClick={() => setEditDisc(id)}>{cl.ld > 0 ? `خصم ${money(cl.ld / 100)}` : 'خصم'}</button>)}
                    <button className="linkbtn" style={{ color: 'var(--mut2)' }} onClick={() => remove(id)}>حذف</button>
                  </div>
                </div>
                <div className="qty">
                  <button onClick={() => (l.qty > 1 ? setLine(id, { qty: l.qty - 1 }) : remove(id))}><Minus /></button>
                  {editQty === id
                    ? <input type="number" min="1" autoFocus defaultValue={l.qty} onBlur={(e) => { let n = Math.max(1, Math.min(100000, Math.floor(Number(e.target.value)) || 1)); const max = limit(id); if (max !== null && n > max) { flash('err', `المتاح ${max} قطعة بس.`); n = Math.max(1, max); } setLine(id, { qty: n }); setEditQty(null); }} onKeyDown={(e) => e.key === 'Enter' && e.target.blur()} />
                    : <span className="n" onClick={() => setEditQty(id)}>{l.qty}</span>}
                  <button onClick={() => (limit(id) !== null && l.qty + 1 > limit(id) ? flash('err', `المتاح ${limit(id)} قطعة بس.`) : setLine(id, { qty: l.qty + 1 }))}><Plus /></button>
                </div>
                <div className="lt">{money(cl.net / 100)}</div>
              </div>
            );
          })}
        </div>

        <div className="sumrows">
          <div className="r"><span>المجموع</span><span>{money(calc.gross / 100)}</span></div>
          {(promo?.applied || []).filter((a) => a.amount > 0).map((a) => (
            <div key={a.id} className="r promo"><span>🎁 {a.name}{a.code ? ` (${a.code})` : ''}</span><span className="disc" dir="ltr">- {money(a.amount_fmt)}</span></div>
          ))}
          {has('promotions') && <div className="r">
            <span className="couponrow" style={{ width: '100%' }}>
              <input value={couponIn} onChange={(e) => setCouponIn(e.target.value.toUpperCase().replace(/\s/g, ''))} placeholder="كود خصم" dir="ltr" disabled={!cart.length}
                onKeyDown={(e) => { if (e.key === 'Enter') setCoupon(couponIn.trim()); }} />
              {coupon
                ? <button className="mini" onClick={() => { setCoupon(''); setCouponIn(''); }}>إزالة</button>
                : <button className="mini" disabled={!couponIn.trim() || !cart.length} onClick={() => setCoupon(couponIn.trim())}>تطبيق</button>}
            </span>
          </div>}
          {coupon && promo?.coupon && <div className={'r small ' + (promo.coupon.valid && promo.coupon.applied ? 'okt' : 'bad')} style={{ color: promo.coupon.valid && promo.coupon.applied ? 'var(--ok)' : 'var(--bad)' }}>{promo.coupon.message}</div>}
          {canDiscount && (
            <div className="r">
              <span>{showInvDisc || calc.inv > 0 ? 'خصم على الفاتورة' : <button className="linkbtn" onClick={() => setShowInvDisc(true)} disabled={!cart.length}>+ خصم على الفاتورة</button>}</span>
              {(showInvDisc || calc.inv > 0) && (
                <span className="discin">
                  <input type="number" min="0" value={invDisc.value} onChange={(e) => setInvDisc({ ...invDisc, value: e.target.value })} dir="ltr" />
                  <select value={invDisc.type} onChange={(e) => setInvDisc({ ...invDisc, type: e.target.value })}><option value="pct">%</option><option value="amt">ج</option></select>
                </span>
              )}
            </div>
          )}
          {calc.disc > 0 && <div className="r"><span>إجمالي الخصم</span><span className="disc" dir="ltr">- {money(calc.disc / 100)}</span></div>}
          <div className="r tot"><span>الإجمالي</span><span>{money(calc.total / 100)} <small>ج.م</small></span></div>
        </div>

        <div className="pm">
          {QUICK3.map((m) => <button key={m} className={method === m ? 'on' : ''} onClick={() => setMethod(m)}>{METHODS.find(([k]) => k === m)[1]}</button>)}
        </div>
        <button className="paybtn" disabled={!cart.length || calc.total <= 0 || busy || promoBusy} onClick={openPay}>{promoBusy ? 'بيحسب العروض...' : 'إتمام الدفع'}</button>
      </aside>

      {modal === 'pay' && <PayModal total={calc.total} first={method} customer={customer} canCredit={can('customers.credit')} busy={busy} onNeedCustomer={() => setModal('customer')} onClose={() => setModal(null)} onConfirm={checkout} />}
      {(modal === 'customer' || modal === 'customer-req') && <CustomerPicker required={modal === 'customer-req'} onClose={() => setModal(null)} onPick={(c) => { setCustomer(c); setModal(modal === 'customer-req' ? 'pay' : null); }} />}
      {modal === 'held' && <HeldModal held={held} onClose={() => setModal(null)} onResume={resume} onDrop={dropHeld} />}
      {modal?.list && (
        <div className="modal" onClick={() => setModal(null)}><div className="card" onClick={(e) => e.stopPropagation()}>
          <h1>اختار الصنف</h1>
          <div className="plist">{modal.list.map((v) => <button key={v.id} onClick={() => { add(v); setQ(''); setModal(null); }}><b>{label(v)}</b><span className="mut">{v.sku}</span><span className="price">{money(v.sale_price)}</span></button>)}</div>
        </div></div>
      )}
    </div>
  );
}

function Keypad({ onKey }) {
  const keys = ['7', '8', '9', '4', '5', '6', '1', '2', '3', 'C', '0', '<'];
  return <div className="keypad">{keys.map((k) => <button key={k} onClick={() => onKey(k)}>{k === '<' ? '⌫' : k}</button>)}</div>;
}

// ---- الأصناف: بطاقة لكل (منتج + لون) والمقاسات أزرار ----
function Catalog({ q, stock, neg, inCart, onAdd }) {
  const [cats, setCats] = useState([]);
  const [cat, setCat] = useState('');
  const [products, setProducts] = useState([]);
  const [page, setPage] = useState(1);
  const [last, setLast] = useState(1);
  const [loading, setLoading] = useState(false);

  useEffect(() => { api('/lookups/categories').then((r) => setCats((r.data || r).filter((c) => c.is_active !== false && c.show_in_pos !== false))).catch(() => {}); }, []);

  const load = useCallback((p, replace) => {
    setLoading(true);
    api('/products', { query: { search: q.trim(), category_id: cat, active: 1, pos: 1, page: p } })
      .then((r) => { setProducts((old) => (replace ? r.data : [...old, ...r.data])); setPage(r.meta.current_page); setLast(r.meta.last_page); })
      .catch(() => {}).finally(() => setLoading(false));
  }, [q, cat]);
  useEffect(() => { const t = setTimeout(() => load(1, true), 250); return () => clearTimeout(t); }, [load]);

  const cards = useMemo(() => {
    const out = [];
    products.forEach((p) => {
      const groups = new Map();
      p.variants.filter((v) => v.is_active).forEach((v) => {
        const k = v.color?.id ?? 0;
        if (!groups.has(k)) groups.set(k, { color: v.color?.name, vs: [] });
        groups.get(k).vs.push(v);
      });
      groups.forEach((g, k) => out.push({ key: p.id + '-' + k, p, color: g.color, vs: g.vs }));
    });
    return out;
  }, [products]);

  return (
    <>
      <div className="cats">
        <button className={cat === '' ? 'on' : ''} onClick={() => setCat('')}>الكل</button>
        {cats.map((c) => <button key={c.id} className={String(cat) === String(c.id) ? 'on' : ''} onClick={() => setCat(c.id)}>{c.name}</button>)}
      </div>
      <div className="grid">
        {cards.map((c) => (
          <div key={c.key} className="pcard">
            <div className="h"><div className="nm">{c.p.name}</div><div className="code">{c.p.code}</div></div>
            <div className="clr">{c.color || ' '}</div>
            <div className="sizes">
              {c.vs.map((v) => {
                const qty = stock ? (stock[v.id] ?? 0) : null;
                const out = qty !== null && qty <= 0;
                const lowQ = qty !== null && qty > 0 && qty <= 3;
                const nm = v.size?.name || 'عادي';
                return (
                  <button key={v.id} className={'sz' + (out ? ' out' : '') + (lowQ ? ' low' : '')} disabled={out && !neg} title={qty !== null ? `متاح ${qty}` : ''}
                    onClick={() => onAdd({ ...v, product_name: c.p.name })}>{nm}</button>
                );
              })}
            </div>
            <div className="price">{money(c.vs[0].sale_price)} <small>ج.م</small></div>
          </div>
        ))}
      </div>
      {!cards.length && !loading && <p className="mut">مفيش منتجات.</p>}
      {page < last && <button onClick={() => load(page + 1, false)} disabled={loading}>{loading ? '...' : 'عرض المزيد'}</button>}
    </>
  );
}

function PayModal({ total, first, customer, canCredit, busy, onNeedCustomer, onClose, onConfirm }) {
  const start = first === 'credit' && !customer ? 'cash' : first;
  const [pays, setPays] = useState([{ method: start, amount: (total / 100).toFixed(2), fresh: true }]);
  const [act, setAct] = useState(start);

  const paid = pays.reduce((s, p) => s + cents(p.amount), 0);
  const hasCash = pays.some((p) => p.method === 'cash');
  const rest = total - paid;
  const change = hasCash && paid > total ? paid - total : 0;
  const ok = paid >= total && (paid === total || hasCash) && !busy;

  const setAmt = (m, amount, fresh = false) => setPays((p) => p.map((x) => (x.method === m ? { ...x, amount, fresh } : x)));
  const pickMethod = (m) => {
    if (m === 'credit' && !customer) { onNeedCustomer(); return; }
    setAct(m);
    setPays((p) => {
      if (p.some((x) => x.method === m)) return p;
      const r = Math.max(0, total - p.reduce((s, x) => s + cents(x.amount), 0));
      return [...p, { method: m, amount: (r / 100).toFixed(2), fresh: true }];
    });
  };
  const rm = (m) => { setPays((p) => p.filter((x) => x.method !== m)); if (act === m) setAct(pays.find((x) => x.method !== m)?.method || 'cash'); };
  const key = (k) => {
    const row = pays.find((x) => x.method === act);
    if (!row) return;
    let a = row.fresh ? '' : String(row.amount);
    if (k === 'C') a = '';
    else if (k === '<') a = a.slice(0, -1);
    else a = (a + k).replace(/^0+(?=\d)/, '').slice(0, 9);
    setAmt(act, a, false);
  };
  const quick = (v) => { if (!pays.some((x) => x.method === 'cash')) pickMethod('cash'); setAct('cash'); setAmt('cash', String(v)); };

  return (
    <div className="modal"><div className="card">
      <div className="paytop"><span>المطلوب</span><span className="big">{money(total / 100)}</span></div>
      <div className="pmeth">
        {METHODS.filter(([m]) => m !== 'credit' || canCredit).map(([m, n]) => (
          <button key={m} className={act === m && pays.some((p) => p.method === m) ? 'on' : (pays.some((p) => p.method === m) ? 'has' : '')} onClick={() => pickMethod(m)}>{n}</button>
        ))}
      </div>
      {pays.map((p) => (
        <div key={p.method} className={'payrow' + (act === p.method ? ' act' : '')} onClick={() => setAct(p.method)}>
          <span>{METHODS.find(([m]) => m === p.method)[1]}</span>
          <b className="amt">{p.amount === '' ? '0' : p.amount}</b>
          <button className="x" onClick={(e) => { e.stopPropagation(); rm(p.method); }}>×</button>
        </div>
      ))}
      <div className="quick">
        <button onClick={() => { if (rest > 0) setAmt(act, ((cents(pays.find((x) => x.method === act)?.amount) + rest) / 100).toFixed(2)); }}>الباقي</button>
        {[50, 100, 200, 500].map((v) => <button key={v} onClick={() => quick(v)}>{v}</button>)}
      </div>
      <Keypad onKey={key} />
      {rest > 0 && <div className="err">باقي {money(rest / 100)}</div>}
      {paid > total && !hasCash && <div className="err">الزيادة لازم تكون كاش.</div>}
      {change > 0 && <div className="change"><span>الباقي للعميل</span><b>{money(change / 100)}</b></div>}
      <div className="actions">
        <button className="primary" disabled={!ok} onClick={() => onConfirm(pays)} autoFocus>{busy ? '...' : 'تأكيد الدفع'}</button>
        <button onClick={onClose}>رجوع</button>
      </div>
    </div></div>
  );
}

function HeldModal({ held, onClose, onResume, onDrop }) {
  return (
    <div className="modal" onClick={onClose}><div className="card" onClick={(e) => e.stopPropagation()}>
      <h1>الفواتير المعلّقة</h1>
      {!held.length && <p className="mut">مفيش فواتير معلّقة.</p>}
      <table><tbody>{held.map((h) => (
        <tr key={h.id}>
          <td>{new Date(h.at).toLocaleTimeString('ar-EG')}<div className="mut small">{h.cart.length} صنف{h.customer ? ` - ${h.customer.name}` : ''}</div></td>
          <td><button className="primary" onClick={() => onResume(h)}>استرجاع</button> <button className="danger" onClick={() => onDrop(h.id)}>حذف</button></td>
        </tr>
      ))}</tbody></table>
      <div className="actions"><button onClick={onClose}>إغلاق</button></div>
    </div></div>
  );
}

function CustomerPicker({ onPick, onClose, required }) {
  const [s, setS] = useState('');
  const [list, setList] = useState([]);
  const [nw, setNw] = useState(null); // {name, phone} عميل جديد
  const [err, setErr] = useState('');
  useEffect(() => {
    const t = setTimeout(() => api('/pos/customers', { query: { search: s } }).then((r) => setList(r.data)).catch(() => setList([])), 250);
    return () => clearTimeout(t);
  }, [s]);
  const startNew = () => setNw({ name: /^[0-9+\s-]+$/.test(s) ? '' : s, phone: /^[0-9+\s-]+$/.test(s) ? s : '' });
  const saveNew = (e) => {
    e.preventDefault();
    const name = nw.name.trim(); const phone = nw.phone.replace(/[\s-]/g, '');
    if (!name) { setErr('اكتب اسم العميل.'); return; }
    if (!/^\+?[0-9]{6,20}$/.test(phone)) { setErr('رقم التليفون مش مظبوط.'); return; }
    const same = list.find((c) => (c.phone || '').replace(/[\s-]/g, '') === phone);
    onPick(same || { id: null, name, phone });
  };
  return (
    <div className="modal" onClick={onClose}><div className="card" onClick={(e) => e.stopPropagation()}>
      <h1>{required ? 'بيانات العميل' : 'اختر عميل'}</h1>
      {required && <p className="mut small" style={{ marginTop: -6 }}>لازم تختار عميل أو تسجّل عميل جديد قبل إنهاء الفاتورة.</p>}
      {!nw ? (
        <>
          <input autoFocus placeholder="ابحث باسم أو رقم تليفون" value={s} onChange={(e) => setS(e.target.value)} />
          <table><tbody>{list.map((c) => (
            <tr key={c.id}><td>{c.name}<div className="mut small" dir="ltr" style={{ textAlign: 'right' }}>{c.phone}</div></td><td><button onClick={() => onPick(c)}>اختيار</button></td></tr>
          ))}{!list.length && <tr><td className="empty">{s ? 'مفيش عميل بالبيانات دي.' : 'مفيش عملاء لسه.'}</td></tr>}</tbody></table>
          <div className="actions"><button className="primary" onClick={startNew}>+ عميل جديد</button><button onClick={onClose}>إلغاء</button></div>
        </>
      ) : (
        <form onSubmit={saveNew}>
          <div className="field"><label>اسم العميل *</label><input autoFocus value={nw.name} onChange={(e) => { setNw({ ...nw, name: e.target.value }); setErr(''); }} /></div>
          <div className="field"><label>رقم التليفون *</label><input dir="ltr" inputMode="tel" style={{ textAlign: 'right' }} value={nw.phone} onChange={(e) => { setNw({ ...nw, phone: e.target.value }); setErr(''); }} /></div>
          {err && <div className="err">{err}</div>}
          <p className="mut small">العميل هيتسجل في السيستم مع الفاتورة. ولو الرقم متسجل قبل كده، الفاتورة هتتسجل على نفس العميل.</p>
          <div className="actions"><button type="submit" className="primary">{required ? 'تمام، كمّل للدفع' : 'اختيار'}</button><button type="button" onClick={() => setNw(null)}>رجوع</button></div>
        </form>
      )}
    </div></div>
  );
}
