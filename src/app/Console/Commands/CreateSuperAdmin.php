<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * إنشاء حساب إدارة المنصة (ليك أنت كصاحب النظام). كلمة السر بتتكتب مخفية.
 *   php artisan admin:create khaled --name="Khaled"
 * الدخول بعدها: سيب "كود المحل" فاضي واكتب اسم المستخدم وكلمة السر.
 * لو الاسم موجود كحساب إدارة: بيغيّر كلمة السر بس.
 */
class CreateSuperAdmin extends Command
{
    protected $signature = 'admin:create {username} {--name=Platform Admin}';

    protected $description = 'Create (or reset the password of) a platform super admin';

    public function handle(): int
    {
        $username = mb_strtolower(trim($this->argument('username')));
        if (! preg_match(User::USERNAME_REGEX, $username)) {
            $this->error('اسم المستخدم لازم يكون حروف إنجليزي صغيرة وأرقام (من 3 لـ 30)، من غير مسافات.');

            return self::FAILURE;
        }

        $existing = User::withoutGlobalScopes()->whereNull('tenant_id')->where('username', $username)->first();

        $password = (string) $this->secret('كلمة السر (12 حرف على الأقل، حروف وأرقام)');
        $confirm = (string) $this->secret('اكتبها تاني');

        $v = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirm],
            ['password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()]],
            ['password.confirmed' => 'تأكيد كلمة السر غير متطابق.']
        );
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }

        if ($existing) {
            $existing->forceFill(['password' => $password, 'is_active' => true, 'is_super_admin' => true, 'deleted_at' => null])->save();
            $existing->tokens()->delete();
            $this->info("تم تغيير كلمة سر حساب الإدارة: {$username}");

            return self::SUCCESS;
        }

        User::forceCreate([
            'tenant_id' => null,
            'name' => $this->option('name'),
            'username' => $username,
            'password' => $password,
            'is_super_admin' => true,
            'is_owner' => false,
            'is_active' => true,
        ]);

        $this->info("تم إنشاء حساب إدارة المنصة: {$username} (ادخل وسيب كود المحل فاضي)");

        return self::SUCCESS;
    }
}
