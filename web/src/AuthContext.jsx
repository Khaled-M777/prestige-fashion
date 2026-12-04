import React, { createContext, useContext, useEffect, useState, useCallback } from 'react';
import { api, getToken, setToken, setUnauthorizedHandler } from './api.js';
import { forgetOfflineLogin, isOffline, offlineLogin, refreshSnapshot, remember, rememberMe, saveOfflineLogin, startOffline, sync as offlineSync } from './offline.js';

const Ctx = createContext(null);
export const useAuth = () => useContext(Ctx);

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null);
  const [ready, setReady] = useState(false);

  const clear = useCallback(() => { setToken(null); setUser(null); }, []);

  useEffect(() => {
    setUnauthorizedHandler(clear);
    startOffline();
    if (!getToken()) { setReady(true); return; }
    // من غير نت: البيانات المحفوظة على الجهاز (لو مش موجودة يدخل تاني، والتوكن مابيتمسحش)
    api('/auth/me').then(setUser).catch((e) => { if (e.status !== 0) clear(); }).finally(() => setReady(true));
  }, [clear]);

  // نسخة بيانات الفرع للشغل أوفلاين: أول ما يدخل وكل ما يغيّر الفرع
  // أول ما يدخل: أي عمليات أوفلاين قديمة ليه تتبعت (حتى لو دخل بتوكن جديد)، وبعدها النسخة تتحدث
  useEffect(() => {
    if (!user || user.is_super_admin) return;
    rememberMe(user).catch(() => {}).then(() => (isOffline() ? null : offlineSync())).then(() => refreshSnapshot()).catch(() => {});
  }, [user]);

  const login = async (store, username, password) => {
    let r;
    try {
      r = await api('/auth/login', { method: 'POST', body: { store: store || undefined, username, password, device_name: 'cashier-web' } });
    } catch (e) {
      if (e.status !== 0) throw e;
      // مفيش نت: دخول بنفس البيانات اللي دخل بيها قبل كده على الجهاز ده
      const o = await offlineLogin(store, username, password);
      setToken(o.token);
      remember('/auth/me', '', o.user).catch(() => {});
      setUser(o.user);
      return;
    }
    setToken(r.token);
    saveOfflineLogin(store, username, password, r.token, r.user);
    remember('/auth/me', '', r.user).catch(() => {}); // لو البرنامج اتفتح تاني من غير نت
    rememberMe(r.user).catch(() => {});
    // مفتاح الجهاز: بيخلّي شاشة الدخول تعرض قايمة الموظفين بعد كده
    try { if (r.device_key) localStorage.setItem('pos_device', r.device_key); } catch { /* ignore */ }
    setUser(r.user);
  };
  const logout = async () => {
    const t = getToken();
    // أوفلاين: بنخرج من الجهاز بس والتوكن بيفضل شغال عشان العمليات المستنية تتبعت بعدين
    if (!isOffline()) { try { await api('/auth/logout', { method: 'POST' }); forgetOfflineLogin(t); } catch { /* ignore */ } }
    clear();
  };
  // الصلاحيات جاية من السيرفر بعد ما اتشال منها أي حاجة تبع ميزة مقفولة في باقة المحل (حتى للأونر)
  const can = (p) => !!user && user.permissions.includes(p);
  // ميزة مفتوحة للمحل؟ (السيرفر القديم مابيبعتش features = كله مفتوح)
  const has = (f) => !!user && (!Array.isArray(user.features) || user.features.includes(f));

  return <Ctx.Provider value={{ user, ready, login, logout, can, has }}>{children}</Ctx.Provider>;
}
