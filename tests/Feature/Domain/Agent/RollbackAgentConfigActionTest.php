<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\RecordAgentConfigRevisionAction;
use App\Domain\Agent\Actions\RollbackAgentConfigAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentConfigRevision;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RollbackAgentConfigActionTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm_pricing.providers' => [
            'anthropic' => ['cheap-model' => ['input' => 3, 'output' => 7]],
            'openai' => ['big-model' => ['input' => 30, 'output' => 70]],
        ]]);

        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Rollback Team',
            'slug' => 'rollback-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        $this->agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'anthropic',
            'model' => 'cheap-model',
            'goal' => 'Old goal',
            'cost_per_1k_input' => 3,
            'cost_per_1k_output' => 7,
        ])->refresh();
    }

    public function test_rollback_to_another_model_updates_the_cost_columns(): void
    {
        $revision = $this->changeAgent(['provider' => 'openai', 'model' => 'big-model']);
        $this->agent->update(['cost_per_1k_input' => 30, 'cost_per_1k_output' => 70]);

        $restored = app(RollbackAgentConfigAction::class)->execute($this->agent, $revision);

        $this->assertSame('cheap-model', $restored->model);
        $this->assertSame(3, $restored->cost_per_1k_input);
        $this->assertSame(7, $restored->cost_per_1k_output);
    }

    public function test_rollback_that_keeps_the_model_leaves_the_cost_columns(): void
    {
        $revision = $this->changeAgent(['goal' => 'New goal']);
        $this->agent->update(['cost_per_1k_input' => 11, 'cost_per_1k_output' => 12]);

        $restored = app(RollbackAgentConfigAction::class)->execute($this->agent, $revision);

        $this->assertSame('Old goal', $restored->goal);
        $this->assertSame(11, $restored->cost_per_1k_input);
        $this->assertSame(12, $restored->cost_per_1k_output);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function changeAgent(array $data): AgentConfigRevision
    {
        $revision = app(RecordAgentConfigRevisionAction::class)->execute($this->agent, $data);
        $this->agent->update($data);

        return $revision;
    }
}
