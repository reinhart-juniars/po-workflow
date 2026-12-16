<?php

namespace App\Filament\Pages;

use App\Exports\RecipePullExport;
use App\Models\Product;
use App\Models\Recipe;
use App\Services\MaterialBreakdownService;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Tarik Resep: kebutuhan bahan satu atau beberapa menu untuk jumlah berapa pun,
 * tanpa membuat SPK Produksi (revisi user Inventory, 6 Nov 2026). Padanan
 * dokumen SPK PRA di Master Menu Revamp (MMR): gudang menarik resep di sana lalu
 * menempelkan hasilnya ke berkas Excel sendiri.
 *
 * Hanya kalkulator: tidak ada baris tersimpan dan stok tidak bergerak. Pilihan
 * disimpan di properti komponen, breakdown dihitung ulang saat render.
 */
class RecipePull extends Page implements HasForms
{
    use \App\Filament\Concerns\PageInPanel;
    use InteractsWithForms;

    protected static string $ownerPanel = 'admin';

    protected static ?string $navigationGroup = 'Produksi';

    protected static ?string $navigationLabel = 'Tarik Resep';

    protected static ?string $navigationIcon = 'heroicon-o-calculator';

    protected static ?int $navigationSort = 32;

    protected static ?string $slug = 'tarik-resep';

    protected static string $view = 'filament.pages.recipe-pull';

    protected static ?string $title = 'Tarik Resep';

    /** Batas masuk akal per baris; menahan salah ketik, bukan aturan bisnis. */
    protected const MAX_QTY = 1000000;

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** @var list<array{recipe_id: int, qty: float}> Pilihan terakhir yang sudah lolos validasi. */
    public array $pulled = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('recipe.view') ?? false;
    }

    public function getSubheading(): ?string
    {
        return 'Hitung kebutuhan bahan tanpa membuat SPK. Tidak ada yang disimpan dan stok tidak berubah.';
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Repeater::make('lines')
                    ->label('Menu')
                    ->addActionLabel('Tambah menu')
                    ->defaultItems(1)
                    ->minItems(1)
                    ->reorderable(false)
                    ->columns(['default' => 1, 'md' => 4])
                    ->schema([
                        Select::make('recipe_id')
                            ->label('Menu / Sub-Menu')
                            ->options(fn () => $this->recipeOptions())
                            ->searchable()
                            ->required()
                            ->live()
                            ->native(false)
                            ->columnSpan(['md' => 3]),

                        TextInput::make('qty')
                            ->label('Jumlah')
                            ->placeholder('mis. 20')
                            ->numeric()
                            ->required()
                            ->rules(['gt:0'])
                            ->maxValue(self::MAX_QTY)
                            ->suffix(fn (Get $get) => $this->yieldUnit($get('recipe_id'))),

                        // Harga jual langsung terlihat begitu menu dipilih
                        // (revisi user, Des 2026), sebelum bahan ditarik.
                        Placeholder::make('harga_jual')
                            ->label('Harga jual')
                            ->content(fn (Get $get) => $this->salePriceSummary($get('recipe_id')))
                            ->visible(fn (Get $get) => filled($get('recipe_id')))
                            ->columnSpanFull(),
                    ]),
            ])
            ->statePath('data');
    }

    /** Validasi form, lalu tampilkan hasilnya. */
    public function calculate(): void
    {
        $this->pulled = collect($this->form->getState()['lines'])
            ->map(fn (array $line) => ['recipe_id' => (int) $line['recipe_id'], 'qty' => (float) $line['qty']])
            ->values()
            ->all();
    }

    /** @return array<string, mixed>|null */
    public function getBreakdown(): ?array
    {
        return $this->pulled === [] ? null : app(MaterialBreakdownService::class)->forRecipes($this->pulled);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('excel')
                ->label('Export Excel')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->visible(fn () => $this->pulled !== [])
                ->action(fn () => Excel::download(
                    new RecipePullExport($this->getBreakdown(), $this->getSalePriceRows()),
                    'tarik-resep-'.now()->format('Ymd_His').'.xlsx'
                )),
        ];
    }

    /**
     * Harga jual tiap menu yang ditarik, satu baris per menu jual (varian
     * harga 10K/12K yang berbagi resep tampil masing-masing). Nilai jual =
     * jumlah x harga dasar profit (Harga Lapak, atau Non Lapak bila lapak
     * kosong), sama dengan aturan harga PO.
     *
     * @return list<array{menu: string, qty: float, unit: string, sub: bool, product: ?string, lapak: ?float, non_lapak: ?float, value: ?float, target: ?float}>
     */
    public function getSalePriceRows(): array
    {
        if ($this->pulled === []) {
            return [];
        }

        $totals = [];
        foreach ($this->pulled as $line) {
            $totals[$line['recipe_id']] = ($totals[$line['recipe_id']] ?? 0.0) + $line['qty'];
        }

        $recipes = Recipe::query()->whereIn('id', array_keys($totals))->get()->keyBy('id');
        $products = $this->saleProducts(array_keys($totals));
        $rows = [];

        foreach ($totals as $recipeId => $qty) {
            $recipe = $recipes->get($recipeId);
            if (! $recipe) {
                continue;
            }

            $base = ['menu' => $recipe->name, 'qty' => $qty, 'unit' => $recipe->yield_unit ?: 'porsi', 'sub' => $recipe->jenis === Recipe::JENIS_SUB];

            foreach ($products->get($recipeId, collect()) as $product) {
                $price = $product->profitPrice();
                $rows[] = $base + [
                    'product' => $product->name,
                    'lapak' => $product->lapak_price === null ? null : (float) $product->lapak_price,
                    'non_lapak' => $product->base_price === null ? null : (float) $product->base_price,
                    'value' => $price > 0 ? round($qty * $price, 2) : null,
                    'target' => null,
                ];
            }

            if (! $products->has($recipeId)) {
                $target = $recipe->target_price === null ? null : (float) $recipe->target_price;
                $rows[] = $base + ['product' => null, 'lapak' => null, 'non_lapak' => null, 'value' => null, 'target' => $target];
            }
        }

        return $rows;
    }

    /** Ringkasan harga jual satu menu untuk keterangan di bawah pilihan menu. */
    protected function salePriceSummary(mixed $recipeId): HtmlString|string
    {
        $recipe = $recipeId ? Recipe::query()->find($recipeId) : null;
        if (! $recipe) {
            return '-';
        }

        $products = $this->saleProducts([$recipe->id])->get($recipe->id, collect());

        if ($products->isEmpty()) {
            $prefix = $recipe->jenis === Recipe::JENIS_SUB ? 'Sub-menu, tidak dijual sendiri' : 'Belum tertaut ke menu jual';

            return $recipe->target_price !== null
                ? $prefix.' · Harga jual target resep '.$this->rupiah((float) $recipe->target_price)
                : $prefix;
        }

        return new HtmlString($products->map(function (Product $product) use ($products) {
            $parts = [
                'Lapak '.($product->lapak_price === null ? '-' : $this->rupiah((float) $product->lapak_price)),
                'Non Lapak '.($product->base_price === null ? '-' : $this->rupiah((float) $product->base_price)),
            ];
            $name = $products->count() > 1 ? '<b>'.e($product->name).'</b>: ' : '';

            return $name.e(implode(' · ', $parts));
        })->implode('<br>'));
    }

    /**
     * Menu jual aktif per resep. Satu resep boleh dipakai beberapa varian harga.
     *
     * @param  list<int>  $recipeIds
     * @return Collection<int, Collection<int, Product>>
     */
    protected function saleProducts(array $recipeIds): Collection
    {
        return Product::query()
            ->where('active', true)
            ->whereIn('recipe_id', $recipeIds)
            ->orderBy('name')
            ->get(['id', 'name', 'recipe_id', 'lapak_price', 'base_price'])
            ->groupBy('recipe_id');
    }

    protected function rupiah(float $value): string
    {
        return 'Rp '.number_format($value, 0, ',', '.');
    }

    /** @return array<string, array<int, string>> Resep aktif, dikelompokkan per jenis. */
    protected function recipeOptions(): array
    {
        $recipes = Recipe::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'jenis']);

        return [
            'Menu Utama' => $recipes->where('jenis', '!=', Recipe::JENIS_SUB)->pluck('name', 'id')->all(),
            'Sub-Menu' => $recipes->where('jenis', Recipe::JENIS_SUB)->pluck('name', 'id')->all(),
        ];
    }

    protected function yieldUnit(mixed $recipeId): ?string
    {
        return $recipeId ? Recipe::query()->whereKey($recipeId)->value('yield_unit') : null;
    }
}
