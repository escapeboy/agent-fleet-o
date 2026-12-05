<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Marketplace\Models\MarketplaceListing;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailReplayTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'T',
            'slug' => 't-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
    }

    /**
     * @param  array<model-property<AgentExecution>, mixed>  $overrides
     */
    private function makeExecution(array $overrides = []): AgentExecution
    {
        return AgentExecution::create(array_merge([
            'agent_id' => $this->agent->id,
            'team_id' => $this->team->id,
            'status' => 'completed',
            'input' => ['task' => 'Summarise the Q3 report'],
            'output' => ['result' => 'old answer'],
            'duration_ms' => 1200,
            'cost_credits' => 7,
        ], $overrides));
    }

    private function mockGatewayOnce(): void
    {
        $this->mock(AiGatewayInterface::class, function ($mock) {
            $mock->shouldReceive('complete')->once()->andReturn(new AiResponseDTO(
                content: 'new answer',
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 10, completionTokens: 5, costCredits: 3),
                provider: 'anthropic',
                model: 'claude-sonnet-4-5',
                latencyMs: 42,
            ));
        });
    }

    private function mockGatewayNever(): void
    {
        $this->mock(AiGatewayInterface::class, function ($mock) {
            $mock->shouldNotReceive('complete');
        });
    }

    public function test_replay_fills_input_and_returns_both_outputs(): void
    {
        $execution = $this->makeExecution();
        $this->mockGatewayOnce();

        $component = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('replayExecution', $execution->id)
            ->assertHasNoErrors()
            ->assertSet('dryRunError', null)
            ->assertSet('dryRunInput', 'Summarise the Q3 report')
            ->assertSet('activeTab', 'heartbeat')
            ->assertSee('Original run')
            ->assertSee('Current settings');

        $result = $component->get('dryRunResult');
        $this->assertSame('new answer', $result['output']);
        $this->assertSame(3, $result['cost_credits']);

        $original = $component->get('replayOriginal');
        $this->assertSame($execution->id, $original['execution_id']);
        $this->assertSame('completed', $original['status']);
        $this->assertSame('old answer', $original['output']);
        $this->assertSame(7, $original['cost_credits']);
        $this->assertSame(1200, $original['duration_ms']);
        $this->assertNotNull($original['created_at']);
    }

    public function test_replay_refuses_execution_of_another_agent(): void
    {
        $other = Agent::factory()->create(['team_id' => $this->team->id]);
        $execution = $this->makeExecution(['agent_id' => $other->id]);
        $this->mockGatewayNever();

        $component = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('replayExecution', $execution->id)
            ->assertSet('replayOriginal', null)
            ->assertSet('dryRunResult', null);

        $this->assertStringContainsString('not found', (string) $component->get('dryRunError'));
    }

    public function test_replay_refuses_execution_of_another_team(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other',
            'slug' => 'other-'.uniqid(),
            'owner_id' => $otherOwner->id,
            'settings' => [],
        ]);
        $execution = $this->makeExecution(['team_id' => $otherTeam->id]);
        $this->mockGatewayNever();

        $component = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('replayExecution', $execution->id)
            ->assertSet('replayOriginal', null)
            ->assertSet('dryRunResult', null);

        $this->assertStringContainsString('not found', (string) $component->get('dryRunError'));
    }

    public function test_replay_refuses_marketplace_published_agent(): void
    {
        MarketplaceListing::create([
            'team_id' => $this->team->id,
            'published_by' => $this->user->id,
            'type' => 'agent',
            'listable_id' => $this->agent->id,
            'name' => 'Test',
            'slug' => 'test-listing',
            'description' => 'd',
            'status' => 'published',
            'visibility' => 'public',
            'version' => '1.0.0',
        ]);
        $execution = $this->makeExecution();
        $this->mockGatewayNever();

        $component = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('replayExecution', $execution->id)
            ->assertSet('replayOriginal', null)
            ->assertSet('dryRunResult', null);

        $this->assertStringContainsString('marketpl', strtolower((string) $component->get('dryRunError')));
    }

    public function test_replay_without_usable_text_input_shows_error(): void
    {
        // agent_executions.input is NOT NULL, so an empty array stands in for "no input".
        $noInput = $this->makeExecution(['input' => []]);
        $contextOnly = $this->makeExecution(['input' => ['context' => ['a' => 1]]]);
        $this->mockGatewayNever();

        foreach ([$noInput, $contextOnly] as $execution) {
            Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
                ->set('activeTab', 'executions')
                ->call('replayExecution', $execution->id)
                ->assertSet('dryRunError', 'This run has no text input to replay.')
                ->assertSet('activeTab', 'heartbeat')
                ->assertSee('This run has no text input to replay.')
                ->assertSet('replayOriginal', null)
                ->assertSet('dryRunResult', null);
        }
    }

    public function test_replay_with_malformed_execution_id_shows_not_found(): void
    {
        $this->mockGatewayNever();

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'executions')
            ->call('replayExecution', 'not-a-uuid')
            ->assertSet('dryRunError', 'Run not found for this agent.')
            ->assertSet('activeTab', 'heartbeat')
            ->assertSee('Run not found for this agent.')
            ->assertSet('dryRunResult', null);
    }

    public function test_unauthorized_user_cannot_replay(): void
    {
        $execution = $this->makeExecution();
        Gate::define('edit-content', fn () => false);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('replayExecution', $execution->id)
            ->assertForbidden();
    }

    public function test_executions_tab_shows_replay_button(): void
    {
        $execution = $this->makeExecution();

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'executions')
            ->assertSeeHtml("replayExecution('{$execution->id}')")
            ->assertSee('Try with current settings');
    }
}
