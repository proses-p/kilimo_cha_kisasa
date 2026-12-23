<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_prices', function (Blueprint $table) {
            $table->decimal('farm_gate_price', 12, 2)->nullable();
            $table->decimal('wholesale_price', 12, 2)->nullable();
            $table->decimal('retail_price', 12, 2)->nullable();
            $table->string('price_type', 20)->default('wholesale');
            $table->date('recorded_at')->nullable();
            $table->string('source_name')->nullable();
            $table->decimal('weekly_change_percent', 6, 2)->nullable();
            $table->index(['crop', 'region', 'price_type', 'recorded_at'], 'market_prices_tier_history_idx');
        });

        DB::table('market_prices')
            ->whereNull('wholesale_price')
            ->update([
                'wholesale_price' => DB::raw('price_per_kg'),
                'recorded_at' => DB::raw('price_date'),
                'source_name' => DB::raw('source'),
            ]);

        Schema::create('kcp_crop_prices', function (Blueprint $table) {
            $table->id();
            $table->string('crop_name', 60);
            $table->string('region', 120);
            $table->decimal('farm_gate_price', 12, 2)->nullable();
            $table->decimal('wholesale_price', 12, 2)->nullable();
            $table->decimal('retail_price', 12, 2)->nullable();
            $table->string('price_type', 20)->default('wholesale');
            $table->date('recorded_at');
            $table->string('source_name')->nullable();
            $table->decimal('weekly_change_percent', 6, 2)->nullable();
            $table->timestamps();

            $table->unique(
                ['crop_name', 'region', 'price_type', 'recorded_at'],
                'kcp_crop_prices_weekly_unique'
            );
            $table->index(['crop_name', 'recorded_at'], 'kcp_crop_prices_crop_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kcp_crop_prices');

        Schema::table('market_prices', function (Blueprint $table) {
            $table->dropIndex('market_prices_tier_history_idx');
            $table->dropColumn([
                'farm_gate_price',
                'wholesale_price',
                'retail_price',
                'price_type',
                'recorded_at',
                'source_name',
                'weekly_change_percent',
            ]);
        });
    }
};
