<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Services\LocalRunWorkdirChanges;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AgentExecutionWorkdirChangesTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Workdir Team',
            'slug' => 'workdir-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    private function mockGateway(bool $record): void
    {
        $respond = function (AiRequestDTO $request) use ($record) {
            if ($record) {
                app(LocalRunWorkdirChanges::class)->record((string) $request->agentId, [
                    'changed_files' => [['path' => 'README.md', 'source' => 'worktree']],
                    'new_commits' => [],
                ]);
            }

            return new AiResponseDTO(
                content: 'ok',
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                provider: 'anthropic',
                model: 'claude-sonnet-4-5',
                latencyMs: 10,
            );
        };
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andReturnUsing($respond);
        $gateway->shouldReceive('stream')->andReturnUsing($respond);
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->app->instance(AiGatewayInterface::class, $gateway);
    }

    private function agent(): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
        ]);
    }

    public function test_execution_stores_recorded_workdir_changes_and_clears_holder(): void
    {
        $this->mockGateway(true);
        $agent = $this->agent();

        $result = app(ExecuteAgentAction::class)->execute(
            agent: $agent,
            input: ['task' => 'hello'],
            teamId: $this->team->id,
            userId: $this->user->id,
        );

        /** @var AgentExecution $execution */
        $execution = $result['execution'];
        $changes = $execution->fresh()?->getAttribute('workdir_changes');
        $this->assertIsArray($changes);
        $this->assertSame([['path' => 'README.md', 'source' => 'worktree']], $changes['changed_files'] ?? null);
    }

    public function test_stale_changes_are_discarded_and_none_means_null(): void
    {
        $this->mockGateway(false);
        $agent = $this->agent();
        app(LocalRunWorkdirChanges::class)->record($agent->id, [
            'changed_files' => [['path' => 'stale.txt', 'source' => 'worktree']],
            'new_commits' => [],
        ]);

        $result = app(ExecuteAgentAction::class)->execute(
            agent: $agent,
            input: ['task' => 'hello'],
            teamId: $this->team->id,
            userId: $this->user->id,
        );

        /** @var AgentExecution $execution */
        $execution = $result['execution'];
        $this->assertNull($execution->fresh()?->workdir_changes);
    }
}
