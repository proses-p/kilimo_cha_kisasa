<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BuyerProfile extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id', 'business_name', 'registration_number', 'contact_person',
        'business_category', 'region', 'district', 'address', 'phone', 'email',
        'commodities', 'verification_status', 'verification_notes',
        'verified_by', 'verified_at',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function purchaseRequests(): HasMany
    {
        return $this->hasMany(BuyerPurchaseRequest::class);
    }
}
