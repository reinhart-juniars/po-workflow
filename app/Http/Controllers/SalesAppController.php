<?php

namespace App\Http\Controllers;

use App\Exports\ViewExcelExport;
use App\Models\CashAccount;
use App\Models\LeftoverBreakdown;
use App\Models\LeftoverDisposal;
use App\Models\Product;
use App\Models\SalesActual;
use App\Models\SalesActualItem;
use App\Services\BestSellerReportService;
use App\Services\LeftoverStockService;
use App\Services\SalesActualService;
use App\Services\SalesReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class SalesAppController extends Controller
{
    public function __construct(private readonly SalesActualService $salesActualService) {}

    public function dashboard(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);
        $status = $request->input('status', 'draft');

        if ($status !== 'all' && ! array_key_exists($status, SalesActual::statusOptions())) {
            $status = 'draft';
        }

        // Sales Actual internal (Barang Sisa Rencana Masak) bukan penjualan; tidak didaftar.
        $baseQuery = SalesActual::query()
            ->external()
            ->whereDate('sales_date', '>=', $dateFrom->toDateString())
            ->whereDate('sales_date', '<=', $dateTo->toDateString());

        $draftCount = (clone $baseQuery)->where('status', 'draft')->count();
        $submittedCount = (clone $baseQuery)->where('status', 'submitted')->count();

        $submittedItemsQuery = SalesActualItem::query()
            ->whereHas('salesActual', function ($query) use ($dateFrom, $dateTo) {
                $query->where('status', 'submitted')
                    ->whereBetween('submitted_at', [
                        $dateFrom->copy()->startOfDay(),
                        $dateTo->copy()->endOfDay(),
                    ]);
            });

        $totalSalesFinal = (clone $submittedItemsQuery)->sum('subtotal_actual');
        $totalReturns = (clone $submittedItemsQuery)->sum('qty_return');

        $salesActuals = (clone $baseQuery)
            ->with([
                'customer',
                'deliveryOrder',
                'items' => fn ($query) => $query->orderBy('id'),
            ])
            ->withSum('items as total_actual_amount', 'subtotal_actual')
            ->withSum('items as total_return_qty', 'qty_return')
            ->withSum('items as total_delivery_qty', 'qty_delivery')
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->orderBy('status')
            ->orderByDesc('sales_date')
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('salesapp.dashboard', compact(
            'dateFrom',
            'dateTo',
            'status',
            'draftCount',
            'submittedCount',
            'totalSalesFinal',
            'totalReturns',
            'salesActuals'
        ));
    }

    public function edit(SalesActual $salesActual, LeftoverStockService $leftovers)
    {
        $salesActual->load([
            'customer',
            'deliveryOrder',
            'items.product',
            'items.purchaseOrderItem.purchaseOrder',
            'items.purchaseOrder',
            'items.cashAccount',
            'items.sourceSalesActualItem.salesActual.customer',
        ]);

        $selectedProductIds = $salesActual->items
            ->pluck('product_id')
            ->filter()
            ->values()
            ->all();

        $products = Product::query()
            ->where(function ($query) use ($selectedProductIds) {
                $query->where('active', true);

                if (! empty($selectedProductIds)) {
                    $query->orWhereIn('id', $selectedProductIds);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'base_price']);

        // Barang Sisa yang bisa dijual lewat Sales Actual ini (bukan retur dirinya sendiri).
        $leftoverStock = $salesActual->isDraft()
            ? $leftovers->available()->reject(fn (array $row) => (int) $row['sales_actual_id'] === (int) $salesActual->id)->values()
            : collect();
        $leftoverComponents = $salesActual->isDraft()
            ? $leftovers->availableComponents()->reject(fn (array $row) => (int) $row['sales_actual_id'] === (int) $salesActual->id)->values()
            : collect();
        // Menu PO di Sales Actual ini: acuan harga Porsi Tambahan.
        $extraPortionLines = $salesActual->items->whereNotNull('purchase_order_item_id')->values();
        // Pilihan cara bayar Tunai untuk Penjualan Barang Sisa.
        $cashAccounts = CashAccount::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return view('salesapp.edit', compact('salesActual', 'products', 'leftoverStock', 'leftoverComponents', 'extraPortionLines', 'cashAccounts'));
    }

    /** Aturan isian tabel Sales Actual, dipakai Simpan Perubahan dan Submit. */
    private function actualItemRules(): array
    {
        return [
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array'],
            'items.*.qty_actual' => ['required', 'numeric', 'min:0'],
            'items.*.qty_waste' => ['nullable', 'numeric', 'min:0'],
            'items.*.product_id' => ['nullable', 'exists:products,id'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function update(Request $request, SalesActual $salesActual)
    {
        $data = $request->validate($this->actualItemRules());

        $this->salesActualService->updateActualItems(
            $salesActual,
            $data['items'],
            $data['notes'] ?? null,
            $request->ip()
        );

        return redirect()
            ->route('salesapp.actuals.edit', $salesActual)
            ->with('success', 'Hasil penjualan berhasil disimpan. Retur dihitung otomatis dari selisih qty delivery dan qty actual.');
    }

    /**
     * Submit final. Tombol Submit mengirim form tabel, jadi isian yang belum
     * disimpan (mis. harga Barang Sisa yang baru diketik) disimpan dulu --
     * dulu ketikan itu terbuang dan yang tersubmit harga lama (12 Nov 2026).
     */
    public function submit(Request $request, SalesActual $salesActual)
    {
        if ($request->has('items')) {
            $data = $request->validate($this->actualItemRules());

            $this->salesActualService->updateActualItems($salesActual, $data['items'], $data['notes'] ?? null, $request->ip());
            $salesActual->refresh();
        }

        $this->salesActualService->submit($salesActual, $request->ip());

        return redirect()
            ->route('salesapp.dashboard')
            ->with('success', 'Penjualan final berhasil disubmit. Retur masuk Barang Sisa dan bisa dijual ke customer mana pun. Cash in diposting lewat Closing Penjualan di Accounting.');
    }

    public function reports(Request $request)
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);

        $actuals = SalesActual::query()
            ->external()
            ->with(['customer', 'deliveryOrder'])
            ->withSum('items as total_actual_amount', 'subtotal_actual')
            ->withSum('items as total_return_qty', 'qty_return')
            ->where('status', 'submitted')
            ->whereBetween('submitted_at', [
                $dateFrom->copy()->startOfDay(),
                $dateTo->copy()->endOfDay(),
            ])
            ->orderByDesc('submitted_at')
            ->paginate(20)
            ->withQueryString();

        $itemsQuery = SalesActualItem::query()
            ->whereHas('salesActual', function ($query) use ($dateFrom, $dateTo) {
                $query->where('status', 'submitted')
                    ->whereBetween('submitted_at', [
                        $dateFrom->copy()->startOfDay(),
                        $dateTo->copy()->endOfDay(),
                    ]);
            });

        $totalSalesFinal = (clone $itemsQuery)->sum('subtotal_actual');
        $totalReturns = (clone $itemsQuery)->sum('qty_return');

        $returnItems = (clone $itemsQuery)
            ->with(['salesActual.customer', 'product', 'leftoverSales.salesActual.customer', 'leftoverSales.leftoverComponent', 'leftoverDisposals.component', 'leftoverBreakdowns.components'])
            ->where('qty_return', '>', 0)
            ->orderByDesc('qty_return')
            ->get();

        return view('salesapp.reports', compact(
            'dateFrom',
            'dateTo',
            'actuals',
            'totalSalesFinal',
            'totalReturns',
            'returnItems'
        ));
    }

    public function wasteReport(Request $request)
    {
        return view('salesapp.waste-report', $this->buildWasteReportData($request));
    }

    public function exportWasteExcel(Request $request)
    {
        $data = $this->buildWasteReportData($request);
        $fileName = 'laporan_waste_'.$data['dateFrom']->format('Ymd').'_'.$data['dateTo']->format('Ymd').'.xlsx';

        return Excel::download(
            new ViewExcelExport('reports.exports.waste', $data),
            $fileName
        );
    }

    public function exportWastePdf(Request $request)
    {
        $data = $this->buildWasteReportData($request);
        $fileName = 'laporan_waste_'.$data['dateFrom']->format('Ymd').'_'.$data['dateTo']->format('Ymd').'.pdf';

        return Pdf::loadView('reports.exports.waste', $data)
            ->setPaper('a4', 'landscape')
            ->download($fileName);
    }

    private function buildWasteReportData(Request $request): array
    {
        [$dateFrom, $dateTo] = $this->parseDateRange($request);

        // Waste = Barang Sisa yang dibuang, dari dua jalan: ketahuan tidak layak
        // jual saat dijual ulang (qty_waste di Penjualan Barang Sisa), atau
        // dibuang langsung dari halaman Barang Sisa (leftover_disposals).
        $salesWaste = SalesActualItem::query()
            ->with(['salesActual.customer', 'product'])
            ->where('qty_waste', '>', 0)
            ->whereHas('salesActual', function ($query) use ($dateFrom, $dateTo) {
                $query->where('status', 'submitted')
                    ->whereDate('sales_date', '>=', $dateFrom->toDateString())
                    ->whereDate('sales_date', '<=', $dateTo->toDateString());
            })
            ->get()
            ->map(fn (SalesActualItem $item) => [
                'date' => $item->salesActual?->sales_date,
                'customer_name' => $item->salesActual?->customer?->name,
                'item_name' => $item->item_name,
                'unit' => $item->unit,
                'qty' => (float) $item->qty_waste,
                'cost_per_unit' => (float) $item->raw_material_cost + (float) $item->overhead_cost,
                'unit_price' => (float) $item->unit_price,
                'source' => 'Saat dijual ulang',
                'notes' => $item->salesActual?->notes,
            ]);

        // Barang Sisa yang batal dibuat bukan waste, jadi tidak ikut di sini.
        $disposals = LeftoverDisposal::query()
            ->waste()
            ->with(['sourceItem.salesActual.customer', 'component'])
            ->whereDate('disposed_at', '>=', $dateFrom->toDateString())
            ->whereDate('disposed_at', '<=', $dateTo->toDateString())
            ->get()
            ->map(fn (LeftoverDisposal $disposal) => $disposal->component
                ? [
                    // Komponen rincian: nilainya yang diketik user, tanpa harga jual.
                    'date' => $disposal->disposed_at,
                    'customer_name' => $disposal->sourceItem?->salesActual?->customer?->name,
                    'item_name' => $disposal->component->name.' (rincian '.$disposal->sourceItem?->item_name.')',
                    'unit' => $disposal->component->unit,
                    'qty' => (float) $disposal->qty,
                    'cost_per_unit' => $disposal->component->unitCost(),
                    'unit_price' => 0.0,
                    'source' => 'Komponen dibuang',
                    'notes' => $disposal->reason,
                ]
                : [
                    'date' => $disposal->disposed_at,
                    'customer_name' => $disposal->sourceItem?->salesActual?->customer?->name,
                    'item_name' => $disposal->sourceItem?->item_name,
                    'unit' => $disposal->sourceItem?->unit,
                    'qty' => (float) $disposal->qty,
                    'cost_per_unit' => (float) $disposal->sourceItem?->raw_material_cost + (float) $disposal->sourceItem?->overhead_cost,
                    'unit_price' => (float) $disposal->sourceItem?->unit_price,
                    'source' => 'Dibuang dari stok',
                    'notes' => $disposal->reason,
                ]);

        // Nilai porsi yang tidak terinci ke komponen saat Barang Sisa dirinci.
        $unallocated = LeftoverBreakdown::query()
            ->with(['sourceItem.salesActual.customer', 'components'])
            ->whereDate('broken_at', '>=', $dateFrom->toDateString())
            ->whereDate('broken_at', '<=', $dateTo->toDateString())
            ->get()
            ->filter(fn (LeftoverBreakdown $breakdown) => $breakdown->unallocatedValue() > 0)
            ->map(fn (LeftoverBreakdown $breakdown) => [
                'date' => $breakdown->broken_at,
                'customer_name' => $breakdown->sourceItem?->salesActual?->customer?->name,
                'item_name' => $breakdown->sourceItem?->item_name.' (selisih rincian)',
                'unit' => 'rupiah',
                'qty' => 0.0,
                'cost_per_unit' => 0.0,
                'cost_total' => $breakdown->unallocatedValue(),
                'unit_price' => 0.0,
                'source' => 'Tidak terinci',
                'notes' => $breakdown->notes,
            ]);

        $wasteRows = $salesWaste
            ->concat($disposals)
            ->concat($unallocated)
            ->sortBy([
                fn (array $a, array $b) => [$a['date']?->toDateString(), $a['item_name']] <=> [$b['date']?->toDateString(), $b['item_name']],
            ])
            ->values();

        $totalWasteQty = round((float) $wasteRows->sum('qty'), 2);
        $totalWasteCost = round((float) $wasteRows->sum(fn (array $row) => $row['cost_total'] ?? $row['qty'] * $row['cost_per_unit']), 2);
        $totalWasteSelling = round((float) $wasteRows->sum(fn (array $row) => $row['qty'] * $row['unit_price']), 2);

        return compact(
            'dateFrom',
            'dateTo',
            'wasteRows',
            'totalWasteQty',
            'totalWasteCost',
            'totalWasteSelling'
        );
    }

    public function salesReport(Request $request, SalesReportService $salesReportService)
    {
        $reportData = $salesReportService->buildReportData($request);
        $reportData['useSectionLayout'] = true;

        return view('reports.sales', array_merge($reportData, [
            'pageLayout' => $reportData['viewMode'] === 'full' ? 'layouts.sales-report' : 'layouts.salesapp',
            'reportRouteName' => 'salesapp.reports.sales',
            'reportExcelRouteName' => 'salesapp.reports.sales.export.excel',
            'reportPdfRouteName' => 'salesapp.reports.sales.export.pdf',
            'dashboardRouteName' => 'salesapp.dashboard',
            'dashboardLabel' => 'Dashboard Sales',
        ]));
    }

    public function exportSalesExcel(Request $request, SalesReportService $salesReportService)
    {
        $reportData = $salesReportService->buildReportData($request);
        $reportData['useSectionLayout'] = true;
        $fileName = 'laporan_penjualan_'.$reportData['dateFrom']->format('Ymd').'_'.$reportData['dateTo']->format('Ymd').'.xlsx';

        return Excel::download(
            new ViewExcelExport('reports.exports.sales', $reportData),
            $fileName
        );
    }

    public function exportSalesPdf(Request $request, SalesReportService $salesReportService)
    {
        $reportData = $salesReportService->buildReportData($request);
        $reportData['useSectionLayout'] = true;
        $fileName = 'laporan_penjualan_'.$reportData['dateFrom']->format('Ymd').'_'.$reportData['dateTo']->format('Ymd').'.pdf';

        $paper = $salesReportService->pdfPaperSize($reportData, true);
        $orientation = is_array($paper) ? 'portrait' : 'landscape';

        return Pdf::loadView('reports.exports.sales', $reportData)
            ->setPaper($paper, $orientation)
            ->download($fileName);
    }

    /** Best seller global (semua customer); versi per customer ada di Admin App. */
    public function bestSellerReport(Request $request, BestSellerReportService $bestSellers)
    {
        return view('salesapp.best-seller-report', $bestSellers->build($request->query('period'), $request->query('limit')));
    }

    public function exportBestSellerExcel(Request $request, BestSellerReportService $bestSellers)
    {
        $data = $bestSellers->build($request->query('period'), $request->query('limit'));

        return Excel::download(
            new ViewExcelExport('reports.exports.best-seller', $data + ['plain' => true]),
            'laporan_best_seller_'.$data['period'].'_'.now()->format('Ymd').'.xlsx'
        );
    }

    public function exportBestSellerPdf(Request $request, BestSellerReportService $bestSellers)
    {
        $data = $bestSellers->build($request->query('period'), $request->query('limit'));

        return Pdf::loadView('reports.exports.best-seller', $data)
            ->setPaper('a4')
            ->download('laporan_best_seller_'.$data['period'].'_'.now()->format('Ymd').'.pdf');
    }

    private function parseDateRange(Request $request): array
    {
        try {
            $dateFrom = $request->input('date_from')
                ? Carbon::parse($request->input('date_from'))
                : now()->startOfDay();
        } catch (\Throwable) {
            $dateFrom = now()->startOfDay();
        }

        try {
            $dateTo = $request->input('date_to')
                ? Carbon::parse($request->input('date_to'))
                : now()->endOfDay();
        } catch (\Throwable) {
            $dateTo = now()->endOfDay();
        }

        if ($dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        return [$dateFrom, $dateTo];
    }
}
