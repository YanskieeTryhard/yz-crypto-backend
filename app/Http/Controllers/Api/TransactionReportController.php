<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Wallet;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TransactionReportController extends Controller
{
    private const SCALE = 8;

    private const PDF_FILENAME = 'Laporan_Transaksi_YZ_Cryptocurrency.pdf';

    public function exportPdf(Request $request): Response
    {
        $mode = strtolower((string) $request->query('mode', 'inline'));
        $isDownload = $request->boolean('download') || $mode === 'download';
        $txId = $request->query('transaction_id');
        $filename = $txId
            ? "Bukti_Transaksi_{$txId}_YZ_Cryptocurrency.pdf"
            : self::PDF_FILENAME;
        $pdf = $this->buildPdfReport($request, $isDownload ? 'download' : 'inline');

        return $isDownload
            ? $pdf->download($filename)
            : $pdf->stream($filename);
    }

    public function previewPdf(Request $request): Response
    {
        $txId = $request->query('transaction_id');
        $filename = $txId
            ? "Bukti_Transaksi_{$txId}_YZ_Cryptocurrency.pdf"
            : self::PDF_FILENAME;

        return $this->buildPdfReport($request, 'inline')->stream($filename);
    }

    private function buildPdfReport(Request $request, string $outputMode = 'inline'): \Barryvdh\DomPDF\PDF
    {
        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:all,buy,sell,deposit'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'search' => ['nullable', 'string', 'max:50'],
            'transaction_id' => ['nullable', 'integer', 'min:1'],
            'mode' => ['nullable', 'string', 'in:download,inline,preview,stream'],
            'preview' => ['nullable', 'boolean'],
            'download' => ['nullable', 'boolean'],
        ]);

        $filterType = strtolower((string) ($validated['type'] ?? 'all'));
        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;
        $search = strtoupper(trim((string) ($validated['search'] ?? '')));
        $transactionId = isset($validated['transaction_id']) ? (int) $validated['transaction_id'] : null;

        $startAt = $startDate ? Carbon::parse($startDate)->startOfDay() : null;
        $endAt = $endDate ? Carbon::parse($endDate)->endOfDay() : null;

        $user = $request->user();
        $wallet = Wallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance_usdt' => 10000]
        )->fresh();

        $rows = collect();
        $totalBuyUsdt = '0.00000000';
        $totalSellUsdt = '0.00000000';
        $totalDepositUsdt = '0.00000000';

        if ($transactionId !== null || in_array($filterType, ['all', 'buy', 'sell'], true)) {
            $txQuery = $user->transactions()->latest('created_at')->latest('id');

            if ($transactionId !== null) {
                $txQuery->where('id', $transactionId);
            } else {
                if ($filterType !== 'all') {
                    $txQuery->where('type', $filterType);
                }
                if ($search !== '') {
                    $escapedSearch = addcslashes($search, '\\%_');
                    $txQuery->where('coin_symbol', 'like', "%{$escapedSearch}%");
                }
                if ($startAt) {
                    $txQuery->where('created_at', '>=', $startAt);
                }
                if ($endAt) {
                    $txQuery->where('created_at', '<=', $endAt);
                }
            }

            $matchedTxs = $txQuery->get();
            if ($transactionId !== null && $matchedTxs->isEmpty()) {
                abort(404, 'Transaksi tidak ditemukan.');
            }

            foreach ($matchedTxs as $tx) {
                $totalUsdt = (string) $tx->total_usdt;
                $marginUsdt = bccomp((string) ($tx->margin_usdt ?? '0'), '0', self::SCALE) > 0
                    ? (string) $tx->margin_usdt
                    : $totalUsdt;
                $leverage = max(1, (int) ($tx->leverage ?? 1));

                if ($tx->type === 'buy') {
                    $totalBuyUsdt = bcadd($totalBuyUsdt, $totalUsdt, self::SCALE);
                } else {
                    $totalSellUsdt = bcadd($totalSellUsdt, $totalUsdt, self::SCALE);
                }

                $rows->push([
                    'id' => $tx->id,
                    'sort_ts' => $tx->created_at?->getTimestamp() ?? 0,
                    'sort_id' => $tx->id,
                    'date_time' => $tx->created_at?->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d M Y H:i:s') ?? '-',
                    'coin_symbol' => strtoupper((string) $tx->coin_symbol),
                    'raw_type' => $tx->type,
                    'leverage' => $leverage,
                    'amount' => (string) $tx->amount,
                    'unit_price' => (string) $tx->price_at_transaction,
                    'total_usdt' => $totalUsdt,
                    'margin_usdt' => $marginUsdt,
                ]);
            }
        }

        $includeDeposits = $transactionId === null && (
            $search === ''
            || str_contains('USDT', $search)
            || str_contains('DEPOSIT', $search)
        );

        if (in_array($filterType, ['all', 'deposit'], true) && $includeDeposits) {
            $historyQuery = $user->walletHistories()
                ->where('type', 'deposit')
                ->latest('created_at')
                ->latest('id');

            if ($startAt) {
                $historyQuery->where('created_at', '>=', $startAt);
            }
            if ($endAt) {
                $historyQuery->where('created_at', '<=', $endAt);
            }

            foreach ($historyQuery->get() as $history) {
                $amount = (string) $history->amount;
                $totalDepositUsdt = bcadd($totalDepositUsdt, $amount, self::SCALE);

                $rows->push([
                    'id' => $history->id,
                    'sort_ts' => $history->created_at?->getTimestamp() ?? 0,
                    'sort_id' => $history->id,
                    'date_time' => $history->created_at?->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d M Y H:i:s') ?? '-',
                    'coin_symbol' => 'USDT',
                    'raw_type' => 'deposit',
                    'leverage' => 1,
                    'amount' => $amount,
                    'unit_price' => '1.00000000',
                    'total_usdt' => $amount,
                    'margin_usdt' => $amount,
                ]);
            }
        }

        $sortedRows = $rows
            ->sort(function (array $a, array $b): int {
                if ($a['sort_ts'] !== $b['sort_ts']) {
                    return $b['sort_ts'] <=> $a['sort_ts'];
                }

                return $b['sort_id'] <=> $a['sort_id'];
            })
            ->values()
            ->all();

        $printedAt = now()->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d M Y H:i:s');

        AuditLog::record(
            $user->id,
            'EXPORT_PDF',
            "Mencetak laporan riwayat transaksi PDF (filter: {$filterType}, mode: {$outputMode}).",
            $request
        );

        return Pdf::loadView('pdf.transactions', [
            'appName' => 'YZ Cryptocurrency',
            'user' => $user,
            'balanceUsdt' => (string) $wallet->balance_usdt,
            'printedAt' => $printedAt,
            'filterType' => $filterType,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'transactionId' => $transactionId,
            'rows' => $sortedRows,
            'totals' => [
                'buy_usdt' => $totalBuyUsdt,
                'sell_usdt' => $totalSellUsdt,
                'deposit_usdt' => $totalDepositUsdt,
            ],
        ])->setPaper('a4', 'portrait');
    }
}
