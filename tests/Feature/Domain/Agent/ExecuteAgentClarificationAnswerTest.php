<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Experiment\Services\StepOutputBroadcaster;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ExecuteAgentClarificationAnswerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    /** @var array<int, AiRequestDTO> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['agent.bash_sandbox_mode' => 'php']);

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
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

        $respond = function (AiRequestDTO $request) {
            $this->requests[] = $request;

            return new AiResponseDTO(
                content: 'done',
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 10, completionTokens: 10, costCredits: 1),
                provider: 'test',
                model: 'test-model',
                latencyMs: 10,
            );
        };

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andReturnUsing($respond)->byDefault();
        $gateway->shouldReceive('stream')->andReturnUsing($respond)->byDefault();
        $this->app->instance(AiGatewayInterface::class, $gateway);
        $this->mock(StepOutputBroadcaster::class)->shouldIgnoreMissing();
    }

    public function test_the_answer_goes_into_the_user_prompt_only(): void
    {
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);

        $this->runAgent($agent, ['task' => 'Write the summary']);
        $this->runAgent($agent, ['task' => 'Write the summary', 'clarification_answer' => 'Audience: Engineers']);

        [$without, $with] = $this->requestsFor('agent.workflow_step');

        $this->assertStringContainsString("## Answers from a person\nAudience: Engineers", $with->userPrompt);
        $this->assertStringNotContainsString('## Answers from a person', $without->userPrompt);
        $this->assertSame($without->systemPrompt, $with->systemPrompt);
    }

    public function test_questions_are_only_asked_when_the_run_has_a_step(): void
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'config' => ['clarification_detection_enabled' => true],
        ]);

        $this->runAgent($agent, ['task' => 'Write the summary']);
        $this->assertCount(0, $this->requestsFor('agent.clarification_detect'));

        $this->runAgent($agent, ['task' => 'Write the summary'], '00000000-0000-0000-0000-000000000001');
        $this->assertCount(1, $this->requestsFor('agent.clarification_detect'));
    }

    /**
     * @return array<int, AiRequestDTO>
     */
    private function requestsFor(string $purpose): array
    {
        return array_values(array_filter($this->requests, fn (AiRequestDTO $r) => $r->purpose === $purpose));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function runAgent(Agent $agent, array $input, ?string $stepId = null): void
    {
        $result = app(ExecuteAgentAction::class)->execute(
            agent: $agent,
            input: $input,
            teamId: $this->team->id,
            userId: $this->user->id,
            stepId: $stepId,
        );

        $this->assertSame('completed', $result['execution']->status);
    }
}
