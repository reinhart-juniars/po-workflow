<?php

use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InventoryPurchaseResource;
use App\Models\CashAccount;
use App\Models\CashOut;
use App\Models\ExpenseCategory;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryPurchase;
use App\Models\User;
use App\Services\IngredientStockCountService;
use App\Services\InventoryLedgerService;
use App\Services\InventoryStockAlertService;
use App\Services\PurchaseBillService;
use Carbon\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

/**
 * Revisi Des 2026 poin 1-2.
 *
 * Pembagian peran: accounting hanya mencatat rupiah, tim inventory mencatat
 * jumlah barang (Tagihan Pembelian / Form Kebutuhan, atau Jumlah Masuk Stok
 * di panel). Stok di Item Inventaris membaca Kartu Stok, jadi pembelian
 * inventory dan Opname Bahan langsung terlihat.
 */
beforeEach(function () {
    Role::findOrCreate('owner', 'web');
    $this->user = User::factory()->create(['force_password_change' => false, 'is_active' => true]);
    $this->user->assignRole('owner');
    actingAs($this->user);

    $baku = InventoryItem::query()->create(['name' => 'Bahan Baku', 'unit' => 'All', 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);
    $this->bucket = $baku;
    $this->bawang = InventoryItem::query()->create([
        'parent_id' => $baku->id, 'name' => 'Bawang Merah', 'unit' => 'gram', 'unit_price' => 40,
        'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true,
    ]);

    $this->category = ExpenseCategory::query()->create([
        'name' => 'Pembelian Bahan Baku', 'expense_mode' => ExpenseCategory::MODE_INVENTORY_PURCHASE, 'is_active' => true,
    ]);
    $this->cash = CashAccount::query()->create(['name' => 'Kas Besar', 'type' => 'cash', 'is_active' => true]);
});

function belanjaPengeluaran(array $overrides = []): \Illuminate\Testing\TestResponse
{
    return post(route('accountingapp.expenses.store'), array_merge([
        'expense_flow' => 'expense',
        'expense_category_id' => test()->category->id,
        'payment_type' => 'cash',
        'cash_account_id' => test()->cash->id,
        'expense_date' => '2026-12-02',
        'inventory_item_id' => test()->bawang->id,
        'inventory_unit_cost' => 200000,
        'supplier_name' => 'Pasar Induk',
    ], $overrides));
}

function isiJumlahDiPanel(InventoryPurchase $purchase, ?float $qty): void
{
    Livewire::test(InventoryPurchaseResource\Pages\EditInventoryPurchase::class, ['record' => $purchase->getRouteKey()])
        ->fillForm(['payment_type' => 'cash', 'expense_category_id' => test()->category->id, 'cash_account_id' => test()->cash->id, 'stock_qty' => $qty])
        ->call('save')
        ->assertHasNoFormErrors();
}

it('mencatat pembelian bahan dari Pengeluaran accounting sebagai rupiah saja, tanpa jumlah', function () {
    belanjaPengeluaran()->assertRedirect()->assertSessionHasNoErrors();

    $purchase = InventoryPurchase::query()->sole();

    expect((float) $purchase->total_value)->toBe(200000.0)
        ->and((float) $purchase->qty)->toBe(1.0)
        ->and($purchase->stock_qty)->toBeNull()
        ->and(InventoryMovement::query()->count())->toBe(0)
        ->and(CashOut::query()->count())->toBe(1);
});

it('memasukkan jumlah yang diisi tim inventory ke kartu stok, dan mempertahankannya saat accounting mengubah rupiah', function () {
    belanjaPengeluaran()->assertSessionHasNoErrors();
    $purchase = InventoryPurchase::query()->sole();

    isiJumlahDiPanel($purchase, 5000);

    $ledger = app(InventoryLedgerService::class);
    expect((float) $purchase->refresh()->stock_qty)->toBe(5000.0)
        ->and($ledger->balance($this->bawang->id))->toBe(5000.0)
        ->and((float) InventoryMovement::query()->sole()->unit_price)->toBe(40.0);

    // Accounting mengoreksi nominal & tanggal: jumlah dari inventory tetap, harga ikut.
    put(route('accountingapp.expenses.update', CashOut::query()->sole()), [
        'expense_category_id' => $this->category->id,
        'cash_account_id' => $this->cash->id,
        'expense_date' => '2026-12-03',
        'inventory_item_id' => $this->bawang->id,
        'inventory_unit_cost' => 250000,
    ])->assertSessionHasNoErrors();

    $move = InventoryMovement::query()->sole();
    expect((float) $purchase->refresh()->stock_qty)->toBe(5000.0)
        ->and((float) $move->qty)->toBe(5000.0)
        ->and((float) $move->unit_price)->toBe(50.0)
        ->and($move->moved_at->toDateString())->toBe('2026-12-03');

    // Accounting menghapus pengeluarannya: barangnya ikut keluar dari kartu stok.
    delete(route('accountingapp.expenses.destroy', CashOut::query()->sole()))->assertRedirect();

    expect(InventoryPurchase::query()->count())->toBe(0)
        ->and(InventoryMovement::query()->count())->toBe(0);
});

it('tidak mewajibkan jumlah di panel; dikosongkan berarti nominal saja', function () {
    belanjaPengeluaran()->assertSessionHasNoErrors();
    $purchase = InventoryPurchase::query()->sole();

    isiJumlahDiPanel($purchase, 750);
    expect(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(750.0);

    isiJumlahDiPanel($purchase, null);
    expect($purchase->refresh()->stock_qty)->toBeNull()
        ->and((float) $purchase->qty)->toBe(1.0)
        ->and(InventoryMovement::query()->count())->toBe(0);
});

it('mengeluarkan barang Tidak Baik dari kartu stok dan memasukkannya lagi bila Baik', function () {
    belanjaPengeluaran()->assertSessionHasNoErrors();
    $purchase = InventoryPurchase::query()->sole();
    isiJumlahDiPanel($purchase, 5000);

    Livewire::test(InventoryPurchaseResource\Pages\ListInventoryPurchases::class)
        ->callTableAction('cek_kondisi', $purchase, ['condition' => InventoryPurchase::CONDITION_DAMAGED, 'condition_notes' => 'busuk'])
        ->assertHasNoTableActionErrors();

    expect(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(0.0);

    Livewire::test(InventoryPurchaseResource\Pages\ListInventoryPurchases::class)
        ->callTableAction('cek_kondisi', $purchase, ['condition' => InventoryPurchase::CONDITION_GOOD])
        ->assertHasNoTableActionErrors();

    expect(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(5000.0);
});

it('membaca stok bahan di Item Inventaris dari kartu stok: pembelian inventory dan opname langsung terlihat', function () {
    Carbon::setTestNow('2026-12-04 10:00');

    // Tim inventory mencatat belanja lewat Tagihan Pembelian (jumlah + harga nota).
    app(PurchaseBillService::class)->createStandalone([
        'bill_date' => '2026-12-04', 'supplier_name' => 'Pasar Induk',
        'lines' => [['inventory_item_id' => $this->bawang->id, 'qty' => 5000, 'unit_cost' => 40]],
    ], $this->user->id);

    $alerts = app(InventoryStockAlertService::class);
    $stock = $alerts->currentStockValue($this->bawang->id);
    expect($stock['qty'])->toBe(5000.0)
        ->and($stock['value'])->toBe(200000.0)
        ->and($stock['basis'])->toBe('kartu_stok');

    // Opname Bahan: hitung fisik 4.500 gram -> Barang Hilang 500 gram.
    app(IngredientStockCountService::class)->record(Carbon::parse('2026-12-04'), [$this->bawang->id => 4500], null, $this->user->id);

    $stock = $alerts->currentStockValue($this->bawang->id);
    expect($stock['qty'])->toBe(4500.0)
        ->and($stock['value'])->toBe(180000.0);

    Livewire::test(InventoryItemResource\Pages\ListInventoryItems::class)
        ->assertTableColumnStateSet('stock_qty', 4500.0, $this->bawang)
        ->assertTableColumnStateSet('stock_value', 180000.0, $this->bawang)
        ->assertSee('4.500 gram');

    Carbon::setTestNow();
});
