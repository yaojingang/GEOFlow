<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiButlerSessionEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_butler_session_events';

    protected $fillable = [
        'conversation_id',
        'seq',
        'event_type',
        'ignorable',
        'payload',
        'occurred_at',
        'created_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'ignorable' => 'boolean',
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiButlerSession::class, 'conversation_id', 'conversation_id');
    }
}
