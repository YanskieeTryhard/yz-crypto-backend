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

    public function test_market_chart_endpoint_returns_ohlc_candles_for_week_month_year_and_ytd(): void
    {
        $nowMs = now('UTC')->getTimestamp() * 1000;
        $prevYearMs = now('UTC')->startOfYear()->subDays(5)->getTimestamp() * 1000;

        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response([
                [
                    'id' => 'bitcoin',
                    'symbol' => 'btc',
                    'name' => 'Bitcoin',
                    'image' => 'https://example.com/btc.png',
                    'current_price' => 50000,
                    'market_cap' => 1000000000000,
                    'market_cap_rank' => 1,
                    'total_volume' => 30000000000,
                    'high_24h' => 51000,
                    'low_24h' => 49000,
                    'price_change_24h' => 500,
                    'price_change_percentage_24h' => 1.0,
                    'last_updated' => '2026-12-16T00:00:00.000Z',
                ],
            ], 200),
            'api.coingecko.com/api/v3/coins/bitcoin/ohlc*' => Http::response([
                [$prevYearMs, 40000, 41000, 39500, 40500],
                [$nowMs - 7200000, 49000, 49800, 48800, 49500],
                [$nowMs - 3600000, 49500, 50200, 49400, 50000],
            ], 200),
        ]);

        $this->getJson('/api/market/bitcoin')
            ->assertOk()
            ->assertJsonPath('data.symbol', 'BTC');

        foreach (['1w', '1m', '1y'] as $range) {
            $this->getJson("/api/market/bitcoin/chart?range={$range}")
                ->assertOk()
                ->assertJson([
                    'success' => true,
                    'coin_id' => 'bitcoin',
                    'range' => $range,
                    'source' => 'coingecko',
                ])
                ->assertJsonCount(3, 'candles');
        }

        // YTD filters out candles from the previous year
        $this->getJson('/api/market/bitcoin/chart?range=ytd')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'coin_id' => 'bitcoin',
                'range' => 'ytd',
                'source' => 'coingecko',
            ])
            ->assertJsonCount(2, 'candles');
    }

    public function test_market_chart_falls_back_gracefully_when_coingecko_ohlc_rate_limits(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response([
                [
                    'id' => 'ethereum',
                    'symbol' => 'eth',
                    'name' => 'Ethereum',
                    'image' => 'https://example.com/eth.png',
                    'current_price' => 3000,
                    'market_cap' => 350000000000,
                    'market_cap_rank' => 2,
                    'total_volume' => 15000000000,
                    'high_24h' => 3100,
                    'low_24h' => 2900,
                    'price_change_24h' => 50,
                    'price_change_percentage_24h' => 1.7,
                    'last_updated' => '2026-12-16T00:00:00.000Z',
                ],
            ], 200),
            'api.coingecko.com/api/v3/coins/ethereum/ohlc*' => Http::response(['status' => ['error_code' => 429]], 429),
        ]);

        $res = $this->getJson('/api/market/ethereum/chart?range=1m')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'coin_id' => 'ethereum',
                'range' => '1m',
                'source' => 'simulated_fallback',
            ]);

        $this->assertGreaterThanOrEqual(10, count($res->json('candles')));
    }

    public function test_market_chart_supports_realtime_1min_and_5min_candles(): void
    {
        $nowMs = now('UTC')->getTimestamp() * 1000;

        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response([
                [
                    'id' => 'bitcoin',
                    'symbol' => 'btc',
                    'name' => 'Bitcoin',
                    'image' => 'https://example.com/btc.png',
                    'current_price' => 46000,
                    'market_cap' => 1000000000000,
                    'market_cap_rank' => 1,
                    'total_volume' => 30000000000,
                    'high_24h' => 46500,
                    'low_24h' => 45500,
                    'price_change_24h' => 200,
                    'price_change_percentage_24h' => 0.45,
                    'last_updated' => '2026-12-16T00:00:00.000Z',
                ],
            ], 200),
            'api.binance.com/api/v3/klines*' => Http::response([
                [$nowMs - 120000, '45900.0', '45980.0', '45880.0', '45950.0', '10.5'],
                [$nowMs - 60000, '45950.0', '46020.0', '45940.0', '46000.0', '12.1'],
            ], 200),
        ]);

        foreach (['1min', '5min'] as $range) {
            $this->getJson("/api/market/bitcoin/chart?range={$range}")
                ->assertOk()
                ->assertJson([
                    'success' => true,
                    'coin_id' => 'bitcoin',
                    'range' => $range,
                    'source' => 'binance',
                ])
                ->assertJsonCount(2, 'candles');
        }
    }
}
