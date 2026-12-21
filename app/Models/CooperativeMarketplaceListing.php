<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CooperativeMarketplaceListing extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'cooperative_id', 'inventory_id', 'created_by', 'title', 'product',
        'variety', 'quantity', 'unit', 'quality', 'harvest_period_start',
        'harvest_period_end', 'asking_price', 'currency', 'price_unit',
        'region', 'district', 'delivery_options', 'description', 'status',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'asking_price' => 'decimal:2',
        'harvest_period_start' => 'date',
        'harvest_period_end' => 'date',
    ];

    public function cooperative()
    {
        return $this->belongsTo(Cooperative::class);
    }
}
