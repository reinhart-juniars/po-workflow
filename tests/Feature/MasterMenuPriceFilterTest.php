<?php

use App\Filament\Menu\Resources\MasterMenuResource\Pages\ListMasterMenus;
use App\Models\Product;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/**
 * Revisi Des 2026 poin 6: tim menu mengaudit harga -- filter Master Menu
 * menurut rentang harga (HPP / Harga Lapak / Harga Non Lapak) dan menu yang
 * harga jualnya di bawah HPP, supaya harga yang salah ketik cepat ketemu.
 */
beforeEach(function () {
    Role::findOrCreate('menu', 'web');
    $this->timMenu = User::factory()->create(['is_active' => true, 'force_password_change' => false]);
    $this->timMenu->assignRole('menu');

    $menu = fn (string $name, ?float $hpp, ?float $lapak, ?float $nonLapak) => Product::query()->create([
        'name' => $name, 'sku' => $name, 'unit' => 'porsi', 'active' => true,
        'raw_material_cost' => $hpp, 'lapak_price' => $lapak, 'base_price' => $nonLapak ?? 0,
    ]);

    $this->murah = $menu('NASI KUNING', 6000, 10000, 12000);
    $this->sedang = $menu('NASI AYAM', 9000, 15000, 18000);
    $this->mahal = $menu('NASI BEBEK', 15000, 25000, 30000);
    // Salah ketik: harga lapak 1.500 padahal HPP 8.000.
    $this->salah = $menu('NASI PECEL', 8000, 1500, 14000);
});

function daftarMenu()
{
    return Livewire::actingAs(test()->timMenu)->test(ListMasterMenus::class)->removeTableFilter('menu_jual');
}

it('menyaring menu menurut rentang harga lapak', function () {
    daftarMenu()
        ->filterTable('rentang_harga', ['kolom' => 'lapak_price', 'dari' => 12000, 'sampai' => 20000])
        ->assertCanSeeTableRecords([$this->sedang])
        ->assertCanNotSeeTableRecords([$this->murah, $this->mahal, $this->salah]);
});

it('menyaring menurut HPP atau harga non lapak dengan batas satu sisi', function () {
    daftarMenu()
        ->filterTable('rentang_harga', ['kolom' => 'raw_material_cost', 'dari' => 9000, 'sampai' => null])
        ->assertCanSeeTableRecords([$this->sedang, $this->mahal])
        ->assertCanNotSeeTableRecords([$this->murah, $this->salah]);

    daftarMenu()
        ->filterTable('rentang_harga', ['kolom' => 'base_price', 'dari' => null, 'sampai' => 14000])
        ->assertCanSeeTableRecords([$this->murah, $this->salah])
        ->assertCanNotSeeTableRecords([$this->sedang, $this->mahal]);
});

it('menampilkan semua menu bila rentang harga dikosongkan', function () {
    daftarMenu()
        ->filterTable('rentang_harga', ['kolom' => 'lapak_price', 'dari' => null, 'sampai' => null])
        ->assertCanSeeTableRecords([$this->murah, $this->sedang, $this->mahal, $this->salah]);
});

it('menemukan menu yang harga lapaknya di bawah HPP', function () {
    daftarMenu()
        ->filterTable('di_bawah_hpp', true)
        ->assertCanSeeTableRecords([$this->salah])
        ->assertCanNotSeeTableRecords([$this->murah, $this->sedang, $this->mahal]);
});

it('menyaring resep menurut rentang harga jual target', function () {
    $resep = fn (string $name, ?float $target) => App\Models\Recipe::query()->create([
        'name' => $name, 'jenis' => App\Models\Recipe::JENIS_UTAMA, 'yield_qty' => 1, 'yield_unit' => 'porsi',
        'ohc_pct' => 0.4, 'profit_pct' => 0.25, 'target_price' => $target, 'is_active' => true,
    ]);

    $wajar = $resep('Nasi Ayam Bakar', 18000);
    $salah = $resep('Nasi Ayam Geprek', 1800);

    Livewire::actingAs($this->timMenu)->test(App\Filament\Menu\Resources\RecipeResource\Pages\ListRecipes::class)
        ->filterTable('rentang_harga_jual', ['dari' => null, 'sampai' => 5000])
        ->assertCanSeeTableRecords([$salah])
        ->assertCanNotSeeTableRecords([$wajar]);
});

it('menyaring resep yang status hitungannya belum lengkap dan menunjukkan alasannya', function () {
    $bucket = App\Models\InventoryItem::query()->create(['name' => 'Bahan Baku', 'unit' => 'All', 'category' => App\Models\InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);
    $beras = App\Models\InventoryItem::query()->create(['parent_id' => $bucket->id, 'name' => 'Beras', 'unit' => 'gram', 'unit_price' => 15, 'category' => App\Models\InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);
    $resep = fn (string $name, string $jenis = App\Models\Recipe::JENIS_UTAMA) => App\Models\Recipe::query()->create([
        'name' => $name, 'jenis' => $jenis, 'yield_qty' => 1, 'yield_unit' => 'porsi', 'ohc_pct' => 0.4, 'profit_pct' => 0.25, 'is_active' => true,
    ]);
    $baris = fn ($recipe, array $attrs) => App\Models\RecipeItem::query()->create($attrs + ['recipe_id' => $recipe->id, 'raw_name' => 'x', 'qty' => 100, 'unit' => 'gram']);

    $lengkap = $resep('Nasi Putih Box');
    $baris($lengkap, ['inventory_item_id' => $beras->id]);

    $yatim = $resep('Nasi Uduk Box');
    $baris($yatim, ['raw_name' => 'santan']);

    // Kasus yang tidak kelihatan: sub-menu ditakar "gram" padahal hasilnya "porsi".
    $sub = $resep('Nasi Putih', App\Models\Recipe::JENIS_SUB);
    $baris($sub, ['inventory_item_id' => $beras->id]);
    $satuan = $resep('Nasi Ayam Box');
    $baris($satuan, ['ref_recipe_id' => $sub->id, 'raw_name' => 'nasi putih']);

    $daftar = fn () => Livewire::actingAs($this->timMenu)->test(App\Filament\Menu\Resources\RecipeResource\Pages\ListRecipes::class);

    $daftar()->filterTable('status_hitung', 'Belum Lengkap')
        ->assertCanSeeTableRecords([$yatim, $satuan])
        ->assertCanNotSeeTableRecords([$lengkap, $sub]);

    // Kontrol: filter Lengkap memunculkan yang memang lengkap.
    $daftar()->filterTable('status_hitung', 'Lengkap')
        ->assertCanSeeTableRecords([$lengkap])
        ->assertCanNotSeeTableRecords([$yatim, $satuan]);

    expect(App\Filament\Menu\Resources\RecipeResource::costIssueSummary($satuan))->toContain('tidak sepadan dengan satuan hasil sub-resep')
        ->and(App\Filament\Menu\Resources\RecipeResource::costIssueSummary($yatim))->toContain('belum ditautkan')
        ->and(App\Filament\Menu\Resources\RecipeResource::costIssueSummary($lengkap))->toBeNull();
});
