<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BuyerPurchaseRequest extends Model
{
    protected $fillable = [
        'buyer_profile_id', 'listing_id', 'cooperative_id', 'product',
        'requested_quantity', 'unit', 'quality', 'proposed_price', 'currency',
        'delivery_location', 'preferred_delivery_date', 'requirements',
        'counter_quantity', 'counter_price', 'status', 'status_notes',
    ];

    protected $casts = [
        'requested_quantity' => 'decimal:3',
        'proposed_price' => 'decimal:2',
        'counter_quantity' => 'decimal:3',
        'counter_price' => 'decimal:2',
        'preferred_delivery_date' => 'date',
    ];

    public function buyerProfile()
    {
        return $this->belongsTo(BuyerProfile::class);
    }

    public function listing()
    {
        return $this->belongsTo(CooperativeMarketplaceListing::class, 'listing_id');
    }
}
