<?php

use Database\Seeders\OpnameBahan20261211Seeder;
use Database\Seeders\TutupBukuNovember2026Seeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data rilis v3.2.16, ikut deploy (deploy.sh menjalankan migrate --force sesudah backup):
 *  1. Tutup buku November 2026 = Laporan Final klien (override + opname nilai 30 Nov).
 *  2. Hitung fisik opname bahan 11 Des 2026 dari tim inventory ke Kartu Stok.
 *
 * Database tanpa bahan-bahan klien (instalasi baru, tes) dilewati. Kalau datanya
 * hanya sebagian cocok, seeder berhenti dan seluruh migrasi ini batal (satu transaksi),
 * jadi tidak ada yang setengah masuk. Kedua seeder idempoten.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = array_keys(require database_path('data/opname_bahan_2026_12_11.php'));

        if (! DB::table('inventory_items')->whereIn('id', $ids)->exists()) {
            return;
        }

        DB::transaction(function () {
            app()->call([new TutupBukuNovember2026Seeder, 'run']);
            app()->call([new OpnameBahan20261211Seeder, 'run']);
        });
    }

    public function down(): void
    {
        // Data akuntansi & kartu stok tidak dibalik otomatis; pulihkan dari backup deploy bila perlu.
    }
};
