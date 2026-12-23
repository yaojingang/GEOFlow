<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 一次有理由、有责任人、绑定正文版本的人工放行。 */
class ArticleAiQualityRelease extends Model
{
    public const LEVEL_REVIEWER = 'reviewer';

    public const LEVEL_ELEVATED = 'elevated';

    protected $fillable = [
        'article_id',
        'task_id',
        'article_ai_quality_check_id',
        'carried_from_id',
        'level',
        'blocker_code',
        'content_hash',
        'decision',
        'score',
        'acknowledged',
        'reason',
        'admin_id',
        'admin_name',
        'api_token_id',
        'used_at',
        'revoked_at',
        'revoked_reason',
    ];

    protected function casts(): array
    {
        return [
            'article_id' => 'integer',
            'task_id' => 'integer',
            'article_ai_quality_check_id' => 'integer',
            'carried_from_id' => 'integer',
            'score' => 'integer',
            'acknowledged' => 'array',
            'admin_id' => 'integer',
            'api_token_id' => 'integer',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function check(): BelongsTo
    {
        return $this->belongsTo(ArticleAiQualityCheck::class, 'article_ai_quality_check_id');
    }
}
