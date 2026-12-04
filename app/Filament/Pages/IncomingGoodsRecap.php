<?php

namespace App\Filament\Pages;

use App\Exports\IncomingGoodsRecapExport;
use App\Models\InventoryItem;
use App\Models\InventoryPurchase;
use Filament\Actions;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Rekap Barang Masuk (revisi Des 2026 poin 4): apa saja bahan baku yang
 * masuk pada satu hari/rentang tanggal, dari semua jalur pembelian --
 * Tagihan Pembelian (belanja lepas), Form Kebutuhan SPK, dan Pengeluaran
 * accounting. Bawaannya hari ini, supaya tim inventory bisa mencocokkan
 * barang datang dengan nota tanpa membuka tagihan satu per satu.
 *
 * Jumlah hanya diketahui untuk pembelian yang tercatat per kuantitas;
 * pembelian lama yang hanya mencatat rupiah tampil "nominal".
 */
class IncomingGoodsRecap extends Page implements HasTable
{
    use \App\Filament\Concerns\PageInPanel;
    use InteractsWithTable;

    protected static string $ownerPanel = 'admin';

    protected static ?string $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $navigationGroup = 'Pembelian';

    protected static ?string $navigationLabel = 'Rekap Barang Masuk';

    protected static ?int $navigationSort = 25;

    protected static ?string $slug = 'rekap-barang-masuk';

    protected static string $view = 'filament.pages.incoming-goods-recap';

    protected static ?string $title = 'Rekap Barang Masuk';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('inventory.view') ?? false;
    }

    public function getSubheading(): ?string
    {
        return 'Bahan baku & kemasan yang masuk per tanggal, dari Tagihan Pembelian, Form Kebutuhan, dan Pengeluaran accounting.';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => static::baseQuery())
            ->columns([
                TextColumn::make('transaction_date')
                    ->label('Tanggal')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('item.name')
                    ->label('Bahan')
                    ->description(fn (InventoryPurchase $record) => $record->item?->parent?->name)
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('jumlah')
                    ->label('Jumlah')
                    ->state(fn (InventoryPurchase $record) => static::quantityOf($record))
                    ->formatStateUsing(fn ($state, InventoryPurchase $record) => static::formatQty((float) $state).' '.$record->item?->unit)
                    ->placeholder('nominal')
                    ->alignEnd(),

                TextColumn::make('harga_satuan')
                    ->label('Harga Satuan')
                    ->state(fn (InventoryPurchase $record) => ($qty = static::quantityOf($record)) ? round((float) $record->total_value / $qty, 2) : null)
                    ->money('IDR', locale: 'id')
                    ->placeholder('-')
                    ->alignEnd(),

                TextColumn::make('total_value')
                    ->label('Nilai')
                    ->money('IDR', locale: 'id')
                    ->sortable()
                    ->alignEnd()
                    ->summarize(Sum::make()->label('Total')->money('IDR', locale: 'id')),

                TextColumn::make('supplier_name')
                    ->label('Supplier')
                    ->placeholder('-')
                    ->searchable()
                    ->wrap(),

                TextColumn::make('sumber')
                    ->label('Sumber')
                    ->badge()
                    ->state(fn (InventoryPurchase $record) => static::sourceOf($record))
                    ->color(fn (string $state) => str_starts_with($state, 'Tagihan') ? 'primary' : (str_starts_with($state, 'Form') ? 'info' : 'gray')),

                TextColumn::make('condition')
                    ->label('Kondisi')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => InventoryPurchase::conditionOptions()[$state] ?? $state)
                    ->color(fn (?string $state) => $state === InventoryPurchase::CONDITION_DAMAGED ? 'danger' : 'success'),
            ])
            ->filters([
                Tables\Filters\Filter::make('tanggal')
                    ->form([
                        DatePicker::make('dari')->label('Dari tanggal')->native(false)->displayFormat('d/m/Y')->default(now()->toDateString()),
                        DatePicker::make('sampai')->label('Sampai tanggal')->native(false)->displayFormat('d/m/Y')->default(now()->toDateString()),
                    ])
                    // Nilai DatePicker bisa membawa jam ("2026-12-04 09:00:00"); dibandingkan
                    // apa adanya, barang yang masuk hari itu justru terbuang.
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['dari'] ?? null, fn (Builder $q, $date) => $q->whereDate('transaction_date', '>=', Carbon::parse($date)->toDateString()))
                        ->when($data['sampai'] ?? null, fn (Builder $q, $date) => $q->whereDate('transaction_date', '<=', Carbon::parse($date)->toDateString())))
                    ->indicateUsing(function (array $data): array {
                        $from = $data['dari'] ?? null;
                        $to = $data['sampai'] ?? null;

                        if (! $from && ! $to) {
                            return [];
                        }

                        $fmt = fn ($date) => Carbon::parse($date)->format('d/m/Y');
                        $label = match (true) {
                            $from && $to && $fmt($from) === $fmt($to) => 'Tanggal '.$fmt($from),
                            $from && $to => $fmt($from).' – '.$fmt($to),
                            (bool) $from => 'Sejak '.$fmt($from),
                            default => 'Sampai '.$fmt($to),
                        };

                        return [Indicator::make($label)->removeField('dari')->removeField('sampai')];
                    }),

                Tables\Filters\SelectFilter::make('kategori')
                    ->label('Kategori')
                    ->options(fn () => InventoryItem::query()->buckets()->whereIn('category', InventoryItem::stockCategories())->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, $bucketId) => $q->whereHas('item', fn (Builder $item) => $item->where('parent_id', $bucketId)))),

                Tables\Filters\SelectFilter::make('supplier_name')
                    ->label('Supplier')
                    ->searchable()
                    ->options(fn () => static::baseQuery()->whereNotNull('supplier_name')->distinct()->orderBy('supplier_name')->pluck('supplier_name', 'supplier_name')->all()),

                Tables\Filters\SelectFilter::make('sumber')
                    ->label('Sumber')
                    ->options(['tagihan' => 'Tagihan Pembelian', 'form' => 'Form Kebutuhan', 'pengeluaran' => 'Pengeluaran accounting'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'tagihan' => $query->whereNotNull('purchase_bill_id'),
                        'form' => $query->whereNull('purchase_bill_id')->whereNotNull('requisition_id'),
                        'pengeluaran' => $query->whereNull('purchase_bill_id')->whereNull('requisition_id'),
                        default => $query,
                    }),

                Tables\Filters\SelectFilter::make('condition')
                    ->label('Kondisi')
                    ->options(InventoryPurchase::conditionOptions()),
            ])
            ->filtersFormColumns(2)
            ->groups([
                Group::make('item.name')->label('Bahan')->collapsible(),
                Group::make('supplier_name')->label('Supplier')->collapsible(),
                Group::make('transaction_date')->label('Tanggal')->date()->collapsible(),
            ])
            ->defaultSort('transaction_date', 'desc')
            ->emptyStateHeading('Belum ada barang masuk')
            ->emptyStateDescription('Tidak ada pembelian bahan pada tanggal & filter ini.')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50);
    }

    /** Pembelian bahan baku & kemasan (bukan inventaris). */
    public static function baseQuery(): Builder
    {
        return InventoryPurchase::query()
            ->with(['item:id,name,unit,parent_id', 'item.parent:id,name', 'purchaseBill:id,number'])
            ->whereHas('item', fn (Builder $item) => $item->whereIn('category', InventoryItem::stockCategories()));
    }

    /**
     * Jumlah dalam satuan bahan, bila pembelian dicatat per kuantitas:
     * Pengeluaran sesudah revisi Des 2026 (stock_qty), Tagihan Pembelian,
     * dan Form Kebutuhan. Pembelian nominal lama (qty 1 = rupiah) -> null.
     */
    public static function quantityOf(InventoryPurchase $purchase): ?float
    {
        if ($purchase->stock_qty !== null) {
            return (float) $purchase->stock_qty;
        }

        if ($purchase->purchase_bill_id !== null || ($purchase->requisition_id !== null && $purchase->cash_out_id === null && $purchase->payable_id === null)) {
            return (float) $purchase->qty > 0 ? (float) $purchase->qty : null;
        }

        return null;
    }

    public static function sourceOf(InventoryPurchase $purchase): string
    {
        return match (true) {
            $purchase->purchase_bill_id !== null => 'Tagihan '.($purchase->purchaseBill?->number ?? ''),
            $purchase->requisition_id !== null && $purchase->cash_out_id === null && $purchase->payable_id === null => 'Form Kebutuhan',
            $purchase->payment_type === InventoryPurchase::PAYMENT_PAYABLE => 'Pengeluaran (kredit)',
            default => 'Pengeluaran (tunai)',
        };
    }

    public static function formatQty(float $qty): string
    {
        $formatted = number_format($qty, 2, ',', '.');

        return str_contains($formatted, ',') ? rtrim(rtrim($formatted, '0'), ',') : $formatted;
    }

    /**
     * Ringkasan untuk kartu di atas tabel, mengikuti filter yang sedang aktif.
     *
     * @return array{rows: int, value: float, items: int, suppliers: int, damaged: float}
     */
    public function getSummary(): array
    {
        $query = $this->getFilteredTableQuery();

        return [
            'rows' => (clone $query)->count(),
            'value' => round((float) (clone $query)->sum('total_value'), 2),
            'items' => (clone $query)->distinct()->count('inventory_item_id'),
            'suppliers' => (clone $query)->whereNotNull('supplier_name')->distinct()->count('supplier_name'),
            'damaged' => round((float) (clone $query)->where('condition', InventoryPurchase::CONDITION_DAMAGED)->sum('total_value'), 2),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('export')
                ->label('Export Excel')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->action(function () {
                    $rows = $this->getFilteredSortedTableQuery()->get()->map(fn (InventoryPurchase $purchase) => [
                        'tanggal' => $purchase->transaction_date?->format('d/m/Y'),
                        'bahan' => $purchase->item?->name,
                        'kategori' => $purchase->item?->parent?->name,
                        'jumlah' => static::quantityOf($purchase),
                        'satuan' => static::quantityOf($purchase) === null ? 'nominal' : $purchase->item?->unit,
                        'harga_satuan' => ($qty = static::quantityOf($purchase)) ? round((float) $purchase->total_value / $qty, 2) : null,
                        'nilai' => (float) $purchase->total_value,
                        'supplier' => $purchase->supplier_name,
                        'sumber' => static::sourceOf($purchase),
                        'kondisi' => InventoryPurchase::conditionOptions()[$purchase->condition] ?? $purchase->condition,
                    ]);

                    return Excel::download(new IncomingGoodsRecapExport($rows), 'rekap-barang-masuk_'.now()->format('Ymd_His').'.xlsx');
                }),
        ];
    }
}
