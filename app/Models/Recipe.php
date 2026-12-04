<?php

namespace App\Models;

use App\Support\Units\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recipe extends Model
{
    /** Menu yang dijual ke pelanggan. */
    public const JENIS_UTAMA = 'utama';

    /** Komponen yang dipakai di dalam resep lain, mis. bumbu atau lauk. */
    public const JENIS_SUB = 'sub';

    protected $fillable = [
        'name',
        'name_norm',
        'jenis',
        'stock_item_id',
        'kategori',
        'yield_qty',
        'yield_unit',
        'ohc_pct',
        'profit_pct',
        'target_price',
        'snapshot_hpp',
        'snapshot_ohc',
        'snapshot_profit',
        'notes',
        'source_sheet',
        'source_recipe_id',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'yield_qty' => 'decimal:4',
        'ohc_pct' => 'decimal:4',
        'profit_pct' => 'decimal:4',
        'target_price' => 'decimal:2',
        'snapshot_hpp' => 'decimal:2',
        'snapshot_ohc' => 'decimal:2',
        'snapshot_profit' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // name_norm adalah pembanding tunggal saat impor dan pencocokan, jadi
        // tidak boleh bergantung pada pemanggil untuk mengisinya dengan benar.
        static::saving(function (self $recipe) {
            $recipe->name_norm = self::normalizeName($recipe->name);
            if ($recipe->isDirty('yield_unit')) {
                $recipe->yield_unit = Unit::canonical($recipe->yield_unit);
            }
        });

        // Hasil, OHC %, aktif/nonaktif ikut menentukan HPP produk.
        $queue = fn (self $recipe) => app(\App\Services\ProductRecipeCostSync::class)->queueRecipe($recipe->id);
        static::saved($queue);
        static::deleted($queue);

        // Master Menu buatan resep ini ikut nama & status aktifnya.
        static::updated(fn (self $recipe) => app(\App\Services\MasterMenuSync::class)->follow($recipe));
    }

    public static function normalizeName(?string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower((string) $name)) ?? '');
    }

    /** @return array<string, string> */
    public static function jenisOptions(): array
    {
        return [
            self::JENIS_UTAMA => 'Menu Utama',
            self::JENIS_SUB => 'Sub-Menu',
        ];
    }

    public function jenisLabel(): string
    {
        return self::jenisOptions()[$this->jenis] ?? (string) $this->jenis;
    }

    public function isSub(): bool
    {
        return $this->jenis === self::JENIS_SUB;
    }

    /** Resep ini dibawa dari aplikasi Master Menu Revamp (badge MMR), bukan dibuat di 3S ONE. */
    public function isFromMasterMenu(): bool
    {
        return $this->source_recipe_id !== null;
    }

    /** Satuan hasil produksi resep ini, bila dikenali registri satuan. */
    public function yieldUnit(): ?Unit
    {
        return Unit::tryFromAlias($this->yield_unit);
    }

    /**
     * Menu yang angkanya berasal dari Excel, bukan dari rincian bahan.
     *
     * Ditandai supaya laporan bisa membedakan HPP yang benar-benar dihitung
     * dari resep dengan HPP yang sekadar disalin.
     */
    public function usesSnapshot(): bool
    {
        return $this->snapshot_hpp !== null && $this->items()->count() === 0;
    }

    /** Item Kartu Stok sub-menu yang dikelola sebagai stok (Batch Sub-Menu). */
    public function stockItem(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'stock_item_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RecipeItem::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Produk penjualan yang dimasak dengan resep ini. Boleh lebih dari satu
     * karena master produk memisahkan varian harga (10K/12K/15K) yang isinya
     * sama; satu produk hanya menunjuk satu resep.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** Template kerja paten menu ini. */
    public function tasks(): HasMany
    {
        return $this->hasMany(RecipeTask::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Baris resep lain yang memakai resep ini sebagai sub-menu. */
    public function usedInItems(): HasMany
    {
        return $this->hasMany(RecipeItem::class, 'ref_recipe_id');
    }

    public function scopeUtama(Builder $query): Builder
    {
        return $query->where('jenis', self::JENIS_UTAMA);
    }

    public function scopeSub(Builder $query): Builder
    {
        return $query->where('jenis', self::JENIS_SUB);
    }

    /** Resep yang belum ditautkan ke satu pun produk yang dijual. */
    public function scopeUnmapped(Builder $query): Builder
    {
        return $query->whereDoesntHave('products');
    }
}
