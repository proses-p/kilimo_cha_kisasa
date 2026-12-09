<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_prices', function (Blueprint $table) {
            $table->id();
            $table->string('market_key', 160);
            $table->string('region', 120);
            $table->string('market', 180);
            $table->string('district', 120)->nullable();
            $table->string('crop', 60);
            $table->decimal('price_per_kg', 12, 2);
            $table->char('currency', 3)->default('TZS');
            $table->string('supply_status', 60)->default('Wastani');
            $table->date('price_date');
            $table->string('source', 80)->default('wfp');
            $table->timestamps();

            $table->unique(['market_key', 'crop', 'price_date'], 'market_prices_market_crop_date_unique');
            $table->index(['crop', 'price_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_prices');
    }
};
