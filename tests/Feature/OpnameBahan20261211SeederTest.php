<?php

use App\Models\FinalReportOverride;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Services\InventoryLedgerService;
use Database\Seeders\OpnameBahan20261211Seeder;

/*
 * Hitung fisik 11 Des 2026 (tim inventory) masuk Kartu Stok lewat jalur Opname
 * Bahan, ikut deploy v3.2.16. Gerakan sesudah 11 Des tetap ada.
 */

function opnameSeeder(array $counts): OpnameBahan20261211Seeder
{
    $seeder = new OpnameBahan20261211Seeder;
    $seeder->counts = $counts;

    return $seeder;
}

beforeEach(function () {
    $this->bucket = InventoryItem::query()->create(['name' => 'Bahan Baku', 'unit' => 'pcs', 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);
    $this->beras = InventoryItem::query()->create(['name' => 'Beras', 'unit' => 'gram', 'unit_price' => 15, 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'parent_id' => $this->bucket->id, 'is_active' => true]);
    $this->air = InventoryItem::query()->create(['name' => 'Air', 'unit' => 'ml', 'unit_price' => 0.05, 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'parent_id' => $this->bucket->id, 'is_active' => true]);
    $this->ledger = app(InventoryLedgerService::class);
});

it('sets the 11 December card balance to the physical count and keeps later movements', function () {
    $this->ledger->post($this->beras->id, InventoryMovement::TYPE_OPENING, 1_000, 'gram', '2026-11-30', 15);
    $this->ledger->post($this->beras->id, InventoryMovement::TYPE_USAGE, -400, 'gram', '2026-12-13', 15);

    app()->call([opnameSeeder([$this->beras->id => [3_000, 'gram'], $this->air->id => [26_000, 'ml']]), 'run']);

    // Beras: 1.000 -> hitung fisik 3.000 (temuan +2.000); Air belum pernah tercatat -> saldo awal.
    expect($this->ledger->balance($this->beras->id, '2026-12-11'))->toEqual(3_000.0)
        ->and($this->ledger->balance($this->air->id, '2026-12-11'))->toEqual(26_000.0)
        // Pemakaian 13 Des tetap mengurangi sesudahnya.
        ->and($this->ledger->balance($this->beras->id))->toEqual(2_600.0)
        ->and(InventoryMovement::query()->where('type', InventoryMovement::TYPE_ADJUSTMENT)->value('qty'))->toEqual('2000.0000');

    // Dijalankan ulang: tidak ada gerakan baru.
    $before = InventoryMovement::query()->count();
    app()->call([opnameSeeder([$this->beras->id => [3_000, 'gram'], $this->air->id => [26_000, 'ml']]), 'run']);

    expect(InventoryMovement::query()->count())->toBe($before);
});

it('refuses the whole sheet when an item is missing or its unit changed', function () {
    expect(fn () => app()->call([opnameSeeder([$this->beras->id => [3_000, 'gram'], 999_999 => [5, 'pcs']]), 'run']))
        ->toThrow(RuntimeException::class, 'bahan tidak ada di daftar Opname Bahan: 999999');

    expect(fn () => app()->call([opnameSeeder([$this->beras->id => [3, 'kg']]), 'run']))
        ->toThrow(RuntimeException::class, 'satuan bahan berubah');

    expect(InventoryMovement::query()->count())->toBe(0);

    // Kontrol: lembar yang cocok diposting.
    app()->call([opnameSeeder([$this->beras->id => [3_000, 'gram']]), 'run']);

    expect($this->ledger->balance($this->beras->id, '2026-12-11'))->toEqual(3_000.0);
});

it('ships a release sheet with the agreed corrections', function () {
    $counts = require database_path('data/opname_bahan_2026_12_11.php');

    expect($counts)->toHaveCount(605)
        // Air 26 liter, bukan 2.600.000.000 ml.
        ->and($counts[1241])->toBe([26000, 'ml'])
        // Bahan yang satuannya tidak bisa dikonversi sengaja tidak ikut.
        ->and(array_intersect_key($counts, array_flip([1618, 1497, 1295, 1211, 1245, 1484])))->toBe([]);
});

it('skips the release data migration on a database without the client items', function () {
    // RefreshDatabase sudah menjalankan semua migrasi tanpa error; datanya tidak tertulis.
    expect(FinalReportOverride::query()->count())->toBe(0)
        ->and(InventoryMovement::query()->count())->toBe(0);
});
