<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            // نسبة الضريبة وقت البيع (null = الضريبة مش مفعّلة) والمبلغ المتضمَّن في الإجمالي
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('tax_total', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['tax_rate', 'tax_total']);
        });
    }
};
