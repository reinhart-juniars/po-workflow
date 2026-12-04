<?php

namespace App\Services;

use App\Http\Controllers\Concerns\ResolvesCentralExpenseLocation;
use App\Models\CashAccount;
use App\Models\CashOut;
use App\Models\ExpenseCategory;
use App\Models\InventoryItem;
use App\Models\InventoryPurchase;
use App\Models\Payable;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alur uang di balik pembelian bahan baku.
 *
 * Sebuah pembelian tidak pernah berdiri sendiri: yang tunai harus punya
 * CashOut, yang kredit harus punya Payable, dan berpindah jenis pembayaran
 * berarti melepas pasangan yang lama. Kalau salah satu tertinggal, uang keluar
 * tercatat dua kali atau hilang sama sekali.
 *
 * Aturan itu dikumpulkan di sini supaya modul Blade dan panel Filament
 * memakai jalur yang sama persis, bukan dua salinan yang bisa menyimpang.
 */
class InventoryPurchaseFlowService
{
    use ResolvesCentralExpenseLocation;

    public function __construct(
        protected PurchaseStockSync $stock,
    ) {}

    /**
     * Simpan perubahan pembelian beserta jurnal kas/hutangnya.
     *
     * @param  array<string, mixed>  $data  Data yang sudah lolos validasi form.
     */
    public function update(InventoryPurchase $purchase, array $data, ?int $actorId = null): InventoryPurchase
    {
        $this->assertNotOnBill($purchase);
        $data = $this->normalize($data);
        $this->assertFlowRequirements($data);
        $quantity = $this->resolveQuantity($purchase, $data);

        DB::transaction(function () use ($purchase, $data, $actorId, $quantity) {
            $purchase->update([
                'inventory_item_id' => $data['inventory_item_id'],
                'transaction_date' => $data['transaction_date'],
                'qty' => $quantity['qty'],
                'stock_qty' => $quantity['stock_qty'],
                'unit_cost' => $quantity['unit_cost'],
                'total_value' => (float) $data['total_cost'],
                'payment_type' => $data['payment_type'],
                'condition' => $data['condition'] ?? $purchase->condition ?? InventoryPurchase::CONDITION_GOOD,
                'condition_notes' => $data['condition_notes'] ?? $purchase->condition_notes,
                'condition_checked_at' => $data['condition_checked_at'] ?? $purchase->condition_checked_at,
                'condition_checked_by' => $data['condition_checked_by'] ?? $purchase->condition_checked_by,
                'supplier_id' => $data['supplier_id'],
                'supplier_name' => $data['supplier_name'],
                'notes' => $data['notes'] ?? null,
                // Tautan ke Form Kebutuhan: pembeliannya tetap lahir di sini,
                // form hanya menjadi alasannya. Kosong bila tidak disebut.
                'requisition_id' => array_key_exists('requisition_id', $data) ? ($data['requisition_id'] ?: null) : $purchase->requisition_id,
                'updated_by' => $actorId,
            ]);

            $this->syncFinancialFlow($purchase, $data, $actorId);
            $this->stock->sync($purchase->refresh(), $actorId);
        });

        return $purchase->refresh();
    }

    /**
     * Jumlah & harga satuan yang disimpan untuk pembelian yang disunting.
     *
     * Accounting hanya mencatat rupiah; jumlah barang milik tim inventory.
     *
     *  - kartu stoknya dipegang Form Kebutuhan / Tagihan: jumlah aslinya
     *    dipertahankan, hanya harga satuannya mengikuti nilai baru;
     *  - bahan Kartu Stok dengan Jumlah Masuk Stok (diisi inventory di panel,
     *    opsional): jumlah itu masuk kartu stok. Form yang tidak mengirim
     *    stock_qty (form accounting) mempertahankan jumlah yang sudah ada;
     *  - selain itu: nominal saja, qty 1, tidak masuk kartu stok.
     *
     * @param  array<string, mixed>  $data
     * @return array{qty: float, stock_qty: ?float, unit_cost: float}
     */
    public function resolveQuantity(InventoryPurchase $purchase, array $data): array
    {
        $total = (float) $data['total_cost'];

        if ($this->stock->managedElsewhere($purchase) && (float) $purchase->qty > 0) {
            return ['qty' => (float) $purchase->qty, 'stock_qty' => $purchase->stock_qty === null ? null : (float) $purchase->stock_qty, 'unit_cost' => round($total / (float) $purchase->qty, 2)];
        }

        $item = InventoryItem::query()->with('parent')->find($data['inventory_item_id']);
        $stockQty = array_key_exists('stock_qty', $data)
            ? (filled($data['stock_qty']) ? round((float) $data['stock_qty'], 4) : null)
            // Bahan berganti: jumlah lama tidak lagi bermakna.
            : ((int) $purchase->inventory_item_id === (int) $data['inventory_item_id'] && $purchase->stock_qty !== null ? (float) $purchase->stock_qty : null);

        if (! $item?->isStockIngredient() || $stockQty === null || $stockQty <= 0) {
            return ['qty' => 1.0, 'stock_qty' => null, 'unit_cost' => $total];
        }

        return ['qty' => round($stockQty, 2), 'stock_qty' => $stockQty, 'unit_cost' => round($total / $stockQty, 2)];
    }

    /**
     * Buat pembelian baru beserta jurnal kas/hutangnya.
     *
     * Dipakai Form Kebutuhan saat Periksa: satu pembelian per baris bahan
     * dengan qty & harga beli yang sebenarnya, supaya nilai per bahan terbaca
     * di HPP dan nota tidak perlu diinput ulang oleh accounting.
     *
     * @param  array<string, mixed>  $data  inventory_item_id, transaction_date, qty, unit_cost,
     *                                      payment_type, expense_category_id/cash_account_id (tunai),
     *                                      supplier_id atau supplier_name, due_date (kredit), condition, condition_notes,
     *                                      requisition_id, purchase_bill_id, notes
     */
    public function create(array $data, ?int $actorId = null): InventoryPurchase
    {
        // Nilai dihitung dari harga presisi penuh (harga per gram bisa 4 desimal),
        // baru harga satuannya disimpan 2 desimal.
        $qty = round((float) $data['qty'], 2);
        $unitCost = round((float) $data['unit_cost'], 2);
        $data['total_cost'] = round((float) $data['qty'] * (float) $data['unit_cost'], 2);
        $data = $this->normalize($data);
        $this->assertFlowRequirements($data);

        return DB::transaction(function () use ($data, $qty, $unitCost, $actorId) {
            $purchase = InventoryPurchase::query()->create([
                'inventory_item_id' => $data['inventory_item_id'],
                'requisition_id' => $data['requisition_id'] ?? null,
                'purchase_bill_id' => $data['purchase_bill_id'] ?? null,
                'transaction_date' => $data['transaction_date'],
                'qty' => $qty,
                'unit_cost' => $unitCost,
                'total_value' => $data['total_cost'],
                'payment_type' => $data['payment_type'],
                'condition' => $data['condition'] ?? InventoryPurchase::CONDITION_GOOD,
                'condition_notes' => $data['condition_notes'] ?? null,
                'condition_checked_at' => now(),
                'condition_checked_by' => $actorId,
                'supplier_id' => $data['supplier_id'],
                'supplier_name' => $data['supplier_name'],
                'notes' => $data['notes'] ?? null,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            $this->syncFinancialFlow($purchase, $data, $actorId);

            return $purchase->refresh();
        });
    }

    /** Hapus pembelian beserta jurnal yang menempel padanya. */
    public function delete(InventoryPurchase $purchase): void
    {
        $this->assertNotOnBill($purchase);

        $purchase->load(['payable', 'cashOut']);

        DB::transaction(function () use ($purchase) {
            if ($purchase->payable && $purchase->payable->status !== 'unpaid') {
                throw ValidationException::withMessages([
                    'payment_type' => 'Pembelian stok kredit tidak bisa dihapus karena hutangnya sudah dibayar atau diproses.',
                ]);
            }

            $this->stock->remove($purchase);
            $purchase->cashOut?->delete();
            $purchase->payable?->delete();
            $purchase->delete();
        });
    }

    /**
     * Pembelian milik Tagihan Pembelian tidak diubah/dihapus satu per satu:
     * total tagihan dan hutangnya akan tidak cocok lagi, dan mengganti jenis
     * bayarnya menjadi tunai membuat uang keluar dua kali.
     */
    public function assertNotOnBill(InventoryPurchase $purchase): void
    {
        if ($purchase->purchase_bill_id) {
            $number = $purchase->purchaseBill()->value('number');

            throw ValidationException::withMessages([
                'payment_type' => 'Pembelian ini bagian dari Tagihan Pembelian '.$number.'; tidak bisa diubah atau dihapus sendiri.',
            ]);
        }
    }

    /**
     * Kelengkapan yang tidak bisa diwakili aturan validasi per-field.
     *
     * @param  array<string, mixed>  $data
     */
    public function assertFlowRequirements(array $data): void
    {
        $messages = [];

        if ($data['payment_type'] === 'payable' && blank($data['supplier_name'] ?? null)) {
            $messages['supplier_name'] = 'Supplier wajib diisi untuk pembelian kredit.';
        }

        if ($data['payment_type'] === 'cash') {
            if (blank($data['expense_category_id'] ?? null)) {
                $messages['expense_category_id'] = 'Kategori pengeluaran wajib dipilih untuk pembelian tunai.';
            }

            if (blank($data['cash_account_id'] ?? null)) {
                $messages['cash_account_id'] = 'Cash account wajib dipilih untuk pembelian tunai.';
            } elseif (! CashAccount::query()->whereKey($data['cash_account_id'])->exists()) {
                $messages['cash_account_id'] = 'Cash account tidak valid.';
            }

            if (filled($data['expense_category_id'] ?? null)) {
                $category = ExpenseCategory::query()->find($data['expense_category_id']);

                if (! $category || ! $category->isInventoryPurchase()) {
                    $messages['expense_category_id'] = 'Kategori untuk pembelian tunai harus bertipe Pembelian Stok.';
                }
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalize(array $data): array
    {
        $supplier = $this->resolveSupplier($data);
        $data['supplier_id'] = $supplier?->id;
        $data['supplier_name'] = $supplier?->name
            ?? (filled($data['supplier_name'] ?? null) ? trim((string) $data['supplier_name']) : null);

        // Jatuh tempo hanya bermakna untuk pembelian kredit. Bila kosong,
        // termin bayar supplier dipakai sebagai bawaan. Tagihan menyimpan
        // jatuh temponya sendiri.
        if (in_array($data['payment_type'] ?? null, ['cash', InventoryPurchase::PAYMENT_BILL], true)) {
            $data['due_date'] = null;
        } elseif (blank($data['due_date'] ?? null) && $supplier) {
            $data['due_date'] = $supplier->dueDateFor($data['transaction_date'] ?? null);
        }

        return $data;
    }

    /**
     * Supplier dari master: dipilih lewat id (form Filament), atau dicocokkan
     * dari nama yang diketik (form Blade). Nama yang tidak ada di master tetap
     * boleh -- disimpan apa adanya tanpa tautan.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveSupplier(array $data): ?Supplier
    {
        if (blank($data['supplier_id'] ?? null)) {
            return Supplier::findByName($data['supplier_name'] ?? null);
        }

        $supplier = Supplier::query()->find($data['supplier_id']);

        if (! $supplier) {
            throw ValidationException::withMessages([
                'supplier_id' => 'Supplier tidak ditemukan di master supplier.',
            ]);
        }

        return $supplier;
    }

    /** @param array<string, mixed> $data */
    protected function syncFinancialFlow(InventoryPurchase $purchase, array $data, ?int $actorId): void
    {
        // Bagian dari Tagihan Pembelian: hutang & pembayarannya dipegang
        // tagihan (PurchaseBillService), satu per nota -- bukan per baris.
        if ($data['payment_type'] === InventoryPurchase::PAYMENT_BILL) {
            $this->detachCashOut($purchase);
            $this->detachPayable($purchase);

            return;
        }

        if ($data['payment_type'] === 'cash') {
            $this->syncCashOut($purchase, $data, $actorId);
            $this->detachPayable($purchase);

            return;
        }

        $this->syncPayable($purchase, $data, $actorId);
        $this->detachCashOut($purchase);
    }

    /** @param array<string, mixed> $data */
    protected function syncCashOut(InventoryPurchase $purchase, array $data, ?int $actorId): void
    {
        $itemName = $purchase->item()->value('name') ?? 'Item inventory';

        $cashOut = CashOut::query()->updateOrCreate(
            ['id' => $purchase->cash_out_id],
            [
                'expense_category_id' => $data['expense_category_id'],
                'expense_location_id' => $this->centralExpenseLocationId(),
                'cash_account_id' => $data['cash_account_id'],
                'payable_id' => null,
                'amount' => (float) $data['total_cost'],
                'expense_date' => $data['transaction_date'],
                'description' => $data['notes'] ?? ('Pembelian stok '.$itemName),
                'is_adjustment' => false,
                'adjustment_note' => null,
                'adjusted_by' => null,
                'created_by' => $purchase->created_by ?? $actorId,
                'updated_by' => $actorId,
            ]
        );

        if ($purchase->cash_out_id !== $cashOut->id) {
            $purchase->update(['cash_out_id' => $cashOut->id]);
        }
    }

    /** @param array<string, mixed> $data */
    protected function syncPayable(InventoryPurchase $purchase, array $data, ?int $actorId): void
    {
        $itemName = $purchase->item()->value('name') ?? 'Item inventory';

        $payable = Payable::query()->updateOrCreate(
            ['id' => $purchase->payable_id],
            [
                'transaction_date' => $data['transaction_date'],
                'due_date' => $data['due_date'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'supplier_name' => $data['supplier_name'],
                'description' => 'Pembelian stok '.$itemName,
                'amount' => (float) $data['total_cost'],
                'status' => 'unpaid',
                'paid_at' => null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $purchase->created_by ?? $actorId,
                'updated_by' => $actorId,
            ]
        );

        if ($purchase->payable_id !== $payable->id) {
            $purchase->update(['payable_id' => $payable->id]);
        }
    }

    protected function detachCashOut(InventoryPurchase $purchase): void
    {
        if (! $purchase->cash_out_id) {
            return;
        }

        CashOut::query()->whereKey($purchase->cash_out_id)->delete();
        $purchase->update(['cash_out_id' => null]);
    }

    protected function detachPayable(InventoryPurchase $purchase): void
    {
        if (! $purchase->payable_id) {
            return;
        }

        $payable = $purchase->payable()->first();

        if ($payable && $payable->status !== 'unpaid') {
            throw ValidationException::withMessages([
                'payment_type' => 'Pembelian ini sudah terkait hutang yang tidak bisa dilepas karena sudah dibayar atau diproses.',
            ]);
        }

        $payable?->delete();
        $purchase->update(['payable_id' => null]);
    }
}
