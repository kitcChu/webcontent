<?php

namespace Kit\WebContent\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pluggable web search for the agent. Drivers: `tavily`, `zai`
 * (https://docs.z.ai/guides/tools/web-search). Set
 * `webcontent.search.provider` to one driver, several comma-separated
 * (results are merged and de-duplicated by URL), or `none` to run the agent
 * on model knowledge only.
 */
class WebSearcher
{
    /** @var array<int, string> */
    private const DRIVERS = ['tavily', 'zai'];

    private const SNIPPET_CHARS = 500;

    /**
     * Configured providers that also have an API key, in configured order.
     *
     * @return array<int, string>
     */
    public function providers(): array
    {
        $configured = collect(explode(',', (string) config('webcontent.search.provider', 'none')))
            ->map(fn ($p) => strtolower(trim((string) $p)))
            ->filter(fn ($p) => in_array($p, self::DRIVERS, true))
            ->unique()
            ->values();

        return $configured
            ->filter(fn ($p) => $this->key($p) !== '')
            ->values()
            ->all();
    }

    public function enabled(): bool
    {
        return $this->providers() !== [];
    }

    /**
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    public function search(string $query): array
    {
        $seen = [];
        $all = [];

        foreach ($this->providers() as $provider) {
            foreach ($this->{$provider}($query) as $result) {
                if ($result['url'] === '' || isset($seen[$result['url']])) {
                    continue; // no URL, or the same page found by two providers
                }
                $seen[$result['url']] = true;
                $all[] = $result;
            }
        }

        return $all;
    }

    /**
     * Run several queries and merge de-duplicated results.
     */
    public function searchAll(array $queries): array
    {
        $seen = [];
        $all = [];

        foreach ($queries as $query) {
            foreach ($this->search((string) $query) as $result) {
                if (isset($seen[$result['url']])) {
                    continue;
                }
                $seen[$result['url']] = true;
                $all[] = $result;
            }
        }

        return $all;
    }

    /**
     * Tavily — https://docs.tavily.com/documentation/api-reference/endpoint/search
     *
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    protected function tavily(string $query): array
    {
        $response = $this->client()->post('https://api.tavily.com/search', [
            'api_key' => $this->key('tavily'),
            'query' => $query,
            'search_depth' => (string) config('webcontent.search.tavily.search_depth', 'basic'),
            'max_results' => $this->maxResults(),
        ]);

        if ($response->failed()) {
            return $this->failed($response, 'tavily'); // research is best-effort; never abort the run over search
        }

        return collect($response->json('results', []))
            ->map(fn ($r) => $this->result($r['title'] ?? '', $r['url'] ?? '', $r['content'] ?? ''))
            ->values()
            ->all();
    }

    /**
     * Z.AI Web Search API — https://docs.z.ai/api-reference/tools/web-search
     *
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    protected function zai(string $query): array
    {
        $response = $this->client()
            ->withToken($this->key('zai'))
            ->post(rtrim((string) config('webcontent.search.zai.base_url', 'https://api.z.ai/api'), '/').'/paas/v4/web_search', array_filter([
                'search_engine' => (string) config('webcontent.search.zai.engine', 'search-prime'),
                'search_query' => $query,
                'count' => min(50, max(1, $this->maxResults())),
                'search_recency_filter' => (string) config('webcontent.search.zai.recency', 'noLimit'),
                'search_domain_filter' => implode(',', (array) config('webcontent.search.zai.domains', [])),
            ], fn ($v) => $v !== ''));

        if ($response->failed()) {
            return $this->failed($response, 'zai');
        }

        return collect($response->json('search_result', []))
            ->map(fn ($r) => $this->result($r['title'] ?? '', $r['link'] ?? '', $r['content'] ?? ''))
            ->values()
            ->all();
    }

    protected function client()
    {
        return Http::timeout($this->timeout());
    }

    /**
     * A dead key, exhausted quota (Z.AI: 429 code 1113) or outage would
     * otherwise be invisible — the agent just quietly gets fewer sources.
     */
    protected function failed($response, string $provider): array
    {
        $detail = json_encode($response->json()) ?? (string) $response->getBody();

        try {
            Log::warning('webcontent: web search provider failed', [
                'provider' => $provider,
                'status' => $response->status(),
                'response' => mb_substr($detail, 0, 300),
            ]);
        } catch (\Throwable) {
            // an unwritable log channel must not take the search down with it
        }

        return [];
    }

    protected function key(string $provider): string
    {
        $key = config("webcontent.search.{$provider}.api_key");

        // Legacy single-key setting (pre-drivers) was Tavily's.
        if ($key === null && $provider === 'tavily') {
            $key = config('webcontent.search.api_key');
        }

        return trim((string) $key);
    }

    protected function maxResults(): int
    {
        return (int) config('webcontent.search.max_results', 5);
    }

    protected function timeout(): int
    {
        return (int) config('webcontent.search.timeout', config('webcontent.ai.timeout', 120));
    }

    /** @return array{title: string, url: string, snippet: string} */
    protected function result(string $title, string $url, string $snippet): array
    {
        return [
            'title' => $title,
            'url' => $url,
            'snippet' => mb_substr($snippet, 0, self::SNIPPET_CHARS),
        ];
    }
}
