<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stocktakes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('number', 20);
            $table->string('location_type', 20);
            $table->unsignedBigInteger('location_id');
            $table->string('status', 20)->default('open');        // open | applied | cancelled
            $table->string('note')->nullable();
            $table->unsignedBigInteger('category_id')->nullable(); // جرد قسم معين فقط
            $table->foreignId('created_by')->constrained('users');
            $table->unsignedBigInteger('applied_by')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'location_type', 'location_id', 'status']);
        });

        Schema::create('stocktake_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('stocktake_id')->constrained('stocktakes')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants');
            $table->integer('snapshot_quantity');                  // رصيد النظام لحظة العدّ (قبل العدّ = رصيد وقت بدء الجرد)
            $table->integer('counted_quantity')->nullable();
            $table->integer('adjustment')->nullable();             // الفرق اللي اتطبق فعلاً عند الاعتماد
            $table->unsignedBigInteger('counted_by')->nullable();
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();

            $table->unique(['stocktake_id', 'variant_id']);
            $table->index(['tenant_id', 'stocktake_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocktake_items');
        Schema::dropIfExists('stocktakes');
    }
};
