import React, { useEffect, useState } from 'react';
import { AuthProvider, useAuth } from './AuthContext.jsx';
import { api, money, getBranch, setBranch } from './api.js';
import Login from './Login.jsx';
import { OpenShift, CloseShift } from './Shift.jsx';
import Pos from './Pos.jsx';
import Invoices from './Invoices.jsx';
import { Customers, Suppliers } from './Parties.jsx';
import Stock from './Stock.jsx';
import { ThemeToggle } from './theme.jsx';
import Sidebar from './Sidebar.jsx';
import Settings from './Settings.jsx';
import { SettingsLockPrompt } from './SettingsLock.jsx';
import ShiftPage from './ShiftPage.jsx';
import Products from './Products.jsx';
import Branches from './Branches.jsx';
import Staff from './Staff.jsx';
import Dashboard from './Dashboard.jsx';
import Reports from './Reports.jsx';
import Roles from './Roles.jsx';
import Expenses from './Expenses.jsx';
import Employees from './Employees.jsx';
import { ConnBadge } from './OfflineBar.jsx';
import { refreshSnapshot } from './offline.js';
import Audit from './Audit.jsx';
import AccountModal from './Account.jsx';
import { NAV } from './Sidebar.jsx';
import AdminApp from './Admin.jsx';
import OnlineOrders from './OnlineOrders.jsx';
import Promotions from './Promotions.jsx';
import Catalog from './Catalog.jsx';


// تنبيه الاشتراك: قبل الانتهاء بأسبوع (للأونر)، وفي فترة السماح (للكل لأن البرنامج هيقفل)
function SubBar({ sub, isOwner }) {
  if (!sub || !sub.ends_at) return null;
  const d = sub.days_left;
  if (sub.state === 'grace') {
    const left = sub.grace_days + d;
    return <div className="subbar">اشتراك المتجر انتهى يوم {sub.ends_at}. البرنامج هيتقفل {left > 0 ? `بعد ${left} يوم` : 'بكرة'} لو ماتجددش. {isOwner ? 'كلّم الدعم الفني للتجديد.' : 'بلّغ صاحب المحل.'}</div>;
  }
  if (sub.state === 'expiring' && isOwner) {
    return <div className="subbar warn">اشتراكك بينتهي {d === 0 ? 'النهارده' : `بعد ${d} يوم`} ({sub.ends_at}). جدّد عشان الشغل مايقفش.</div>;
  }
  return null;
}

// أول صفحة مسموحة للمستخدم (لما يدخل من غير وردية)
const firstTab = (can) => {
  for (const g of NAV) for (const [k, , , perms] of g.items) if (k !== 'pos' && k !== 'shift' && (!perms || perms.some((p) => can(p)))) return k;
  return 'settings';
};

function Shell() {
  const { user, ready, logout, can, has } = useAuth();

  const [shift, setShift] = useState(undefined); // undefined=تحميل، null=مفيش وردية
  const [manage, setManage] = useState(false); // دخل من غير وردية (وضع الإدارة)
  const [tab, setTab] = useState('pos');
  const [closing, setClosing] = useState(false);
  const [account, setAccount] = useState(false);
  const [newOnline, setNewOnline] = useState(0);
  const canSell = !!user && can('shifts.open');

  useEffect(() => {
    setManage(false);
    if (!user) { setShift(undefined); return; }
    if (!can('shifts.open')) { setShift(null); setTab(firstTab(can)); return; }
    // فرع الجهاز: المحفوظ لو لسه مسموح، وإلا أول فرع
    if (user.branches?.length && !user.branches.some((b) => b.id === getBranch())) setBranch(user.branches[0].id);
    api('/shifts/current').then((r) => { setShift(r.shift); if (!r.shift) setTab(firstTab(can)); }).catch(() => setShift(null));
  }, [user]); // eslint-disable-line react-hooks/exhaustive-deps

  // التنقّل بين الفروع (المالك/اللي ليه أكتر من فرع) من غير ما يقفل أي وردية
  // بيدخل تلقائي على الوردية المفتوحة في الفرع الجديد (لو مفيش، شاشة فتح وردية للفرع ده)
  const [, setBrTick] = useState(0);
  const switchBranch = (id) => {
    setBranch(id);
    setBrTick((n) => n + 1);
    refreshSnapshot().catch(() => {});
    api('/shifts/current').then((r) => { setShift(r.shift); if (!r.shift && tab === 'pos') setManage(true); }).catch(() => setShift(null));
  };

  // عدد طلبات الأونلاين الجديدة (للشارة في القائمة) كل دقيقة
  const canOnline = !!user && !user.is_super_admin && can('online_orders.view');
  useEffect(() => {
    if (!canOnline) return undefined;
    const tick = () => api('/online-orders/counts').then((c) => setNewOnline(c.new || 0)).catch(() => {});
    tick();
    const t = setInterval(tick, 60000);
    return () => clearInterval(t);
  }, [canOnline]);

  if (!ready) return <div className="center mut">...</div>;
  if (!user) return <Login />;
  if (user.is_super_admin) return <AdminApp />;
  if (shift === undefined) return <div className="center mut">...</div>;

  const enterManage = () => { setManage(true); setTab(firstTab(can)); };
  const opened = (s) => { setShift(s); setManage(false); setTab('pos'); };
  // الكاشير (من غير صلاحيات إدارة) لازم يفتح وردية؛ اللي عنده شغل تاني يقدر يدخل من غير وردية
  if (!shift && canSell && !manage) return <OpenShift onOpened={opened} onManage={firstTab(can) !== 'settings' || can('settings.manage') ? enterManage : undefined} />;

  const curBranch = shift?.branch_id || getBranch();
  const branch = user.branches.find((b) => b.id === curBranch)?.name || null;
  const multi = (user.branches?.length || 0) > 1;
  const branchEl = multi
    ? <select className="branch-switch" value={curBranch || ''} onChange={(e) => switchBranch(Number(e.target.value))} title="تغيير الفرع">{user.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>
    : <div className="branch">{branch}</div>;
  const needShift = (t) => !shift && (t === 'pos' || (t === 'shift' && !can('shifts.view')));

  return (
    <>
      <div className="top">
        <div className="brand">{user.tenant?.name || 'POS'}</div>
        <div className="vsep" />
        {shift ? (
          <>
            {branchEl}
            <div className="since">وردية مفتوحة منذ {new Date(shift.opened_at).toLocaleTimeString('ar-EG', { hour: '2-digit', minute: '2-digit' })}</div>
          </>
        ) : (
          <div className="noshift">
            {multi && branchEl}
            <span className="chip">بدون وردية</span>
            {canSell && <button className="mini" onClick={() => setTab('pos')}>فتح وردية</button>}
          </div>
        )}
        <span className="grow" />
        <ThemeToggle />
        <ConnBadge />
        <div className="user" title={user.username} onClick={() => setAccount(true)} style={{ cursor: 'pointer' }}>
          <div className="avatar">{user.name.slice(0, 1)}</div>
          <div>{user.name} - {user.is_owner ? 'مالك' : (can('reports.view') ? 'مدير' : 'كاشير')}</div>
        </div>
      </div>
      <SubBar sub={user.tenant?.subscription} isOwner={user.is_owner} />
      <div className="shell">
        <Sidebar tab={tab} setTab={setTab} onLogout={logout} onAccount={() => setAccount(true)} can={can} has={has} badges={{ online: newOnline }} />
        <main className="main" key={curBranch || 0 /* تغيير الفرع بيحمّل الصفحة ببيانات الفرع الجديد */}>
          {needShift(tab) && (canSell
            ? <OpenShift key={curBranch || 0} embedded onOpened={opened} />
            : <div className="page"><div className="hintbox">حسابك مش عليه صلاحية فتح وردية/بيع.</div></div>)}
          {tab === 'dash' && <Dashboard go={setTab} />}
          {tab === 'reports' && <Reports />}
          {tab === 'pos' && shift && <Pos shift={shift} />}
          {tab === 'shift' && !needShift('shift') && <ShiftPage shift={shift} onClose={() => setClosing(true)} />}
          {tab === 'invoices' && <Invoices shift={shift} />}
          {tab === 'online' && <OnlineOrders onCounts={(c) => setNewOnline(c.new || 0)} />}
          {tab === 'customers' && <Customers />}
          {tab === 'suppliers' && <Suppliers />}
          {tab === 'stock' && <Stock />}
          {tab === 'products' && <Products go={setTab} />}
          {tab === 'catalog' && <Catalog />}
          {tab === 'promotions' && <Promotions />}
          {tab === 'branches' && <Branches />}
          {tab === 'expenses' && <Expenses shift={shift} />}
          {tab === 'employees' && <Employees />}
          {tab === 'staff' && <Staff />}
          {tab === 'roles' && <Roles />}
          {tab === 'settings' && <Settings />}
          {tab === 'audit' && <Audit />}
        </main>
        <SettingsLockPrompt />
      </div>
      {closing && <CloseShift shift={shift} onCancel={() => setClosing(false)} onClosed={() => { setClosing(false); setShift(null); setManage(false); }} />}
      {account && <AccountModal onClose={() => setAccount(false)} />}
    </>
  );
}

export default function App() {
  return <AuthProvider><Shell /></AuthProvider>;
}
