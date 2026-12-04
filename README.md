# Fashion POS — نظام إدارة محلات الملابس (Multi-tenant)

## المتطلبات
- Docker Desktop (أو Docker Engine + Compose v2)
- Git

## التشغيل لأول مرة
```bash
# Windows (PowerShell):
.\setup.ps1

# Linux / Mac / WSL:
bash setup.sh
```

بعدها:
- التطبيق: http://localhost:8080
- صندوق الإيميل (Mailpit): http://localhost:8025

## أوامر يومية
```bash
docker compose up -d                                  # تشغيل
docker compose down                                   # إيقاف
docker compose exec app php artisan <command>         # أوامر Laravel
docker compose exec app composer <command>            # أوامر Composer
docker compose logs -f app                            # اللوجات
```

## القرارات المعمارية (للمرجع)
- **Backend:** Laravel + PHP 8.3
- **Database:** PostgreSQL 16 — قاعدة واحدة، وكل جدول فيه `tenant_id` لعزل بيانات كل عميل
- **Tenancy:** stancl/tenancy بوضع Single-Database
- **الصلاحيات:** spatie/laravel-permission (الأونر يعمل أدوار ويدي صلاحيات)
- **سجل المراجعة:** spatie/laravel-activitylog
- **Cache / Queue / Session:** Redis
- **Auth للـ API:** Laravel Sanctum

## خطة التطوير
1. [x] هيكلة المشروع والبيئة
2. [ ] تصميم الداتا بيز: tenants, branches, warehouses, users
3. [ ] المصادقة والصلاحيات وعزل الـ tenant
4. [ ] المنتجات والـ variants
5. [ ] المخزون والتحويلات
6. [ ] المبيعات والكاشير والمرتجعات والورديات
7. [ ] الطلبات الأونلاين وربط الويبسايت
8. [ ] التقارير
9. [ ] الأوفلاين والمزامنة والنشر
