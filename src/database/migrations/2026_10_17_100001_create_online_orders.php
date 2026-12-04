<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ربط الموقع: مفاتيح API لكل محل، إعدادات الربط (webhook وفروع مخزون الأونلاين)،
 * وطلبات الأونلاين اللي جاية من الموقع.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_api_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('key_prefix', 16);           // أول حروف المفتاح للعرض بس
            $table->string('key_hash', 64)->unique();   // sha256 (المفتاح نفسه مابيتخزنش)
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('online_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('webhook_url', 500)->nullable();
            $table->text('webhook_secret')->nullable();          // متشفّر
            $table->json('stock_branch_ids')->nullable();        // null = كل الفروع النشطة
            $table->timestamps();
        });

        Schema::create('online_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20);
            $table->string('external_id', 100);                  // رقم الطلب في الموقع
            $table->string('status', 20)->default('new');        // new | confirmed | shipped | delivered | cancelled | returned
            $table->foreignId('branch_id')->nullable()->constrained('branches');
            $table->string('customer_name');
            $table->string('customer_phone', 30);
            $table->string('customer_email')->nullable();
            $table->string('city', 100)->nullable();
            $table->text('address');
            $table->string('customer_note', 500)->nullable();
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('shipping_fee', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->string('payment_method', 20);                // cod | online | transfer | wallet | other
            $table->string('payment_status', 20)->default('pending'); // pending | paid | refunded
            $table->string('payment_reference', 100)->nullable();
            $table->string('staff_note', 500)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->boolean('stock_deducted')->default(false);
            $table->string('webhook_status', 100)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'external_id']);
            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('online_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('online_order_id')->constrained('online_orders')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('unit_cost', 12, 2)->nullable();
            $table->decimal('line_total', 12, 2);
            $table->timestamps();
        });

        Schema::create('online_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('online_order_id')->constrained('online_orders')->cascadeOnDelete();
            $table->string('event', 30);                          // created | confirmed | branch | shipped | ...
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_order_events');
        Schema::dropIfExists('online_order_items');
        Schema::dropIfExists('online_orders');
        Schema::dropIfExists('online_settings');
        Schema::dropIfExists('store_api_keys');
    }
};
