<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CoinGeckoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class MarketController extends Controller
{
    public function __construct(
        private readonly CoinGeckoService $coinGeckoService,
    ) {}

    public function index(): JsonResponse
    {
        $fromCache = Cache::has(CoinGeckoService::CACHE_KEY);

        try {
            $markets = $this->coinGeckoService->getTopTenCoins();

            return response()->json([
                'success' => true,
                'source' => 'coingecko',
                'currency' => 'usd',
                'cached' => $fromCache,
                'cache_ttl_seconds' => CoinGeckoService::CACHE_TTL_SECONDS,
                'data' => $markets,
            ]);
        } catch (RuntimeException $e) {
            $status = $e->getCode() === 429 ? 429 : 502;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    public function show(string $coinId): JsonResponse
    {
        try {
            $coin = $this->coinGeckoService->getCoinByIdOrSymbol($coinId);

            if (!$coin) {
                return response()->json([
                    'success' => false,
                    'message' => "Aset kripto '{$coinId}' tidak ditemukan.",
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $coin,
            ]);
        } catch (RuntimeException $e) {
            $status = $e->getCode() === 429 ? 429 : 502;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    public function chart(Request $request, string $coinId): JsonResponse
    {
        $validated = $request->validate([
            'range' => ['nullable', 'string', 'in:1min,5min,1minute,5minutes,24h,1d,7d,1w,week,30d,1m,month,365d,1y,year,years,ytd'],
        ]);

        $range = (string) ($validated['range'] ?? '1w');

        try {
            $payload = $this->coinGeckoService->getCoinOhlc($coinId, $range);

            return response()->json([
                'success' => true,
                'coin_id' => $payload['coin_id'],
                'range' => $payload['range'],
                'source' => $payload['source'],
                'candles' => $payload['candles'],
            ]);
        } catch (RuntimeException $e) {
            $code = (int) $e->getCode();
            $status = in_array($code, [404, 422, 429], true) ? $code : 502;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $status);
        }
    }
}
