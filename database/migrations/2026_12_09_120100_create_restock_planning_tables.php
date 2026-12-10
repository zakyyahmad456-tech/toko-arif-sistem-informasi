<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restock_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('draft')->index();
            $table->string('periode_analisis', 20);
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('restock_plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restock_plan_id')
                ->constrained('restock_plans')
                ->cascadeOnDelete();
            $table->string('id_barang', 10);
            $table->unsignedInteger('recommended_quantity');
            $table->unsignedInteger('purchase_quantity');
            $table->string('id_supplier', 10)->nullable();
            $table->string('supplier_name', 100)->nullable();
            $table->decimal('harga_beli_estimasi', 12, 2)->nullable();
            $table->string('source_faktur_id', 10)->nullable();
            $table->date('tanggal_sumber_harga')->nullable();
            $table->timestamps();

            $table->foreign('id_barang')
                ->references('id_barang')
                ->on('barang')
                ->restrictOnDelete();
            $table->unique(['restock_plan_id', 'id_barang']);
            $table->index('id_supplier');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restock_plan_items');
        Schema::dropIfExists('restock_plans');
    }
};
