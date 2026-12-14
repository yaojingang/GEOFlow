<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AiButlerInteraction extends Model
{
    public const KIND_QUESTION = 'question';

    public const KIND_PLAN_REVIEW = 'plan_review';

    public const KIND_APPROVAL = 'approval';

    public const KIND_PROTECTED_ACTION = 'protected_action';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_ANSWERED = 'answered';

    public const STATUS_EXPIRED = 'expired';

    protected $table = 'ai_butler_interactions';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'conversation_id',
        'admin_id',
        'kind',
        'status',
        'harness_boot_id',
        'tool_name',
        'action_name',
        'title',
        'summary',
        'payload',
        'parameter_digest',
        'target_digest',
        'decision_payload',
        'resolved_at',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'admin_id' => 'integer',
            'payload' => 'array',
            'decision_payload' => 'array',
            'resolved_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AiConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id', 'id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING && ! $this->isExpired();
    }
}
