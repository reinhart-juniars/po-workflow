<?php

use App\Exports\ViewExcelExport;
use App\Models\FinalReportOverride;
use App\Models\InventoryItem;
use App\Models\InventoryPurchase;
use App\Models\StockOpname;
use App\Models\User;
use Database\Seeders\TutupBukuNovember2026Seeder;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;

/*
 * Tutup buku November 2026 = Laporan Final yang sudah diterima klien (angka V2,
 * laporan_final_20261101_20261130.pdf). Laporan Final & Analisa HPP November
 * menampilkan angka itu persis, dan Desember mulai dari Sisa Stok final
 * (Bahan Baku 95.437.403 + Packaging 35.359.467 = 130.796.870).
 */

function tutupBukuUser(string $role): User
{
    Role::findOrCreate($role, 'web');

    $user = User::factory()->create(['force_password_change' => false]);
    $user->assignRole($role);

    return $user;
}

/** Bucket kategori stok seperti di produksi ("Bahan Baku" & "Packaging"). */
function tutupBukuBuckets(): array
{
    $bahanBaku = InventoryItem::query()->create(['name' => 'Bahan Baku', 'unit' => 'pcs', 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);
    $packaging = InventoryItem::query()->create(['name' => 'Packaging', 'unit' => 'pcs', 'category' => InventoryItem::CATEGORY_PACKAGING, 'is_active' => true]);

    return [$bahanBaku, $packaging];
}

it('shows the closed November 2026 figures exactly on the final report', function () {
    tutupBukuBuckets();
    $this->seed(TutupBukuNovember2026Seeder::class);

    $response = $this->actingAs(tutupBukuUser('accounting'))
        ->get(route('accountingapp.reports.final', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']))
        ->assertOk()
        ->assertSee('Rp 1.395.701.923')
        ->assertSee('Rp 937.885.165')
        ->assertSee('Rp 32.703.017')
        ->assertSee('16,43%');

    $summary = $response->viewData('balanceSummary');

    expect(collect($summary['assets'])->pluck('amount', 'label')->all())->toEqual([
        'Kas' => 660_055_186.0,
        'Piutang Usaha' => 25_713_000.0,
        'Aktiva Tetap' => 579_136_867.0,
        'Persediaan' => 130_796_870.0,
    ])
        ->and($summary['liability']['amount'])->toEqual(0.0)
        ->and($summary['capital']['amount'])->toEqual(457_816_758.0)
        ->and($summary['wealth']['amount'])->toEqual(937_885_165.0)
        // Neraca balance: aset = kewajiban + modal + kekayaan.
        ->and($summary['totalAssets'])->toEqual(1_395_701_923.0)
        ->and($summary['totalLiabilitiesAndEquity'])->toEqual(1_395_701_923.0);

    $profitLoss = $response->viewData('profitLoss');

    expect($profitLoss['totalPenjualan'])->toEqual(199_087_500.0)
        ->and($profitLoss['bahanBakuLama'])->toEqual(128_231_939.0)
        ->and($profitLoss['bahanBakuBaru'])->toEqual(122_228_440.0)
        ->and($profitLoss['sisaStok'])->toEqual(130_796_870.0)
        ->and($profitLoss['bahanBakuTerpakai'])->toEqual(119_663_509.0)
        ->and($profitLoss['totalPengeluaran'])->toEqual(46_720_974.0)
        ->and($profitLoss['labaRugi'])->toEqual(32_703_017.0)
        // T-akun balance: kiri = kanan = Penjualan.
        ->and($profitLoss['total'])->toEqual(199_087_500.0);
});

it('keeps system figures for partial ranges and for December, which opens at the November closing stock', function () {
    [$bahanBaku] = tutupBukuBuckets();
    $this->seed(TutupBukuNovember2026Seeder::class);

    InventoryPurchase::query()->create([
        'inventory_item_id' => $bahanBaku->id,
        'transaction_date' => '2026-12-05',
        'qty' => 1,
        'unit_cost' => 1_000_000,
        'payment_type' => 'cash',
    ]);

    $user = tutupBukuUser('accounting');

    // Kontrol: setengah November tidak memakai angka manual.
    $partial = $this->actingAs($user)
        ->get(route('accountingapp.reports.final', ['date_from' => '2026-11-01', 'date_to' => '2026-11-15']))
        ->assertOk();

    expect($partial->viewData('profitLoss')['totalPenjualan'])->toEqual(0.0)
        ->and($partial->viewData('profitLoss')['bahanBakuBaru'])->toEqual(0.0);

    // Desember: hitungan sistem, Bahan Baku Lama = Sisa Stok final November.
    $december = $this->actingAs($user)
        ->get(route('accountingapp.reports.final', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31']))
        ->assertOk();

    expect($december->viewData('profitLoss')['bahanBakuLama'])->toEqual(130_796_870.0)
        ->and($december->viewData('profitLoss')['bahanBakuBaru'])->toEqual(1_000_000.0);
});

it('uses the closed figures in the excel and pdf exports too', function () {
    tutupBukuBuckets();
    $this->seed(TutupBukuNovember2026Seeder::class);
    $range = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];
    $user = tutupBukuUser('accounting');

    Excel::fake();

    $this->actingAs($user)
        ->get(route('accountingapp.reports.final.export.excel', $range))
        ->assertOk();

    Excel::assertDownloaded('laporan_final_20261101_20261130.xlsx', function (ViewExcelExport $export) {
        $html = $export->view()->render();

        return str_contains($html, 'Rp 1.395.701.923')
            && str_contains($html, 'Rp 32.703.017')
            && str_contains($html, 'Rp 199.087.500');
    });

    $this->actingAs($user)
        ->get(route('accountingapp.reports.final.export.pdf', $range))
        ->assertOk()
        ->assertDownload('laporan_final_20261101_20261130.pdf');
});

it('uses the closed November figures as the real side of the hpp analysis', function () {
    tutupBukuBuckets();
    $this->seed(TutupBukuNovember2026Seeder::class);
    $owner = tutupBukuUser('owner');

    $november = $this->actingAs($owner)
        ->get(route('ownerapp.hpp-analysis', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']))
        ->assertOk();

    // Sama dengan V2: Real = Laporan Final, Hitungan dikunci 19,56%.
    expect($november->viewData('totalSales'))->toEqual(199_087_500.0)
        ->and($november->viewData('totalHppReal'))->toEqual(119_663_509.0)
        ->and($november->viewData('totalOhcReal'))->toEqual(46_720_974.0)
        ->and($november->viewData('totalProfitReal'))->toEqual(32_703_017.0)
        ->and($november->viewData('totalProfitRealPercent'))->toEqual(16.43)
        ->and($november->viewData('totalHppJual'))->toEqual(115_176_789.0)
        ->and($november->viewData('totalOhcJual'))->toEqual(44_969_196.0)
        ->and($november->viewData('totalProfitJual'))->toEqual(38_941_515.0)
        ->and($november->viewData('totalProfitPercent'))->toEqual(19.56)
        ->and($november->viewData('totalSelisihBb'))->toEqual(4_486_720.0)
        ->and($november->viewData('totalSelisihOhc'))->toEqual(1_751_778.0);

    // Oktober-November: total Real = jumlah baris bulanan (Oktober kosong).
    $range = $this->actingAs($owner)
        ->get(route('ownerapp.hpp-analysis', ['date_from' => '2026-10-01', 'date_to' => '2026-11-30']))
        ->assertOk();
    $rows = collect($range->viewData('periodRows'))->keyBy('period');

    expect($rows['2026-11']['profit_real'])->toEqual(32_703_017.0)
        ->and($rows['2026-10']['profit_real'])->toEqual(0.0)
        ->and($range->viewData('totalProfitReal'))->toEqual(32_703_017.0)
        ->and($range->viewData('totalHppReal'))->toEqual(119_663_509.0);

    // Kontrol: setengah November memakai hitungan sistem.
    $partial = $this->actingAs($owner)
        ->get(route('ownerapp.hpp-analysis', ['date_from' => '2026-11-01', 'date_to' => '2026-11-15']))
        ->assertOk();

    expect($partial->viewData('totalHppReal'))->toEqual(0.0)
        ->and($partial->viewData('totalSales'))->toEqual(0.0);
});

it('is idempotent and records the closing stock on the category buckets', function () {
    [$bahanBaku, $packaging] = tutupBukuBuckets();

    $this->seed(TutupBukuNovember2026Seeder::class);
    $this->seed(TutupBukuNovember2026Seeder::class);

    expect(FinalReportOverride::query()->count())->toBe(1)
        ->and(StockOpname::query()->count())->toBe(2)
        ->and(StockOpname::query()->where('inventory_item_id', $bahanBaku->id)->value('total_value'))->toEqual('95437403.00')
        ->and(StockOpname::query()->where('inventory_item_id', $packaging->id)->value('total_value'))->toEqual('35359467.00');
});

it('refuses to guess when a category bucket is missing', function () {
    // Hanya bucket Bahan Baku: Packaging tidak ada -> berhenti, tidak ada yang tertulis.
    InventoryItem::query()->create(['name' => 'Bahan Baku', 'unit' => 'pcs', 'category' => InventoryItem::CATEGORY_RAW_MATERIAL, 'is_active' => true]);

    expect(fn () => $this->seed(TutupBukuNovember2026Seeder::class))
        ->toThrow(RuntimeException::class, 'Bucket stok "Packaging" harus tepat satu');

    expect(FinalReportOverride::query()->count())->toBe(0)
        ->and(StockOpname::query()->count())->toBe(0);

    // Kontrol: dengan kedua bucket, seeder berjalan.
    InventoryItem::query()->create(['name' => 'Packaging', 'unit' => 'pcs', 'category' => InventoryItem::CATEGORY_PACKAGING, 'is_active' => true]);
    $this->seed(TutupBukuNovember2026Seeder::class);

    expect(FinalReportOverride::query()->count())->toBe(1);
});
