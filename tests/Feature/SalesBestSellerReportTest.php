<?php

use App\Models\Area;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesActual;
use App\Models\User;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Carbon::setTestNow('2026-12-30 10:00:00');
    $this->area = Area::query()->create(['name' => 'Area BS', 'code' => 'BSL']);
});

function penggunaBestSeller(string $role): User
{
    Role::findOrCreate($role, 'web');
    $user = User::factory()->create(['force_password_change' => false, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function menuBestSeller(string $name): Product
{
    static $sku = 0;

    return Product::query()->create([
        'name' => $name, 'sku' => 'BSL-'.(++$sku), 'unit' => 'pcs', 'base_price' => 10000, 'active' => true,
    ]);
}

function jualBestSeller(string $customer, string $date, Product $product, float $qty, array $actual = [], float $delivered = 0): void
{
    $buyer = Customer::query()->firstOrCreate(['name' => $customer], ['area_id' => test()->area->id]);

    SalesActual::query()
        ->create(['customer_id' => $buyer->id, 'sales_date' => $date, 'status' => 'submitted', ...$actual])
        ->items()->create([
            'product_id' => $product->id, 'item_name' => $product->name, 'unit' => 'pcs',
            'qty_delivery' => max($qty, $delivered), 'qty_actual' => $qty, 'unit_price' => 10000,
        ]);
}

function barisBestSeller($response): array
{
    return $response->assertOk()->viewData('rows')
        ->mapWithKeys(fn (array $row) => [$row['menu_name'] => $row['total_qty']])->all();
}

it('menggabungkan penjualan semua customer dan mengurutkan dari qty terbanyak', function () {
    $rendang = menuBestSeller('Nasi Rendang');
    $soto = menuBestSeller('Soto Ayam');

    jualBestSeller('Budi', '2026-12-10', $soto, 8);
    jualBestSeller('Budi', '2026-12-11', $rendang, 6);
    jualBestSeller('Sari', '2026-12-12', $rendang, 6);

    $response = $this->actingAs(penggunaBestSeller('sales'))->get(route('salesapp.reports.best-seller'));

    expect(barisBestSeller($response))->toBe(['NASI RENDANG' => 12.0, 'SOTO AYAM' => 8.0])
        ->and($response->viewData('rows')->first())->toMatchArray([
            'total_orders' => 2, 'total_customers' => 2, 'total_amount' => 120000.0, 'share_percent' => 60.0,
        ])
        ->and($response->viewData('totalAmount'))->toBe(200000.0);
    $response->assertSeeInOrder(['1 Bulan Terakhir', '3 Bulan Terakhir', 'Semua Waktu']);
});

it('menyaring sebulan, 3 bulan, dan semua waktu tepat di batas tanggalnya', function () {
    $menus = collect([
        '2026-12-30' => 'Hari Ini', '2026-12-01' => 'Awal Sebulan', '2026-11-30' => 'Lewat Sebulan',
        '2026-10-01' => 'Awal Tiga Bulan', '2026-09-30' => 'Lewat Tiga Bulan',
    ]);
    $menus->each(fn (string $name, string $date) => jualBestSeller('Budi', $date, menuBestSeller($name), 1));

    $this->actingAs(penggunaBestSeller('sales'));
    $names = fn (array $query) => collect(barisBestSeller($this->get(route('salesapp.reports.best-seller', $query))))->keys()->sort()->values()->all();

    expect($names(['period' => '1-bulan']))->toBe(['AWAL SEBULAN', 'HARI INI'])
        ->and($names(['period' => '3-bulan']))->toBe(['AWAL SEBULAN', 'AWAL TIGA BULAN', 'HARI INI', 'LEWAT SEBULAN'])
        ->and($names(['period' => 'semua']))->toHaveCount(5)
        // Nilai ngawur dari URL jatuh ke bawaan, bukan error.
        ->and($names(['period' => 'ngawur', 'limit' => '-1']))->toBe(['AWAL SEBULAN', 'HARI INI'])
        ->and($names(['period' => ['x'], 'limit' => ['x']]))->toBe(['AWAL SEBULAN', 'HARI INI']);
});

it('hanya menghitung yang benar-benar terjual', function () {
    $menu = menuBestSeller('Nasi Goreng');

    jualBestSeller('Budi', '2026-12-10', $menu, 3, delivered: 10); // 7 retur
    jualBestSeller('Budi', '2026-12-11', $menu, 50, ['status' => 'draft']);
    jualBestSeller('Budi', '2026-12-12', $menu, 50, ['status' => 'archived']);
    jualBestSeller('Budi', '2026-12-13', $menu, 50, ['is_internal' => true]);
    jualBestSeller('Budi', '2026-12-14', menuBestSeller('Retur Semua'), 0, delivered: 5);

    $response = $this->actingAs(penggunaBestSeller('sales'))->get(route('salesapp.reports.best-seller', ['period' => 'semua']));

    expect(barisBestSeller($response))->toBe(['NASI GORENG' => 3.0]);
});

it('tidak menghitung biaya tambahan yang ditandai tanpa resep sebagai menu', function () {
    $surcharge = menuBestSeller('Harga Up 2K');
    $surcharge->update(['needs_recipe' => false]);
    jualBestSeller('Budi', '2026-12-10', $surcharge, 99);
    jualBestSeller('Budi', '2026-12-10', menuBestSeller('Nasi Rendang'), 2);

    $response = $this->actingAs(penggunaBestSeller('sales'))->get(route('salesapp.reports.best-seller'));

    expect(barisBestSeller($response))->toBe(['NASI RENDANG' => 2.0])
        ->and($response->viewData('totalQty'))->toBe(2.0);
});

it('menyatukan menu bernama sama yang terdaftar dua kali', function () {
    jualBestSeller('Budi', '2026-12-10', menuBestSeller('Bakmi Jawa'), 4);
    jualBestSeller('Sari', '2026-12-10', menuBestSeller('Bakmi Jawa'), 5);

    $response = $this->actingAs(penggunaBestSeller('sales'))->get(route('salesapp.reports.best-seller'));

    expect(barisBestSeller($response))->toBe(['BAKMI JAWA' => 9.0]);
});

it('membatasi Top N tanpa mengubah total semua menu', function () {
    foreach (range(1, 12) as $i) {
        jualBestSeller('Budi', '2026-12-10', menuBestSeller("Menu {$i}"), $i);
    }

    $this->actingAs(penggunaBestSeller('sales'));
    $response = $this->get(route('salesapp.reports.best-seller', ['limit' => '10']));

    expect(barisBestSeller($response))->toHaveCount(10)
        ->and($response->viewData('totalQty'))->toBe(78.0)
        ->and($response->viewData('menuCount'))->toBe(12)
        ->and(barisBestSeller($this->get(route('salesapp.reports.best-seller', ['limit' => 'semua']))))->toHaveCount(12);
});

it('mengunduh Excel dan PDF, juga saat belum ada penjualan', function () {
    $this->actingAs(penggunaBestSeller('sales'));

    $this->get(route('salesapp.reports.best-seller', ['period' => 'semua']))->assertOk()->assertSee('Belum ada penjualan');
    $this->get(route('salesapp.reports.best-seller.export.pdf', ['period' => 'semua']))->assertOk();

    jualBestSeller('Budi', '2026-12-10', menuBestSeller('Nasi Rendang'), 1500);

    $this->get(route('salesapp.reports.best-seller.export.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
    $file = $this->get(route('salesapp.reports.best-seller.export.excel'))->assertOk()->baseResponse->getFile();
    $cells = collect(Excel::toArray(new stdClass, $file->getPathname(), null, \Maatwebsite\Excel\Excel::XLSX)[0]);

    // Qty & omzet harus angka asli, bukan teks "1.500" yang terbaca 1,5.
    $row = $cells->first(fn (array $row) => in_array('NASI RENDANG', $row, true));
    expect($row[2])->toEqual(1500)->and($row[6])->toEqual(15000000);
});

it('hanya terbuka untuk sales, owner, dan superadmin', function () {
    foreach (['sales', 'owner', 'superadmin'] as $role) {
        $this->actingAs(penggunaBestSeller($role))->get(route('salesapp.reports.best-seller'))->assertOk();
    }

    $production = penggunaBestSeller('production');
    foreach (['', '.export.excel', '.export.pdf'] as $suffix) {
        $response = $this->actingAs($production)->get(route('salesapp.reports.best-seller'.$suffix));
        expect($response->status())->not->toBe(200);
    }
});
