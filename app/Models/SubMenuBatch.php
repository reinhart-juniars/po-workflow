<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu kali masak sub-menu dalam jumlah besar (batch) untuk stok.
 *
 * Gerakan kartu stoknya (jenis `batch`): bahan mentah keluar, stok sub-menu
 * masuk, nilainya sama -- lihat SubMenuStockService.
 */
class SubMenuBatch extends Model
{
    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'number',
        'recipe_id',
        'inventory_item_id',
        'batch_date',
        'qty',
        'unit',
        'total_cost',
        'unit_cost',
        'issues',
        'notes',
        'status',
        'cancelled_at',
        'cancelled_by',
        'created_by',
    ];

    protected $casts = [
        'batch_date' => 'date',
        'qty' => 'decimal:4',
        'total_cost' => 'decimal:2',
        'unit_cost' => 'decimal:4',
        'issues' => 'array',
        'cancelled_at' => 'datetime',
    ];

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function scopePosted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_POSTED);
    }
}
