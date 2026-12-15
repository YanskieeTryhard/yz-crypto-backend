<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CoinGeckoService
{
    public const CACHE_KEY = 'coingecko_top_10_markets';
    public const STALE_CACHE_KEY = 'coingecko_top_10_markets_stale';
    public const CACHE_TTL_SECONDS = 60;
    public const STALE_CACHE_TTL_SECONDS = 86400;
    public const OHLC_CACHE_TTL_SECONDS = 300;
    public const OHLC_STALE_TTL_SECONDS = 604800;

    private const BASE_URL = 'https://api.coingecko.com/api/v3';
    private const BINANCE_BASE_URL = 'https://api.binance.com/api/v3';
    public const REALTIME_OHLC_CACHE_TTL_SECONDS = 4;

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
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $coins = $this->fetchTopTenFromApi();
        } catch (RuntimeException $e) {
            $stale = Cache::get(self::STALE_CACHE_KEY);
            if (is_array($stale) && $stale !== []) {
                // Avoid hammering CoinGecko repeatedly during a rate-limit or transient outage window.
                Cache::put(self::CACHE_KEY, $stale, now()->addSeconds(30));

                return $stale;
            }

            throw $e;
        }

        Cache::put(self::CACHE_KEY, $coins, now()->addSeconds(self::CACHE_TTL_SECONDS));
        if ($coins !== []) {
            Cache::put(self::STALE_CACHE_KEY, $coins, now()->addSeconds(self::STALE_CACHE_TTL_SECONDS));
        }

        return $coins;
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
     * Find a coin from the cached top 10 market list by its CoinGecko ID or symbol.
     *
     * @return array<string, mixed>|null
     *
     * @throws RuntimeException
     */
    public function getCoinByIdOrSymbol(string $identifier): ?array
    {
        $trimmed = trim($identifier);
        $lowerId = strtolower($trimmed);
        $upperSymbol = strtoupper($trimmed);

        foreach ($this->getTopTenCoins() as $coin) {
            if (strtolower((string) ($coin['id'] ?? '')) === $lowerId || ($coin['symbol'] ?? null) === $upperSymbol) {
                return $coin;
            }
        }

        return null;
    }

    /**
     * Fetch OHLC candlestick data for a coin and timeframe range (24h, 1w, 1m, 1y, ytd).
     *
     * @return array{coin_id: string, range: string, source: string, candles: array<int, array{time: int, open: float, high: float, low: float, close: float}>}
     *
     * @throws RuntimeException
     */
    public function getCoinOhlc(string $identifier, string $range = '1w'): array
    {
        $normalizedRange = $this->normalizeChartRange($range);
        $coin = null;

        try {
            $coin = $this->getCoinByIdOrSymbol($identifier);
        } catch (RuntimeException) {
            // Fall through using sanitized identifier if top-10 cache is cold and CoinGecko is limited.
        }

        $coinId = $coin['id'] ?? strtolower(preg_replace('/[^a-zA-Z0-9\-]/', '', trim($identifier)) ?: '');
        if ($coinId === '') {
            throw new RuntimeException('ID koin tidak valid.', 422);
        }

        $cacheKey = "coingecko_ohlc_{$coinId}_{$normalizedRange}";
        $staleKey = "{$cacheKey}_stale";
        $isRealtimeRange = in_array($normalizedRange, ['1min', '5min'], true);
        $ttlSeconds = $isRealtimeRange ? self::REALTIME_OHLC_CACHE_TTL_SECONDS : self::OHLC_CACHE_TTL_SECONDS;

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return [
                'coin_id' => $coinId,
                'range' => $normalizedRange,
                'source' => $isRealtimeRange ? 'realtime_cache' : 'coingecko_cache',
                'candles' => $cached,
            ];
        }

        try {
            if ($isRealtimeRange) {
                $symbol = strtoupper((string) ($coin['symbol'] ?? $this->guessSymbolFromCoinId($coinId)));
                $candles = $this->fetchRealtimeCandles($coinId, $symbol, $normalizedRange);
                $source = 'binance';
            } else {
                $candles = $this->fetchOhlcFromApi($coinId, $normalizedRange);
                $source = 'coingecko';
            }

            if ($candles !== []) {
                Cache::put($cacheKey, $candles, now()->addSeconds($ttlSeconds));
                Cache::put($staleKey, $candles, now()->addSeconds(self::OHLC_STALE_TTL_SECONDS));

                return [
                    'coin_id' => $coinId,
                    'range' => $normalizedRange,
                    'source' => $source,
                    'candles' => $candles,
                ];
            }
        } catch (RuntimeException $e) {
            $stale = Cache::get($staleKey);
            if (is_array($stale) && $stale !== []) {
                Cache::put($cacheKey, $stale, now()->addSeconds($isRealtimeRange ? 10 : 60));

                return [
                    'coin_id' => $coinId,
                    'range' => $normalizedRange,
                    'source' => $isRealtimeRange ? 'realtime_stale_cache' : 'coingecko_stale_cache',
                    'candles' => $stale,
                ];
            }

            if ($coin !== null && is_numeric($coin['current_price'] ?? null)) {
                return [
                    'coin_id' => $coinId,
                    'range' => $normalizedRange,
                    'source' => 'simulated_fallback',
                    'candles' => $this->buildFallbackOhlc($coin, $normalizedRange),
                ];
            }

            throw $e;
        }

        if ($coin !== null && is_numeric($coin['current_price'] ?? null)) {
            return [
                'coin_id' => $coinId,
                'range' => $normalizedRange,
                'source' => 'simulated_fallback',
                'candles' => $this->buildFallbackOhlc($coin, $normalizedRange),
            ];
        }

        throw new RuntimeException('Data candlestick tidak tersedia.', 404);
    }

    public function normalizeChartRange(string $range): string
    {
        return match (strtolower(trim($range))) {
            '1min', '1minute', '1m_rt' => '1min',
            '5min', '5minute', '5minutes', '5m' => '5min',
            '24h', '1d', 'day' => '24h',
            '7d', '1w', 'w', 'week' => '1w',
            '30d', '1m', 'm', 'month' => '1m',
            '365d', '1y', 'y', 'year', 'years' => '1y',
            'ytd' => 'ytd',
            default => '1w',
        };
    }

    /**
     * Fetch 1-minute or 5-minute OHLC candles from Binance Spot Klines, falling back to CoinGecko 24h ticks.
     *
     * @return array<int, array{time: int, open: float, high: float, low: float, close: float}>
     */
    private function fetchRealtimeCandles(string $coinId, string $symbol, string $range): array
    {
        $interval = $range === '1min' ? '1m' : '5m';
        $pairSymbol = preg_replace('/[^A-Z0-9]/', '', strtoupper($symbol));

        if ($pairSymbol !== '' && !in_array($pairSymbol, ['USDT', 'USDC'], true)) {
            try {
                $response = Http::baseUrl(self::BINANCE_BASE_URL)
                    ->acceptJson()
                    ->withHeaders([
                        'User-Agent' => config('app.name', 'Laravel').'-PaperTrading/1.0',
                    ])
                    ->withOptions([
                        'verify' => true,
                    ])
                    ->timeout(6)
                    ->get('/klines', [
                        'symbol' => "{$pairSymbol}USDT",
                        'interval' => $interval,
                        'limit' => 90,
                    ]);

                if ($response->successful()) {
                    $raw = $response->json();
                    if (is_array($raw)) {
                        $byTime = [];
                        foreach ($raw as $entry) {
                            if (!is_array($entry) || count($entry) < 5) {
                                continue;
                            }
                            $timeSec = (int) floor(((float) $entry[0]) / 1000);
                            if ($timeSec <= 0) {
                                continue;
                            }
                            $byTime[$timeSec] = [
                                'time' => $timeSec,
                                'open' => (float) $entry[1],
                                'high' => (float) $entry[2],
                                'low' => (float) $entry[3],
                                'close' => (float) $entry[4],
                            ];
                        }
                        ksort($byTime);
                        if ($byTime !== []) {
                            return array_values($byTime);
                        }
                    }
                }
            } catch (ConnectionException) {
                // Fall through to CoinGecko / simulated fallback
            }
        }

        // Secondary fallback for coins without a direct Binance USDT pair (e.g., USDC/USDT/other)
        throw new RuntimeException("Data realtime {$range} untuk {$coinId} belum tersedia di Binance.", 502);
    }

    private function guessSymbolFromCoinId(string $coinId): string
    {
        return match (strtolower($coinId)) {
            'bitcoin' => 'BTC',
            'ethereum' => 'ETH',
            'binancecoin' => 'BNB',
            'solana' => 'SOL',
            'ripple' => 'XRP',
            'tron' => 'TRX',
            'cardano' => 'ADA',
            'dogecoin' => 'DOGE',
            default => strtoupper($coinId),
        };
    }

    /**
     * @return array<int, array{time: int, open: float, high: float, low: float, close: float}>
     */
    private function fetchOhlcFromApi(string $coinId, string $range): array
    {
        $startOfYearTs = now('UTC')->startOfYear()->getTimestamp();
        $daysParam = match ($range) {
            '24h' => 1,
            '1w' => 7,
            '1m' => 30,
            '1y' => 365,
            'ytd' => $this->resolveCoinGeckoBucketForDays(max(1, (int) now('UTC')->startOfYear()->diffInDays(now('UTC')) + 1)),
            default => 7,
        };

        try {
            $response = Http::baseUrl(self::BASE_URL)
                ->acceptJson()
                ->withHeaders([
                    'User-Agent' => config('app.name', 'Laravel').'-PaperTrading/1.0',
                ])
                ->withOptions([
                    'verify' => true,
                ])
                ->timeout(10)
                ->get("/coins/{$coinId}/ohlc", [
                    'vs_currency' => 'usd',
                    'days' => $daysParam,
                ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Gagal terhubung ke CoinGecko OHLC API: '.$e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'CoinGecko OHLC API mengembalikan error (HTTP '.$response->status().')',
                $response->status()
            );
        }

        $raw = $response->json();
        if (!is_array($raw)) {
            throw new RuntimeException('Format respons CoinGecko OHLC API tidak valid.');
        }

        $byTime = [];
        foreach ($raw as $entry) {
            if (!is_array($entry) || count($entry) < 5) {
                continue;
            }
            $timeSec = (int) floor(((float) $entry[0]) / 1000);
            if ($timeSec <= 0) {
                continue;
            }
            if ($range === 'ytd' && $timeSec < $startOfYearTs) {
                continue;
            }
            $byTime[$timeSec] = [
                'time' => $timeSec,
                'open' => (float) $entry[1],
                'high' => (float) $entry[2],
                'low' => (float) $entry[3],
                'close' => (float) $entry[4],
            ];
        }

        ksort($byTime);

        return array_values($byTime);
    }

    private function resolveCoinGeckoBucketForDays(int $days): int
    {
        foreach ([1, 7, 14, 30, 90, 180, 365] as $bucket) {
            if ($days <= $bucket) {
                return $bucket;
            }
        }

        return 365;
    }

    /**
     * Build deterministic fallback OHLC candles when live CoinGecko OHLC is unavailable.
     *
     * @param  array<string, mixed>  $coin
     * @return array<int, array{time: int, open: float, high: float, low: float, close: float}>
     */
    private function buildFallbackOhlc(array $coin, string $range): array
    {
        $current = max(0.000001, (float) ($coin['current_price'] ?? 100));
        $pct24h = is_numeric($coin['price_change_percentage_24h'] ?? null)
            ? ((float) $coin['price_change_percentage_24h']) / 100
            : 0.0;

        $nowSec = now('UTC')->getTimestamp();
        $startOfYearSec = now('UTC')->startOfYear()->getTimestamp();

        [$count, $stepSec, $scale] = match ($range) {
            '1min' => [60, 60, 0.25],
            '5min' => [60, 300, 0.5],
            '24h' => [24, 3600, 1.0],
            '1w' => [42, 4 * 3600, 1.8],
            '1m' => [45, 16 * 3600, 2.8],
            '1y' => [52, 7 * 86400, 4.5],
            'ytd' => [max(10, min(60, (int) ceil(max(1, $nowSec - $startOfYearSec) / 86400))), max(3600, (int) floor(max(3600, $nowSec - $startOfYearSec) / max(10, min(60, (int) ceil(max(1, $nowSec - $startOfYearSec) / 86400))))), 3.6],
            default => [42, 4 * 3600, 1.8],
        };

        $alignedEndSec = in_array($range, ['1min', '5min'], true)
            ? (int) (floor($nowSec / $stepSec) * $stepSec)
            : $nowSec;

        $startPrice = max(0.000001, $current / max(0.25, 1 + ($pct24h * $scale)));
        $symbol = (string) ($coin['symbol'] ?? 'BTC');
        $seed = array_sum(array_map('ord', str_split($symbol ?: 'BTC')));

        $candles = [];
        $prevClose = $startPrice;

        for ($i = 0; $i < $count; $i++) {
            $progress = $count > 1 ? ($i / ($count - 1)) : 1.0;
            $trend = $startPrice + ($current - $startPrice) * $progress;
            $wave = sin(($i + $seed) * 0.7) * 0.018 + cos(($i * 1.4 + $seed) * 0.45) * 0.009;
            $close = ($i === $count - 1) ? $current : max(0.000001, $trend * (1 + $wave * (1 - $progress * 0.4)));
            $open = $prevClose;
            $spread = max(abs($close - $open), $close * 0.006);
            $high = max($open, $close) + $spread * (0.35 + 0.25 * abs(sin($i + $seed)));
            $low = max(0.000001, min($open, $close) - $spread * (0.35 + 0.25 * abs(cos($i + $seed))));
            $time = $alignedEndSec - (($count - 1 - $i) * $stepSec);

            $candles[] = [
                'time' => $time,
                'open' => round($open, 8),
                'high' => round($high, 8),
                'low' => round($low, 8),
                'close' => round($close, 8),
            ];
            $prevClose = $close;
        }

        return $candles;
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
