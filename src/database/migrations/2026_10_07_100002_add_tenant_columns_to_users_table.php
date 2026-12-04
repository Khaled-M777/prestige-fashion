<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // null = مستخدم المنصة (أنت كمالك للنظام)، غير كده يتبع عميل معين
            $table->unsignedBigInteger('tenant_id')->nullable()->index()->after('id');
            $table->string('phone', 30)->nullable();
            $table->string('locale', 5)->nullable();
            $table->boolean('is_owner')->default(false);   // أونر المتجر: كل الصلاحيات
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->softDeletes();

            if (DB::getDriverName() !== 'sqlite') {
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['tenant_id']);
            }
            $table->dropIndex(['tenant_id']);
            $table->dropSoftDeletes();
            $table->dropColumn(['tenant_id', 'phone', 'locale', 'is_owner', 'is_active', 'last_login_at']);
        });
    }
};
