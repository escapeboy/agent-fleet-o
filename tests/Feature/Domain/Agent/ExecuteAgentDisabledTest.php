<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ExecuteAgentDisabledTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    /** @var MockInterface&AiGatewayInterface */
    private MockInterface $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Disabled Agent Team',
            'slug' => 'disabled-agent-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

        CreditLedger::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'type' => LedgerType::Purchase,
            'amount' => 100000,
            'balance_after' => 100000,
            'description' => 'Test credit',
        ]);

        $response = new AiResponseDTO(
            content: 'ok',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            latencyMs: 10,
        );

        /** @var MockInterface&AiGatewayInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('stream')->andReturn($response)->byDefault();
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->gateway = $gateway;
        $this->app->instance(AiGatewayInterface::class, $gateway);
    }

    public function test_disabled_agent_run_is_refused_without_calling_the_model(): void
    {
        $this->gateway->shouldNotReceive('complete');

        $agent = $this->makeAgent(AgentStatus::Disabled);

        $result = $this->runAgent($agent);

        $this->assertNull($result['output']);
        $this->assertSame('failed', $result['execution']->status);
        $this->assertStringContainsString('Agent is disabled', (string) $result['execution']->error_message);
        $this->assertSame(ExecuteAgentAction::DISABLED_ERROR, $result['execution']->error_message);
    }

    public function test_re_enabled_agent_is_no_longer_refused(): void
    {
        $this->gateway->shouldReceive('complete')->andReturn(new AiResponseDTO(
            content: 'ok',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            latencyMs: 10,
        ));

        $agent = $this->makeAgent(AgentStatus::Disabled);
        $this->assertStringContainsString(
            'Agent is disabled',
            (string) $this->runAgent($agent)['execution']->error_message,
        );

        $agent->update(['status' => AgentStatus::Active]);

        $result = $this->runAgent($agent->fresh());
        $this->assertStringNotContainsString('Agent is disabled', (string) ($result['execution']->error_message ?? ''));
    }

    public function test_degraded_agent_is_not_refused(): void
    {
        $this->gateway->shouldReceive('complete')->andReturn(new AiResponseDTO(
            content: 'ok',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            latencyMs: 10,
        ));

        $result = $this->runAgent($this->makeAgent(AgentStatus::Degraded));

        $this->assertStringNotContainsString('Agent is disabled', (string) ($result['execution']->error_message ?? ''));
    }

    private function makeAgent(AgentStatus $status): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
            'status' => $status,
        ]);
    }

    /**
     * @return array{execution: mixed, output: mixed}
     */
    private function runAgent(Agent $agent): array
    {
        return app(ExecuteAgentAction::class)->execute(
            agent: $agent,
            input: ['task' => 'hello'],
            teamId: $this->team->id,
            userId: $this->user->id,
        );
    }
}
