<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CooperativeRuleAcceptance extends Model
{
    protected $fillable = [
        'membership_id', 'cooperative_rule_version_id', 'user_id',
        'accepted_at', 'accepted_ip_hash',
    ];

    protected $casts = [
        'accepted_at' => 'datetime',
    ];
}
