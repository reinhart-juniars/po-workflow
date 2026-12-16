@php
    $breakdown = $this->getBreakdown();
    $matchUrl = auth()->user()?->can('recipe.view') ? route('filament.menu.pages.pencocokan-menu') : null;
@endphp

<x-filament-panels::page>
    <form wire:submit="calculate">
        {{ $this->form }}

        <div style="margin-top: 16px">
            <x-filament::button type="submit" icon="heroicon-m-calculator">Tarik Bahan</x-filament::button>
        </div>
    </form>

    @php
        $prices = $breakdown ? $this->getSalePriceRows() : [];
        $rp = fn ($v) => $v === null ? '–' : 'Rp '.number_format((float) $v, 0, ',', '.');
        $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',') ?: '0';
    @endphp

    @if ($prices !== [])
        <x-filament::section>
            <x-slot name="heading">Harga jual menu</x-slot>
            <x-slot name="description">Nilai jual = jumlah × Harga Lapak (Harga Non Lapak bila lapak kosong), sama dengan aturan harga PO.</x-slot>
            <div class="sh-grid-wrap">
                <table class="sh-grid" style="min-width: 600px">
                    <colgroup>
                        <col>
                        <col style="width: 110px">
                        <col style="width: 120px">
                        <col style="width: 120px">
                        <col style="width: 140px">
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Menu</th>
                            <th class="num">Jumlah</th>
                            <th class="num">Harga Lapak</th>
                            <th class="num">Harga Non Lapak</th>
                            <th class="num">Nilai Jual</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($prices as $row)
                            <tr>
                                <td>
                                    <div class="sh-grid-name" title="{{ $row['product'] ?? $row['menu'] }}">{{ $row['product'] ?? $row['menu'] }}</div>
                                    @if ($row['product'] === null)
                                        <div class="sh-grid-unit">
                                            {{ $row['sub'] ? 'Sub-menu, tidak dijual sendiri' : 'Belum tertaut ke menu jual' }}{{ $row['target'] !== null ? ' · harga jual target resep '.$rp($row['target']) : '' }}
                                        </div>
                                    @elseif ($row['product'] !== $row['menu'])
                                        <div class="sh-grid-unit">Resep {{ $row['menu'] }}</div>
                                    @endif
                                </td>
                                <td class="num">{{ $qty($row['qty']) }} {{ $row['unit'] }}</td>
                                <td class="num">{{ $rp($row['lapak']) }}</td>
                                <td class="num">{{ $rp($row['non_lapak']) }}</td>
                                <td class="num">{{ $rp($row['value']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if ($breakdown)
        <x-filament::section>
            <x-slot name="heading">Kebutuhan bahan</x-slot>
            @include('partials.material-breakdown', ['breakdown' => $breakdown, 'matchUrl' => $matchUrl, 'standalone' => true])
        </x-filament::section>
    @endif
</x-filament-panels::page>
