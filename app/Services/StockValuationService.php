<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\StockOpname;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Nilai Stok Akhir Bulan dari Opname Bahan.
 *
 * Nilai per bahan = saldo Kartu Stok pada tanggal itu x harga master (harga
 * satuan, cadangan harga kemasan / isi). Kalau Opname Bahan dilakukan di tanggal
 * yang sama, saldo Kartu Stok = hitung fisik, jadi nilai ini = komponen bahan yang
 * benar-benar ada.
 *
 * Selalu untuk tanggal AKHIR BULAN, satu per bulan. save() mengunci nilai itu sebagai
 * stock opname per bahan, sehingga Laba Rugi (Sisa Stok / Bahan Baku Lama) dan Neraca
 * (Persediaan) membacanya lewat jalur yang sudah ada -- dan tidak ikut berubah kalau
 * harga master diubah sesudahnya. Semua nilai stok Bahan Baku/Packaging lain di bulan
 * itu (termasuk angka manual per kategori) diganti, supaya Laba Rugi yang membaca per
 * bulan tidak mencampur dua tanggal.
 */
class StockValuationService
{
    public const NOTES = 'Nilai stok: Kartu Stok x harga master';

    public function __construct(
        protected InventoryLedgerService $ledger,
    ) {}

    /**
     * @return array{
     *     date: string,
     *     categories: array<string, array{label: string, value: float, items: int, recorded: float|null}>,
     *     rows: Collection<int, array{id: int, name: string, unit: string, category: string, qty: float, price: float|null, value: float}>,
     *     negative: Collection<int, array{id: int, name: string, unit: string, qty: float}>,
     *     unpriced: Collection<int, array{id: int, name: string, unit: string, qty: float}>,
     *     total: float,
     * }
     */
    public function compute(CarbonInterface $month): array
    {
        $asOf = $month->copy()->endOfMonth()->toDateString();
        $items = InventoryItem::query()
            ->stockIngredients()
            ->whereIn('category', InventoryItem::stockCategories())
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'category', 'unit_price', 'pack_price', 'pack_qty', 'parent_id']);
        $balances = $this->ledger->balances($items->pluck('id')->all(), $asOf);

        $rows = collect();
        $negative = collect();
        $unpriced = collect();

        foreach ($items as $item) {
            $qty = (float) ($balances[$item->id] ?? 0);

            if ($qty < 0) {
                // Saldo minus tidak mungkin ada di gudang: biasanya barang masuk tidak
                // dicatat jumlahnya. Dinilai 0 sampai diopname.
                $negative->push(['id' => $item->id, 'name' => $item->name, 'unit' => $item->unit, 'qty' => $qty]);

                continue;
            }

            if ($qty == 0.0) {
                continue;
            }

            $price = $item->effectiveUnitPrice();

            if (! $price) {
                $unpriced->push(['id' => $item->id, 'name' => $item->name, 'unit' => $item->unit, 'qty' => $qty]);
            }

            $rows->push([
                'id' => $item->id,
                'name' => $item->name,
                'unit' => $item->unit,
                'category' => $item->category,
                'qty' => $qty,
                'price' => $price,
                'value' => round($qty * (float) $price, 2),
            ]);
        }

        $recorded = $this->recordedByCategory($asOf);
        $labels = InventoryItem::categoryOptions();
        $categories = [];

        foreach (InventoryItem::stockCategories() as $category) {
            $categoryRows = $rows->where('category', $category);
            $categories[$category] = [
                'label' => $labels[$category] ?? $category,
                'value' => round((float) $categoryRows->sum('value'), 2),
                'items' => $categoryRows->count(),
                'recorded' => $recorded[$category] ?? null,
            ];
        }

        return [
            'date' => $asOf,
            'categories' => $categories,
            'rows' => $rows->sortByDesc('value')->values(),
            'negative' => $negative,
            'unpriced' => $unpriced,
            'total' => round((float) $rows->sum('value'), 2),
        ];
    }

    /**
     * Kunci nilai per bahan sebagai Nilai Stok Akhir Bulan (tanggal akhir bulan).
     * Semua nilai stok kategori Bahan Baku/Packaging lain di bulan itu diganti.
     *
     * @return array<string, mixed> hasil compute() yang disimpan
     */
    public function save(CarbonInterface $month, ?int $userId = null): array
    {
        if ($month->copy()->endOfMonth()->startOfDay()->gt(now()->startOfDay())) {
            // Sebelum akhir bulan, saldo Kartu Stok belum diopname: menguncinya mengisi
            // Sisa Stok dengan angka yang masih akan berubah.
            throw new InvalidArgumentException('Nilai stok '.$month->translatedFormat('F Y').' baru bisa dikunci mulai tanggal '.$month->copy()->endOfMonth()->format('d/m/Y').', sesudah Opname Bahan akhir bulan.');
        }

        $result = $this->compute($month);

        DB::transaction(function () use ($result, $userId) {
            $this->stockOpnamesInMonth($result['date'])->delete();

            foreach ($result['rows'] as $row) {
                StockOpname::query()->create([
                    'inventory_item_id' => $row['id'],
                    'opname_date' => $result['date'],
                    'qty' => $row['qty'],
                    'unit_cost' => (float) $row['price'],
                    'notes' => self::NOTES,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }
        });

        return $result;
    }

    /**
     * Nilai stok yang sudah tercatat di bulan itu per kategori (manual per
     * kategori atau hasil simpan sebelumnya); tidak ada kunci = belum ada.
     *
     * @return array<string, float>
     */
    public function recordedByCategory(string $date): array
    {
        return $this->stockOpnamesInMonth($date)
            ->join('inventory_items', 'inventory_items.id', '=', 'stock_opnames.inventory_item_id')
            ->groupBy('inventory_items.category')
            ->selectRaw('inventory_items.category as category, SUM(stock_opnames.total_value) as total')
            ->pluck('total', 'category')
            ->map(fn ($total) => round((float) $total, 2))
            ->all();
    }

    /** Nilai stok kategori Bahan Baku/Packaging di bulan tanggal itu. */
    protected function stockOpnamesInMonth(string $date)
    {
        $day = Carbon::parse($date);

        return StockOpname::query()
            ->whereDate('opname_date', '>=', $day->copy()->startOfMonth()->toDateString())
            ->whereDate('opname_date', '<=', $day->copy()->endOfMonth()->toDateString())
            ->whereIn('inventory_item_id', InventoryItem::query()->whereIn('category', InventoryItem::stockCategories())->select('id'));
    }
}
