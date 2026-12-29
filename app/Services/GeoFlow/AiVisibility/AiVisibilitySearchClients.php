<?php

namespace App\Services\GeoFlow\AiVisibility;

use App\Models\AiSourceProvider;
use RuntimeException;

/**
 * 按 provider_key 分发信源检索请求，屏蔽具体的搜索供应商实现。
 */
final class AiVisibilitySearchClients
{
    public function __construct(
        private readonly DoubaoSearchCustomClient $doubaoSearchCustomClient,
        private readonly TavilySearchClient $tavilySearchClient,
    ) {}

    /**
     * @param  array<string,mixed>  $options
     */
    public function search(AiSourceProvider $provider, string $query, array $options = []): AiVisibilityResult
    {
        $client = match ((string) $provider->provider_key) {
            AiSourceProvider::PROVIDER_DOUBAO_SEARCH_CUSTOM => $this->doubaoSearchCustomClient,
            AiSourceProvider::PROVIDER_TAVILY_SEARCH => $this->tavilySearchClient,
            default => throw new RuntimeException('unsupported_search_provider:'.$provider->provider_key),
        };

        return $client->search($provider, $query, $options);
    }
}
