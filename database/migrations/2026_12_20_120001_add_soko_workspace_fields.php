<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cooperatives', function (Blueprint $table) {
            $table->string('address', 255)->nullable();
            $table->string('cover_image_path', 255)->nullable();
            $table->string('chairperson_title', 100)->nullable();
            $table->string('chairperson_signature_path', 255)->nullable();
            $table->decimal('default_bag_weight_kg', 12, 3)->nullable();
            $table->decimal('development_fund_percent', 5, 2)->nullable();
        });

        Schema::create('transport_rates', function (Blueprint $table) {
            $table->id();
            $table->string('origin_region', 120);
            $table->string('destination_region', 120);
            $table->decimal('cost_per_bag', 14, 2);
            $table->decimal('cost_per_kg', 14, 4)->nullable();
            $table->unsignedInteger('transit_days')->default(1);
            $table->unsignedInteger('settlement_days')->default(7);
            $table->string('source', 150)->nullable();
            $table->timestamp('effective_at');
            $table->timestamps();
            $table->unique(['origin_region', 'destination_region', 'effective_at'], 'transport_rate_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_rates');
        Schema::table('cooperatives', function (Blueprint $table) {
            $table->dropColumn([
                'address',
                'cover_image_path',
                'chairperson_title',
                'chairperson_signature_path',
                'default_bag_weight_kg',
                'development_fund_percent',
            ]);
        });
    }
};
