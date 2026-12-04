@php
    $s = $this->getSummary();
    $angka = fn ($v) => number_format((float) $v, 0, ',', '.');
@endphp

<x-filament-panels::page>
    <div class="sh-kpi" style="--cols: 4">
        <div class="sh-kpi-cell">
            <p class="sh-kpi-label">Nilai barang masuk</p>
            <p class="sh-kpi-value">Rp {{ $angka($s['value']) }}</p>
            <p class="sh-kpi-note">{{ $angka($s['rows']) }} baris pembelian</p>
        </div>
        <div class="sh-kpi-cell">
            <p class="sh-kpi-label">Jenis bahan</p>
            <p class="sh-kpi-value">{{ $angka($s['items']) }}</p>
            <p class="sh-kpi-note">bahan berbeda yang masuk</p>
        </div>
        <div class="sh-kpi-cell">
            <p class="sh-kpi-label">Supplier</p>
            <p class="sh-kpi-value">{{ $angka($s['suppliers']) }}</p>
            <p class="sh-kpi-note">pemasok pada rentang ini</p>
        </div>
        <div class="sh-kpi-cell">
            <p class="sh-kpi-label">Datang tidak baik</p>
            <p class="sh-kpi-value {{ $s['damaged'] > 0 ? 'is-bad' : 'is-ok' }}">Rp {{ $angka($s['damaged']) }}</p>
            <p class="sh-kpi-note">tidak menambah stok</p>
        </div>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
