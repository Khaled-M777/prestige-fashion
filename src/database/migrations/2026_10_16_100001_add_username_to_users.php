<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الدخول بكود المحل + اسم المستخدم بدل الإيميل.
 * اسم المستخدم فريد جوه المحل الواحد بس (ممكن "ahmed" في محلين مختلفين).
 * الحسابات الموجودة بتاخد اسم مستخدم من أول الإيميل (owner@samy.test ← owner).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 50)->nullable()->after('name');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });

        $taken = [];
        foreach (DB::table('users')->orderBy('id')->get(['id', 'tenant_id', 'email']) as $u) {
            $base = strtolower(preg_replace('/[^a-z0-9._-]/i', '', explode('@', (string) $u->email)[0] ?? ''));
            if (strlen($base) < 3) {
                $base = 'user' . $u->id;
            }
            $base = substr($base, 0, 30);
            $key = (string) ($u->tenant_id ?? 'admin');
            $name = $base;
            for ($i = 2; isset($taken[$key][$name]); $i++) {
                $name = substr($base, 0, 26) . $i;
            }
            $taken[$key][$name] = true;
            DB::table('users')->where('id', $u->id)->update(['username' => $name]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->unique(['tenant_id', 'username']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'username']);
            $table->dropColumn('username');
        });
    }
};
