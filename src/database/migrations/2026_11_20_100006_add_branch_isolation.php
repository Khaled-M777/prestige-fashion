<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// فصل الفروع بالكامل (اختياري من الإعدادات): المنتجات والأقسام والعروض والموردين بيبقوا تبع فرع
// branch_scope = 0 يعني مشترك بين كل الفروع، غير كده = رقم الفرع
return new class extends Migration
{
    private array $tables = ['products', 'categories', 'promotions', 'suppliers'];

    public function up(): void
    {
        foreach ($this->tables as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('tenant_id')->constrained('branches')->nullOnDelete();
                $table->unsignedBigInteger('branch_scope')->default(0)->after('branch_id');
                $table->index(['tenant_id', 'branch_scope']);
            });
        }
        // نفس اسم القسم ينفع يتكرر في فرعين
        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'branch_scope', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'branch_scope', 'name']);
            $table->unique(['tenant_id', 'name']);
        });
        foreach ($this->tables as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropIndex(['tenant_id', 'branch_scope']);
                $table->dropConstrainedForeignId('branch_id');
                $table->dropColumn('branch_scope');
            });
        }
    }
};
