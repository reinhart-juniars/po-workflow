<?php

use App\Http\Controllers\AccountingAppController;
use App\Http\Controllers\AccountingPurchaseBillController;
use App\Http\Controllers\AdminAppController;
use App\Http\Controllers\AdminCustomerController;
use App\Http\Controllers\AdminProductController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BalanceSheetReportController;
use App\Http\Controllers\CashAccountController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryAppController;
use App\Http\Controllers\FinalReportController;
use App\Http\Controllers\FinancialController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\IncomeCategoryController;
use App\Http\Controllers\InventoryPurchaseController;
use App\Http\Controllers\InventoryUsageReportController;
use App\Http\Controllers\LeftoverStockController;
use App\Http\Controllers\MenuCatalogController;
use App\Http\Controllers\OwnerAppController;
use App\Http\Controllers\OwnerUserController;
use App\Http\Controllers\ProductionAppController;
use App\Http\Controllers\ProfitLossReportController;
use App\Http\Controllers\PurchaseBillReceiptController;
use App\Http\Controllers\SalesActualExtraPortionController;
use App\Http\Controllers\SalesAppController;
use App\Http\Controllers\SuperadminBackupController;
use App\Http\Controllers\SuperadminDashboardController;
use App\Http\Controllers\UserProfileController;
use App\Http\Controllers\WebsitePreviewController;
use App\Http\Controllers\WebsitePublishController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->group(function () {
    // Halaman login
    Route::get('/', [AuthController::class, 'showLogin'])
        ->name('login');
    Route::get('/login', [AuthController::class, 'showLogin']); // opsional, biar / & /login sama
    Route::post('/login', [AuthController::class, 'login'])
        ->name('login.submit');
    Route::post('/', [AuthController::class, 'login']);

    // Logout
    Route::post('/logout', [AuthController::class, 'logout'])
        ->middleware('auth')->name('logout');

    // 🔹 Dispatcher setelah login
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->middleware(['auth', 'force.password.change'])
        ->name('dashboard');
});

Route::middleware(['web', 'guest'])->group(function () {
    Route::get('/register', [RegisteredUserController::class, 'create'])
        ->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store']);

    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::middleware(['web', 'auth', 'force.password.change'])->group(function () {
    Route::get('/profile', [UserProfileController::class, 'edit'])
        ->name('profile.edit');

    Route::patch('/profile', [UserProfileController::class, 'update'])
        ->name('profile.update');
    Route::delete('/profile', [UserProfileController::class, 'destroy'])
        ->name('profile.destroy');

    Route::put('/profile/password', [UserProfileController::class, 'updatePassword'])
        ->name('profile.password.update');

    // Lonceng header Blade (tabel notifications yang sama dengan lonceng Filament).
    Route::get('/notifications/{id}/open', [\App\Http\Controllers\NotificationController::class, 'open'])
        ->name('notifications.open');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'readAll'])
        ->name('notifications.read-all');

    // Pencarian global (kotak di bilah atas). Terbuka untuk semua peran:
    // yang menyaring hasilnya adalah GlobalSearchService, per jenis dokumen.
    // `suggest` dipanggil tiap ketikan, jadi diberi pagar laju sendiri.
    Route::get('/search', [GlobalSearchController::class, 'index'])
        ->name('search.index');
    Route::get('/search/suggest', [GlobalSearchController::class, 'suggest'])
        ->middleware('throttle:60,1')
        ->name('search.suggest');
});

Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');
    Route::get('/verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::get('/confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');
    Route::post('/confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('/password', [PasswordController::class, 'update'])
        ->name('password.update');
});

Route::middleware(['web', 'auth', 'force.password.change', 'ensure.role:admin|owner|superadmin'])
    ->prefix('admin-app')
    ->name('adminapp.')
    ->group(function () {
        // Katalog Foto Menu pindah ke aplikasi Marketing; bookmark lama diarahkan.
        Route::get('/catalog', fn () => redirect()->route('marketingapp.catalog.index'));

        // Route Dashboard
        Route::get('/', [AdminAppController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard', function () {
            return redirect()->route('adminapp.dashboard');
        });

        // Route Orders
        Route::get('/orders', [AdminAppController::class, 'ordersIndex'])->name('orders.index');
        Route::get('/orders/{po}', [AdminAppController::class, 'ordersShow'])->name('orders.show');
        Route::post('/orders', [AdminAppController::class, 'ordersStore'])->name('orders.store');
        // Sisa stok siap Rencana Masak per produk pada tanggal kirim (petunjuk form PO).
        Route::get('/stok-siap', [AdminAppController::class, 'readyStockAvailable'])->name('ready-stock.available');

        // Edit & Update PO
        Route::get('/orders/{po}/edit', [AdminAppController::class, 'ordersEdit'])->name('orders.edit');
        Route::get('/orders/{po}/kebutuhan-bahan/excel', [AdminAppController::class, 'ordersBreakdownExcel'])->name('orders.breakdown.excel');
        Route::put('/orders/{po}', [AdminAppController::class, 'ordersUpdate'])->name('orders.update');

        // Delete PO
        Route::delete('/orders/{po}', [AdminAppController::class, 'ordersDestroy'])->name('orders.destroy');

        // Route SPK
        Route::get('/spk', [AdminAppController::class, 'spkIndex'])->name('spk.index');
        Route::post('/spk', [AdminAppController::class, 'spkStore'])->name('spk.store');

        // Route Delivery
        Route::get('/delivery', [AdminAppController::class, 'deliveryIndex'])->name('delivery.index');
        Route::post('/delivery', [AdminAppController::class, 'deliveryStore'])->name('delivery.store');

        // HARGA MENU: admin hanya mengisi Harga Non Lapak; menu dibuat tim menu (aplikasi Menu › Master Menu).
        Route::get('/products', [AdminProductController::class, 'index'])->name('products.index');
        Route::get('/products/export/excel', [AdminProductController::class, 'exportExcel'])->name('products.export.excel');
        Route::get('/products/{product}/edit', [AdminProductController::class, 'edit'])->name('products.edit');
        Route::put('/products/{product}', [AdminProductController::class, 'update'])->name('products.update');

        // MASTER CUSTOMER
        Route::get('/customers', [AdminCustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/export/excel', [AdminCustomerController::class, 'export'])->name('customers.export.excel');
        Route::get('/customers/create', [AdminCustomerController::class, 'create'])->name('customers.create');
        Route::post('/customers', [AdminCustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{customer}', [AdminCustomerController::class, 'show'])->name('customers.show')->whereNumber('customer');
        Route::get('/customers/{customer}/edit', [AdminCustomerController::class, 'edit'])->name('customers.edit');
        Route::put('/customers/{customer}', [AdminCustomerController::class, 'update'])->name('customers.update');

        // LAPORAN MENU TANPA HPP/OHC
        Route::get('/reports/missing-costs', [AdminAppController::class, 'ordersMissingCosts'])
            ->name('reports.missing-costs');
        Route::get('/reports/missing-costs/export/excel', [AdminAppController::class, 'exportMissingCostsExcel'])
            ->name('reports.missing-costs.export.excel');

        // LAPORAN PO
        Route::get('/reports/orders', [AdminAppController::class, 'ordersReport'])
            ->name('reports.orders');
        Route::get('/reports/orders/export/excel', [AdminAppController::class, 'exportOrdersExcel'])
            ->name('reports.orders.export.excel');
        Route::get('/reports/orders/export/pdf', [AdminAppController::class, 'exportOrdersPdf'])
            ->name('reports.orders.export.pdf');

        // LAPORAN BEST SELLER PER CUSTOMER
        Route::get('/reports/bestseller', [AdminAppController::class, 'bestSellerReport'])
            ->name('reports.bestseller');
        Route::get('/reports/bestseller/export/excel', [AdminAppController::class, 'exportBestSellerExcel'])
            ->name('reports.bestseller.export.excel');
        Route::get('/reports/bestseller/export/pdf', [AdminAppController::class, 'exportBestSellerPdf'])
            ->name('reports.bestseller.export.pdf');

        // LAPORAN PRODUKSI (SPK)
        Route::get('/reports/production', [AdminAppController::class, 'productionReport'])
            ->name('reports.production');
        Route::get('/reports/production/export/excel', [AdminAppController::class, 'exportProductionExcel'])
            ->name('reports.production.export.excel');
        Route::get('/reports/production/export/pdf', [AdminAppController::class, 'exportProductionPdf'])
            ->name('reports.production.export.pdf');

        // LAPORAN DELIVERY
        Route::get('/reports/delivery', [AdminAppController::class, 'deliveryReport'])
            ->name('reports.delivery');
        Route::get('/reports/delivery/export/excel', [AdminAppController::class, 'exportDeliveryExcel'])
            ->name('reports.delivery.export.excel');
        Route::get('/reports/delivery/export/pdf', [AdminAppController::class, 'exportDeliveryPdf'])
            ->name('reports.delivery.export.pdf');

        // AUDIT LOGS (khusus owner & superadmin)
        Route::get('/audit-logs', [AdminAppController::class, 'auditIndex'])
            ->middleware('ensure.role:owner,superadmin,admin')
            ->name('audit.index');
    });

Route::middleware(['web', 'auth', 'force.password.change', 'ensure.role:production|owner|superadmin'])
    ->prefix('production-app')
    ->name('productionapp.')
    ->group(function () {

        Route::get('/', [ProductionAppController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard', function () {
            return redirect()->route('productionapp.dashboard');
        });

        // detail PO (progress)
        Route::get('/orders/{po}', [ProductionAppController::class, 'show'])->name('orders.show');

        Route::put('/orders/{po}', [AdminAppController::class, 'ordersUpdate'])->name('orders.update');

        // ubah status menjadi completed
        Route::post('/orders/{po}/complete', [ProductionAppController::class, 'complete'])->name('orders.complete');

        // batalkan PO (customer membatalkan)
        Route::post('/orders/{po}/cancel', [ProductionAppController::class, 'cancel'])->name('orders.cancel');
    });

Route::middleware(['web', 'auth', 'force.password.change', 'ensure.role:delivery|owner|superadmin'])
    ->prefix('delivery-app')
    ->name('deliveryapp.')
    ->group(function () {
        Route::get('/', [DeliveryAppController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard', function () {
            return redirect()->route('deliveryapp.dashboard');
        });

        // Detail DO
        Route::get('/orders/{do}', [DeliveryAppController::class, 'show'])->name('orders.show');

        // Transisi status
        Route::post('/orders/{do}/start', [DeliveryAppController::class, 'start'])
            ->name('orders.start');     // ready -> on_delivery
        Route::post('/orders/{do}/cancel', [DeliveryAppController::class, 'cancel'])
            ->name('orders.cancel');   // on_delivery -> ready
        Route::post('/orders/{do}/done', [DeliveryAppController::class, 'complete'])
            ->name('orders.done');   // on_delivery -> delivered
    });

Route::middleware(['web', 'auth', 'force.password.change', 'ensure.role:sales|owner|superadmin'])
    ->prefix('sales-app')
    ->name('salesapp.')
    ->group(function () {
        // Katalog Foto Menu pindah ke aplikasi Marketing; bookmark lama diarahkan.
        Route::get('/catalog', fn () => redirect()->route('marketingapp.catalog.index'));
        Route::get('/', [SalesAppController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard', function () {
            return redirect()->route('salesapp.dashboard');
        });
        Route::get('/actuals/{salesActual}', [SalesAppController::class, 'edit'])->name('actuals.edit');
        Route::put('/actuals/{salesActual}', [SalesAppController::class, 'update'])->name('actuals.update');
        // PUT: tombol Submit mengirim form tabel (yang memakai @method('PUT')) supaya isiannya ikut disimpan.
        Route::match(['post', 'put'], '/actuals/{salesActual}/submit', [SalesAppController::class, 'submit'])->name('actuals.submit');
        // Barang Sisa: retur yang bisa dijual ke customer mana pun atau dibuang.
        Route::post('/actuals/{salesActual}/leftovers', [LeftoverStockController::class, 'storeOnActual'])->name('actuals.leftovers.store');
        Route::delete('/actuals/{salesActual}/leftovers/{item}', [LeftoverStockController::class, 'destroyOnActual'])->name('actuals.leftovers.destroy');
        Route::get('/barang-sisa', [LeftoverStockController::class, 'index'])->name('leftovers.index');
        Route::post('/barang-sisa/{entry}/jual', [LeftoverStockController::class, 'sell'])->name('leftovers.sell');
        Route::post('/barang-sisa/{entry}/buang', [LeftoverStockController::class, 'dispose'])->name('leftovers.dispose');
        Route::post('/barang-sisa/{entry}/batal', [LeftoverStockController::class, 'cancel'])->name('leftovers.cancel');
        // Rincian Barang Sisa per komponen (diketik bebas) + jual/buang per komponen.
        Route::post('/barang-sisa/{entry}/rinci', [LeftoverStockController::class, 'breakDown'])->name('leftovers.breakdowns.store');
        Route::put('/barang-sisa/rincian/{breakdown}', [LeftoverStockController::class, 'updateBreakdown'])->name('leftovers.breakdowns.update');
        Route::delete('/barang-sisa/rincian/{breakdown}', [LeftoverStockController::class, 'cancelBreakdown'])->name('leftovers.breakdowns.destroy');
        Route::post('/barang-sisa/komponen/{component}/jual', [LeftoverStockController::class, 'sellComponent'])->name('leftovers.components.sell');
        Route::post('/barang-sisa/komponen/{component}/buang', [LeftoverStockController::class, 'disposeComponent'])->name('leftovers.components.dispose');
        // Porsi Tambahan: customer minta lebih dari yang dikirim (ganti menu), ditagih harga PO.
        Route::post('/actuals/{salesActual}/porsi-tambahan', [SalesActualExtraPortionController::class, 'store'])->name('actuals.extra-portions.store');
        Route::delete('/actuals/{salesActual}/porsi-tambahan/{item}', [SalesActualExtraPortionController::class, 'destroy'])->name('actuals.extra-portions.destroy');
        Route::get('/reports', function () {
            return redirect()->route('salesapp.reports.final-retur');
        })->name('reports');
        Route::get('/reports/final-retur', [SalesAppController::class, 'reports'])->name('reports.final-retur');
        Route::get('/reports/waste', [SalesAppController::class, 'wasteReport'])->name('reports.waste');
        Route::get('/reports/waste/export/excel', [SalesAppController::class, 'exportWasteExcel'])->name('reports.waste.export.excel');
        Route::get('/reports/waste/export/pdf', [SalesAppController::class, 'exportWastePdf'])->name('reports.waste.export.pdf');
        Route::get('/reports/sales', [SalesAppController::class, 'salesReport'])->name('reports.sales');
        Route::get('/reports/sales/export/excel', [SalesAppController::class, 'exportSalesExcel'])->name('reports.sales.export.excel');
        Route::get('/reports/sales/export/pdf', [SalesAppController::class, 'exportSalesPdf'])->name('reports.sales.export.pdf');
        Route::get('/reports/best-seller', [SalesAppController::class, 'bestSellerReport'])->name('reports.best-seller');
        Route::get('/reports/best-seller/export/excel', [SalesAppController::class, 'exportBestSellerExcel'])->name('reports.best-seller.export.excel');
        Route::get('/reports/best-seller/export/pdf', [SalesAppController::class, 'exportBestSellerPdf'])->name('reports.best-seller.export.pdf');
    });

// Aplikasi Marketing: Katalog Foto Menu (Bagian B.4) dan centang menu yang
// tampil di website. Owner/superadmin ikut membuka seperti aplikasi lain.
Route::middleware(['web', 'auth', 'force.password.change', 'ensure.role:marketing|owner|superadmin'])
    ->prefix('marketing-app')
    ->name('marketingapp.')
    ->group(function () {
        Route::get('/', [MenuCatalogController::class, 'dashboard'])->name('dashboard');
        Route::get('/catalog', [MenuCatalogController::class, 'index'])->name('catalog.index');
        Route::post('/catalog/{product}/photo', [MenuCatalogController::class, 'upload'])->name('catalog.upload');
        Route::delete('/catalog/{product}/photo', [MenuCatalogController::class, 'destroyPhoto'])->name('catalog.photo.destroy');
        Route::patch('/catalog/{product}/website', [MenuCatalogController::class, 'updateWebsite'])->name('catalog.website');
        Route::patch('/catalog/{product}/sku', [MenuCatalogController::class, 'updateSku'])->name('catalog.sku');
        Route::get('/website/preview', [WebsitePreviewController::class, 'show'])->name('website.preview');
        Route::post('/website/publish', [WebsitePublishController::class, 'store'])->name('website.publish');
    });

// Panel Filament pindah dari /admin ke /inventory; tautan
// dan bookmark lama diarahkan ke tempat baru. Diletakkan sebelum grup lain
// supaya /admin-app (aplikasi Blade) tidak ikut tertangkap: pola ini hanya
// cocok untuk /admin dan /admin/... .
Route::get('/admin/{path?}', fn (?string $path = null) => redirect('/inventory'.($path ? '/'.$path : ''), 301))
    ->where('path', '.*')
    ->name('admin.legacy-redirect');

// Akar panel inventory tidak punya halaman sendiri: beranda sistem adalah
// dashboard peran pengguna.
Route::get('/inventory', fn () => redirect(auth()->check() ? \App\Support\Navigation::dashboardUrl(auth()->user()) : route('login')))
    ->middleware('web')
    ->name('inventory.home');

Route::get('/menu', fn () => redirect(auth()->check() ? \App\Support\Navigation::dashboardUrl(auth()->user()) : route('login')))
    ->middleware('web')
    ->name('menu.home');

// Resep & HPP pindah dari aplikasi Inventory ke aplikasi Menu (revisi
// 7 Okt 2026). Tautan lama -- bookmark, panduan PDF -- diarahkan ke sana.
Route::get('/inventory/{slug}/{path?}', fn (string $slug, ?string $path = null) => redirect('/menu/'.$slug.($path ? '/'.$path : ''), 301))
    ->whereIn('slug', ['recipes', 'recipe-mismatches', 'inventory-unit-conversions', 'pencocokan-menu', 'pekerjaan-menu', 'hpp-comparison-report', 'menu-tidak-diproduksi'])
    ->where('path', '.*')
    ->name('menu.legacy-redirect');

Route::middleware(['web', 'auth', 'force.password.change', 'ensure.role:superadmin'])
    ->prefix('superadmin')
    ->name('superadmin.')
    ->group(function () {
        Route::get('/dashboard', [SuperadminDashboardController::class, 'index'])
            ->name('dashboard');

        // BACKUP & RESTORE DATABASE
        Route::get('/backup', [SuperadminBackupController::class, 'index'])
            ->name('backup.index');
        Route::get('/backup/download', [SuperadminBackupController::class, 'download'])
            ->name('backup.download');
        Route::post('/backup/restore', [SuperadminBackupController::class, 'restore'])
            ->name('backup.restore');
    });

Route::middleware(['web', 'auth', 'force.password.change', 'ensure.role:owner|superadmin|admin'])
    ->prefix('owner-app')
    ->name('ownerapp.')
    ->group(function () {

        // DASHBOARD RINGKASAN
        Route::get('/', [OwnerAppController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard', function () {
            return redirect()->route('ownerapp.dashboard');
        });

        // MASTER USER (khusus owner & superadmin)
        Route::get('/users', [OwnerUserController::class, 'index'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('users.index');
        Route::post('/users', [OwnerUserController::class, 'store'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('users.store');
        Route::put('/users/{user}', [OwnerUserController::class, 'update'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('users.update');
        // 🔥 RESET PASSWORD
        Route::patch('/users/{user}/reset-password',
            [OwnerUserController::class, 'resetPassword'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('users.reset-password');
        // (opsional) NONAKTIFKAN USER
        Route::patch('/users/{user}/deactivate',
            [OwnerUserController::class, 'deactivate'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('users.deactivate');
        Route::delete('/users/{user}', [OwnerUserController::class, 'destroy'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('users.destroy');

        Route::get('/audit-logs', [OwnerAppController::class, 'auditIndex'])
            ->middleware('ensure.role:owner,superadmin,admin')
            ->name('audit.index');

        Route::get('/hpp-analysis', [OwnerAppController::class, 'hppAnalysis'])
            ->middleware('ensure.role:owner,superadmin,admin')
            ->name('hpp-analysis');

        // Shortcuts
        Route::get('/open/admin-app', fn () => redirect('/admin-app'))->name('open.admin');
        Route::get('/open/production-app', fn () => redirect('/production-app'))->name('open.production');
        Route::get('/open/delivery-app', fn () => redirect('/delivery-app'))->name('open.delivery');
    });

Route::middleware(['web', 'auth', 'ensure.role:accounting|owner|superadmin'])
    ->prefix('accounting-app')
    ->name('accountingapp.')
    ->group(function () {

        Route::get('/', [AccountingAppController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard', function () {
            return redirect()->route('accountingapp.dashboard');
        });

        // Cash out / pengeluaran
        Route::get('/expenses', [AccountingAppController::class, 'expensesIndex'])->name('expenses.index');
        Route::post('/expenses', [AccountingAppController::class, 'expensesStore'])->name('expenses.store');
        Route::get('/other-incomes', [AccountingAppController::class, 'otherIncomesIndex'])->name('other-incomes.index');
        Route::post('/other-incomes', [AccountingAppController::class, 'otherIncomesStore'])->name('other-incomes.store');
        Route::get('/other-incomes/{otherIncome}/edit', [AccountingAppController::class, 'otherIncomesEdit'])->name('other-incomes.edit');
        Route::put('/other-incomes/{otherIncome}', [AccountingAppController::class, 'otherIncomesUpdate'])->name('other-incomes.update');
        Route::delete('/other-incomes/{otherIncome}', [AccountingAppController::class, 'otherIncomesDestroy'])->name('other-incomes.destroy');
        Route::get('/sales-closings', [AccountingAppController::class, 'salesClosingsIndex'])->name('sales-closings.index');
        Route::post('/sales-closings', [AccountingAppController::class, 'salesClosingsStore'])->name('sales-closings.store');
        Route::get('/opening-balances', [AccountingAppController::class, 'openingBalancesIndex'])->name('opening-balances.index');
        Route::post('/opening-balances', [AccountingAppController::class, 'openingBalancesStore'])->name('opening-balances.store');
        Route::get('/opening-balances/{openingBalance}/edit', [AccountingAppController::class, 'openingBalancesEdit'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('opening-balances.edit');
        Route::put('/opening-balances/{openingBalance}', [AccountingAppController::class, 'openingBalancesUpdate'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('opening-balances.update');
        Route::get('/balance-sheet-adjustments', [AccountingAppController::class, 'balanceSheetAdjustmentsIndex'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('balance-sheet-adjustments.index');
        Route::post('/balance-sheet-adjustments', [AccountingAppController::class, 'balanceSheetAdjustmentsStore'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('balance-sheet-adjustments.store');
        Route::get('/balance-sheet-adjustments/{balanceSheetAdjustment}/edit', [AccountingAppController::class, 'balanceSheetAdjustmentsEdit'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('balance-sheet-adjustments.edit');
        Route::put('/balance-sheet-adjustments/{balanceSheetAdjustment}', [AccountingAppController::class, 'balanceSheetAdjustmentsUpdate'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('balance-sheet-adjustments.update');
        Route::delete('/balance-sheet-adjustments/{balanceSheetAdjustment}', [AccountingAppController::class, 'balanceSheetAdjustmentsDestroy'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('balance-sheet-adjustments.destroy');
        Route::get('/profit-loss-adjustments', [AccountingAppController::class, 'profitLossAdjustmentsIndex'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('profit-loss-adjustments.index');
        Route::post('/profit-loss-adjustments', [AccountingAppController::class, 'profitLossAdjustmentsStore'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('profit-loss-adjustments.store');
        Route::get('/profit-loss-adjustments/{profitLossAdjustment}/edit', [AccountingAppController::class, 'profitLossAdjustmentsEdit'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('profit-loss-adjustments.edit');
        Route::put('/profit-loss-adjustments/{profitLossAdjustment}', [AccountingAppController::class, 'profitLossAdjustmentsUpdate'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('profit-loss-adjustments.update');
        Route::delete('/profit-loss-adjustments/{profitLossAdjustment}', [AccountingAppController::class, 'profitLossAdjustmentsDestroy'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('profit-loss-adjustments.destroy');
        Route::get('/period-closings', [AccountingAppController::class, 'periodClosingsIndex'])->name('period-closings.index');
        Route::post('/period-closings', [AccountingAppController::class, 'periodClosingsStore'])->name('period-closings.store');
        Route::delete('/period-closings/{periodClosing}', [AccountingAppController::class, 'periodClosingsDestroy'])->name('period-closings.destroy');
        Route::get('/periods', [AccountingAppController::class, 'periodsIndex'])->name('periods.index');
        Route::get('/periods/export/excel', [AccountingAppController::class, 'exportReceivablesExcel'])->name('periods.export.excel');
        Route::get('/periods/export/pdf', [AccountingAppController::class, 'exportReceivablesPdf'])->name('periods.export.pdf');
        Route::post('/periods/{po}/complete', [AccountingAppController::class, 'periodsComplete'])->name('periods.complete');
        // Lunasi beberapa piutang sekaligus (revisi Des 2026): customer yang
        // membayar banyak PO pada hari yang sama.
        Route::post('/periods/complete-bulk', [AccountingAppController::class, 'periodsCompleteBulk'])->name('periods.complete-bulk');
        Route::get('/payables', [AccountingAppController::class, 'payablesIndex'])->name('payables.index');

        // Tagihan Pembelian dari gudang (revisi 7 Okt 2026): accounting
        // membayar, menjadikan hutang supplier, atau mengembalikan.
        Route::get('/purchase-bills', [AccountingPurchaseBillController::class, 'index'])->name('purchase-bills.index');
        Route::get('/purchase-bills/{purchaseBill}', [AccountingPurchaseBillController::class, 'show'])->name('purchase-bills.show');
        Route::post('/purchase-bills/{purchaseBill}/pay', [AccountingPurchaseBillController::class, 'pay'])->name('purchase-bills.pay');
        Route::post('/purchase-bills/{purchaseBill}/credit', [AccountingPurchaseBillController::class, 'credit'])->name('purchase-bills.credit');
        Route::post('/purchase-bills/{purchaseBill}/return', [AccountingPurchaseBillController::class, 'returnToInventory'])->name('purchase-bills.return');
        Route::get('/master-categories', [AccountingAppController::class, 'categoriesIndex'])->name('categories.index');
        Route::post('/master-categories', [AccountingAppController::class, 'categoriesStore'])->name('categories.store');
        // Didaftarkan sebelum {category} supaya "pengaturan" tidak dibaca sebagai id kategori.
        Route::put('/master-categories/pengaturan', [AccountingAppController::class, 'categoriesSettingsUpdate'])->name('categories.settings');
        Route::put('/master-categories/{category}', [AccountingAppController::class, 'categoriesUpdate'])->name('categories.update');
        Route::delete('/master-categories/{category}', [AccountingAppController::class, 'categoriesDestroy'])->name('categories.destroy');
        Route::resource('cash-accounts', CashAccountController::class)->except(['show']);
        Route::get('/cash-account-transfers', [AccountingAppController::class, 'cashAccountTransfersIndex'])
            ->name('cash-account-transfers.index');
        Route::post('/cash-account-transfers', [AccountingAppController::class, 'cashAccountTransfersStore'])
            ->name('cash-account-transfers.store');
        Route::delete('/cash-account-transfers/{cashAccountTransfer}', [AccountingAppController::class, 'cashAccountTransfersDestroy'])
            ->name('cash-account-transfers.destroy');
        Route::resource('income-categories', IncomeCategoryController::class)->except(['show']);
        // Master item, saldo awal stok, dan opname kini satu pemilik: modul
        // inventory (Filament). Route lama dipertahankan sebagai pengalih.
        Route::get('/inventory-items', fn () => redirect()->route('filament.admin.resources.inventory-items.index'))->name('inventory-items.index');
        Route::get('/inventory-openings', fn () => redirect()->route('filament.admin.resources.inventory-openings.index'))->name('inventory-openings.index');
        Route::get('/stock-opnames', fn () => redirect()->route('filament.admin.resources.stock-opnames.index'))->name('stock-opnames.index');
        Route::resource('inventory-purchases', InventoryPurchaseController::class)->except(['show', 'destroy']);
        Route::delete('/inventory-purchases/{inventoryPurchase}', [InventoryPurchaseController::class, 'destroy'])
            ->middleware('ensure.role:owner,superadmin')
            ->name('inventory-purchases.destroy');

        // optional: edit & update pengeluaran
        Route::get('/expenses/{cashOut}/edit', [AccountingAppController::class, 'expensesEdit'])->name('expenses.edit');
        Route::put('/expenses/{cashOut}', [AccountingAppController::class, 'expensesUpdate'])->name('expenses.update');
        Route::delete('/expenses/{cashOut}', [AccountingAppController::class, 'expensesDestroy'])->name('expenses.destroy');

        // laporan ringkas
        Route::get('/reports/cashflow', [AccountingAppController::class, 'cashflowReport'])->name('reports.cashflow');
        Route::get('/reports/cashflow/export/excel', [AccountingAppController::class, 'exportCashflowExcel'])->name('reports.cashflow.export.excel');
        Route::get('/reports/cashflow/export/pdf', [AccountingAppController::class, 'exportCashflowPdf'])->name('reports.cashflow.export.pdf');
        Route::get('/reports/sales', [AccountingAppController::class, 'salesReport'])->name('reports.sales');
        Route::get('/reports/sales/export/excel', [AccountingAppController::class, 'exportSalesExcel'])->name('reports.sales.export.excel');
        Route::get('/reports/sales/export/pdf', [AccountingAppController::class, 'exportSalesPdf'])->name('reports.sales.export.pdf');
        Route::get('/reports/profit-loss', [ProfitLossReportController::class, 'index'])->name('reports.profit-loss');
        Route::get('/reports/profit-loss/export/excel', [ProfitLossReportController::class, 'exportExcel'])->name('reports.profit-loss.export.excel');
        Route::get('/reports/profit-loss/export/pdf', [ProfitLossReportController::class, 'exportPdf'])->name('reports.profit-loss.export.pdf');
        Route::get('/reports/profit-loss/yearly', [ProfitLossReportController::class, 'yearly'])->name('reports.profit-loss.yearly');
        Route::get('/reports/profit-loss/yearly/export/excel', [ProfitLossReportController::class, 'exportYearlyExcel'])->name('reports.profit-loss.yearly.export.excel');
        Route::get('/reports/profit-loss/yearly/export/pdf', [ProfitLossReportController::class, 'exportYearlyPdf'])->name('reports.profit-loss.yearly.export.pdf');
        Route::get('/reports/balance-sheet', [BalanceSheetReportController::class, 'index'])->name('reports.balance-sheet');
        Route::get('/reports/balance-sheet/export/excel', [BalanceSheetReportController::class, 'exportExcel'])->name('reports.balance-sheet.export.excel');
        Route::get('/reports/balance-sheet/export/pdf', [BalanceSheetReportController::class, 'exportPdf'])->name('reports.balance-sheet.export.pdf');
        Route::get('/reports/final', [FinalReportController::class, 'index'])->name('reports.final');
        Route::get('/reports/final/export/excel', [FinalReportController::class, 'exportExcel'])->name('reports.final.export.excel');
        Route::get('/reports/final/export/pdf', [FinalReportController::class, 'exportPdf'])->name('reports.final.export.pdf');
        Route::get('/reports/inventory-usage', [InventoryUsageReportController::class, 'index'])->name('reports.inventory-usage');
        Route::get('/reports/inventory-usage/export/excel', [InventoryUsageReportController::class, 'exportExcel'])->name('reports.inventory-usage.export.excel');
        Route::get('/reports/inventory-usage/export/pdf', [InventoryUsageReportController::class, 'exportPdf'])->name('reports.inventory-usage.export.pdf');
    });

// Foto nota Tagihan Pembelian (disk privat): gudang & accounting, lewat policy.
Route::middleware(['web', 'auth', 'force.password.change'])
    ->get('/purchase-bills/{purchaseBill}/nota', [PurchaseBillReceiptController::class, 'show'])
    ->name('purchase-bills.receipt');

Route::middleware(['web', 'auth'])->prefix('financial')->name('financial.')->group(function () {
    Route::get('/dashboard', [FinancialController::class, 'dashboard'])->name('dashboard');

    Route::get('/expenses', [FinancialController::class, 'expensesIndex'])->name('expenses.index');
    Route::post('/expenses', [FinancialController::class, 'expensesStore'])->name('expenses.store');
});
