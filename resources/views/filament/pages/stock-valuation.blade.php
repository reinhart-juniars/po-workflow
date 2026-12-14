@php
    $result = $this->getResult();
    $rupiah = fn ($v) => 'Rp '.number_format((float) $v, 0, ',', '.');
    $harga = fn ($v) => 'Rp '.rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $date = \Illuminate\Support\Carbon::parse($result['date']);
@endphp

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="description">
            Nilai rupiah komponen bahan di gudang pada <strong>{{ $date->format('d/m/Y') }}</strong>: saldo Kartu Stok
            tiap bahan &times; harga master. Lakukan <strong>Opname Bahan</strong> di akhir bulan dulu supaya saldo Kartu
            Stok sama dengan hitung fisik, lalu <strong>Kunci Nilai Stok</strong>. Angka yang dikunci menjadi
            <strong>Sisa Stok</strong> di Laba Rugi dan <strong>Persediaan</strong> di Neraca, dan tidak berubah walau
            harga master diubah sesudahnya. Mengunci ulang bulan yang sama menggantikan nilai sebelumnya.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>

    <div class="sh-grid-wrap">
        <table class="sh-grid">
            <thead>
                <tr>
                    <th>Kategori</th>
                    <th class="num">Bahan bernilai</th>
                    <th class="num">Dari Kartu Stok</th>
                    <th class="num">Tercatat bulan ini</th>
                    <th class="num">Selisih</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($result['categories'] as $category)
                    <tr>
                        <td>{{ $category['label'] }}</td>
                        <td class="num">{{ $category['items'] }}</td>
                        <td class="num"><strong>{{ $rupiah($category['value']) }}</strong></td>
                        <td class="num {{ $category['recorded'] === null ? 'sh-grid-muted' : '' }}">
                            {{ $category['recorded'] === null ? 'belum ada' : $rupiah($category['recorded']) }}
                        </td>
                        <td class="num">
                            {{ $category['recorded'] === null ? '' : $rupiah($category['value'] - $category['recorded']) }}
                        </td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>Total</strong></td>
                    <td></td>
                    <td class="num"><strong>{{ $rupiah($result['total']) }}</strong></td>
                    <td></td>
                    <td></td>
                </tr>
            </tbody>
        </table>
    </div>

    @if ($result['negative']->isNotEmpty() || $result['unpriced']->isNotEmpty())
        <x-filament::section>
            <x-slot name="heading">Perlu dicek sebelum dikunci</x-slot>
            @if ($result['unpriced']->isNotEmpty())
                <details>
                    <summary class="sh-grid-bad">{{ $result['unpriced']->count() }} bahan ada stoknya tapi harga master kosong (dinilai Rp 0)</summary>
                    <ul>
                        @foreach ($result['unpriced'] as $row)
                            <li>{{ $row['name'] }} &middot; {{ $qty($row['qty']) }} {{ $row['unit'] }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif
            @if ($result['negative']->isNotEmpty())
                <details>
                    <summary class="sh-grid-bad">{{ $result['negative']->count() }} bahan saldo Kartu Stok minus (dinilai Rp 0) &mdash; opname dulu</summary>
                    <ul>
                        @foreach ($result['negative'] as $row)
                            <li>{{ $row['name'] }} &middot; {{ $qty($row['qty']) }} {{ $row['unit'] }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </x-filament::section>
    @endif

    <div class="flex justify-end">
        @if ($this->canLock())
            <x-filament::button wire:click="lock"
                wire:confirm="Kunci nilai stok {{ $date->translatedFormat('F Y') }} sebesar {{ $rupiah($result['total']) }}? Nilai stok Bahan Baku & Packaging lain di bulan ini akan diganti.">
                Kunci Nilai Stok {{ $date->translatedFormat('F Y') }}
            </x-filament::button>
        @else
            <span class="sh-grid-muted">Bisa dikunci mulai {{ $date->format('d/m/Y') }}, sesudah Opname Bahan akhir bulan.</span>
        @endif
    </div>

    <div class="sh-grid-wrap">
        <table class="sh-grid">
            <thead>
                <tr>
                    <th>Bahan</th>
                    <th class="num">Saldo Kartu Stok</th>
                    <th class="num">Harga master</th>
                    <th class="num">Nilai</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($result['rows'] as $row)
                    <tr wire:key="nilai-{{ $row['id'] }}">
                        <td>
                            <div class="sh-grid-name" title="{{ $row['name'] }}">{{ $row['name'] }}</div>
                            <div class="sh-grid-unit">{{ $row['unit'] }}</div>
                        </td>
                        <td class="num">{{ $qty($row['qty']) }}</td>
                        <td class="num {{ $row['price'] ? '' : 'sh-grid-bad' }}">{{ $row['price'] ? $harga($row['price']) : 'kosong' }}</td>
                        <td class="num">{{ $rupiah($row['value']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="sh-grid-muted">Belum ada bahan dengan saldo di Kartu Stok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
