<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletTopupApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_topup_requires_sanctum_authentication(): void
    {
        $this->postJson('/api/wallet/topup', ['amount' => 100])->assertUnauthorized();
    }

    public function test_topup_validates_minimum_and_maximum_amount(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance_usdt' => '10000.00000000']);
        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/topup', ['amount' => 9.99])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->postJson('/api/wallet/topup', ['amount' => 100000.01])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->postJson('/api/wallet/topup', ['amount' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);
    }

    public function test_user_can_topup_usdt_balance_and_record_wallet_history(): void
    {
        $user = User::factory()->create();
        $wallet = $user->wallet()->create(['balance_usdt' => '10000.00000000']);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/wallet/topup', [
            'amount' => '500.25',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Top-up saldo USDT berhasil',
                'balance_usdt' => '10500.25000000',
                'data' => [
                    'balance_usdt' => '10500.25000000',
                    'wallet' => [
                        'id' => $wallet->id,
                        'user_id' => $user->id,
                        'balance_usdt' => '10500.25000000',
                    ],
                    'history' => [
                        'user_id' => $user->id,
                        'wallet_id' => $wallet->id,
                        'type' => 'deposit',
                        'amount' => '500.25000000',
                        'balance_before' => '10000.00000000',
                        'balance_after' => '10500.25000000',
                    ],
                ],
            ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_usdt' => 10500.25,
        ]);

        $this->assertDatabaseHas('wallet_histories', [
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'deposit',
            'amount' => 500.25,
            'balance_before' => 10000,
            'balance_after' => 10500.25,
        ]);
    }

    public function test_topup_automatically_creates_wallet_for_legacy_user(): void
    {
        $legacyUser = User::factory()->create(['name' => 'Ryan']);
        Sanctum::actingAs($legacyUser);

        $this->assertDatabaseCount('wallets', 0);

        $response = $this->postJson('/api/wallet/topup', [
            'amount' => 1000,
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'balance_usdt' => '11000.00000000',
                'data' => [
                    'balance_usdt' => '11000.00000000',
                    'history' => [
                        'type' => 'deposit',
                        'amount' => '1000.00000000',
                        'balance_before' => '10000.00000000',
                        'balance_after' => '11000.00000000',
                    ],
                ],
            ]);

        $this->assertDatabaseHas('wallets', [
            'user_id' => $legacyUser->id,
            'balance_usdt' => 11000,
        ]);
    }
}
