<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jumlah yang masuk Kartu Stok dari pembelian yang diinput accounting
 * (Pengeluaran › Pembelian Stok / edit Pembelian Bahan Baku), dalam satuan
 * bahan.
 *
 * NULL = pembelian nominal saja (bucket lama, atau pembelian bahan sebelum
 * revisi Des 2026 yang hanya mencatat rupiah dengan qty 1), atau kartu
 * stoknya dipegang dokumen lain (Tagihan Pembelian / Form Kebutuhan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->decimal('stock_qty', 15, 4)->nullable()->after('qty');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->dropColumn('stock_qty');
        });
    }
};
