<?php

use App\Filament\Pages\StockValuation;
use App\Http\Controllers\ProfitLossReportController;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\BalanceSheetService;
use App\Services\InventoryLedgerService;
use App\Services\InventoryUsageService;
use App\Services\StockValuationService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/*
 * Nilai Stok Akhir Bulan = komponen bahan yang ada (saldo Kartu Stok x harga master),
 * dikunci per bulan; jadi Sisa Stok Laba Rugi & Persediaan Neraca.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-01-02 09:00'));

    $this->bahanBaku = InventoryItem::query()->create(['name' => 'Bahan Baku', 'unit' => 'pcs', 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);
    $this->packaging = InventoryItem::query()->create(['name' => 'Packaging', 'unit' => 'pcs', 'category' => InventoryItem::CATEGORY_PACKAGING, 'is_active' => true]);
    $bahan = fn (string $name, string $unit, ?float $price, InventoryItem $bucket) => InventoryItem::query()->create([
        'name' => $name, 'unit' => $unit, 'unit_price' => $price, 'category' => $bucket->category, 'parent_id' => $bucket->id, 'is_active' => true,
    ]);
    $this->beras = $bahan('Beras', 'gram', 15, $this->bahanBaku);
    $this->minyak = $bahan('Minyak', 'ml', 0.5, $this->bahanBaku);
    $this->garam = $bahan('Garam', 'gram', null, $this->bahanBaku);
    $this->box = $bahan('Box', 'pcs', 2_000, $this->packaging);

    $ledger = app(InventoryLedgerService::class);
    $ledger->post($this->beras->id, InventoryMovement::TYPE_OPENING, 10_000, 'gram', '2026-12-01', 15);
    $ledger->post($this->beras->id, InventoryMovement::TYPE_USAGE, -4_000, 'gram', '2026-12-20', 15);
    $ledger->post($this->minyak->id, InventoryMovement::TYPE_USAGE, -100, 'ml', '2026-12-20', 0.5);   // minus
    $ledger->post($this->garam->id, InventoryMovement::TYPE_OPENING, 500, 'gram', '2026-12-01');        // tanpa harga
    $ledger->post($this->box->id, InventoryMovement::TYPE_OPENING, 30, 'pcs', '2026-12-01', 2_000);
    $ledger->post($this->box->id, InventoryMovement::TYPE_USAGE, -5, 'pcs', '2027-01-01', 2_000);     // sesudah akhir bulan

    // Angka manual per kategori bulan sebelumnya (seperti tutup buku November).
    StockOpname::query()->create(['inventory_item_id' => $this->bahanBaku->id, 'opname_date' => '2026-11-30', 'qty' => 1, 'unit_cost' => 95_437_403]);
    StockOpname::query()->create(['inventory_item_id' => $this->packaging->id, 'opname_date' => '2026-11-30', 'qty' => 1, 'unit_cost' => 35_359_467]);
});

it('values each ingredient at its card balance times the master price on the last day of the month', function () {
    $result = app(StockValuationService::class)->compute(Carbon::parse('2026-12-01'));

    expect($result['date'])->toBe('2026-12-31')
        // Beras 6.000 g x 15; Box 30 pcs x 2.000 (pemakaian 1 Jan tidak ikut).
        ->and($result['categories']['bahan_baku']['value'])->toEqual(90_000.0)
        ->and($result['categories']['packaging']['value'])->toEqual(60_000.0)
        ->and($result['total'])->toEqual(150_000.0)
        // Minus & tanpa harga dinilai 0 dan dilaporkan.
        ->and($result['negative']->pluck('name')->all())->toBe(['Minyak'])
        ->and($result['unpriced']->pluck('name')->all())->toBe(['Garam'])
        ->and($result['categories']['bahan_baku']['recorded'])->toBeNull();
});

it('locks the month so profit and loss and the balance sheet read the ingredient values', function () {
    // Angka manual Desember yang sempat diketik akan diganti.
    StockOpname::query()->create(['inventory_item_id' => $this->bahanBaku->id, 'opname_date' => '2026-12-30', 'qty' => 1, 'unit_cost' => 77_000_000]);

    app(StockValuationService::class)->save(Carbon::parse('2026-12-01'));

    expect(StockOpname::query()->whereDate('opname_date', '>=', '2026-12-01')->pluck('total_value', 'inventory_item_id')->map(fn ($v) => (float) $v)->all())
        ->toEqual([$this->beras->id => 90_000.0, $this->garam->id => 0.0, $this->box->id => 60_000.0]);

    // Laba Rugi Desember: Lama = manual 30 Nov, Sisa = nilai bahan 31 Des.
    $december = app(ProfitLossReportController::class)->finalStyleProfitLossForRange(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')->endOfDay(), app(InventoryUsageService::class));
    expect($december['bahanBakuLama'])->toEqual(130_796_870.0)
        ->and($december['sisaStok'])->toEqual(150_000.0);

    // Januari mulai dari nilai bahan 31 Des.
    $january = app(ProfitLossReportController::class)->finalStyleProfitLossForRange(Carbon::parse('2027-01-01'), Carbon::parse('2027-01-31')->endOfDay(), app(InventoryUsageService::class));
    expect($january['bahanBakuLama'])->toEqual(150_000.0);

    // Neraca 31 Des = komponen bahan saja; angka manual 30 Nov tidak ikut terbawa.
    $inventory = collect(collect(app(BalanceSheetService::class)->buildReport(Carbon::parse('2026-12-31')->endOfDay())['assetGroups'])->firstWhere('title', 'Persediaan')['rows'])->pluck('amount', 'label');
    expect($inventory['Bahan Baku - Persediaan Akhir'])->toEqual(90_000.0)
        ->and($inventory['Kemasan - Persediaan Akhir'])->toEqual(60_000.0);

    // Kontrol: neraca 30 Nov tetap angka manual.
    $november = collect(collect(app(BalanceSheetService::class)->buildReport(Carbon::parse('2026-11-30')->endOfDay())['assetGroups'])->firstWhere('title', 'Persediaan')['rows'])->pluck('amount', 'label');
    expect($november['Bahan Baku - Persediaan Akhir'])->toEqual(95_437_403.0);
});

it('keeps a locked month unchanged when master prices change later, until it is locked again', function () {
    $service = app(StockValuationService::class);
    $service->save(Carbon::parse('2026-12-01'));

    $this->beras->update(['unit_price' => 20]);

    $locked = fn () => (float) StockOpname::query()->where('inventory_item_id', $this->beras->id)->sum('total_value');
    expect($locked())->toEqual(90_000.0);

    // Dikunci ulang: harga baru dipakai, baris lama diganti (bukan ditambah).
    $service->save(Carbon::parse('2026-12-01'));
    expect($locked())->toEqual(120_000.0)
        ->and(StockOpname::query()->where('inventory_item_id', $this->beras->id)->count())->toBe(1);
});

it('refuses to lock a month that has not ended', function () {
    expect(fn () => app(StockValuationService::class)->save(Carbon::parse('2027-01-01')))
        ->toThrow(InvalidArgumentException::class, 'baru bisa dikunci mulai tanggal 31/01/2027');

    expect(StockOpname::query()->whereDate('opname_date', '>=', '2027-01-01')->count())->toBe(0);

    // Kontrol: bulan yang sudah lewat bisa.
    app(StockValuationService::class)->save(Carbon::parse('2026-12-01'));
    expect(StockOpname::query()->whereDate('opname_date', '2026-12-31')->count())->toBe(3);
});

it('lets the inventory team lock the month from the panel page and keeps others out', function () {
    Role::findOrCreate('inventory', 'web');
    $gudang = User::factory()->create(['force_password_change' => false, 'is_active' => true]);
    $gudang->assignRole('inventory');

    $this->actingAs($gudang)->get('/inventory/nilai-stok-akhir-bulan')->assertOk()->assertSee('Beras')->assertSee('Rp 90.000');

    Livewire::actingAs($gudang)->test(StockValuation::class)
        ->set('data.month', '2026-12')
        ->call('lock')
        ->assertNotified();

    expect(StockOpname::query()->whereDate('opname_date', '2026-12-31')->where('created_by', $gudang->id)->count())->toBe(3);

    Role::findOrCreate('production', 'web');
    $produksi = User::factory()->create(['force_password_change' => false, 'is_active' => true]);
    $produksi->assignRole('production');

    $this->actingAs($produksi)->get('/inventory/nilai-stok-akhir-bulan')->assertForbidden();
});
