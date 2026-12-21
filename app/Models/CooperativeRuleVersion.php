<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CooperativeRuleVersion extends Model
{
    protected $fillable = [
        'cooperative_id', 'created_by', 'version', 'title', 'rules', 'effective_at',
    ];

    protected $casts = [
        'effective_at' => 'datetime',
    ];

    public function cooperative(): BelongsTo
    {
        return $this->belongsTo(Cooperative::class);
    }

    public function acceptances(): HasMany
    {
        return $this->hasMany(CooperativeRuleAcceptance::class);
    }
}
