<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Satu-satunya definisi navigasi 3S ONE (Business Control System).
 *
 * Dua tingkat, seperti yang sudah dikenal pengguna: **aplikasi** di bilah
 * atas (Owner, Admin, Accounting, Inventory, Sales, Marketing, Production,
 * Menu, Delivery, Superadmin) dan **menu aplikasi** di sidebar, dikelompokkan per seksi.
 *
 * Dibaca oleh dua penyaji: layout Blade (`layouts.shell`) dan panel
 * Filament (modul inventory). Bilah aplikasinya sama persis di keduanya;
 * sidebar Filament diisi resource/page-nya sendiri dengan nama grup yang
 * sama dengan seksi di sini (tes SystemShellTest menjaga keduanya sinkron).
 *
 * Setiap halaman punya satu pemilik: 'blade' (route bernama, dijaga peran
 * lewat ensure.role) atau 'filament' (dijaga izin modul lewat policy).
 */
class Navigation
{
    /**
     * Aplikasi, urut seperti bilah atas. `roles` = siapa yang melihat tabnya
     * (Inventory mengikuti User::PANEL_ROLES). `pattern` = path yang menandai
     * aplikasi ini sedang dibuka.
     *
     * @return array<string, array{label: string, icon: string, dashboard: string, pattern: string, roles: list<string>}>
     */
    public static function apps(): array
    {
        return [
            'superadmin' => ['label' => 'Superadmin', 'icon' => 'heroicon-o-shield-check', 'dashboard' => 'superadmin.dashboard', 'pattern' => 'superadmin*', 'roles' => ['superadmin']],
            'owner' => ['label' => 'Owner', 'icon' => 'heroicon-o-building-storefront', 'dashboard' => 'ownerapp.dashboard', 'pattern' => 'owner-app*', 'roles' => ['owner', 'superadmin']],
            'admin' => ['label' => 'Admin', 'icon' => 'heroicon-o-clipboard-document-list', 'dashboard' => 'adminapp.dashboard', 'pattern' => 'admin-app*', 'roles' => ['admin', 'owner', 'superadmin']],
            'accounting' => ['label' => 'Accounting', 'icon' => 'heroicon-o-banknotes', 'dashboard' => 'accountingapp.dashboard', 'pattern' => 'accounting-app*', 'roles' => ['accounting', 'owner', 'superadmin']],
            'inventory' => ['label' => 'Inventory', 'icon' => 'heroicon-o-cube', 'dashboard' => 'filament.admin.pages.dashboard', 'pattern' => 'inventory*', 'roles' => User::PANEL_ROLES],
            'menu' => ['label' => 'Menu', 'icon' => 'heroicon-o-book-open', 'dashboard' => 'filament.menu.pages.dashboard', 'pattern' => 'menu*', 'roles' => User::MENU_ROLES],
            'sales' => ['label' => 'Sales', 'icon' => 'heroicon-o-shopping-bag', 'dashboard' => 'salesapp.dashboard', 'pattern' => 'sales-app*', 'roles' => ['sales', 'owner', 'superadmin']],
            'marketing' => ['label' => 'Marketing', 'icon' => 'heroicon-o-megaphone', 'dashboard' => 'marketingapp.dashboard', 'pattern' => 'marketing-app*', 'roles' => ['marketing', 'owner', 'superadmin']],
            'production' => ['label' => 'Production', 'icon' => 'heroicon-o-fire', 'dashboard' => 'productionapp.dashboard', 'pattern' => 'production-app*', 'roles' => ['production', 'owner', 'superadmin']],
            'delivery' => ['label' => 'Delivery', 'icon' => 'heroicon-o-truck', 'dashboard' => 'deliveryapp.dashboard', 'pattern' => 'delivery-app*', 'roles' => ['delivery', 'owner', 'superadmin']],
        ];
    }

    /**
     * Menu tiap aplikasi: seksi => item. `roles` (Blade) atau `can` (Filament)
     * boleh menyempitkan lebih jauh dari peran aplikasinya; tanpa keduanya,
     * item mengikuti peran aplikasi.
     *
     * @return array<string, array<string, list<array{label: string, route: string, match?: string|list<string>, roles?: list<string>, can?: string, icon?: string}>>>
     */
    public static function menus(): array
    {
        $ownerOnly = ['owner', 'superadmin'];

        return [
            'superadmin' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'superadmin.dashboard', 'icon' => 'heroicon-o-home'],
                ],
                'Sistem' => [
                    ['label' => 'Backup Database', 'route' => 'superadmin.backup.index', 'match' => 'superadmin.backup.*', 'icon' => 'heroicon-o-circle-stack'],
                ],
            ],
            'owner' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'ownerapp.dashboard', 'icon' => 'heroicon-o-home'],
                ],
                'Manajemen' => [
                    ['label' => 'Master User', 'route' => 'ownerapp.users.index', 'match' => 'ownerapp.users.*', 'icon' => 'heroicon-o-users', 'roles' => $ownerOnly],
                    ['label' => 'Analisa HPP', 'route' => 'ownerapp.hpp-analysis', 'icon' => 'heroicon-o-calculator'],
                    ['label' => 'Audit Logs', 'route' => 'ownerapp.audit.index', 'match' => 'ownerapp.audit.*', 'icon' => 'heroicon-o-document-magnifying-glass'],
                ],
            ],
            // Admin = mini CRM: customer, pesanan, menu & harga jual, laporan.
            'admin' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'adminapp.dashboard', 'icon' => 'heroicon-o-home'],
                ],
                'Customer' => [
                    ['label' => 'Customer', 'route' => 'adminapp.customers.index', 'match' => 'adminapp.customers.*', 'icon' => 'heroicon-o-user-group'],
                ],
                'Pesanan' => [
                    ['label' => 'Purchase Orders', 'route' => 'adminapp.orders.index', 'match' => 'adminapp.orders.*', 'icon' => 'heroicon-o-clipboard-document-list'],
                    ['label' => 'SPK', 'route' => 'adminapp.spk.index', 'match' => 'adminapp.spk.*', 'icon' => 'heroicon-o-calendar-days'],
                    ['label' => 'Delivery', 'route' => 'adminapp.delivery.index', 'match' => 'adminapp.delivery.*', 'icon' => 'heroicon-o-truck'],
                ],
                'Menu & Harga' => [
                    ['label' => 'Harga Menu', 'route' => 'adminapp.products.index', 'match' => 'adminapp.products.*', 'icon' => 'heroicon-o-squares-2x2'],
                    ['label' => 'Menu Tanpa HPP/OHC', 'route' => 'adminapp.reports.missing-costs', 'match' => 'adminapp.reports.missing-costs*', 'icon' => 'heroicon-o-exclamation-triangle'],
                ],
                'Laporan' => [
                    ['label' => 'Laporan PO', 'route' => 'adminapp.reports.orders', 'match' => 'adminapp.reports.orders*', 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Laporan Produksi', 'route' => 'adminapp.reports.production', 'match' => 'adminapp.reports.production*', 'icon' => 'heroicon-o-chart-bar'],
                    ['label' => 'Laporan Delivery', 'route' => 'adminapp.reports.delivery', 'match' => 'adminapp.reports.delivery*', 'icon' => 'heroicon-o-presentation-chart-line'],
                    ['label' => 'Laporan Best Seller', 'route' => 'adminapp.reports.bestseller', 'match' => 'adminapp.reports.bestseller*', 'icon' => 'heroicon-o-trophy'],
                ],
            ],
            'accounting' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'accountingapp.dashboard', 'icon' => 'heroicon-o-home'],
                ],
                'Master Data' => [
                    ['label' => 'Akun Kas', 'route' => 'accountingapp.cash-accounts.index', 'match' => 'accountingapp.cash-accounts.*', 'icon' => 'heroicon-o-wallet'],
                    ['label' => 'Kategori Pemasukan', 'route' => 'accountingapp.income-categories.index', 'match' => 'accountingapp.income-categories.*', 'icon' => 'heroicon-o-tag'],
                    ['label' => 'Kategori Pengeluaran', 'route' => 'accountingapp.categories.index', 'match' => 'accountingapp.categories.*', 'icon' => 'heroicon-o-tag'],
                ],
                'Setup Awal' => [
                    ['label' => 'Saldo Awal', 'route' => 'accountingapp.opening-balances.index', 'match' => 'accountingapp.opening-balances.*', 'icon' => 'heroicon-o-banknotes'],
                    ['label' => 'Adjustment Neraca', 'route' => 'accountingapp.balance-sheet-adjustments.index', 'match' => 'accountingapp.balance-sheet-adjustments.*', 'icon' => 'heroicon-o-adjustments-horizontal', 'roles' => $ownerOnly],
                    ['label' => 'Adjustment Laba Rugi', 'route' => 'accountingapp.profit-loss-adjustments.index', 'match' => 'accountingapp.profit-loss-adjustments.*', 'icon' => 'heroicon-o-adjustments-horizontal', 'roles' => $ownerOnly],
                ],
                'Transaksi' => [
                    ['label' => 'Pemasukan Lain', 'route' => 'accountingapp.other-incomes.index', 'match' => 'accountingapp.other-incomes.*', 'icon' => 'heroicon-o-arrow-down-tray'],
                    ['label' => 'Closing Penjualan', 'route' => 'accountingapp.sales-closings.index', 'match' => 'accountingapp.sales-closings.*', 'icon' => 'heroicon-o-lock-closed'],
                    ['label' => 'Pengeluaran', 'route' => 'accountingapp.expenses.index', 'match' => 'accountingapp.expenses.*', 'icon' => 'heroicon-o-arrow-up-tray'],
                    ['label' => 'Tagihan Pembelian', 'route' => 'accountingapp.purchase-bills.index', 'match' => 'accountingapp.purchase-bills.*', 'icon' => 'heroicon-o-receipt-percent'],
                    ['label' => 'Transfer Antar Akun', 'route' => 'accountingapp.cash-account-transfers.index', 'match' => 'accountingapp.cash-account-transfers.*', 'icon' => 'heroicon-o-arrows-right-left'],
                ],
                'Monitoring' => [
                    ['label' => 'Monitoring Hutang', 'route' => 'accountingapp.payables.index', 'match' => 'accountingapp.payables.*', 'icon' => 'heroicon-o-receipt-percent'],
                    ['label' => 'Monitoring Piutang', 'route' => 'accountingapp.periods.index', 'match' => 'accountingapp.periods.*', 'icon' => 'heroicon-o-eye'],
                    ['label' => 'Monitoring Pembelian Stok', 'route' => 'accountingapp.inventory-purchases.index', 'match' => 'accountingapp.inventory-purchases.*', 'icon' => 'heroicon-o-shopping-cart'],
                ],
                'Kontrol Periode' => [
                    ['label' => 'Status Periode', 'route' => 'accountingapp.period-closings.index', 'match' => 'accountingapp.period-closings.*', 'icon' => 'heroicon-o-calendar'],
                ],
                'Laporan' => [
                    ['label' => 'Laporan Cashflow', 'route' => 'accountingapp.reports.cashflow', 'icon' => 'heroicon-o-arrow-trending-up'],
                    ['label' => 'Laporan Penjualan', 'route' => 'accountingapp.reports.sales', 'match' => 'accountingapp.reports.sales*', 'icon' => 'heroicon-o-chart-bar'],
                    ['label' => 'Laporan Laba Rugi', 'route' => 'accountingapp.reports.profit-loss', 'match' => 'accountingapp.reports.profit-loss*', 'icon' => 'heroicon-o-scale'],
                    ['label' => 'Laporan Neraca', 'route' => 'accountingapp.reports.balance-sheet', 'match' => 'accountingapp.reports.balance-sheet*', 'icon' => 'heroicon-o-document-text'],
                    ['label' => 'Laporan Pemakaian Bahan', 'route' => 'accountingapp.reports.inventory-usage', 'match' => 'accountingapp.reports.inventory-usage*', 'icon' => 'heroicon-o-cube'],
                    ['label' => 'Laporan Final', 'route' => 'accountingapp.reports.final', 'match' => 'accountingapp.reports.final*', 'icon' => 'heroicon-o-document-check'],
                ],
            ],
            // Nama seksi = $navigationGroup resource/page Filament; urutan item
            // = $navigationSort. Sidebar panel dirender Filament sendiri.
            'inventory' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'filament.admin.pages.dashboard', 'can' => 'inventory.view'],
                ],
                'Inventory' => [
                    ['label' => 'Item Inventaris', 'route' => 'filament.admin.resources.inventory-items.index', 'can' => 'inventory.view'],
                    ['label' => 'Impor Laporan Stok', 'route' => 'filament.admin.pages.impor-laporan-stok', 'can' => 'inventory.manage'],
                    ['label' => 'Opname Bahan', 'route' => 'filament.admin.pages.opname-bahan', 'can' => 'inventory.manage'],
                    ['label' => 'Nilai Stok Akhir Bulan', 'route' => 'filament.admin.pages.nilai-stok-akhir-bulan', 'can' => 'inventory.manage'],
                    ['label' => 'Riwayat Nilai Stok', 'route' => 'filament.admin.resources.stock-opnames.index', 'can' => 'inventory.view'],
                    ['label' => 'Susut Bahan', 'route' => 'filament.admin.pages.susut-bahan', 'can' => 'ledger.view'],
                    ['label' => 'Saldo Awal Stok', 'route' => 'filament.admin.resources.inventory-openings.index', 'can' => 'inventory.view'],
                    ['label' => 'Master Satuan', 'route' => 'filament.admin.resources.master-satuan.index', 'can' => 'inventory.view'],
                    ['label' => 'Pengaturan Inventory', 'route' => 'filament.admin.pages.pengaturan-inventory', 'can' => 'settings.manage'],
                ],
                // Modul Pembelian (revisi 7 Okt 2026): gudang belanja lalu
                // menagih ke accounting lewat Tagihan Pembelian.
                'Pembelian' => [
                    ['label' => 'Tagihan Pembelian', 'route' => 'filament.admin.resources.purchase-bills.index', 'can' => 'inventory.view'],
                    ['label' => 'Pembelian Bahan Baku', 'route' => 'filament.admin.resources.inventory-purchases.index', 'can' => 'inventory.view'],
                    ['label' => 'Rekap Barang Masuk', 'route' => 'filament.admin.pages.rekap-barang-masuk', 'can' => 'inventory.view'],
                    ['label' => 'Master Supplier', 'route' => 'filament.admin.resources.suppliers.index', 'can' => 'inventory.view'],
                ],
                'Produksi' => [
                    ['label' => 'Rencana Masak', 'route' => 'filament.admin.pages.rencana-masak', 'can' => 'production.view'],
                    ['label' => 'Impor Rencana Masak', 'route' => 'filament.admin.pages.impor-rencana-masak', 'can' => 'plan.manage'],
                    ['label' => 'SPK Produksi', 'route' => 'filament.admin.resources.production-orders.index', 'can' => 'production.view'],
                    ['label' => 'Rekap Lembar Kerja', 'route' => 'filament.admin.pages.rekap-lembar-kerja', 'can' => 'production.view'],
                    ['label' => 'Tarik Resep', 'route' => 'filament.admin.pages.tarik-resep', 'can' => 'recipe.view'],
                    ['label' => 'Form Kebutuhan', 'route' => 'filament.admin.resources.requisitions.index', 'can' => 'production.view'],
                    ['label' => 'Batch Sub-Menu', 'route' => 'filament.admin.pages.batch-sub-menu', 'can' => ['production.manage', 'inventory.manage']],
                    ['label' => 'Kartu Stok', 'route' => 'filament.admin.resources.inventory-movements.index', 'can' => 'ledger.view'],
                    ['label' => 'Pelaksana & Pemeriksa', 'route' => 'filament.admin.resources.production-workers.index', 'can' => 'production.view'],
                ],
            ],
            // Aplikasi Menu (panel Filament /menu): resep, biaya, dan Master Menu. Harga
            // non lapak tetap diisi admin di Admin › Harga Menu.
            'menu' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'filament.menu.pages.dashboard', 'can' => 'recipe.view'],
                ],
                'Menu & Resep' => [
                    ['label' => 'Menu Utama & Sub Menu', 'route' => 'filament.menu.resources.recipes.index', 'can' => 'recipe.view'],
                    ['label' => 'Master Menu', 'route' => 'filament.menu.resources.master-menu.index', 'can' => 'recipe.view'],
                    ['label' => 'Pencocokan Menu', 'route' => 'filament.menu.pages.pencocokan-menu', 'can' => 'recipe.view'],
                    ['label' => 'Pekerjaan Menu', 'route' => 'filament.menu.pages.pekerjaan-menu', 'can' => 'recipe.view'],
                    ['label' => 'Impor Resep MMR', 'route' => 'filament.menu.pages.impor-resep-mmr', 'can' => 'recipe.manage'],
                ],
                'HPP & OHC' => [
                    ['label' => 'Konversi Satuan', 'route' => 'filament.menu.resources.inventory-unit-conversions.index', 'can' => 'recipe.view'],
                    ['label' => 'Bahan Belum Cocok', 'route' => 'filament.menu.resources.recipe-mismatches.index', 'can' => 'recipe.view'],
                    ['label' => 'Perbandingan HPP', 'route' => 'filament.menu.pages.hpp-comparison-report', 'can' => 'ledger.view'],
                    ['label' => 'Menu Tidak Diproduksi', 'route' => 'filament.menu.pages.menu-tidak-diproduksi', 'can' => 'recipe.view'],
                ],
            ],
            'sales' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'salesapp.dashboard', 'icon' => 'heroicon-o-home'],
                ],
                'Penjualan' => [
                    ['label' => 'Barang Sisa', 'route' => 'salesapp.leftovers.index', 'match' => 'salesapp.leftovers.*', 'icon' => 'heroicon-o-archive-box'],
                ],
                'Laporan' => [
                    ['label' => 'Laporan Sales Final & Retur', 'route' => 'salesapp.reports.final-retur', 'match' => ['salesapp.reports.final-retur', 'salesapp.reports'], 'icon' => 'heroicon-o-document-chart-bar'],
                    ['label' => 'Laporan Waste', 'route' => 'salesapp.reports.waste', 'match' => 'salesapp.reports.waste*', 'icon' => 'heroicon-o-trash'],
                    ['label' => 'Laporan Penjualan', 'route' => 'salesapp.reports.sales', 'match' => 'salesapp.reports.sales*', 'icon' => 'heroicon-o-chart-bar'],
                    ['label' => 'Laporan Best Seller', 'route' => 'salesapp.reports.best-seller', 'match' => 'salesapp.reports.best-seller*', 'icon' => 'heroicon-o-trophy'],
                ],
            ],
            'marketing' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard', 'route' => 'marketingapp.dashboard', 'icon' => 'heroicon-o-home'],
                ],
                'Katalog' => [
                    ['label' => 'Katalog Foto Menu', 'route' => 'marketingapp.catalog.index', 'match' => 'marketingapp.catalog.*', 'icon' => 'heroicon-o-photo'],
                    ['label' => 'Pratinjau Website', 'route' => 'marketingapp.website.preview', 'icon' => 'heroicon-o-eye'],
                ],
            ],
            'production' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard Produksi', 'route' => 'productionapp.dashboard', 'match' => 'productionapp.*', 'icon' => 'heroicon-o-fire'],
                ],
            ],
            'delivery' => [
                'Ringkasan' => [
                    ['label' => 'Dashboard Pengiriman', 'route' => 'deliveryapp.dashboard', 'match' => 'deliveryapp.*', 'icon' => 'heroicon-o-truck'],
                ],
            ],
        ];
    }

    /**
     * Tab aplikasi untuk pengguna ini, dengan url & status aktif.
     *
     * @return list<array{key: string, label: string, icon: string, url: string, active: bool}>
     */
    public static function tabs(?User $user, ?string $currentApp = null): array
    {
        if (! $user) {
            return [];
        }

        $current = $currentApp ?? self::currentApp();
        $tabs = [];

        foreach (self::apps() as $key => $app) {
            if (! in_array($key, $user->accessibleAppKeys(), true) || ! Route::has($app['dashboard'])) {
                continue;
            }

            $tabs[] = ['key' => $key, 'label' => $app['label'], 'icon' => $app['icon'], 'url' => route($app['dashboard']), 'active' => $key === $current];
        }

        return $tabs;
    }

    /**
     * Sidebar satu aplikasi untuk pengguna ini: seksi yang tidak kosong saja.
     *
     * @return list<array{label: string, items: list<array{label: string, url: string, active: bool, icon: ?string}>}>
     */
    public static function sidebar(string $app, ?User $user): array
    {
        if (! $user || ! isset(self::apps()[$app]) || ! $user->hasAnyRole(self::apps()[$app]['roles'])) {
            return [];
        }

        $sections = [];

        foreach (self::menus()[$app] ?? [] as $label => $items) {
            $visible = [];

            foreach ($items as $item) {
                if (! Route::has($item['route']) || ! self::allowed($user, $item)) {
                    continue;
                }

                $visible[] = ['label' => $item['label'], 'url' => route($item['route']), 'active' => self::isActive($item), 'icon' => $item['icon'] ?? null];
            }

            if ($visible !== []) {
                $sections[] = ['label' => $label, 'items' => $visible];
            }
        }

        return $sections;
    }

    /** Aplikasi yang sedang dibuka, ditebak dari path. */
    public static function currentApp(): ?string
    {
        foreach (self::apps() as $key => $app) {
            if (request()->is($app['pattern'])) {
                return $key;
            }
        }

        return null;
    }

    public static function appLabel(?string $app): string
    {
        return self::apps()[$app]['label'] ?? '3S ONE';
    }

    /** Beranda pengguna: dashboard peran utamanya. */
    public static function dashboardUrl(User $user): string
    {
        $route = $user->preferredDashboardRouteName();

        return $route && Route::has($route) ? route($route) : url('/dashboard');
    }

    /** @param  array{roles?: list<string>, can?: string}  $item */
    protected static function allowed(User $user, array $item): bool
    {
        if (isset($item['roles']) && ! $user->hasAnyRole($item['roles'])) {
            return false;
        }

        // 'can' boleh satu izin atau daftar izin (cukup salah satu).
        if (isset($item['can']) && ! $user->canAny((array) $item['can'])) {
            return false;
        }

        return true;
    }

    /** @param  array{route: string, match?: string|list<string>}  $item */
    protected static function isActive(array $item): bool
    {
        return request()->routeIs(...(array) ($item['match'] ?? $item['route']));
    }
}
