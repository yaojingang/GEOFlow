<?php

namespace App\Services\CitySubsites;

use App\Models\ChinaRegion;
use App\Models\CitySubsite;

final class CityTemplateVariableRenderer
{
    /**
     * Build template variables for a city subsite with smart municipality deduplication.
     *
     * @param  array<string,string>  $extra
     * @return array<string,string>
     */
    public function variables(CitySubsite $subsite, array $extra = []): array
    {
        $region = $subsite->region;
        $provinceName = '';
        $provinceShort = (string) ($region?->province_short_name ?? '');
        $parentCityName = '';
        $parentCityShort = '';

        if ($region instanceof ChinaRegion) {
            if ($region->level === ChinaRegion::LEVEL_DISTRICT && $region->city_adcode) {
                $parentCity = $region->relationLoaded('city')
                    ? $region->city
                    : ChinaRegion::query()->find($region->city_adcode);
                if ($parentCity instanceof ChinaRegion) {
                    $parentCityName = (string) $parentCity->name;
                    $parentCityShort = (string) $parentCity->short_name;
                }
            }

            $province = $region->relationLoaded('province')
                ? $region->province
                : ChinaRegion::query()->find($region->province_adcode);
            if ($province instanceof ChinaRegion) {
                $provinceName = (string) $province->name;
            }
        }

        $cityName = (string) ($region?->name ?? $subsite->slug);
        $cityShort = (string) ($region?->short_name ?? $cityName);

        // Smart deduplication: avoid "北京市北京市" or "江苏省苏州市苏州市"
        $provinceCity = $this->composeProvinceCity($provinceName, $parentCityName, $cityName);
        $provinceCityShort = $this->composeProvinceCity($provinceShort, $parentCityShort, $cityShort);

        $base = [
            'city' => $cityName,
            'city_short' => $cityShort,
            'province' => $provinceName !== '' ? $provinceName : $provinceShort,
            'province_short' => $provinceShort !== '' ? $provinceShort : $provinceName,
            'parent_city' => $parentCityName !== '' ? $parentCityName : $cityName,
            'parent_city_short' => $parentCityShort !== '' ? $parentCityShort : $cityShort,
            'province_city' => $provinceCity,
            'province_city_short' => $provinceCityShort,
            'city_slug' => (string) $subsite->slug,
            'city_hostname' => (string) $subsite->hostname,
        ];

        return array_replace($base, $extra);
    }

    /**
     * @param  array<string,string>  $variables
     */
    public function render(string $template, array $variables): string
    {
        if ($template === '' || ! str_contains($template, '{')) {
            return $template;
        }

        $replacements = [];
        foreach ($variables as $key => $value) {
            $replacements['{'.$key.'}'] = $value;
        }

        $rendered = strtr($template, $replacements);
        $rendered = preg_replace('/\s{2,}/u', ' ', $rendered) ?? $rendered;

        return trim($rendered);
    }

    /**
     * Render title template while cleaning dangling separators when optional tokens are empty.
     *
     * @param  array<string,string>  $variables
     */
    public function renderTitle(string $template, array $variables): string
    {
        $rendered = $this->render($template, $variables);
        $rendered = preg_replace('/\s*[-–—|·]\s*$/u', '', $rendered) ?? $rendered;
        $rendered = preg_replace('/^\s*[-–—|·]\s*/u', '', $rendered) ?? $rendered;

        return trim($rendered);
    }

    private function composeProvinceCity(string $province, string $parentCity, string $city): string
    {
        $parts = [];
        foreach ([$province, $parentCity, $city] as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }
            if (in_array($segment, $parts, true)) {
                continue;
            }
            $parts[] = $segment;
        }

        return implode('', $parts);
    }
}
