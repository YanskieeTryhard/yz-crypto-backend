<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_and_automatically_receives_wallet_with_10000_usdt(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Trader One',
            'email' => 'trader1@example.com',
            'password' => 'secret123',
        ]);

        $response->assertCreated()
            ->assertJson([
                'success' => true,
                'message' => 'Registrasi berhasil',
                'user' => [
                    'name' => 'Trader One',
                    'email' => 'trader1@example.com',
                    'wallet' => [
                        'balance_usdt' => '10000.00000000',
                    ],
                ],
            ])
            ->assertJsonStructure([
                'success',
                'message',
                'token',
                'user' => ['id', 'name', 'email', 'wallet' => ['id', 'user_id', 'balance_usdt']],
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'trader1@example.com',
        ]);

        $user = User::where('email', 'trader1@example.com')->firstOrFail();

        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'balance_usdt' => 10000,
        ]);
    }

    public function test_user_can_login_and_access_profile_and_logout(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Trader Two',
            'email' => 'trader2@example.com',
            'password' => 'secret123',
        ])->assertCreated();

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'trader2@example.com',
            'password' => 'secret123',
        ]);

        $loginResponse->assertOk()
            ->assertJson([
                'success' => true,
                'user' => [
                    'email' => 'trader2@example.com',
                    'wallet' => [
                        'balance_usdt' => '10000.00000000',
                    ],
                ],
            ])
            ->assertJsonStructure(['token']);

        $token = $loginResponse->json('token');

        $this->withToken($token)
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'user' => [
                    'email' => 'trader2@example.com',
                    'wallet' => [
                        'balance_usdt' => '10000.00000000',
                    ],
                ],
            ]);

        $this->withToken($token)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Logout berhasil',
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 1); // only register token remains, login token deleted
    }

    public function test_login_fails_with_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'trader3@example.com',
            'password' => 'secret123',
        ]);

        $this->postJson('/api/login', [
            'email' => 'trader3@example.com',
            'password' => 'wrong-password',
        ])->assertUnauthorized()
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_unauthenticated_user_cannot_access_profile_or_logout(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();
        $this->postJson('/api/logout')->assertUnauthorized();
    }

    public function test_trader_can_request_and_reset_forgotten_password(): void
    {
        $user = User::factory()->create([
            'email' => 'forgot@example.com',
            'password' => 'oldpass123',
            'role' => 'trader',
        ]);

        $forgotResponse = $this->postJson('/api/forgot-password', [
            'email' => 'forgot@example.com',
        ])->assertOk()
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonStructure(['reset_code']);

        $resetCode = $forgotResponse->json('reset_code');

        $this->postJson('/api/reset-password', [
            'email' => 'forgot@example.com',
            'token' => $resetCode,
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->postJson('/api/login', [
            'email' => 'forgot@example.com',
            'password' => 'oldpass123',
        ])->assertUnauthorized();

        $this->postJson('/api/login', [
            'email' => 'forgot@example.com',
            'password' => 'newpass123',
        ])->assertOk();
    }
}
