<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChinaRegion extends Model
{
    public const LEVEL_PROVINCE = 1;

    public const LEVEL_CITY = 2;

    public const LEVEL_DISTRICT = 3;

    protected $table = 'china_regions';

    protected $primaryKey = 'adcode';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'adcode',
        'parent_adcode',
        'province_adcode',
        'city_adcode',
        'level',
        'region_kind',
        'name',
        'short_name',
        'province_short_name',
        'pinyin',
        'pinyin_short',
        'default_slug',
        'tier',
        'is_hk_mo_tw',
        'sort_order',
        'is_enabled',
    ];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'tier' => 'integer',
            'is_hk_mo_tw' => 'boolean',
            'sort_order' => 'integer',
            'is_enabled' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_adcode', 'adcode');
    }

    public function province(): BelongsTo
    {
        return $this->belongsTo(self::class, 'province_adcode', 'adcode');
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(self::class, 'city_adcode', 'adcode');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_adcode', 'adcode')->orderBy('sort_order');
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true);
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeSelectableSubsiteNodes(Builder $query): Builder
    {
        return $query->where('is_enabled', true)->whereIn('level', [self::LEVEL_CITY, self::LEVEL_DISTRICT]);
    }

    public function kindLabel(): string
    {
        return match ($this->region_kind) {
            'province' => '省',
            'municipality' => '直辖市',
            'autonomous_region' => '自治区',
            'sar' => '特别行政区',
            'taiwan' => '台湾省',
            'municipality_city' => '直辖市',
            'prefecture_city' => '地级市',
            'autonomous_prefecture' => '自治州',
            'prefecture' => '地区',
            'league' => '盟',
            'province_direct' => '省直辖',
            'taiwan_city' => '城市',
            'county_city' => '县级市',
            'county' => '县',
            'autonomous_county' => '自治县',
            'banner' => '旗',
            'district' => '市辖区',
            default => '区域',
        };
    }

    public function scopeMatchingSubsites(Builder $query, string $search): Builder
    {
        $like = '%'.mb_strtolower($search, 'UTF-8').'%';

        return $query
            ->selectableSubsiteNodes()
            ->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(short_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(pinyin) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(pinyin_short) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(default_slug) LIKE ?', [$like])
                    ->orWhere('adcode', 'like', $like);
            });
    }
}
