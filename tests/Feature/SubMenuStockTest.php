<?php

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\ProductionOrder;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\SubMenuBatch;
use App\Services\InventoryLedgerService;
use App\Services\ProductionCompletionService;
use App\Services\ProductionOrderService;
use App\Services\RequisitionService;
use App\Services\SubMenuStockService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Revisi Des 2026 poin 3: sub-menu sebagai stok.
 *
 * Sambal yang sudah dimasak (batch) langsung dipotong dari stoknya saat SPK
 * membutuhkannya; hanya kekurangannya yang diurai jadi bahan mentah. Batch
 * memindahkan nilai bahan mentah ke stok sub-menu -- bukan pemakaian -- jadi
 * HPP tidak terhitung dua kali.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-09-14 08:00');
    $this->d = siapkanProduksi();

    $this->cabai = InventoryItem::query()->create([
        'parent_id' => $this->d['bucket']->id, 'name' => 'Cabai Rawit', 'unit' => 'kg',
        'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'unit_price' => 50000, 'is_active' => true,
    ]);

    // Sambal Bawang: 10 porsi dari 500 gr cabai (Rp 25.000 -> Rp 2.500/porsi).
    $this->sambal = Recipe::query()->create([
        'name' => 'Sambal Bawang', 'jenis' => Recipe::JENIS_SUB,
        'yield_qty' => 10, 'yield_unit' => 'porsi', 'ohc_pct' => 0, 'profit_pct' => 0,
    ]);
    RecipeItem::query()->create(['recipe_id' => $this->sambal->id, 'inventory_item_id' => $this->cabai->id, 'raw_name' => 'cabai', 'qty' => 500, 'unit' => 'gr']);

    // Gorengan (10 porsi) memakai 10 porsi sambal -> SPK 80 porsi butuh 80 porsi sambal.
    RecipeItem::query()->create(['recipe_id' => $this->d['recipe']->id, 'ref_recipe_id' => $this->sambal->id, 'raw_name' => 'sambal bawang', 'qty' => 10, 'unit' => 'porsi']);

    $this->stock = app(SubMenuStockService::class);
    $this->ledger = app(InventoryLedgerService::class);
});

afterEach(fn () => Carbon::setTestNow());

function barisKebutuhan($requisition, int $itemId)
{
    return $requisition->lines->firstWhere('inventory_item_id', $itemId);
}

it('mencatat batch: bahan mentah keluar, stok sub-menu masuk dengan nilai yang sama', function () {
    $item = $this->stock->enable($this->sambal);

    expect($item->parent->name)->toBe(SubMenuStockService::BUCKET_NAME)
        ->and($item->unit)->toBe('porsi')
        ->and($item->isStockIngredient())->toBeTrue()
        ->and($this->sambal->fresh()->stock_item_id)->toBe($item->id);

    $batch = $this->stock->produce($this->sambal->fresh(), 50, '2026-09-14', 'masak pagi', null);

    expect($batch->number)->toBe('BSM-20260914-01')
        ->and((float) $batch->total_cost)->toBe(125000.0)
        ->and((float) $batch->unit_cost)->toBe(2500.0)
        ->and($this->ledger->balance($this->cabai->id))->toBe(-2.5)
        ->and($this->ledger->balance($item->id))->toBe(50.0)
        // Pindah nilai: keluar dan masuk saling menghapus (seimbang).
        ->and((float) InventoryMovement::query()->where('sub_menu_batch_id', $batch->id)->sum('total_value'))->toBe(0.0)
        // Batch bukan pemakaian: tidak ada gerakan usage sebelum SPK ditutup.
        ->and(InventoryMovement::query()->where('type', InventoryMovement::TYPE_USAGE)->count())->toBe(0)
        ->and((float) $item->fresh()->unit_price)->toBe(2500.0);
});

it('memotong stok sub-menu di form kebutuhan dan mengurai kekurangannya saja', function () {
    $item = $this->stock->enable($this->sambal);
    $this->stock->produce($this->sambal->fresh(), 50, '2026-09-14');

    $order = app(ProductionOrderService::class)->generateFromSpk($this->d['spk']);
    $requisition = app(RequisitionService::class)->build($order)['requisition'];

    $sambal = barisKebutuhan($requisition, $item->id);
    $cabai = barisKebutuhan($requisition, $this->cabai->id);

    // Butuh 80 porsi: 50 dari stok, 30 porsi sisanya = 3 x 500 gr = 1,5 kg cabai.
    expect((float) $sambal->required_qty)->toBe(50.0)
        ->and((float) $sambal->purchase_qty)->toBe(0.0)
        ->and($sambal->isSubMenuStock())->toBeTrue()
        ->and((float) $cabai->required_qty)->toBe(1.5)
        // Stok sudah dijatah form ini, jadi SPK lain tidak bisa memotongnya lagi.
        ->and($this->stock->available($this->sambal->fresh()))->toBe(0.0)
        ->and($this->stock->available($this->sambal->fresh(), $requisition->id))->toBe(50.0);
});

it('mengurai seluruh kebutuhan bila sub-menu tidak dikelola sebagai stok', function () {
    // Kontrol: tanpa stok, perilaku lama tetap -- 80 porsi = 4 kg cabai.
    $order = app(ProductionOrderService::class)->generateFromSpk($this->d['spk']);
    $requisition = app(RequisitionService::class)->build($order)['requisition'];

    expect((float) barisKebutuhan($requisition, $this->cabai->id)->required_qty)->toBe(4.0)
        ->and($requisition->lines)->toHaveCount(3);

    // Dikelola sebagai stok tetapi stoknya nol: tetap diurai penuh, tanpa baris sub-menu.
    $item = $this->stock->enable($this->sambal);
    $requisition = app(RequisitionService::class)->build($order->fresh())['requisition'];

    expect(barisKebutuhan($requisition, $item->id))->toBeNull()
        ->and((float) barisKebutuhan($requisition, $this->cabai->id)->required_qty)->toBe(4.0);
});

it('memotong stok sub-menu di kartu stok saat SPK ditutup', function () {
    $item = $this->stock->enable($this->sambal);
    $this->stock->produce($this->sambal->fresh(), 60, '2026-09-14');

    $service = app(RequisitionService::class);
    $order = app(ProductionOrderService::class)->generateFromSpk($this->d['spk']);
    $requisition = $service->build($order)['requisition'];

    foreach ([$this->d['tepung']->id, $this->d['minyak']->id, $this->cabai->id] as $raw) {
        $service->fillOpeningStock(barisKebutuhan($requisition, $raw), 10);
    }

    $service->submit($requisition->fresh());
    $service->approve($requisition->fresh());
    $service->check($requisition->fresh());

    // Sub-menu tidak pernah dibeli.
    expect(App\Models\InventoryPurchase::query()->where('inventory_item_id', $item->id)->count())->toBe(0);

    app(ProductionCompletionService::class)->complete($order->fresh());

    // 60 porsi stok, 80 dibutuhkan: semuanya terpotong, 20 porsi diurai jadi 1 kg cabai.
    expect($this->ledger->balance($item->id))->toBe(0.0)
        ->and((float) InventoryMovement::query()->where('inventory_item_id', $item->id)->where('type', InventoryMovement::TYPE_USAGE)->sum('qty'))->toBe(-60.0)
        ->and($order->fresh()->status)->toBe(ProductionOrder::STATUS_COMPLETED);
});

it('menolak pembelian untuk baris sub-menu stok', function () {
    $item = $this->stock->enable($this->sambal);
    $this->stock->produce($this->sambal->fresh(), 50, '2026-09-14');
    $service = app(RequisitionService::class);
    $requisition = $service->build(app(ProductionOrderService::class)->generateFromSpk($this->d['spk']))['requisition'];

    expect(fn () => $service->overridePurchaseQty(barisKebutuhan($requisition, $item->id), 5))
        ->toThrow(RuntimeException::class, 'batch');

    // Kontrol positif: bahan mentah tetap bisa disunting jumlah belinya.
    $service->overridePurchaseQty(barisKebutuhan($requisition, $this->cabai->id), 2);
    expect((float) barisKebutuhan($requisition->fresh('lines'), $this->cabai->id)->purchase_qty)->toBe(2.0);
});

it('membatalkan batch yang belum terpakai, dan menolak yang stoknya sudah dipakai', function () {
    $this->stock->enable($this->sambal);
    $batch = $this->stock->produce($this->sambal->fresh(), 50, '2026-09-14');

    $this->stock->cancel($batch);

    expect($batch->fresh()->status)->toBe(SubMenuBatch::STATUS_CANCELLED)
        ->and(InventoryMovement::query()->where('sub_menu_batch_id', $batch->id)->count())->toBe(0)
        ->and($this->ledger->balance($this->cabai->id))->toBe(0.0);

    $batch2 = $this->stock->produce($this->sambal->fresh(), 50, '2026-09-14');
    $item = $this->sambal->fresh()->stock_item_id;
    // Stok terpakai sebagian (mis. SPK ditutup).
    $this->ledger->post($item, InventoryMovement::TYPE_USAGE, -10, 'porsi', '2026-09-14', 2500);

    expect(fn () => $this->stock->cancel($batch2->fresh()))->toThrow(ValidationException::class);
    expect($batch2->fresh()->status)->toBe(SubMenuBatch::STATUS_POSTED);
});

it('menolak batch untuk sub-menu yang tidak dikelola sebagai stok atau jumlah nol', function () {
    expect(fn () => $this->stock->produce($this->sambal, 10, '2026-09-14'))->toThrow(ValidationException::class);

    $this->stock->enable($this->sambal);

    expect(fn () => $this->stock->produce($this->sambal->fresh(), 0, '2026-09-14'))->toThrow(ValidationException::class)
        ->and(fn () => $this->stock->produce($this->sambal->fresh(), 5, '2026-09-20'))->toThrow(ValidationException::class);

    // Menu Utama tidak bisa dikelola sebagai stok.
    expect(fn () => $this->stock->enable($this->d['recipe']))->toThrow(ValidationException::class);
});

it('mengatur sub-menu stok, mencatat, dan membatalkan batch dari halaman Batch Sub-Menu', function () {
    Spatie\Permission\Models\Role::findOrCreate('inventory', 'web');
    $gudang = App\Models\User::factory()->create(['is_active' => true, 'force_password_change' => false]);
    $gudang->assignRole('inventory');

    $page = Livewire\Livewire::actingAs($gudang)->test(App\Filament\Pages\SubMenuBatches::class)
        ->callAction('atur', ['recipe_ids' => [$this->sambal->id]])
        ->assertHasNoActionErrors();

    expect($this->stock->isStocked($this->sambal->fresh()))->toBeTrue();

    $page->fillForm(['recipe_id' => $this->sambal->id, 'qty' => 20, 'batch_date' => '2026-09-14'])
        ->assertSee('Cabai Rawit') // pratinjau bahan yang terpotong
        ->call('save')
        ->assertHasNoFormErrors();

    $batch = SubMenuBatch::query()->sole();
    expect((float) $batch->qty)->toBe(20.0)
        ->and($this->ledger->balance($this->cabai->id))->toBe(-1.0);

    $page->callTableAction('batalkan', $batch);
    expect($batch->fresh()->isCancelled())->toBeTrue();

    // Berhenti dikelola sebagai stok: SPK kembali mengurai penuh.
    $page->callAction('atur', ['recipe_ids' => []]);
    expect($this->stock->isStocked($this->sambal->fresh()))->toBeFalse();
});

it('menolak halaman Batch Sub-Menu untuk peran tanpa izin kelola', function () {
    Spatie\Permission\Models\Role::findOrCreate('menu', 'web');
    $acc = App\Models\User::factory()->create(['is_active' => true, 'force_password_change' => false]);
    $acc->assignRole('menu');
    Spatie\Permission\Models\Role::findOrCreate('production', 'web');
    $dapur = App\Models\User::factory()->create(['is_active' => true, 'force_password_change' => false]);
    $dapur->assignRole('production');

    $this->actingAs($acc)->get(App\Filament\Pages\SubMenuBatches::getUrl())->assertForbidden();
    $this->actingAs($dapur)->get(App\Filament\Pages\SubMenuBatches::getUrl())->assertOk()->assertSee('Batch Sub-Menu');
});

it('menyimpan form kebutuhan yang memuat baris sub-menu stok tanpa mengubahnya', function () {
    Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = App\Models\User::factory()->create(['is_active' => true, 'force_password_change' => false]);
    $admin->assignRole('admin');

    $item = $this->stock->enable($this->sambal);
    $this->stock->produce($this->sambal->fresh(), 50, '2026-09-14');
    $order = app(ProductionOrderService::class)->generateFromSpk($this->d['spk']);
    $requisition = app(RequisitionService::class)->build($order)['requisition'];

    $lines = $requisition->lines->map(fn ($line) => [
        'id' => $line->id,
        // Isian browser untuk baris sub-menu diabaikan (tidak dibeli).
        'opening_stock_qty' => $line->inventory_item_id === $item->id ? 0 : 5,
        'purchase_qty' => $line->inventory_item_id === $item->id ? 99 : null,
        'notes' => $line->inventory_item_id === $item->id ? 'ambil rak sambal' : null,
    ])->values()->all();

    Livewire\Livewire::actingAs($admin)->test(App\Filament\Resources\ProductionOrderResource\Pages\RequisitionForm::class, ['record' => $order->id])
        ->assertSee('stok sub-menu')
        ->fillForm(['lines' => $lines])
        ->callAction('simpan')
        ->assertHasNoActionErrors();

    $sambal = barisKebutuhan($requisition->fresh('lines'), $item->id);
    expect((float) $sambal->opening_stock_qty)->toBe(50.0)
        ->and((float) $sambal->purchase_qty)->toBe(0.0)
        ->and($sambal->notes)->toBe('ambil rak sambal')
        ->and((float) barisKebutuhan($requisition->fresh('lines'), $this->cabai->id)->opening_stock_qty)->toBe(5.0);
});

it('menampilkan batch di laporan stok sebagai masuk untuk sub-menu dan keluar untuk bahan mentah', function () {
    $item = $this->stock->enable($this->sambal);
    app(InventoryLedgerService::class)->post($this->cabai->id, InventoryMovement::TYPE_OPENING, 5, 'kg', '2026-09-01', 50000);
    $this->stock->produce($this->sambal->fresh(), 40, '2026-09-14');

    $rows = app(App\Services\StockReportService::class)
        ->rows(InventoryItem::CATEGORY_RAW_MATERIAL, Carbon::parse('2026-09-10'), Carbon::parse('2026-09-14'))
        ->keyBy('name');

    // Cabai: stok awal 5, keluar 2 kg untuk batch, sisa 3.
    expect($rows['Cabai Rawit']['opening'])->toBe(5.0)
        ->and($rows['Cabai Rawit']['out'])->toBe(2.0)
        ->and($rows['Cabai Rawit']['closing'])->toBe(3.0)
        ->and($rows['Sambal Bawang']['in'])->toBe(40.0)
        ->and($rows['Sambal Bawang']['closing'])->toBe(40.0);
});
