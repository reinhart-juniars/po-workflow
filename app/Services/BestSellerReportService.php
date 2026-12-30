<?php

namespace App\Services;

use App\Models\SalesActual;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menu terlaris dari seluruh customer, dihitung dari barang yang benar-benar
 * terjual (qty actual di Sales Actual tersubmit), sama dengan dasar Laporan
 * Penjualan. Best seller per customer di Admin memakai qty PO.
 *
 * Produk yang ditandai tanpa resep (needs_recipe = false: HARGA UP, EXTRA)
 * adalah biaya tambahan, bukan menu, jadi tidak ikut peringkat maupun total.
 */
class BestSellerReportService
{
    public const DEFAULT_PERIOD = '1-bulan';

    /** @var array<string, string> */
    public const PERIODS = [
        '1-bulan' => '1 Bulan Terakhir',
        '3-bulan' => '3 Bulan Terakhir',
        'semua' => 'Semua Waktu',
    ];

    public const DEFAULT_LIMIT = '25';

    /** @var array<string, string> */
    public const LIMITS = [
        '10' => 'Top 10',
        '25' => 'Top 25',
        '50' => 'Top 50',
        'semua' => 'Semua menu',
    ];

    /**
     * Nilai periode/limit di luar daftar jatuh ke bawaannya.
     *
     * @return array<string, mixed>
     */
    public function build(mixed $period, mixed $limit): array
    {
        $period = is_string($period) && isset(self::PERIODS[$period]) ? $period : self::DEFAULT_PERIOD;
        $limit = is_string($limit) && isset(self::LIMITS[$limit]) ? $limit : self::DEFAULT_LIMIT;

        [$dateFrom, $dateTo] = $this->dateRange($period);

        // Dikelompokkan per nama menu, bukan per product_id: ada menu yang
        // terdaftar dua kali dengan nama sama. Baris tanpa produk (komponen
        // Barang Sisa) memakai nama itemnya.
        $menuName = "TRIM(COALESCE(NULLIF(products.name, ''), sales_actual_items.item_name))";

        $menus = $this->soldItems($dateFrom, $dateTo)
            ->selectRaw("
                MAX({$menuName}) as menu_name,
                SUM(sales_actual_items.qty_actual) as total_qty,
                COUNT(DISTINCT sales_actuals.id) as total_orders,
                COUNT(DISTINCT sales_actuals.customer_id) as total_customers,
                SUM(sales_actual_items.subtotal_actual) as total_amount
            ")
            ->groupByRaw("UPPER({$menuName})")
            ->orderByDesc('total_qty')
            ->orderByDesc('total_amount')
            ->orderBy('menu_name')
            ->get();

        $totalQty = (float) $menus->sum('total_qty');

        $rows = ($limit === 'semua' ? $menus : $menus->take((int) $limit))
            ->map(fn (object $menu) => [
                'menu_name' => $menu->menu_name,
                'total_qty' => (float) $menu->total_qty,
                'total_orders' => (int) $menu->total_orders,
                'total_customers' => (int) $menu->total_customers,
                'total_amount' => (float) $menu->total_amount,
                // Porsi terhadap SEMUA menu di periode ini, bukan hanya Top N.
                'share_percent' => $totalQty > 0 ? (float) $menu->total_qty / $totalQty * 100 : 0.0,
            ])
            ->values();

        return [
            'period' => $period,
            'periodLabel' => self::PERIODS[$period],
            'limit' => $limit,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'rows' => $rows,
            'menuCount' => $menus->count(),
            'totalQty' => $totalQty,
            'totalAmount' => (float) $menus->sum('total_amount'),
        ];
    }

    /**
     * Bulan berjalan mundur dari hari ini, kedua ujung ikut dihitung
     * (30 Des -> 1 Des s/d 30 Des). "Semua Waktu" = penjualan pertama s/d
     * terakhir; null bila belum ada penjualan sama sekali.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function dateRange(string $period): array
    {
        if ($period === 'semua') {
            $range = $this->soldItems(null, null)
                ->selectRaw('MIN(sales_actuals.sales_date) as first_date, MAX(sales_actuals.sales_date) as last_date')
                ->first();

            return $range?->first_date
                ? [CarbonImmutable::parse($range->first_date), CarbonImmutable::parse($range->last_date)]
                : [null, null];
        }

        $today = CarbonImmutable::instance(Carbon::today());

        return [$today->subMonthsNoOverflow($period === '3-bulan' ? 3 : 1)->addDay(), $today];
    }

    private function soldItems(?CarbonImmutable $dateFrom, ?CarbonImmutable $dateTo): Builder
    {
        return DB::table('sales_actual_items')
            ->join('sales_actuals', 'sales_actuals.id', '=', 'sales_actual_items.sales_actual_id')
            ->leftJoin('products', 'products.id', '=', 'sales_actual_items.product_id')
            ->where(fn (Builder $query) => $query->whereNull('products.id')->orWhere('products.needs_recipe', true))
            ->where('sales_actuals.status', SalesActual::STATUS_SUBMITTED)
            ->where('sales_actuals.is_internal', false)
            ->where('sales_actual_items.qty_actual', '>', 0)
            ->when($dateFrom, fn (Builder $query) => $query->whereDate('sales_actuals.sales_date', '>=', $dateFrom->toDateString()))
            ->when($dateTo, fn (Builder $query) => $query->whereDate('sales_actuals.sales_date', '<=', $dateTo->toDateString()));
    }
}
