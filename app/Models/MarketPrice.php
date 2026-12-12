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
        'currency',
        'supply_status',
        'price_date',
        'source',
    ];

    protected $casts = [
        'price_per_kg' => 'decimal:2',
        'price_date' => 'date:Y-m-d',
    ];
}
