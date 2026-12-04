<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// مزامنة الأوفلاين: كل عملية اتعملت من غير نت ليها رقم مميز، والسيرفر بيحفظ ردّها
// فلو اتبعتت تاني (النت قطع في النص) بترجع نفس النتيجة من غير ما تتنفذ مرتين
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_ops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uuid', 64);
            $table->string('method', 8);
            $table->string('path', 191);
            $table->unsignedSmallInteger('status');
            $table->longText('response')->nullable();
            $table->timestamp('done_at')->nullable(); // وقت العملية الأصلي على الجهاز
            $table->timestamps();

            $table->unique(['tenant_id', 'uuid']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->string('offline_ref', 20)->nullable(); // رقم الإيصال المؤقت اللي اتطبع أوفلاين (OFF-0012)
        });
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('offline_ref'));
        Schema::dropIfExists('offline_ops');
    }
};
