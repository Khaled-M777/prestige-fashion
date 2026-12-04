<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// عملاء منفصلين لكل فرع (اختياري من الإعدادات) + اسم ولوجو إيصال لكل فرع
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('tenant_id')->constrained('branches')->nullOnDelete();
            // 0 = عميل مشترك لكل الفروع؛ غير كده = رقم الفرع (عشان نفس الرقم ينفع يتسجّل في فرعين)
            $table->unsignedBigInteger('branch_scope')->default(0)->after('branch_id');
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'phone']);
            $table->unique(['tenant_id', 'branch_scope', 'phone']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('receipt_name')->nullable();
            $table->text('receipt_logo')->nullable(); // data:image/png;base64,...
            $table->string('receipt_footer', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['receipt_name', 'receipt_logo', 'receipt_footer']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'branch_scope', 'phone']);
            $table->unique(['tenant_id', 'phone']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn('branch_scope');
        });
    }
};
