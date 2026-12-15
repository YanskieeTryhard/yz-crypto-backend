<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Riwayat Transaksi - YZ Cryptocurrency</title>
    <style>
        @page {
            margin: 24px 28px;
        }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #1e293b;
            line-height: 1.45;
            margin: 0;
        }
        .header-table {
            width: 100%;
            border-bottom: 2px solid #0f172a;
            padding-bottom: 12px;
            margin-bottom: 16px;
        }
        .app-name {
            font-size: 18px;
            font-weight: bold;
            color: #0f172a;
            margin: 0 0 2px 0;
        }
        .report-subtitle {
            font-size: 12px;
            color: #475569;
            margin: 0;
        }
        .report-badge {
            text-align: right;
            vertical-align: top;
        }
        .badge-doc {
            display: inline-block;
            background-color: #0f172a;
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            padding: 4px 10px;
            border-radius: 3px;
            letter-spacing: 0.5px;
        }
        .info-grid {
            width: 100%;
            margin-bottom: 16px;
            border-collapse: collapse;
        }
        .info-box {
            width: 58%;
            vertical-align: top;
            background-color: #f8fafc;
            border: 1px solid #cbd5e1;
            padding: 10px 12px;
        }
        .summary-box {
            width: 40%;
            vertical-align: top;
            background-color: #ecfdf5;
            border: 1px solid #6ee7b7;
            padding: 10px 12px;
        }
        .spacer-col {
            width: 2%;
        }
        .box-title {
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #475569;
            margin: 0 0 6px 0;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
        }
        .meta-table td {
            padding: 2px 0;
            font-size: 10.5px;
        }
        .meta-label {
            width: 105px;
            color: #64748b;
        }
        .meta-value {
            color: #0f172a;
            font-weight: bold;
        }
        .balance-amount {
            font-size: 16px;
            font-weight: bold;
            color: #065f46;
            margin: 4px 0 4px 0;
        }
        .balance-note {
            font-size: 9.5px;
            color: #047857;
            margin: 0;
        }
        .filter-bar {
            background-color: #f1f5f9;
            border: 1px solid #e2e8f0;
            padding: 7px 10px;
            margin-bottom: 14px;
            font-size: 10px;
            color: #334155;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .data-table th {
            background-color: #0f172a;
            color: #ffffff;
            font-size: 9.5px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 8px 7px;
            border: 1px solid #0f172a;
            text-align: left;
        }
        .data-table td {
            padding: 7px;
            border: 1px solid #cbd5e1;
            font-size: 10px;
            vertical-align: middle;
        }
        .data-table tbody tr:nth-child(even) {
            background-color: #f8fafc;
        }
        .text-center {
            text-align: center !important;
        }
        .text-right {
            text-align: right !important;
        }
        .mono {
            font-family: DejaVu Sans Mono, DejaVu Sans, monospace;
        }
        .type-buy {
            color: #047857;
            font-weight: bold;
        }
        .type-sell {
            color: #be123c;
            font-weight: bold;
        }
        .type-deposit {
            color: #1d4ed8;
            font-weight: bold;
        }
        .badge-leverage {
            display: inline-block;
            background-color: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            font-size: 8.5px;
            font-weight: bold;
            padding: 1px 5px;
            border-radius: 3px;
        }
        .empty-row {
            text-align: center;
            padding: 20px;
            color: #64748b;
            font-style: italic;
        }
        .totals-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 4px;
        }
        .totals-table td {
            border: 1px solid #cbd5e1;
            background-color: #f8fafc;
            padding: 7px 10px;
            font-size: 10px;
        }
        .footer {
            margin-top: 22px;
            border-top: 1px solid #cbd5e1;
            padding-top: 8px;
            font-size: 9px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td>
                <p class="app-name">{{ $appName ?? 'YZ Cryptocurrency' }}</p>
                <p class="report-subtitle">
                    {{ !empty($transactionId) ? "Bukti Transaksi Resmi (#TX-{$transactionId})" : 'Laporan Riwayat Transaksi Keuangan (Paper Trading)' }}
                </p>
            </td>
            <td class="report-badge">
                <span class="badge-doc">{{ !empty($transactionId) ? 'BUKTI TRANSAKSI' : 'LAPORAN RESMI' }}</span>
            </td>
        </tr>
    </table>

    <table class="info-grid">
        <tr>
            <td class="info-box">
                <p class="box-title">Informasi Identitas User</p>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Nama Lengkap</td>
                        <td class="meta-value">: {{ $user->name }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Email</td>
                        <td class="meta-value">: {{ $user->email }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Tanggal Cetak</td>
                        <td class="meta-value">: {{ $printedAt }}</td>
                    </tr>
                </table>
            </td>
            <td class="spacer-col"></td>
            <td class="summary-box">
                <p class="box-title">Ringkasan Saldo Saat Ini</p>
                <p class="balance-amount">${{ number_format((float) $balanceUsdt, 2, '.', ',') }} USDT</p>
                <p class="balance-note">Saldo presisi: {{ $balanceUsdt }} USDT</p>
                <p class="balance-note">Total baris transaksi: {{ count($rows) }}</p>
            </td>
        </tr>
    </table>

    <div class="filter-bar">
        @if (!empty($transactionId))
            <strong>Referensi Transaksi:</strong> <strong>#TX-{{ $transactionId }}</strong>
            &nbsp;|&nbsp;
            <strong>Status:</strong> <span class="type-buy">TERVERIFIKASI</span>
        @else
            <strong>Filter Laporan:</strong>
            Jenis = <strong>{{ strtoupper($filterType) }}</strong>
            &nbsp;|&nbsp;
            Periode = <strong>{{ $startDate ?? 'Awal' }}</strong> s/d <strong>{{ $endDate ?? 'Sekarang' }}</strong>
        @endif
    </div>

    <table class="data-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 26px;">No</th>
                <th style="width: 102px;">Tanggal &amp; Waktu</th>
                <th class="text-center" style="width: 52px;">Koin</th>
                <th class="text-center" style="width: 72px;">Jenis</th>
                <th class="text-right" style="width: 88px;">Jumlah Koin</th>
                <th class="text-right" style="width: 88px;">Harga Satuan</th>
                <th class="text-right" style="width: 96px;">Nilai Posisi</th>
                <th class="text-right" style="width: 88px;">Margin USDT</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $index => $row)
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>{{ $row['date_time'] }}</td>
                    <td class="text-center"><strong>{{ $row['coin_symbol'] }}</strong></td>
                    <td class="text-center">
                        @if ($row['raw_type'] === 'buy')
                            <span class="type-buy">Beli</span>
                        @elseif ($row['raw_type'] === 'sell')
                            <span class="type-sell">Jual</span>
                        @else
                            <span class="type-deposit">Deposit</span>
                        @endif
                        @if (($row['leverage'] ?? 1) > 1)
                            <br><span class="badge-leverage">{{ $row['leverage'] }}x</span>
                        @endif
                    </td>
                    <td class="text-right mono">{{ $row['amount'] }}</td>
                    <td class="text-right mono">
                        {{ $row['unit_price'] !== null ? '$' . $row['unit_price'] : '-' }}
                    </td>
                    <td class="text-right mono"><strong>${{ $row['total_usdt'] }}</strong></td>
                    <td class="text-right mono">${{ $row['margin_usdt'] ?? $row['total_usdt'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="empty-row">
                        Tidak ada riwayat transaksi yang sesuai dengan filter yang dipilih.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if (count($rows) > 0)
        <table class="totals-table">
            <tr>
                <td><strong>Total Beli:</strong> <span class="mono">${{ $totals['buy_usdt'] }} USDT</span></td>
                <td><strong>Total Jual:</strong> <span class="mono">${{ $totals['sell_usdt'] }} USDT</span></td>
                <td><strong>Total Deposit:</strong> <span class="mono">${{ $totals['deposit_usdt'] }} USDT</span></td>
            </tr>
        </table>
    @endif

    <div class="footer">
        Dokumen ini dicetak secara otomatis oleh {{ $appName ?? 'YZ Cryptocurrency' }} pada {{ $printedAt }}.
    </div>
</body>
</html>
