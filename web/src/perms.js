// أسماء الصلاحيات بالعربي (المفاتيح ثابتة من الباك إند: group.action)
export const GROUP_LABEL = {
  products: 'المنتجات', inventory: 'المخزون', sales: 'المبيعات', shifts: 'الورديات', customers: 'العملاء',
  suppliers: 'الموردين', online_orders: 'الأوردرات الأونلاين', promotions: 'العروض', expenses: 'المصروفات', reports: 'التقارير',
  branches: 'الفروع', warehouses: 'المخازن', users: 'الموظفين', roles: 'الأدوار والصلاحيات', settings: 'الإعدادات', audit: 'سجل العمليات',
};

export const PERM_LABEL = {
  'products.view': 'عرض المنتجات', 'products.create': 'إضافة منتج', 'products.update': 'تعديل المنتجات والتكلفة', 'products.delete': 'حذف منتج',
  'products.import': 'استيراد منتجات من ملف', 'products.print_labels': 'طباعة ملصقات الباركود',
  'inventory.view': 'عرض المخزون', 'inventory.adjust': 'تسوية رصيد المخزون', 'inventory.transfer': 'عمل تحويل بين الفروع والمخازن',
  'inventory.receive': 'استلام التحويلات والبضاعة', 'inventory.count': 'الجرد',
  'sales.view': 'عرض الفواتير', 'sales.create': 'عمل فاتورة بيع', 'sales.discount': 'إعطاء خصم', 'sales.price_override': 'تغيير سعر الصنف وقت البيع',
  'sales.void': 'إلغاء فاتورة', 'sales.return': 'عمل مرتجع', 'sales.view_all_branches': 'رؤية بيانات كل الفروع',
  'shifts.open': 'فتح وردية', 'shifts.close': 'قفل وردية', 'shifts.view': 'عرض ورديات الآخرين',
  'customers.view': 'عرض العملاء', 'customers.manage': 'إضافة وتعديل العملاء', 'customers.collect': 'تحصيل ديون العملاء', 'customers.credit': 'البيع الآجل',
  'suppliers.view': 'عرض الموردين', 'suppliers.manage': 'إضافة وتعديل الموردين وفواتير الشراء', 'suppliers.pay': 'تسديد الموردين',
  'online_orders.view': 'عرض الأوردرات الأونلاين', 'online_orders.manage': 'إدارة الأوردرات الأونلاين', 'promotions.view': 'عرض العروض', 'promotions.manage': 'إنشاء وتعديل العروض والكوبونات',
  'expenses.view': 'عرض المصروفات', 'expenses.manage': 'تسجيل وتعديل وحذف المصروفات',
  'reports.view': 'عرض التقارير', 'reports.financial': 'عرض الأرباح وسعر التكلفة', 'reports.export': 'تصدير التقارير',
  'branches.view': 'عرض الفروع', 'branches.manage': 'إدارة الفروع', 'warehouses.view': 'عرض المخازن', 'warehouses.manage': 'إدارة المخازن',
  'users.view': 'عرض الموظفين', 'users.manage': 'إضافة وتعديل الموظفين', 'roles.manage': 'إدارة الأدوار والصلاحيات',
  'settings.manage': 'تعديل إعدادات النظام', 'audit.view': 'عرض سجل العمليات',
};

export const permLabel = (p) => PERM_LABEL[p] || p;
export const groupLabel = (g) => GROUP_LABEL[g] || g;
