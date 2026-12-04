<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\ProductImportController;
use App\Http\Controllers\Api\ReceiptController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StocktakeController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\LabelController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\TransferController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VariantController;
use App\Http\Controllers\Api\WarehouseController;
use App\Http\Controllers\Api\Admin\BillingController;
use App\Http\Controllers\Api\Admin\TenantAdminController;
use App\Http\Controllers\Api\OnlineOrderController;
use App\Http\Controllers\Api\OnlineSettingsController;
use App\Http\Controllers\Api\Storefront\StorefrontController;
use App\Http\Middleware\AuthenticateStoreKey;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\RequireSettingsUnlock;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\SetCurrentTenant;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes
|--------------------------------------------------------------------------
| ملاحظة أمان: نستخدم {id} ونجيب السجل يدوياً داخل الـ controller (مش route model
| binding) عشان يتجاب بعد ما SetCurrentTenant يحدد العميل ويطبق عزل البيانات.
*/

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('staff', [AuthController::class, 'staff'])->middleware('throttle:30,1');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    Route::post('logout-all', [AuthController::class, 'logoutAll'])->middleware('auth:sanctum');
    // بيشتغل لحساب المتجر ولحساب إدارة المنصة (وبيعمل فحوصات المتجر جواه)
    Route::get('me', [AuthController::class, 'me'])->middleware('auth:sanctum');
});

// ---- API الموقع (سيرفر الموقع بيبعت X-Store-Key) ----
Route::middleware([AuthenticateStoreKey::class, 'throttle:300,1'])->prefix('storefront/v1')->group(function () {
    Route::get('products', [StorefrontController::class, 'products']);
    Route::get('stock', [StorefrontController::class, 'stock']);
    Route::post('orders', [StorefrontController::class, 'createOrder']);
    Route::get('orders/{externalId}', [StorefrontController::class, 'showOrder']);
    Route::post('orders/{externalId}/cancel', [StorefrontController::class, 'cancelOrder']);
    Route::post('orders/{externalId}/payment', [StorefrontController::class, 'paymentOrder']);
    Route::get('promotions', [StorefrontController::class, 'promotions']);
    Route::post('cart/price', [StorefrontController::class, 'price']);
});

// ---- إدارة المنصة (السوبر أدمن): المتاجر والاشتراكات ----
Route::middleware(['auth:sanctum', EnsureSuperAdmin::class, 'throttle:120,1'])->prefix('admin')->group(function () {
    Route::get('overview', [TenantAdminController::class, 'overview']);
    Route::get('tenants', [TenantAdminController::class, 'index']);
    Route::post('tenants', [TenantAdminController::class, 'store']);
    Route::put('tenants/{id}', [TenantAdminController::class, 'update']);
    Route::post('tenants/{id}/extend', [TenantAdminController::class, 'extend']);
    Route::post('tenants/{id}/payments', [BillingController::class, 'store']);
    Route::get('payments', [BillingController::class, 'index']);
    Route::delete('payments/{id}', [BillingController::class, 'destroy']);
    Route::get('finance', [BillingController::class, 'summary']);
    Route::post('tenants/{id}/owner-password', [TenantAdminController::class, 'resetOwnerPassword'])->middleware('throttle:admin-sensitive');
    Route::get('features', [TenantAdminController::class, 'features']);
    Route::put('account', [\App\Http\Controllers\Api\Admin\AdminAccountController::class, 'update'])->middleware('throttle:admin-sensitive');
    Route::post('tenants/{id}/settings-pin', [TenantAdminController::class, 'settingsPin'])->middleware('throttle:admin-sensitive');
});

// فحص الاتصال (برنامج الكاشير بيستخدمه يعرف النت رجع ولا لأ)
Route::get('ping', fn () => response()->json(['ok' => true]))->middleware('throttle:120,1');

Route::middleware(['auth:sanctum', SetCurrentTenant::class, \App\Http\Middleware\OfflineReplay::class])->group(function () {
    // ---- الأوفلاين: نسخة البيانات اللي الجهاز بيشتغل بيها لو النت قطع ----
    Route::get('offline/snapshot', [\App\Http\Controllers\Api\OfflineController::class, 'snapshot']);

    Route::post('auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1');

    Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('can:audit.view');

    // ---- الإعدادات (الخطوة 10) ----
    Route::get('settings', [SettingsController::class, 'show']);
    Route::put('settings', [SettingsController::class, 'update'])->middleware(['can:settings.manage', RequireSettingsUnlock::class]);
    Route::post('settings/receipt-preview', [ReceiptController::class, 'preview'])->middleware(['can:settings.manage', RequireSettingsUnlock::class, 'throttle:60,1']);
    // قفل الإعدادات بكلمة سر خاصة بالمالك
    Route::get('settings/lock', [SettingsController::class, 'lockStatus'])->middleware('can:settings.manage');
    Route::post('settings/unlock', [SettingsController::class, 'unlock'])->middleware(['can:settings.manage', 'throttle:20,1']);
    Route::put('settings/lock', [SettingsController::class, 'setLock'])->middleware(['can:settings.manage', 'throttle:10,1']);

    // ---- الصلاحيات والأدوار والمستخدمين (الخطوة 3) ----
    Route::get('permissions', [PermissionController::class, 'index'])->middleware('can:roles.manage');

    Route::middleware('can:roles.manage')->group(function () {
        Route::get('roles', [RoleController::class, 'index']);
        Route::post('roles', [RoleController::class, 'store'])->middleware(RequireSettingsUnlock::class);
        Route::put('roles/{id}', [RoleController::class, 'update'])->middleware(RequireSettingsUnlock::class);
        Route::delete('roles/{id}', [RoleController::class, 'destroy'])->middleware(RequireSettingsUnlock::class);
    });

    Route::get('users', [UserController::class, 'index'])->middleware('can:users.view');
    Route::get('users/{id}', [UserController::class, 'show'])->middleware('can:users.view');
    Route::middleware('can:users.manage')->group(function () {
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{id}', [UserController::class, 'update']);
        Route::delete('users/{id}', [UserController::class, 'destroy']);
    });

    Route::get('branches', [BranchController::class, 'index'])->middleware('can:branches.view');
    Route::middleware('can:branches.manage')->group(function () {
        Route::post('branches', [BranchController::class, 'store']);
        Route::put('branches/{id}', [BranchController::class, 'update']);
        Route::delete('branches/{id}', [BranchController::class, 'destroy']);
    });

    Route::get('warehouses', [WarehouseController::class, 'index'])->middleware('can:warehouses.view');
    Route::middleware('can:warehouses.manage')->group(function () {
        Route::post('warehouses', [WarehouseController::class, 'store']);
        Route::put('warehouses/{id}', [WarehouseController::class, 'update']);
        Route::delete('warehouses/{id}', [WarehouseController::class, 'destroy']);
    });

    // ---- المنتجات (الخطوة 4) ----
    $lookupTypes = 'categories|sizes|colors';

    Route::get('lookups/{type}', [LookupController::class, 'index'])
        ->where('type', $lookupTypes)->middleware('can:products.view');
    Route::middleware('can:products.update')->group(function () use ($lookupTypes) {
        Route::post('lookups/{type}/reorder', [LookupController::class, 'reorder'])->where('type', 'sizes|colors');
        Route::post('lookups/{type}', [LookupController::class, 'store'])->where('type', $lookupTypes);
        Route::put('lookups/{type}/{id}', [LookupController::class, 'update'])->where('type', $lookupTypes);
        Route::delete('lookups/{type}/{id}', [LookupController::class, 'destroy'])->where('type', $lookupTypes);
    });

    // الاستيراد لازم يتعرّف قبل products/{id}
    Route::get('products/import-template', [ProductImportController::class, 'template'])->middleware('can:products.import');
    Route::post('products/import', [ProductImportController::class, 'import'])->middleware(['can:products.import', 'can:products.create']);

    Route::get('products', [ProductController::class, 'index'])->middleware('can:products.view');
    Route::get('products/{id}', [ProductController::class, 'show'])->middleware('can:products.view');
    Route::post('products', [ProductController::class, 'store'])->middleware('can:products.create');
    Route::put('products/{id}', [ProductController::class, 'update'])->middleware('can:products.update');
    Route::delete('products/{id}', [ProductController::class, 'destroy'])->middleware('can:products.delete');

    Route::get('variants/search', [VariantController::class, 'search'])->middleware('can:products.view');
    Route::post('products/{id}/variants', [VariantController::class, 'store'])->middleware('can:products.update');
    Route::put('variants/{id}', [VariantController::class, 'update'])->middleware('can:products.update');
    Route::delete('variants/{id}', [VariantController::class, 'destroy'])->middleware('can:products.update');

    Route::post('labels', LabelController::class)->middleware('can:products.print_labels');

    // ---- المخزون والتحويلات (الخطوة 5) ----
    Route::get('inventory', [InventoryController::class, 'index'])->middleware('can:inventory.view');
    Route::get('inventory/summary', [InventoryController::class, 'summary'])->middleware('can:inventory.view');
    // الديفوهات (القطع البايظة)
    Route::get('defects', [\App\Http\Controllers\Api\DefectController::class, 'index'])->middleware('can:inventory.view');
    Route::post('defects', [\App\Http\Controllers\Api\DefectController::class, 'store'])->middleware('can:inventory.adjust');
    Route::post('defects/send', [\App\Http\Controllers\Api\DefectController::class, 'send'])->middleware('can:inventory.adjust');
    Route::post('defects/{id}/scrap', [\App\Http\Controllers\Api\DefectController::class, 'scrap'])->middleware('can:inventory.adjust');
    Route::post('defects/{id}/restock', [\App\Http\Controllers\Api\DefectController::class, 'restock'])->middleware('can:inventory.adjust');
    Route::get('inventory/movements', [InventoryController::class, 'movements'])->middleware('can:inventory.view');
    Route::post('inventory/receive', [InventoryController::class, 'receive'])->middleware('can:inventory.receive');
    Route::post('inventory/adjust', [InventoryController::class, 'adjust'])->middleware('can:inventory.adjust');

    Route::get('transfers', [TransferController::class, 'index'])->middleware('can:inventory.view');
    Route::get('transfers/{id}', [TransferController::class, 'show'])->middleware('can:inventory.view');
    Route::post('transfers', [TransferController::class, 'store'])->middleware('can:inventory.transfer');
    Route::post('transfers/{id}/receive', [TransferController::class, 'receive'])->middleware('can:inventory.receive');
    Route::post('transfers/{id}/cancel', [TransferController::class, 'cancel'])->middleware('can:inventory.transfer');

    // ---- الورديات والمبيعات والمرتجعات (الخطوة 6) ----
    Route::get('shifts/current', [ShiftController::class, 'current'])->middleware('can:shifts.open');
    Route::post('shifts/open', [ShiftController::class, 'open'])->middleware('can:shifts.open');
    Route::post('shifts/{id}/close', [ShiftController::class, 'close'])->middleware('can:shifts.close');
    Route::get('shifts', [ShiftController::class, 'index'])->middleware('can:shifts.view');
    Route::get('shifts/{id}', [ShiftController::class, 'show'])->middleware('can:shifts.view');
    Route::get('shifts/{id}/summary', [ShiftController::class, 'summary']);

    Route::get('pos/stock', [PosController::class, 'stock'])->middleware('can:sales.create');
    Route::get('pos/customers', [PosController::class, 'customers'])->middleware(['can:sales.create', 'throttle:120,1']);
    Route::post('pos/promotions', [PosController::class, 'promotions'])->middleware('can:sales.create');

    // ---- العروض ----
    Route::get('promotions', [PromotionController::class, 'index'])->middleware('can:promotions.view');
    Route::middleware('can:promotions.manage')->group(function () {
        Route::get('promotions/products', [PromotionController::class, 'products']);
        Route::post('promotions', [PromotionController::class, 'store']);
        Route::put('promotions/{id}', [PromotionController::class, 'update']);
        Route::post('promotions/{id}/toggle', [PromotionController::class, 'toggle']);
        Route::delete('promotions/{id}', [PromotionController::class, 'destroy']);
    });

    Route::get('sales', [SaleController::class, 'index'])->middleware('can:sales.view');
    Route::get('sales/{id}', [SaleController::class, 'show'])->middleware('can:sales.view');
    Route::post('sales', [SaleController::class, 'store'])->middleware('can:sales.create');
    Route::post('sales/{id}/void', [SaleController::class, 'void'])->middleware('can:sales.void');
    Route::post('sales/{id}/refund', [SaleController::class, 'refund'])->middleware('can:sales.return');
    Route::post('sales/{id}/exchange', [SaleController::class, 'exchange'])->middleware('can:sales.return');
    Route::get('sales/{id}/receipt', [ReceiptController::class, 'show'])->middleware('can:sales.view');

    // ---- التقارير (الخطوة 7) ----
    Route::middleware('can:reports.view')->prefix('reports')->group(function () {
        Route::get('overview', [ReportController::class, 'overview']);
        Route::get('sales', [ReportController::class, 'sales']);
        Route::get('products', [ReportController::class, 'products']);
        Route::get('stock', [ReportController::class, 'stock']);
        Route::get('shifts', [ReportController::class, 'shifts']);
        Route::get('profit-loss', [ReportController::class, 'profitLoss']);
        Route::get('expenses', [ReportController::class, 'expenses']);
        Route::get('debts', [ReportController::class, 'debts']);
        Route::get('tax', [ReportController::class, 'tax']);
    });
    // ---- العملاء والموردين والمصروفات (الخطوة 8) ----
    Route::get('customers', [CustomerController::class, 'index'])->middleware('can:customers.view');
    Route::get('customers/{id}', [CustomerController::class, 'show'])->middleware('can:customers.view');
    Route::get('customers/{id}/ledger', [CustomerController::class, 'ledger'])->middleware('can:customers.view');
    Route::post('customers', [CustomerController::class, 'store'])->middleware('can:customers.manage');
    Route::put('customers/{id}', [CustomerController::class, 'update'])->middleware('can:customers.manage');
    Route::delete('customers/{id}', [CustomerController::class, 'destroy'])->middleware('can:customers.manage');
    Route::post('customers/{id}/adjust', [CustomerController::class, 'adjust'])->middleware('can:customers.manage');
    Route::post('customers/{id}/payments', [CustomerController::class, 'pay'])->middleware('can:customers.collect');

    Route::get('suppliers', [SupplierController::class, 'index'])->middleware('can:suppliers.view');
    Route::get('suppliers/{id}', [SupplierController::class, 'show'])->middleware('can:suppliers.view');
    Route::get('suppliers/{id}/ledger', [SupplierController::class, 'ledger'])->middleware('can:suppliers.view');
    Route::post('suppliers', [SupplierController::class, 'store'])->middleware('can:suppliers.manage');
    Route::put('suppliers/{id}', [SupplierController::class, 'update'])->middleware('can:suppliers.manage');
    Route::delete('suppliers/{id}', [SupplierController::class, 'destroy'])->middleware('can:suppliers.manage');
    Route::post('suppliers/{id}/returns', [SupplierController::class, 'returnGoods'])->middleware('can:suppliers.manage');
    Route::post('suppliers/{id}/payments', [SupplierController::class, 'pay'])->middleware('can:suppliers.pay');

    Route::get('expense-categories', [ExpenseController::class, 'categories'])->middleware('can:expenses.view');
    Route::post('expense-categories', [ExpenseController::class, 'storeCategory'])->middleware('can:expenses.manage');
    Route::put('expense-categories/{id}', [ExpenseController::class, 'updateCategory'])->middleware('can:expenses.manage');
    Route::delete('expense-categories/{id}', [ExpenseController::class, 'destroyCategory'])->middleware('can:expenses.manage');
    Route::get('expenses', [ExpenseController::class, 'index'])->middleware('can:expenses.view');
    Route::post('expenses', [ExpenseController::class, 'store'])->middleware('can:expenses.manage');
    Route::put('expenses/{id}', [ExpenseController::class, 'update'])->middleware('can:expenses.manage');
    Route::delete('expenses/{id}', [ExpenseController::class, 'destroy'])->middleware('can:expenses.manage');
    // ---- الموظفين: البيانات والمرتبات والحضور ----
    Route::get('employees', [\App\Http\Controllers\Api\EmployeeController::class, 'index'])->middleware('can:employees.view');
    Route::post('employees', [\App\Http\Controllers\Api\EmployeeController::class, 'store'])->middleware('can:employees.manage');
    Route::get('employees/{id}', [\App\Http\Controllers\Api\EmployeeController::class, 'show'])->whereNumber('id')->middleware('can:employees.view');
    Route::put('employees/{id}', [\App\Http\Controllers\Api\EmployeeController::class, 'update'])->whereNumber('id')->middleware('can:employees.manage');
    Route::delete('employees/{id}', [\App\Http\Controllers\Api\EmployeeController::class, 'destroy'])->whereNumber('id')->middleware('can:employees.manage');
    Route::post('employees/{id}/payroll', [\App\Http\Controllers\Api\EmployeeController::class, 'addEntry'])->whereNumber('id')->middleware('can:employees.manage');
    Route::delete('payroll/{id}', [\App\Http\Controllers\Api\EmployeeController::class, 'deleteEntry'])->middleware('can:employees.manage');
    Route::get('attendance', [\App\Http\Controllers\Api\EmployeeController::class, 'attendance'])->middleware('can:employees.attendance');
    Route::post('attendance', [\App\Http\Controllers\Api\EmployeeController::class, 'mark'])->middleware('can:employees.attendance');
    // ---- طلبات الأونلاين وربط الموقع ----
    Route::get('online-orders/counts', [OnlineOrderController::class, 'counts'])->middleware('can:online_orders.view');
    Route::get('online-orders', [OnlineOrderController::class, 'index'])->middleware('can:online_orders.view');
    Route::get('online-orders/{id}', [OnlineOrderController::class, 'show'])->middleware('can:online_orders.view');
    Route::put('online-orders/{id}', [OnlineOrderController::class, 'update'])->middleware('can:online_orders.manage');
    Route::post('online-orders/{id}/{action}', [OnlineOrderController::class, 'action'])
        ->where('action', 'confirm|ship|deliver|cancel|return|payment')->middleware('can:online_orders.manage');

    Route::middleware(['can:settings.manage', RequireFeature::class . ':online', RequireSettingsUnlock::class])->prefix('online-settings')->group(function () {
        Route::get('/', [OnlineSettingsController::class, 'show']);
        Route::put('/', [OnlineSettingsController::class, 'update']);
        Route::post('keys', [OnlineSettingsController::class, 'createKey']);
        Route::delete('keys/{id}', [OnlineSettingsController::class, 'revokeKey']);
        Route::post('rotate-secret', [OnlineSettingsController::class, 'rotateSecret']);
        Route::post('test-webhook', [OnlineSettingsController::class, 'testWebhook']);
    });

    // ---- الجرد والتصدير (الخطوة 10) ----
    Route::get('stocktakes', [StocktakeController::class, 'index'])->middleware('can:inventory.view');
    Route::get('stocktakes/{id}', [StocktakeController::class, 'show'])->middleware('can:inventory.view');
    Route::post('stocktakes', [StocktakeController::class, 'store'])->middleware('can:inventory.count');
    Route::post('stocktakes/{id}/count', [StocktakeController::class, 'count'])->middleware('can:inventory.count');
    Route::post('stocktakes/{id}/cancel', [StocktakeController::class, 'cancel'])->middleware('can:inventory.count');
    Route::post('stocktakes/{id}/apply', [StocktakeController::class, 'apply'])->middleware('can:inventory.adjust');

    Route::get('exports/{type}', [ExportController::class, 'download'])
        ->where('type', 'sales|sale_items|products|stock|customers|suppliers|expenses')->middleware('can:reports.export');
});
