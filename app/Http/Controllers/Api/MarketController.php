<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CoinGeckoService;
use Illuminate\Http\JsonResponse;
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
}
