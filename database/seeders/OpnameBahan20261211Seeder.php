<?php

namespace Database\Seeders;

use App\Filament\Pages\IngredientStockCount;
use App\Services\IngredientStockCountService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Hitung fisik opname bahan 11 Des 2026 dari tim inventory, diposting ke Kartu
 * Stok lewat jalur yang sama dengan Import Excel di halaman Opname Bahan
 * (IngredientStockCountService): selisih terhadap saldo 11 Des jadi Barang
 * Hilang/Temuan, bahan yang belum pernah tercatat jadi Saldo Awal.
 *
 * Idempoten: dijalankan ulang, saldo 11 Des sudah sama dengan hitungannya, jadi
 * tidak ada gerakan baru. Berhenti tanpa menulis apa pun kalau ada bahan yang
 * hilang dari daftar opname atau satuannya sudah berubah sejak 14 Des (jumlah
 * di data ini dalam satuan lama).
 *
 *   php artisan db:seed --class=OpnameBahan20261211Seeder --force
 */
class OpnameBahan20261211Seeder extends Seeder
{
    public const COUNT_DATE = '2026-12-11';

    public const NOTES = 'hitung fisik tim inventory (rilis v3.2.16)';

    /** @var array<int, array{0: float|int, 1: string}>|null id bahan => [jumlah, satuan]; null = data rilis */
    public ?array $counts = null;

    public function run(IngredientStockCountService $service): void
    {
        $counts = $this->counts ?? require database_path('data/opname_bahan_2026_12_11.php');

        $items = IngredientStockCount::stockIngredients()
            ->whereIn('id', array_keys($counts))
            ->get(['id', 'name', 'unit'])
            ->keyBy('id');

        $missing = collect(array_keys($counts))->diff($items->keys());

        if ($missing->isNotEmpty()) {
            throw new RuntimeException('Opname 11 Des dibatalkan: bahan tidak ada di daftar Opname Bahan: '.$missing->implode(', '));
        }

        $unitChanged = collect($counts)
            ->filter(fn (array $row, int $id) => mb_strtolower(trim((string) $items[$id]->unit)) !== mb_strtolower(trim((string) $row[1])))
            ->map(fn (array $row, int $id) => "{$items[$id]->name} ({$row[1]} -> {$items[$id]->unit})");

        if ($unitChanged->isNotEmpty()) {
            throw new RuntimeException('Opname 11 Des dibatalkan: satuan bahan berubah sejak 14 Des: '.$unitChanged->implode(', '));
        }

        $summary = $service->record(
            Carbon::parse(self::COUNT_DATE),
            collect($counts)->map(fn (array $row) => $row[0])->all(),
            self::NOTES,
        );

        $this->command?->info('Opname bahan 11 Des: '.json_encode($summary));
    }
}
