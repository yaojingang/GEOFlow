<?php

namespace App\Services\CitySubsites;

use App\Models\ChinaRegion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class ChinaRegionImportService
{
    public function dataPath(): string
    {
        return database_path('data/china_regions_v1.json');
    }

    public function ensureSeeded(): int
    {
        if (! Schema::hasTable('china_regions')) {
            return 0;
        }

        if (ChinaRegion::query()->exists()) {
            return 0;
        }

        return $this->import();
    }

    public function import(?string $path = null): int
    {
        $file = $path ?? $this->dataPath();
        if (! is_file($file)) {
            throw new RuntimeException('China regions dataset file is missing: '.$file);
        }

        $decoded = json_decode((string) file_get_contents($file), true);
        if (! is_array($decoded) || ! is_array($decoded['regions'] ?? null)) {
            throw new RuntimeException('Invalid China regions dataset format.');
        }

        $now = now();
        $rows = [];
        foreach ($decoded['regions'] as $item) {
            if (! is_array($item) || empty($item['adcode']) || empty($item['default_slug'])) {
                continue;
            }

            $rows[] = [
                'adcode' => (string) $item['adcode'],
                'parent_adcode' => isset($item['parent_adcode']) ? (string) $item['parent_adcode'] : null,
                'province_adcode' => (string) $item['province_adcode'],
                'city_adcode' => isset($item['city_adcode']) ? (string) $item['city_adcode'] : null,
                'level' => (int) $item['level'],
                'region_kind' => (string) ($item['region_kind'] ?? 'county'),
                'name' => (string) $item['name'],
                'short_name' => (string) ($item['short_name'] ?? $item['name']),
                'province_short_name' => (string) ($item['province_short_name'] ?? ''),
                'pinyin' => (string) ($item['pinyin'] ?? ''),
                'pinyin_short' => (string) ($item['pinyin_short'] ?? ''),
                'default_slug' => (string) $item['default_slug'],
                'tier' => (int) ($item['tier'] ?? 4),
                'is_hk_mo_tw' => (bool) ($item['is_hk_mo_tw'] ?? false),
                'sort_order' => (int) ($item['sort_order'] ?? 0),
                'is_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $updateColumns = [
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
            'updated_at',
        ];

        DB::transaction(function () use ($rows, $updateColumns): void {
            foreach (array_chunk($rows, 400) as $chunk) {
                ChinaRegion::query()->upsert($chunk, ['adcode'], $updateColumns);
            }
        });

        return count($rows);
    }
}
