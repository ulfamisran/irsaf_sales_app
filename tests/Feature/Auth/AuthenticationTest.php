<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\UserPublicIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_login_from_unregistered_ip_is_rejected_with_a_message(): void
    {
        $user = User::factory()->create();
        $user->publicIps()->delete();
        $user->publicIps()->create(['ip_address' => '8.8.8.8']);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1'])->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertGuest();
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email');

        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1'])
            ->followingRedirects()
            ->post('/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertSee('Login ditolak. Perangkat/IP ini tidak terdaftar. IP publik saat ini: 1.1.1.1', false);
    }

    public function test_login_from_registered_ip_is_allowed(): void
    {
        $user = User::factory()->create();
        $user->publicIps()->delete();
        $user->publicIps()->create(['ip_address' => '8.8.8.8']);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_login_from_any_ip_is_allowed_when_user_is_unrestricted(): void
    {
        $user = User::factory()->create();
        $user->publicIps()->delete();
        $user->publicIps()->create(['ip_address' => UserPublicIp::ANY]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1'])->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}
