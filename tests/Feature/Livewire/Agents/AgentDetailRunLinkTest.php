<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AgentDetailRunLinkTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = $this->makeTeam($user);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
    }

    public function test_run_parameter_opens_that_run_on_the_executions_tab(): void
    {
        $run = $this->makeRun($this->agent, $this->team->id);

        Livewire::withQueryParams(['run' => $run->id])
            ->test(AgentDetailPage::class, ['agent' => $this->agent])
            ->assertSet('activeTab', 'executions')
            ->assertSet('openRunId', $run->id)
            ->assertSeeHtml('id="run-'.$run->id.'"')
            ->assertSeeHtml("openRun: '".$run->id."'");
    }

    public function test_linked_run_older_than_the_listed_runs_is_still_shown_once(): void
    {
        $run = $this->makeRun($this->agent, $this->team->id);
        $run->forceFill(['created_at' => now()->subDays(2)])->save();
        for ($i = 0; $i < 20; $i++) {
            $this->makeRun($this->agent, $this->team->id);
        }

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'executions')
            ->assertDontSeeHtml('id="run-'.$run->id.'"');

        $html = Livewire::withQueryParams(['run' => $run->id])
            ->test(AgentDetailPage::class, ['agent' => $this->agent])
            ->assertSet('openRunId', $run->id)
            ->html();

        $this->assertSame(1, substr_count($html, ' id="run-'.$run->id.'"'));
        $this->assertSame(1, substr_count($html, ' id="run-details-'.$run->id.'"'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ignoredParameters(): array
    {
        return [
            'none' => ['none'],
            'not a uuid' => ['text'],
            'array' => ['array'],
            'run of another agent' => ['other-agent'],
            'run of another team' => ['other-team'],
        ];
    }

    #[DataProvider('ignoredParameters')]
    public function test_other_run_parameters_leave_the_overview_tab(string $case): void
    {
        $own = $this->makeRun($this->agent, $this->team->id);

        $params = match ($case) {
            'text' => ['run' => 'not-a-uuid'],
            'array' => ['run' => [$own->id]],
            'other-agent' => ['run' => $this->makeRun(Agent::factory()->create(['team_id' => $this->team->id]), $this->team->id)->id],
            'other-team' => ['run' => $this->makeRun($this->agent, $this->makeTeam(User::factory()->create())->id)->id],
            default => [],
        };

        Livewire::withQueryParams($params)
            ->test(AgentDetailPage::class, ['agent' => $this->agent])
            ->assertOk()
            ->assertSet('activeTab', 'overview')
            ->assertSet('openRunId', null);
    }

    private function makeTeam(User $owner): Team
    {
        $team = Team::create([
            'name' => 'Run Link Team',
            'slug' => 'run-link-team-'.uniqid(),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $team->users()->attach($owner->id, ['role' => 'owner']);

        return $team;
    }

    private function makeRun(Agent $agent, string $teamId): AgentExecution
    {
        return AgentExecution::create([
            'agent_id' => $agent->id,
            'team_id' => $teamId,
            'status' => 'failed',
            'duration_ms' => 10,
            'cost_credits' => 0,
        ]);
    }
}
