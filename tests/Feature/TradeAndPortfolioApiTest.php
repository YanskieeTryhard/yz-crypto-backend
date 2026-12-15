<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeAndPortfolioApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function buildMarketPayload(float $btcPrice = 50000.0, float $ethPrice = 2500.0): array
    {
        return [
            [
                'id' => 'bitcoin',
                'symbol' => 'btc',
                'name' => 'Bitcoin',
                'image' => 'https://example.com/btc.png',
                'current_price' => $btcPrice,
                'market_cap' => 1000000000000,
                'market_cap_rank' => 1,
                'total_volume' => 30000000000,
                'high_24h' => $btcPrice + 500,
                'low_24h' => $btcPrice - 500,
                'price_change_24h' => 100,
                'price_change_percentage_24h' => 0.2,
                'last_updated' => '2026-11-30T14:00:00.000Z',
            ],
            [
                'id' => 'ethereum',
                'symbol' => 'eth',
                'name' => 'Ethereum',
                'image' => 'https://example.com/eth.png',
                'current_price' => $ethPrice,
                'market_cap' => 300000000000,
                'market_cap_rank' => 2,
                'total_volume' => 15000000000,
                'high_24h' => $ethPrice + 50,
                'low_24h' => $ethPrice - 50,
                'price_change_24h' => 20,
                'price_change_percentage_24h' => 0.8,
                'last_updated' => '2026-11-30T14:00:00.000Z',
            ],
        ];
    }

    private function fakeMarketPrices(float $btcPrice = 50000.0, float $ethPrice = 2500.0): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response(
                $this->buildMarketPayload($btcPrice, $ethPrice),
                200
            ),
        ]);
    }

    private function createUserWithWallet(string $balanceUsdt = '10000.00000000'): User
    {
        $user = User::factory()->create();
        $user->wallet()->create([
            'balance_usdt' => $balanceUsdt,
        ]);

        return $user;
    }

    public function test_trade_and_portfolio_endpoints_require_sanctum_authentication(): void
    {
        $this->postJson('/api/trade/buy', ['coin_symbol' => 'BTC', 'amount' => 0.01])->assertUnauthorized();
        $this->postJson('/api/trade/sell', ['coin_symbol' => 'BTC', 'amount' => 0.01])->assertUnauthorized();
        $this->getJson('/api/portfolio')->assertUnauthorized();
    }

    public function test_user_can_buy_coin_multiple_times_updating_wallet_assets_and_transactions(): void
    {
        $this->fakeMarketPrices(btcPrice: 50000.0);
        $user = $this->createUserWithWallet();
        Sanctum::actingAs($user);

        // First buy: 0.05 BTC * 50,000 = 2,500 USDT
        $firstBuy = $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'btc',
            'amount' => '0.05',
        ]);

        $firstBuy->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'transaction' => [
                        'coin_symbol' => 'BTC',
                        'type' => 'buy',
                        'amount' => '0.05000000',
                        'price_at_transaction' => '50000.00000000',
                        'total_usdt' => '2500.00000000',
                    ],
                    'wallet' => [
                        'balance_usdt' => '7500.00000000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'coin_name' => 'Bitcoin',
                        'amount' => '0.05000000',
                    ],
                ],
            ]);

        // Second buy: 0.025 BTC * 50,000 = 1,250 USDT
        $secondBuy = $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'amount' => '0.025',
        ]);

        $secondBuy->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'wallet' => [
                        'balance_usdt' => '6250.00000000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'amount' => '0.07500000',
                    ],
                ],
            ]);

        $this->assertDatabaseCount('assets', 1);
        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_buy_fails_when_usdt_balance_is_insufficient(): void
    {
        $this->fakeMarketPrices(btcPrice: 50000.0);
        $user = $this->createUserWithWallet('10000.00000000');
        Sanctum::actingAs($user);

        // 1 BTC = 50,000 USDT > 10,000 USDT
        $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'amount' => 1,
        ])->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'balance_usdt' => 10000,
        ]);
        $this->assertDatabaseCount('assets', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_user_can_sell_owned_coin_and_update_wallet_assets_and_transactions(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::sequence()
                ->push($this->buildMarketPayload(btcPrice: 50000.0), 200)
                ->push($this->buildMarketPayload(btcPrice: 60000.0), 200),
        ]);

        $user = $this->createUserWithWallet('10000.00000000');
        Sanctum::actingAs($user);

        // Buy 0.1 BTC for 5,000 USDT -> wallet = 5,000 USDT
        $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'amount' => '0.1',
        ])->assertCreated();

        // Advance past 60s cache TTL so updated market price (60,000 USDT) is fetched
        $this->travel(61)->seconds();

        $sellResponse = $this->postJson('/api/trade/sell', [
            'coin_symbol' => 'BTC',
            'amount' => '0.04',
        ]);

        $sellResponse->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'transaction' => [
                        'coin_symbol' => 'BTC',
                        'type' => 'sell',
                        'amount' => '0.04000000',
                        'price_at_transaction' => '60000.00000000',
                        'total_usdt' => '2400.00000000',
                    ],
                    'wallet' => [
                        'balance_usdt' => '7400.00000000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'amount' => '0.06000000',
                    ],
                ],
            ]);

        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_sell_fails_when_coin_asset_is_insufficient(): void
    {
        $this->fakeMarketPrices(btcPrice: 50000.0);
        $user = $this->createUserWithWallet('10000.00000000');
        $user->assets()->create([
            'coin_symbol' => 'BTC',
            'coin_name' => 'Bitcoin',
            'amount' => '0.01000000',
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/trade/sell', [
            'coin_symbol' => 'BTC',
            'amount' => '0.05',
        ])->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'balance_usdt' => 10000,
        ]);
        $this->assertDatabaseHas('assets', [
            'user_id' => $user->id,
            'coin_symbol' => 'BTC',
            'amount' => 0.01,
        ]);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_portfolio_returns_assets_valuation_and_transaction_history(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::sequence()
                ->push($this->buildMarketPayload(btcPrice: 50000.0, ethPrice: 2500.0), 200)
                ->push($this->buildMarketPayload(btcPrice: 55000.0, ethPrice: 3000.0), 200),
        ]);

        $user = $this->createUserWithWallet('10000.00000000');
        Sanctum::actingAs($user);

        // Buy 0.1 BTC (5,000 USDT) and 1 ETH (2,500 USDT) -> 2,500 USDT left
        $this->postJson('/api/trade/buy', ['coin_symbol' => 'BTC', 'amount' => '0.1'])->assertCreated();
        $this->postJson('/api/trade/buy', ['coin_symbol' => 'ETH', 'amount' => '1'])->assertCreated();

        // Advance past 60s cache TTL so portfolio values reflect BTC -> 55,000, ETH -> 3,000
        // Assets value = 0.1*55000 (5500) + 1*3000 (3000) = 8500
        // Total portfolio = 2500 + 8500 = 11000
        $this->travel(61)->seconds();

        $response = $this->getJson('/api/portfolio');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'balance_usdt' => '2500.00000000',
                'data' => [
                    'balance_usdt' => '2500.00000000',
                    'wallet' => [
                        'balance_usdt' => '2500.00000000',
                    ],
                    'summary' => [
                        'balance_usdt' => '2500.00000000',
                        'total_assets_value_usdt' => '8500.00000000',
                        'total_portfolio_value_usdt' => '11000.00000000',
                        'total_coin_types' => 2,
                    ],
                ],
            ])
            ->assertJsonCount(2, 'data.assets')
            ->assertJsonCount(2, 'data.transactions')
            ->assertJsonPath('data.transactions.0.coin_symbol', 'ETH')
            ->assertJsonPath('data.transactions.1.coin_symbol', 'BTC');
    }

    public function test_portfolio_automatically_creates_wallet_for_legacy_user_without_wallet(): void
    {
        $this->fakeMarketPrices(btcPrice: 50000.0);
        $legacyUser = User::factory()->create(['name' => 'Ryan']);
        Sanctum::actingAs($legacyUser);

        $this->assertDatabaseCount('wallets', 0);

        $response = $this->getJson('/api/portfolio');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'balance_usdt' => '10000.00000000',
                'data' => [
                    'balance_usdt' => '10000.00000000',
                    'wallet' => [
                        'user_id' => $legacyUser->id,
                        'balance_usdt' => '10000.00000000',
                    ],
                    'summary' => [
                        'balance_usdt' => '10000.00000000',
                        'total_assets_value_usdt' => '0.00000000',
                        'total_portfolio_value_usdt' => '10000.00000000',
                        'total_coin_types' => 0,
                    ],
                ],
            ]);

        $this->assertDatabaseHas('wallets', [
            'user_id' => $legacyUser->id,
            'balance_usdt' => 10000,
        ]);
    }

    public function test_buy_and_sell_automatically_create_wallet_for_legacy_user(): void
    {
        $this->fakeMarketPrices(btcPrice: 50000.0);
        $legacyUser = User::factory()->create(['name' => 'Ryan']);
        Sanctum::actingAs($legacyUser);

        $this->assertDatabaseCount('wallets', 0);

        // Buy 0.05 BTC = 2,500 USDT from auto-created 10,000 USDT wallet -> 7,500 USDT
        $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'amount' => '0.05',
        ])->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'wallet' => [
                        'balance_usdt' => '7500.00000000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'amount' => '0.05000000',
                    ],
                ],
            ]);

        $this->assertDatabaseHas('wallets', [
            'user_id' => $legacyUser->id,
            'balance_usdt' => 7500,
        ]);
    }

    public function test_buy_and_sell_accept_full_frontend_payload_and_use_authoritative_market_price(): void
    {
        $this->fakeMarketPrices(btcPrice: 50000.0);
        $user = $this->createUserWithWallet('10000.00000000');
        Sanctum::actingAs($user);

        // Full payload sent by frontend (plus attempt to pass spoofed price=1)
        $buyResponse = $this->postJson('/api/trade/buy', [
            'coin_id' => 'bitcoin',
            'coin_symbol' => 'BTC',
            'symbol' => 'BTC',
            'coin_name' => 'Bitcoin',
            'amount' => 0.05,
            'quantity' => 0.05,
            'total_usdt' => 2500,
            'price' => 1,
        ]);

        $buyResponse->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'transaction' => [
                        'coin_symbol' => 'BTC',
                        'type' => 'buy',
                        'amount' => '0.05000000',
                        'price_at_transaction' => '50000.00000000',
                        'total_usdt' => '2500.00000000',
                    ],
                    'wallet' => [
                        'balance_usdt' => '7500.00000000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'coin_name' => 'Bitcoin',
                        'amount' => '0.05000000',
                    ],
                ],
            ]);

        $sellResponse = $this->postJson('/api/trade/sell', [
            'coin_id' => 'bitcoin',
            'coin_symbol' => 'BTC',
            'symbol' => 'BTC',
            'coin_name' => 'Bitcoin',
            'amount' => 0.02,
            'quantity' => 0.02,
            'total_usdt' => 1000,
            'price' => 50000,
        ]);

        $sellResponse->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'transaction' => [
                        'coin_symbol' => 'BTC',
                        'type' => 'sell',
                        'amount' => '0.02000000',
                        'price_at_transaction' => '50000.00000000',
                        'total_usdt' => '1000.00000000',
                    ],
                    'wallet' => [
                        'balance_usdt' => '8500.00000000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'amount' => '0.03000000',
                    ],
                ],
            ]);
    }

    public function test_buy_using_total_usdt_computes_exact_8_decimal_coin_amount_and_deduction(): void
    {
        $this->fakeMarketPrices(btcPrice: 95000.0);
        $user = $this->createUserWithWallet('10000.00000000');
        Sanctum::actingAs($user);

        // 100 / 95000 = 0.00105263 (truncated 8 decimals) -> 0.00105263 * 95000 = 99.99985000
        $response = $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'coin_name' => 'Bitcoin',
            'total_usdt' => 100,
            'price' => 95000,
        ]);

        $response->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'transaction' => [
                        'coin_symbol' => 'BTC',
                        'type' => 'buy',
                        'amount' => '0.00105263',
                        'price_at_transaction' => '95000.00000000',
                        'total_usdt' => '99.99985000',
                    ],
                    'wallet' => [
                        'balance_usdt' => '9900.00015000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'amount' => '0.00105263',
                        'average_buy_price' => '95000.00000000',
                    ],
                ],
            ]);
    }

    public function test_weighted_average_buy_price_and_portfolio_unrealized_pnl_are_calculated_accurately(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::sequence()
                ->push($this->buildMarketPayload(btcPrice: 50000.0, ethPrice: 2500.0), 200)
                ->push($this->buildMarketPayload(btcPrice: 60000.0, ethPrice: 2500.0), 200)
                ->push($this->buildMarketPayload(btcPrice: 66000.0, ethPrice: 2000.0), 200),
        ]);

        $user = $this->createUserWithWallet('20000.00000000');
        Sanctum::actingAs($user);

        // Buy #1: 0.1 BTC @ 50,000 = 5,000 USDT -> avg = 50,000
        $this->postJson('/api/trade/buy', ['coin_symbol' => 'BTC', 'amount' => '0.1'])
            ->assertCreated()
            ->assertJsonPath('data.asset.average_buy_price', '50000.00000000');

        // Advance past 60s cache TTL for new prices
        $this->travel(61)->seconds();

        // Buy #2: 0.1 BTC @ 60,000 = 6,000 USDT -> weighted avg = (5000 + 6000) / 0.2 = 55,000
        $this->postJson('/api/trade/buy', ['coin_symbol' => 'BTC', 'amount' => '0.1'])
            ->assertCreated()
            ->assertJsonPath('data.asset.amount', '0.20000000')
            ->assertJsonPath('data.asset.average_buy_price', '55000.00000000');

        // Buy ETH: 1 ETH @ 2,500 = 2,500 USDT (remaining balance = 6,500)
        $this->postJson('/api/trade/buy', ['coin_symbol' => 'ETH', 'amount' => '1'])
            ->assertCreated()
            ->assertJsonPath('data.asset.average_buy_price', '2500.00000000');

        // Advance past 60s cache TTL: BTC -> 66,000 (+20%), ETH -> 2,000 (-20%)
        $this->travel(61)->seconds();

        $portfolio = $this->getJson('/api/portfolio');

        $portfolio->assertOk()
            ->assertJson([
                'success' => true,
                'balance_usdt' => '6500.00000000',
                'data' => [
                    'balance_usdt' => '6500.00000000',
                    'total_portfolio_value' => '21700.00000000',
                    'total_invested' => '13500.00000000',
                    'total_pnl_usdt' => '1700.00000000',
                    'total_pnl_percentage' => '12.59',
                    'summary' => [
                        'balance_usdt' => '6500.00000000',
                        'total_portfolio_value' => '21700.00000000',
                        'total_invested' => '13500.00000000',
                        'total_pnl_usdt' => '1700.00000000',
                        'total_pnl_percentage' => '12.59',
                    ],
                    'assets' => [
                        [
                            'coin_symbol' => 'BTC',
                            'amount' => '0.20000000',
                            'average_buy_price' => '55000.00000000',
                            'current_price' => '66000.00000000',
                            'total_invested' => '11000.00000000',
                            'current_value' => '13200.00000000',
                            'pnl_usdt' => '2200.00000000',
                            'pnl_percentage' => '20.00',
                        ],
                        [
                            'coin_symbol' => 'ETH',
                            'amount' => '1.00000000',
                            'average_buy_price' => '2500.00000000',
                            'current_price' => '2000.00000000',
                            'total_invested' => '2500.00000000',
                            'current_value' => '2000.00000000',
                            'pnl_usdt' => '-500.00000000',
                            'pnl_percentage' => '-20.00',
                        ],
                    ],
                ],
            ]);
    }

    public function test_buy_uses_stale_cache_when_coingecko_rate_limits_after_previous_fetch(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::sequence()
                ->push($this->buildMarketPayload(btcPrice: 50000.0), 200)
                ->push(['status' => ['error_code' => 429]], 429),
        ]);

        // Populate cache via /api/market
        $this->getJson('/api/market')->assertOk();

        // Expire the 60s primary cache while stale backup remains valid
        $this->travel(61)->seconds();

        $user = $this->createUserWithWallet('10000.00000000');
        Sanctum::actingAs($user);

        $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'amount' => '0.02',
        ])->assertCreated()
            ->assertJsonPath('data.transaction.price_at_transaction', '50000.00000000')
            ->assertJsonPath('data.wallet.balance_usdt', '9000.00000000');
    }

    public function test_buy_and_sell_fall_back_to_request_price_when_coingecko_is_rate_limited_on_cold_cache(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response(['status' => ['error_code' => 429]], 429),
        ]);

        $user = $this->createUserWithWallet('10000.00000000');
        Sanctum::actingAs($user);

        $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'coin_name' => 'Bitcoin',
            'amount' => '0.02',
            'price' => 45000,
        ])->assertCreated()
            ->assertJsonPath('data.transaction.price_at_transaction', '45000.00000000')
            ->assertJsonPath('data.wallet.balance_usdt', '9100.00000000');

        $this->postJson('/api/trade/sell', [
            'coin_symbol' => 'BTC',
            'coin_name' => 'Bitcoin',
            'amount' => '0.01',
            'price' => 46000,
        ])->assertCreated()
            ->assertJsonPath('data.transaction.price_at_transaction', '46000.00000000')
            ->assertJsonPath('data.wallet.balance_usdt', '9560.00000000');
    }

    public function test_user_can_trade_with_leverage_and_portfolio_computes_net_equity(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::sequence()
                ->push($this->buildMarketPayload(btcPrice: 50000.0), 200)
                ->push($this->buildMarketPayload(btcPrice: 55000.0), 200),
        ]);

        $user = $this->createUserWithWallet('1000.00000000');
        Sanctum::actingAs($user);

        // Buy 0.05 BTC @ 50,000 = 2,500 USDT position with 5x leverage -> margin = 500 USDT, borrowed = 2,000 USDT
        $this->postJson('/api/trade/buy', [
            'coin_symbol' => 'BTC',
            'amount' => '0.05',
            'leverage' => 5,
        ])->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'transaction' => [
                        'coin_symbol' => 'BTC',
                        'type' => 'buy',
                        'leverage' => 5,
                        'total_usdt' => '2500.00000000',
                        'margin_usdt' => '500.00000000',
                    ],
                    'wallet' => [
                        'balance_usdt' => '500.00000000',
                    ],
                    'asset' => [
                        'coin_symbol' => 'BTC',
                        'leverage' => 5,
                        'margin_usdt' => '500.00000000',
                        'borrowed_usdt' => '2000.00000000',
                    ],
                ],
            ]);

        // Advance cache so BTC becomes 55,000 (+10%): position = 2,750, borrowed = 2,000, equity = 750 (+250 profit)
        $this->travel(61)->seconds();

        $this->getJson('/api/portfolio')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'balance_usdt' => '500.00000000',
                    'total_portfolio_value' => '1250.00000000',
                    'assets' => [
                        [
                            'coin_symbol' => 'BTC',
                            'leverage' => 5,
                            'margin_usdt' => '500.00000000',
                            'borrowed_usdt' => '2000.00000000',
                            'current_value' => '2750.00000000',
                            'equity_usdt' => '750.00000000',
                            'pnl_usdt' => '250.00000000',
                            'roe_percentage' => '50.00',
                        ],
                    ],
                ],
            ]);

        // Sell all 0.05 BTC @ 55,000 -> 2,750 proceeds - 2,000 repaid debt = 750 net returned -> wallet = 1,250
        $this->postJson('/api/trade/sell', [
            'coin_symbol' => 'BTC',
            'amount' => '0.05',
        ])->assertCreated()
            ->assertJson([
                'success' => true,
                'data' => [
                    'transaction' => [
                        'type' => 'sell',
                        'leverage' => 5,
                        'total_usdt' => '2750.00000000',
                        'margin_usdt' => '750.00000000',
                    ],
                    'wallet' => [
                        'balance_usdt' => '1250.00000000',
                    ],
                ],
            ]);
    }
}
