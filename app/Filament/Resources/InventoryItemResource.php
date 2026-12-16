<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InventoryItemResource\Pages;
use App\Filament\Resources\InventoryItemResource\RelationManagers;
use App\Models\InventoryItem;
use App\Services\InventoryStockAlertService;
use App\Support\PriceInput;
use App\Support\Units\Unit;
use App\Support\Units\UnitCatalog;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class InventoryItemResource extends Resource
{
    use \App\Filament\Concerns\InInventoryPanel;

    protected static ?string $model = InventoryItem::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Item Inventaris';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'Item Inventaris';

    protected static ?string $pluralModelLabel = 'Item Inventaris';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label('Nama Item')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),

                Forms\Components\Select::make('unit')
                    ->label('Satuan')
                    ->required()
                    ->searchable()
                    ->native(false)
                    // Satuan lama seperti "All" atau "Unit" tidak ada di daftar;
                    // nilainya tetap ditawarkan supaya menyunting item lama tidak
                    // diam-diam mengganti satuannya.
                    ->options(fn (?InventoryItem $record) => static::unitOptions($record?->unit))
                    ->helperText('Satuan berat, volume, dan panjang (cm/meter) dikonversi otomatis saat resep dihitung; satuan hitung tidak. Satuan belum ada? Tambahkan di Inventory › Master Satuan.'),

                Forms\Components\Select::make('category')
                    ->label('Kategori')
                    ->options(InventoryItem::categoryOptions())
                    ->required()
                    ->native(false),

                PriceInput::configure(Forms\Components\TextInput::make('minimum_stock_value'))
                    ->label('Nilai Stok Minimum')
                    ->prefix('Rp')
                    ->helperText(
                        'Alert menyala saat nilai stok turun di bawah angka ini. '
                        .'Kosongkan bila item ini tidak perlu dipantau. '
                        .'Ambang memakai nilai rupiah karena stok di sistem ini dicatat sebagai nilai, bukan kuantitas.'
                    ),

                Forms\Components\Toggle::make('is_active')
                    ->label('Aktif')
                    ->default(true),

                Forms\Components\Textarea::make('description')
                    ->label('Keterangan')
                    ->rows(3)
                    ->columnSpanFull(),

                Forms\Components\Select::make('suppliers')
                    ->label('Supplier')
                    ->relationship('suppliers', 'name', fn ($query) => $query->orderBy('name'))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->helperText('Supplier yang memasok bahan ini. Terisi otomatis dari pembelian; kelola datanya di Master Supplier.')
                    ->columnSpanFull(),

                // Kolom bahan (dulu milik Master Menu): induk/bucket, kelompok,
                // kemasan, dan harga satuan yang dipakai HPP resep. Harga satuan
                // dihitung dari harga kemasan / isi bila keduanya diisi, tetapi
                // tetap bisa ditulis langsung untuk bahan tanpa kemasan.
                Forms\Components\Section::make('Data Bahan')
                    ->description('Dipakai resep & HPP. Item tanpa induk diperlakukan sebagai bucket (kelompok stok di Laba Rugi).')
                    ->schema([
                        Forms\Components\Select::make('parent_id')
                            ->label('Induk / Bucket')
                            ->options(fn (?InventoryItem $record) => InventoryItem::query()->buckets()
                                ->when($record, fn ($q) => $q->whereKeyNot($record->id))
                                ->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->native(false)
                            ->placeholder('— tidak ada (item ini bucket) —'),

                        Forms\Components\TextInput::make('ingredient_group')
                            ->label('Kelompok Bahan')
                            ->maxLength(100)
                            ->placeholder('mis. sayur, bumbu, protein'),

                        Forms\Components\TextInput::make('pack_qty')
                            ->label('Isi Kemasan')
                            ->numeric()
                            // Jumlah, bukan harga: desimalnya dipertahankan (0,125 kg),
                            // hanya nol buntut dari kolom decimal(…, 4) yang dibuang.
                            ->formatStateUsing(fn (mixed $state) => is_numeric($state)
                                ? rtrim(rtrim(number_format((float) $state, 4, '.', ''), '0'), '.')
                                : $state)
                            ->minValue(0)
                            ->step('any')
                            ->suffix(fn (Forms\Get $get) => $get('unit'))
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => static::syncUnitPrice($get, $set)),

                        PriceInput::configure(Forms\Components\TextInput::make('pack_price'))
                            ->label('Harga Kemasan')
                            ->prefix('Rp')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => static::syncUnitPrice($get, $set)),

                        PriceInput::configure(Forms\Components\TextInput::make('unit_price'))
                            ->label('Harga Satuan')
                            ->prefix('Rp')
                            ->helperText('Per satuan di atas. Terisi otomatis dari harga kemasan / isi; setiap perubahan dicatat ke Histori Harga.'),

                        Forms\Components\Toggle::make('is_prepared')
                            ->label('Bahan olahan (dibuat sendiri)')
                            ->inline(false),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    /** Harga satuan = harga kemasan / isi kemasan, bila keduanya terisi. */
    public static function syncUnitPrice(Forms\Get $get, Forms\Set $set): void
    {
        $qty = (float) $get('pack_qty');
        $price = (float) $get('pack_price');

        if ($qty > 0 && $price > 0) {
            $set('unit_price', PriceInput::display($price / $qty));
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Tabel harus muat satu layar laptop tanpa digeser ke samping
                // (keluhan user, Des 2026): nama boleh turun baris, kategori
                // ikut di bawah nama, satuan ikut di kolom Harga & Stok, harga
                // beli terakhir di bawah Harga, stok minimum di bawah Nilai
                // Stok. Kolom terpisahnya tetap bisa dimunculkan lewat tombol
                // kolom.
                TextColumn::make('name')
                    ->label('Nama Item')
                    ->description(fn (InventoryItem $record) => InventoryItem::categoryOptions()[$record->category] ?? $record->category)
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('unit')
                    ->label('Satuan')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('category')
                    ->label('Kategori')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => InventoryItem::categoryOptions()[$state] ?? $state)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                // Induk hampir selalu sama dengan kategorinya; disembunyikan
                // bawaan supaya tabel tidak melebar, tetap bisa dimunculkan.
                TextColumn::make('parent.name')
                    ->label('Induk')
                    ->placeholder('bucket')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('suppliers.name')
                    ->label('Supplier')
                    ->badge()
                    ->color('gray')
                    ->limitList(2)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),

                // Harga master per satuan; harga beli terakhir sebagai
                // keterangan (supplier-nya di tooltip) supaya tidak makan kolom.
                TextColumn::make('unit_price')
                    ->label('Harga')
                    ->formatStateUsing(fn ($state, InventoryItem $record) => static::rupiah((float) $state).' / '.$record->unit)
                    ->placeholder('-')
                    ->description(fn (InventoryItem $record) => ($last = static::lastPriceOf($record))
                        ? 'Beli terakhir '.static::rupiah($last['price']).' · '.$last['date']->format('d/m/Y')
                        : null)
                    ->tooltip(fn (InventoryItem $record) => ($last = static::lastPriceOf($record)) && $last['supplier']
                        ? 'Beli terakhir dari '.$last['supplier']
                        : null)
                    ->wrap()
                    ->sortable(),

                // Dari Harga Beli saat barang diterima (Form Kebutuhan), Tagihan
                // Pembelian, atau Jumlah Masuk Stok -- bukan harga master.
                TextColumn::make('last_purchase_price')
                    ->label('Harga Beli Terakhir')
                    ->state(fn (InventoryItem $record) => static::lastPriceOf($record)['price'] ?? null)
                    ->money('IDR', locale: 'id')
                    ->placeholder('-')
                    ->description(fn (InventoryItem $record) => ($last = static::lastPriceOf($record))
                        ? $last['date']->format('d/m/Y').($last['supplier'] ? ' · '.$last['supplier'] : '')
                        : null)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('minimum_stock_value')
                    ->label('Stok Minimum')
                    ->money('IDR', locale: 'id')
                    ->placeholder('Tidak dipantau')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                // Stok berjalan tidak tersimpan sebagai kolom: bahan Kartu Stok
                // dibaca dari saldo kartu stok (pembelian, pemakaian SPK, Opname
                // Bahan), bucket dari opname terakhir + pembelian sesudahnya.
                TextColumn::make('stock_qty')
                    ->label('Stok')
                    ->state(fn (InventoryItem $record) => static::stockOf($record)['qty'])
                    ->formatStateUsing(fn ($state, InventoryItem $record) => static::formatQty((float) $state).' '.$record->unit)
                    ->placeholder(fn (InventoryItem $record) => $record->isBucket() ? 'nilai saja' : 'belum tercatat')
                    ->color(fn ($state) => $state !== null && (float) $state < 0 ? 'danger' : null)
                    ->alignEnd(),

                TextColumn::make('stock_value')
                    ->label('Nilai Stok')
                    ->state(fn (InventoryItem $record) => static::stockOf($record)['value'])
                    ->money('IDR', locale: 'id')
                    ->color(fn ($state, InventoryItem $record) => $record->minimum_stock_value !== null
                        && (float) $state < (float) $record->minimum_stock_value
                            ? 'danger'
                            : null)
                    ->description(fn (InventoryItem $record) => match (true) {
                        $record->minimum_stock_value === null => null,
                        (float) static::stockOf($record)['value'] < (float) $record->minimum_stock_value => 'Di bawah minimum '.static::rupiah((float) $record->minimum_stock_value),
                        default => 'Min. '.static::rupiah((float) $record->minimum_stock_value),
                    })
                    ->alignEnd(),

                TextColumn::make('purchases_count')
                    ->label('Pembelian')
                    ->counts('purchases')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('opnames_count')
                    ->label('Opname')
                    ->counts('opnames')
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')
                    ->label('Kategori')
                    ->options(InventoryItem::categoryOptions()),

                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Status')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),

                Tables\Filters\Filter::make('below_minimum')
                    ->label('Hanya di bawah stok minimum')
                    ->toggle()
                    ->query(function ($query) {
                        $ids = app(InventoryStockAlertService::class)
                            ->alerts()
                            ->pluck('item.id');

                        return $query->whereIn('id', $ids);
                    }),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Edit'),
                Tables\Actions\DeleteAction::make()
                    ->label('Hapus')
                    // Item yang sudah dipakai transaksi tidak boleh hilang; sama
                    // seperti aturan pada modul Blade yang digantikan.
                    ->before(function (InventoryItem $record, Tables\Actions\DeleteAction $action) {
                        $blockers = static::transactionBlockers($record);

                        if ($blockers !== []) {
                            Notification::make()
                                ->danger()
                                ->title('Item tidak bisa dihapus')
                                ->body('Item sudah dipakai di '.implode(', ', $blockers).'. Hapus atau koreksi transaksi terkait dulu.')
                                ->send();

                            $action->cancel();
                        }
                    }),
            ])
            ->defaultSort('name');
    }

    /** @var \WeakMap<InventoryItem, array{value: float, qty: float|null, basis: string, basis_date: mixed}>|null */
    protected static ?\WeakMap $stockCache = null;

    /**
     * Stok berjalan satu baris, dihitung sekali per render (kolom Stok, Nilai
     * Stok, dan keterangannya membaca angka yang sama).
     *
     * @return array{value: float, qty: float|null, basis: string, basis_date: mixed}
     */
    public static function stockOf(InventoryItem $record): array
    {
        static::$stockCache ??= new \WeakMap;

        return static::$stockCache[$record] ??= app(InventoryStockAlertService::class)->currentStockValue($record->id);
    }

    /** @var \WeakMap<InventoryItem, array<string, mixed>|null>|null */
    protected static ?\WeakMap $lastPriceCache = null;

    /**
     * Harga beli terakhir satu baris (dihitung sekali per render).
     *
     * @return array{price: float, date: \Illuminate\Support\Carbon, supplier: ?string, qty: float}|null
     */
    public static function lastPriceOf(InventoryItem $record): ?array
    {
        static::$lastPriceCache ??= new \WeakMap;

        if (! static::$lastPriceCache->offsetExists($record)) {
            static::$lastPriceCache[$record] = $record->isBucket() ? null : app(\App\Services\LastPurchasePriceService::class)->forItem($record->id);
        }

        return static::$lastPriceCache[$record];
    }

    /** Rp 12.500 -- tanpa sen, sama dengan tampilan uang lain di daftar. */
    public static function rupiah(float $value): string
    {
        return 'Rp '.number_format($value, 0, ',', '.');
    }

    /** 1.250,5 -- desimal hanya bila ada. */
    public static function formatQty(float $qty): string
    {
        $formatted = number_format($qty, 2, ',', '.');

        return str_contains($formatted, ',') ? rtrim(rtrim($formatted, '0'), ',') : $formatted;
    }

    /**
     * Pilihan satuan, dikelompokkan per besaran.
     *
     * Nilai lama yang tidak dikenal registri tetap disertakan supaya item lama
     * bisa disunting tanpa dipaksa berganti satuan.
     *
     * @return array<string, array<string, string>|string>
     */
    public static function unitOptions(?string $current = null): array
    {
        $options = UnitCatalog::groupedOptions();

        if (filled($current) && ! UnitCatalog::isKnown($current)) {
            $options['Satuan Lama'][$current] = $current;
        }

        return $options;
    }

    /**
     * Ringkasan transaksi yang menahan penghapusan item.
     *
     * @return array<int, string>
     */
    public static function transactionBlockers(InventoryItem $item): array
    {
        $item->loadCount(['openings', 'purchases', 'opnames']);

        return collect([
            'saldo awal' => (int) $item->openings_count,
            'pembelian stok' => (int) $item->purchases_count,
            'stock opname' => (int) $item->opnames_count,
        ])
            ->filter(fn (int $count) => $count > 0)
            ->map(fn (int $count, string $label) => $label.' ('.$count.')')
            ->values()
            ->all();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = app(InventoryStockAlertService::class)->alertCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\PriceHistoriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryItems::route('/'),
            'create' => Pages\CreateInventoryItem::route('/create'),
            'edit' => Pages\EditInventoryItem::route('/{record}/edit'),
        ];
    }
}
