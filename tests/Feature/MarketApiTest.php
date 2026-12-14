<?php

namespace Tests\Feature;

use App\Services\CoinGeckoService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_market_endpoint_fetches_top_10_coins_and_caches_for_60_seconds(): void
    {
        $fakeCoins = collect(range(1, 10))->map(fn (int $rank) => [
            'id' => "coin-{$rank}",
            'symbol' => "c{$rank}",
            'name' => "Coin {$rank}",
            'image' => "https://example.com/c{$rank}.png",
            'current_price' => 1000 / $rank,
            'market_cap' => 1000000000 / $rank,
            'market_cap_rank' => $rank,
            'total_volume' => 50000000 / $rank,
            'high_24h' => 1100 / $rank,
            'low_24h' => 900 / $rank,
            'price_change_24h' => 25.5,
            'price_change_percentage_24h' => 2.55,
            'last_updated' => '2026-11-30T14:00:00.000Z',
        ])->all();

        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response($fakeCoins, 200),
        ]);

        // First call: hits CoinGecko API and stores in cache
        $firstResponse = $this->getJson('/api/market');

        $firstResponse->assertOk()
            ->assertJson([
                'success' => true,
                'source' => 'coingecko',
                'currency' => 'usd',
                'cached' => false,
                'cache_ttl_seconds' => 60,
            ])
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.symbol', 'C1')
            ->assertJsonPath('data.0.market_cap_rank', 1);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/api/v3/coins/markets')
                && $request['vs_currency'] === 'usd'
                && $request['order'] === 'market_cap_desc'
                && (int) $request['per_page'] === 10
                && (int) $request['page'] === 1;
        });

        // Second call within 60 seconds: served from cache without calling CoinGecko API
        $secondResponse = $this->getJson('/api/market');

        $secondResponse->assertOk()
            ->assertJson([
                'success' => true,
                'cached' => true,
            ])
            ->assertJsonCount(10, 'data');

        Http::assertSentCount(1);

        // After 61 seconds: cache expires and calls CoinGecko API again
        $this->travel(61)->seconds();

        $thirdResponse = $this->getJson('/api/market');

        $thirdResponse->assertOk()
            ->assertJson([
                'success' => true,
                'cached' => false,
            ]);

        Http::assertSentCount(2);
    }

    public function test_market_endpoint_returns_error_when_coingecko_rate_limits_and_does_not_cache_failure(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response(['status' => ['error_code' => 429]], 429),
        ]);

        $this->getJson('/api/market')
            ->assertStatus(429)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertFalse(Cache::has(CoinGeckoService::CACHE_KEY));
    }
}
