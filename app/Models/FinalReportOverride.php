<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Angka manual Laporan Final untuk satu bulan penuh.
 *
 * balance_sheet: {assets: [{label, amount, details?}], liability: {label, amount}, capital: {label, amount}, wealth: {label, amount}}
 * profit_loss:   {penjualan, bahan_baku_lama, bahan_baku_baru, sisa_stok, pengeluaran: [{label, amount}]}
 *
 * Total, Bahan Baku Terpakai dan Laba dihitung ulang dari angka di atas, jadi tidak bisa tidak balance.
 */
class FinalReportOverride extends Model
{
    protected $fillable = [
        'period_month',
        'balance_sheet',
        'profit_loss',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_month' => 'date',
            'balance_sheet' => 'array',
            'profit_loss' => 'array',
        ];
    }

    /**
     * Laba rugi dari angka manual, bentuknya sama dengan finalStyleProfitLossForRange():
     *   Bahan Baku Terpakai = Lama + Baru - Sisa Stok
     *   Laba = Penjualan - Bahan Baku Terpakai - Total Pengeluaran
     *   Total (kanan) = Bahan Baku Terpakai + Pengeluaran + Laba = Penjualan (kiri)
     */
    public function profitLossReport(): array
    {
        $data = $this->profit_loss ?? [];
        $penjualan = round((float) ($data['penjualan'] ?? 0), 2);
        $bahanBakuLama = round((float) ($data['bahan_baku_lama'] ?? 0), 2);
        $bahanBakuBaru = round((float) ($data['bahan_baku_baru'] ?? 0), 2);
        $sisaStok = round((float) ($data['sisa_stok'] ?? 0), 2);
        $bahanBakuTerpakai = round($bahanBakuLama + $bahanBakuBaru - $sisaStok, 2);

        $pengeluaranRows = collect($data['pengeluaran'] ?? [])
            ->map(fn (array $row) => [
                'label' => (string) ($row['label'] ?? ''),
                'amount' => round((float) ($row['amount'] ?? 0), 2),
                'is_extra' => false,
            ])
            ->values()
            ->all();
        $totalPengeluaran = round((float) collect($pengeluaranRows)->sum('amount'), 2);
        $labaRugi = round($penjualan - $bahanBakuTerpakai - $totalPengeluaran, 2);

        return [
            'totalPenjualan' => $penjualan,
            'pendapatanLainRows' => [],
            'pendapatanLain' => 0.0,
            'totalPendapatan' => $penjualan,
            'bahanBakuLama' => $bahanBakuLama,
            'bahanBakuBaru' => $bahanBakuBaru,
            'sisaStok' => $sisaStok,
            'bahanBakuTerpakai' => $bahanBakuTerpakai,
            'pengeluaranRows' => $pengeluaranRows,
            'totalPengeluaran' => $totalPengeluaran,
            'labaRugi' => $labaRugi,
            'total' => round($bahanBakuTerpakai + $totalPengeluaran + $labaRugi, 2),
        ];
    }

    /**
     * Override hanya berlaku bila rentang laporan tepat satu bulan kalender penuh.
     */
    public static function forRange(CarbonInterface $dateFrom, CarbonInterface $dateTo): ?self
    {
        $isFullMonth = $dateFrom->isSameDay($dateFrom->copy()->startOfMonth())
            && $dateTo->isSameDay($dateFrom->copy()->endOfMonth());

        if (! $isFullMonth) {
            return null;
        }

        return static::query()
            ->whereDate('period_month', $dateFrom->copy()->startOfMonth()->toDateString())
            ->first();
    }

    /**
     * Override per bulan ('Y-m') untuk bulan yang SELURUHNYA tercakup dalam rentang.
     *
     * @return \Illuminate\Support\Collection<string, self>
     */
    public static function fullMonthsWithin(CarbonInterface $dateFrom, CarbonInterface $dateTo)
    {
        // whereDate, bukan whereBetween string: SQLite menyimpan tanggal beserta jam.
        return static::query()
            ->whereDate('period_month', '>=', $dateFrom->copy()->startOfMonth()->toDateString())
            ->whereDate('period_month', '<=', $dateTo->copy()->startOfMonth()->toDateString())
            ->get()
            ->filter(fn (self $override) => $override->period_month->copy()->startOfDay()->gte($dateFrom->copy()->startOfDay())
                && $override->period_month->copy()->endOfMonth()->startOfDay()->lte($dateTo->copy()->startOfDay()))
            ->keyBy(fn (self $override) => $override->period_month->format('Y-m'));
    }
}
