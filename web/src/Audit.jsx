import React, { useCallback, useEffect, useState } from 'react';
import { api } from './api.js';
import { useAuth } from './AuthContext.jsx';
import { Pager } from './ui.jsx';
import { dt } from './stockui.jsx';

// أسماء الأحداث بالعربي + لون (bad = حساس)
const EVENTS = {
  login: ['تسجيل دخول'],
  login_failed: ['محاولة دخول فاشلة', 'bad'],
  login_locked: ['قفل بعد محاولات فاشلة', 'bad'],
  logout_all: ['خروج من كل الأجهزة'],
  password_changed: ['تغيير كلمة السر'],
  password_reset: ['تعيين كلمة سر لموظف', 'bad'],
  created: ['إضافة'],
  updated: ['تعديل'],
  deleted: ['حذف', 'bad'],
  restored: ['استرجاع'],
  sale_discount: ['خصم / تغيير سعر'],
  sale_voided: ['إلغاء فاتورة', 'bad'],
  sale_refunded: ['مرتجع', 'bad'],
  sale_exchanged: ['استبدال', 'warn'],
  defect_registered: ['ديفوه جديد', 'bad'],
  defects_sent: ['ديفوهات اترجعت للمصنع', 'warn'],
  defect_scrapped: ['ديفوه اتعدم', 'bad'],
  defect_restocked: ['ديفوه رجع للرف', 'ok'],
  shift_closed: ['قفل وردية'],
  stocktake_applied: ['اعتماد جرد'],
  products_imported: ['استيراد منتجات'],
  settings_updated: ['تعديل الإعدادات'],
  role_created: ['إضافة دور'],
  role_updated: ['تعديل صلاحيات دور', 'bad'],
  role_deleted: ['حذف دور', 'bad'],
  user_access_set: ['تحديد صلاحيات موظف'],
  user_access_changed: ['تغيير صلاحيات موظف', 'bad'],
  lookups_reordered: ['تغيير ترتيب المقاسات/الألوان'],
  category_products_moved: ['نقل منتجات قسم'],
};
const SUBJECTS = {
  product: 'منتج', product_variant: 'صنف', user: 'موظف', branch: 'فرع', warehouse: 'مخزن', customer: 'عميل',
  supplier: 'مورد', expense: 'مصروف', expense_category: 'بند مصروفات', sale: 'فاتورة', sale_return: 'مرتجع', sale_exchange: 'استبدال',
  shift: 'وردية', role: 'دور', stocktake: 'جرد', category: 'قسم', size: 'مقاس', color: 'لون',
};
const FIELDS = {
  name: 'الاسم', code: 'الكود', email: 'الإيميل', username: 'اسم المستخدم', slug: 'كود المحل', phone: 'الموبايل', address: 'العنوان', is_active: 'نشط', is_owner: 'مالك',
  sale_price: 'سعر البيع', cost_price: 'التكلفة', category_id: 'التصنيف', season: 'الموسم', description: 'الوصف',
  barcode: 'الباركود', sku: 'SKU', size_id: 'المقاس', color_id: 'اللون', amount: 'المبلغ', method: 'طريقة الدفع',
  spent_on: 'التاريخ', reference: 'المرجع', branch_id: 'الفرع', note: 'ملاحظة', credit_limit: 'حد الائتمان',
  discount_total: 'إجمالي الخصم', price_overrides: 'أسعار متغيّرة', total: 'الإجمالي', permissions: 'الصلاحيات',
  expected_cash: 'النقدية المتوقعة', closing_cash: 'النقدية الفعلية', difference: 'الفرق', roles: 'الأدوار',
  branches: 'الفروع', warehouses: 'المخازن', lines_adjusted: 'أصناف اتعدلت', units_short: 'قطع ناقصة', units_over: 'قطع زيادة',
  uncounted: 'أصناف ما اتعدتش', sale_id: 'الفاتورة', currency: 'العملة', timezone: 'التوقيت', receipt: 'الإيصال', tax: 'الضريبة',
  allow_negative_stock: 'البيع بالسالب', hex: 'درجة اللون', sort_order: 'الترتيب', parent_id: 'القسم الرئيسي', type: 'النوع', ids: 'الترتيب', created: 'اتضاف', updated: 'اتعدل', skipped: 'اتجاهل', errors: 'أخطاء',
};
const today = () => new Date().toLocaleDateString('en-CA');
const daysAgo = (n) => { const d = new Date(); d.setDate(d.getDate() - n); return d.toLocaleDateString('en-CA'); };

const fmt = (v) => {
  if (v === null || v === undefined || v === '') return '—';
  if (v === true) return 'أيوه';
  if (v === false) return 'لأ';
  if (Array.isArray(v)) return v.length ? v.map(fmt).join('، ') : '—';
  if (typeof v === 'object') return Object.entries(v).map(([k, x]) => `${FIELDS[k] || k}: ${fmt(x)}`).join(' · ');
  return String(v);
};

function Details({ row }) {
  const keys = [...new Set([...Object.keys(row.old || {}), ...Object.keys(row.new || {})])];
  const hasOld = row.old && Object.keys(row.old).length > 0;
  return (
    <div className="audit-det">
      {keys.length > 0 && (
        <table>
          <thead><tr><th>الحقل</th>{hasOld && <th>قبل</th>}<th>{hasOld ? 'بعد' : 'القيمة'}</th></tr></thead>
          <tbody>
            {keys.map((k) => (
              <tr key={k}>
                <td className="mut">{FIELDS[k] || k}</td>
                {hasOld && <td style={{ color: 'var(--bad)' }}>{fmt(row.old?.[k])}</td>}
                <td style={hasOld ? { color: 'var(--ok)' } : undefined}>{fmt(row.new?.[k])}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      <div className="mut small" style={{ marginTop: 6 }}>
        {row.note && <>ملاحظة: <b style={{ color: 'var(--txt)' }}>{row.note}</b> · </>}
        IP: <span dir="ltr">{row.ip || '—'}</span>
      </div>
    </div>
  );
}

// سجل العمليات: مين عمل إيه وإمتى (للمالك ومن معاه صلاحية audit.view)
export default function Audit() {
  const { can } = useAuth();
  const [from, setFrom] = useState(daysAgo(6));
  const [to, setTo] = useState(today());
  const [event, setEvent] = useState('');
  const [subject, setSubject] = useState('');
  const [userId, setUserId] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [users, setUsers] = useState([]);
  const [d, setD] = useState(null);
  const [open, setOpen] = useState(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  useEffect(() => { if (can('users.view')) api('/users').then((r) => setUsers(r.data || r)).catch(() => {}); }, [can]);

  const load = useCallback(() => {
    setLoading(true);
    api('/audit-logs', { query: { from, to, event, subject_type: subject, user_id: userId, search: search.trim(), page, per_page: 50 } })
      .then((r) => { setD(r); setError(''); }).catch((e) => setError(e.message)).finally(() => setLoading(false));
  }, [from, to, event, subject, userId, search, page]);
  useEffect(() => { const t = setTimeout(load, search ? 300 : 0); return () => clearTimeout(t); }, [load, search]);
  useEffect(() => { setPage(1); }, [from, to, event, subject, userId, search]);

  const preset = (n) => { setFrom(daysAgo(n)); setTo(today()); };
  const rows = d?.data || [];
  const hasDetails = (r) => (r.old && Object.keys(r.old).length) || (r.new && Object.keys(r.new).length) || r.note || r.ip;

  return (
    <div className="page">
      <div className="bar">
        <h2 style={{ margin: 0 }}>سجل العمليات</h2>
        <span className="grow" />
        <button onClick={load} disabled={loading}>{loading ? '...' : 'تحديث'}</button>
      </div>
      <div className="hintbox" style={{ marginTop: 0 }}>كل حركة مهمة بتتسجل هنا تلقائياً ومحدش يقدر يعدلها أو يمسحها: تسجيل الدخول، تعديل الأسعار والمنتجات، الخصومات، إلغاء الفواتير والمرتجعات، قفل الورديات، والصلاحيات.</div>
      <div className="panel">
        <div className="bar" style={{ flexWrap: 'wrap' }}>
          <div className="chips" style={{ margin: 0 }}>
            <button className="cp" onClick={() => { setFrom(today()); setTo(today()); }}>النهارده</button>
            <button className="cp" onClick={() => preset(6)}>آخر 7 أيام</button>
            <button className="cp" onClick={() => preset(29)}>آخر 30 يوم</button>
          </div>
          <input type="date" style={{ width: 'auto' }} value={from} max={to} onChange={(e) => setFrom(e.target.value)} />
          <span className="mut">إلى</span>
          <input type="date" style={{ width: 'auto' }} value={to} min={from} onChange={(e) => setTo(e.target.value)} />
        </div>
        <div className="bar" style={{ flexWrap: 'wrap', marginBottom: 0 }}>
          <select style={{ width: 'auto' }} value={event} onChange={(e) => setEvent(e.target.value)}>
            <option value="">كل العمليات</option>
            {Object.entries(EVENTS).map(([k, [n]]) => <option key={k} value={k}>{n}</option>)}
          </select>
          <select style={{ width: 'auto' }} value={subject} onChange={(e) => setSubject(e.target.value)}>
            <option value="">كل الأنواع</option>
            {Object.entries(SUBJECTS).map(([k, n]) => <option key={k} value={k}>{n}</option>)}
          </select>
          {users.length > 0 && (
            <select style={{ width: 'auto' }} value={userId} onChange={(e) => setUserId(e.target.value)}>
              <option value="">كل الموظفين</option>
              {users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select>
          )}
          <input style={{ maxWidth: 240 }} placeholder="بحث باسم/رقم العنصر" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
      </div>
      {error && <div className="err">{error}</div>}
      <div className="panel" style={{ overflowX: 'auto' }}>
        <table>
          <thead><tr><th>الوقت</th><th>الموظف</th><th>العملية</th><th>على</th><th /></tr></thead>
          <tbody>
            {rows.map((r) => {
              const [label, tone] = EVENTS[r.event] || [r.event];
              const det = hasDetails(r);
              return (
                <React.Fragment key={r.id}>
                  <tr className={det ? 'clickable' : undefined} onClick={() => det && setOpen(open === r.id ? null : r.id)}>
                    <td className="small" style={{ whiteSpace: 'nowrap' }}>{dt(r.created_at)}</td>
                    <td>{r.user?.name || <span className="mut">—</span>}</td>
                    <td><span className={'chip' + (tone === 'bad' ? ' danger' : '')}>{label}</span></td>
                    <td>{r.subject ? <>{SUBJECTS[r.subject.type] || r.subject.type} <b>{r.subject.label || `#${r.subject.id}`}</b></> : <span className="mut">—</span>}</td>
                    <td className="mut small">{det ? (open === r.id ? 'إخفاء ▲' : 'التفاصيل ▼') : ''}</td>
                  </tr>
                  {open === r.id && <tr><td colSpan={5}><Details row={r} /></td></tr>}
                </React.Fragment>
              );
            })}
            {!loading && d && !rows.length && <tr><td colSpan={5} className="mut" style={{ textAlign: 'center', padding: 28 }}>مفيش عمليات في الفترة دي.</td></tr>}
          </tbody>
        </table>
      </div>
      <Pager meta={d?.meta} onPage={setPage} />
    </div>
  );
}
