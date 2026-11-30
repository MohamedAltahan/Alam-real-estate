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
}
