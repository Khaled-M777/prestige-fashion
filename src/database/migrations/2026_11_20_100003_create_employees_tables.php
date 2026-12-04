<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// الموظفين (منفصلين عن حسابات الدخول): بياناتهم، المرتب والسلف والخصومات والمكافآت، والحضور (اختياري)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name');
            $table->string('phone', 30);
            $table->string('job_title', 100)->nullable();
            $table->decimal('salary', 12, 2)->default(0); // المرتب الشهري الأساسي
            $table->date('hired_on')->nullable();
            $table->string('address')->nullable();
            $table->string('national_id', 30)->nullable();
            $table->string('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'branch_id']);
        });

        Schema::create('payroll_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('type', 12);       // salary | advance | deduction | bonus
            $table->decimal('amount', 12, 2);
            $table->string('period', 7);      // الشهر YYYY-MM
            $table->date('entry_date');
            $table->string('method', 20)->nullable(); // طريقة الدفع للمبالغ اللي بتطلع (مرتب/سلفة/مكافأة)
            $table->foreignId('shift_id')->nullable()->constrained('shifts');
            $table->foreignId('expense_id')->nullable()->constrained('expenses')->nullOnDelete();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'employee_id', 'period']);
        });

        Schema::create('attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->date('work_date');
            $table->timestamp('check_in')->nullable();
            $table->timestamp('check_out')->nullable();
            $table->string('status', 10)->default('present'); // present | absent | leave
            $table->string('note')->nullable();
            $table->string('client_uuid', 64)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'employee_id', 'work_date']);
            $table->index(['tenant_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance');
        Schema::dropIfExists('payroll_entries');
        Schema::dropIfExists('employees');
    }
};
