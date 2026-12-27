<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Enums\AgentScope;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailExecutionDetailsTest extends TestCase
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
            'input' => ['task' => 'MARKER-TASK-TEXT'],
            'output' => ['result' => 'MARKER-RESULT-TEXT'],
            'duration_ms' => 1200,
            'cost_credits' => 7,
        ], $overrides));
    }

    private function executionsTab(): Testable
    {
        return Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('activeTab', 'executions');
    }

    public function test_completed_run_shows_input_and_output(): void
    {
        $this->makeExecution();

        $this->executionsTab()
            ->assertSee('View details')
            ->assertSee('MARKER-TASK-TEXT')
            ->assertSee('MARKER-RESULT-TEXT');
    }

    public function test_failed_run_shows_error_message(): void
    {
        $this->makeExecution([
            'status' => 'failed',
            'output' => null,
            'error_message' => 'MARKER-ERROR-TEXT',
        ]);

        $this->executionsTab()
            ->assertSee('MARKER-ERROR-TEXT')
            ->assertSee('No output recorded');
    }

    public function test_structured_input_and_output_are_shown_as_json(): void
    {
        $this->makeExecution([
            'input' => ['context' => ['ticket' => 'MARKER-CONTEXT']],
            'output' => ['summary' => 'MARKER-SUMMARY'],
        ]);
        $this->makeExecution(['input' => []]);

        $this->executionsTab()
            ->assertSee('"ticket": "MARKER-CONTEXT"')
            ->assertSee('"summary": "MARKER-SUMMARY"')
            ->assertSee('No input recorded');
    }

    public function test_fields_next_to_the_main_text_are_shown(): void
    {
        $this->makeExecution([
            'input' => [
                'task' => 'MARKER-TITLE',
                'description' => 'MARKER-DESCRIPTION',
                'context' => [],
                '_is_nested_call' => true,
            ],
            'output' => ['result' => 'MARKER-RESULT', 'sources' => ['MARKER-SOURCE']],
        ]);

        $this->executionsTab()
            ->assertSee('MARKER-TITLE')
            ->assertSee('"description": "MARKER-DESCRIPTION"')
            ->assertSee('MARKER-RESULT')
            ->assertSee('MARKER-SOURCE')
            ->assertDontSee('"context"')
            ->assertDontSee('_is_nested_call');
    }

    public function test_secrets_in_input_and_output_are_redacted_when_saved_unredacted(): void
    {
        config(['ai_safety.redact_before_persist' => false]);
        $this->makeExecution([
            'input' => ['task' => 'MARKER-IN password=NotARealPw123; END', 'api_key' => 'NotARealKey456'],
            'output' => ['result' => 'MARKER-OUT password=NotARealPw789; END'],
        ]);

        $this->executionsTab()
            ->assertSee('MARKER-IN password=[REDACTED]; END')
            ->assertSee('"api_key": "[REDACTED]"')
            ->assertSee('MARKER-OUT password=[REDACTED]; END')
            ->assertDontSee('NotAReal');
    }

    public function test_run_text_is_escaped(): void
    {
        $this->makeExecution([
            'status' => 'failed',
            'input' => ['task' => '<script>inputMarker()</script>'],
            'output' => ['result' => '<script>outputMarker()</script>'],
            'error_message' => '<script>errorMarker()</script>',
        ]);

        $component = $this->executionsTab();

        foreach (['inputMarker', 'outputMarker', 'errorMarker'] as $marker) {
            $component->assertSeeHtml("&lt;script&gt;{$marker}()&lt;/script&gt;")
                ->assertDontSeeHtml("<script>{$marker}()</script>");
        }
    }

    public function test_long_text_is_truncated(): void
    {
        $long = fn (string $name): string => "START-{$name}".str_repeat('a', 5000)."AFTER-LIMIT-{$name}";
        $this->makeExecution([
            'status' => 'failed',
            'input' => ['task' => $long('INPUT')],
            'output' => ['result' => $long('OUTPUT')],
            'error_message' => $long('ERROR'),
        ]);

        $component = $this->executionsTab()->assertSee('Showing the first 5,000 characters.');

        foreach (['INPUT', 'OUTPUT', 'ERROR'] as $name) {
            $component->assertSee("START-{$name}")->assertDontSee("AFTER-LIMIT-{$name}");
        }
    }

    public function test_secret_in_error_message_is_redacted(): void
    {
        $this->makeExecution([
            'status' => 'failed',
            'error_message' => 'MARKER-BEFORE password=NotARealPw123; MARKER-AFTER',
        ]);

        $this->executionsTab()
            ->assertSee('MARKER-BEFORE password=[REDACTED]; MARKER-AFTER')
            ->assertDontSee('NotARealPw123');
    }

    public function test_run_text_of_a_personal_agent_is_only_shown_to_its_owner_and_admins(): void
    {
        $this->agent->update(['scope' => AgentScope::Personal, 'owner_user_id' => $this->user->id]);
        $this->makeExecution(['status' => 'failed', 'error_message' => 'MARKER-ERROR-TEXT']);

        $this->executionsTab()->assertSee('View details')->assertSee('MARKER-TASK-TEXT');

        foreach (['member' => false, 'admin' => true] as $role => $isShown) {
            $colleague = User::factory()->create(['current_team_id' => $this->team->id]);
            $this->team->users()->attach($colleague, ['role' => $role]);
            $this->actingAs($colleague);

            $component = $this->executionsTab()->assertSee('7 credits');
            foreach (['View details', 'MARKER-TASK-TEXT', 'MARKER-RESULT-TEXT', 'MARKER-ERROR-TEXT'] as $text) {
                $isShown ? $component->assertSee($text) : $component->assertDontSee($text);
            }
        }
    }

    public function test_runs_of_another_team_or_agent_are_not_shown(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other',
            'slug' => 'other-'.uniqid(),
            'owner_id' => $otherOwner->id,
            'settings' => [],
        ]);
        $otherAgent = Agent::factory()->create(['team_id' => $this->team->id]);

        $this->makeExecution();
        foreach (['TEAM' => ['team_id' => $otherTeam->id], 'AGENT' => ['agent_id' => $otherAgent->id]] as $name => $owner) {
            $this->makeExecution($owner + [
                'status' => 'failed',
                'input' => ['task' => "FOREIGN-{$name}-INPUT"],
                'output' => ['result' => "FOREIGN-{$name}-OUTPUT"],
                'error_message' => "FOREIGN-{$name}-ERROR",
            ]);
        }

        $this->executionsTab()
            ->assertSee('MARKER-TASK-TEXT')
            ->assertDontSee('FOREIGN-');
    }
}
