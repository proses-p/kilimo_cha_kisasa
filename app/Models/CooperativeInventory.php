<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CooperativeInventory extends Model
{
    protected $fillable = [
        'cooperative_id', 'product', 'variety', 'unit', 'quality',
        'contributed_quantity', 'verified_quantity', 'available_quantity',
        'reserved_quantity', 'sold_quantity',
    ];

    protected $casts = [
        'contributed_quantity' => 'decimal:3',
        'verified_quantity' => 'decimal:3',
        'available_quantity' => 'decimal:3',
        'reserved_quantity' => 'decimal:3',
        'sold_quantity' => 'decimal:3',
    ];
}
