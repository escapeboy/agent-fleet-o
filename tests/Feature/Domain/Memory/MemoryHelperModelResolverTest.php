<?php

namespace Tests\Feature\Domain\Memory;

use App\Domain\Agent\Models\Agent;
use App\Domain\Memory\Services\MemoryHelperModelResolver;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Models\GlobalSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MemoryHelperModelResolverTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.platform_api_keys' => ['anthropic' => 'test-key', 'openai' => 'test-key'],
        ]);

        $this->team = Team::factory()->create();
    }

    private function resolver(): MemoryHelperModelResolver
    {
        return app(MemoryHelperModelResolver::class);
    }

    private function makeAgent(string $provider, string $model, ?Team $team = null): Agent
    {
        return Agent::factory()->create([
            'team_id' => ($team ?? $this->team)->id,
            'provider' => $provider,
            'model' => $model,
        ]);
    }

    private function setTeamDefault(string $provider, string $model): void
    {
        $this->team->update(['settings' => [
            'default_llm_provider' => $provider,
            'default_llm_model' => $model,
        ]]);
    }

    /** @return array<string, array{string}> */
    public static function localProviders(): array
    {
        return [
            'claude-code' => ['claude-code'],
            'claude-code-vps' => ['claude-code-vps'],
            'bridge_agent' => ['bridge_agent'],
        ];
    }

    #[DataProvider('localProviders')]
    public function test_local_agent_returns_null_even_with_a_platform_key(string $provider): void
    {
        $agent = $this->makeAgent($provider, 'sonnet');

        $this->assertNull($this->resolver()->resolve($this->team->id, $agent->id));
    }

    public function test_local_team_default_returns_null(): void
    {
        $this->setTeamDefault('claude-code', 'sonnet');

        $this->assertNull($this->resolver()->resolve($this->team->id));
    }

    public function test_cloud_agent_gets_its_provider_with_the_cheap_model(): void
    {
        $agent = $this->makeAgent('openai', 'gpt-4o');

        $this->assertSame(
            ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
            $this->resolver()->resolve($this->team->id, $agent->id),
        );
    }

    public function test_explicit_choice_is_not_moved_to_another_vendor(): void
    {
        config(['services.platform_api_keys' => ['anthropic' => 'test-key']]);
        $agent = $this->makeAgent('openai', 'gpt-4o');

        $this->assertNull($this->resolver()->resolve($this->team->id, $agent->id));
    }

    public function test_platform_default_may_reroute_to_a_provider_with_a_key(): void
    {
        config(['services.platform_api_keys' => ['openai' => 'test-key']]);
        GlobalSetting::set('default_llm_provider', 'anthropic');
        GlobalSetting::set('default_llm_model', 'claude-sonnet-5-5');

        $this->assertSame(
            ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
            $this->resolver()->resolve($this->team->id),
        );
    }

    public function test_cheap_model_outside_the_allow_list_keeps_the_resolved_model(): void
    {
        $this->setTeamDefault('openai', 'gpt-4o');
        $this->team->update(['allowed_models' => ['openai/gpt-4o']]);

        $this->assertSame(
            ['provider' => 'openai', 'model' => 'gpt-4o'],
            $this->resolver()->resolve($this->team->id),
        );
    }

    public function test_disallowed_model_returns_null_instead_of_throwing(): void
    {
        $this->setTeamDefault('openai', 'gpt-4o');
        $this->team->update(['allowed_models' => ['openai/gpt-4o-mini']]);

        $this->assertNull($this->resolver()->resolve($this->team->id));
    }

    public function test_reroute_to_a_model_outside_the_allow_list_returns_null(): void
    {
        config(['services.platform_api_keys' => ['openai' => 'test-key']]);
        GlobalSetting::set('default_llm_provider', 'anthropic');
        GlobalSetting::set('default_llm_model', 'claude-sonnet-5-5');
        $this->team->update(['allowed_models' => ['anthropic/claude-sonnet-5-5']]);

        $this->assertNull($this->resolver()->resolve($this->team->id));
    }

    public function test_unknown_team_returns_null(): void
    {
        $this->assertNull($this->resolver()->resolve((string) Str::uuid()));
    }

    public function test_agent_of_another_team_is_ignored(): void
    {
        $this->setTeamDefault('openai', 'gpt-4o');
        $foreign = $this->makeAgent('claude-code', 'sonnet', Team::factory()->create());

        $this->assertSame(
            ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
            $this->resolver()->resolve($this->team->id, $foreign->id),
        );
    }

    public function test_pinned_pair_from_another_source_keeps_its_model(): void
    {
        $pair = ['provider' => 'openai', 'model' => 'gpt-4o'];
        $providerResolver = Mockery::mock(ProviderResolver::class);
        $providerResolver->shouldReceive('resolveWithSource')->andReturn($pair + ['source' => 'pinned']);
        $providerResolver->shouldReceive('resolve')->andReturn($pair);

        $this->app->instance(ProviderResolver::class, $providerResolver);

        $this->assertSame($pair, $this->resolver()->resolve($this->team->id));
    }

    public function test_local_provider_rule(): void
    {
        $resolver = $this->resolver();

        $this->assertTrue($resolver->isLocalProvider('local'));
        $this->assertTrue($resolver->isLocalProvider('bridge_agent'));
        $this->assertTrue($resolver->isLocalProvider('claude-code'));
        $this->assertFalse($resolver->isLocalProvider('bridge_llm'));
        $this->assertFalse($resolver->isLocalProvider('ollama'));
        $this->assertFalse($resolver->isLocalProvider(null));
    }
}
