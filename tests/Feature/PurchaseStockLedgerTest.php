<?php

use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\InventoryPurchaseResource;
use App\Models\CashAccount;
use App\Models\CashOut;
use App\Models\ExpenseCategory;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryPurchase;
use App\Models\Payable;
use App\Models\User;
use App\Services\IngredientStockCountService;
use App\Services\InventoryLedgerService;
use App\Services\InventoryStockAlertService;
use Carbon\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

/**
 * Revisi Des 2026 poin 1-2: pembelian bahan yang diinput accounting lewat
 * Pengeluaran masuk Kartu Stok, dan stok di Item Inventaris membaca Kartu
 * Stok -- jadi pembelian dan Opname Bahan langsung terlihat di inventory.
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
        'inventory_stock_qty' => 5000,
        'supplier_name' => 'Pasar Induk',
    ], $overrides));
}

function gerakanPembelian(InventoryPurchase $purchase)
{
    return InventoryMovement::query()->where('inventory_purchase_id', $purchase->id)->get();
}

it('memasukkan pembelian bahan dari Pengeluaran ke kartu stok sebesar jumlahnya', function () {
    belanjaPengeluaran()->assertRedirect()->assertSessionHasNoErrors();

    $purchase = InventoryPurchase::query()->sole();
    $moves = gerakanPembelian($purchase);

    expect((float) $purchase->stock_qty)->toBe(5000.0)
        ->and((float) $purchase->qty)->toBe(5000.0)
        ->and((float) $purchase->total_value)->toBe(200000.0)
        ->and($moves)->toHaveCount(1)
        ->and($moves->first()->type)->toBe(InventoryMovement::TYPE_PURCHASE)
        ->and((float) $moves->first()->qty)->toBe(5000.0)
        ->and((float) $moves->first()->unit_price)->toBe(40.0)
        // Saldo yang dibaca Opname Bahan ikut bertambah.
        ->and(app(InventoryLedgerService::class)->balance($this->bawang->id, '2026-12-02'))->toBe(5000.0);
});

it('menolak pembelian bahan Kartu Stok tanpa jumlah, tetapi bucket tetap nominal saja', function () {
    belanjaPengeluaran(['inventory_stock_qty' => null])->assertSessionHasErrors('inventory_stock_qty');

    expect(InventoryPurchase::query()->count())->toBe(0)
        ->and(CashOut::query()->count())->toBe(0);

    // Kontrol positif: bucket lama tetap boleh tanpa jumlah dan tidak masuk kartu stok.
    belanjaPengeluaran(['inventory_item_id' => $this->bucket->id, 'inventory_stock_qty' => null])->assertSessionHasNoErrors();

    $purchase = InventoryPurchase::query()->sole();
    expect((float) $purchase->qty)->toBe(1.0)
        ->and($purchase->stock_qty)->toBeNull()
        ->and(InventoryMovement::query()->count())->toBe(0);
});

it('mengikuti perubahan dan penghapusan pengeluaran tanpa gerakan ganda', function () {
    belanjaPengeluaran()->assertSessionHasNoErrors();
    $cashOut = CashOut::query()->sole();

    put(route('accountingapp.expenses.update', $cashOut), [
        'expense_category_id' => $this->category->id,
        'cash_account_id' => $this->cash->id,
        'expense_date' => '2026-12-03',
        'inventory_item_id' => $this->bawang->id,
        'inventory_unit_cost' => 120000,
        'inventory_stock_qty' => 3000,
    ])->assertSessionHasNoErrors();

    $purchase = InventoryPurchase::query()->sole();
    $moves = gerakanPembelian($purchase);

    expect($moves)->toHaveCount(1)
        ->and((float) $moves->first()->qty)->toBe(3000.0)
        ->and($moves->first()->moved_at->toDateString())->toBe('2026-12-03')
        ->and(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(3000.0);

    delete(route('accountingapp.expenses.destroy', $cashOut))->assertRedirect();

    expect(InventoryPurchase::query()->count())->toBe(0)
        ->and(InventoryMovement::query()->count())->toBe(0);
});

it('memasukkan pembelian bahan kredit dari Pengeluaran ke kartu stok', function () {
    belanjaPengeluaran(['payment_type' => 'payable', 'cash_account_id' => null, 'due_date' => '2026-12-20'])
        ->assertSessionHasNoErrors();

    $purchase = InventoryPurchase::query()->sole();

    expect(Payable::query()->count())->toBe(1)
        ->and(gerakanPembelian($purchase))->toHaveCount(1)
        ->and(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(5000.0);
});

it('mengeluarkan barang Tidak Baik dari kartu stok dan memasukkannya lagi bila Baik', function () {
    belanjaPengeluaran()->assertSessionHasNoErrors();
    $purchase = InventoryPurchase::query()->sole();

    Livewire::test(InventoryPurchaseResource\Pages\ListInventoryPurchases::class)
        ->callTableAction('cek_kondisi', $purchase, ['condition' => InventoryPurchase::CONDITION_DAMAGED, 'condition_notes' => 'busuk'])
        ->assertHasNoTableActionErrors();

    expect(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(0.0);

    Livewire::test(InventoryPurchaseResource\Pages\ListInventoryPurchases::class)
        ->callTableAction('cek_kondisi', $purchase, ['condition' => InventoryPurchase::CONDITION_GOOD])
        ->assertHasNoTableActionErrors();

    expect(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(5000.0);
});

it('mewajibkan jumlah saat pembelian nominal lama disunting di panel', function () {
    // Pembelian bahan sebelum revisi: qty 1 nominal, tanpa kartu stok.
    $purchase = InventoryPurchase::query()->create([
        'inventory_item_id' => $this->bawang->id, 'transaction_date' => '2026-11-10', 'qty' => 1,
        'unit_cost' => 30000, 'total_value' => 30000, 'payment_type' => 'cash',
    ]);

    $page = Livewire::test(InventoryPurchaseResource\Pages\EditInventoryPurchase::class, ['record' => $purchase->getRouteKey()])
        ->assertFormSet(['stock_qty' => null]);

    $tunai = ['payment_type' => 'cash', 'expense_category_id' => $this->category->id, 'cash_account_id' => $this->cash->id];

    $page->fillForm($tunai)->call('save')
        ->assertHasFormErrors(['stock_qty' => 'required']);
    expect(InventoryMovement::query()->count())->toBe(0);

    $page->fillForm($tunai + ['stock_qty' => 750])->call('save')->assertHasNoFormErrors();

    expect((float) $purchase->refresh()->stock_qty)->toBe(750.0)
        ->and(app(InventoryLedgerService::class)->balance($this->bawang->id))->toBe(750.0);
});

it('membaca stok bahan di Item Inventaris dari kartu stok: pembelian dan opname langsung terlihat', function () {
    Carbon::setTestNow('2026-12-04 10:00');
    belanjaPengeluaran()->assertSessionHasNoErrors();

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
