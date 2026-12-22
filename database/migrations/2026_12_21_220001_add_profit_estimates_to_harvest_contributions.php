<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('harvest_contributions', function (Blueprint $table) {
            if (! Schema::hasColumn('harvest_contributions', 'recommended_market')) {
                $table->string('recommended_market', 180)->nullable()->after('status');
            }
            if (! Schema::hasColumn('harvest_contributions', 'estimated_profit_per_bag')) {
                $table->decimal('estimated_profit_per_bag', 12, 2)->nullable()->after('recommended_market');
            }
            if (! Schema::hasColumn('harvest_contributions', 'estimated_total_payout')) {
                $table->decimal('estimated_total_payout', 12, 2)->nullable()->after('estimated_profit_per_bag');
            }
        });
    }

    public function down(): void
    {
        Schema::table('harvest_contributions', function (Blueprint $table) {
            $columns = array_values(array_filter([
                'recommended_market',
                'estimated_profit_per_bag',
                'estimated_total_payout',
            ], fn ($column) => Schema::hasColumn('harvest_contributions', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
