<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Wallet;
use App\Models\WalletHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WalletController extends Controller
{
    private const SCALE = 8;

    public function topup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:10', 'max:100000'],
        ]);

        $amount = $this->toDecimalString($validated['amount']);
        $user = $request->user();

        $result = DB::transaction(function () use ($user, $amount, $request): array {
            Wallet::firstOrCreate(
                ['user_id' => $user->id],
                ['balance_usdt' => 10000]
            );

            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $balanceBefore = (string) $wallet->balance_usdt;
            $balanceAfter = bcadd($balanceBefore, $amount, self::SCALE);

            $wallet->balance_usdt = $balanceAfter;
            $wallet->save();

            $history = WalletHistory::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'deposit',
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'description' => 'Simulasi top-up saldo USDT',
            ]);

            AuditLog::record(
                $user->id,
                'TOPUP',
                "Top-up saldo sebesar {$amount} USDT (saldo: {$balanceBefore} -> {$balanceAfter} USDT).",
                $request
            );

            return [
                'balance_usdt' => (string) $wallet->fresh()->balance_usdt,
                'wallet' => $wallet->fresh(),
                'history' => $history,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Top-up saldo USDT berhasil',
            'balance_usdt' => $result['balance_usdt'],
            'data' => $result,
        ]);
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
