<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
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
        Log::spy();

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
            ->assertJsonStructure(['verification_code', 'reset_code']);

        $resetCode = $forgotResponse->json('verification_code');
        $this->assertSame($resetCode, $forgotResponse->json('reset_code'));

        Log::shouldHaveReceived('info')
            ->once()
            ->with("RESET PASSWORD CODE [forgot@example.com] (Role: trader): {$resetCode}");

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

    public function test_admin_forgot_password_logs_code_and_respects_debug_or_simulate_mode(): void
    {
        Log::spy();

        User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'adminold123',
            'role' => 'admin',
        ]);

        // Default APP_DEBUG=false without simulation header hides code in JSON but logs it explicitly
        config(['app.debug' => false]);

        $prodLikeRes = $this->postJson('/api/forgot-password', [
            'email' => 'admin@example.com',
        ])->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonMissingPath('verification_code')
            ->assertJsonMissingPath('reset_code');

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(fn (string $msg): bool => str_starts_with($msg, 'RESET PASSWORD CODE [admin@example.com] (Role: admin): '));

        // With X-Dev-Simulate: true in non-production, verification_code is returned
        $simRes = $this->withHeaders(['X-Dev-Simulate' => 'true'])
            ->postJson('/api/forgot-password', [
                'email' => 'admin@example.com',
            ])->assertOk()
            ->assertJsonStructure(['verification_code', 'reset_code']);

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $simRes->json('verification_code'));

        // With APP_DEBUG=true, verification_code is returned
        config(['app.debug' => true]);

        $debugRes = $this->postJson('/api/forgot-password', [
            'email' => 'admin@example.com',
        ])->assertOk()
            ->assertJsonStructure(['verification_code', 'reset_code']);

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $debugRes->json('verification_code'));
    }

    public function test_admin_reset_password_artisan_command_updates_password_and_allows_login(): void
    {
        $admin = User::factory()->create([
            'email' => 'cli-admin@example.com',
            'password' => 'oldadmin123',
            'role' => 'admin',
        ]);
        $admin->createToken('old-device');

        $this->artisan('admin:reset-password', [
            'email' => 'cli-admin@example.com',
            'new_password' => 'newadmin123',
        ])->assertExitCode(0);

        $this->assertSame(0, $admin->fresh()->tokens()->count());

        $this->postJson('/api/login', [
            'email' => 'cli-admin@example.com',
            'password' => 'newadmin123',
        ])->assertOk();
    }

    public function test_unused_karyawan_endpoint_is_removed(): void
    {
        $this->getJson('/api/karyawan')->assertNotFound();
    }
}
