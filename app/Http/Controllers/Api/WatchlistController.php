<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WatchlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $watchlists = $request->user()
            ->watchlists()
            ->latest('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $watchlists,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'coin_symbol' => ['required_without:symbol', 'nullable', 'string', 'max:20'],
            'symbol' => ['nullable', 'string', 'max:20'],
            'coin_id' => ['nullable', 'string', 'max:100'],
            'coin_name' => ['nullable', 'string', 'max:100'],
        ]);

        $symbol = strtoupper(trim((string) ($validated['coin_symbol'] ?? $validated['symbol'] ?? '')));

        if ($symbol === '') {
            return response()->json([
                'success' => false,
                'message' => 'Simbol koin wajib diisi.',
            ], 422);
        }

        $user = $request->user();

        $existing = $user->watchlists()
            ->where('coin_symbol', $symbol)
            ->first();

        if ($existing) {
            $existing->delete();

            return response()->json([
                'success' => true,
                'action' => 'removed',
                'in_watchlist' => false,
                'message' => "{$symbol} dihapus dari Watchlist.",
                'data' => [
                    'coin_symbol' => $symbol,
                ],
            ]);
        }

        $watchlist = $user->watchlists()->create([
            'coin_symbol' => $symbol,
        ]);

        return response()->json([
            'success' => true,
            'action' => 'added',
            'in_watchlist' => true,
            'message' => "{$symbol} ditambahkan ke Watchlist!",
            'data' => $watchlist,
        ], 201);
    }

    public function destroy(Request $request, string $coin_symbol): JsonResponse
    {
        $user = $request->user();
        $param = trim($coin_symbol);

        $query = $user->watchlists();

        if (ctype_digit($param)) {
            $item = (clone $query)->where('id', (int) $param)->first()
                ?? (clone $query)->where('coin_symbol', strtoupper($param))->first();
        } else {
            $item = $query->where('coin_symbol', strtoupper($param))->first();
        }

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Koin tidak ditemukan di Watchlist.',
            ], 404);
        }

        $symbol = $item->coin_symbol;
        $item->delete();

        return response()->json([
            'success' => true,
            'message' => "{$symbol} dihapus dari Watchlist.",
            'data' => [
                'coin_symbol' => $symbol,
            ],
        ]);
    }
}
