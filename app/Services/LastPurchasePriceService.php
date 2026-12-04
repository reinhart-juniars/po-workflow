<?php

namespace App\Services;

use App\Models\InventoryPurchase;
use Illuminate\Database\Eloquent\Builder;

/**
 * Harga beli terakhir per bahan (revisi Des 2026): diambil dari pembelian
 * yang dicatat per jumlah -- Form Kebutuhan (Harga Beli saat barang
 * diterima), Tagihan Pembelian, atau Jumlah Masuk Stok -- berkondisi Baik.
 * Pembelian nominal saja (qty 1 = rupiah) tidak punya harga per satuan, jadi
 * tidak dipakai.
 */
class LastPurchasePriceService
{
    /**
     * @param  array<int, int>  $itemIds
     * @return array<int, array{price: float, date: \Illuminate\Support\Carbon, supplier: ?string, qty: float}>
     */
    public function forItems(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $result = [];

        $purchases = InventoryPurchase::query()
            ->whereIn('inventory_item_id', array_values(array_unique($itemIds)))
            ->addsToStock()
            ->where(fn (Builder $query) => static::quantityBased($query))
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->get(['id', 'inventory_item_id', 'transaction_date', 'qty', 'stock_qty', 'total_value', 'supplier_name', 'purchase_bill_id', 'requisition_id', 'cash_out_id', 'payable_id']);

        foreach ($purchases as $purchase) {
            if (isset($result[$purchase->inventory_item_id])) {
                continue;
            }

            $qty = $purchase->stock_qty !== null ? (float) $purchase->stock_qty : (float) $purchase->qty;

            if ($qty <= 0) {
                continue;
            }

            $result[$purchase->inventory_item_id] = [
                'price' => round((float) $purchase->total_value / $qty, 2),
                'date' => $purchase->transaction_date,
                'supplier' => $purchase->supplier_name,
                'qty' => $qty,
            ];
        }

        return $result;
    }

    /** @return array{price: float, date: \Illuminate\Support\Carbon, supplier: ?string, qty: float}|null */
    public function forItem(int $itemId): ?array
    {
        return $this->forItems([$itemId])[$itemId] ?? null;
    }

    /** Pembelian yang jumlahnya diketahui (bukan nominal saja). */
    public static function quantityBased(Builder $query): Builder
    {
        return $query->whereNotNull('stock_qty')
            ->orWhereNotNull('purchase_bill_id')
            ->orWhere(fn (Builder $q) => $q->whereNotNull('requisition_id')->whereNull('cash_out_id')->whereNull('payable_id'));
    }
}
