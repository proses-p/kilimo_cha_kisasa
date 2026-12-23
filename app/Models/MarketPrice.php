<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketPrice extends Model
{
    protected $fillable = [
        'market_key',
        'region',
        'market',
        'district',
        'latitude',
        'longitude',
        'crop',
        'price_per_kg',
        'farm_gate_price',
        'wholesale_price',
        'retail_price',
        'price_type',
        'currency',
        'supply_status',
        'price_date',
        'recorded_at',
        'source',
        'source_name',
        'weekly_change_percent',
    ];

    protected $casts = [
        'price_per_kg' => 'decimal:2',
        'farm_gate_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'retail_price' => 'decimal:2',
        'price_date' => 'date:Y-m-d',
        'recorded_at' => 'date:Y-m-d',
        'weekly_change_percent' => 'decimal:2',
    ];
}
