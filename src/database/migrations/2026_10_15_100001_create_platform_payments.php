<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * فلوس المنصة (إيرادك من المتاجر): سعر اشتراك كل متجر + سجل المدفوعات.
 * دي بيانات المنصة نفسها، مش تبع أي متجر، ومحدش من المتاجر يقدر يشوفها.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->decimal('price', 12, 2)->nullable();               // سعر الاشتراك للفترة
            $table->unsignedSmallInteger('billing_months')->nullable(); // الفترة بالشهور (1 / 3 / 6 / 12)
        });

        Schema::create('platform_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);                  // cash | transfer | wallet | instapay | card | other
            $table->date('paid_on');
            $table->unsignedSmallInteger('months')->nullable(); // لو الدفعة دي تجديد: كام شهر
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['paid_on']);
            $table->index(['tenant_id', 'paid_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_payments');
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['price', 'billing_months']);
        });
    }
};
