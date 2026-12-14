<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nilai Stok Akhir Bulan kini dihitung per bahan dari Kartu Stok (jumlah 4 desimal,
 * mis. 0,386 kg) x harga master (4 desimal, mis. Rp 0,63/ml). Dua desimal membuat
 * jumlah & harga yang tampil tidak cocok dengan nilainya. total_value tetap 2 desimal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->decimal('qty', 15, 4)->change();
            $table->decimal('unit_cost', 15, 4)->change();
        });
    }

    public function down(): void
    {
        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->decimal('qty', 15, 2)->change();
            $table->decimal('unit_cost', 15, 2)->change();
        });
    }
};
