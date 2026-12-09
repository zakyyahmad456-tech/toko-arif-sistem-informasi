<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nota', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('faktur', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('detail_nota', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('detail_faktur', function (Blueprint $table) {
            $table->softDeletes();
        });

        Schema::table('stok_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('dibalik_dari_id')
                ->nullable()
                ->unique('stok_movements_dibalik_dari_unique');

            $table->foreign('dibalik_dari_id', 'stok_movements_dibalik_dari_foreign')
                ->references('id')
                ->on('stok_movements')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $hasCancellationHistory = DB::table('stok_movements')
            ->whereNotNull('dibalik_dari_id')
            ->exists()
            || DB::table('nota')->whereNotNull('deleted_at')->exists()
            || DB::table('faktur')->whereNotNull('deleted_at')->exists()
            || DB::table('detail_nota')->whereNotNull('deleted_at')->exists()
            || DB::table('detail_faktur')->whereNotNull('deleted_at')->exists();

        if ($hasCancellationHistory) {
            throw new LogicException(
                'This migration cannot be rolled back after cancellation history has been recorded.'
            );
        }

        Schema::table('stok_movements', function (Blueprint $table) {
            $table->dropForeign('stok_movements_dibalik_dari_foreign');
            $table->dropUnique('stok_movements_dibalik_dari_unique');
            $table->dropColumn('dibalik_dari_id');
        });

        Schema::table('detail_faktur', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        Schema::table('detail_nota', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        Schema::table('faktur', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        Schema::table('nota', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
