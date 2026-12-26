<?php

namespace Tests\Feature\Domain\Memory;

use App\Domain\Assistant\Models\AssistantConversation;
use App\Domain\Assistant\Models\AssistantMessage;
use App\Domain\Memory\Actions\StoreMemoryAction;
use App\Domain\Memory\Jobs\AutoSaveConversationMemoryJob;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\GlobalSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AutoSaveConversationMemoryJobTest extends TestCase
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

    /** @param  array<string, string>  $settings */
    private function runJob(
        array $settings,
        bool $expectCall,
        string $reply = '[{"content": "Deploys happen on Fridays.", "category": "facts", "topic": "deploys"}]',
    ): ?AiRequestDTO {
        $this->team->update(['settings' => $settings]);

        $conversation = AssistantConversation::create([
            'team_id' => $this->team->id,
            'user_id' => $this->team->owner_id,
            'title' => 'Test',
        ]);
        foreach (['user' => 'We deploy on Fridays.', 'assistant' => 'Noted.'] as $role => $content) {
            AssistantMessage::create([
                'conversation_id' => $conversation->id,
                'role' => $role,
                'content' => $content,
                'created_at' => now(),
            ]);
        }

        $request = null;
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->times($expectCall ? 1 : 0)->andReturnUsing(function (AiRequestDTO $dto) use (&$request, $reply) {
            $request = $dto;

            return new AiResponseDTO(
                content: $reply,
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                provider: $dto->provider,
                model: $dto->model,
                latencyMs: 1,
            );
        });

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')->times($expectCall ? 1 : 0)->andReturn([]);

        $this->app->instance(AiGatewayInterface::class, $gateway);
        $this->app->instance(StoreMemoryAction::class, $store);

        $job = new AutoSaveConversationMemoryJob($conversation->id, $this->team->id, $this->team->owner_id);
        $this->app->call([$job, 'handle']);

        return $request;
    }

    public function test_cloud_team_extracts_with_its_own_provider(): void
    {
        $request = $this->runJob([
            'default_llm_provider' => 'openai',
            'default_llm_model' => 'gpt-4o',
        ], expectCall: true);

        $this->assertSame('openai', $request->provider);
        $this->assertSame('gpt-4o-mini', $request->model);
    }

    public function test_local_team_default_makes_no_call_and_stores_nothing(): void
    {
        $this->assertNull($this->runJob([
            'default_llm_provider' => 'claude-code',
            'default_llm_model' => 'sonnet',
        ], expectCall: false));
    }

    public function test_local_team_assistant_provider_skips(): void
    {
        $this->assertNull($this->runJob([
            'default_llm_provider' => 'openai',
            'default_llm_model' => 'gpt-4o',
            'assistant_llm_provider' => 'claude-code',
        ], expectCall: false));
    }

    public function test_local_global_assistant_provider_skips_when_team_has_none(): void
    {
        GlobalSetting::set('assistant_llm_provider', 'bridge_agent');

        $this->assertNull($this->runJob([], expectCall: false));
    }

    public function test_local_global_default_skips_when_no_assistant_provider_is_set(): void
    {
        GlobalSetting::set('default_llm_provider', 'claude-code');

        $this->assertNull($this->runJob([
            'default_llm_provider' => 'openai',
            'default_llm_model' => 'gpt-4o',
        ], expectCall: false));
    }

    public function test_items_wrapped_in_a_markdown_fence_are_stored(): void
    {
        $this->assertNotNull($this->runJob([
            'default_llm_provider' => 'openai',
            'default_llm_model' => 'gpt-4o',
        ], expectCall: true, reply: "```json\n[{\"content\": \"Deploys happen on Fridays.\"}]\n```"));
    }
}
