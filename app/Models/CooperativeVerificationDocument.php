<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CooperativeVerificationDocument extends Model
{
    protected $fillable = [
        'cooperative_id', 'uploaded_by', 'document_type', 'title',
        'file_path', 'mime_type', 'file_size',
    ];

    public function cooperative(): BelongsTo
    {
        return $this->belongsTo(Cooperative::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
