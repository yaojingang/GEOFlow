<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiButlerSession extends Model
{
    protected $table = 'ai_butler_sessions';

    protected $primaryKey = 'conversation_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'conversation_id',
        'admin_id',
        'format_version',
        'revision',
        'harness_boot_id',
        'active_project_id',
        'header_json',
        'last_seq',
        'last_event_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'admin_id' => 'integer',
            'format_version' => 'integer',
            'revision' => 'integer',
            'active_project_id' => 'integer',
            'header_json' => 'array',
            'last_seq' => 'integer',
            'last_event_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id', 'id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'admin_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AiButlerSessionEvent::class, 'conversation_id', 'conversation_id');
    }
}
