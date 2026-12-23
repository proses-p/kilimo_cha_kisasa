<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollectionBatch extends Model
{
    protected $fillable = [
        'cooperative_id',
        'collector_id',
        'crop_type',
        'total_bags',
        'total_weight_kg',
        'destination_market',
        'actual_selling_price_per_kg',
        'actual_transport_cost_total',
        'membership_and_other_deductions_total',
        'gross_revenue',
        'net_profit_total',
        'payout_date',
        'status',
    ];

    protected $casts = [
        'total_bags' => 'decimal:3',
        'total_weight_kg' => 'decimal:3',
        'actual_selling_price_per_kg' => 'decimal:2',
        'actual_transport_cost_total' => 'decimal:2',
        'membership_and_other_deductions_total' => 'decimal:2',
        'gross_revenue' => 'decimal:2',
        'net_profit_total' => 'decimal:2',
        'payout_date' => 'date',
    ];

    public function cooperative(): BelongsTo
    {
        return $this->belongsTo(Cooperative::class);
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collector_id');
    }

    public function contributions(): HasMany
    {
        return $this->hasMany(HarvestContribution::class);
    }
}
