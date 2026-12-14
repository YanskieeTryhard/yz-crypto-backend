<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RbacAndAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private function fakeBtcMarket(float $price = 50000.0): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response([
                [
                    'id' => 'bitcoin',
                    'symbol' => 'btc',
                    'name' => 'Bitcoin',
                    'image' => 'https://example.com/btc.png',
                    'current_price' => $price,
                    'market_cap' => 1000000000000,
                    'market_cap_rank' => 1,
                    'total_volume' => 30000000000,
                    'high_24h' => $price + 500,
                    'low_24h' => $price - 500,
                    'price_change_24h' => 100,
                    'price_change_percentage_24h' => 0.2,
                    'last_updated' => '2026-12-09T14:00:00.000Z',
                ],
            ], 200),
        ]);
    }

    public function test_admin_endpoints_require_authentication_and_admin_role(): void
    {
        $this->getJson('/api/admin/dashboard')->assertUnauthorized();
        $this->getJson('/api/admin/audit-logs')->assertUnauthorized();

        // Even if someone attempts to send role=admin during registration, it is forced to trader
        $registerRes = $this->postJson('/api/register', [
            'name' => 'Trader Biasa',
            'email' => 'trader@example.com',
            'password' => 'secret123',
            'role' => 'admin',
        ])->assertCreated();

        $this->assertSame('trader', $registerRes->json('user.role'));

        $trader = User::where('email', 'trader@example.com')->firstOrFail();
        Sanctum::actingAs($trader);

        $this->getJson('/api/admin/dashboard')
            ->assertForbidden()
            ->assertJson(['success' => false]);

        $this->getJson('/api/admin/audit-logs')
            ->assertForbidden()
            ->assertJson(['success' => false]);
    }

    public function test_admin_seeder_creates_default_admin_and_can_access_dashboard_and_audit_logs(): void
    {
        $this->seed(AdminSeeder::class);
        $this->fakeBtcMarket(50000.0);

        // 1. Trader registers, logs in, tops up, buys, sells, exports PDF
        $this->postJson('/api/register', [
            'name' => 'Trader One',
            'email' => 'trader1@example.com',
            'password' => 'secret123',
        ])->assertCreated();

        $traderLogin = $this->postJson('/api/login', [
            'email' => 'trader1@example.com',
            'password' => 'secret123',
        ])->assertOk();

        $traderToken = $traderLogin->json('token');

        $this->withToken($traderToken)
            ->postJson('/api/wallet/topup', ['amount' => 1000])
            ->assertOk();

        // Buy 0.1 BTC @ 50,000 = 5,000 USDT
        $this->withToken($traderToken)
            ->postJson('/api/trade/buy', ['coin_symbol' => 'BTC', 'amount' => '0.1'])
            ->assertCreated();

        // Sell 0.04 BTC @ 50,000 = 2,000 USDT
        $this->withToken($traderToken)
            ->postJson('/api/trade/sell', ['coin_symbol' => 'BTC', 'amount' => '0.04'])
            ->assertCreated();

        $this->withToken($traderToken)
            ->get('/api/transactions/export-pdf')
            ->assertOk();

        // 2. Default Admin logs in
        $adminLogin = $this->postJson('/api/login', [
            'email' => 'admin@yzcrypto.com',
            'password' => 'password123',
        ])->assertOk()
            ->assertJsonPath('user.role', 'admin');

        $adminToken = $adminLogin->json('token');

        // Clear cached RequestGuard user in the shared PHPUnit app container when switching Bearer tokens
        $this->app['auth']->forgetGuards();

        // 3. Admin Dashboard returns total_users, volume, users with balances, and all transactions
        // Total volume = 5000 + 2000 = 7000.00000000
        // Trader remaining USDT = 10000 + 1000 - 5000 + 2000 = 8000.00000000
        $dashboard = $this->withToken($adminToken)
            ->getJson('/api/admin/dashboard');

        $dashboard->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'total_users' => 2,
                    'total_traders' => 1,
                    'total_transactions' => 2,
                    'total_volume_usdt' => '7000.00000000',
                    'total_transaction_volume_usdt' => '7000.00000000',
                ],
            ])
            ->assertJsonCount(2, 'data.users')
            ->assertJsonCount(2, 'data.transactions');

        $users = collect($dashboard->json('data.users'));
        $traderRow = $users->firstWhere('email', 'trader1@example.com');
        $this->assertNotNull($traderRow);
        $this->assertSame('8000.00000000', $traderRow['balance_usdt']);
        $this->assertSame(1, $traderRow['assets_count']);
        $this->assertSame(2, $traderRow['transactions_count']);

        // Transactions ordered newest first (sell id=2 before buy id=1) with user relation
        $this->assertSame('sell', $dashboard->json('data.transactions.0.type'));
        $this->assertSame('trader1@example.com', $dashboard->json('data.transactions.0.user.email'));

        // Dedicated /api/admin/users endpoint used by frontend admin.js
        $this->withToken($adminToken)
            ->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 4. Admin Audit Logs contains REGISTER, LOGIN, TOPUP, BUY_ASSET, SELL_ASSET, EXPORT_PDF, LOGIN (admin)
        $auditRes = $this->withToken($adminToken)
            ->getJson('/api/admin/audit-logs');

        $auditRes->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonCount(7, 'data')
            ->assertJsonPath('data.0.action', 'LOGIN')
            ->assertJsonPath('data.0.user.email', 'admin@yzcrypto.com');

        $actions = collect($auditRes->json('data'))->pluck('action')->all();
        foreach (['REGISTER', 'LOGIN', 'TOPUP', 'BUY_ASSET', 'SELL_ASSET', 'EXPORT_PDF'] as $expectedAction) {
            $this->assertContains($expectedAction, $actions);
        }

        // Filter audit logs by action
        $this->withToken($adminToken)
            ->getJson('/api/admin/audit-logs?action=BUY_ASSET')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action', 'BUY_ASSET');
    }
}
