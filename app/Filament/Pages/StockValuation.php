<?php

namespace App\Filament\Pages;

use App\Filament\Resources\StockOpnameResource;
use App\Services\StockValuationService;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Nilai Stok Akhir Bulan: nilai rupiah komponen bahan yang ada di gudang, dihitung
 * dari Opname Bahan (saldo Kartu Stok) x harga master, lalu dikunci per bulan
 * (StockValuationService). Angka ini Sisa Stok di Laba Rugi dan Persediaan di Neraca.
 */
class StockValuation extends Page implements HasForms
{
    use \App\Filament\Concerns\PageInPanel;
    use InteractsWithForms;

    protected static string $ownerPanel = 'admin';

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Nilai Stok Akhir Bulan';

    protected static ?int $navigationSort = 36;

    protected static ?string $slug = 'nilai-stok-akhir-bulan';

    protected static string $view = 'filament.pages.stock-valuation';

    protected static ?string $title = 'Nilai Stok Akhir Bulan';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('inventory.manage') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(['month' => now()->format('Y-m')]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('month')
                    ->label('Bulan')
                    ->options(fn () => collect(range(0, 12))
                        ->mapWithKeys(fn (int $back) => [
                            now()->startOfMonth()->subMonthsNoOverflow($back)->format('Y-m') => now()->startOfMonth()->subMonthsNoOverflow($back)->translatedFormat('F Y'),
                        ])
                        ->all())
                    ->required()
                    ->native(false)
                    ->live(),
            ])
            ->statePath('data');
    }

    /** @return array<string, mixed> hasil StockValuationService::compute() */
    public function getResult(): array
    {
        return app(StockValuationService::class)->compute($this->month());
    }

    public function canLock(): bool
    {
        return ! $this->month()->endOfMonth()->startOfDay()->gt(now()->startOfDay());
    }

    public function lock(): void
    {
        abort_unless(static::canAccess(), 403);

        try {
            $result = app(StockValuationService::class)->save($this->month(), auth()->id());
        } catch (InvalidArgumentException $exception) {
            Notification::make()->danger()->title('Nilai stok belum dikunci')->body($exception->getMessage())->send();

            return;
        }

        $rupiah = fn (float $value) => 'Rp '.number_format($value, 0, ',', '.');

        Notification::make()
            ->success()
            ->title('Nilai stok '.$this->month()->translatedFormat('F Y').' dikunci')
            ->body(collect($result['categories'])->map(fn (array $c) => $c['label'].' '.$rupiah($c['value']))->implode(', ')
                .'. Laba Rugi & Neraca kini membaca angka ini.')
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('riwayat')
                ->label('Riwayat & Inventaris')
                ->color('gray')
                ->url(StockOpnameResource::getUrl('index')),
        ];
    }

    protected function month(): Carbon
    {
        // Lewat tanggal 1: createFromFormat('Y-m') memakai hari ini sebagai tanggal (31 -> bulan berikutnya).
        return Carbon::parse(($this->data['month'] ?? now()->format('Y-m')).'-01')->startOfMonth();
    }
}
