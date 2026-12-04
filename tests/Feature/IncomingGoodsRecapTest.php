<?php

use App\Filament\Pages\IncomingGoodsRecap;
use App\Models\InventoryItem;
use App\Models\InventoryPurchase;
use App\Models\User;
use App\Services\PurchaseBillService;
use Carbon\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/**
 * Revisi Des 2026 poin 4: Rekap Barang Masuk -- tim inventory melihat bahan
 * apa saja yang masuk hari itu, dari semua jalur pembelian.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-04 09:00');
    Role::findOrCreate('inventory', 'web');
    $this->gudang = User::factory()->create(['is_active' => true, 'force_password_change' => false]);
    $this->gudang->assignRole('inventory');

    $baku = InventoryItem::query()->create(['name' => 'Bahan Baku', 'unit' => 'All', 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);
    $alat = InventoryItem::query()->create(['name' => 'Peralatan', 'unit' => 'All', 'category' => InventoryItem::CATEGORY_FIXED_ASSET, 'is_active' => true]);
    $make = fn ($parent, $name, $unit, $price) => InventoryItem::query()->create([
        'parent_id' => $parent->id, 'name' => $name, 'unit' => $unit, 'unit_price' => $price, 'category' => $parent->category, 'is_active' => true,
    ]);

    $this->bawang = $make($baku, 'Bawang Merah', 'gram', 40);
    $this->ayam = $make($baku, 'Ayam Potong', 'kg', 38000);
    $this->panci = $make($alat, 'Panci', 'pcs', 150000);

    // Hari ini: belanja lepas lewat Tagihan Pembelian (2 bahan).
    $this->bill = app(PurchaseBillService::class)->createStandalone([
        'bill_date' => '2026-12-04', 'supplier_name' => 'Pasar Induk',
        'lines' => [
            ['inventory_item_id' => $this->bawang->id, 'qty' => 5000, 'unit_cost' => 40],
            ['inventory_item_id' => $this->ayam->id, 'qty' => 12.5, 'unit_cost' => 38000],
        ],
    ], $this->gudang->id);

    // Kemarin: bawang lagi. Hari ini: panci (inventaris, bukan bahan).
    $this->kemarin = InventoryPurchase::query()->create([
        'inventory_item_id' => $this->bawang->id, 'transaction_date' => '2026-12-03', 'qty' => 2000, 'stock_qty' => 2000,
        'unit_cost' => 42, 'total_value' => 84000, 'payment_type' => 'cash', 'supplier_name' => 'Toko Sayur',
    ]);
    $this->panciBeli = InventoryPurchase::query()->create([
        'inventory_item_id' => $this->panci->id, 'transaction_date' => '2026-12-04', 'qty' => 1,
        'unit_cost' => 150000, 'total_value' => 150000, 'payment_type' => 'cash',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('menampilkan bahan yang masuk hari ini secara bawaan, lengkap dengan jumlah dan sumbernya', function () {
    $hariIni = InventoryPurchase::query()->where('purchase_bill_id', $this->bill->id)->get();
    $bawangHariIni = $hariIni->firstWhere('inventory_item_id', $this->bawang->id);

    Livewire::actingAs($this->gudang)->test(IncomingGoodsRecap::class)
        ->assertOk()
        ->assertCanSeeTableRecords($hariIni)
        // Kemarin tidak ikut; inventaris bukan barang masuk bahan.
        ->assertCanNotSeeTableRecords([$this->kemarin, $this->panciBeli])
        ->assertTableColumnStateSet('jumlah', 5000.0, $bawangHariIni)
        ->assertTableColumnStateSet('sumber', 'Tagihan '.$this->bill->number, $bawangHariIni)
        ->assertSee('Rp 675.000'); // 200.000 + 475.000
});

it('menampilkan rentang tanggal yang dipilih', function () {
    Livewire::actingAs($this->gudang)->test(IncomingGoodsRecap::class)
        ->filterTable('tanggal', ['dari' => '2026-12-03', 'sampai' => '2026-12-03'])
        ->assertCanSeeTableRecords([$this->kemarin])
        ->assertTableColumnStateSet('sumber', 'Pengeluaran (tunai)', $this->kemarin)
        ->assertCanNotSeeTableRecords(InventoryPurchase::query()->where('purchase_bill_id', $this->bill->id)->get());
});

it('mengunduh rekap sesuai filter', function () {
    Livewire::actingAs($this->gudang)->test(IncomingGoodsRecap::class)
        ->callAction('export')
        ->assertFileDownloaded('rekap-barang-masuk_20261204_090000.xlsx');
});

it('hanya bisa dibuka pemegang izin inventory', function () {
    Role::findOrCreate('sales', 'web');
    $sales = User::factory()->create(['is_active' => true, 'force_password_change' => false]);
    $sales->assignRole('sales');

    $this->actingAs($sales)->get(IncomingGoodsRecap::getUrl())->assertForbidden();
    // Kontrol positif.
    $this->actingAs($this->gudang)->get(IncomingGoodsRecap::getUrl())->assertOk()->assertSee('Rekap Barang Masuk');
});
