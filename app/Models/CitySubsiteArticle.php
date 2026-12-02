<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class CitySubsiteArticle extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_HIDDEN = 'hidden';

    public const SOURCE_TASK_AUTO = 'task_auto';

    public const SOURCE_TASK_SYNC = 'task_sync';

    public const SOURCE_MANUAL = 'manual';

    protected $table = 'city_subsite_articles';

    protected $fillable = [
        'city_subsite_id',
        'article_id',
        'task_id',
        'source_type',
        'status',
        'custom_title',
        'custom_excerpt',
        'custom_content',
        'custom_keywords',
        'custom_meta_description',
        'title_localized_mode',
        'published_at',
    ];

    protected $attributes = [
        'source_type' => self::SOURCE_MANUAL,
        'status' => self::STATUS_PUBLISHED,
        'title_localized_mode' => 'as_is',
    ];

    protected function casts(): array
    {
        return [
            'city_subsite_id' => 'integer',
            'article_id' => 'integer',
            'task_id' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function subsite(): BelongsTo
    {
        return $this->belongsTo(CitySubsite::class, 'city_subsite_id');
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'article_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    public function hasOverrides(): bool
    {
        return filled($this->custom_title)
            || filled($this->custom_excerpt)
            || filled($this->custom_content)
            || filled($this->custom_keywords)
            || filled($this->custom_meta_description);
    }

    public function effectiveTitle(): string
    {
        if (filled($this->custom_title)) {
            return (string) $this->custom_title;
        }

        return (string) ($this->article?->title ?? '');
    }

    public function applyOverridesToArticle(Article $article): Article
    {
        if (filled($this->custom_title)) {
            $article->title = (string) $this->custom_title;
        }
        if (filled($this->custom_excerpt)) {
            $article->excerpt = (string) $this->custom_excerpt;
        }
        if (filled($this->custom_content)) {
            $article->content = (string) $this->custom_content;
        }
        if (filled($this->custom_keywords)) {
            $article->keywords = (string) $this->custom_keywords;
        }
        if (filled($this->custom_meta_description)) {
            $article->meta_description = (string) $this->custom_meta_description;
        }

        return $article;
    }
}
