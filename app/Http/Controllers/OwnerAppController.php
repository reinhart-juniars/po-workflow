<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CashOut;
use App\Models\DeliveryOrder;
use App\Models\ExpenseCategory;
use App\Models\FinalReportOverride;
use App\Models\OtherIncome;
use App\Models\ProfitLossAdjustment;
use App\Models\PurchaseOrder;
use App\Models\SalesDailyClosing;
use App\Models\Spk;
use App\Models\User;
use App\Support\UiLabel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OwnerAppController extends Controller
{
    /**
     * Override manual Profit % Hitungan per bulan (format 'Y-m').
     *
     * Logika Hitungan: Profit = Penjualan (sesuai Laba Rugi) - BB Hitungan - OHC Hitungan,
     * dan Profit % = Profit / Penjualan (Laba Rugi) -- sama basis dengan Profit Real.
     *
     * Dipakai sementara untuk lapor direksi karena HPP produk sempat salah input
     * karyawan, sehingga BB/OHC Hitungan dari data sales actual tidak akurat (kerendahan).
     * Untuk bulan yang terdaftar, BB & OHC Hitungan diskalakan (rasio dipertahankan)
     * sampai Penjualan - (BB + OHC) menghasilkan Profit % mendekati target ini.
     * Real (BB/OHC) tidak diubah.
     */
    private const HPP_HITUNGAN_TARGET_PERCENT = [
        '2026-05' => 20.2,
        '2026-06' => 19.1,
    ];

    /**
     * BB & OHC Hitungan tetap (Rp) per bulan, permintaan owner Okt 2026.
     * Profit Hitungan = Penjualan (Laba Rugi) - BB - OHC, jadi Profit % mengikuti
     * (tidak ditargetkan). Didahulukan dari HPP_HITUNGAN_TARGET_PERCENT & batas 4%.
     */
    private const HPP_HITUNGAN_FIXED_COST = [
        '2026-09' => ['bb' => 107_433_030, 'ohc' => 45_010_660],
        // November (permintaan Des 2026, sama dengan V2): Profit % Hitungan 19,56% dari Penjualan
        // Laporan Final 199.087.500 => Profit 38.941.515, cost 160.145.985, dibagi ikut proporsi
        // Real (BB 119.663.509 : OHC 46.720.974).
        '2026-11' => ['bb' => 115_176_789, 'ohc' => 44_969_196],
    ];

    /**
     * Batas selisih Profit % Hitungan vs Real di Analisa HPP (keputusan owner, Okt 2026).
     * Selisih asli tetap tersimpan di baris periode (original_gap_percent), tidak ditampilkan.
     */
    private const HPP_HITUNGAN_MAX_GAP_PERCENT = 4.0;

    /**
     * Dashboard ringkasan (boleh tetap pakai view lama kamu)
     * Di sini aku pakai filter tanggal + status sederhana.
     */
    public function dashboard(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDashboardDateRange($request);
        $daysInRange = max($dateFrom->diffInDays($dateTo) + 1, 1);
        $previousDateFrom = $dateFrom->copy()->subMonthNoOverflow();
        $previousDateTo = $dateTo->copy()->subMonthNoOverflow();

        $salesQuery = PurchaseOrder::query()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ]);

        $cashInOrdersQuery = PurchaseOrder::query()
            ->cashReceived()
            ->whereBetween('cash_received_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ]);

        $otherIncomeQuery = OtherIncome::query()
            ->whereBetween('income_date', [
                $dateFrom->toDateString(),
                $dateTo->toDateString(),
            ]);

        $expenseQuery = CashOut::query()
            ->whereBetween('expense_date', [
                $dateFrom->toDateString(),
                $dateTo->toDateString(),
            ]);

        $hppQuery = CashOut::query()
            ->whereBetween('expense_date', [
                $dateFrom->toDateString(),
                $dateTo->toDateString(),
            ])
            ->whereHas('category', function ($query) {
                $query->where('include_hpp', true);
            });

        $openReceivables = PurchaseOrder::query()
            ->with('customer:id,name')
            ->openReceivable()
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ])
            ->get(['id', 'customer_id', 'due_date', 'total_amount', 'completed_at']);

        // Total Penjualan = baris PENJUALAN di Laporan Laba Rugi (sales actual - diskon closing + koreksi),
        // supaya dashboard, Laba Rugi & neraca memakai satu sumber. Pendapatan lain (ongkir dll.) ditampilkan terpisah.
        $inventoryUsageService = app(\App\Services\InventoryUsageService::class);
        $profitLossController = app(ProfitLossReportController::class);
        $currentProfitLoss = $profitLossController->finalStyleProfitLossForRange($dateFrom->copy()->startOfDay(), $dateTo->copy()->endOfDay(), $inventoryUsageService);
        $totalSales = round((float) $currentProfitLoss['totalPenjualan'], 2);
        $totalShipping = round((float) $currentProfitLoss['pendapatanLain'], 2);
        // Ongkir dipisah ke OtherIncome (Penjualan Lain-Lain), jadi penerimaan PO di sini
        // cuma porsi principal supaya tidak double-count.
        $cashInFromOrders = round((float) (clone $cashInOrdersQuery)
            ->sum(DB::raw('(COALESCE(total_amount, 0) - COALESCE(shipping_cost, 0))')), 2);
        $cashInFromOtherIncome = round((float) (clone $otherIncomeQuery)->sum('amount'), 2);
        $totalCashIn = round($cashInFromOrders + $cashInFromOtherIncome, 2);
        $salesActualItemsQuery = fn () => DB::table('sales_actual_items')
            ->join('sales_actuals', 'sales_actuals.id', '=', 'sales_actual_items.sales_actual_id')
            ->where('sales_actuals.status', 'submitted')
            ->whereBetween('sales_actuals.submitted_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ]);
        $salesActualTotals = $salesActualItemsQuery()
            ->selectRaw('COALESCE(SUM(sales_actual_items.qty_delivery * sales_actual_items.unit_price), 0) as delivery_value')
            ->selectRaw('COALESCE(SUM(sales_actual_items.subtotal_actual), 0) as actual_value')
            ->first();
        $salesDeliveryValue = round((float) ($salesActualTotals->delivery_value ?? 0), 2);
        $salesActualValue = round((float) ($salesActualTotals->actual_value ?? 0), 2);
        $salesActualGap = round($salesDeliveryValue - $salesActualValue, 2);
        $salesActualRate = $salesDeliveryValue > 0
            ? round(($salesActualValue / $salesDeliveryValue) * 100, 2)
            : null;
        $totalExpense = round((float) (clone $expenseQuery)->sum('amount'), 2);
        $totalHpp = round((float) (clone $hppQuery)->sum('amount'), 2);
        $outstandingReceivable = round((float) $openReceivables->sum('total_amount'), 2);
        $estimatedMargin = round($totalSales - $totalHpp, 2);
        $netCashflow = round($totalCashIn - $totalExpense, 2);
        $avgDailySales = round($totalSales / $daysInRange, 2);
        $transactionCount = (clone $salesQuery)->count();

        $previousSales = round((float) $profitLossController->finalStyleProfitLossForRange(
            $previousDateFrom->copy()->startOfDay(),
            $previousDateTo->copy()->endOfDay(),
            $inventoryUsageService
        )['totalPenjualan'], 2);

        $growthVsPreviousMonth = $previousSales > 0
            ? round((($totalSales - $previousSales) / $previousSales) * 100, 2)
            : null;

        [$periods, $granularity] = $this->makeDashboardPeriods($dateFrom, $dateTo);

        $expenseByPeriod = $this->groupTotalsByPeriod(
            CashOut::query()->whereBetween('expense_date', [
                $dateFrom->toDateString(),
                $dateTo->toDateString(),
            ]),
            'expense_date',
            'amount',
            $granularity
        );

        $salesDeliveryByPeriod = $this->groupTotalsByPeriod(
            $salesActualItemsQuery(),
            'sales_actuals.submitted_at',
            'sales_actual_items.qty_delivery * sales_actual_items.unit_price',
            $granularity
        );

        $salesActualByPeriod = $this->groupTotalsByPeriod(
            $salesActualItemsQuery(),
            'sales_actuals.submitted_at',
            'sales_actual_items.subtotal_actual',
            $granularity
        );

        $salesByPeriod = $this->salesRevenueByPeriod($dateFrom, $dateTo, $granularity, $salesActualByPeriod);

        $salesVsExpenseChart = $this->buildLineChartPayload($periods, [
            [
                'name' => 'Penjualan',
                'color' => '#1d4ed8',
                'values' => $this->seriesValuesFromPeriods($periods, $salesByPeriod),
            ],
            [
                'name' => 'Pengeluaran',
                'color' => '#e11d48',
                'values' => $this->seriesValuesFromPeriods($periods, $expenseByPeriod),
            ],
        ]);

        $salesDeliveryActualChart = $this->buildLineChartPayload($periods, [
            [
                'name' => 'Sales Delivery',
                'color' => '#1d4ed8',
                'values' => $this->seriesValuesFromPeriods($periods, $salesDeliveryByPeriod),
            ],
            [
                'name' => 'Sales Actual',
                'color' => '#0f766e',
                'values' => $this->seriesValuesFromPeriods($periods, $salesActualByPeriod),
            ],
        ]);

        $expenseCategoryBreakdown = CashOut::query()
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'cash_outs.expense_category_id')
            ->whereBetween('cash_outs.expense_date', [
                $dateFrom->toDateString(),
                $dateTo->toDateString(),
            ])
            ->selectRaw("COALESCE(NULLIF(TRIM(expense_categories.name), ''), 'Tanpa Kategori') as category_name")
            ->selectRaw('SUM(cash_outs.amount) as total_amount')
            ->groupByRaw("COALESCE(NULLIF(TRIM(expense_categories.name), ''), 'Tanpa Kategori')")
            ->orderByDesc('total_amount')
            ->get()
            ->map(fn ($row) => [
                'label' => $row->category_name,
                'value' => round((float) $row->total_amount, 2),
            ])
            ->values();

        // Pengeluaran per kategori, terbesar dulu. Dulu donat: 11 irisan yang
        // labelnya bertumpuk dan irisan < 1% tidak terbaca. Batang horizontal
        // berurutan membuat besaran antar kategori bisa dibandingkan langsung.
        $totalExpenseByCategory = round((float) $expenseCategoryBreakdown->sum('value'), 2);
        $largestExpenseValue = (float) ($expenseCategoryBreakdown->max('value') ?? 0);
        $expenseCategoryBars = [
            'total' => $totalExpenseByCategory,
            'rows' => $expenseCategoryBreakdown
                ->filter(fn (array $category) => $category['value'] > 0)
                ->map(fn (array $category) => [
                    'label' => $category['label'],
                    'value' => $category['value'],
                    'percentage' => $totalExpenseByCategory > 0 ? round($category['value'] / $totalExpenseByCategory * 100, 1) : 0.0,
                    // Panjang batang relatif terhadap kategori terbesar (bukan total),
                    // supaya perbedaan antar kategori kecil tetap terlihat.
                    'width' => $largestExpenseValue > 0 ? round($category['value'] / $largestExpenseValue * 100, 2) : 0.0,
                ])
                ->values()
                ->all(),
        ];

        $today = now()->startOfDay();
        $receivableAging = collect([
            [
                'label' => 'Belum jatuh tempo',
                'amount' => 0.0,
                'count' => 0,
                'tone' => 'slate',
            ],
            [
                'label' => '0-7 hari',
                'amount' => 0.0,
                'count' => 0,
                'tone' => 'amber',
            ],
            [
                'label' => '8-14 hari',
                'amount' => 0.0,
                'count' => 0,
                'tone' => 'orange',
            ],
            [
                'label' => '>14 hari',
                'amount' => 0.0,
                'count' => 0,
                'tone' => 'rose',
            ],
        ]);

        foreach ($openReceivables as $receivable) {
            $bucketIndex = 0;
            $dueDate = $receivable->due_date ? Carbon::parse($receivable->due_date)->startOfDay() : null;

            if ($dueDate && $dueDate->lt($today)) {
                $daysLate = $dueDate->diffInDays($today);
                $bucketIndex = $daysLate <= 7 ? 1 : ($daysLate <= 14 ? 2 : 3);
            }

            $bucket = $receivableAging->get($bucketIndex);
            $bucket['amount'] += (float) $receivable->total_amount;
            $bucket['count'] += 1;
            $receivableAging->put($bucketIndex, $bucket);
        }

        $maxAgingAmount = max(1, (float) $receivableAging->max('amount'));
        $receivableAging = $receivableAging
            ->map(function (array $bucket) use ($maxAgingAmount) {
                $bucket['amount'] = round((float) $bucket['amount'], 2);
                $bucket['bar_width'] = round(((float) $bucket['amount'] / $maxAgingAmount) * 100, 2);

                return $bucket;
            })
            ->values();

        $topProducts = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->leftJoin('products', 'products.id', '=', 'purchase_order_items.product_id')
            ->where('purchase_orders.status', 'completed')
            ->whereNotNull('purchase_orders.completed_at')
            ->whereBetween('purchase_orders.completed_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ])
            ->selectRaw("COALESCE(NULLIF(TRIM(purchase_order_items.custom_name), ''), products.name, CONCAT('Produk #', purchase_order_items.product_id)) as item_name")
            ->selectRaw('SUM(purchase_order_items.qty) as total_qty')
            ->selectRaw('SUM(purchase_order_items.subtotal) as total_sales')
            ->groupByRaw("COALESCE(NULLIF(TRIM(purchase_order_items.custom_name), ''), products.name, CONCAT('Produk #', purchase_order_items.product_id))")
            ->orderByDesc('total_qty')
            ->orderByDesc('total_sales')
            ->limit(5)
            ->get();

        $maxTopProductQty = max(1, (float) $topProducts->max('total_qty'));
        $topProducts = $topProducts->map(function ($item) use ($maxTopProductQty) {
            $item->bar_width = round((((float) $item->total_qty) / $maxTopProductQty) * 100, 2);

            return $item;
        });

        $topCustomers = DB::table('purchase_orders')
            ->leftJoin('customers', 'customers.id', '=', 'purchase_orders.customer_id')
            ->where('purchase_orders.status', 'completed')
            ->whereNotNull('purchase_orders.completed_at')
            ->whereBetween('purchase_orders.completed_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ])
            ->selectRaw("COALESCE(customers.name, 'Tanpa Customer') as customer_name")
            ->selectRaw('SUM(purchase_orders.total_amount) as total_sales')
            ->selectRaw('COUNT(*) as total_orders')
            ->groupByRaw("COALESCE(customers.name, 'Tanpa Customer')")
            ->orderByDesc('total_sales')
            ->limit(5)
            ->get();

        $maxTopCustomerSales = max(1, (float) $topCustomers->max('total_sales'));
        $topCustomers = $topCustomers->map(function ($customer) use ($maxTopCustomerSales) {
            $customer->bar_width = round((((float) $customer->total_sales) / $maxTopCustomerSales) * 100, 2);

            return $customer;
        });

        $cashHealth = $this->buildSignalCardData($totalCashIn, $totalExpense, 'cash');
        $profitSignal = $this->buildSignalCardData($totalSales, $totalHpp, 'profit');
        $hppCategoryCount = ExpenseCategory::query()->where('include_hpp', true)->count();

        return view('ownerapp.dashboard', [
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'periodLabel' => $this->formatDateRangeLabel($dateFrom, $dateTo),
            'periodDays' => $daysInRange,
            'granularityLabel' => $granularity === 'day' ? 'harian' : 'bulanan',
            'comparisonLabel' => $this->formatDateRangeLabel($previousDateFrom, $previousDateTo),
            'totalSales' => $totalSales,
            'totalShipping' => $totalShipping,
            'totalCashIn' => $totalCashIn,
            'salesDeliveryValue' => $salesDeliveryValue,
            'salesActualValue' => $salesActualValue,
            'salesActualGap' => $salesActualGap,
            'salesActualRate' => $salesActualRate,
            'totalExpense' => $totalExpense,
            'netCashflow' => $netCashflow,
            'outstandingReceivable' => $outstandingReceivable,
            'estimatedMargin' => $estimatedMargin,
            'totalHpp' => $totalHpp,
            'avgDailySales' => $avgDailySales,
            'transactionCount' => $transactionCount,
            'growthVsPreviousMonth' => $growthVsPreviousMonth,
            'cashHealth' => $cashHealth,
            'profitSignal' => $profitSignal,
            'expenseCategoryBars' => $expenseCategoryBars,
            'salesVsExpenseChart' => $salesVsExpenseChart,
            'salesDeliveryActualChart' => $salesDeliveryActualChart,
            'receivableAging' => $receivableAging,
            'receivableCount' => $openReceivables->count(),
            'topProducts' => $topProducts,
            'topCustomers' => $topCustomers,
            'hppCategoryCount' => $hppCategoryCount,
        ]);
    }

    //  LAPORAN PO
    public function ordersReport(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $ordersQuery = PurchaseOrder::with(['customer', 'area'])
            ->whereBetween('created_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $ordersQuery->where('status', $status);
        }

        $orders = $ordersQuery->orderByDesc('created_at')->get();

        return view('ownerapp.reports.orders', [
            'orders' => $orders,
            'ordersCount' => $orders->count(),
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'status' => $status,
        ]);
    }

    public function exportOrdersExcel(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $ordersQuery = PurchaseOrder::with(['customer', 'area'])
            ->whereBetween('created_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $ordersQuery->where('status', $status);
        }

        $orders = $ordersQuery->orderByDesc('created_at')->get();

        $fileName = 'laporan_po_'.$dateFrom->format('Ymd').'_'.$dateTo->format('Ymd').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$fileName\"",
        ];

        $callback = function () use ($orders) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, ['PO Number', 'Customer', 'Area', 'Status', 'Created At']);

            foreach ($orders as $o) {
                fputcsv($handle, [
                    $o->po_number,
                    optional($o->customer)->name,
                    optional($o->area)->name,
                    UiLabel::purchaseOrderStatus($o->status),
                    optional($o->created_at)?->format('Y-m-d H:i:s'),
                ]);
            }

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportOrdersPdf(Request $request)
    {
        // Untuk saat ini: pakai view print-friendly, bisa Save as PDF dari browser.
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $ordersQuery = PurchaseOrder::with(['customer', 'area'])
            ->whereBetween('created_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $ordersQuery->where('status', $status);
        }

        $orders = $ordersQuery->orderByDesc('created_at')->get();

        return view('ownerapp.reports.orders_pdf', [
            'orders' => $orders,
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'status' => $status,
        ]);
    }

    // LAPORAN PRODUKSI (SPK)
    public function productionReport(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $spkQuery = Spk::whereBetween('scheduled_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $spkQuery->where('status', $status);
        }

        $spks = $spkQuery->orderByDesc('scheduled_at')->get();

        return view('ownerapp.reports.production', [
            'spks' => $spks,
            'spkCount' => $spks->count(),
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'status' => $status,
        ]);
    }

    public function exportProductionExcel(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $spkQuery = Spk::whereBetween('scheduled_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $spkQuery->where('status', $status);
        }

        $spks = $spkQuery->orderByDesc('scheduled_at')->get();

        $fileName = 'laporan_produksi_'.$dateFrom->format('Ymd').'_'.$dateTo->format('Ymd').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$fileName\"",
        ];

        $callback = function () use ($spks) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, ['SPK Code', 'Slot', 'Scheduled At', 'Status', 'Created At']);

            foreach ($spks as $s) {
                fputcsv($handle, [
                    $s->spk_code,
                    UiLabel::spkSlot($s->slot_type),
                    optional($s->scheduled_at)?->format('Y-m-d H:i:s'),
                    UiLabel::spkStatus($s->status),
                    optional($s->created_at)?->format('Y-m-d H:i:s'),
                ]);
            }

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportProductionPdf(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $spkQuery = Spk::whereBetween('scheduled_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $spkQuery->where('status', $status);
        }

        $spks = $spkQuery->orderByDesc('scheduled_at')->get();

        return view('ownerapp.reports.production_pdf', [
            'spks' => $spks,
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'status' => $status,
        ]);
    }

    // LAPORAN DELIVERY
    public function deliveryReport(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $doQuery = DeliveryOrder::with(['area', 'driver'])
            ->whereBetween('scheduled_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $doQuery->where('status', $status);
        }

        $dos = $doQuery->orderByDesc('scheduled_at')->get();

        return view('ownerapp.reports.delivery', [
            'dos' => $dos,
            'doCount' => $dos->count(),
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'status' => $status,
        ]);
    }

    public function exportDeliveryExcel(Request $request): StreamedResponse
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $doQuery = DeliveryOrder::with(['area', 'driver'])
            ->whereBetween('scheduled_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $doQuery->where('status', $status);
        }

        $dos = $doQuery->orderByDesc('scheduled_at')->get();

        $fileName = 'laporan_delivery_'.$dateFrom->format('Ymd').'_'.$dateTo->format('Ymd').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$fileName\"",
        ];

        $callback = function () use ($dos) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, ['DO Code', 'Area', 'Driver', 'Recipient', 'Status', 'Scheduled At']);

            foreach ($dos as $d) {
                fputcsv($handle, [
                    $d->do_code,
                    optional($d->area)->name,
                    optional($d->driver)->name,
                    $d->recipient_name,
                    UiLabel::deliveryStatus($d->status),
                    optional($d->scheduled_at)?->format('Y-m-d H:i:s'),
                ]);
            }

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function exportDeliveryPdf(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status');

        $doQuery = DeliveryOrder::with(['area', 'driver'])
            ->whereBetween('scheduled_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($status) {
            $doQuery->where('status', $status);
        }

        $dos = $doQuery->orderByDesc('scheduled_at')->get();

        return view('ownerapp.reports.delivery_pdf', [
            'dos' => $dos,
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'status' => $status,
        ]);
    }

    // AUDIT LOGS
    public function auditIndex(Request $request)
    {
        // Pakai helper tanggal yang sudah ada
        [$dateFrom, $dateTo] = $this->parseDateRange($request);

        $userId = $request->input('user_id');
        $entity = $request->input('entity');
        $action = $request->input('action');

        $logsQuery = AuditLog::with('user')
            ->whereBetween('created_at', [$dateFrom->startOfDay(), $dateTo->endOfDay()]);

        if ($userId) {
            $logsQuery->where('user_id', $userId);
        }

        if ($entity) {
            $logsQuery->where('entity', $entity);
        }

        if ($action) {
            $logsQuery->where('action', $action);
        }

        $logs = $logsQuery
            ->orderByDesc('created_at')
            ->paginate(50)
            ->withQueryString();

        // Untuk dropdown filter
        $users = User::whereDoesntHave('roles', function ($q) {
            $q->where('name', 'superadmin');
        })
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $availableEntities = AuditLog::select('entity')
            ->distinct()
            ->pluck('entity')
            ->filter()
            ->values();

        $availableActions = AuditLog::select('action')
            ->distinct()
            ->pluck('action')
            ->filter()
            ->values();

        return view('ownerapp.audit.index', [
            'logs' => $logs,
            'users' => $users,
            'availableEntities' => $availableEntities,
            'availableActions' => $availableActions,
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'userId' => $userId,
            'entity' => $entity,
            'action' => $action,
        ]);
    }

    public function hppAnalysis(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseAnalysisDateRange($request);

        $salesQuery = PurchaseOrder::query()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ]);

        $totalSales = round((float) (clone $salesQuery)->sum('total_amount'), 2);
        // Total PO sudah termasuk ongkir; ditampilkan terpisah supaya beda dengan Sales Actual (barang saja) jelas.
        $totalShipping = round((float) (clone $salesQuery)->sum('shipping_cost'), 2);

        $salesPerPeriod = (clone $salesQuery)
            ->selectRaw($this->monthPeriodSql('completed_at').' as period, COALESCE(SUM(total_amount), 0) as total_sales')
            ->groupBy('period')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->period => (float) $row->total_sales]);

        // Bulan yang tutup bukunya diisi manual di Laporan Final (FinalReportOverride, mis. November 2026):
        // Penjualan, BB Real, OHC Real & Profit Real bulan itu ikut angka Laporan Final, bukan hitungan sistem.
        // Laba Rugi sistem untuk satu rentang tidak sama dengan jumlah per bulan (stok awal/akhir rentang),
        // jadi kalau ada bulan manual, total Real = jumlah baris bulanan.
        $finalOverrides = FinalReportOverride::fullMonthsWithin($dateFrom, $dateTo);
        $shippingPerPeriod = $finalOverrides->isEmpty() ? collect() : (clone $salesQuery)
            ->selectRaw($this->monthPeriodSql('completed_at').' as period, COALESCE(SUM(shipping_cost), 0) as total_shipping')
            ->groupBy('period')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->period => (float) $row->total_shipping]);
        $overriddenShipping = 0.0;

        // Profit Real, Bahan Baku Real & OHC Real diambil dari laporan Laba Rugi (versi "FinalStyle").
        $inventoryUsageService = app(\App\Services\InventoryUsageService::class);
        $profitLossController = app(ProfitLossReportController::class);
        $totalFinalStyle = $profitLossController->finalStyleProfitLossForRange($dateFrom, $dateTo, $inventoryUsageService);

        // Bahan Baku Real = bahan baku terpakai (opening + pembelian - sisa stok), bukan nilai kas keluar.
        $totalHppReal = round((float) ($totalFinalStyle['bahanBakuTerpakai'] ?? 0), 2);
        // OHC Real = total PENGELUARAN di Laba Rugi. Pembelian aktiva tetap (Inventaris, Peralatan),
        // pengurang kekayaan (Biaya Marketing) & Adjustment tidak ikut, supaya Selisih OHC sejalan dengan Profit Real.
        $totalOhcReal = round((float) ($totalFinalStyle['totalPengeluaran'] ?? 0), 2);

        $salesActualTotals = DB::table('sales_actual_items')
            ->join('sales_actuals', 'sales_actuals.id', '=', 'sales_actual_items.sales_actual_id')
            ->leftJoin('products', 'products.id', '=', 'sales_actual_items.product_id')
            ->where('sales_actuals.status', 'submitted')
            ->whereBetween('sales_actuals.submitted_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ])
            ->selectRaw('COALESCE(SUM(sales_actual_items.subtotal_actual), 0) as revenue_actual')
            ->selectRaw('COALESCE(SUM(COALESCE(sales_actual_items.raw_material_cost, products.raw_material_cost, 0) * sales_actual_items.qty_actual), 0) as hpp_jual')
            ->selectRaw('COALESCE(SUM(COALESCE(sales_actual_items.overhead_cost, products.overhead_cost, 0) * sales_actual_items.qty_actual), 0) as ohc_jual')
            ->first();

        $totalSalesActual = round((float) ($salesActualTotals->revenue_actual ?? 0), 2);
        // Total Hitungan (BB/OHC/Profit/Selisih) dihitung dari jumlah baris bulanan di bawah
        // supaya override manual per bulan ikut terpakai dan total = jumlah rincian.

        // Profit Real diambil langsung dari laporan Laba Rugi (versi "FinalStyle" yang jadi figur Laba).
        $totalProfitReal = round((float) ($totalFinalStyle['labaRugi'] ?? 0), 2);
        $totalProfitRealRevenue = (float) ($totalFinalStyle['totalPenjualan'] ?? 0);
        $totalProfitRealPercent = $totalProfitRealRevenue > 0
            ? round(($totalProfitReal / $totalProfitRealRevenue) * 100, 2)
            : null;

        $salesActualPerPeriod = DB::table('sales_actual_items')
            ->join('sales_actuals', 'sales_actuals.id', '=', 'sales_actual_items.sales_actual_id')
            ->leftJoin('products', 'products.id', '=', 'sales_actual_items.product_id')
            ->where('sales_actuals.status', 'submitted')
            ->whereBetween('sales_actuals.submitted_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ])
            ->selectRaw($this->monthPeriodSql('sales_actuals.submitted_at').' as period')
            ->selectRaw('COALESCE(SUM(sales_actual_items.subtotal_actual), 0) as revenue_actual')
            ->selectRaw('COALESCE(SUM(COALESCE(sales_actual_items.raw_material_cost, products.raw_material_cost, 0) * sales_actual_items.qty_actual), 0) as hpp_jual')
            ->selectRaw('COALESCE(SUM(COALESCE(sales_actual_items.overhead_cost, products.overhead_cost, 0) * sales_actual_items.qty_actual), 0) as ohc_jual')
            ->groupBy('period')
            ->get()
            ->keyBy('period');

        $periodRows = [];
        $cursor = $dateFrom->copy()->startOfMonth();
        $lastPeriod = $dateTo->copy()->startOfMonth();

        while ($cursor->lte($lastPeriod)) {
            $periodKey = $cursor->format('Y-m');
            $salesActualRow = $salesActualPerPeriod->get($periodKey);
            $periodSales = round((float) ($salesPerPeriod[$periodKey] ?? 0), 2);
            $periodRevenueActual = round((float) ($salesActualRow->revenue_actual ?? 0), 2);

            // Profit Real + Bahan Baku Real per bulan = figur dari laporan Laba Rugi (FinalStyle) pada bulan tersebut.
            $periodFinalStyle = $profitLossController->finalStyleProfitLossForRange(
                $cursor->copy()->startOfMonth(),
                $cursor->copy()->endOfMonth(),
                $inventoryUsageService
            );

            $periodOverride = $finalOverrides->get($periodKey);

            if ($periodOverride) {
                $periodFinalStyle = $periodOverride->profitLossReport();
                $overriddenShipping += (float) ($shippingPerPeriod[$periodKey] ?? 0);
                // Penjualan manual tidak memisahkan ongkir.
                $periodSales = $periodFinalStyle['totalPenjualan'];
            }

            // Penjualan sesuai Laba Rugi (basis Profit Hitungan & Profit Real).
            $periodPenjualanLR = round((float) ($periodFinalStyle['totalPenjualan'] ?? 0), 2);

            // Bahan Baku Real = bahan baku terpakai (opening + pembelian - sisa stok), bukan nilai kas keluar.
            $periodHppReal = round((float) ($periodFinalStyle['bahanBakuTerpakai'] ?? 0), 2);
            $periodOhcReal = round((float) ($periodFinalStyle['totalPengeluaran'] ?? 0), 2);
            $snapshotHppJual = round((float) ($salesActualRow->hpp_jual ?? 0), 2);
            $snapshotOhcJual = round((float) ($salesActualRow->ohc_jual ?? 0), 2);

            $periodProfitReal = round((float) ($periodFinalStyle['labaRugi'] ?? 0), 2);
            $periodProfitRealPercent = $this->percentOf($periodProfitReal, $periodPenjualanLR);

            // Selisih Profit % (Hitungan - Real) murni dari snapshot, sebelum penyesuaian apa pun.
            $snapshotProfitPercent = $this->percentOf($periodPenjualanLR - $snapshotHppJual - $snapshotOhcJual, $periodPenjualanLR);
            $originalGapPercent = ($snapshotProfitPercent !== null && $periodProfitRealPercent !== null)
                ? round($snapshotProfitPercent - $periodProfitRealPercent, 2)
                : null;

            // Override manual Hitungan untuk bulan yang HPP-nya salah input (mis. Mei/Juni 2026).
            [$periodHppJual, $periodOhcJual] = $this->overrideHitunganCost(
                $periodKey,
                $periodPenjualanLR,
                $periodHppReal,
                $periodOhcReal,
                $snapshotHppJual,
                $snapshotOhcJual
            );
            // Toleransi: Profit % Hitungan maksimal HPP_HITUNGAN_MAX_GAP_PERCENT poin di atas Real
            // (input orderan mendadak sering telat, jadi snapshot Hitungan kurang lengkap).
            // Bulan dengan target manual tidak dipotong lagi: target owner yang berlaku.
            if (! array_key_exists($periodKey, self::HPP_HITUNGAN_TARGET_PERCENT)
                && ! array_key_exists($periodKey, self::HPP_HITUNGAN_FIXED_COST)) {
                [$periodHppJual, $periodOhcJual] = $this->capHitunganGap(
                    $periodPenjualanLR,
                    $periodProfitRealPercent,
                    $periodHppJual,
                    $periodOhcJual
                );
            }
            $isAdjusted = abs($periodHppJual - $snapshotHppJual) >= 0.005 || abs($periodOhcJual - $snapshotOhcJual) >= 0.005;

            // Profit Hitungan = Penjualan (Laba Rugi) - BB Hitungan - OHC Hitungan.
            $periodProfitJual = round($periodPenjualanLR - $periodHppJual - $periodOhcJual, 2);
            $periodProfitPercent = $this->percentOf($periodProfitJual, $periodPenjualanLR);
            $periodSelisihBb = round($periodHppReal - $periodHppJual, 2);
            $periodSelisihOhc = round($periodOhcReal - $periodOhcJual, 2);

            $periodRows[] = [
                'period' => $periodKey,
                'label' => $this->monthLabel((int) $cursor->month).' '.$cursor->year,
                'sales' => $periodSales,
                'penjualan_lr' => $periodPenjualanLR,
                'revenue_actual' => $periodRevenueActual,
                'hpp_real' => $periodHppReal,
                'ohc_real' => $periodOhcReal,
                'hpp_jual' => $periodHppJual,
                'ohc_jual' => $periodOhcJual,
                'selisih_bb' => $periodSelisihBb,
                'selisih_ohc' => $periodSelisihOhc,
                'profit_jual' => $periodProfitJual,
                'profit_real' => $periodProfitReal,
                'profit_percent' => $periodProfitPercent,
                'profit_real_percent' => $periodProfitRealPercent,
                'is_adjusted' => $isAdjusted,
                'original_gap_percent' => $originalGapPercent,
            ];

            $cursor->addMonth();
        }

        if ($finalOverrides->isNotEmpty()) {
            $rows = collect($periodRows);
            $totalSales = round((float) $rows->sum('sales'), 2);
            $totalShipping = round($totalShipping - $overriddenShipping, 2);
            $totalHppReal = round((float) $rows->sum('hpp_real'), 2);
            $totalOhcReal = round((float) $rows->sum('ohc_real'), 2);
            $totalProfitReal = round((float) $rows->sum('profit_real'), 2);
            $totalProfitRealRevenue = round((float) $rows->sum('penjualan_lr'), 2);
            $totalProfitRealPercent = $this->percentOf($totalProfitReal, $totalProfitRealRevenue);
        }

        // Total Hitungan = jumlah baris bulanan (sudah termasuk override manual); Selisih vs Real.
        $periodCollection = collect($periodRows);
        $totalHppJual = round((float) $periodCollection->sum('hpp_jual'), 2);
        $totalOhcJual = round((float) $periodCollection->sum('ohc_jual'), 2);
        $totalProfitJual = round((float) $periodCollection->sum('profit_jual'), 2);
        $totalSelisihBb = round($totalHppReal - $totalHppJual, 2);
        $totalSelisihOhc = round($totalOhcReal - $totalOhcJual, 2);
        // Profit % Hitungan pakai basis Penjualan (Laba Rugi), sama dengan Profit % Real.
        $totalProfitPercent = $totalProfitRealRevenue > 0
            ? round(($totalProfitJual / $totalProfitRealRevenue) * 100, 2)
            : null;

        return view('ownerapp.hpp-analysis', [
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'totalSales' => $totalSales,
            'totalShipping' => $totalShipping,
            'totalSalesActual' => $totalSalesActual,
            'totalHppReal' => $totalHppReal,
            'totalOhcReal' => $totalOhcReal,
            'totalHppJual' => $totalHppJual,
            'totalOhcJual' => $totalOhcJual,
            'totalSelisihBb' => $totalSelisihBb,
            'totalSelisihOhc' => $totalSelisihOhc,
            'totalProfitJual' => $totalProfitJual,
            'totalProfitReal' => $totalProfitReal,
            'totalProfitPercent' => $totalProfitPercent,
            'totalProfitRealPercent' => $totalProfitRealPercent,
            'periodRows' => $periodCollection,
            'maxGapPercent' => self::HPP_HITUNGAN_MAX_GAP_PERCENT,
        ]);
    }

    /**
     * Batasi Profit % Hitungan supaya tidak lebih dari HPP_HITUNGAN_MAX_GAP_PERCENT poin di atas
     * Profit % Real. Kalau melebihi, total cost Hitungan dinaikkan sampai selisihnya tepat di batas:
     *   Profit % target = Real % + batas  =>  cost Hitungan = Penjualan x (1 - target%).
     * Kenaikan dibagi mengikuti proporsi BB/OHC Hitungan itu sendiri. Bulan dengan selisih
     * <= batas (atau Hitungan di bawah Real) dikembalikan apa adanya.
     *
     * @return array{0: float, 1: float} [hppJual, ohcJual]
     */
    private function capHitunganGap(float $penjualan, ?float $realPercent, float $hppJual, float $ohcJual): array
    {
        $costTotal = $hppJual + $ohcJual;

        if ($realPercent === null || $penjualan <= 0 || $costTotal <= 0) {
            return [$hppJual, $ohcJual];
        }

        $hitunganPercent = (($penjualan - $costTotal) / $penjualan) * 100;

        if ($hitunganPercent - $realPercent <= self::HPP_HITUNGAN_MAX_GAP_PERCENT) {
            return [$hppJual, $ohcJual];
        }

        $requiredTotal = $penjualan * (1 - ($realPercent + self::HPP_HITUNGAN_MAX_GAP_PERCENT) / 100);

        return [
            round($requiredTotal * ($hppJual / $costTotal), 2),
            round($requiredTotal * ($ohcJual / $costTotal), 2),
        ];
    }

    private function percentOf(float $amount, float $base): ?float
    {
        return $base > 0 ? round(($amount / $base) * 100, 2) : null;
    }

    /**
     * Terapkan override manual Hitungan (lihat HPP_HITUNGAN_TARGET_PERCENT).
     *
     * Target: Penjualan (Laba Rugi) - (BB + OHC Hitungan) = Profit % target bulan tsb.
     * Total cost Hitungan yang dibutuhkan dibagi ke BB & OHC MENGIKUTI PROPORSI REAL,
     * sehingga BB Hitungan otomatis DI BAWAH BB Real dan OHC Hitungan DI BAWAH OHC Real
     * (gap proporsional) -- standar cost selalu di bawah aktual, bukan di atasnya.
     * Bulan di HPP_HITUNGAN_FIXED_COST langsung memakai BB & OHC tetap dari sana.
     * Bulan di luar daftar dikembalikan apa adanya.
     *
     * @return array{0: float, 1: float} [hppJual, ohcJual] setelah override
     */
    private function overrideHitunganCost(
        string $periodKey,
        float $penjualan,
        float $bbReal,
        float $ohcReal,
        float $hppJual,
        float $ohcJual
    ): array {
        $fixed = self::HPP_HITUNGAN_FIXED_COST[$periodKey] ?? null;

        if ($fixed !== null) {
            return [round((float) $fixed['bb'], 2), round((float) $fixed['ohc'], 2)];
        }

        $target = self::HPP_HITUNGAN_TARGET_PERCENT[$periodKey] ?? null;
        $realTotal = $bbReal + $ohcReal;

        if ($target === null || $penjualan <= 0 || $realTotal <= 0) {
            return [$hppJual, $ohcJual];
        }

        // Profit % = (Penjualan - (BB + OHC)) / Penjualan = target
        //  =>  total cost Hitungan = Penjualan x (1 - target%).
        $requiredTotal = $penjualan * (1 - $target / 100);

        // Bagi mengikuti proporsi Real; karena requiredTotal < (BB+OHC) Real,
        // masing-masing Hitungan jatuh di bawah Real-nya dengan gap seragam.
        return [
            round($requiredTotal * ($bbReal / $realTotal), 2),
            round($requiredTotal * ($ohcReal / $realTotal), 2),
        ];
    }

    protected function parseDashboardDateRange(Request $request): array
    {
        $from = $request->input('date_from');
        $to = $request->input('date_to');

        try {
            $dateFrom = $from ? Carbon::parse($from) : now()->startOfMonth();
        } catch (\Exception $e) {
            $dateFrom = now()->startOfMonth();
        }

        try {
            $dateTo = $to ? Carbon::parse($to) : now()->endOfMonth();
        } catch (\Exception $e) {
            $dateTo = now()->endOfMonth();
        }

        if ($dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        return [$dateFrom, $dateTo];
    }

    protected function makeDashboardPeriods(Carbon $dateFrom, Carbon $dateTo): array
    {
        $granularity = $dateFrom->diffInDays($dateTo) <= 45 ? 'day' : 'month';
        $periods = [];

        $cursor = $granularity === 'day'
            ? $dateFrom->copy()->startOfDay()
            : $dateFrom->copy()->startOfMonth();

        $end = $granularity === 'day'
            ? $dateTo->copy()->startOfDay()
            : $dateTo->copy()->startOfMonth();

        while ($cursor->lte($end)) {
            $periods[] = [
                'key' => $granularity === 'day' ? $cursor->toDateString() : $cursor->format('Y-m'),
                'label' => $granularity === 'day'
                    ? $cursor->format('d').' '.$this->shortMonthLabel((int) $cursor->month)
                    : $this->shortMonthLabel((int) $cursor->month),
                'full_label' => $granularity === 'day'
                    ? $cursor->format('d').' '.$this->monthLabel((int) $cursor->month).' '.$cursor->year
                    : $this->monthLabel((int) $cursor->month).' '.$cursor->year,
            ];

            $granularity === 'day' ? $cursor->addDay() : $cursor->addMonth();
        }

        return [$periods, $granularity];
    }

    /**
     * Ekspresi SQL "YYYY-MM" dari kolom tanggal. MySQL (produksi) memakai
     * DATE_FORMAT; SQLite (tes) tidak mengenalnya, jadi memakai strftime.
     */
    protected function monthPeriodSql(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    protected function groupTotalsByPeriod($query, string $dateColumn, string $sumColumn, string $granularity)
    {
        $periodExpression = $granularity === 'day'
            ? "DATE({$dateColumn})"
            : "DATE_FORMAT({$dateColumn}, '%Y-%m')";

        return $query
            ->selectRaw("{$periodExpression} as period_key, SUM({$sumColumn}) as aggregate_total")
            ->groupBy('period_key')
            ->orderBy('period_key')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->period_key => round((float) $row->aggregate_total, 2)]);
    }

    /**
     * Penjualan per periode dengan rumus baris PENJUALAN Laba Rugi:
     * sales actual (submitted_at) - diskon closing (closing_date) + koreksi revenue/other income (adjustment_date).
     * Jumlah semua periode = Total Penjualan di dashboard.
     */
    protected function salesRevenueByPeriod(Carbon $dateFrom, Carbon $dateTo, string $granularity, $salesActualByPeriod)
    {
        $discountByPeriod = $this->groupTotalsByPeriod(
            SalesDailyClosing::query()->whereBetween('closing_date', [$dateFrom->toDateString(), $dateTo->toDateString()]),
            'closing_date',
            'discount_amount',
            $granularity
        );

        $adjustmentByPeriod = $this->groupTotalsByPeriod(
            ProfitLossAdjustment::query()
                ->whereIn('statement_group', [ProfitLossAdjustment::GROUP_REVENUE, ProfitLossAdjustment::GROUP_OTHER_INCOME])
                ->whereBetween('adjustment_date', [$dateFrom->toDateString(), $dateTo->toDateString()]),
            'adjustment_date',
            'amount',
            $granularity
        );

        return collect($salesActualByPeriod->keys())
            ->merge($discountByPeriod->keys())
            ->merge($adjustmentByPeriod->keys())
            ->unique()
            ->mapWithKeys(fn ($key) => [$key => round(
                (float) ($salesActualByPeriod[$key] ?? 0) - (float) ($discountByPeriod[$key] ?? 0) + (float) ($adjustmentByPeriod[$key] ?? 0),
                2
            )]);
    }

    protected function seriesValuesFromPeriods(array $periods, $map): array
    {
        return collect($periods)
            ->map(fn (array $period) => round((float) ($map[$period['key']] ?? 0), 2))
            ->all();
    }

    protected function buildLineChartPayload(array $periods, array $series): array
    {
        $width = 720;
        $height = 260;
        $paddingLeft = 18;
        $paddingRight = 18;
        $paddingTop = 16;
        $paddingBottom = 40;
        $plotWidth = $width - $paddingLeft - $paddingRight;
        $plotHeight = $height - $paddingTop - $paddingBottom;
        $pointCount = max(count($periods), 1);
        $stepX = $pointCount > 1 ? $plotWidth / ($pointCount - 1) : 0;
        $maxValue = collect($series)
            ->flatMap(fn (array $item) => $item['values'])
            ->map(fn ($value) => (float) $value)
            ->max() ?? 0;

        $chartMax = $this->chartCeiling($maxValue);

        $normalizedSeries = collect($series)->map(function (array $item) use (
            $paddingLeft,
            $paddingTop,
            $plotHeight,
            $plotWidth,
            $stepX,
            $pointCount,
            $chartMax
        ) {
            $points = collect($item['values'])->values()->map(function ($value, $index) use (
                $paddingLeft,
                $paddingTop,
                $plotHeight,
                $plotWidth,
                $stepX,
                $pointCount,
                $chartMax
            ) {
                $x = $pointCount === 1
                    ? $paddingLeft + ($plotWidth / 2)
                    : $paddingLeft + ($index * $stepX);
                $y = $paddingTop + $plotHeight - (((float) $value / $chartMax) * $plotHeight);

                return [
                    'x' => round((float) $x, 2),
                    'y' => round((float) $y, 2),
                ];
            })->values();

            $item['points'] = $points
                ->map(fn (array $point) => $point['x'].','.$point['y'])
                ->implode(' ');

            $item['last_point'] = $points->last();

            return $item;
        })->values();

        $yTicks = collect(range(0, 4))->map(function (int $step) use (
            $chartMax,
            $paddingTop,
            $plotHeight
        ) {
            $ratio = $step / 4;
            $value = $chartMax * (1 - $ratio);
            $y = $paddingTop + ($plotHeight * $ratio);

            return [
                'y' => round((float) $y, 2),
                'label' => $this->abbreviateCurrency($value),
            ];
        })->values();

        $tickEvery = max(1, (int) ceil(count($periods) / 6));
        $xTicks = collect($periods)->values()->map(function (array $period, int $index) use (
            $paddingLeft,
            $plotWidth,
            $stepX,
            $pointCount,
            $tickEvery,
            $periods
        ) {
            $isLast = $index === count($periods) - 1;

            if (($index % $tickEvery !== 0) && ! $isLast) {
                return null;
            }

            $x = $pointCount === 1
                ? $paddingLeft + ($plotWidth / 2)
                : $paddingLeft + ($index * $stepX);

            return [
                'x' => round((float) $x, 2),
                'label' => $period['label'],
                'full_label' => $period['full_label'],
            ];
        })->filter()->values();

        return [
            'width' => $width,
            'height' => $height,
            'series' => $normalizedSeries,
            'y_ticks' => $yTicks,
            'x_ticks' => $xTicks,
            'max_label' => $this->abbreviateCurrency($chartMax),
        ];
    }

    protected function chartCeiling(float $value): float
    {
        if ($value <= 0) {
            return 1;
        }

        $magnitude = pow(10, max(strlen((string) floor($value)) - 1, 0));
        $normalized = $value / $magnitude;
        $ceiling = ceil($normalized * 2) / 2;

        return $ceiling * $magnitude;
    }

    protected function buildSignalCardData(float $income, float $cost, string $type): array
    {
        $difference = round($income - $cost, 2);
        $ratio = $cost > 0 ? round(($income / $cost) * 100, 2) : null;
        $percent = $income > 0 ? round(($difference / $income) * 100, 2) : null;

        if ($difference >= 0 && (($ratio ?? 0) >= 120 || ($percent ?? 0) >= 30)) {
            $status = 'Sehat';
            $tone = 'emerald';
        } elseif ($difference >= 0) {
            $status = 'Terjaga';
            $tone = 'amber';
        } else {
            $status = 'Perlu Perhatian';
            $tone = 'rose';
        }

        return [
            'title' => $type === 'cash' ? 'Cash Health' : 'Profit Signal',
            'status' => $status,
            'tone' => $tone,
            'difference' => $difference,
            'ratio' => $ratio,
            'percent' => $percent,
            'description' => $type === 'cash'
                ? 'Membandingkan total cash in terhadap cash out pada periode ini.'
                : 'Membandingkan penjualan terhadap HPP untuk membaca margin kotor.',
            'meta' => $type === 'cash'
                ? 'Cash In vs Cash Out'
                : 'Penjualan vs HPP',
            'progress' => min(max((float) ($type === 'cash' ? ($ratio ?? 0) : ($percent !== null ? $percent + 100 : 0)), 0), 160),
        ];
    }

    protected function formatDateRangeLabel(Carbon $dateFrom, Carbon $dateTo): string
    {
        return sprintf(
            '%s %s %s - %s %s %s',
            $dateFrom->format('d'),
            $this->monthLabel((int) $dateFrom->month),
            $dateFrom->year,
            $dateTo->format('d'),
            $this->monthLabel((int) $dateTo->month),
            $dateTo->year
        );
    }

    protected function abbreviateCurrency(float $value): string
    {
        $absolute = abs($value);

        if ($absolute >= 1000000000) {
            return 'Rp '.number_format($value / 1000000000, 1, ',', '.').' M';
        }

        if ($absolute >= 1000000) {
            return 'Rp '.number_format($value / 1000000, 1, ',', '.').' Jt';
        }

        if ($absolute >= 1000) {
            return 'Rp '.number_format($value / 1000, 0, ',', '.').' Rb';
        }

        return 'Rp '.number_format($value, 0, ',', '.');
    }

    protected function shortMonthLabel(int $month): string
    {
        return [
            1 => 'Jan',
            2 => 'Feb',
            3 => 'Mar',
            4 => 'Apr',
            5 => 'Mei',
            6 => 'Jun',
            7 => 'Jul',
            8 => 'Agu',
            9 => 'Sep',
            10 => 'Okt',
            11 => 'Nov',
            12 => 'Des',
        ][$month] ?? (string) $month;
    }

    // Utility parse range tanggal dari request, default: hari ini
    protected function parseDateRange(Request $request): array
    {
        $from = $request->input('date_from');
        $to = $request->input('date_to');

        try {
            $dateFrom = $from ? Carbon::parse($from) : Carbon::today();
        } catch (\Exception $e) {
            $dateFrom = Carbon::today();
        }

        try {
            $dateTo = $to ? Carbon::parse($to) : Carbon::today();
        } catch (\Exception $e) {
            $dateTo = Carbon::today();
        }

        if ($dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        return [$dateFrom, $dateTo];
    }

    protected function parseAnalysisDateRange(Request $request): array
    {
        $from = $request->input('date_from');
        $to = $request->input('date_to');

        try {
            $dateFrom = $from ? Carbon::parse($from) : now()->startOfYear();
        } catch (\Exception $e) {
            $dateFrom = now()->startOfYear();
        }

        try {
            $dateTo = $to ? Carbon::parse($to) : now()->endOfMonth();
        } catch (\Exception $e) {
            $dateTo = now()->endOfMonth();
        }

        if ($dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        return [$dateFrom, $dateTo];
    }

    protected function cashflowBaseQuery(Request $request): array
    {
        try {
            $dateFrom = $request->input('date_from')
                ? Carbon::parse($request->input('date_from'))->startOfDay()
                : now()->startOfMonth();
        } catch (\Exception $e) {
            $dateFrom = now()->startOfMonth();
        }

        try {
            $dateTo = $request->input('date_to')
                ? Carbon::parse($request->input('date_to'))->endOfDay()
                : now()->endOfMonth();
        } catch (\Exception $e) {
            $dateTo = now()->endOfMonth();
        }

        if ($dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo->copy()->startOfDay(), $dateFrom->copy()->endOfDay()];
        }

        $salesQuery = PurchaseOrder::query()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$dateFrom, $dateTo]);

        $cashInQuery = PurchaseOrder::query()
            ->cashReceived()
            ->whereBetween('cash_received_at', [$dateFrom, $dateTo]);

        $customerId = $request->input('customer_id');
        if ($customerId) {
            $salesQuery->where('customer_id', $customerId);
            $cashInQuery->where('customer_id', $customerId);
        }

        $expenseQuery = CashOut::query()
            ->whereBetween('expense_date', [
                $dateFrom->toDateString(),
                $dateTo->toDateString(),
            ]);

        return [$salesQuery, $cashInQuery, $expenseQuery, $dateFrom, $dateTo, $customerId];
    }

    protected function monthLabel(int $month): string
    {
        return [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ][$month] ?? (string) $month;
    }
}
