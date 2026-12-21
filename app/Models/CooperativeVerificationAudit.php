<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CooperativeVerificationAudit extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'cooperative_id', 'actor_id', 'from_status', 'to_status', 'notes', 'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
