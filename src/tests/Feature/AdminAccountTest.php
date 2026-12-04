<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** حساب إدارة المنصة بيغيّر اسمه واسم المستخدم وكلمة السر من الشاشة */
class AdminAccountTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $username = 'khaled'): User
    {
        return User::forceCreate(['name' => 'Khaled', 'username' => $username, 'email' => "$username@platform.test", 'password' => 'oldpassword1234', 'is_super_admin' => true, 'is_owner' => false, 'is_active' => true]);
    }

    private function login(string $username, string $password)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/login', ['username' => $username, 'password' => $password]);
    }

    public function test_admin_changes_username_and_password_with_the_current_password(): void
    {
        $this->admin();
        $this->admin('other');
        $token = $this->login('khaled', 'oldpassword1234')->assertOk()->json('token');
        $put = fn (array $b) => $this->withToken($token)->putJson('/api/admin/account', $b);

        $put(['current_password' => 'wrong', 'password' => 'newpassword5678', 'password_confirmation' => 'newpassword5678'])->assertStatus(422)->assertJsonValidationErrors('current_password');
        $put(['current_password' => 'oldpassword1234', 'password' => 'short1', 'password_confirmation' => 'short1'])->assertStatus(422)->assertJsonValidationErrors('password');
        $put(['current_password' => 'oldpassword1234', 'password' => 'newpassword5678', 'password_confirmation' => 'nope'])->assertStatus(422);
        $put(['current_password' => 'oldpassword1234', 'username' => 'other'])->assertStatus(422)->assertJsonValidationErrors('username');
        $put(['current_password' => 'oldpassword1234', 'username' => 'Bad Name'])->assertStatus(422);

        $put(['current_password' => 'oldpassword1234', 'name' => 'Khaled M', 'username' => 'Core.Admin', 'password' => 'newpassword5678', 'password_confirmation' => 'newpassword5678'])
            ->assertOk()->assertJsonPath('username', 'core.admin')->assertJsonPath('name', 'Khaled M');

        $this->login('khaled', 'oldpassword1234')->assertStatus(422);
        $this->login('core.admin', 'oldpassword1234')->assertStatus(422);
        $this->login('core.admin', 'newpassword5678')->assertOk();
    }

    public function test_store_users_cannot_use_it(): void
    {
        $this->admin();
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/admin/account', ['current_password' => 'x'])->assertUnauthorized();
    }
}
