<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Angka manual Laporan Final per bulan, untuk bulan yang tutup bukunya dibuat di
 * luar hitungan sistem (November 2026: lembar "Neraca 3S" dari V2). Diport dari V2
 * dengan struktur yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('final_report_overrides', function (Blueprint $table) {
            $table->id();
            $table->date('period_month')->unique(); // selalu tanggal 1 bulan tersebut
            $table->json('balance_sheet');
            $table->json('profit_loss');
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('final_report_overrides');
    }
};
