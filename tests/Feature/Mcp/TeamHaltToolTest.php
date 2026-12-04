<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Compact\SystemManageTool;
use App\Mcp\Tools\System\TeamHaltTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class TeamHaltToolTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Notification::fake();

        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->owner->id]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->owner->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->owner);
        app()->instance('mcp.team_id', $this->team->id);
    }

    private function makeExperiment(string $status): Experiment
    {
        return Experiment::create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'title' => 'Experiment',
            'status' => $status,
            'track' => 'growth',
            'budget_cap_credits' => 0,
            'budget_spent_credits' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function runTool(array $args): array
    {
        return $this->decode((new TeamHaltTool)->handle(new Request($args)));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }

    private function halted(): bool
    {
        return Team::isHaltedById($this->team->id);
    }

    public function test_status_reports_not_halted_then_halted(): void
    {
        $result = $this->runTool(['sub_action' => 'status']);
        $this->assertFalse($result['halted']);
        $this->assertNull($result['halted_at']);
        $this->assertNull($result['halted_by_user_id']);

        $this->runTool(['sub_action' => 'halt']);

        $result = $this->runTool(['sub_action' => 'status']);
        $this->assertTrue($result['halted']);
        $this->assertNotNull($result['halted_at']);
        $this->assertSame($this->owner->id, $result['halted_by_user_id']);
    }

    public function test_owner_halt_pauses_running_experiment_and_returns_counts(): void
    {
        $experiment = $this->makeExperiment('executing');

        $result = $this->runTool(['sub_action' => 'halt', 'reason' => 'Runaway costs']);

        $this->assertTrue($result['halted']);
        $this->assertSame(1, $result['paused_experiments']);
        $this->assertSame(0, $result['paused_crew_executions']);
        $this->assertSame(ExperimentStatus::Paused, Experiment::withoutGlobalScopes()->findOrFail($experiment->id)->status);
    }

    public function test_resume_clears_the_halt(): void
    {
        $experiment = $this->makeExperiment('executing');
        $this->runTool(['sub_action' => 'halt']);

        $result = $this->runTool(['sub_action' => 'resume']);

        $this->assertFalse($result['halted']);
        $this->assertSame(1, $result['resumed_experiments']);
        $this->assertFalse($this->halted());
        $this->assertSame(ExperimentStatus::Executing, Experiment::withoutGlobalScopes()->findOrFail($experiment->id)->status);
    }

    public function test_admin_can_halt(): void
    {
        $admin = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($admin->id, ['role' => 'admin']);
        $this->actingAs($admin);

        $result = $this->runTool(['sub_action' => 'halt']);

        $this->assertTrue($result['halted']);
        $this->assertTrue($this->halted());
    }

    public function test_member_and_viewer_get_permission_error(): void
    {
        $experiment = $this->makeExperiment('executing');

        foreach (['member', 'viewer'] as $role) {
            $user = User::factory()->create(['current_team_id' => $this->team->id]);
            $this->team->users()->attach($user->id, ['role' => $role]);
            $this->actingAs($user);

            $result = $this->runTool(['sub_action' => 'halt']);
            $this->assertSame('PERMISSION_DENIED', $result['error']['code']);
            $this->assertFalse($this->halted());
        }

        $this->assertSame(ExperimentStatus::Executing, Experiment::withoutGlobalScopes()->findOrFail($experiment->id)->status);
    }

    public function test_member_cannot_resume(): void
    {
        $this->runTool(['sub_action' => 'halt']);

        $member = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($member->id, ['role' => 'member']);
        $this->actingAs($member);

        $result = $this->runTool(['sub_action' => 'resume']);

        $this->assertSame('PERMISSION_DENIED', $result['error']['code']);
        $this->assertTrue($this->halted());
    }

    public function test_halt_while_halted_and_resume_while_not_halted_fail_precondition(): void
    {
        $result = $this->runTool(['sub_action' => 'resume']);
        $this->assertSame('FAILED_PRECONDITION', $result['error']['code']);

        $this->runTool(['sub_action' => 'halt']);
        $result = $this->runTool(['sub_action' => 'halt']);
        $this->assertSame('FAILED_PRECONDITION', $result['error']['code']);
        $this->assertTrue($this->halted());
    }

    public function test_invalid_sub_action_is_rejected(): void
    {
        $result = $this->runTool(['sub_action' => 'explode']);

        $this->assertSame('INVALID_ARGUMENT', $result['error']['code']);
    }

    public function test_system_manage_routes_team_halt_action(): void
    {
        $this->assertSame(TeamHaltTool::class, (new SystemManageTool)->actionToolClass('team_halt'));
    }
}
