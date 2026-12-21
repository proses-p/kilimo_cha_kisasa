<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CooperativeOfficial extends Model
{
    protected $fillable = [
        'cooperative_id', 'membership_id', 'user_id', 'role', 'status',
        'appointed_by', 'appointed_at', 'ended_at',
    ];

    protected $casts = [
        'appointed_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function cooperative(): BelongsTo
    {
        return $this->belongsTo(Cooperative::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(CooperativeMembership::class, 'membership_id');
    }
}
