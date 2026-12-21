<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Cooperative extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'description', 'registration_number', 'region', 'district', 'village',
        'latitude', 'longitude', 'primary_crops', 'chairperson_name', 'chairperson_phone',
        'contact_email', 'contact_phone', 'proposed_membership_rules',
        'verification_status', 'verification_notes', 'submitted_by', 'verified_by',
        'verified_at', 'suspended_at',
        'address', 'cover_image_path', 'chairperson_title',
        'chairperson_signature_path', 'default_bag_weight_kg', 'development_fund_percent',
        'category', 'members_count', 'economic_activities', 'source',
    ];

    protected $casts = [
        'primary_crops' => 'array',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'verified_at' => 'datetime',
        'suspended_at' => 'datetime',
        'default_bag_weight_kg' => 'decimal:3',
        'development_fund_percent' => 'decimal:2',
        'members_count' => 'integer',
    ];

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CooperativeVerificationDocument::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CooperativeMembership::class);
    }

    public function officials(): HasMany
    {
        return $this->hasMany(CooperativeOfficial::class);
    }

    public function ruleVersions(): HasMany
    {
        return $this->hasMany(CooperativeRuleVersion::class);
    }

    public function currentRule(): HasOne
    {
        return $this->hasOne(CooperativeRuleVersion::class)
            ->latestOfMany('version');
    }

    public function verificationAudits(): HasMany
    {
        return $this->hasMany(CooperativeVerificationAudit::class);
    }
}
