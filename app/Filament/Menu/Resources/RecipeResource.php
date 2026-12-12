<?php

namespace App\Filament\Menu\Resources;

use App\Filament\Menu\Resources\RecipeResource\Pages;
use App\Models\InventoryItem;
use App\Models\InventoryUnitConversion;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Services\IngredientUnitConverter;
use App\Services\MasterMenuSync;
use App\Services\RecipeCostService;
use App\Support\PriceInput;
use App\Support\Settings\Settings;
use App\Support\Units\Unit;
use App\Support\Units\UnitCatalog;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Resep dan menu.
 *
 * Menu utama dan sub-menu tinggal di satu tabel yang sama dan dibedakan kolom
 * `jenis`, karena keduanya dihitung dengan cara yang persis sama -- sub-menu
 * hanyalah resep yang dipakai resep lain. Memisahkannya menjadi dua modul akan
 * menggandakan seluruh form dan seluruh perhitungannya tanpa menambah apa pun;
 * pemisahannya cukup lewat tab pada daftar.
 */
class RecipeResource extends Resource
{
    use \App\Filament\Concerns\InMenuPanel;

    protected static ?string $model = Recipe::class;

    protected static ?string $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $navigationGroup = 'Menu & Resep';

    protected static ?string $navigationLabel = 'Resep & Menu';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'Resep';

    protected static ?string $pluralModelLabel = 'Resep & Menu';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Menu')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('Nama Menu')
                            ->required()
                            ->maxLength(255)
                            ->columnSpan(2),

                        Forms\Components\Select::make('jenis')
                            ->label('Jenis')
                            ->options(Recipe::jenisOptions())
                            ->default(Recipe::JENIS_UTAMA)
                            ->required()
                            ->native(false)
                            ->helperText('Sub-menu adalah komponen yang dipakai resep lain, mis. bumbu atau sambal.'),

                        Forms\Components\TextInput::make('kategori')
                            ->label('Kategori')
                            ->placeholder('protein / sambal / sup')
                            ->datalist(fn () => array_values(static::kategoriOptions()))
                            ->maxLength(255),

                        // Tautan disimpan di products.recipe_id (satu resep boleh
                        // dipakai beberapa varian harga), jadi bukan relasi
                        // BelongsTo yang bisa diserahkan ke ->relationship().
                        Forms\Components\Select::make('product_ids')
                            ->label('Master Menu')
                            ->multiple()
                            ->options(fn () => Product::query()->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->preload()
                            ->native(false)
                            ->columnSpan(2)
                            ->dehydrated(false)
                            ->afterStateHydrated(fn (Forms\Components\Select $component, ?Recipe $record) => $component->state(
                                $record?->products()->pluck('id')->all() ?? []
                            ))
                            ->saveRelationshipsUsing(function (Forms\Components\Select $component, Recipe $record) {
                                static::syncProducts($record, array_map('intval', (array) $component->getState()));
                            })
                            ->helperText(
                                'Menu jual resep ini disiapkan otomatis dengan nama resep saat disimpan, dan hanya menu '
                                .'itu yang bisa dipesan di PO. Pilih menu lama (V2) di sini bila menu ini sudah ada, '
                                .'supaya harga dan riwayatnya terbawa.'
                            ),

                        Forms\Components\Toggle::make('is_active')
                            ->label('Aktif')
                            ->default(true),
                    ])
                    ->columns(3),

                Forms\Components\Section::make('Hasil Produksi & Harga')
                    ->schema([
                        Forms\Components\TextInput::make('yield_qty')
                            ->label('Jumlah Hasil')
                            ->numeric()
                            ->required()
                            ->minValue(0.0001)
                            ->step('any')
                            ->default(1)
                            ->helperText('Hasil satu kali produksi resep ini.'),

                        Forms\Components\Select::make('yield_unit')
                            ->label('Satuan Hasil')
                            ->required()
                            ->searchable()
                            ->native(false)
                            ->default('porsi')
                            ->formatStateUsing(fn ($state) => Unit::canonical($state))
                            ->options(fn (?Recipe $record, Get $get) => static::unitOptions($record?->yield_unit, $get('yield_unit'))),

                        Forms\Components\TextInput::make('target_price')
                            ->label('Harga Jual Target')
                            ->prefix('Rp')
                            ->numeric()
                            ->minValue(0)
                            // Revisi 3 Nov 2026: harga yang ditetapkan tim menu adalah
                            // harga lapak; harga jual umum ditentukan admin.
                            ->helperText('Bila diisi, angka inilah yang dipakai menilai profit, dan otomatis menjadi Harga Lapak produk yang tertaut di Admin App › Master Menu (bila resep ini dipakai satu produk saja; varian harga yang berbagi resep diisi admin). Harga Non Lapak diisi admin.'),

                        // Disimpan sebagai pecahan (0,40) tetapi diisi sebagai
                        // persen, karena begitulah angkanya dibicarakan. Nilai
                        // bawaan ikut diberikan sebagai pecahan supaya lewat
                        // formatStateUsing yang sama.
                        Forms\Components\TextInput::make('ohc_pct')
                            ->label('OHC')
                            ->suffix('%')
                            ->numeric()
                            ->required()
                            ->default(fn () => app(Settings::class)->percentAsFraction('recipe.default_ohc_pct'))
                            ->step('any')
                            ->formatStateUsing(fn (?string $state) => $state === null ? app(Settings::class)->get('recipe.default_ohc_pct') : round((float) $state * 100, 2))
                            ->dehydrateStateUsing(fn ($state) => (float) $state / 100),

                        Forms\Components\TextInput::make('profit_pct')
                            ->label('Target Profit')
                            ->suffix('%')
                            ->numeric()
                            ->required()
                            ->default(fn () => app(Settings::class)->percentAsFraction('recipe.default_profit_pct'))
                            ->step('any')
                            ->formatStateUsing(fn (?string $state) => $state === null ? app(Settings::class)->get('recipe.default_profit_pct') : round((float) $state * 100, 2))
                            ->dehydrateStateUsing(fn ($state) => (float) $state / 100)
                            ->helperText('Dipakai menilai apakah harga jualnya sudah memadai.'),
                    ])
                    ->columns(3),

                Forms\Components\Section::make('Rincian Bahan')
                    ->description('Sebuah baris menunjuk bahan, atau sub-menu, atau belum keduanya. Baris yang belum menunjuk apa pun masuk daftar bahan belum cocok.')
                    ->collapsible()
                    ->schema([
                        // Baris terlipat secara bawaan: resep bisa punya 40+ bahan, dan
                        // yang dibutuhkan saat membuka menu biasanya hanya daftarnya.
                        // Ditampilkan seperti Master Menu Revamp: dikelompokkan per
                        // Kelompok (komponen) dengan subtotalnya, tiap baris
                        // menunjukkan jumlah, harga satuan, total, dan sumbernya.
                        Forms\Components\Repeater::make('items')
                            ->label('')
                            ->view('filament.menu.recipe-items-repeater')
                            ->relationship()
                            ->orderColumn('sort_order')
                            ->reorderable()
                            ->collapsible()
                            ->collapsed()
                            ->itemLabel(fn (array $state) => trim(static::formatQty($state['qty'] ?? null).' '.($state['unit'] ?? '').' '.($state['raw_name'] ?? '')) ?: 'Baris baru')
                            ->defaultItems(0)
                            ->addActionLabel('Tambah Baris')
                            ->schema([
                                Forms\Components\TextInput::make('raw_name')
                                    ->label('Nama pada Resep')
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpan(['default' => 1, 'md' => 2])
                                    ->helperText('Teks asli dari resep; disimpan apa adanya agar baris salah tautan bisa ditelusuri.'),

                                // Tampil 2 desimal; nilai asli (sampai 4 desimal, warisan
                                // pembagian per porsi) dipertahankan selama pengguna tidak
                                // mengubah angkanya, supaya membuka-simpan resep tidak
                                // menggeser HPP.
                                Forms\Components\TextInput::make('qty')
                                    ->label('Jumlah')
                                    ->numeric()
                                    ->required()
                                    ->step('any')
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->formatStateUsing(fn ($state) => $state === null ? null : static::formatQty($state, '.'))
                                    ->dehydrateStateUsing(fn ($state, ?RecipeItem $record) => $record !== null && (float) $state === (float) static::formatQty($record->qty, '.')
                                        ? $record->qty
                                        : $state),

                                // Pilihan satuan dibatasi pada satuan yang bisa dihitung ke
                                // satuan harga bahan / satuan hasil sub-menu (registri +
                                // Konversi Satuan yang sudah diinput). Satuan lain hanya
                                // membuat baris tidak terhitung.
                                Forms\Components\Select::make('unit')
                                    ->label('Satuan')
                                    ->searchable()
                                    ->native(false)
                                    ->live()
                                    ->formatStateUsing(fn ($state) => Unit::canonical($state))
                                    ->options(fn (Get $get) => static::lineUnitOptions($get('inventory_item_id'), $get('ref_recipe_id'), $get('unit')))
                                    ->helperText(fn (Get $get) => static::lineUnitHint($get('inventory_item_id'), $get('ref_recipe_id'), $get('unit'))),

                                Forms\Components\Select::make('inventory_item_id')
                                    ->label('Bahan')
                                    ->options(fn (Get $get) => static::ingredientOptions($get('inventory_item_id')))
                                    ->searchable()
                                    ->native(false)
                                    ->live()
                                    ->columnSpan(['default' => 1, 'md' => 2])
                                    ->afterStateUpdated(function ($state, Set $set, Get $get) {
                                        if ($state && blank($get('raw_name'))) {
                                            $set('raw_name', (string) InventoryItem::query()->whereKey($state)->value('name'));
                                        }

                                        // Baris baru tanpa satuan langsung memakai satuan harga
                                        // bahannya; satuan yang sudah diisi tidak ditimpa, karena
                                        // mengganti satuan diam-diam berarti mengganti takaran.
                                        if ($state && blank($get('unit'))) {
                                            $set('unit', Unit::canonical(InventoryItem::query()->whereKey($state)->value('unit')));
                                        }
                                    }),

                                Forms\Components\Select::make('ref_recipe_id')
                                    ->label('Sub-Menu')
                                    ->options(fn (?RecipeItem $record, Get $get) => static::subRecipeOptions($record?->recipe_id))
                                    ->searchable()
                                    ->native(false)
                                    ->live()
                                    ->columnSpan(['default' => 1, 'md' => 2])
                                    ->rules([
                                        fn (Get $get): Closure => static::singleLinkRule($get),
                                    ])
                                    ->helperText('Isi salah satu saja: bahan atau sub-menu.'),

                                // Padanan "Snapshot" di Master Menu: harga per satuan baris
                                // untuk bahan yang belum ditautkan, supaya HPP-nya tetap
                                // terhitung sementara bahan masternya belum ada.
                                PriceInput::configure(Forms\Components\TextInput::make('unit_price_snapshot'))
                                    ->label('Harga Manual / Satuan')
                                    ->prefix('Rp')
                                    ->visible(fn (Get $get) => blank($get('inventory_item_id')) && blank($get('ref_recipe_id')))
                                    ->helperText('Hanya untuk baris yang belum ditautkan ke bahan atau sub-menu.')
                                    ->columnSpan(['default' => 1, 'md' => 2]),

                                Forms\Components\TextInput::make('section')
                                    ->label('Kelompok')
                                    ->maxLength(255)
                                    ->placeholder('mis. Bumbu Halus')
                                    ->datalist(fn (Get $get) => static::sectionSuggestions($get('../../items')))
                                    ->live(onBlur: true)
                                    ->helperText('Komponen tempat bahan ini dikelompokkan, mis. Ayam Balado atau Sambal.')
                                    ->columnSpan(['default' => 1, 'md' => 2]),

                                Forms\Components\TextInput::make('notes')
                                    ->label('Catatan')
                                    ->maxLength(255)
                                    ->columnSpan(['default' => 1, 'md' => 2]),
                            ])
                            ->columns(['default' => 1, 'md' => 4]),
                    ]),

                Forms\Components\Section::make('Template Kerja')
                    ->description('Pekerjaan paten untuk menu ini; disalin ke lembar kerja tiap SPK Produksi yang memasaknya.')
                    ->collapsed()
                    ->schema([
                        Forms\Components\Repeater::make('tasks')
                            ->label('')
                            ->relationship()
                            ->orderColumn('sort_order')
                            ->reorderable()
                            ->defaultItems(0)
                            ->addActionLabel('Tambah Pekerjaan')
                            ->itemLabel(fn (array $state) => trim(($state['task'] ?? '').' '.($state['object'] ?? '').' '.($state['quantity_text'] ?? '')) ?: 'Pekerjaan baru')
                            ->schema([
                                Forms\Components\TextInput::make('task')->label('Pekerjaan')->placeholder('potong / goreng')->required()->maxLength(255),
                                Forms\Components\TextInput::make('object')->label('Objek')->placeholder('ayam, wortel')->maxLength(255),
                                Forms\Components\TextInput::make('quantity_text')->label('Jumlah')->placeholder('25 gr')->maxLength(100),
                                Forms\Components\Select::make('pic')
                                    ->label('PIC Bawaan')
                                    ->options(fn () => \App\Models\ProductionWorker::options())
                                    ->searchable()
                                    ->native(false),
                            ])
                            ->columns(4),
                    ]),

                Forms\Components\Section::make('Catatan')
                    ->collapsed()
                    ->schema([
                        Forms\Components\Textarea::make('notes')
                            ->label('Catatan')
                            ->rows(3)
                            ->columnSpanFull(),

                        Forms\Components\Placeholder::make('snapshot')
                            ->label('Angka Bawaan Excel')
                            ->content(fn (?Recipe $record) => $record?->snapshot_hpp !== null
                                ? 'HPP '.number_format((float) $record->snapshot_hpp, 2, ',', '.')
                                    .' — dipakai hanya selama resep ini belum punya rincian bahan.'
                                : 'Tidak ada.')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Menu')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    // Kolom Jenis hanya tampil di layar lebar (lihat di bawah); di
                    // tab campuran sub-menu tetap ditandai lewat keterangan ini.
                    ->description(fn (Recipe $record, $livewire) => collect([
                        $record->jenis === Recipe::JENIS_SUB && ! static::tabHasSingleJenis($livewire) ? 'Sub-Menu' : null,
                        $record->kategori,
                    ])->filter()->implode(' · ')),

                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->badge()
                    ->color(fn (?string $state) => $state === Recipe::JENIS_SUB ? 'gray' : 'primary')
                    ->formatStateUsing(fn (?string $state) => Recipe::jenisOptions()[$state] ?? $state)
                    ->sortable()
                    // Di tab Menu Utama / Sub-Menu isinya pasti sama semua, dan di
                    // laptop (<1536px) tempatnya dipakai kolom lain supaya tabel
                    // tidak perlu digeser ke samping.
                    ->visibleFrom('2xl')
                    ->hidden(fn ($livewire) => static::tabHasSingleJenis($livewire)),

                TextColumn::make('items_count')
                    ->label('Baris')
                    ->counts('items')
                    ->alignRight()
                    ->toggleable(isToggledHiddenByDefault: true),

                // HPP tidak tersimpan sebagai kolom: angkanya harus selalu
                // mengikuti harga bahan terbaru, bukan angka yang membeku.
                TextColumn::make('hpp')
                    ->label('HPP / Hasil')
                    ->state(fn (Recipe $record) => static::costOf($record)['hpp_per_yield'])
                    ->money('IDR', locale: 'id')
                    ->alignRight()
                    ->description(fn (Recipe $record) => rtrim(rtrim(number_format((float) $record->yield_qty, 2, ',', '.'), '0'), ',')
                        .' '.$record->yield_unit),

                // Evaluasi terhadap harga jual nyata, seperti daftar Menu Utama /
                // Sub-Menu di Master Menu: harga target bila ada, else hitungan.
                TextColumn::make('total_biaya')
                    ->label('HPP + OHC')
                    ->state(fn (Recipe $record) => static::costOf($record)['total_biaya'])
                    ->money('IDR', locale: 'id')
                    ->alignRight()
                    ->visibleFrom('2xl')
                    ->toggleable(),

                TextColumn::make('harga_jual')
                    ->label('Harga Jual')
                    ->state(fn (Recipe $record) => static::costOf($record)['harga_jual_dipakai'])
                    ->money('IDR', locale: 'id')
                    ->alignRight()
                    ->description(fn (Recipe $record) => static::costOf($record)['pakai_target'] ? 'target' : 'hitungan')
                    ->toggleable(),

                TextColumn::make('profit_pct')
                    ->label('Profit %')
                    ->state(fn (Recipe $record) => static::costOf($record)['profit_pct_aktual'])
                    ->formatStateUsing(fn ($state) => number_format((float) $state * 100, 2, ',', '.').'%')
                    ->description(fn (Recipe $record) => 'margin '.number_format(static::costOf($record)['margin_pct_aktual'] * 100, 2, ',', '.').'%')
                    ->color(fn (Recipe $record) => static::costOf($record)['profit_ok'] ? 'success' : 'danger')
                    ->alignRight()
                    ->toggleable(),

                TextColumn::make('status_hitung')
                    ->label('Status Hitungan')
                    ->badge()
                    ->state(fn (Recipe $record) => static::costStatus($record))
                    ->color(fn (string $state) => match ($state) {
                        'Lengkap' => 'success',
                        'Angka Excel' => 'warning',
                        default => 'danger',
                    })
                    // Alasan "belum lengkap" sering datang dari dalam sub-menu
                    // (bahan belum tertaut, harga kosong, satuan tak terkonversi),
                    // jadi tim menu perlu melihat masalahnya, bukan hanya statusnya.
                    ->tooltip(fn (Recipe $record) => static::costIssueSummary($record)),

                TextColumn::make('products.name')
                    ->label('Produk')
                    ->listWithLineBreaks()
                    ->limitList(2)
                    ->expandableLimitedList()
                    ->placeholder('Belum dipetakan')
                    ->wrap()
                    ->searchable()
                    ->toggleable(),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(Recipe::jenisOptions()),

                Tables\Filters\SelectFilter::make('status_hitung')
                    ->label('Status Hitungan')
                    ->options(array_combine(static::COST_STATUSES, static::COST_STATUSES))
                    // Status dihitung di PHP (HPP tidak tersimpan sebagai kolom).
                    ->query(fn ($query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereIn('recipes.id', static::recipeIdsWithStatus($data['value']))
                        : $query),

                Tables\Filters\SelectFilter::make('kategori')
                    ->label('Kategori')
                    ->options(fn () => static::kategoriOptions()),

                // "Hanya yang perlu dicek" di Master Menu: profit nyata di bawah
                // target profit resepnya. Dihitung di PHP karena HPP tidak
                // tersimpan sebagai kolom.
                Tables\Filters\Filter::make('profit_di_bawah_target')
                    ->label('Profit di bawah target')
                    ->toggle()
                    ->query(fn ($query) => $query->whereIn('recipes.id', static::recipeIdsBelowTarget())),

                Tables\Filters\Filter::make('belum_dipetakan')
                    ->label('Belum dipetakan ke produk')
                    ->toggle()
                    ->query(fn ($query) => $query->unmapped()),

                Tables\Filters\Filter::make('punya_baris_yatim')
                    ->label('Punya bahan belum tertaut')
                    ->toggle()
                    ->query(fn ($query) => $query->whereHas('items', fn ($items) => $items->unmatched())),

                // Audit harga (revisi Des 2026): Harga Jual Target di luar kewajaran.
                Tables\Filters\Filter::make('rentang_harga_jual')
                    // Ditumpuk selebar kotak filter lain (dropdown filter resep satu kolom).
                    ->form([
                        MasterMenuResource::priceBound('dari', 'Harga jual target dari', '0'),
                        MasterMenuResource::priceBound('sampai', 'Harga jual target sampai', 'tanpa batas'),
                    ])
                    ->query(fn ($query, array $data) => $query
                        ->when(filled($data['dari'] ?? null), fn ($q) => $q->where('target_price', '>=', (float) $data['dari']))
                        ->when(filled($data['sampai'] ?? null), fn ($q) => $q->where('target_price', '<=', (float) $data['sampai'])))
                    ->indicateUsing(function (array $data): ?string {
                        $fmt = fn ($v) => 'Rp '.number_format((float) $v, 0, ',', '.');
                        $from = filled($data['dari'] ?? null) ? $fmt($data['dari']) : null;
                        $to = filled($data['sampai'] ?? null) ? $fmt($data['sampai']) : null;

                        return match (true) {
                            $from && $to => 'Harga jual target: '.$from.' – '.$to,
                            (bool) $from => 'Harga jual target ≥ '.$from,
                            (bool) $to => 'Harga jual target ≤ '.$to,
                            default => null,
                        };
                    }),

                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Status')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->actions([
                Tables\Actions\Action::make('hpp')
                    ->label('Analisa HPP')
                    ->icon('heroicon-m-calculator')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Analisa HPP')
                    ->url(fn (Recipe $record) => static::getUrl('hpp', ['record' => $record])),

                Tables\Actions\EditAction::make()->label('Edit')->iconButton()->tooltip('Edit'),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('pindah_jenis')
                        ->label(fn (Recipe $record) => $record->jenis === Recipe::JENIS_SUB ? 'Jadikan Menu Utama' : 'Jadikan Sub-Menu')
                        ->icon('heroicon-m-arrows-right-left')
                        ->authorize('update')
                        ->requiresConfirmation()
                        ->action(function (Recipe $record) {
                            $record->update([
                                'jenis' => $record->jenis === Recipe::JENIS_SUB ? Recipe::JENIS_UTAMA : Recipe::JENIS_SUB,
                            ]);

                            // Jadi Menu Utama = dijual, jadi perlu Master Menu.
                            app(MasterMenuSync::class)->ensureFor($record);
                        }),

                    // Menu Utama lama (mis. impor MMR) yang belum punya Master Menu.
                    Tables\Actions\Action::make('buat_master_menu')
                        ->label('Buat Master Menu')
                        ->icon('heroicon-m-plus-circle')
                        ->authorize('update')
                        ->visible(fn (Recipe $record) => $record->jenis === Recipe::JENIS_UTAMA
                            && ! $record->products()->where('origin', Product::ORIGIN_MENU)->exists())
                        ->requiresConfirmation()
                        ->modalDescription('Menu jual bernama resep ini disiapkan di Master Menu dan langsung bisa dipilih di PO. Menu lama (V2) yang tertaut atau bernama sama dipakai lebih dulu, supaya harganya terbawa.')
                        ->action(function (Recipe $record) {
                            app(MasterMenuSync::class)->ensureFor($record);

                            \Filament\Notifications\Notification::make()->title('Master Menu dibuat')->success()->send();
                        }),

                    Tables\Actions\DeleteAction::make()->label('Hapus'),
                ]),
            ])
            ->defaultSort('name');
    }

    /** Tab daftar yang isinya satu jenis saja (lihat ListRecipes::getTabs). */
    protected static function tabHasSingleJenis(mixed $livewire): bool
    {
        return in_array($livewire->activeTab ?? null, ['utama', 'sub', 'belum_dipetakan'], true);
    }

    /** @var array<int, array<string, mixed>> Hitungan HPP per resep dalam satu request. */
    protected static array $costCache = [];

    /** Aplikasi pemilik $costCache: satu instance = satu request (atau satu test). */
    protected static ?\WeakReference $costCacheOwner = null;

    /**
     * Hitungan HPP sebuah resep, sekali per request: beberapa kolom tabel
     * membaca hasil yang sama dan resep berlapis mahal dihitung ulang.
     *
     * Properti static bertahan sepanjang proses PHP, jadi cache dikosongkan
     * begitu instance aplikasinya berganti. Tanpa itu, test berikutnya dalam
     * satu proses (id resep mulai lagi dari 1) membaca HPP resep test lain.
     *
     * @return array<string, mixed>
     */
    public static function costOf(Recipe $recipe): array
    {
        if (static::$costCacheOwner?->get() !== app()) {
            static::$costCache = [];
            static::$costCacheOwner = \WeakReference::create(app());
        }

        return static::$costCache[$recipe->id] ??= app(RecipeCostService::class)->cost($recipe);
    }

    /** @return list<int> Resep aktif yang profit nyatanya di bawah target profit resep itu. */
    public static function recipeIdsBelowTarget(): array
    {
        return Recipe::query()
            ->where('is_active', true)
            ->get()
            ->reject(fn (Recipe $recipe) => static::costOf($recipe)['profit_ok'])
            ->pluck('id')
            ->all();
    }

    /**
     * Kategori menu yang sudah dipakai, sebagai pilihan (Master Kategori di
     * Master Menu). Tetap boleh mengetik kategori baru di form.
     *
     * @return array<string, string>
     */
    public static function kategoriOptions(): array
    {
        return Recipe::query()
            ->whereNotNull('kategori')
            ->where('kategori', '!=', '')
            ->distinct()
            ->orderBy('kategori')
            ->pluck('kategori', 'kategori')
            ->all();
    }

    public const COST_STATUSES = ['Lengkap', 'Belum Lengkap', 'Angka Excel', 'Resep Berputar'];

    /**
     * Resep (aktif maupun nonaktif) dengan status hitungan tertentu.
     *
     * @return list<int>
     */
    public static function recipeIdsWithStatus(string $status): array
    {
        return Recipe::query()
            ->get()
            ->filter(fn (Recipe $recipe) => static::costStatus($recipe) === $status)
            ->pluck('id')
            ->values()
            ->all();
    }

    /** Masalah hitungan sebuah resep untuk tooltip (paling banyak 5). */
    public static function costIssueSummary(Recipe $recipe): ?string
    {
        $issues = static::costOf($recipe)['issues'];

        if ($issues === []) {
            return null;
        }

        $shown = array_slice($issues, 0, 5);

        return implode(PHP_EOL, array_map(fn (string $issue) => '• '.$issue, $shown))
            .(count($issues) > 5 ? PHP_EOL.'…dan '.(count($issues) - 5).' masalah lain (lihat Analisa HPP).' : '');
    }

    /** Ringkas keadaan perhitungan sebuah resep menjadi satu kata. */
    public static function costStatus(Recipe $recipe): string
    {
        $cost = static::costOf($recipe);

        return match (true) {
            $cost['has_cycle'] => 'Resep Berputar',
            $cost['uses_snapshot'] => 'Angka Excel',
            $cost['issues'] !== [] => 'Belum Lengkap',
            default => 'Lengkap',
        };
    }

    /**
     * Jumlah untuk ditampilkan: paling banyak 2 desimal, nol di belakang dibuang.
     */
    public static function formatQty(mixed $value, string $decimalPoint = ','): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $formatted = number_format((float) $value, 2, $decimalPoint, '');

        return str_contains($formatted, $decimalPoint) ? rtrim(rtrim($formatted, '0'), $decimalPoint) : $formatted;
    }

    /**
     * Pilihan satuan, termasuk nilai lepas yang sudah ada di data.
     *
     * @return array<string, array<string, string>|string>
     */
    public static function unitOptions(?string ...$current): array
    {
        $options = UnitCatalog::groupedOptions();

        foreach ($current as $value) {
            if (filled($value) && ! UnitCatalog::isKnown($value)) {
                $options['Satuan Lain'][$value] = $value;
            }
        }

        return $options;
    }

    /**
     * Satuan tujuan sebuah baris: satuan harga bahan, atau satuan hasil
     * sub-menu. Null bila baris belum menunjuk keduanya.
     *
     * @return array{unit: string, item_id: int|null, label: string, note: string}|null
     */
    protected static function lineTarget(mixed $itemId, mixed $recipeId): ?array
    {
        if (filled($itemId)) {
            $item = InventoryItem::query()->find((int) $itemId, ['id', 'name', 'unit']);

            return $item && filled($item->unit)
                ? ['unit' => (string) Unit::canonical($item->unit), 'item_id' => $item->id, 'label' => 'satuan harga '.$item->name, 'note' => 'satuan harga bahan']
                : null;
        }

        if (filled($recipeId)) {
            $recipe = Recipe::query()->find((int) $recipeId, ['id', 'name', 'yield_unit']);

            return $recipe && filled($recipe->yield_unit)
                ? ['unit' => (string) Unit::canonical($recipe->yield_unit), 'item_id' => null, 'label' => 'satuan hasil '.$recipe->name, 'note' => 'satuan hasil sub-menu']
                : null;
        }

        return null;
    }

    /**
     * Satuan yang bisa dihitung ke satuan tujuan baris, beserta bacaannya
     * ("gram — 1 kg = 1000 gram", "ikat — 1 ikat = 100 gram"). Kandidatnya
     * satuan registri ditambah satuan pada aturan Konversi Satuan yang berlaku
     * untuk bahan itu; yang tidak tersambung tidak ditawarkan.
     *
     * @return array<string, string> satuan => bacaan
     */
    public static function convertibleUnits(string $target, ?int $itemId, string $targetNote = 'satuan harga'): array
    {
        $converter = app(IngredientUnitConverter::class);

        $candidates = collect([$target])
            ->merge(array_map(fn (Unit $unit) => $unit->value, Unit::cases()))
            ->merge(InventoryUnitConversion::query()->applicableTo($itemId)->get(['from_unit', 'to_unit'])
                ->flatMap(fn (InventoryUnitConversion $rule) => [$rule->from_unit, $rule->to_unit]))
            ->map(fn ($unit) => Unit::canonical((string) $unit))
            ->filter()
            ->unique(fn (string $unit) => mb_strtolower($unit));

        $options = [];

        foreach ($candidates as $unit) {
            if ($unit === $target) {
                $options[$unit] = $unit.' — '.$targetNote;

                continue;
            }

            $perUnit = $converter->convert(1.0, $unit, $target, $itemId);

            if ($perUnit === null || $perUnit <= 0) {
                continue;
            }

            // Dibaca dari sisi yang angkanya >= 1: "1 kg = 1000 gram", bukan "1 gram = 0,001 kg".
            $options[$unit] = $unit.' — '.($perUnit >= 1
                ? '1 '.$unit.' = '.static::formatQty($perUnit).' '.$target
                : '1 '.$target.' = '.static::formatQty(1 / $perUnit).' '.$unit);
        }

        return $options;
    }

    /**
     * Pilihan satuan sebuah baris resep. Bila baris sudah menunjuk bahan atau
     * sub-menu, hanya satuan yang bisa dihitung yang ditawarkan; satuan lama
     * yang tidak terhitung tetap tampil (ditandai) supaya isinya tidak hilang.
     *
     * @return array<string, array<string, string>|string>
     */
    public static function lineUnitOptions(mixed $itemId, mixed $recipeId, ?string $current): array
    {
        $target = static::lineTarget($itemId, $recipeId);

        if ($target === null) {
            return static::unitOptions($current);
        }

        $options = ['Bisa dihitung' => static::convertibleUnits($target['unit'], $target['item_id'], $target['note'])];
        $current = Unit::canonical($current);

        if (filled($current) && ! array_key_exists($current, $options['Bisa dihitung'])) {
            $options['Satuan sekarang — tidak terhitung'] = [$current => $current.' — tidak bisa dihitung'];
        }

        return $options;
    }

    /** Keterangan di bawah pilihan satuan: satuan tujuannya, dan peringatan bila tidak terhitung. */
    public static function lineUnitHint(mixed $itemId, mixed $recipeId, ?string $current): ?string
    {
        $target = static::lineTarget($itemId, $recipeId);

        if ($target === null) {
            return null;
        }

        $current = Unit::canonical($current);

        if (filled($current) && ! app(IngredientUnitConverter::class)->canConvert($current, $target['unit'], $target['item_id'])) {
            return 'Satuan "'.$current.'" tidak bisa dihitung ke '.$target['label'].' ('.$target['unit'].'). '
                .'Pilih salah satu satuan di daftar, atau tambahkan aturannya di Konversi Satuan.';
        }

        return 'Dihitung ke '.$target['label'].' ('.$target['unit'].'). Hanya satuan yang sudah punya konversi yang ditawarkan.';
    }

    /**
     * Kelompok yang sudah dipakai di resep ini, sebagai saran isian.
     *
     * @return list<string>
     */
    public static function sectionSuggestions(mixed $items): array
    {
        return collect(is_array($items) ? $items : [])
            ->pluck('section')
            ->map(fn ($section) => trim((string) $section))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** @var RecipeCostService|null Satu instance per request: memo sub-menu dipakai bersama semua baris. */
    protected static ?RecipeCostService $previewService = null;

    /** @var \WeakReference|null Aplikasi pemilik (lihat costOf). */
    protected static ?\WeakReference $previewOwner = null;

    /**
     * Harga satuan, total, sumber, dan masalah satu baris form resep -- dari
     * isian form (belum tentu tersimpan), memakai perhitungan HPP yang sama.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function linePreview(array $state, ?int $recipeId = null): array
    {
        if (static::$previewOwner?->get() !== app()) {
            static::$previewService = null;
            static::$previewOwner = \WeakReference::create(app());
        }

        $service = static::$previewService ??= app(RecipeCostService::class);

        $item = new RecipeItem([
            'raw_name' => (string) ($state['raw_name'] ?? ''),
            'section' => $state['section'] ?? null,
            'inventory_item_id' => filled($state['inventory_item_id'] ?? null) ? (int) $state['inventory_item_id'] : null,
            'ref_recipe_id' => filled($state['ref_recipe_id'] ?? null) ? (int) $state['ref_recipe_id'] : null,
            'qty' => is_numeric($state['qty'] ?? null) ? (float) $state['qty'] : 0,
            'unit' => Unit::canonical($state['unit'] ?? null),
            'unit_price_snapshot' => is_numeric($state['unit_price_snapshot'] ?? null) ? (float) $state['unit_price_snapshot'] : null,
        ]);

        $line = $service->previewLine($item, $recipeId);
        $line['linked_name'] = $item->inventory_item_id
            ? $item->inventoryItem()->value('name')
            : ($item->ref_recipe_id ? $item->refRecipe()->value('name') : null);

        return $line;
    }

    /**
     * Bahan yang bisa dipilih pada baris resep.
     *
     * Bucket induk sengaja tidak ikut: menautkan baris resep ke bucket "Bahan
     * Baku" akan membuat HPP-nya memakai harga bucket, bukan harga bahannya.
     *
     * @return array<int, string>
     */
    public static function ingredientOptions(mixed $current = null): array
    {
        return InventoryItem::query()
            ->ingredients()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $current))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Sub-menu yang bisa dirujuk sebuah baris.
     *
     * Resep tidak boleh merujuk dirinya sendiri; putaran yang lebih panjang
     * tetap terdeteksi saat perhitungan, tetapi yang paling mudah terjadi --
     * dan paling mudah dicegah -- adalah rujukan ke diri sendiri.
     *
     * @return array<int, string>
     */
    public static function subRecipeOptions(?int $excludeRecipeId = null): array
    {
        return Recipe::query()
            ->when($excludeRecipeId, fn ($query) => $query->whereKeyNot($excludeRecipeId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** Sebuah baris menunjuk bahan atau sub-menu, tidak keduanya sekaligus. */
    protected static function singleLinkRule(Get $get): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get) {
            if (filled($value) && filled($get('inventory_item_id'))) {
                $fail('Baris ini menunjuk bahan sekaligus sub-menu. Pilih salah satu; biayanya tidak bisa dihitung dua kali.');
            }
        };
    }

    /**
     * Dua pintu ke resource yang sama: Menu Utama (yang dijual) dan Sub Menu
     * (komponen di dalam menu lain). Keduanya tab di daftar resep; di sidebar
     * dipisah karena tim menu bekerja per jenis. Halaman resep tertentu
     * menyalakan pintu sesuai jenis resepnya.
     *
     * @return array<\Filament\Navigation\NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $isSubPage = function (): bool {
            if (request()->query('activeTab') === 'sub') {
                return true;
            }

            $record = request()->route('record');

            return $record !== null && Recipe::query()->whereKey($record)->value('jenis') === Recipe::JENIS_SUB;
        };
        $onResource = fn () => request()->routeIs(static::getRouteBaseName().'.*');

        return [
            \Filament\Navigation\NavigationItem::make('Menu Utama')
                ->group(static::getNavigationGroup())
                ->icon('heroicon-o-book-open')
                ->isActiveWhen(fn () => $onResource() && ! $isSubPage())
                ->badge(static::getNavigationBadge(), color: static::getNavigationBadgeColor())
                ->badgeTooltip(static::getNavigationBadgeTooltip())
                ->sort(10)
                ->url(static::getUrl('index', ['activeTab' => 'utama'])),

            \Filament\Navigation\NavigationItem::make('Sub Menu')
                ->group(static::getNavigationGroup())
                ->icon('heroicon-o-square-3-stack-3d')
                ->isActiveWhen(fn () => $onResource() && $isSubPage())
                ->sort(11)
                ->url(static::getUrl('index', ['activeTab' => 'sub'])),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Recipe::query()->whereHas('items', fn ($items) => $items->unmatched())->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Resep yang masih punya bahan belum tertaut.';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRecipes::route('/'),
            'create' => Pages\CreateRecipe::route('/create'),
            'hpp' => Pages\RecipeCostBreakdown::route('/{record}/hpp'),
            'edit' => Pages\EditRecipe::route('/{record}/edit'),
        ];
    }

    /**
     * Ganti daftar produk yang menunjuk resep ini. Produk yang dilepas kembali
     * ke daftar kerja pencocokan; produk yang ditambah otomatis ditandai
     * perlu resep.
     *
     * @param  list<int>  $productIds
     */
    public static function syncProducts(Recipe $record, array $productIds): void
    {
        Product::query()->where('recipe_id', $record->id)->whereNotIn('id', $productIds)->update(['recipe_id' => null]);
        Product::query()->whereIn('id', $productIds)->update(['recipe_id' => $record->id, 'needs_recipe' => true]);
    }
}
