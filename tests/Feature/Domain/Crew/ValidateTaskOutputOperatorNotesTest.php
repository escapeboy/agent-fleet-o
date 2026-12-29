<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\AddCrewExecutionNoteAction;
use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ValidateTaskOutputOperatorNotesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $prompts = [];

    #[DataProvider('methods')]
    public function test_qa_gets_the_notes_recorded_on_the_task_only(string $method): void
    {
        [$execution, $task] = $this->makeExecutionWithTask(['operator_notes' => ['Use metric units', 'Be brief']]);
        app(AddCrewExecutionNoteAction::class)->execute($execution, 'Added after the task started', null);

        $this->validateWith($method, $task, $execution);

        $this->assertNotEmpty($this->prompts);
        foreach ($this->prompts as $prompt) {
            $this->assertStringContainsString('Operator notes', $prompt);
            $this->assertStringContainsString("1. Use metric units\n2. Be brief", $prompt);
            $this->assertStringNotContainsString('Added after the task started', $prompt);
        }
    }

    #[DataProvider('methods')]
    public function test_task_without_notes_gets_no_notes_section(string $method): void
    {
        [$execution, $task] = $this->makeExecutionWithTask([]);
        app(AddCrewExecutionNoteAction::class)->execute($execution, 'Added after the task started', null);

        $this->validateWith($method, $task, $execution);

        $this->assertNotEmpty($this->prompts);
        foreach ($this->prompts as $prompt) {
            $this->assertStringNotContainsString('Operator notes', $prompt);
        }
    }

    public static function methods(): array
    {
        return ['single' => ['execute'], 'parallel' => ['executeParallel']];
    }

    private function validateWith(string $method, CrewTaskExecution $task, CrewExecution $execution): void
    {
        $gateway = $this->createMock(AiGatewayInterface::class);
        $gateway->method('complete')->willReturnCallback(function (AiRequestDTO $request) {
            $this->prompts[] = $request->userPrompt;

            return new AiResponseDTO(
                content: (string) json_encode(['passed' => true, 'score' => 0.9, 'feedback' => 'Fine.', 'issues' => []]),
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 10, completionTokens: 10, costCredits: 0),
                provider: 'anthropic',
                model: 'test-model',
                latencyMs: 10,
            );
        });

        $providerResolver = $this->createMock(ProviderResolver::class);
        $providerResolver->method('resolve')->willReturn(['provider' => 'anthropic', 'model' => 'test-model']);

        (new ValidateTaskOutputAction($gateway, $providerResolver))->{$method}($task, $execution);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{CrewExecution, CrewTaskExecution}
     */
    private function makeExecutionWithTask(array $context): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $qaAgent = Agent::factory()->create(['team_id' => $team->id]);
        $crew = Crew::factory()->create([
            'team_id' => $team->id,
            'coordinator_agent_id' => $qaAgent->id,
            'qa_agent_id' => $qaAgent->id,
        ]);

        $execution = CrewExecution::create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Ship the feature',
            'status' => CrewExecutionStatus::Executing,
            'config_snapshot' => ['qa_agent' => ['id' => $qaAgent->id], 'quality_threshold' => 0.70],
            'total_cost_credits' => 0,
        ]);

        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $qaAgent->id,
            'title' => 'Write report',
            'description' => 'Summarise the findings',
            'status' => CrewTaskStatus::Completed,
            'input_context' => $context,
            'output' => ['result' => 'done'],
            'attempt_number' => 1,
            'max_attempts' => 3,
        ]);

        return [$execution, $task];
    }
}
