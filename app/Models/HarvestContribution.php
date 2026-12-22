<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class HarvestContribution extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'cooperative_id', 'farmer_id', 'product', 'variety', 'quantity', 'unit',
        'bag_weight_kg', 'verified_quantity', 'quality', 'harvest_date',
        'harvest_location', 'photo_path', 'notes', 'status', 'verified_by',
        'verified_at', 'verification_notes',
        'recommended_market', 'estimated_profit_per_bag', 'estimated_total_payout',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'bag_weight_kg' => 'decimal:3',
        'verified_quantity' => 'decimal:3',
        'harvest_date' => 'date',
        'verified_at' => 'datetime',
        'estimated_profit_per_bag' => 'decimal:2',
        'estimated_total_payout' => 'decimal:2',
    ];

    public function cooperative(): BelongsTo
    {
        return $this->belongsTo(Cooperative::class);
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(HarvestContributionAudit::class, 'contribution_id');
    }
}
