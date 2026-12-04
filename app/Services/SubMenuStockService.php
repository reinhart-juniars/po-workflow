<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\PeriodClosing;
use App\Models\ProductionOrder;
use App\Models\Recipe;
use App\Models\RequisitionLine;
use App\Models\SubMenuBatch;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sub-menu sebagai stok (revisi Des 2026 poin 3).
 *
 * Sub-menu yang dimasak dalam jumlah besar (sambal, biang bumbu, ...) tidak
 * perlu dibuat ulang setiap hari. Sub-menu yang "dikelola sebagai stok" punya
 * item Kartu Stok sendiri di bawah bucket "Sub-Menu Jadi":
 *
 *   Batch      bahan mentah  -X (jenis batch)   stok sub-menu +X (jenis batch)
 *              nilainya sama: memindahkan persediaan, bukan pemakaian, jadi
 *              HPP tidak terhitung dua kali.
 *   SPK        kebutuhan sub-menu dipotong dari stoknya lebih dulu; yang tidak
 *              tertutup stok diurai jadi bahan mentah seperti biasa
 *              (SubMenuStockPlan). Pemakaiannya diposting saat SPK ditutup.
 *
 * Stok yang bisa dipotong = saldo kartu stok - yang sudah dijatah Form
 * Kebutuhan lain yang SPK-nya belum ditutup, supaya dua SPK terbuka tidak
 * memotong stok yang sama.
 */
class SubMenuStockService
{
    public const BUCKET_NAME = 'Sub-Menu Jadi';

    public function __construct(
        protected InventoryLedgerService $ledger,
        protected RecipeCostService $costs,
    ) {}

    /** Sub-menu ini sedang dikelola sebagai stok. */
    public function isStocked(Recipe $recipe): bool
    {
        if ($recipe->stock_item_id === null) {
            return false;
        }

        return (bool) InventoryItem::query()->whereKey($recipe->stock_item_id)->value('is_active');
    }

    /**
     * Kelola sub-menu sebagai stok: siapkan item Kartu Stok-nya (sekali saja;
     * mengaktifkan ulang memakai item yang sama supaya riwayatnya utuh).
     */
    public function enable(Recipe $recipe): InventoryItem
    {
        if (! $recipe->isSub()) {
            throw ValidationException::withMessages(['stock' => 'Hanya Sub-Menu yang bisa dikelola sebagai stok.']);
        }

        if ((float) $recipe->yield_qty <= 0 || blank($recipe->yield_unit)) {
            throw ValidationException::withMessages(['stock' => 'Isi jumlah & satuan hasil resep "'.$recipe->name.'" lebih dulu; stoknya dihitung dalam satuan hasil.']);
        }

        return DB::transaction(function () use ($recipe) {
            $price = (float) $this->costs->cost($recipe)['hpp_per_yield'];

            if ($recipe->stock_item_id && ($item = InventoryItem::query()->find($recipe->stock_item_id))) {
                InventoryItem::withoutPriceHistory(fn () => $item->update(['is_active' => true, 'name' => $recipe->name, 'unit' => $recipe->yield_unit]));

                return $item;
            }

            $bucket = InventoryItem::query()->firstOrCreate(
                ['name' => self::BUCKET_NAME, 'parent_id' => null],
                ['unit' => 'All', 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true,
                    'description' => 'Stok sub-menu hasil batch (dibuat otomatis).'],
            );

            $item = InventoryItem::withoutPriceHistory(fn () => InventoryItem::query()->create([
                'parent_id' => $bucket->id,
                'name' => $recipe->name,
                'unit' => $recipe->yield_unit,
                'category' => InventoryItem::CATEGORY_RAW_MATERIAL,
                'is_prepared' => true,
                'unit_price' => $price > 0 ? $price : null,
                'is_active' => true,
                'description' => 'Stok sub-menu dari resep "'.$recipe->name.'". Bertambah lewat Batch Sub-Menu, berkurang saat SPK yang memakainya ditutup.',
            ]));

            // Tanpa event resep: hanya tautan stok yang berubah, HPP & menu tidak.
            $recipe->forceFill(['stock_item_id' => $item->id])->saveQuietly();

            return $item;
        });
    }

    /** Berhenti mengelola sebagai stok: SPK kembali mengurai sub-menu ini jadi bahan mentah. */
    public function disable(Recipe $recipe): void
    {
        if ($recipe->stock_item_id) {
            InventoryItem::withoutPriceHistory(fn () => InventoryItem::query()->whereKey($recipe->stock_item_id)->update(['is_active' => false]));
        }
    }

    /** Saldo kartu stok sub-menu (semua tanggal). */
    public function balance(Recipe $recipe): float
    {
        return $recipe->stock_item_id ? $this->ledger->balance($recipe->stock_item_id) : 0.0;
    }

    /**
     * Stok yang sudah dijatah Form Kebutuhan lain yang SPK-nya belum ditutup
     * (pemakaiannya belum masuk kartu stok).
     */
    public function reserved(Recipe $recipe, ?int $exceptRequisitionId = null): float
    {
        if (! $recipe->stock_item_id) {
            return 0.0;
        }

        return round((float) RequisitionLine::query()
            ->where('inventory_item_id', $recipe->stock_item_id)
            ->when($exceptRequisitionId, fn ($query) => $query->where('requisition_id', '!=', $exceptRequisitionId))
            ->whereHas('requisition.productionOrder', fn ($query) => $query->whereNotIn('status', [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CANCELLED]))
            ->sum('required_qty'), 4);
    }

    /** Stok yang masih bisa dipotong SPK. */
    public function available(Recipe $recipe, ?int $exceptRequisitionId = null): float
    {
        if (! $this->isStocked($recipe)) {
            return 0.0;
        }

        return round(max(0.0, $this->balance($recipe) - $this->reserved($recipe, $exceptRequisitionId)), 4);
    }

    /** Rencana potong stok untuk satu penyusunan Form Kebutuhan. */
    public function planFor(?int $exceptRequisitionId = null): SubMenuStockPlan
    {
        return new SubMenuStockPlan($this, $exceptRequisitionId);
    }

    /**
     * Bahan mentah yang terpotong bila sub-menu dimasak sejumlah ini.
     *
     * @return array{rows: \Illuminate\Support\Collection<int, array<string, mixed>>, total_cost: float, issues: array<int, string>}
     */
    public function preview(Recipe $recipe, float $qty): array
    {
        $result = $this->costs->requirements($recipe, $qty);

        return ['rows' => $result['rows'], 'total_cost' => (float) $result['total_cost'], 'issues' => $result['issues']];
    }

    /** Catat satu batch: bahan mentah keluar, stok sub-menu masuk. */
    public function produce(Recipe $recipe, float $qty, string $date, ?string $notes = null, ?int $userId = null): SubMenuBatch
    {
        $qty = round($qty, 4);
        $day = Carbon::parse($date);

        if (! $this->isStocked($recipe)) {
            throw ValidationException::withMessages(['recipe_id' => 'Sub-menu "'.$recipe->name.'" belum dikelola sebagai stok.']);
        }

        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Jumlah batch harus lebih dari nol.']);
        }

        if ($day->isAfter(today())) {
            throw ValidationException::withMessages(['batch_date' => 'Tanggal batch tidak boleh di masa depan.']);
        }

        $this->assertOpenPeriod($day);

        $preview = $this->preview($recipe, $qty);

        if ($preview['rows']->isEmpty()) {
            throw ValidationException::withMessages(['recipe_id' => 'Resep "'.$recipe->name.'" belum punya bahan yang bisa dihitung; batch tidak dicatat.']);
        }

        $total = round((float) $preview['rows']->sum(fn (array $row) => (float) $row['qty'] * (float) ($row['unit_price'] ?? 0)), 2);
        $unitCost = round($total / $qty, 4);
        $stockItem = InventoryItem::query()->findOrFail($recipe->stock_item_id);

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($recipe, $qty, $day, $notes, $userId, $preview, $total, $unitCost, $stockItem) {
                    $batch = SubMenuBatch::query()->create([
                        'number' => $this->nextNumber($day),
                        'recipe_id' => $recipe->id,
                        'inventory_item_id' => $stockItem->id,
                        'batch_date' => $day->toDateString(),
                        'qty' => $qty,
                        'unit' => (string) $recipe->yield_unit,
                        'total_cost' => $total,
                        'unit_cost' => $unitCost,
                        'issues' => $preview['issues'] ?: null,
                        'notes' => filled($notes) ? trim((string) $notes) : null,
                        'status' => SubMenuBatch::STATUS_POSTED,
                        'created_by' => $userId,
                    ]);

                    $attributes = ['sub_menu_batch_id' => $batch->id, 'notes' => 'Batch '.$batch->number.' '.$recipe->name, 'created_by' => $userId];

                    foreach ($preview['rows'] as $row) {
                        if ((float) $row['qty'] <= 0) {
                            continue;
                        }

                        $price = $row['unit_price'] === null ? null : (float) $row['unit_price'];
                        $this->ledger->post((int) $row['inventory_item_id'], InventoryMovement::TYPE_BATCH, -(float) $row['qty'], (string) $row['unit'], $day->toDateString(), $price, $attributes);
                    }

                    $this->ledger->post($stockItem->id, InventoryMovement::TYPE_BATCH, $qty, (string) $stockItem->unit, $day->toDateString(), $unitCost, $attributes);

                    // Harga stok sub-menu = biaya batch terakhir; dipakai saat SPK memotongnya.
                    if ($unitCost > 0) {
                        InventoryItem::withoutPriceHistory(fn () => $stockItem->update(['unit_price' => $unitCost]));
                    }

                    return $batch;
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Batalkan batch yang salah catat: gerakannya dibuang. Ditolak bila stok
     * hasil batch itu sudah terpakai (saldo akan negatif).
     */
    public function cancel(SubMenuBatch $batch, ?int $userId = null): SubMenuBatch
    {
        if ($batch->isCancelled()) {
            throw ValidationException::withMessages(['batch' => 'Batch '.$batch->number.' sudah dibatalkan.']);
        }

        $this->assertOpenPeriod($batch->batch_date);

        return DB::transaction(function () use ($batch, $userId) {
            $balance = $this->ledger->balance($batch->inventory_item_id);

            if ($balance - (float) $batch->qty < -0.00005) {
                throw ValidationException::withMessages(['batch' => 'Stok hasil batch '.$batch->number.' sudah terpakai SPK (sisa '.$balance.' '.$batch->unit.'); batch tidak bisa dibatalkan.']);
            }

            InventoryMovement::query()->where('sub_menu_batch_id', $batch->id)->delete();

            $batch->update(['status' => SubMenuBatch::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $userId]);

            return $batch;
        });
    }

    /** BSM-20261204-01, urut per tanggal batch. */
    protected function nextNumber(Carbon $day): string
    {
        $prefix = 'BSM-'.$day->format('Ymd').'-';
        $last = SubMenuBatch::query()->where('number', 'like', $prefix.'%')->orderByDesc('number')->value('number');
        $seq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
    }

    protected function assertOpenPeriod(Carbon $day): void
    {
        if (PeriodClosing::query()->where('period_month', $day->month)->where('period_year', $day->year)->exists()) {
            throw ValidationException::withMessages(['batch_date' => 'Periode '.$day->translatedFormat('F Y').' sudah ditutup.']);
        }
    }
}
