<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HarvestListing extends Model
{
    protected $table = 'harvest_listings';

    public $timestamps = false;

    protected $fillable = [
        'farmer_id',
        'farmer_name',
        'farmer_phone',
        'is_verified',
        'crop_name',
        'category',
        'quantity_tons',
        'quantity_bags_100kg',
        'price_per_kg',
        'region',
        'district',
        'ward_or_village',
        'harvest_date',
        'image_url',
        'description',
        'status',
    ];

    protected $casts = [
        'is_verified' => 'boolean',
        'quantity_tons' => 'decimal:3',
        'quantity_bags_100kg' => 'decimal:2',
        'price_per_kg' => 'decimal:2',
        'harvest_date' => 'date:Y-m-d',
        'created_at' => 'datetime',
    ];

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(HarvestOrder::class, 'listing_id');
    }
}
