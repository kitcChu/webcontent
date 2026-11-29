<?php

namespace Kit\WebContent\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Kit\WebContent\Services\DiscoveryTopics;
use Kit\WebContent\Tests\TestCase;

class DiscoveryTopicsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['webcontent.agent.discovery_topics' => ['Config default topic 2026']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function falls_back_to_the_config_value_until_saved(): void
    {
        $topics = app(DiscoveryTopics::class);

        $this->assertSame(['Config default topic 2026'], $topics->all());
        $this->assertSame('config', $topics->source());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function review_page_shows_the_topics_and_their_source(): void
    {
        $this->get(route('webcontent.proposals.index'))
            ->assertStatus(200)
            ->assertSee('Discovery topics')
            ->assertSee('Config default topic 2026', false)
            ->assertSee('from .env default');

        app(DiscoveryTopics::class)->save("First topic\nSecond topic");

        $this->get(route('webcontent.proposals.index'))
            ->assertStatus(200)
            ->assertSee('edited here')
            ->assertSee('Reset to .env default')
            ->assertSee('First topic', false);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function saving_normalises_and_the_agent_uses_the_stored_topics(): void
    {
        $this->enableSearch();

        $this->put(route('webcontent.proposals.topics'), [
            'topics' => "  UK storage prices 2026 , UK storage prices 2026\n\nHong Kong visa rules  ",
        ])->assertRedirect(route('webcontent.proposals.index'));

        $this->assertSame(['UK storage prices 2026', 'Hong Kong visa rules'], app(DiscoveryTopics::class)->all());
        $this->assertSame('database', app(DiscoveryTopics::class)->source());

        // Discovery call (no pages to audit) — the searcher must be asked
        // for the stored topics, not the config default.
        $this->fakeAiForDiscovery();

        $this->artisan('webcontent:research', ['--no-notify' => true])->assertExitCode(0);

        $queries = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.tavily.com'))
            ->map(fn ($pair) => $pair[0]['query'])
            ->values();

        $this->assertSame(['UK storage prices 2026', 'Hong Kong visa rules'], $queries->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function an_empty_list_switches_discovery_off(): void
    {
        $this->put(route('webcontent.proposals.topics'), ['topics' => "   \n\n"])
            ->assertRedirect(route('webcontent.proposals.index'));

        $this->assertSame([], app(DiscoveryTopics::class)->all());

        $this->enableSearch();
        $this->fakeAiForDiscovery();

        $this->artisan('webcontent:research', ['--no-notify' => true])->assertExitCode(0);

        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function reset_returns_to_the_config_default(): void
    {
        app(DiscoveryTopics::class)->save(['Saved topic']);

        $this->delete(route('webcontent.proposals.topics.reset'))
            ->assertRedirect(route('webcontent.proposals.index'));

        $this->assertSame(['Config default topic 2026'], app(DiscoveryTopics::class)->all());
        $this->assertSame('config', app(DiscoveryTopics::class)->source());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function topics_routes_are_registered(): void
    {
        $this->assertTrue(Route::has('webcontent.proposals.topics'));
        $this->assertTrue(Route::has('webcontent.proposals.topics.reset'));
    }

    protected function enableSearch(): void
    {
        config([
            'webcontent.search.provider' => 'tavily',
            'webcontent.search.api_key' => 'tavily-key',
        ]);

        Http::fake(['api.tavily.com/*' => Http::response(['results' => [
            ['title' => 'Source', 'url' => 'https://example.org/source', 'content' => 'snippet'],
        ]])]);
    }

    protected function fakeAiForDiscovery(): void
    {
        config([
            'webcontent.ai.api_key' => 'test-key',
            'webcontent.ai.base_url' => 'https://ai.example.com',
        ]);

        Http::fake(['ai.example.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['proposals' => []])]]],
        ])]);
    }
}
