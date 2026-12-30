<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <title>Laporan Best Seller</title>
  <style>
    @page { margin: 16px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #0f172a; }
    h1 { margin: 0 0 4px; font-size: 18px; }
    p { margin: 0; }
    .meta { margin-bottom: 12px; color: #475569; line-height: 1.45; }
    table.sheet { width: 100%; border-collapse: collapse; table-layout: fixed; }
    th, td { border: 1px solid #cbd5e1; padding: 5px 6px; vertical-align: top; line-height: 1.35; }
    th { background: #e2e8f0; text-align: center; font-size: 9px; text-transform: uppercase; }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .muted { color: #64748b; }
    .grand-total td { background: #e2e8f0; font-weight: bold; }
  </style>
</head>
<body>
  <h1>Laporan Best Seller</h1>
  <div class="meta">
    <p>Periode: {{ $periodLabel }}@if ($dateFrom) ({{ $dateFrom->format('d M Y') }} - {{ $dateTo->format('d M Y') }})@endif</p>
    <p>Semua customer, diurutkan dari qty terjual (Sales Actual yang sudah disubmit), tanpa biaya tambahan seperti HARGA UP dan EXTRA. Menampilkan {{ $rows->count() }} dari {{ $menuCount }} menu.</p>
  </div>

  {{-- Angka ditulis polos di Excel ($plain) supaya terbaca sebagai angka, bukan teks. --}}
  @php
    $plain = $plain ?? false;
    $qty = fn (float $value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
  @endphp
  <table class="sheet">
    <thead>
      <tr>
        <th style="width: 6%;">No.</th>
        <th style="width: 38%;">Menu</th>
        <th style="width: 11%;">Qty Terjual</th>
        <th style="width: 11%;">% dari Total Qty</th>
        <th style="width: 10%;">Transaksi</th>
        <th style="width: 9%;">Customer</th>
        <th style="width: 15%;">Omzet (Rp)</th>
      </tr>
    </thead>
    <tbody>
      @forelse ($rows as $row)
        <tr>
          <td class="text-center">{{ $loop->iteration }}</td>
          <td>{{ $row['menu_name'] }}</td>
          <td class="text-right">{{ $plain ? $row['total_qty'] : $qty($row['total_qty']) }}</td>
          <td class="text-right">{{ $plain ? round($row['share_percent'], 2) : number_format($row['share_percent'], 1, ',', '.').'%' }}</td>
          <td class="text-right">{{ $plain ? $row['total_orders'] : number_format($row['total_orders'], 0, ',', '.') }}</td>
          <td class="text-right">{{ $plain ? $row['total_customers'] : number_format($row['total_customers'], 0, ',', '.') }}</td>
          <td class="text-right">{{ $plain ? $row['total_amount'] : number_format($row['total_amount'], 0, ',', '.') }}</td>
        </tr>
      @empty
        <tr>
          <td colspan="7" class="text-center muted">Belum ada penjualan pada periode ini.</td>
        </tr>
      @endforelse

      @if ($rows->isNotEmpty())
        <tr class="grand-total">
          <td colspan="2" class="text-center">TOTAL SEMUA MENU</td>
          <td class="text-right">{{ $plain ? $totalQty : $qty($totalQty) }}</td>
          <td></td>
          <td></td>
          <td></td>
          <td class="text-right">{{ $plain ? $totalAmount : number_format($totalAmount, 0, ',', '.') }}</td>
        </tr>
      @endif
    </tbody>
  </table>
</body>
</html>
