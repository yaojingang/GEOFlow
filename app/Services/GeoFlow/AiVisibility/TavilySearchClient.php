<?php

namespace App\Services\GeoFlow\AiVisibility;

use App\Models\AiSourceProvider;
use App\Support\GeoFlow\ApiKeyCrypto;
use RuntimeException;

final class TavilySearchClient
{
    public function __construct(
        private readonly ApiKeyCrypto $apiKeyCrypto,
        private readonly AiVisibilityHttpClientFactory $httpClientFactory,
        private readonly AiVisibilityResultNormalizer $normalizer,
    ) {}

    /**
     * @param  array<string,mixed>  $options
     */
    public function search(AiSourceProvider $provider, string $query, array $options = []): AiVisibilityResult
    {
        $query = trim($query);
        if ($query === '') {
            throw new RuntimeException('Tavily Search 查询词为空');
        }

        $endpoint = $this->endpoint($provider);
        $apiKey = $this->apiKey($provider);
        $payload = $this->buildPayload($query, $options);

        $startedAt = hrtime(true);
        $response = $this->httpClientFactory
            ->jsonRequest($apiKey)
            ->post($endpoint, $payload);
        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Tavily Search 请求失败：HTTP %d %s',
                $response->status(),
                trim($response->body())
            ));
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('Tavily Search 返回了非 JSON 结构');
        }

        return $this->normalizer->normalizeTavily($json, [
            'endpoint' => $endpoint,
            'payload' => $payload,
        ], $latencyMs);
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function buildPayload(string $query, array $options): array
    {
        $includeDomains = $this->stringList($options['sites'] ?? null);
        $excludeDomains = $this->stringList($options['block_hosts'] ?? null);

        return array_filter([
            'query' => $query,
            'topic' => 'general',
            'search_depth' => 'basic',
            'max_results' => max(1, min(20, (int) ($options['count'] ?? config('geoflow.ai_visibility.default_search_count', 10)))),
            'include_answer' => false,
            'include_raw_content' => (bool) ($options['need_content'] ?? true),
            'time_range' => $this->timeRange($options['time_range'] ?? ''),
            'include_domains' => $includeDomains !== [] ? $includeDomains : null,
            'exclude_domains' => $excludeDomains !== [] ? $excludeDomains : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * 将通用时间范围选项归一为 Tavily 接受的 day/week/month/year。
     */
    private function timeRange(mixed $value): string
    {
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return '';
        }

        return match (true) {
            in_array($normalized, ['day', 'd', 'oneday', '24h', '今日', '一天'], true) => 'day',
            in_array($normalized, ['week', 'w', 'oneweek', '一周', '本周'], true) => 'week',
            in_array($normalized, ['month', 'm', 'onemonth', '一个月', '本月'], true) => 'month',
            in_array($normalized, ['year', 'y', 'oneyear', '一年', '本年'], true) => 'year',
            default => '',
        };
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n,|]+/u', $value) ?: [];
        }
        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->filter(fn (mixed $item): bool => is_scalar($item) && trim((string) $item) !== '')
            ->map(fn (mixed $item): string => trim((string) $item))
            ->unique()
            ->values()
            ->all();
    }

    private function endpoint(AiSourceProvider $provider): string
    {
        $endpoint = trim((string) ($provider->endpoint_url ?? ''));
        if ($endpoint === '') {
            $endpoint = trim((string) config('geoflow.ai_visibility.tavily_search_endpoint', 'https://api.tavily.com/search'));
        }

        if ($endpoint === '') {
            throw new RuntimeException('Tavily Search Endpoint 为空');
        }

        return $endpoint;
    }

    private function apiKey(AiSourceProvider $provider): string
    {
        $apiKey = $this->apiKeyCrypto->decrypt((string) ($provider->getRawOriginal('api_key') ?? ''));
        if ($apiKey === '') {
            throw new RuntimeException('Tavily Search API Key 为空');
        }

        return $apiKey;
    }
}
