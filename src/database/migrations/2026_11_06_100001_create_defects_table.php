<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// الديفوهات: قطع بايظة اتشالت من الرف (من المخزون أو من مرتجع عميل) لحد ما ترجع للمصنع أو تتعدم أو تتصلح
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('defects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20);
            $table->string('location_type', 20);              // branch | warehouse (اتشالت من فين)
            $table->unsignedBigInteger('location_id');
            $table->foreignId('variant_id')->constrained('product_variants');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->string('source', 20)->default('stock');   // stock | return
            $table->unsignedBigInteger('sale_return_id')->nullable();
            $table->string('status', 20)->default('pending'); // pending | sent | scrapped | restocked
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('supplier_credited')->default(false);
            $table->string('note', 255)->nullable();
            $table->string('resolve_note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('defects');
    }
};
