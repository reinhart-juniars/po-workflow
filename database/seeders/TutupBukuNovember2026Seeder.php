<?php

namespace Database\Seeders;

use App\Models\FinalReportOverride;
use App\Models\InventoryItem;
use App\Models\StockOpname;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Tutup buku November 2026 = Laporan Final yang sudah diterima klien (dibuat di V2
 * dari lembar manual "Neraca 3S", identik dengan laporan_final_20261101_20261130.pdf).
 *
 * Dua hal, keduanya idempoten (aman dijalankan ulang):
 *  1. FinalReportOverride November 2026: Laporan Final & Analisa HPP November
 *     menampilkan angka itu persis.
 *  2. Opname nilai 30 Nov 2026 untuk bahan kategori "Bahan Baku" (95.437.403) dan
 *     "Packaging" (35.359.467) = Sisa Stok 130.796.870, supaya Bahan Baku Lama
 *     Desember mulai dari angka final November.
 *
 *   php artisan db:seed --class=TutupBukuNovember2026Seeder --force
 */
class TutupBukuNovember2026Seeder extends Seeder
{
    public const OPNAME_DATE = '2026-11-30';

    public const OPNAME_NOTES = 'Tutup buku Nov 2026 (Laporan Final)';

    /** Sisa stok 30 Nov 2026 per bucket kategori stok (nama bucket => nilai). */
    public const ENDING_STOCK = [
        'Bahan Baku' => 95_437_403,
        'Packaging' => 35_359_467,
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $override = FinalReportOverride::query()->whereDate('period_month', '2026-11-01')->first()
                ?? new FinalReportOverride(['period_month' => '2026-11-01']);

            $override->fill(
                [
                    'balance_sheet' => [
                        'assets' => [
                            ['label' => 'Kas', 'amount' => 660_055_186, 'details' => ['Kas Setara Kas' => 660_055_186, 'Mayapada' => 0]],
                            ['label' => 'Piutang Usaha', 'amount' => 25_713_000],
                            ['label' => 'Aktiva Tetap', 'amount' => 579_136_867, 'details' => ['Inventaris Lama' => 573_745_958, 'Peralatan Baru' => 5_390_909]],
                            ['label' => 'Persediaan', 'amount' => 130_796_870, 'details' => ['Stok Bahan Baku' => 95_437_403, 'Packaging' => 35_359_467]],
                        ],
                        'liability' => ['label' => 'Kewajiban', 'amount' => 0],
                        'capital' => ['label' => 'Modal', 'amount' => 457_816_758],
                        'wealth' => ['label' => 'Kekayaan', 'amount' => 937_885_165],
                    ],
                    'profit_loss' => [
                        'penjualan' => 199_087_500,
                        'bahan_baku_lama' => 128_231_939,
                        'bahan_baku_baru' => 122_228_440,
                        'sisa_stok' => 130_796_870,
                        'pengeluaran' => [
                            ['label' => 'Keperluan Produksi', 'amount' => 6_887_999],
                            ['label' => 'Lain-Lain', 'amount' => 1_217_100],
                            ['label' => 'Salary', 'amount' => 34_597_000],
                            ['label' => 'Pajak', 'amount' => 1_346_475],
                            ['label' => 'Transportasi', 'amount' => 757_000],
                            ['label' => 'Perawatan', 'amount' => 1_910_000],
                            ['label' => 'ATK', 'amount' => 5_400],
                        ],
                    ],
                    'notes' => 'Laporan Final November 2026 (lembar Neraca 3S, sama dengan V2)',
                ]
            )->save();

            foreach (self::ENDING_STOCK as $bucketName => $value) {
                $bucketId = $this->bucketId($bucketName);
                // Dicari dengan whereDate (bukan updateOrCreate) karena SQLite menyimpan tanggal beserta jam.
                $opname = StockOpname::query()
                    ->where('inventory_item_id', $bucketId)
                    ->whereDate('opname_date', self::OPNAME_DATE)
                    ->first() ?? new StockOpname(['inventory_item_id' => $bucketId, 'opname_date' => self::OPNAME_DATE]);

                $opname->fill(['qty' => 1, 'unit_cost' => $value, 'notes' => self::OPNAME_NOTES])->save();
            }
        });
    }

    /** Bucket kategori stok dengan nama itu; harus tepat satu, kalau tidak berhenti. */
    protected function bucketId(string $name): int
    {
        $ids = InventoryItem::query()
            ->buckets()
            ->whereIn('category', InventoryItem::stockCategories())
            ->where('name', $name)
            ->pluck('id');

        if ($ids->count() !== 1) {
            throw new RuntimeException("Bucket stok \"{$name}\" harus tepat satu, ditemukan {$ids->count()}.");
        }

        return (int) $ids->first();
    }
}
