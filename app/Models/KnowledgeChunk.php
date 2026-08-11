<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class KnowledgeChunk extends Model
{
    use HasFactory;

    protected $fillable = [
        'knowledge_document_id',
        'content',
        'chunk_index'
    ];

    public function document()
    {
        return $this->belongsTo(KnowledgeDocument::class);
    }
}
