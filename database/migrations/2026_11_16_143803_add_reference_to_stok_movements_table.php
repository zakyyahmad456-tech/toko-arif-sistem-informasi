<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stok_movements', function (Blueprint $table) {
            $table->string('referensi_tipe', 30)->nullable()->after('keterangan');
            $table->unsignedBigInteger('referensi_id')->nullable()->after('referensi_tipe');

            $table->index(
                ['referensi_tipe', 'referensi_id'],
                'stok_movements_referensi_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('stok_movements', function (Blueprint $table) {
            $table->dropIndex('stok_movements_referensi_index');
            $table->dropColumn(['referensi_tipe', 'referensi_id']);
        });
    }
};