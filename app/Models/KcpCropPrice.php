<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KcpCropPrice extends Model
{
    protected $fillable = [
        'crop_name',
        'region',
        'farm_gate_price',
        'wholesale_price',
        'retail_price',
        'price_type',
        'recorded_at',
        'source_name',
        'weekly_change_percent',
    ];

    protected $casts = [
        'farm_gate_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'retail_price' => 'decimal:2',
        'recorded_at' => 'date:Y-m-d',
        'weekly_change_percent' => 'decimal:2',
    ];
}
