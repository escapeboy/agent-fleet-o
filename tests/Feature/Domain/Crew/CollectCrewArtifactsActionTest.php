<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Crew\Actions\CollectCrewArtifactsAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class CollectCrewArtifactsActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private CrewExecution $execution;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
        $this->execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Artifacts',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => ['process_type' => 'parallel'],
            'final_output' => ['result' => 'final one'],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
    }

    public function test_first_collection_creates_version_one(): void
    {
        $this->makeTask('A', 0);

        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        $this->assertSame(['A' => [1 => 'A output'], 'Final Synthesis' => [1 => 'final one']], $this->versions());
    }

    public function test_changed_outputs_add_a_version_and_keep_the_old_one(): void
    {
        $task = $this->makeTask('A', 0);
        app(CollectCrewArtifactsAction::class)->execute($this->execution);
        $ids = Artifact::withoutGlobalScopes()->orderBy('name')->pluck('id')->all();

        $task->update(['output' => ['result' => 'A second'], 'qa_score' => 0.95]);
        $this->execution->update(['final_output' => ['result' => 'final two']]);
        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        $this->assertSame($ids, Artifact::withoutGlobalScopes()->orderBy('name')->pluck('id')->all());
        $this->assertSame([
            'A' => [1 => 'A output', 2 => 'A second'],
            'Final Synthesis' => [1 => 'final one', 2 => 'final two'],
        ], $this->versions());
        $artifact = Artifact::withoutGlobalScopes()->where('name', 'A')->firstOrFail();
        $this->assertSame(2, $artifact->current_version);
        $this->assertSame(0.95, data_get($artifact->getAttribute('metadata'), 'qa_score'));
    }

    public function test_unchanged_outputs_add_no_version(): void
    {
        $this->makeTask('A', 0);

        app(CollectCrewArtifactsAction::class)->execute($this->execution);
        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        $this->assertSame(2, Artifact::withoutGlobalScopes()->count());
        $this->assertSame(2, ArtifactVersion::withoutGlobalScopes()->count());
    }

    public function test_unchanged_output_with_a_redacted_secret_adds_no_version(): void
    {
        config(['ai_safety.redact_before_persist' => true]);
        $this->execution->update(['final_output' => ['result' => 'key sk-ant-api03-'.str_repeat('a', 90)]]);

        app(CollectCrewArtifactsAction::class)->execute($this->execution);
        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        $this->assertSame(1, ArtifactVersion::withoutGlobalScopes()->count());
    }

    public function test_a_redaction_failure_does_not_break_the_next_collection(): void
    {
        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        Exceptions::fake();
        config(['ai_safety.redact_before_persist' => true]);
        $this->app->bind(SecretRedactor::class, fn () => throw new RuntimeException('boom'));
        app(CollectCrewArtifactsAction::class)->execute($this->execution);
        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        $this->assertSame(['Final Synthesis' => [1 => 'final one', 2 => SecretRedactor::FAILED]], $this->versions());
    }

    public function test_a_failed_version_insert_keeps_the_current_version(): void
    {
        app(CollectCrewArtifactsAction::class)->execute($this->execution);
        $this->execution->update(['final_output' => ['result' => 'final two']]);
        ArtifactVersion::creating(fn () => throw new RuntimeException('boom'));

        try {
            app(CollectCrewArtifactsAction::class)->execute($this->execution);
            $this->fail('Expected the version insert to fail');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        } finally {
            ArtifactVersion::flushEventListeners();
            ArtifactVersion::clearBootedModels();
        }

        $this->assertSame(1, Artifact::withoutGlobalScopes()->firstOrFail()->current_version);
        $this->assertSame(['Final Synthesis' => [1 => 'final one']], $this->versions());
    }

    public function test_a_task_without_an_artifact_gets_one_on_the_next_collection(): void
    {
        $this->makeTask('A', 0);
        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        $this->makeTask('B', 1);
        app(CollectCrewArtifactsAction::class)->execute($this->execution);

        $this->assertSame([
            'A' => [1 => 'A output'],
            'B' => [1 => 'B output'],
            'Final Synthesis' => [1 => 'final one'],
        ], $this->versions());
    }

    private function makeTask(string $title, int $sortOrder): CrewTaskExecution
    {
        return CrewTaskExecution::create([
            'crew_execution_id' => $this->execution->id,
            'agent_id' => $this->agent->id,
            'title' => $title,
            'description' => 'Work',
            'status' => CrewTaskStatus::Validated,
            'input_context' => [],
            'output' => ['result' => "{$title} output"],
            'depends_on' => [],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => $sortOrder,
        ]);
    }

    /** @return array<string, array<int, string>> */
    private function versions(): array
    {
        $result = [];

        foreach (Artifact::withoutGlobalScopes()->orderBy('name')->get() as $artifact) {
            $result[$artifact->name] = ArtifactVersion::withoutGlobalScopes()
                ->where('artifact_id', $artifact->id)
                ->orderBy('version')
                ->pluck('content', 'version')
                ->all();
        }

        return $result;
    }
}
