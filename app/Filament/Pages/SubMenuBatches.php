<?php

namespace App\Filament\Pages;

use App\Models\Recipe;
use App\Models\SubMenuBatch;
use App\Services\SubMenuStockService;
use Filament\Actions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Batch Sub-Menu (revisi Des 2026 poin 3): dapur memasak sub-menu (sambal,
 * biang bumbu, ...) dalam jumlah besar untuk stok. Bahan mentahnya terpotong
 * dari kartu stok, stok sub-menunya bertambah; SPK yang membutuhkan sub-menu
 * itu memotong stoknya lebih dulu dan hanya mengurai kekurangannya.
 */
class SubMenuBatches extends Page implements HasForms, HasTable
{
    use \App\Filament\Concerns\PageInPanel;
    use InteractsWithForms;
    use InteractsWithTable;

    protected static string $ownerPanel = 'admin';

    protected static ?string $navigationIcon = 'heroicon-o-beaker';

    protected static ?string $navigationGroup = 'Produksi';

    protected static ?string $navigationLabel = 'Batch Sub-Menu';

    protected static ?int $navigationSort = 45;

    protected static ?string $slug = 'batch-sub-menu';

    protected static string $view = 'filament.pages.sub-menu-batches';

    protected static ?string $title = 'Batch Sub-Menu';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        // Dapur (produksi) yang memasak, gudang yang memegang stok.
        return auth()->user()?->canAny(['production.manage', 'inventory.manage']) ?? false;
    }

    public function getSubheading(): ?string
    {
        return 'Masak sub-menu untuk stok: bahan mentah terpotong sekarang, dan SPK yang memakainya memotong stok ini dulu sebelum mengurai bahan.';
    }

    public function mount(): void
    {
        $this->form->fill(['recipe_id' => null, 'qty' => null, 'batch_date' => now()->toDateString(), 'notes' => null]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Grid::make(4)->schema([
                    Select::make('recipe_id')
                        ->label('Sub-menu')
                        ->options(fn () => static::stockedRecipes()->pluck('name', 'id')->all())
                        ->searchable()
                        ->native(false)
                        ->required()
                        ->live()
                        ->helperText(fn () => static::stockedRecipes()->isEmpty() ? 'Belum ada sub-menu yang dikelola sebagai stok. Pakai tombol "Atur Sub-Menu Stok".' : null),
                    TextInput::make('qty')
                        ->label('Jumlah dibuat')
                        ->numeric()
                        ->minValue(0.0001)
                        ->step('any')
                        ->required()
                        ->live(debounce: 500)
                        ->suffix(fn () => $this->selectedRecipe()?->yield_unit),
                    DatePicker::make('batch_date')->label('Tanggal masak')->required()->native(false)->displayFormat('d/m/Y')->maxDate(now()),
                    TextInput::make('notes')->label('Catatan')->maxLength(150),
                ]),
            ])
            ->statePath('data');
    }

    /** @return Collection<int, Recipe> */
    public static function stockedRecipes(): Collection
    {
        return Recipe::query()
            ->sub()
            ->whereNotNull('stock_item_id')
            ->whereHas('stockItem', fn ($query) => $query->where('is_active', true))
            ->orderBy('name')
            ->get();
    }

    public function selectedRecipe(): ?Recipe
    {
        $id = $this->data['recipe_id'] ?? null;

        return $id ? Recipe::query()->find($id) : null;
    }

    /**
     * Bahan yang akan terpotong untuk isian form saat ini.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, total_cost: float, issues: array<int, string>}|null
     */
    public function getPreview(): ?array
    {
        $recipe = $this->selectedRecipe();
        $qty = (float) ($this->data['qty'] ?? 0);

        if (! $recipe || $qty <= 0) {
            return null;
        }

        return app(SubMenuStockService::class)->preview($recipe, $qty);
    }

    /**
     * Stok tiap sub-menu yang dikelola sebagai stok.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getStockRows(): Collection
    {
        $service = app(SubMenuStockService::class);

        return static::stockedRecipes()->load('stockItem')->map(fn (Recipe $recipe) => [
            'name' => $recipe->name,
            'unit' => $recipe->yield_unit,
            'balance' => $balance = $service->balance($recipe),
            'reserved' => $reserved = $service->reserved($recipe),
            'available' => round(max(0.0, $balance - $reserved), 4),
            'unit_price' => (float) ($recipe->stockItem?->unit_price ?? 0),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();
        $recipe = Recipe::query()->findOrFail($data['recipe_id']);

        try {
            $batch = app(SubMenuStockService::class)->produce($recipe, (float) $data['qty'], Carbon::parse($data['batch_date'])->toDateString(), $data['notes'] ?? null, auth()->id());
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title('Batch belum dicatat')->body(collect($exception->errors())->flatten()->implode(' '))->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Batch '.$batch->number.' tercatat')
            ->body(rtrim(rtrim(number_format((float) $batch->qty, 2, ',', '.'), '0'), ',').' '.$batch->unit.' '.$recipe->name.' masuk stok; bahan mentah senilai Rp '.number_format((float) $batch->total_cost, 0, ',', '.').' terpotong.')
            ->send();

        $this->form->fill(['recipe_id' => $recipe->id, 'qty' => null, 'batch_date' => $data['batch_date'], 'notes' => null]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Riwayat Batch')
            ->query(SubMenuBatch::query()->with(['recipe:id,name', 'creator:id,name']))
            ->columns([
                TextColumn::make('number')->label('No. Batch')->searchable(),
                TextColumn::make('batch_date')->label('Tanggal')->date('d/m/Y')->sortable(),
                TextColumn::make('recipe.name')->label('Sub-menu')->searchable()->wrap(),
                TextColumn::make('qty')->label('Jumlah')
                    ->formatStateUsing(fn ($state, SubMenuBatch $record) => rtrim(rtrim(number_format((float) $state, 2, ',', '.'), '0'), ',').' '.$record->unit)
                    ->alignEnd(),
                TextColumn::make('total_cost')->label('Biaya Bahan')->money('IDR', locale: 'id')->alignEnd()
                    ->description(fn (SubMenuBatch $record) => 'Rp '.number_format((float) $record->unit_cost, 0, ',', '.').' / '.$record->unit),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => $state === SubMenuBatch::STATUS_CANCELLED ? 'Dibatalkan' : 'Tercatat')
                    ->color(fn (string $state) => $state === SubMenuBatch::STATUS_CANCELLED ? 'gray' : 'success'),
                TextColumn::make('creator.name')->label('Dicatat oleh')->placeholder('-')->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('recipe_id')->label('Sub-menu')
                    ->options(fn () => Recipe::query()->sub()->whereNotNull('stock_item_id')->orderBy('name')->pluck('name', 'id')->all()),
                Tables\Filters\SelectFilter::make('status')->label('Status')
                    ->options([SubMenuBatch::STATUS_POSTED => 'Tercatat', SubMenuBatch::STATUS_CANCELLED => 'Dibatalkan']),
            ])
            ->actions([
                Tables\Actions\Action::make('batalkan')
                    ->label('Batalkan')
                    ->icon('heroicon-m-x-circle')
                    ->color('danger')
                    ->iconButton()
                    ->tooltip('Batalkan batch')
                    ->requiresConfirmation()
                    ->modalDescription('Gerakan kartu stok batch ini dihapus: bahan mentah kembali, stok sub-menu berkurang. Ditolak bila stoknya sudah terpakai SPK.')
                    ->visible(fn (SubMenuBatch $record) => ! $record->isCancelled())
                    ->action(function (SubMenuBatch $record) {
                        try {
                            app(SubMenuStockService::class)->cancel($record, auth()->id());
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title('Batch tidak dibatalkan')->body(collect($exception->errors())->flatten()->implode(' '))->send();

                            return;
                        }

                        Notification::make()->success()->title('Batch '.$record->number.' dibatalkan')->send();
                    }),
            ])
            ->defaultSort('batch_date', 'desc')
            ->emptyStateHeading('Belum ada batch');
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('atur')
                ->label('Atur Sub-Menu Stok')
                ->icon('heroicon-m-adjustments-horizontal')
                ->color('gray')
                ->modalDescription('Sub-menu yang dipilih dikelola sebagai stok: bisa dibuat per batch, dan SPK memotong stoknya dulu. Yang tidak dipilih kembali diurai jadi bahan mentah di setiap SPK.')
                ->fillForm(fn () => ['recipe_ids' => static::stockedRecipes()->pluck('id')->all()])
                ->form([
                    Select::make('recipe_ids')
                        ->label('Sub-menu yang dikelola sebagai stok')
                        ->multiple()
                        ->searchable()
                        ->options(fn () => Recipe::query()->sub()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
                ])
                ->action(function (array $data) {
                    $service = app(SubMenuStockService::class);
                    $chosen = collect($data['recipe_ids'] ?? [])->map(fn ($id) => (int) $id);
                    $errors = [];

                    foreach (static::stockedRecipes() as $recipe) {
                        if (! $chosen->contains($recipe->id)) {
                            $service->disable($recipe);
                        }
                    }

                    foreach (Recipe::query()->whereIn('id', $chosen)->get() as $recipe) {
                        try {
                            $service->enable($recipe);
                        } catch (ValidationException $exception) {
                            $errors[] = collect($exception->errors())->flatten()->implode(' ');
                        }
                    }

                    $errors === []
                        ? Notification::make()->success()->title('Sub-menu stok diperbarui')->send()
                        : Notification::make()->warning()->title('Sebagian sub-menu belum bisa dikelola sebagai stok')->body(implode("\n", $errors))->persistent()->send();
                })
                ->visible(fn () => static::canAccess()),
        ];
    }
}
