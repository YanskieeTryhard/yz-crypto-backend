<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WatchlistApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_watchlist_endpoints_require_sanctum_authentication(): void
    {
        $this->getJson('/api/watchlist')->assertUnauthorized();
        $this->postJson('/api/watchlist', ['coin_symbol' => 'BTC'])->assertUnauthorized();
        $this->deleteJson('/api/watchlist/BTC')->assertUnauthorized();
    }

    public function test_user_can_add_list_and_toggle_remove_watchlist_with_frontend_payload(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherUser->watchlists()->create(['coin_symbol' => 'SOL']);

        Sanctum::actingAs($user);

        // Add via full frontend payload
        $addResponse = $this->postJson('/api/watchlist', [
            'coin_id' => 'bitcoin',
            'coin_symbol' => 'btc',
            'symbol' => 'BTC',
            'coin_name' => 'Bitcoin',
            'name' => 'Bitcoin',
        ]);

        $addResponse->assertCreated()
            ->assertJson([
                'success' => true,
                'action' => 'added',
                'in_watchlist' => true,
                'data' => [
                    'user_id' => $user->id,
                    'coin_symbol' => 'BTC',
                ],
            ]);

        // List returns only authenticated user's watchlist
        $this->getJson('/api/watchlist')
            ->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.coin_symbol', 'BTC');

        // Calling POST again with same coin_symbol toggles (removes) it
        $toggleResponse = $this->postJson('/api/watchlist', [
            'coin_symbol' => 'BTC',
        ]);

        $toggleResponse->assertOk()
            ->assertJson([
                'success' => true,
                'action' => 'removed',
                'in_watchlist' => false,
                'data' => [
                    'coin_symbol' => 'BTC',
                ],
            ]);

        $this->assertDatabaseMissing('watchlists', [
            'user_id' => $user->id,
            'coin_symbol' => 'BTC',
        ]);
        $this->assertDatabaseHas('watchlists', [
            'user_id' => $otherUser->id,
            'coin_symbol' => 'SOL',
        ]);
    }

    public function test_user_can_delete_watchlist_by_coin_symbol_or_id_and_cannot_delete_other_users_item(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $btc = $user->watchlists()->create(['coin_symbol' => 'BTC']);
        $eth = $user->watchlists()->create(['coin_symbol' => 'ETH']);
        $otherItem = $otherUser->watchlists()->create(['coin_symbol' => 'DOGE']);

        Sanctum::actingAs($user);

        // Delete by coin_symbol (case-insensitive)
        $this->deleteJson('/api/watchlist/btc')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'coin_symbol' => 'BTC',
                ],
            ]);

        $this->assertDatabaseMissing('watchlists', ['id' => $btc->id]);

        // Delete by watchlist id (matching market.js DELETE /api/watchlist/{id})
        $this->deleteJson("/api/watchlist/{$eth->id}")
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'coin_symbol' => 'ETH',
                ],
            ]);

        $this->assertDatabaseMissing('watchlists', ['id' => $eth->id]);

        // Cannot delete another user's watchlist entry
        $this->deleteJson("/api/watchlist/{$otherItem->id}")->assertNotFound();
        $this->deleteJson('/api/watchlist/DOGE')->assertNotFound();
        $this->assertDatabaseHas('watchlists', ['id' => $otherItem->id]);
    }

    public function test_watchlist_store_validates_coin_symbol(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/watchlist', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['coin_symbol']);
    }
}
