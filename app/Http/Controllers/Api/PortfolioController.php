<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Services\CoinGeckoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PortfolioController extends Controller
{
    private const SCALE = 8;

    public function __construct(
        private readonly CoinGeckoService $coinGeckoService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $wallet = Wallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance_usdt' => 10000]
        )->fresh();

        $balanceUsdt = (string) $wallet->balance_usdt;

        $assets = $user->assets()
            ->where('amount', '>', 0)
            ->orderBy('coin_symbol')
            ->get();

        $marketPrices = $this->getMarketPricesMap();
        $totalAssetsValueUsdt = '0.00000000';
        $totalInvested = '0.00000000';
        $totalInvestedWithPrice = '0.00000000';
        $totalPnlUsdt = '0.00000000';

        $formattedAssets = $assets->map(function ($asset) use (
            $marketPrices,
            &$totalAssetsValueUsdt,
            &$totalInvested,
            &$totalInvestedWithPrice,
            &$totalPnlUsdt
        ): array {
            $symbol = strtoupper((string) $asset->coin_symbol);
            $amount = (string) $asset->amount;
            $averageBuyPrice = (string) $asset->average_buy_price;
            $assetTotalInvested = bcmul($amount, $averageBuyPrice, self::SCALE);
            $totalInvested = bcadd($totalInvested, $assetTotalInvested, self::SCALE);

            $currentPrice = $marketPrices[$symbol] ?? null;
            $currentValue = null;
            $pnlUsdt = null;
            $pnlPercentage = null;

            if ($currentPrice !== null) {
                $currentValue = bcmul($amount, $currentPrice, self::SCALE);
                $totalAssetsValueUsdt = bcadd($totalAssetsValueUsdt, $currentValue, self::SCALE);

                $pnlUsdt = bcsub($currentValue, $assetTotalInvested, self::SCALE);
                $totalPnlUsdt = bcadd($totalPnlUsdt, $pnlUsdt, self::SCALE);
                $totalInvestedWithPrice = bcadd($totalInvestedWithPrice, $assetTotalInvested, self::SCALE);

                if (bccomp($averageBuyPrice, '0', self::SCALE) > 0) {
                    $priceDiff = bcsub($currentPrice, $averageBuyPrice, 16);
                    $pnlPercentage = bcdiv(bcmul($priceDiff, '100', 16), $averageBuyPrice, 2);
                } else {
                    $pnlPercentage = '0.00';
                }
            }

            return [
                'id' => $asset->id,
                'coin_symbol' => $symbol,
                'coin_name' => $asset->coin_name,
                'amount' => $amount,
                'average_buy_price' => $averageBuyPrice,
                'average_price' => $averageBuyPrice,
                'current_price' => $currentPrice,
                'current_price_usdt' => $currentPrice,
                'total_invested' => $assetTotalInvested,
                'current_value' => $currentValue,
                'estimated_value_usdt' => $currentValue,
                'pnl_usdt' => $pnlUsdt,
                'pnl_percentage' => $pnlPercentage,
                'updated_at' => $asset->updated_at,
            ];
        })->values();

        $totalPortfolioValueUsdt = bcadd($balanceUsdt, $totalAssetsValueUsdt, self::SCALE);
        $totalPnlPercentage = bccomp($totalInvestedWithPrice, '0', self::SCALE) > 0
            ? bcdiv(bcmul($totalPnlUsdt, '100', 16), $totalInvestedWithPrice, 2)
            : '0.00';

        $transactions = $user->transactions()
            ->latest('id')
            ->get();

        $summary = [
            'balance_usdt' => $balanceUsdt,
            'total_assets_value_usdt' => $totalAssetsValueUsdt,
            'total_portfolio_value' => $totalPortfolioValueUsdt,
            'total_portfolio_value_usdt' => $totalPortfolioValueUsdt,
            'total_invested' => $totalInvested,
            'total_pnl_usdt' => $totalPnlUsdt,
            'total_pnl_percentage' => $totalPnlPercentage,
            'total_coin_types' => $formattedAssets->count(),
        ];

        return response()->json([
            'success' => true,
            'balance_usdt' => $balanceUsdt,
            'data' => [
                'balance_usdt' => $balanceUsdt,
                'wallet' => $wallet,
                'total_portfolio_value' => $totalPortfolioValueUsdt,
                'total_invested' => $totalInvested,
                'total_pnl_usdt' => $totalPnlUsdt,
                'total_pnl_percentage' => $totalPnlPercentage,
                'summary' => $summary,
                'assets' => $formattedAssets,
                'transactions' => $transactions,
            ],
        ]);
    }

    /**
     * Build a map of symbol => formatted decimal price string without failing the portfolio endpoint if market API is down.
     *
     * @return array<string, string>
     */
    private function getMarketPricesMap(): array
    {
        try {
            $coins = $this->coinGeckoService->getTopTenCoins();
        } catch (RuntimeException) {
            return [];
        }

        $prices = [];
        foreach ($coins as $coin) {
            $symbol = $coin['symbol'] ?? null;
            $price = $coin['current_price'] ?? null;

            if ($symbol && is_numeric($price)) {
                $raw = trim((string) $price);
                $prices[$symbol] = stripos($raw, 'e') !== false
                    ? number_format((float) $raw, self::SCALE, '.', '')
                    : bcadd($raw, '0', self::SCALE);
            }
        }

        return $prices;
    }
}
