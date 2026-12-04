<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * تصفير داتا التشغيل لمحل واحد (بعد فترة التجربة):
 * بيمسح المنتجات والفواتير والمخزون والعملاء والموردين والمصروفات والورديات وطلبات الأونلاين والعروض والجرد وسجل العمليات،
 * وبيرجّع العدادات (أرقام الفواتير والباركود وأكواد المنتجات) من الأول.
 * بيسيب: المحل نفسه، الفروع، المخازن، الموظفين، الأدوار والصلاحيات، الإعدادات، الأقسام والمقاسات والألوان،
 * أنواع المصروفات، ربط الموقع (المفاتيح)، ومدفوعات الاشتراك.
 *   php artisan tenant:clear-data samy
 */
class ClearTenantData extends Command
{
    protected $signature = 'tenant:clear-data {slug} {--force : من غير سؤال تأكيد}';

    protected $description = 'Delete all operational data (products, sales, stock, customers, ...) of one tenant, keeping its setup';

    /** بالترتيب: الجداول التابعة الأول وبعدين الأساسية */
    private const TABLES = [
        'promotion_redemptions', 'online_order_events', 'online_order_items', 'online_orders',
        'stocktake_items', 'stocktakes', 'defects',
        'attendance', 'payroll_entries', 'employees', 'sale_exchange_items', 'sale_exchanges', 'sale_return_items', 'sale_returns', 'sale_payments', 'sale_items',
        'customer_transactions', 'supplier_transactions', 'expenses', 'sales',
        'stock_transfer_items', 'stock_transfers', 'stock_receipt_items', 'stock_receipts',
        'stock_movements', 'stock_levels', 'shifts', 'promotions',
        'product_variants', 'products', 'customers', 'suppliers',
        'audit_logs', 'counters',
    ];

    public function handle(): int
    {
        $tenant = Tenant::where('slug', mb_strtolower(trim($this->argument('slug'))))->first();
        if (! $tenant) {
            $this->error('مفيش محل بالكود ده.');

            return self::FAILURE;
        }

        $counts = [];
        foreach (self::TABLES as $t) {
            $counts[$t] = DB::table($t)->where('tenant_id', $tenant->id)->count();
        }
        $this->table(['الجدول', 'عدد السطور اللي هتتمسح'], collect($counts)->map(fn ($n, $t) => [$t, $n])->values()->all());

        if (! $this->option('force')) {
            $typed = $this->ask("⚠ ده هيمسح الداتا دي نهائياً من محل «{$tenant->name}». للتأكيد اكتب كود المحل ({$tenant->slug})");
            if (mb_strtolower(trim((string) $typed)) !== $tenant->slug) {
                $this->warn('اتلغى. مفيش حاجة اتمسحت.');

                return self::FAILURE;
            }
        }

        DB::transaction(function () use ($tenant) {
            foreach (self::TABLES as $t) {
                DB::table($t)->where('tenant_id', $tenant->id)->delete();
            }
        });

        $this->info('✅ اتمسح ' . array_sum($counts) . " سطر. محل «{$tenant->name}» بقى فاضي وجاهز للداتا الحقيقية.");

        return self::SUCCESS;
    }
}
