<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// الاستبدال على نفس الفاتورة: الفاتورة الأصلية بتتعدّل، والفرق بيتسجّل على الوردية اللي اتعمل فيها الاستبدال
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_exchanges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20);
            $table->string('client_uuid', 64)->nullable();
            $table->foreignId('sale_id')->constrained('sales');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('shift_id')->constrained('shifts');
            $table->foreignId('user_id')->constrained('users');
            $table->decimal('returned_total', 12, 2);
            $table->decimal('new_total', 12, 2);
            $table->decimal('difference', 12, 2); // موجب: العميل دفع، سالب: رجعله
            $table->string('method', 20)->nullable(); // طريقة دفع/رد الفرق (null لو مفيش فرق)
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'client_uuid']);
            $table->index(['tenant_id', 'shift_id']);
            $table->index(['tenant_id', 'sale_id']);
        });

        Schema::create('sale_exchange_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exchange_id')->constrained('sale_exchanges')->cascadeOnDelete();
            $table->string('direction', 3); // in: رجعت من العميل، out: خدها العميل
            $table->foreignId('sale_item_id')->nullable()->constrained('sale_items')->nullOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants');
            $table->unsignedInteger('quantity');
            $table->decimal('amount', 12, 2);
            $table->boolean('defective')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_exchange_items');
        Schema::dropIfExists('sale_exchanges');
    }
};
