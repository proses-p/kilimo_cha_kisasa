<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CooperativeMembership extends Model
{
    protected $fillable = [
        'cooperative_id', 'user_id', 'status', 'role', 'requested_at',
        'decided_by', 'decided_at', 'decision_notes', 'left_at',
    ];

    protected $casts = [
        'requested_at' => 'datetime',
        'decided_at' => 'datetime',
        'left_at' => 'datetime',
    ];

    public function cooperative(): BelongsTo
    {
        return $this->belongsTo(Cooperative::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function acceptances(): HasMany
    {
        return $this->hasMany(CooperativeRuleAcceptance::class, 'membership_id');
    }
}
