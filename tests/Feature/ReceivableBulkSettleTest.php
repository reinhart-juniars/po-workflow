<?php

use App\Models\Area;
use App\Models\AuditLog;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

/**
 * Revisi Des 2026 poin 5: Monitoring Piutang -- customer dengan banyak PO yang
 * membayar sekaligus dilunasi dengan centang + satu klik, bukan satu per satu.
 */
beforeEach(function () {
    Role::findOrCreate('accounting', 'web');
    $this->user = User::factory()->create(['force_password_change' => false, 'is_active' => true]);
    $this->user->assignRole('accounting');
    actingAs($this->user);

    $this->area = Area::query()->create(['name' => 'Area Piutang', 'code' => 'APT']);
    $this->customer = Customer::query()->create(['name' => 'PT Banyak Order', 'area_id' => $this->area->id]);
    $this->cash = CashAccount::query()->create(['name' => 'Bank BCA', 'type' => 'bank', 'is_active' => true]);
});

function piutang(string $number, float $total, array $overrides = []): PurchaseOrder
{
    $po = PurchaseOrder::query()->create(array_merge([
        'po_number' => $number,
        'customer_id' => test()->customer->id,
        'recipient_name' => 'PT Banyak Order',
        'shipping_address' => 'Jl. Contoh',
        'area_id' => test()->area->id,
        'delivery_date' => now()->subDays(3)->toDateString(),
        'delivery_time' => '10:00:00',
        'payment_type' => 'receivable',
        'receivable_days' => 7,
        'receivable_status' => 'unpaid',
        'due_date' => now()->addDays(4)->toDateString(),
        'total_amount' => $total,
        'status' => 'completed',
        'completed_at' => now()->subDays(3),
        'created_by' => test()->user->id,
        'updated_by' => test()->user->id,
        'total_qty' => 1,
    ], $overrides));

    $product = Product::query()->firstOrCreate(['sku' => 'PKT-PIUTANG'], ['name' => 'Paket Piutang', 'unit' => 'box', 'base_price' => $total, 'active' => true]);
    PurchaseOrderItem::query()->create([
        'purchase_order_id' => $po->id, 'product_id' => $product->id, 'qty' => 1, 'unit' => 'box',
        'unit_price' => $total, 'subtotal' => $total,
    ]);

    return $po;
}

it('menampilkan centang per PO dan tombol lunasi terpilih', function () {
    $po = piutang('PO-BULK-001', 100000);

    get(route('accountingapp.periods.index'))
        ->assertOk()
        ->assertSee('name="po_ids[]"', false)
        ->assertSee('value="'.$po->id.'"', false)
        ->assertSee('action="'.route('accountingapp.periods.complete-bulk').'"', false)
        ->assertSee('Lunasi Terpilih');
});

it('melunasi beberapa piutang sekaligus dengan akun kas dan tanggal yang sama', function () {
    $a = piutang('PO-BULK-001', 100000);
    $b = piutang('PO-BULK-002', 250000);
    $c = piutang('PO-BULK-003', 75000);
    $lain = piutang('PO-BULK-004', 50000);

    post(route('accountingapp.periods.complete-bulk'), [
        'po_ids' => [$a->id, $b->id, $c->id],
        'cash_account_id' => $this->cash->id,
        'cash_received_at' => now()->subDay()->toDateString(),
    ])->assertRedirect(route('accountingapp.periods.index'))->assertSessionHas('success');

    foreach ([$a, $b, $c] as $po) {
        $po->refresh();
        expect($po->receivable_status)->toBe('paid')
            ->and($po->cash_account_id)->toBe($this->cash->id)
            ->and($po->cash_received_at->toDateString())->toBe(now()->subDay()->toDateString())
            ->and($po->cash_received_by)->toBe($this->user->id);
    }

    expect($lain->refresh()->receivable_status)->toBe('unpaid')
        ->and(AuditLog::query()->where('action', 'receivable_settled')->count())->toBe(3);
});

it('menolak seluruh pelunasan bila ada PO yang sudah lunas atau bukan piutang', function () {
    $a = piutang('PO-BULK-001', 100000);
    $lunas = piutang('PO-BULK-002', 250000, ['receivable_status' => 'paid', 'cash_received_at' => now()->subDays(2), 'cash_account_id' => $this->cash->id]);
    $tunai = piutang('PO-BULK-003', 75000, ['payment_type' => 'cash', 'receivable_status' => null]);

    post(route('accountingapp.periods.complete-bulk'), [
        'po_ids' => [$a->id, $lunas->id],
        'cash_account_id' => $this->cash->id,
        'cash_received_at' => now()->toDateString(),
    ])->assertSessionHasErrors('po_ids');

    post(route('accountingapp.periods.complete-bulk'), [
        'po_ids' => [$a->id, $tunai->id],
        'cash_account_id' => $this->cash->id,
        'cash_received_at' => now()->toDateString(),
    ])->assertSessionHasErrors('po_ids');

    // Tidak ada yang berubah sebagian.
    expect($a->refresh()->receivable_status)->toBe('unpaid')
        ->and(AuditLog::query()->where('action', 'receivable_settled')->count())->toBe(0);

    // Kontrol positif: PO yang memang piutang terbuka tetap bisa dilunasi.
    post(route('accountingapp.periods.complete-bulk'), [
        'po_ids' => [$a->id],
        'cash_account_id' => $this->cash->id,
        'cash_received_at' => now()->toDateString(),
    ])->assertSessionHasNoErrors();

    expect($a->refresh()->receivable_status)->toBe('paid');
});

it('mewajibkan PO terpilih, akun kas, dan tanggal yang tidak di masa depan', function () {
    $a = piutang('PO-BULK-001', 100000);

    post(route('accountingapp.periods.complete-bulk'), [
        'po_ids' => [],
        'cash_account_id' => $this->cash->id,
        'cash_received_at' => now()->toDateString(),
    ])->assertSessionHasErrors('po_ids');

    post(route('accountingapp.periods.complete-bulk'), [
        'po_ids' => [$a->id],
        'cash_received_at' => now()->addDay()->toDateString(),
    ])->assertSessionHasErrors(['cash_account_id', 'cash_received_at']);

    expect($a->refresh()->receivable_status)->toBe('unpaid');
});
