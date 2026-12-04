<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->string('notes')->nullable();
            $table->decimal('credit_limit', 12, 2)->default(0); // 0 = ممنوع البيع الآجل
            $table->decimal('balance', 12, 2)->default(0);      // موجب = العميل مدين لنا، سالب = رصيد له عندنا
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'phone']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('customer_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->string('type', 30); // sale_credit | payment | sale_void | refund_credit | adjustment
            $table->decimal('amount', 12, 2);        // بإشارة: موجب يزود المديونية
            $table->decimal('balance_after', 12, 2);
            $table->string('method', 20)->nullable();
            $table->foreignId('shift_id')->nullable()->constrained('shifts');
            $table->string('reference_type', 30)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'customer_id', 'id']);
            $table->index(['tenant_id', 'shift_id']);
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->string('notes')->nullable();
            $table->decimal('balance', 12, 2)->default(0); // موجب = إحنا مدينين للمورد
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'name']);
        });

        Schema::create('supplier_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->string('type', 30); // purchase | payment | return | adjustment
            $table->decimal('amount', 12, 2);        // موجب يزود اللي علينا
            $table->decimal('balance_after', 12, 2);
            $table->string('method', 20)->nullable();
            $table->string('reference_type', 30)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'supplier_id', 'id']);
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('expense_categories');
            $table->foreignId('branch_id')->nullable()->constrained('branches'); // null = مصروف عام
            $table->decimal('amount', 12, 2);
            $table->string('method', 20); // cash | card | wallet | transfer
            $table->foreignId('shift_id')->nullable()->constrained('shifts'); // لو اتدفع من درج الوردية
            $table->date('spent_on');
            $table->string('description')->nullable();
            $table->string('reference', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'spent_on']);
            $table->index(['tenant_id', 'shift_id']);
        });

        // الـ FK على الجداول الموجودة بنضيفه في PostgreSQL بس (SQLite مابيدعمش ALTER ... FOREIGN KEY)
        $fk = Schema::getConnection()->getDriverName() !== 'sqlite';

        Schema::table('sales', function (Blueprint $table) use ($fk) {
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->index(['tenant_id', 'customer_id']);
            if ($fk) {
                $table->foreign('customer_id')->references('id')->on('customers');
            }
        });

        Schema::table('stock_receipts', function (Blueprint $table) use ($fk) {
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('total', 12, 2)->nullable();
            $table->decimal('paid_amount', 12, 2)->nullable();
            if ($fk) {
                $table->foreign('supplier_id')->references('id')->on('suppliers');
            }
        });
    }

    public function down(): void
    {
        $fk = Schema::getConnection()->getDriverName() !== 'sqlite';

        Schema::table('stock_receipts', function (Blueprint $table) use ($fk) {
            if ($fk) {
                $table->dropForeign(['supplier_id']);
            }
            $table->dropColumn(['supplier_id', 'total', 'paid_amount']);
        });
        Schema::table('sales', function (Blueprint $table) use ($fk) {
            if ($fk) {
                $table->dropForeign(['customer_id']);
            }
            $table->dropIndex(['tenant_id', 'customer_id']);
            $table->dropColumn('customer_id');
        });
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('supplier_transactions');
        Schema::dropIfExists('suppliers');
        Schema::dropIfExists('customer_transactions');
        Schema::dropIfExists('customers');
    }
};
