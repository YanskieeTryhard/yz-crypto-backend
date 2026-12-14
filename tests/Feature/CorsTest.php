<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CorsTest extends TestCase
{
    public function test_cors_allows_frontend_port_8001_origins(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response([], 200),
        ]);

        foreach (['http://localhost:8001', 'http://127.0.0.1:8001'] as $origin) {
            $preflight = $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'Authorization, Content-Type',
            ])->options('/api/trade/buy');

            $preflight->assertStatus(204)
                ->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeader('Access-Control-Allow-Credentials', 'true');

            $response = $this->withHeaders([
                'Origin' => $origin,
            ])->getJson('/api/market');

            $response->assertOk()
                ->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeader('Access-Control-Allow-Credentials', 'true');
        }
    }

    public function test_cors_does_not_allow_unlisted_origin(): void
    {
        Http::fake([
            'api.coingecko.com/api/v3/coins/markets*' => Http::response([], 200),
        ]);

        $response = $this->withHeaders([
            'Origin' => 'http://localhost:9999',
        ])->getJson('/api/market');

        $response->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
