<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LogoutRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_logout_redirects_to_login_screen(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_login_always_remembers_the_user_until_a_manual_logout(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-pass')]);

        // لا خانة «تذكّرني» — الفورم يرسلها دائماً
        $this->get(route('login'))->assertOk()
            ->assertSee('<input type="hidden" name="remember" value="1">', false)
            ->assertDontSee('type="checkbox" name="remember"', false);

        $recaller = auth()->guard('web')->getRecallerName();
        $this->post(route('login'), ['email' => $user->email, 'password' => 'secret-pass', 'remember' => '1'])
            ->assertRedirect()
            ->assertCookie($recaller);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->remember_token);

        // الخروج اليدوي وحده ينهي الدخول (ويُبطل رمز التذكّر)
        $token = $user->fresh()->remember_token;
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotSame($token, $user->fresh()->remember_token);
    }

    public function test_suspended_user_cannot_log_in(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-pass'), 'status' => User::SUSPENDED]);

        $this->from(route('login'))->post(route('login'), ['email' => $user->email, 'password' => 'secret-pass', 'remember' => '1'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => User::SUSPENDED_MESSAGE]);
        $this->assertGuest();

        // كلمة مرور خاطئة: الرسالة العامة (لا نكشف حالة الحساب)
        $this->from(route('login'))->post(route('login'), ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
        $this->assertNotSame(User::SUSPENDED_MESSAGE, session('errors')->first('email'));
    }

    public function test_user_suspended_while_signed_in_is_signed_out_on_the_next_request(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['remember_token' => 'old-token'])->save();

        $this->actingAs($user)->get(route('dashboard.profile.edit'))->assertOk();

        $user->update(['status' => User::SUSPENDED]);

        $this->actingAs($user->fresh())->get(route('dashboard.profile.edit'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => User::SUSPENDED_MESSAGE]);
        $this->assertGuest();
        $this->assertNotSame('old-token', $user->fresh()->remember_token);

        // الطلبات الخلفية (استطلاع الإشعارات): 401 بلا تحويل
        $this->actingAs($user->fresh())->getJson(route('dashboard.notifications.poll'))->assertUnauthorized();
    }

    public function test_an_admin_cannot_suspend_their_own_account(): void
    {
        $admin = User::factory()->create();
        foreach (['supervisors.view', 'supervisors.edit'] as $name) {
            $admin->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }
        $role = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'sales-agent', 'guard_name' => 'web']);

        $this->actingAs($admin)->from(route('dashboard.supervisors.index'))->put(route('dashboard.supervisors.update', $admin), [
            'name' => $admin->name, 'email' => $admin->email, 'role' => $role->name, 'status' => User::SUSPENDED,
        ])->assertSessionHasErrors(['status' => 'لا يمكنك إيقاف حسابك.']);

        $this->assertFalse($admin->fresh()->isSuspended());
    }
}
