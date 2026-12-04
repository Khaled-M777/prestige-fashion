<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// مصدر الطلب الأونلاين (الحملة الإعلانية اللي جابت العميل) عشان يبان في شاشة الطلبات
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->string('source', 100)->nullable()->after('payment_reference');
        });
    }

    public function down(): void
    {
        Schema::table('online_orders', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
