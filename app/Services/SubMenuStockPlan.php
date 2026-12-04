<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\Recipe;

/**
 * Jatah stok sub-menu selama satu penyusunan kebutuhan SPK.
 *
 * Diberikan ke RecipeCostService::requirements(): setiap kali penelusuran
 * resep bertemu sub-menu yang dikelola sebagai stok, kebutuhannya dipotong
 * dari sisa stok di sini lebih dulu (sisa itu berkurang untuk menu
 * berikutnya di SPK yang sama); hanya kekurangannya yang diurai jadi bahan
 * mentah.
 */
class SubMenuStockPlan
{
    /** @var array<int, float> id resep => sisa stok yang masih bisa dipotong */
    protected array $remaining = [];

    /** @var array<int, InventoryItem|null> */
    protected array $items = [];

    public function __construct(
        protected SubMenuStockService $service,
        protected ?int $exceptRequisitionId = null,
    ) {}

    /**
     * Potong stok sub-menu sebanyak mungkin (maks. $qty, dalam satuan hasil
     * resep). Mengembalikan jumlah yang dipotong.
     */
    public function take(Recipe $sub, float $qty): float
    {
        if ($sub->stock_item_id === null || $qty <= 0) {
            return 0.0;
        }

        $this->remaining[$sub->id] ??= $this->service->available($sub, $this->exceptRequisitionId);
        $take = round(min($qty, $this->remaining[$sub->id]), 4);

        if ($take <= 0) {
            return 0.0;
        }

        $this->remaining[$sub->id] = round($this->remaining[$sub->id] - $take, 4);

        return $take;
    }

    /** Item Kartu Stok sub-menu (untuk baris kebutuhan). */
    public function stockItem(Recipe $sub): ?InventoryItem
    {
        if ($sub->stock_item_id === null) {
            return null;
        }

        return $this->items[$sub->stock_item_id] ??= InventoryItem::query()->find($sub->stock_item_id);
    }
}
