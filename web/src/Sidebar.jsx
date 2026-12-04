import React, { useState } from 'react';
import Mark from './Mark.jsx';

const I = {
  pos: 'M3 4h2l2.4 11h10.2l2-8H6.2M9 20.5a.5.5 0 100-1 .5.5 0 000 1zM17 20.5a.5.5 0 100-1 .5.5 0 000 1z',
  invoices: 'M14 3H7a2 2 0 00-2 2v14a2 2 0 002 2h10a2 2 0 002-2V8zM14 3v5h5M9 13h6M9 17h6',
  customers: 'M16 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2M9.5 11a4 4 0 100-8 4 4 0 000 8zM21 21v-2a4 4 0 00-3-3.9M16 3.1a4 4 0 010 7.8',
  stock: 'M21 8l-9-5-9 5v8l9 5 9-5zM3 8l9 5 9-5M12 13v8',
  settings: 'M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0M16 4v4M10 10v4M18 16v4',
  shift: 'M12 7v5l3 2M12 21a9 9 0 100-18 9 9 0 000 18z',
  logout: 'M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9',
  products: 'M20.6 13.4l-7.2 7.2a2 2 0 01-2.8 0L3 13V3h10l7.6 7.6a2 2 0 010 2.8zM7.5 7.5h.01',
  branches: 'M3 9l1-5h16l1 5M3 9v11h18V9M3 9a3 3 0 006 0 3 3 0 006 0 3 3 0 006 0M10 20v-5h4v5',
  staff: 'M12 12a4 4 0 100-8 4 4 0 000 8zM4 21a8 8 0 0116 0',
  roles: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z',
  expenses: 'M3 7h18v12H3zM3 7l2-3h14l2 3M16 13h2',
  employees: 'M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2M9 11a4 4 0 100-8 4 4 0 000 8zM19 8v6M22 11h-6',
  dash: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
  reports: 'M4 4v16h16M8 16v-5M12 16V8M16 16v-3',
  suppliers: 'M1 6h13v10H1zM14 9h4l3 3v4h-7M5.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3zM17.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3z',
  chev: 'M15 18l-6-6 6-6',
  online: 'M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.3 2.3c-.6.6-.2 1.7.7 1.7H17M17 17a2 2 0 100 4 2 2 0 000-4zM9 19a2 2 0 11-4 0 2 2 0 014 0',
  audit: 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2M9 13l2 2 4-4',
  account: 'M12 12a4 4 0 100-8 4 4 0 000 8zM4 21a8 8 0 0116 0M17 17l1.5 1.5L21 16',
  catalog: 'M4 5h7v7H4zM13 5h7v7h-7zM4 14h7v5H4zM16.5 14a3 3 0 100 6 3 3 0 000-6z',
  promo: 'M20 12v9H4v-9M2 7h20v5H2zM12 21V7M12 7H7.5a2.5 2.5 0 110-5C11 2 12 7 12 7zM12 7h4.5a2.5 2.5 0 000-5C13 2 12 7 12 7z',
};
export const Icon = ({ d, size = 20 }) => (
  <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"><path d={d} /></svg>
);

// تضيف صفحة جديدة = سطر جديد هنا
export const NAV = [
  { title: 'التشغيل', items: [['dash', 'لوحة المالك', I.dash, ['reports.view']], ['pos', 'البيع', I.pos, ['sales.create']], ['shift', 'الوردية', I.shift, ['shifts.open', 'shifts.view']], ['invoices', 'الفواتير', I.invoices, ['sales.view']], ['online', 'طلبات الأونلاين', I.online, ['online_orders.view']], ['reports', 'التقارير', I.reports, ['reports.view']], ['customers', 'العملاء', I.customers, ['customers.view']], ['suppliers', 'الموردين', I.suppliers, ['suppliers.view']], ['stock', 'المخزون', I.stock, ['inventory.view']]] },
  { title: 'الإدارة', items: [['products', 'المنتجات', I.products, ['products.view']], ['catalog', 'الأقسام والمقاسات والألوان', I.catalog, ['products.view']], ['promotions', 'العروض', I.promo, ['promotions.view']], ['branches', 'الفروع والمخازن', I.branches, ['branches.view', 'branches.manage', 'warehouses.view', 'warehouses.manage']], ['expenses', 'المصروفات', I.expenses, ['expenses.view']], ['employees', 'الموظفين والمرتبات', I.employees, ['employees.view', 'employees.attendance']], ['staff', 'المستخدمين', I.staff, ['users.view']], ['roles', 'الأدوار والصلاحيات', I.roles, ['roles.manage']]] },
  { title: 'النظام', items: [['settings', 'الإعدادات', I.settings], ['audit', 'سجل العمليات', I.audit, ['audit.view']]] },
];

const KEY = 'pos_sidebar';
const load = () => { try { return localStorage.getItem(KEY) === '1'; } catch { return false; } };

export default function Sidebar({ tab, setTab, onLogout, onAccount, can, has = () => true, badges = {} }) {
  const [mini, setMini] = useState(load());
  const toggle = () => { const v = !mini; setMini(v); try { localStorage.setItem(KEY, v ? '1' : '0'); } catch { /* ignore */ } };
  const Btn = ({ id, label, icon, onClick, on, danger }) => (
    <button className={'sb-item' + (on ? ' on' : '') + (danger ? ' danger' : '')} onClick={onClick} title={mini ? label : undefined}>
      <Icon d={icon} /><span className="sb-label">{label}</span>
      {badges[id] > 0 && <span className="sb-badge">{badges[id]}</span>}
    </button>
  );
  return (
    <aside className={'sidebar' + (mini ? ' mini' : '')}>
      {NAV.map((g) => {
        const items = g.items.filter(([, , , perms]) => !perms || perms.some((p) => can(p)))
          // من غير مخازن الشاشة اسمها «الفروع» بس
          .map((it) => (it[0] === 'branches' && !has('warehouses') ? [it[0], has('multi_branch') ? 'الفروع' : 'بيانات الفرع', ...it.slice(2)] : it));
        if (!items.length) return null;
        return (
          <div key={g.title} className="sb-group">
            <div className="sb-title">{g.title}</div>
            {items.map(([k, n, ic]) => <Btn key={k} id={k} label={n} icon={ic} on={tab === k} onClick={() => setTab(k)} />)}
          </div>
        );
      })}
      <div className="grow" />
      <div className="sb-group">
        <div className="sb-title">الحساب</div>
        <Btn label="حسابي وكلمة السر" icon={I.account} onClick={onAccount} />
        <Btn label="تسجيل الخروج" icon={I.logout} onClick={onLogout} danger />
      </div>
      <div className="sb-by" title="Prestige Fashion"><Mark size={18} /></div>
      <button className="sb-toggle" onClick={toggle} title={mini ? 'توسيع القائمة' : 'تصغير القائمة'}>
        <span style={{ display: 'inline-flex', transform: mini ? 'none' : 'rotate(180deg)' }}><Icon d={I.chev} size={18} /></span>
        <span className="sb-label">تصغير القائمة</span>
      </button>
    </aside>
  );
}
