<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Services\CoinGeckoService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TradeController extends Controller
{
    private const SCALE = 8;

    public function __construct(
        private readonly CoinGeckoService $coinGeckoService,
    ) {}

    public function buy(Request $request): JsonResponse
    {
        $context = $this->prepareTradeContext($request);
        if ($context instanceof JsonResponse) {
            return $context;
        }

        $user = $request->user();

        try {
            $result = DB::transaction(function () use ($user, $context, $request): array {
                $wallet = $this->lockOrCreateWallet($user->id);

                if (bccomp((string) $wallet->balance_usdt, $context['margin_usdt'], self::SCALE) < 0) {
                    throw new DomainException('Saldo USDT tidak mencukupi untuk margin transaksi ini.');
                }

                $wallet->balance_usdt = bcsub((string) $wallet->balance_usdt, $context['margin_usdt'], self::SCALE);
                $wallet->save();

                $asset = Asset::where('user_id', $user->id)
                    ->where('coin_symbol', $context['symbol'])
                    ->lockForUpdate()
                    ->first();

                if ($asset) {
                    $oldAmount = (string) $asset->amount;
                    $oldAvgBuyPrice = (string) $asset->average_buy_price;
                    $oldMargin = (string) ($asset->margin_usdt ?? '0.00000000');
                    $oldBorrowed = (string) ($asset->borrowed_usdt ?? '0.00000000');
                    $newTotalAmount = bcadd($oldAmount, $context['amount'], self::SCALE);

                    $oldCost = bcmul($oldAmount, $oldAvgBuyPrice, 16);
                    $newTotalCost = bcadd($oldCost, $context['total_usdt'], 16);
                    $newAvgBuyPrice = bccomp($newTotalAmount, '0', self::SCALE) > 0
                        ? bcdiv($newTotalCost, $newTotalAmount, self::SCALE)
                        : $context['price'];

                    $newMarginUsdt = bcadd($oldMargin, $context['margin_usdt'], self::SCALE);
                    $newBorrowedUsdt = bcadd($oldBorrowed, $context['borrowed_usdt'], self::SCALE);

                    if (bccomp($oldAmount, '0', self::SCALE) <= 0) {
                        $effectiveLeverage = $context['leverage'];
                    } elseif (bccomp($newMarginUsdt, '0', self::SCALE) > 0) {
                        $effectiveLeverage = max(1, (int) round((float) bcdiv($newTotalCost, $newMarginUsdt, 4)));
                    } else {
                        $effectiveLeverage = $context['leverage'];
                    }

                    $asset->coin_name = $context['coin_name'];
                    $asset->amount = $newTotalAmount;
                    $asset->average_buy_price = $newAvgBuyPrice;
                    $asset->leverage = $effectiveLeverage;
                    $asset->margin_usdt = $newMarginUsdt;
                    $asset->borrowed_usdt = $newBorrowedUsdt;
                    $asset->save();
                } else {
                    $asset = Asset::create([
                        'user_id' => $user->id,
                        'coin_symbol' => $context['symbol'],
                        'coin_name' => $context['coin_name'],
                        'amount' => $context['amount'],
                        'average_buy_price' => $context['price'],
                        'leverage' => $context['leverage'],
                        'margin_usdt' => $context['margin_usdt'],
                        'borrowed_usdt' => $context['borrowed_usdt'],
                    ]);
                }

                $transaction = Transaction::create([
                    'user_id' => $user->id,
                    'coin_symbol' => $context['symbol'],
                    'type' => 'buy',
                    'leverage' => $context['leverage'],
                    'amount' => $context['amount'],
                    'price_at_transaction' => $context['price'],
                    'total_usdt' => $context['total_usdt'],
                    'margin_usdt' => $context['margin_usdt'],
                ]);

                $leverageNote = $context['leverage'] > 1
                    ? " [Leverage {$context['leverage']}x, margin: {$context['margin_usdt']} USDT]"
                    : '';

                AuditLog::record(
                    $user->id,
                    'BUY_ASSET',
                    "Membeli {$context['amount']} {$context['symbol']} @ {$context['price']} USDT (total: {$context['total_usdt']} USDT){$leverageNote}.",
                    $request
                );

                return [
                    'transaction' => $transaction,
                    'wallet' => $wallet->fresh(),
                    'asset' => $asset->fresh(),
                ];
            });
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Pembelian {$context['amount']} {$context['symbol']} berhasil",
            'data' => $result,
        ], 201);
    }

    public function sell(Request $request): JsonResponse
    {
        $context = $this->prepareTradeContext($request);
        if ($context instanceof JsonResponse) {
            return $context;
        }

        $user = $request->user();

        try {
            $result = DB::transaction(function () use ($user, $context, $request): array {
                $wallet = $this->lockOrCreateWallet($user->id);

                $asset = Asset::where('user_id', $user->id)
                    ->where('coin_symbol', $context['symbol'])
                    ->lockForUpdate()
                    ->first();

                if (!$asset || bccomp((string) $asset->amount, $context['amount'], self::SCALE) < 0) {
                    throw new DomainException("Jumlah aset koin {$context['symbol']} tidak mencukupi.");
                }

                $oldAmount = (string) $asset->amount;
                $oldMargin = (string) ($asset->margin_usdt ?? '0.00000000');
                $oldBorrowed = (string) ($asset->borrowed_usdt ?? '0.00000000');
                $assetLeverage = max(1, (int) ($asset->leverage ?? 1));

                $remainingAmount = bcsub($oldAmount, $context['amount'], self::SCALE);

                if (bccomp($remainingAmount, '0', self::SCALE) <= 0) {
                    $repaidBorrowed = $oldBorrowed;
                    $asset->amount = '0.00000000';
                    $asset->average_buy_price = '0.00000000';
                    $asset->leverage = 1;
                    $asset->margin_usdt = '0.00000000';
                    $asset->borrowed_usdt = '0.00000000';
                } else {
                    $sellRatio = bccomp($oldAmount, '0', self::SCALE) > 0
                        ? bcdiv($context['amount'], $oldAmount, 16)
                        : '0';
                    $repaidBorrowed = bcmul($oldBorrowed, $sellRatio, self::SCALE);
                    $releasedMargin = bcmul($oldMargin, $sellRatio, self::SCALE);

                    $remainingBorrowed = bcsub($oldBorrowed, $repaidBorrowed, self::SCALE);
                    $remainingMargin = bcsub($oldMargin, $releasedMargin, self::SCALE);

                    $asset->amount = $remainingAmount;
                    $asset->borrowed_usdt = bccomp($remainingBorrowed, '0', self::SCALE) > 0 ? $remainingBorrowed : '0.00000000';
                    $asset->margin_usdt = bccomp($remainingMargin, '0', self::SCALE) > 0 ? $remainingMargin : '0.00000000';
                }
                $asset->save();

                $netProceeds = bcsub($context['total_usdt'], $repaidBorrowed, self::SCALE);
                if (bccomp($netProceeds, '0', self::SCALE) < 0) {
                    $netProceeds = '0.00000000';
                }

                $wallet->balance_usdt = bcadd((string) $wallet->balance_usdt, $netProceeds, self::SCALE);
                $wallet->save();

                $transaction = Transaction::create([
                    'user_id' => $user->id,
                    'coin_symbol' => $context['symbol'],
                    'type' => 'sell',
                    'leverage' => $assetLeverage,
                    'amount' => $context['amount'],
                    'price_at_transaction' => $context['price'],
                    'total_usdt' => $context['total_usdt'],
                    'margin_usdt' => $netProceeds,
                ]);

                $leverageNote = $assetLeverage > 1
                    ? " [Leverage {$assetLeverage}x, dana bersih ke wallet: {$netProceeds} USDT]"
                    : '';

                AuditLog::record(
                    $user->id,
                    'SELL_ASSET',
                    "Menjual {$context['amount']} {$context['symbol']} @ {$context['price']} USDT (total: {$context['total_usdt']} USDT){$leverageNote}.",
                    $request
                );

                return [
                    'transaction' => $transaction,
                    'wallet' => $wallet->fresh(),
                    'asset' => $asset->fresh(),
                ];
            });
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Penjualan {$context['amount']} {$context['symbol']} berhasil",
            'data' => $result,
        ], 201);
    }

    /**
     * Validate request input and fetch authoritative market price before opening a DB transaction.
     *
     * @return array{symbol: string, coin_name: string, amount: string, price: string, total_usdt: string, leverage: int, margin_usdt: string, borrowed_usdt: string}|JsonResponse
     */
    private function prepareTradeContext(Request $request): array|JsonResponse
    {
        $validated = $request->validate([
            'coin_id' => ['nullable', 'string', 'max:100'],
            'coin_symbol' => ['required_without:symbol', 'nullable', 'string', 'max:20'],
            'symbol' => ['nullable', 'string', 'max:20'],
            'coin_name' => ['nullable', 'string', 'max:100'],
            'amount' => ['required_without_all:quantity,total_usdt', 'nullable', 'numeric', 'gt:0'],
            'quantity' => ['nullable', 'numeric', 'gt:0'],
            'total_usdt' => ['nullable', 'numeric', 'gt:0'],
            'price' => ['nullable', 'numeric', 'gt:0'],
            'leverage' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $leverage = max(1, (int) ($validated['leverage'] ?? 1));

        $symbol = strtoupper(trim((string) ($validated['coin_symbol'] ?? $validated['symbol'] ?? '')));
        if ($symbol === '') {
            return response()->json([
                'success' => false,
                'message' => 'Simbol koin wajib diisi.',
            ], 422);
        }

        $coin = null;
        $coinGeckoError = null;

        try {
            $coin = $this->coinGeckoService->getCoinBySymbol($symbol);
        } catch (RuntimeException $e) {
            $coinGeckoError = $e;
        }

        if ($coinGeckoError !== null) {
            $fallbackPrice = $validated['price'] ?? null;
            if (is_numeric($fallbackPrice) && bccomp($this->toDecimalString($fallbackPrice), '0', self::SCALE) > 0) {
                $coin = [
                    'symbol' => $symbol,
                    'name' => trim((string) ($validated['coin_name'] ?? $symbol)) ?: $symbol,
                    'current_price' => $fallbackPrice,
                ];
            } else {
                $status = $coinGeckoError->getCode() === 429 ? 429 : 502;

                return response()->json([
                    'success' => false,
                    'message' => $coinGeckoError->getMessage(),
                ], $status);
            }
        }

        if (!$coin) {
            return response()->json([
                'success' => false,
                'message' => "Koin {$symbol} tidak ditemukan di pasar top 10.",
            ], 404);
        }

        $rawPrice = $coin['current_price'] ?? null;
        if (!is_numeric($rawPrice)) {
            return response()->json([
                'success' => false,
                'message' => "Harga pasar untuk {$symbol} tidak tersedia.",
            ], 502);
        }

        $price = $this->toDecimalString($rawPrice);
        if (bccomp($price, '0', self::SCALE) <= 0) {
            return response()->json([
                'success' => false,
                'message' => "Harga pasar untuk {$symbol} tidak valid.",
            ], 502);
        }

        $rawAmount = $validated['amount'] ?? $validated['quantity'] ?? null;
        $rawTotalUsdt = $validated['total_usdt'] ?? null;

        if ($rawAmount !== null) {
            $amount = $this->toDecimalString($rawAmount);
            if (bccomp($amount, '0', self::SCALE) <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jumlah koin harus lebih besar dari 0.00000000.',
                ], 422);
            }

            $totalUsdt = bcmul($amount, $price, self::SCALE);
        } else {
            $requestedTotal = $this->toDecimalString($rawTotalUsdt);
            if (bccomp($requestedTotal, '0', self::SCALE) <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Total nilai USDT harus lebih besar dari 0.00000000.',
                ], 422);
            }

            $amount = bcdiv($requestedTotal, $price, self::SCALE);
            if (bccomp($amount, '0', self::SCALE) <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Nominal USDT terlalu kecil untuk membeli koin pada harga saat ini.',
                ], 422);
            }

            // Recompute exact total_usdt from truncated 8-decimal coin amount so ledger (amount * price == total_usdt) stays exact
            $totalUsdt = bcmul($amount, $price, self::SCALE);
        }

        if (bccomp($totalUsdt, '0', self::SCALE) <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Total nilai transaksi terlalu kecil.',
            ], 422);
        }

        $marginUsdt = $leverage > 1
            ? bcdiv($totalUsdt, (string) $leverage, self::SCALE)
            : $totalUsdt;
        if (bccomp($marginUsdt, '0', self::SCALE) <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Margin transaksi terlalu kecil.',
            ], 422);
        }

        $borrowedUsdt = bcsub($totalUsdt, $marginUsdt, self::SCALE);
        $coinName = trim((string) ($coin['name'] ?? $validated['coin_name'] ?? $symbol));

        return [
            'symbol' => $symbol,
            'coin_name' => $coinName !== '' ? $coinName : $symbol,
            'amount' => $amount,
            'price' => $price,
            'total_usdt' => $totalUsdt,
            'leverage' => $leverage,
            'margin_usdt' => $marginUsdt,
            'borrowed_usdt' => $borrowedUsdt,
        ];
    }

    private function lockOrCreateWallet(int $userId): Wallet
    {
        Wallet::firstOrCreate(
            ['user_id' => $userId],
            ['balance_usdt' => 10000]
        );

        return Wallet::where('user_id', $userId)->lockForUpdate()->firstOrFail();
    }

    private function toDecimalString(int|float|string $value): string
    {
        $raw = trim((string) $value);

        if (stripos($raw, 'e') !== false) {
            return number_format((float) $raw, self::SCALE, '.', '');
        }

        return bcadd($raw, '0', self::SCALE);
    }
}
