@extends('layouts.salesapp', ['title' => 'Laporan Best Seller'])

@php
    use App\Services\BestSellerReportService;

    $number = fn (float $value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    $exportQuery = ['period' => $period, 'limit' => $limit];
@endphp

@section('content')
    <div class="sales-page">
        <section class="dashboard-hero sales-hero">
            <div class="min-w-0">
                <h1 class="dashboard-hero-title">Laporan Best Seller</h1>
                <p class="dashboard-hero-subtitle">
                    Menu terlaris dari semua customer, diurutkan dari qty yang benar-benar terjual
                    (Sales Actual yang sudah disubmit). Biaya tambahan seperti HARGA UP dan EXTRA tidak dihitung.
                </p>
            </div>

            <x-table-toolbar inline class="mt-4" :action="route('salesapp.reports.best-seller')" :keep="['period']"
              :filters="[
                ['type' => 'select', 'name' => 'limit', 'label' => 'Tampilkan', 'options' => BestSellerReportService::LIMITS,
                 'value' => $limit, 'removable' => false],
              ]" />
        </section>

        <nav class="tab-pills" aria-label="Periode best seller">
            @foreach (BestSellerReportService::PERIODS as $key => $label)
                <a href="{{ route('salesapp.reports.best-seller', ['period' => $key, 'limit' => $limit]) }}"
                   class="tab-pill {{ $period === $key ? 'is-active' : '' }}" @if ($period === $key) aria-current="page" @endif>
                    {{ $label }}
                </a>
            @endforeach
        </nav>

        @include('partials.report-export-actions', [
            'excelUrl' => route('salesapp.reports.best-seller.export.excel', $exportQuery),
            'pdfUrl' => route('salesapp.reports.best-seller.export.pdf', $exportQuery),
            'caption' => 'Export mengikuti periode dan jumlah menu yang sedang dipilih.',
        ])

        <section class="sales-stats-grid-compact">
            <article class="sales-stat-card">
                <p class="stat-label">Menu Terlaris</p>
                <p class="sales-stat-value-money">{{ $rows->first()['menu_name'] ?? '-' }}</p>
                <p class="stat-meta">{{ $rows->isEmpty() ? 'Belum ada penjualan' : $number($rows->first()['total_qty']).' terjual' }}</p>
            </article>
            <article class="sales-stat-card">
                <p class="stat-label">Total Qty Terjual</p>
                <p class="sales-stat-value">{{ $number($totalQty) }}</p>
                <p class="stat-meta">Dari {{ number_format($menuCount, 0, ',', '.') }} menu yang terjual</p>
            </article>
            <article class="sales-stat-card">
                <p class="stat-label">Total Omzet</p>
                <p class="sales-stat-value-money">Rp {{ number_format($totalAmount, 0, ',', '.') }}</p>
                <p class="stat-meta">Semua menu, tanpa ongkir &amp; biaya tambahan</p>
            </article>
        </section>

        <section class="table-shell sales-table sales-responsive-table">
            <div class="table-head">
                {{ $periodLabel }}
                @if ($dateFrom)
                    ({{ $dateFrom->translatedFormat('j M Y') }} – {{ $dateTo->translatedFormat('j M Y') }})
                @endif
            </div>
            <div class="data-table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Menu</th>
                            <th class="text-right">Qty Terjual</th>
                            <th class="text-right">% dari Total Qty</th>
                            <th class="text-right">Transaksi</th>
                            <th class="text-right">Customer</th>
                            <th class="text-right">Omzet</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td data-label="Peringkat">{{ $loop->iteration }}</td>
                                <td class="font-semibold text-slate-900" data-label="Menu">{{ $row['menu_name'] }}</td>
                                <td class="number-cell font-semibold" data-label="Qty Terjual">{{ $number($row['total_qty']) }}</td>
                                <td class="number-cell" data-label="% dari Total Qty">{{ number_format($row['share_percent'], 1, ',', '.') }}%</td>
                                <td class="number-cell" data-label="Transaksi">{{ number_format($row['total_orders'], 0, ',', '.') }}</td>
                                <td class="number-cell" data-label="Customer">{{ number_format($row['total_customers'], 0, ',', '.') }}</td>
                                <td class="number-cell font-semibold" data-label="Omzet">Rp {{ number_format($row['total_amount'], 0, ',', '.') }}</td>
                            </tr>
                        @empty
                            <tr class="empty-row">
                                <td colspan="7" class="full-cell py-8 text-center text-sm text-slate-500">
                                    Belum ada penjualan pada periode ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
