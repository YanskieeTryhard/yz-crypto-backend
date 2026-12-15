<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionPdfExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_pdf_requires_sanctum_authentication(): void
    {
        $this->getJson('/api/transactions/export-pdf')->assertUnauthorized();
    }

    public function test_export_pdf_returns_downloadable_pdf_with_cors_headers(): void
    {
        $user = User::factory()->create([
            'name' => 'Ryan Trader',
            'email' => 'ryan@example.com',
        ]);
        $wallet = $user->wallet()->create([
            'balance_usdt' => '7500.00000000',
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'coin_symbol' => 'BTC',
            'type' => 'buy',
            'amount' => '0.05000000',
            'price_at_transaction' => '50000.00000000',
            'total_usdt' => '2500.00000000',
        ]);

        WalletHistory::create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'deposit',
            'amount' => '500.00000000',
            'balance_before' => '7000.00000000',
            'balance_after' => '7500.00000000',
            'description' => 'Simulasi top-up saldo USDT',
        ]);

        Sanctum::actingAs($user);

        $response = $this->withHeaders([
            'Origin' => 'http://localhost:8001',
        ])->get('/api/transactions/export-pdf');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:8001')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $contentDisposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('inline', $contentDisposition);
        $this->assertStringContainsString('Laporan_Transaksi_YZ_Cryptocurrency.pdf', $contentDisposition);

        $exposedHeaders = (string) $response->headers->get('Access-Control-Expose-Headers');
        $this->assertStringContainsString('Content-Disposition', $exposedHeaders);

        $content = $response->getContent();
        $this->assertNotEmpty($content);
        $this->assertStringStartsWith('%PDF-', $content);

        // Explicit download mode still works
        $downloadRes = $this->get('/api/transactions/export-pdf?mode=download');
        $downloadRes->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $downloadDisposition = (string) $downloadRes->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment', $downloadDisposition);
        $this->assertStringContainsString('Laporan_Transaksi_YZ_Cryptocurrency.pdf', $downloadDisposition);
    }

    public function test_export_pdf_supports_type_and_date_filters_and_renders_blade_content(): void
    {
        $user = User::factory()->create([
            'name' => 'Ryan Filter',
            'email' => 'filter@example.com',
        ]);
        $wallet = $user->wallet()->create([
            'balance_usdt' => '9000.00000000',
        ]);

        $oldBuy = Transaction::create([
            'user_id' => $user->id,
            'coin_symbol' => 'BTC',
            'type' => 'buy',
            'amount' => '0.02000000',
            'price_at_transaction' => '50000.00000000',
            'total_usdt' => '1000.00000000',
        ]);
        $oldBuy->forceFill([
            'created_at' => Carbon::parse('2026-11-01 10:00:00'),
            'updated_at' => Carbon::parse('2026-11-01 10:00:00'),
        ])->saveQuietly();

        $recentSell = Transaction::create([
            'user_id' => $user->id,
            'coin_symbol' => 'ETH',
            'type' => 'sell',
            'amount' => '1.00000000',
            'price_at_transaction' => '3000.00000000',
            'total_usdt' => '3000.00000000',
        ]);
        $recentSell->forceFill([
            'created_at' => Carbon::parse('2026-11-25 14:30:00'),
            'updated_at' => Carbon::parse('2026-11-25 14:30:00'),
        ])->saveQuietly();

        $recentDeposit = WalletHistory::create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'deposit',
            'amount' => '1000.00000000',
            'balance_before' => '8000.00000000',
            'balance_after' => '9000.00000000',
            'description' => 'Top-up',
        ]);
        $recentDeposit->forceFill([
            'created_at' => Carbon::parse('2026-11-26 09:00:00'),
            'updated_at' => Carbon::parse('2026-11-26 09:00:00'),
        ])->saveQuietly();

        Sanctum::actingAs($user);

        foreach (['all', 'buy', 'sell', 'deposit'] as $type) {
            $res = $this->get("/api/transactions/export-pdf?type={$type}&start_date=2026-11-20&end_date=2026-11-30");
            $res->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $res->getContent());
        }

        // Verify Blade template directly renders identity, balance, and table columns
        $html = view('pdf.transactions', [
            'appName' => 'YZ Cryptocurrency',
            'user' => $user,
            'balanceUsdt' => '9000.00000000',
            'printedAt' => '30 Nov 2026 23:50:00',
            'filterType' => 'all',
            'startDate' => '2026-11-01',
            'endDate' => '2026-11-30',
            'rows' => [
                [
                    'date_time' => '25 Nov 2026 14:30:00',
                    'coin_symbol' => 'ETH',
                    'raw_type' => 'sell',
                    'amount' => '1.00000000',
                    'unit_price' => '3000.00000000',
                    'total_usdt' => '3000.00000000',
                ],
            ],
            'totals' => [
                'buy_usdt' => '0.00000000',
                'sell_usdt' => '3000.00000000',
                'deposit_usdt' => '0.00000000',
            ],
        ])->render();

        $this->assertStringContainsString('YZ Cryptocurrency', $html);
        $this->assertStringContainsString('Ryan Filter', $html);
        $this->assertStringContainsString('filter@example.com', $html);
        $this->assertStringContainsString('9000.00000000 USDT', $html);
        $this->assertStringContainsString('Jual', $html);
        $this->assertStringContainsString('ETH', $html);
    }

    public function test_preview_pdf_streams_inline_without_forcing_download(): void
    {
        $user = User::factory()->create([
            'name' => 'Ryan Preview',
            'email' => 'preview@example.com',
        ]);
        $user->wallet()->create(['balance_usdt' => '10000.00000000']);

        Transaction::create([
            'user_id' => $user->id,
            'coin_symbol' => 'BTC',
            'type' => 'buy',
            'amount' => '0.10000000',
            'price_at_transaction' => '50000.00000000',
            'total_usdt' => '5000.00000000',
        ]);

        Sanctum::actingAs($user);

        foreach ([
            '/api/transactions/preview-pdf',
            '/api/transactions/export-pdf?mode=inline',
            '/api/transactions/export-pdf?preview=1',
        ] as $endpoint) {
            $response = $this->withHeaders([
                'Origin' => 'http://localhost:8001',
            ])->get($endpoint);

            $response->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:8001');

            $disposition = (string) $response->headers->get('Content-Disposition');
            $this->assertStringContainsString('inline', $disposition);
            $this->assertStringContainsString('Laporan_Transaksi_YZ_Cryptocurrency.pdf', $disposition);
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
    }

    public function test_export_pdf_validates_type_and_date_range(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/transactions/export-pdf?type=invalid')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type']);

        $this->getJson('/api/transactions/export-pdf?start_date=2026-11-20&end_date=2026-11-10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['end_date']);
    }

    public function test_user_can_export_single_transaction_receipt_pdf(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance_usdt' => '9000.00000000']);

        $tx = Transaction::create([
            'user_id' => $user->id,
            'coin_symbol' => 'BTC',
            'type' => 'buy',
            'leverage' => 5,
            'amount' => '0.10000000',
            'price_at_transaction' => '50000.00000000',
            'total_usdt' => '5000.00000000',
            'margin_usdt' => '1000.00000000',
        ]);

        Sanctum::actingAs($user);

        $response = $this->get('/api/transactions/export-pdf?transaction_id='.$tx->id);
        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString("Bukti_Transaksi_{$tx->id}_YZ_Cryptocurrency.pdf", (string) $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }
}
