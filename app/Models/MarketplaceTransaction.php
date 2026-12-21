<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketplaceTransaction extends Model
{
    protected $fillable = [
        'purchase_request_id', 'listing_id', 'cooperative_id', 'buyer_profile_id',
        'agreed_quantity', 'unit', 'agreed_price', 'currency', 'gross_amount',
        'transport_cost', 'other_expenses', 'cooperative_deduction',
        'distributable_amount', 'status', 'confirmed_at',
    ];

    protected $casts = [
        'agreed_quantity' => 'decimal:3',
        'agreed_price' => 'decimal:2',
        'gross_amount' => 'decimal:2',
        'transport_cost' => 'decimal:2',
        'other_expenses' => 'decimal:2',
        'cooperative_deduction' => 'decimal:2',
        'distributable_amount' => 'decimal:2',
        'confirmed_at' => 'datetime',
    ];
}
