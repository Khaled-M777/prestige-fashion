import React, { useCallback, useEffect, useState } from 'react';
import { api } from './api.js';
import { Modal, Confirm } from './ui.jsx';
import { dt } from './stockui.jsx';

const copy = (t) => { try { navigator.clipboard.writeText(t); } catch { /* ignore */ } };

function Cred({ label, value, secret }) {
  const [show, setShow] = useState(!secret);
  return (
    <div className="cred">
      <span>{label}</span>
      <b dir="ltr">{show ? value : '•'.repeat(24)}</b>
      {secret && <button onClick={() => setShow(!show)}>{show ? 'إخفاء' : 'إظهار'}</button>}
      <button onClick={() => copy(value)}>نسخ</button>
    </div>
  );
}

// إعدادات ← ربط الموقع: مفاتيح API، رابط الـ webhook، وفروع مخزون الأونلاين
export default function OnlineSettings() {
  const [d, setD] = useState(null);
  const [hook, setHook] = useState('');
  const [branches, setBranches] = useState(null); // null = كل الفروع
  const [newKey, setNewKey] = useState(null);
  const [keyName, setKeyName] = useState('');
  const [revoke, setRevoke] = useState(null);
  const [test, setTest] = useState(null);
  const [error, setError] = useState('');
  const [ok, setOk] = useState('');
  const [busy, setBusy] = useState(false);

  const apply = (r) => { setD(r); setHook(r.webhook_url || ''); setBranches(r.stock_branch_ids); };
  const load = useCallback(() => api('/online-settings').then(apply).catch((e) => setError(e.message)), []);
  useEffect(() => { load(); }, [load]);

  const act = async (fn, msg) => {
    setBusy(true); setError(''); setOk('');
    try { await fn(); if (msg) setOk(msg); } catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const save = () => act(async () => apply(await api('/online-settings', { method: 'PUT', body: { webhook_url: hook.trim() || null, stock_branch_ids: branches } })), 'اتحفظت ✓');
  const create = () => act(async () => { const r = await api('/online-settings/keys', { method: 'POST', body: { name: keyName.trim() || 'الموقع' } }); setNewKey(r); setKeyName(''); await load(); });
  const doRevoke = () => act(async () => { await api(`/online-settings/keys/${revoke.id}`, { method: 'DELETE' }); setRevoke(null); await load(); }, 'اتلغى المفتاح.');
  const rotate = () => act(async () => apply(await api('/online-settings/rotate-secret', { method: 'POST' })), 'اتعمل سر جديد. حدّثه في موقعك.');
  const ping = () => act(async () => setTest(await api('/online-settings/test-webhook', { method: 'POST' })));

  if (!d) return <div className="panel">{error ? <div className="err">{error}</div> : <div className="mut">...</div>}</div>;
  const all = branches === null;
  const togB = (id) => {
    const cur = all ? d.branches.map((b) => b.id) : branches;
    const next = cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id];
    setBranches(next.length === d.branches.length ? null : next);
  };
  const dirty = hook.trim() !== (d.webhook_url || '') || JSON.stringify(branches) !== JSON.stringify(d.stock_branch_ids);
  const active = d.keys.filter((k) => !k.revoked);

  return (
    <>
      {error && <div className="err">{error}</div>}
      {ok && <div className="okbox">{ok}</div>}

      <div className="panel">
        <h3>بيانات الربط</h3>
        <p className="hint">دي البيانات اللي هتحطها في إعدادات سيرفر موقعك (ملف .env). المفتاح سري: يتحط في السيرفر بس، أبداً مش في كود الصفحة اللي بيفتحها الزبون.</p>
        <Cred label="رابط الـ API" value={d.api_base} />
        <Cred label="كود المحل" value={d.store_code} />
      </div>

      <div className="panel">
        <h3>مفاتيح الربط</h3>
        <p className="hint">كل موقع أو سيرفر ليه مفتاح. لو مفتاح اتسرب، الغيه واعمل واحد جديد.</p>
        {active.length > 0 ? (
          <table>
            <thead><tr><th>الاسم</th><th>المفتاح</th><th>آخر استخدام</th><th /></tr></thead>
            <tbody>
              {active.map((k) => (
                <tr key={k.id}>
                  <td><b>{k.name}</b><div className="mut small">اتعمل {dt(k.created_at)}</div></td>
                  <td dir="ltr" className="small" style={{ textAlign: 'right' }}>{k.prefix}…</td>
                  <td className="small mut">{k.last_used_at ? dt(k.last_used_at) : 'لسه ما اتستخدمش'}</td>
                  <td><button className="x danger" onClick={() => setRevoke(k)}>إلغاء</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : <div className="mut small" style={{ marginBottom: 8 }}>مفيش مفاتيح لسه.</div>}
        <div style={{ display: 'flex', gap: 8, marginTop: 10, maxWidth: 420 }}>
          <input placeholder="اسم المفتاح (مثلاً: الموقع)" value={keyName} onChange={(e) => setKeyName(e.target.value)} />
          <button className="primary" style={{ whiteSpace: 'nowrap' }} disabled={busy} onClick={create}>+ مفتاح جديد</button>
        </div>
      </div>

      <div className="panel">
        <h3>إبلاغ الموقع بحالة الطلبات (Webhook)</h3>
        <p className="hint">كل ما حالة طلب تتغير (اتأكد، اتشحن، اتسلّم، اتلغى…) الكاشير بيبعت لموقعك على الرابط ده، وموقعك يتأكد من التوقيع بالسر.</p>
        <div className="field"><label>رابط الاستقبال في موقعك (https)</label>
          <input dir="ltr" placeholder="https://yourstore.com/api/pos-webhook" value={hook} onChange={(e) => setHook(e.target.value)} />
        </div>
        <Cred label="السر (Secret)" value={d.webhook_secret} secret />
        <div className="actions" style={{ position: 'static', justifyContent: 'flex-start' }}>
          <button disabled={busy || !d.webhook_url} onClick={ping}>إرسال تجربة</button>
          <button disabled={busy} onClick={rotate}>تغيير السر</button>
          {test && <span className={test.ok ? 'okbox' : 'err'} style={{ margin: 0, padding: '6px 10px' }}>{test.ok ? `وصلت ✓ (HTTP ${test.status})` : `ماوصلتش (${test.status || test.error || 'خطأ'})`}</span>}
        </div>
      </div>

      <div className="panel">
        <h3>مخزون الأونلاين</h3>
        <p className="hint">المتاح في الموقع = رصيد الفروع دي مع بعض − الكميات المحجوزة في طلبات لسه ما اتشحنتش. المخازن مش داخلة.</p>
        <div className="chips">
          {d.branches.map((b) => <button type="button" key={b.id} className={'cp' + (all || branches.includes(b.id) ? ' on' : '')} onClick={() => togB(b.id)}>{b.name}</button>)}
        </div>
        {!all && branches.length === 0 && <div className="err" style={{ marginTop: 8 }}>اختار فرع واحد على الأقل، وإلا الموقع هيشوف كل حاجة خلصانة.</div>}
      </div>

      <div className="savebar">
        <button className="primary" disabled={!dirty || busy || (!all && branches.length === 0)} onClick={save}>{busy ? '...' : 'حفظ'}</button>
        <button disabled={!dirty || busy} onClick={() => apply(d)}>تراجع</button>
      </div>

      {newKey && (
        <Modal title="المفتاح الجديد" onClose={() => setNewKey(null)} actions={<button className="primary" onClick={() => setNewKey(null)}>نسخته، تمام</button>}>
          <div className="err" style={{ background: 'transparent' }}>انسخ المفتاح دلوقتي. مش هيظهر تاني أبداً.</div>
          <Cred label="المفتاح" value={newKey.key} />
          <div className="mut small" style={{ marginTop: 8 }}>حطه في ملف .env في سيرفر موقعك: <span dir="ltr">POS_STORE_KEY={newKey.key.slice(0, 14)}…</span></div>
        </Modal>
      )}
      {revoke && <Confirm danger busy={busy} text={`إلغاء المفتاح «${revoke.name}»؟ أي موقع بيستخدمه هيقف فوراً.`} confirmLabel="إلغاء المفتاح" onNo={() => setRevoke(null)} onYes={doRevoke} />}
    </>
  );
}
