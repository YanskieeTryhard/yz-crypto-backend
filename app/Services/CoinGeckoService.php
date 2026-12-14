<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CoinGeckoService
{
    public const CACHE_KEY = 'coingecko_top_10_markets';
    public const CACHE_TTL_SECONDS = 60;

    private const BASE_URL = 'https://api.coingecko.com/api/v3';

    /**
     * Fetch top 10 cryptocurrencies by market cap from CoinGecko,
     * cached for 60 seconds to prevent hitting public API rate limits.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws RuntimeException
     */
    public function getTopTenCoins(): array
    {
        return Cache::remember(
            self::CACHE_KEY,
            now()->addSeconds(self::CACHE_TTL_SECONDS),
            fn (): array => $this->fetchTopTenFromApi(),
        );
    }

    /**
     * Find a coin from the cached top 10 market list by its symbol (case-insensitive).
     *
     * @return array<string, mixed>|null
     *
     * @throws RuntimeException
     */
    public function getCoinBySymbol(string $symbol): ?array
    {
        $normalizedSymbol = strtoupper(trim($symbol));

        foreach ($this->getTopTenCoins() as $coin) {
            if (($coin['symbol'] ?? null) === $normalizedSymbol) {
                return $coin;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchTopTenFromApi(): array
    {
        try {
            $response = Http::baseUrl(self::BASE_URL)
                ->acceptJson()
                ->withHeaders([
                    'User-Agent' => config('app.name', 'Laravel').'-PaperTrading/1.0',
                ])
                // Use the system/PHP default CA bundle so Linux production never depends on a Windows cacert.pem path.
                ->withOptions([
                    'verify' => true,
                ])
                ->timeout(10)
                ->get('/coins/markets', [
                    'vs_currency' => 'usd',
                    'order' => 'market_cap_desc',
                    'per_page' => 10,
                    'page' => 1,
                    'sparkline' => 'false',
                    'price_change_percentage' => '24h',
                ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Gagal terhubung ke CoinGecko API: '.$e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'CoinGecko API mengembalikan error (HTTP '.$response->status().')',
                $response->status()
            );
        }

        $coins = $response->json();

        if (!is_array($coins)) {
            throw new RuntimeException('Format respons CoinGecko API tidak valid.');
        }

        return array_map(static fn (array $coin): array => [
            'id' => $coin['id'] ?? null,
            'symbol' => isset($coin['symbol']) ? strtoupper((string) $coin['symbol']) : null,
            'name' => $coin['name'] ?? null,
            'image' => $coin['image'] ?? null,
            'current_price' => $coin['current_price'] ?? null,
            'market_cap' => $coin['market_cap'] ?? null,
            'market_cap_rank' => $coin['market_cap_rank'] ?? null,
            'total_volume' => $coin['total_volume'] ?? null,
            'high_24h' => $coin['high_24h'] ?? null,
            'low_24h' => $coin['low_24h'] ?? null,
            'price_change_24h' => $coin['price_change_24h'] ?? null,
            'price_change_percentage_24h' => $coin['price_change_percentage_24h'] ?? null,
            'last_updated' => $coin['last_updated'] ?? null,
        ], $coins);
    }
}
