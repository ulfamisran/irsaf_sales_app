<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\DeviceCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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
        $response->assertRedirect(route('device-registration.create'));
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

    public function test_login_from_an_unregistered_browser_is_rejected_with_a_message(): void
    {
        $user = User::factory()->create();
        app(DeviceCredentialService::class)->registerApproved(
            $user,
            Request::create('/', 'GET'),
            'Laptop operasional'
        );

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertGuest();
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email');

        $this->get('/login')
            ->assertSee('Perangkat ini belum terdaftar untuk akun ini.', false)
            ->assertSee('Ajukan registrasi perangkat kedua', false);
    }

    public function test_login_from_the_registered_browser_is_allowed(): void
    {
        $user = User::factory()->create();
        $cookie = app(DeviceCredentialService::class)->registerApproved(
            $user,
            Request::create('/', 'GET'),
            'Laptop operasional'
        );

        $response = $this->withCookie($cookie->getName(), $cookie->getValue())->post('/login', [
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
