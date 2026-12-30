<?php

namespace Tests\Feature\Livewire\Triggers;

use App\Domain\Project\Enums\ProjectStatus;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Models\Signal;
use App\Domain\Trigger\Enums\TriggerRuleStatus;
use App\Domain\Trigger\Models\TriggerRule;
use App\Livewire\Triggers\TriggerRulesPage;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class TriggerRulePreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Test Team',
            'slug' => 'test-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    public function test_preview_shows_match_and_no_match_by_conditions(): void
    {
        $rule = $this->makeRule(['conditions' => ['amount' => ['gte' => 100]]]);
        $high = $this->makeSignal(['amount' => 150]);
        $low = $this->makeSignal(['amount' => 50]);

        $component = $this->preview($rule)->assertSee('Match')->assertSee('No match');

        $outcomes = $this->outcomes($component);
        $this->assertSame('match', $outcomes[$high->id]);
        $this->assertSame('no_match', $outcomes[$low->id]);
        $this->assertCount(2, $outcomes);
    }

    public function test_preview_shows_mapped_input_only_for_matches(): void
    {
        $rule = $this->makeRule([
            'conditions' => ['amount' => ['gte' => 100]],
            'input_mapping' => ['order_total' => 'amount'],
        ]);
        $high = $this->makeSignal(['amount' => 150]);
        $low = $this->makeSignal(['amount' => 50]);

        $component = $this->preview($rule)->assertSee('order_total');

        $rows = collect($component->viewData('previewRows'))->keyBy(fn (array $row) => $row['signal']->id);
        $this->assertSame(150, $rows[$high->id]['input']['order_total']);
        $this->assertNull($rows[$low->id]['input']);
    }

    public function test_preview_creates_no_run_and_leaves_rule_unchanged(): void
    {
        $rule = $this->makeRule(['cooldown_seconds' => 600]);
        $this->makeSignal(['amount' => 150]);
        $before = $rule->fresh();

        $this->travel(1)->hours();
        $this->preview($rule);

        $after = $rule->fresh();
        $this->assertSame(0, ProjectRun::count());
        $this->assertSame($before->total_triggers, $after->total_triggers);
        $this->assertEquals($before->last_triggered_at, $after->last_triggered_at);
        $this->assertEquals($before->updated_at, $after->updated_at);
        $this->assertFalse(Cache::has("trigger_debounce:{$rule->id}"));
    }

    public function test_preview_is_team_scoped(): void
    {
        $other = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $rule = $this->makeRule();
        $own = $this->makeSignal(['n' => 1]);
        $foreign = $this->makeSignal(['n' => 2]);
        $teamless = $this->makeSignal(['n' => 3]);
        Signal::withoutGlobalScopes()->whereKey($foreign->id)->update(['team_id' => $other->id]);
        Signal::withoutGlobalScopes()->whereKey($teamless->id)->update(['team_id' => null]);

        $this->assertSame([$own->id], array_keys($this->outcomes($this->preview($rule))));

        $foreignRule = $this->makeRule();
        TriggerRule::withoutGlobalScopes()->whereKey($foreignRule->id)->update(['team_id' => $other->id]);

        $this->withoutExceptionHandling();
        $this->expectException(ModelNotFoundException::class);
        $this->preview($foreignRule);
    }

    public function test_preview_filters_by_source_type_and_supports_imap_alias(): void
    {
        $webhook = $this->makeSignal(['n' => 1], 'webhook');
        $email = $this->makeSignal(['n' => 2], 'email');
        $imap = $this->makeSignal(['n' => 3], 'imap');

        $listed = fn (string $sourceType): array => collect(array_keys($this->outcomes(
            $this->preview($this->makeRule(['source_type' => $sourceType])),
        )))->sort()->values()->all();

        $this->assertSame([$webhook->id], $listed('webhook'));
        $this->assertSame(collect([$email->id, $imap->id])->sort()->values()->all(), $listed('imap'));
        $this->assertSame(collect([$webhook->id, $email->id, $imap->id])->sort()->values()->all(), $listed('*'));
    }

    public function test_preview_marks_signals_the_live_job_would_skip(): void
    {
        $this->team->update(['signal_relevance_threshold' => 0.5]);
        $rule = $this->makeRule();
        $platform = $this->makeSignal(['n' => 1], 'webhook', ['source_native_id' => 'platform:run-1']);
        $low = $this->makeSignal(['n' => 2], 'webhook', ['relevance_score' => 0.2]);

        $component = $this->preview($rule)->assertSee('Skipped');

        $rows = collect($component->viewData('previewRows'))->keyBy(fn (array $row) => $row['signal']->id);

        foreach ([$platform, $low] as $signal) {
            $this->assertSame('skipped', $rows[$signal->id]['outcome']);
            $this->assertNotEmpty($rows[$signal->id]['reason']);
            $this->assertNull($rows[$signal->id]['input']);
        }
    }

    public function test_preview_reports_malformed_rules_instead_of_failing(): void
    {
        $signal = $this->makeSignal(['title' => 'Disk full']);

        $malformed = [
            ['conditions' => ['title' => ['contains' => ['disk', 'cpu']]]],
            ['input_mapping' => ['subject' => ['title']]],
        ];

        foreach ($malformed as $attributes) {
            $component = $this->preview($this->makeRule($attributes))
                ->assertSee('The rule has an invalid condition or input mapping');

            $this->assertSame([$signal->id => 'skipped'], $this->outcomes($component));
        }
    }

    public function test_preview_warns_when_the_linked_project_is_not_in_the_team(): void
    {
        $rule = $this->makeRule();
        $this->preview($rule)->assertDontSee('This rule would not fire now');

        $other = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        Project::withoutGlobalScopes()->whereKey($rule->project_id)->update(['team_id' => $other->id]);

        $this->preview($rule)->assertSee('This rule would not fire now');
    }

    public function test_preview_is_limited_to_the_ten_most_recent_signals(): void
    {
        $rule = $this->makeRule();
        $signals = [];

        foreach (range(1, 11) as $i) {
            $this->travel(1)->minutes();
            $signals[] = $this->makeSignal(['n' => $i]);
        }

        $ids = array_keys($this->outcomes($this->preview($rule)));

        $this->assertCount(10, $ids);
        $this->assertNotContains($signals[0]->id, $ids);
        $this->assertSame($signals[10]->id, $ids[0]);
    }

    public function test_preview_shows_empty_state_and_can_be_closed(): void
    {
        $rule = $this->makeRule();

        $this->preview($rule)
            ->assertSee('No recent signals')
            ->assertSeeHtml('trigger-preview-modal-title')
            ->call('closePreview')
            ->assertSet('previewRuleId', null)
            ->assertDontSeeHtml('trigger-preview-modal-title');
    }

    public function test_fire_action_is_labelled_run_now_and_still_creates_a_run(): void
    {
        $rule = $this->makeRule();
        $this->makeSignal(['amount' => 1]);

        Livewire::test(TriggerRulesPage::class)
            ->assertSee('Run now')
            ->assertSee('Preview')
            ->call('testTrigger', $rule->id);

        $this->assertSame(1, ProjectRun::count());
    }

    private function preview(TriggerRule $rule): Testable
    {
        return Livewire::test(TriggerRulesPage::class)->call('openPreview', $rule->id);
    }

    /**
     * @return array<string, string> signal id => outcome, in listed order
     */
    private function outcomes(Testable $component): array
    {
        return collect($component->viewData('previewRows'))
            ->mapWithKeys(fn (array $row) => [$row['signal']->id => $row['outcome']])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<model-property<Signal>, mixed>  $attributes
     */
    private function makeSignal(array $payload, string $sourceType = 'webhook', array $attributes = []): Signal
    {
        return Signal::create(array_merge([
            'team_id' => $this->team->id,
            'source_type' => $sourceType,
            'source_identifier' => $sourceType.'-test',
            'content_hash' => md5(json_encode($payload).uniqid()),
            'payload' => $payload,
            'received_at' => now(),
        ], $attributes));
    }

    /**
     * @param  array<model-property<TriggerRule>, mixed>  $attributes
     */
    private function makeRule(array $attributes = []): TriggerRule
    {
        $project = Project::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'status' => ProjectStatus::Active,
        ]);

        return TriggerRule::create(array_merge([
            'team_id' => $this->team->id,
            'project_id' => $project->id,
            'name' => 'Amount Rule',
            'source_type' => '*',
            'conditions' => null,
            'input_mapping' => null,
            'cooldown_seconds' => 0,
            'max_concurrent' => 0,
            'status' => TriggerRuleStatus::Active,
        ], $attributes));
    }
}
