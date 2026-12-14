<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HarvestOrder extends Model
{
    protected $table = 'harvest_orders';

    public $timestamps = false;

    protected $fillable = [
        'buyer_id',
        'listing_id',
        'buyer_name',
        'buyer_phone',
        'buyer_region',
        'requested_tons',
        'offered_price_per_kg',
        'total_amount',
        'notes',
        'status',
    ];

    protected $casts = [
        'requested_tons' => 'decimal:3',
        'offered_price_per_kg' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function listing(): BelongsTo
    {
        return $this->belongsTo(HarvestListing::class, 'listing_id');
    }
}
