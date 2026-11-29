<?php

namespace Kit\WebContent\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Kit\WebContent\Services\WebSearcher;
use Kit\WebContent\Tests\TestCase;

class WebSearcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webcontent.search.provider' => 'none',
            'webcontent.search.api_key' => null,
            'webcontent.search.tavily.api_key' => null,
            'webcontent.search.zai.api_key' => null,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function disabled_without_provider_or_key(): void
    {
        config(['webcontent.search.provider' => 'tavily', 'webcontent.search.tavily.api_key' => null]);
        $this->assertFalse(app(WebSearcher::class)->enabled());

        config(['webcontent.search.provider' => 'zai', 'webcontent.search.zai.api_key' => 'zai-key']);
        $this->assertTrue(app(WebSearcher::class)->enabled());

        config(['webcontent.search.provider' => 'bing', 'webcontent.search.tavily.api_key' => 'k']);
        $this->assertFalse(app(WebSearcher::class)->enabled(), 'unknown provider');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function legacy_single_api_key_still_enables_tavily(): void
    {
        config([
            'webcontent.search.provider' => 'tavily',
            'webcontent.search.api_key' => 'legacy-key',
        ]);

        $this->assertSame(['tavily'], app(WebSearcher::class)->providers());

        Http::fake(['api.tavily.com/*' => Http::response(['results' => [
            ['title' => 'Rates 2026', 'url' => 'https://example.org/rates', 'content' => str_repeat('x', 700)],
        ]])]);

        $results = app(WebSearcher::class)->search('rates');

        Http::assertSent(fn ($request) => $request['api_key'] === 'legacy-key'
            && $request['query'] === 'rates'
            && $request['max_results'] === 5);

        $this->assertSame('https://example.org/rates', $results[0]['url']);
        $this->assertSame(500, mb_strlen($results[0]['snippet']), 'snippets are capped');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function zai_driver_calls_the_web_search_endpoint(): void
    {
        config([
            'webcontent.search.provider' => 'zai',
            'webcontent.search.zai.api_key' => 'zai-key',
            'webcontent.search.max_results' => 3,
            'webcontent.search.zai.recency' => 'oneYear',
            'webcontent.search.zai.domains' => ['www.gov.hk', 'www.gov.uk'],
        ]);

        Http::fake(['api.z.ai/*' => Http::response([
            'created' => 1748261757,
            'id' => 'req-1',
            'request_id' => 'req-1',
            'search_result' => [
                [
                    'title' => 'Immigration arrangements',
                    'content' => 'Visa rules updated.',
                    'link' => 'https://www.gov.hk/en/residents/immigration',
                    'media' => 'GovHK',
                    'icon' => 'https://icon',
                    'refer' => 'ref_1',
                    'publish_date' => '2026-03-01',
                ],
                ['title' => 'No link', 'content' => 'Ignored.', 'link' => ''],
            ],
        ])]);

        $results = app(WebSearcher::class)->search('HK visa rules 2026');

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.z.ai/api/paas/v4/web_search'
                && $request->header('Authorization.0') === 'Bearer zai-key'
                && $request['search_engine'] === 'search-prime'
                && $request['search_query'] === 'HK visa rules 2026'
                && $request['count'] === 3
                && $request['search_recency_filter'] === 'oneYear'
                && $request['search_domain_filter'] === 'www.gov.hk,www.gov.uk';
        });

        $this->assertCount(1, $results, 'results without a link are dropped');
        $this->assertSame([
            'title' => 'Immigration arrangements',
            'url' => 'https://www.gov.hk/en/residents/immigration',
            'snippet' => 'Visa rules updated.',
        ], $results[0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function zai_request_omits_optional_filters_when_not_configured(): void
    {
        config(['webcontent.search.provider' => 'zai', 'webcontent.search.zai.api_key' => 'k']);
        Http::fake(['api.z.ai/*' => Http::response(['search_result' => []])]);

        app(WebSearcher::class)->search('q');

        Http::assertSent(fn ($request) => !array_key_exists('search_domain_filter', $request->data())
            && $request['search_recency_filter'] === 'noLimit');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function several_providers_are_merged_and_deduplicated_by_url(): void
    {
        config([
            'webcontent.search.provider' => 'tavily, zai , tavily',
            'webcontent.search.tavily.api_key' => 'tavily-key',
            'webcontent.search.zai.api_key' => 'zai-key',
        ]);

        $this->assertSame(['tavily', 'zai'], app(WebSearcher::class)->providers());

        Http::fake([
            'api.tavily.com/*' => Http::response(['results' => [
                ['title' => 'T1', 'url' => 'https://example.org/a', 'content' => 'a'],
                ['title' => 'T2', 'url' => 'https://example.org/b', 'content' => 'b'],
            ]]),
            'api.z.ai/*' => Http::response(['search_result' => [
                ['title' => 'Z1', 'link' => 'https://example.org/b', 'content' => 'b again'],
                ['title' => 'Z2', 'link' => 'https://example.org/c', 'content' => 'c'],
            ]]),
        ]);

        $results = app(WebSearcher::class)->search('q');

        $this->assertSame(['https://example.org/a', 'https://example.org/b', 'https://example.org/c'], array_column($results, 'url'));
        $this->assertSame('T2', $results[1]['title'], 'first provider to find a page wins');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_failing_provider_is_skipped_and_the_others_still_answer(): void
    {
        config([
            'webcontent.search.provider' => 'tavily,zai',
            'webcontent.search.tavily.api_key' => 'tavily-key',
            'webcontent.search.zai.api_key' => 'zai-key',
        ]);

        Http::fake([
            'api.tavily.com/*' => Http::response(['error' => 'boom'], 500),
            'api.z.ai/*' => Http::response(['search_result' => [
                ['title' => 'Z1', 'link' => 'https://example.org/c', 'content' => 'c'],
            ]]),
        ]);

        $results = app(WebSearcher::class)->search('q');

        $this->assertSame(['https://example.org/c'], array_column($results, 'url'));

        // …but not silently: the failure is logged with the provider and status.
        $log = file_get_contents(storage_path('logs/laravel.log'));
        $this->assertStringContainsString('web search provider failed', $log);
        $this->assertMatchesRegularExpression('/"provider":"tavily".*"status":500/s', $log);
    }

    // ---------------------------------------------------------------- zai-mcp

    /** @var array<int, \Illuminate\Http\Client\Request> JSON-RPC requests made, in order */
    protected array $mcpCalls = [];

    /**
     * Route JSON-RPC methods to canned responses, recording requests in
     * $this->mcpCalls. Non-MCP requests (e.g. Tavily) fall through to $other.
     */
    protected function fakeZaiMcp($toolsCall, ?callable $other = null): void
    {
        $this->mcpCalls = [];
        Http::fake(['*' => function ($request) use ($toolsCall, $other) {
            if (! str_contains($request->url(), '/mcp/web_search_prime/')) {
                return $other ? $other($request) : $this->fail('unexpected request: '.$request->url());
            }

            $this->mcpCalls[] = $request;
            $method = $request['method'] ?? null;

            return match ($method) {
                'initialize' => Http::response(
                    "id:1\nevent:message\ndata:{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"protocolVersion\":\"2024-11-05\",\"serverInfo\":{\"name\":\"mcp-web-search-prime\"}}}\n\n",
                    200, ['Content-Type' => 'text/event-stream', 'Mcp-Session-Id' => 'sess-123'])
                ,
                'notifications/initialized' => Http::response('', 202),
                'tools/call' => $toolsCall,
                default => $this->fail('unexpected request: '.$request->url()),
            };
        }]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function zai_mcp_driver_runs_the_handshake_and_maps_double_encoded_results(): void
    {
        config([
            'webcontent.search.provider' => 'zai-mcp',
            'webcontent.search.zai.api_key' => 'zai-key',
            'webcontent.search.max_results' => 2,
            'webcontent.search.zai.location' => 'us',
        ]);

        $items = [
            ['title' => 'UK Self Storage Market', 'link' => 'https://example.org/a', 'content' => 'Market size grew.', 'refer' => 'ref_1'],
            ['title' => 'Pricing 2026', 'link' => 'https://example.org/b', 'content' => '£0.66 per sq ft.', 'refer' => 'ref_2'],
            ['title' => 'Beyond max_results', 'link' => 'https://example.org/c', 'content' => 'Dropped.'],
        ];
        $this->fakeZaiMcp(Http::response(json_encode([
            'jsonrpc' => '2.0', 'id' => 1,
            'result' => ['content' => [['type' => 'text', 'text' => json_encode($items)]], 'isError' => false],
        ])));
        $calls = &$this->mcpCalls;

        $results = app(WebSearcher::class)->search('UK self storage prices');

        $this->assertSame([
            ['title' => 'UK Self Storage Market', 'url' => 'https://example.org/a', 'snippet' => 'Market size grew.'],
            ['title' => 'Pricing 2026', 'url' => 'https://example.org/b', 'snippet' => '£0.66 per sq ft.'],
        ], $results, 'MCP has no count argument — sliced to max_results');

        $urls = array_map(fn ($r) => $r->url(), $calls);
        $this->assertSame(array_fill(0, 3, 'https://api.z.ai/api/mcp/web_search_prime/mcp'), $urls);

        $this->assertSame('initialize', $calls[0]['method']);
        $this->assertSame('{}', json_encode($calls[0]['params']['capabilities']), 'capabilities must be an object, not []');
        $this->assertSame('Bearer zai-key', $calls[0]->header('Authorization.0'));
        $this->assertArrayNotHasKey('Mcp-Session-Id', $calls[0]->headers());

        $this->assertSame('notifications/initialized', $calls[1]['method']);
        $this->assertSame('sess-123', $calls[1]->header('Mcp-Session-Id.0'));

        $this->assertSame('tools/call', $calls[2]['method']);
        $this->assertSame('web_search_prime', $calls[2]['params']['name']);
        $this->assertSame('UK self storage prices', $calls[2]['params']['arguments']['search_query']);
        $this->assertSame('us', $calls[2]['params']['arguments']['location']);
        $this->assertStringContainsString('text/event-stream', $calls[2]->header('Accept.0'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function zai_mcp_is_error_results_are_logged_and_skipped(): void
    {
        config([
            'webcontent.search.provider' => 'tavily,zai-mcp',
            'webcontent.search.tavily.api_key' => 'tvly-key',
            'webcontent.search.zai.api_key' => 'zai-key',
        ]);

        $this->fakeZaiMcp(
            Http::response(json_encode([
                'jsonrpc' => '2.0', 'id' => 1,
                'result' => ['content' => [['type' => 'text', 'text' => 'MCP error -429: {"error":{"code":"1113","message":"Insufficient balance or no resource package. Please recharge."}}']], 'isError' => true],
            ])),
            fn () => Http::response(['results' => [['title' => 'T', 'url' => 'https://example.org/t', 'content' => 'S']]]),
        );

        $results = app(WebSearcher::class)->search('q');

        $this->assertSame('https://example.org/t', $results[0]['url'] ?? null, 'only Tavily answers');
        $this->assertCount(1, $results);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function zai_mcp_reuses_the_zai_key_and_survives_a_failed_initialize(): void
    {
        config([
            'webcontent.search.provider' => 'zai-mcp',
            'webcontent.search.zai.api_key' => 'zai-key',
        ]);

        $this->assertSame(['zai-mcp'], app(WebSearcher::class)->providers());

        $calls = [];
        Http::fake(function ($request) use (&$calls) {
            $calls[] = $request;

            return Http::response(json_encode([
                'jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603, 'message' => 'boom'],
            ]));
        });

        $this->assertSame([], app(WebSearcher::class)->search('q'), 'a failed initialize stops after one request');
        $this->assertCount(1, $calls);
    }
}
