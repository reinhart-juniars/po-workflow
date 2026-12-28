<?php

use App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\ListInventoryItems;
use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\User;
use Livewire\Livewire;

/*
 * Des 2026: item "air kelapa" terhapus padahal dipakai 4 resep. Foreign key
 * resep nullOnDelete, jadi tautannya putus tanpa pesan dan HPP-nya rusak.
 */

beforeEach(function () {
    $this->user = User::factory()->create(['force_password_change' => false, 'is_active' => true]);
    $this->user->assignRole('admin');
    $this->actingAs($this->user);
});

function itemHapus(string $nama): InventoryItem
{
    return InventoryItem::query()->create([
        'name' => $nama,
        'unit' => 'ml',
        'unit_price' => 5,
        'category' => InventoryItem::CATEGORY_RAW_MATERIAL,
        'is_active' => true,
    ]);
}

function resepPemakai(InventoryItem $item, string $nama, bool $aktif = true): RecipeItem
{
    $recipe = Recipe::query()->create(['name' => $nama, 'jenis' => Recipe::JENIS_UTAMA, 'yield_qty' => 1, 'yield_unit' => 'porsi', 'ohc_pct' => 0, 'profit_pct' => 0.25, 'is_active' => $aktif]);

    return RecipeItem::query()->create(['recipe_id' => $recipe->id, 'inventory_item_id' => $item->id, 'raw_name' => $item->name, 'qty' => 150, 'unit' => 'ml']);
}

it('menolak menghapus bahan yang dipakai resep dari daftar maupun halaman edit', function () {
    $dipakai = itemHapus('air kelapa');
    $baris = resepPemakai($dipakai, 'Empal Kuning');

    Livewire::test(ListInventoryItems::class)
        ->callTableAction('delete', $dipakai)
        ->assertNotified('Item tidak bisa dihapus');
    Livewire::test(EditInventoryItem::class, ['record' => $dipakai->getRouteKey()])
        ->callAction('delete')
        ->assertNotified('Item tidak bisa dihapus');

    expect($dipakai->fresh())->not->toBeNull()
        ->and($baris->fresh()->inventory_item_id)->toBe($dipakai->id)
        ->and(AuditLog::query()->where('entity', 'inventory_item')->exists())->toBeFalse();

    // Kontrol positif: item yang tidak dipakai tetap bisa dihapus dari kedua tombol.
    $dariDaftar = itemHapus('Bebas Daftar');
    $dariEdit = itemHapus('Bebas Edit');

    Livewire::test(ListInventoryItems::class)->callTableAction('delete', $dariDaftar);
    Livewire::test(EditInventoryItem::class, ['record' => $dariEdit->getRouteKey()])->callAction('delete');

    expect($dariDaftar->fresh())->toBeNull()
        ->and($dariEdit->fresh())->toBeNull();
});

it('menyebut nama resep pemakai, termasuk yang nonaktif', function () {
    $item = itemHapus('air kelapa');
    resepPemakai($item, 'Ayam Bakar');
    resepPemakai($item, 'Empal Kuning', aktif: false);
    resepPemakai($item, 'Iga Bakar');
    resepPemakai($item, 'Nasi Kalasan');

    expect($item->deletionBlockers())->toBe(['resep (4: Ayam Bakar, Empal Kuning, Iga Bakar, dan 1 lainnya)']);
});

it('menolak penghapusan dari kode, bukan hanya dari tombol', function () {
    $item = itemHapus('air kelapa');
    resepPemakai($item, 'Empal Kuning');

    expect(fn () => $item->delete())->toThrow(DomainException::class, 'Empal Kuning')
        ->and($item->fresh())->not->toBeNull();
});

it('menolak menghapus item yang punya riwayat kartu stok', function () {
    $item = itemHapus('Ayam Bakar Utuh');
    InventoryMovement::query()->create(['inventory_item_id' => $item->id, 'moved_at' => '2026-12-11', 'type' => 'opening', 'qty' => 5, 'unit' => 'ml', 'unit_price' => 5, 'total_value' => 25]);

    expect(fn () => $item->delete())->toThrow(DomainException::class, 'kartu stok (1)')
        ->and(InventoryMovement::query()->where('inventory_item_id', $item->id)->count())->toBe(1);
});

it('mencatat siapa yang menghapus item dan isi terakhirnya', function () {
    $item = itemHapus('Item Salah Ketik');

    Livewire::test(ListInventoryItems::class)->callTableAction('delete', $item);

    $log = AuditLog::query()->where('entity', 'inventory_item')->sole();

    expect($log->action)->toBe('deleted')
        ->and($log->entity_id)->toBe($item->id)
        ->and($log->user_id)->toBe($this->user->id)
        ->and($log->message)->toContain('Item Salah Ketik')
        ->and((float) $log->before_json['unit_price'])->toBe(5.0);
});
