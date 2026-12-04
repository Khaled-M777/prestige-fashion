<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // الرصيد الحالي لكل متغير في كل موقع (فرع أو مخزن). نسخة سريعة من سجل الحركات.
        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->string('location_type', 20);              // branch | warehouse
            $table->unsignedBigInteger('location_id');
            $table->integer('quantity')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'location_type', 'location_id', 'variant_id'], 'stock_levels_unique');
            $table->index(['tenant_id', 'variant_id']);
        });

        // سجل الحركات: كل زيادة أو نقص بيتسجل هنا وما بيتعدلش ولا بيتمسح أبداً.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->string('location_type', 20);
            $table->unsignedBigInteger('location_id');
            $table->string('type', 30);                       // receive | transfer_out | transfer_in | transfer_cancel | adjustment | sale | return ...
            $table->integer('quantity_change');               // موجب أو سالب
            $table->integer('quantity_after');
            $table->string('reference_type', 30)->nullable(); // transfer | receipt | sale ...
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'variant_id', 'location_type', 'location_id'], 'stock_movements_lookup');
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_levels');
    }
};
