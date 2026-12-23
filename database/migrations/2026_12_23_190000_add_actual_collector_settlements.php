<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('collection_batches')) {
            Schema::create('collection_batches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('cooperative_id')->constrained()->cascadeOnDelete();
                $table->foreignId('collector_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('crop_type', 120);
                $table->decimal('total_bags', 14, 3)->default(0);
                $table->decimal('total_weight_kg', 16, 3);
                $table->string('destination_market', 180);
                $table->decimal('actual_selling_price_per_kg', 12, 2);
                $table->decimal('actual_transport_cost_total', 16, 2)->default(0);
                $table->decimal('membership_and_other_deductions_total', 16, 2)->default(0);
                $table->decimal('gross_revenue', 16, 2);
                $table->decimal('net_profit_total', 16, 2);
                $table->date('payout_date')->nullable();
                $table->string('status', 30)->default('collecting');
                $table->timestamps();

                $table->index(['cooperative_id', 'status', 'created_at']);
            });
        }

        Schema::table('harvest_contributions', function (Blueprint $table) {
            if (! Schema::hasColumn('harvest_contributions', 'is_verified_at_center')) {
                $table->boolean('is_verified_at_center')->default(false);
            }
            if (! Schema::hasColumn('harvest_contributions', 'verified_weight_kg')) {
                $table->decimal('verified_weight_kg', 10, 2)->nullable();
            }
            if (! Schema::hasColumn('harvest_contributions', 'actual_selling_price_per_kg')) {
                $table->decimal('actual_selling_price_per_kg', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('harvest_contributions', 'actual_transport_cost')) {
                $table->decimal('actual_transport_cost', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('harvest_contributions', 'actual_deductions')) {
                $table->decimal('actual_deductions', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('harvest_contributions', 'actual_net_profit')) {
                $table->decimal('actual_net_profit', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('harvest_contributions', 'settlement_status')) {
                $table->string('settlement_status', 30)->default('estimated');
            }
            if (! Schema::hasColumn('harvest_contributions', 'collection_batch_id')) {
                $table->foreignId('collection_batch_id')
                    ->nullable()
                    ->constrained('collection_batches')
                    ->nullOnDelete();
            }
            $table->index(
                ['cooperative_id', 'product', 'is_verified_at_center', 'settlement_status'],
                'harvest_contributions_center_settlement_index',
            );
            $table->index('collection_batch_id', 'harvest_contributions_collection_batch_index');
        });
    }

    public function down(): void
    {
        Schema::table('harvest_contributions', function (Blueprint $table) {
            $table->dropIndex('harvest_contributions_center_settlement_index');
            $table->dropIndex('harvest_contributions_collection_batch_index');
            if (Schema::hasColumn('harvest_contributions', 'collection_batch_id')) {
                $table->dropConstrainedForeignId('collection_batch_id');
            }

            $columns = array_values(array_filter([
                'is_verified_at_center',
                'verified_weight_kg',
                'actual_selling_price_per_kg',
                'actual_transport_cost',
                'actual_deductions',
                'actual_net_profit',
                'settlement_status',
            ], fn ($column) => Schema::hasColumn('harvest_contributions', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Schema::dropIfExists('collection_batches');
    }
};
