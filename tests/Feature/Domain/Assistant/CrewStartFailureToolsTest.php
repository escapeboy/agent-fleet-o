<?php

namespace Tests\Feature\Domain\Assistant;

use App\Domain\Agent\Models\Agent;
use App\Domain\Assistant\AgentTools\DelegateAndNotifyTool;
use App\Domain\Assistant\AgentTools\TriggerProjectRunTool;
use App\Domain\Assistant\Models\AssistantConversation;
use App\Domain\Assistant\Services\RequestRouter;
use App\Domain\Assistant\Tools\DelegationTools;
use App\Domain\Assistant\Tools\Mutations\ProjectMutationTools;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Prism\Tool;
use Tests\TestCase;

class CrewStartFailureToolsTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private Crew $crew;

    private string $conversationId;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        $agent = Agent::factory()->create(['team_id' => $team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $this->project = Project::factory()->active()->continuous()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'crew_id' => $this->crew->id,
        ]);
        $this->conversationId = (string) AssistantConversation::create([
            'team_id' => $team->id,
            'user_id' => $user->id,
        ])->id;

        $this->mock(RequestRouter::class)->shouldReceive('route')->andReturn([
            ['kind' => 'project', 'id' => $this->project->id, 'name' => $this->project->title],
        ]);
        Notification::fake();
        Bus::fake();
    }

    /** @return array<string, array{string}> */
    public static function tools(): array
    {
        return [
            'agent trigger tool' => ['agent_trigger'],
            'agent delegate tool' => ['agent_delegate'],
            'prism trigger tool' => ['prism_trigger'],
            'prism delegate tool' => ['delegate_and_notify'],
            'prism router tool' => ['route_request'],
        ];
    }

    #[DataProvider('tools')]
    public function test_a_crew_that_starts_is_reported_as_success(string $tool): void
    {
        $result = $this->callTool($tool);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertTrue($result['success'] ?? $result['dispatched'] ?? false);
    }

    /** @return array<string, array{string}> */
    public static function delegatingTools(): array
    {
        return array_intersect_key(self::tools(), array_flip([
            'agent delegate tool', 'prism delegate tool', 'prism router tool',
        ]));
    }

    #[DataProvider('delegatingTools')]
    public function test_the_conversation_is_told_when_the_delegated_crew_cannot_start(string $tool): void
    {
        $this->crew->update(['status' => CrewStatus::Draft]);
        $this->mock(NotificationService::class)
            ->shouldReceive('notify')
            ->once()
            ->withArgs(fn (...$args) => in_array('delegation_complete', $args, true));

        $this->callTool($tool);

        $run = ProjectRun::where('project_id', $this->project->id)->sole();
        $this->assertSame(ProjectRunStatus::Failed, $run->getAttribute('status'));
        $this->assertSame($this->conversationId, $run->triggered_by_conversation_id);
    }

    /** @return array<string, mixed> */
    private function callTool(string $tool): array
    {
        $id = (string) $this->project->id;

        $json = match ($tool) {
            'agent_trigger' => (new TriggerProjectRunTool)->handle($this->agentRequest($id)),
            'agent_delegate' => (new DelegateAndNotifyTool($this->conversationId))->handle($this->agentRequest($id)),
            'prism_trigger' => ProjectMutationTools::triggerProjectRun()->handle($id),
            'delegate_and_notify' => $this->delegationTool($tool)->handle($id),
            default => $this->delegationTool($tool)->handle('Do it', 1),
        };

        return json_decode((string) $json, true);
    }

    /** The agent tools read arguments with get(), which the installed Request class does not define. */
    private function agentRequest(string $projectId): Request
    {
        return new class(['project_id' => $projectId]) extends Request
        {
            public function get(string $key): mixed
            {
                return $this[$key] ?? null;
            }
        };
    }

    private function delegationTool(string $name): Tool
    {
        foreach (DelegationTools::tools($this->conversationId) as $tool) {
            if ($tool->name() === $name) {
                return $tool;
            }
        }

        $this->fail("Tool {$name} not found.");
    }
}
