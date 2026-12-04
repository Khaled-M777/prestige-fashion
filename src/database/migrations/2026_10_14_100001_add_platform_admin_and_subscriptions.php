<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إدارة المنصة (أنت كصاحب النظام): حساب سوبر أدمن مش تابع لأي متجر،
 * وبيانات اشتراك كل متجر (الباقة، تاريخ الانتهاء، أقصى عدد فروع، ملاحظات).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_super_admin')->default(false);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->string('plan', 50)->nullable();
            $table->date('subscription_ends_at')->nullable();   // null = مفتوح بدون تاريخ انتهاء
            $table->unsignedSmallInteger('max_branches')->nullable(); // null = بدون حد
            $table->string('contact_name')->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->text('notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['plan', 'subscription_ends_at', 'max_branches', 'contact_name', 'contact_phone', 'notes']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_super_admin');
        });
    }
};
