<?php

namespace App\Services;

use App\Models\InventoryMovement;
use App\Models\InventoryPurchase;
use App\Models\RequisitionLine;

/**
 * Pembelian yang diinput accounting -> Kartu Stok.
 *
 * Tagihan Pembelian dan Form Kebutuhan memposting gerakan stoknya sendiri.
 * Pembelian yang lahir dari Pengeluaran › Pembelian Stok (atau disunting di
 * Pembelian Bahan Baku) sebelumnya hanya mencatat rupiah, sehingga Kartu
 * Stok, Opname Bahan, dan stok di Item Inventaris tidak pernah bertambah.
 *
 * Aturannya: satu pembelian = paling banyak satu gerakan `purchase` yang
 * ditautkan lewat inventory_purchase_id, sebesar stock_qty dengan harga
 * total / stock_qty. Setiap kali pembelian disimpan, gerakan lamanya dibuang
 * lalu diposting ulang, jadi mengubah jumlah, tanggal, bahan, atau kondisi
 * selalu ikut ke kartu stok tanpa gerakan ganda.
 */
class PurchaseStockSync
{
    public function __construct(
        protected InventoryLedgerService $ledger,
    ) {}

    /**
     * Kartu stok pembelian ini dipegang dokumen lain: Tagihan Pembelian atau
     * baris Form Kebutuhan (diterima/rusak). Jangan diposting dua kali.
     */
    public function managedElsewhere(InventoryPurchase $purchase): bool
    {
        if ($purchase->purchase_bill_id !== null) {
            return true;
        }

        return RequisitionLine::query()
            ->where(fn ($query) => $query->where('inventory_purchase_id', $purchase->id)->orWhere('damaged_purchase_id', $purchase->id))
            ->exists();
    }

    /** Pembelian ini wajib membawa jumlah masuk stok (bahan Kartu Stok). */
    public function requiresQuantity(InventoryPurchase $purchase): bool
    {
        return ! $this->managedElsewhere($purchase) && (bool) $purchase->item?->isStockIngredient();
    }

    /** Samakan gerakan kartu stok dengan isi pembelian saat ini. */
    public function sync(InventoryPurchase $purchase, ?int $userId = null): void
    {
        if ($this->managedElsewhere($purchase)) {
            return;
        }

        $this->remove($purchase);

        $purchase->loadMissing('item.parent');
        $qty = (float) ($purchase->stock_qty ?? 0);

        if ($qty <= 0 || $purchase->isDamaged() || ! $purchase->item?->isStockIngredient()) {
            return;
        }

        $this->ledger->post(
            $purchase->inventory_item_id,
            InventoryMovement::TYPE_PURCHASE,
            $qty,
            (string) $purchase->item->unit,
            $purchase->transaction_date->toDateString(),
            // Harga per satuan dari nilai nota, presisi 4 desimal (harga per gram).
            round((float) $purchase->total_value / $qty, 4),
            [
                'inventory_purchase_id' => $purchase->id,
                'notes' => 'Pembelian stok'.($purchase->supplier_name ? ' dari '.$purchase->supplier_name : ''),
                'created_by' => $userId ?? $purchase->updated_by ?? $purchase->created_by,
            ],
        );
    }

    /**
     * Buang gerakan pembelian yang menempel. Dipanggil sebelum pembelian
     * dihapus: FK-nya nullOnDelete, jadi tanpa ini stoknya tertinggal tanpa
     * asal-usul.
     */
    public function remove(InventoryPurchase $purchase): void
    {
        if ($this->managedElsewhere($purchase)) {
            return;
        }

        InventoryMovement::query()
            ->where('inventory_purchase_id', $purchase->id)
            ->where('type', InventoryMovement::TYPE_PURCHASE)
            ->delete();
    }
}
