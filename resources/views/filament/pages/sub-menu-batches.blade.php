@php
    $preview = $this->getPreview();
    $stock = $this->getStockRows();
    $recipe = $this->selectedRecipe();
    $rupiah = fn ($v) => 'Rp '.number_format((float) $v, 0, ',', '.');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
@endphp

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Catat batch</x-slot>
        <x-slot name="description">
            Pilih sub-menu yang dimasak dan jumlah hasilnya (dalam satuan hasil resep). Bahan mentah di bawah langsung
            terpotong dari kartu stok, dan stok sub-menu bertambah dengan nilai yang sama.
        </x-slot>

        <form wire:submit="save">
            {{ $this->form }}

            @if ($preview)
                <div class="sh-grid-wrap" style="margin-top: 1rem">
                    <table class="sh-grid">
                        <thead>
                            <tr>
                                <th>Bahan terpotong</th>
                                <th class="num">Jumlah</th>
                                <th class="num">Harga</th>
                                <th class="num">Nilai</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($preview['rows'] as $row)
                                <tr wire:key="bsm-{{ $row['inventory_item_id'] }}">
                                    <td><div class="sh-grid-name">{{ $row['name'] }}</div></td>
                                    <td class="num">{{ $qty($row['qty']) }} {{ $row['unit'] }}</td>
                                    <td class="num">{{ $row['unit_price'] === null ? '-' : $rupiah($row['unit_price']) }}</td>
                                    <td class="num">{{ $rupiah((float) $row['qty'] * (float) ($row['unit_price'] ?? 0)) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4">Resep ini belum punya bahan yang bisa dihitung.</td></tr>
                            @endforelse
                        </tbody>
                        @if ($preview['rows']->isNotEmpty())
                            <tfoot>
                                <tr>
                                    <th colspan="3">Total biaya bahan · per {{ $recipe?->yield_unit }}: {{ $rupiah($preview['total_cost'] / max((float) ($this->data['qty'] ?? 1), 0.0001)) }}</th>
                                    <th class="num">{{ $rupiah($preview['total_cost']) }}</th>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>

                @if ($preview['issues'] !== [])
                    <ul class="sh-grid-bad" style="margin-top: .75rem; font-size: .85rem">
                        @foreach ($preview['issues'] as $issue)
                            <li>{{ $issue }}</li>
                        @endforeach
                    </ul>
                @endif
            @endif

            <div style="margin-top: 1rem">
                <x-filament::button type="submit" icon="heroicon-m-check">Simpan Batch</x-filament::button>
            </div>
        </form>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Stok sub-menu</x-slot>
        <x-slot name="description">Dijatah = sudah dipotong Form Kebutuhan SPK yang belum ditutup.</x-slot>

        <div class="sh-grid-wrap">
            <table class="sh-grid">
                <thead>
                    <tr>
                        <th>Sub-menu</th>
                        <th class="num">Stok</th>
                        <th class="num">Dijatah SPK</th>
                        <th class="num">Tersedia</th>
                        <th class="num">Nilai stok</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($stock as $row)
                        <tr>
                            <td><div class="sh-grid-name">{{ $row['name'] }}</div></td>
                            <td class="num">{{ $qty($row['balance']) }} {{ $row['unit'] }}</td>
                            <td class="num">{{ $qty($row['reserved']) }} {{ $row['unit'] }}</td>
                            <td class="num"><strong>{{ $qty($row['available']) }} {{ $row['unit'] }}</strong></td>
                            <td class="num">{{ $rupiah($row['balance'] * $row['unit_price']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Belum ada sub-menu yang dikelola sebagai stok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
