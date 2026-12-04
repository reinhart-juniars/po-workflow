<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sub-menu sebagai stok (revisi Des 2026 poin 3).
 *
 *  - recipes.stock_item_id: sub-menu yang "dikelola sebagai stok" punya satu
 *    item Kartu Stok sendiri (satuan = satuan hasil resep). Kosong = sub-menu
 *    biasa, selalu diurai jadi bahan mentah seperti sebelumnya.
 *  - sub_menu_batches: dapur memasak sub-menu dalam jumlah besar. Satu batch
 *    memotong bahan mentah dan menambah stok sub-menu, bernilai sama (pindah
 *    nilai, bukan pemakaian), lewat gerakan kartu stok berjenis `batch`.
 *  - inventory_movements.sub_menu_batch_id menautkan gerakan itu ke batch-nya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->foreignId('stock_item_id')->nullable()->after('jenis')->constrained('inventory_items')->nullOnDelete();
        });

        Schema::create('sub_menu_batches', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('recipe_id')->constrained('recipes')->restrictOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->date('batch_date');
            $table->decimal('qty', 15, 4);
            $table->string('unit', 30);
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->json('issues')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('posted');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['batch_date', 'status']);
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->foreignId('sub_menu_batch_id')->nullable()->after('inventory_purchase_id')->constrained('sub_menu_batches')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_menu_batch_id');
        });

        Schema::dropIfExists('sub_menu_batches');

        Schema::table('recipes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_item_id');
        });
    }
};
