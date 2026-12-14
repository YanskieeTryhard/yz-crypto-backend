<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class AdminController extends Controller
{
    private const SCALE = 8;

    public function dashboard(): JsonResponse
    {
        $users = $this->fetchUsersWithPortfolioMeta();

        $transactions = Transaction::with('user:id,name,email,role')
            ->latest()
            ->latest('id')
            ->get();

        $totalTransactions = Transaction::count();
        $rawVolume = Transaction::whereIn('type', ['buy', 'sell'])->sum('total_usdt') ?? 0;
        $totalVolumeUsdt = $this->toDecimalString($rawVolume);

        return response()->json([
            'success' => true,
            'data' => [
                'total_users' => $users->count(),
                'total_traders' => $users->where('role', 'trader')->count(),
                'total_transactions' => $totalTransactions,
                'total_volume_usdt' => $totalVolumeUsdt,
                'total_transaction_volume_usdt' => $totalVolumeUsdt,
                'users' => $users->values(),
                'transactions' => $transactions,
            ],
        ]);
    }

    public function users(): JsonResponse
    {
        $users = $this->fetchUsersWithPortfolioMeta();

        return response()->json([
            'success' => true,
            'data' => $users->values(),
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['nullable', 'string', 'max:50'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'order' => ['nullable', 'string', 'in:asc,desc'],
        ]);

        $order = strtolower((string) ($validated['order'] ?? 'desc'));

        $query = AuditLog::with('user:id,name,email,role');

        if ($order === 'asc') {
            $query->oldest()->oldest('id');
        } else {
            $query->latest()->latest('id');
        }

        if (!empty($validated['action'])) {
            $query->where('action', strtoupper(trim($validated['action'])));
        }

        if (!empty($validated['user_id'])) {
            $query->where('user_id', (int) $validated['user_id']);
        }

        return response()->json([
            'success' => true,
            'data' => $query->get(),
        ]);
    }

    /**
     * Fetch all users with wallet balance and active owned crypto asset count in real time.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function fetchUsersWithPortfolioMeta(): Collection
    {
        return User::with('wallet')
            ->withCount([
                'assets as assets_count' => fn ($query) => $query->where('amount', '>', 0),
                'transactions',
            ])
            ->orderBy('id')
            ->get()
            ->map(function (User $user): array {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'balance_usdt' => $user->wallet ? (string) $user->wallet->balance_usdt : '0.00000000',
                    'wallet' => $user->wallet,
                    'assets_count' => (int) $user->assets_count,
                    'transactions_count' => (int) $user->transactions_count,
                    'created_at' => $user->created_at,
                ];
            });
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
