<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * العروض: خصم على منتجات/أقسام، اشتري X وخد Y، خصم على الفاتورة، شحن مجاني — بكود أو من غيره،
 * للفروع أو الموقع أو الاتنين. + سجل استخدام كل عرض (للحدود وللتقارير).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('label', 120)->nullable();             // اللي بيظهر للعميل (لو فاضي = الاسم)
            $table->string('type', 20);                           // item_discount | bxgy | order_discount | free_shipping
            $table->string('value_type', 10)->nullable();         // percent | fixed
            $table->decimal('value', 12, 2)->default(0);
            $table->string('scope', 12)->default('all');          // all | categories | products
            $table->json('category_ids')->nullable();
            $table->json('product_ids')->nullable();
            $table->unsignedSmallInteger('buy_qty')->nullable();  // اشتري X
            $table->unsignedSmallInteger('get_qty')->nullable();  // وخد Y
            $table->unsignedTinyInteger('get_percent')->nullable(); // بخصم كام % (100 = مجاناً)
            $table->decimal('min_subtotal', 12, 2)->nullable();
            $table->decimal('max_discount', 12, 2)->nullable();
            $table->string('code', 40)->nullable();               // كوبون (فاضي = تلقائي)
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('per_customer_limit')->nullable();
            $table->boolean('channel_pos')->default(true);
            $table->boolean('channel_online')->default(true);
            $table->json('branch_ids')->nullable();               // null = كل الفروع
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('promotion_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->cascadeOnDelete();
            $table->foreignId('online_order_id')->nullable()->constrained('online_orders')->cascadeOnDelete();
            $table->string('customer_key', 60)->nullable();       // phone:010.. أو customer:5
            $table->string('code', 40)->nullable();
            $table->decimal('amount', 12, 2);
            $table->timestamp('created_at')->nullable();

            $table->index(['promotion_id', 'customer_key']);
        });

        Schema::table('online_order_items', function (Blueprint $table) {
            $table->decimal('discount', 12, 2)->default(0)->after('unit_cost');
        });
        Schema::table('online_orders', function (Blueprint $table) {
            $table->string('coupon', 40)->nullable()->after('discount');
        });
        Schema::table('sales', function (Blueprint $table) {
            $table->string('coupon', 40)->nullable()->after('discount_total');
        });
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('coupon'));
        Schema::table('online_orders', fn (Blueprint $t) => $t->dropColumn('coupon'));
        Schema::table('online_order_items', fn (Blueprint $t) => $t->dropColumn('discount'));
        Schema::dropIfExists('promotion_redemptions');
        Schema::dropIfExists('promotions');
    }
};
