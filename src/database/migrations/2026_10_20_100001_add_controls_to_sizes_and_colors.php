<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** إيقاف المقاس/اللون (بدل الحذف) + ترتيب الألوان */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sizes', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('sort_order');
        });
        Schema::table('colors', function (Blueprint $table) {
            $table->unsignedInteger('sort_order')->default(0)->after('hex');
            $table->boolean('is_active')->default(true)->after('sort_order');
        });
    }

    public function down(): void
    {
        Schema::table('sizes', fn (Blueprint $t) => $t->dropColumn('is_active'));
        Schema::table('colors', fn (Blueprint $t) => $t->dropColumn(['sort_order', 'is_active']));
    }
};
