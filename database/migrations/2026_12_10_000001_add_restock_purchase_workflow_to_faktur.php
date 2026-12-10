<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faktur', function (Blueprint $table) {
            $table->string('status', 20)->default('confirmed');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('restock_plan_id')
                ->nullable()
                ->constrained('restock_plans')
                ->nullOnDelete();
        });

        Schema::table('detail_faktur', function (Blueprint $table) {
            $table->foreignId('restock_plan_item_id')
                ->nullable()
                ->constrained('restock_plan_items')
                ->nullOnDelete();
            $table->index('restock_plan_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('detail_faktur', function (Blueprint $table) {
            $table->dropForeign(['restock_plan_item_id']);
            $table->dropIndex(['restock_plan_item_id']);
            $table->dropColumn('restock_plan_item_id');
        });

        Schema::table('faktur', function (Blueprint $table) {
            $table->dropForeign(['restock_plan_id']);
            $table->dropColumn(['restock_plan_id', 'cancelled_at', 'confirmed_at', 'status']);
        });
    }
};
