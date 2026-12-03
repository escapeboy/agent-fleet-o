<?php

namespace Tests\Feature\Livewire\Policies;

use App\Domain\Agent\Actions\CreateAgentPolicyAction;
use App\Domain\Agent\Actions\UpdateAgentPolicyAction;
use App\Domain\Agent\Models\AgentPolicy;
use App\Domain\Shared\Models\Team;
use App\Livewire\Policies\PolicyDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PolicyVersionCompareTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->team] = $this->makeUserWithTeam('A');
        $this->actingAs($this->user);
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function makeUserWithTeam(string $prefix): array
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => $prefix.' '.bin2hex(random_bytes(3)),
            'slug' => strtolower($prefix).'-'.bin2hex(random_bytes(3)),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);

        return [$user->fresh(), $team];
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function makePolicy(array $rules = []): AgentPolicy
    {
        return app(CreateAgentPolicyAction::class)->execute(
            teamId: $this->team->id, name: 'Compare Me', rules: $rules,
        );
    }

    public function test_compare_shows_changed_rule_between_version_and_current(): void
    {
        $policy = $this->makePolicy(['risk_ceiling' => 'low']);
        $v1Id = $policy->current_version_id;
        $current = $policy->currentVersion->rules;
        $current['risk_ceiling'] = 'critical';
        $policy = app(UpdateAgentPolicyAction::class)->execute(policy: $policy, rules: $current);

        $component = Livewire::test(PolicyDetailPage::class, ['policy' => $policy])
            ->call('compare', $v1Id)
            ->assertSet('compareVersionId', $v1Id)
            ->assertSee('Compare with current')
            ->assertSee('$.risk_ceiling');

        $diff = $component->viewData('diff');
        $this->assertSame([
            ['type' => 'change', 'path' => '$.risk_ceiling', 'left' => 'low', 'right' => 'critical'],
        ], $diff);
    }

    public function test_compare_fills_default_rules_on_both_sides(): void
    {
        $policy = $this->makePolicy();
        $v1Id = $policy->current_version_id;
        $policy = app(UpdateAgentPolicyAction::class)->execute(policy: $policy, rules: ['risk_ceiling' => 'high']);

        $diff = Livewire::test(PolicyDetailPage::class, ['policy' => $policy])
            ->call('compare', $v1Id)
            ->viewData('diff');

        $this->assertSame([
            ['type' => 'change', 'path' => '$.risk_ceiling', 'left' => 'medium', 'right' => 'high'],
        ], $diff);
    }

    public function test_compare_identical_rules_reports_no_differences(): void
    {
        $policy = $this->makePolicy(['risk_ceiling' => 'low']);
        $v1Id = $policy->current_version_id;
        $policy = app(UpdateAgentPolicyAction::class)->execute(policy: $policy, rules: $policy->currentVersion->rules);

        $component = Livewire::test(PolicyDetailPage::class, ['policy' => $policy])
            ->call('compare', $v1Id)
            ->assertSee('No differences');

        $this->assertSame([], $component->viewData('diff'));
    }

    public function test_compare_rejects_version_of_another_policy(): void
    {
        $policy = $this->makePolicy(['risk_ceiling' => 'low']);
        $sibling = app(CreateAgentPolicyAction::class)->execute(
            teamId: $this->team->id, name: 'Sibling', rules: ['risk_ceiling' => 'critical', 'sensitive_paths' => ['secret/sibling/**']],
        );

        Livewire::test(PolicyDetailPage::class, ['policy' => $policy])
            ->call('compare', $sibling->current_version_id)
            ->assertStatus(404)
            ->assertDontSee('secret/sibling/**');

        [, $otherTeam] = $this->makeUserWithTeam('B');
        $foreign = app(CreateAgentPolicyAction::class)->execute(
            teamId: $otherTeam->id, name: 'Foreign', rules: ['sensitive_paths' => ['secret/foreign/**']],
        );

        Livewire::test(PolicyDetailPage::class, ['policy' => $policy])
            ->call('compare', $foreign->current_version_id)
            ->assertStatus(404)
            ->assertDontSee('secret/foreign/**');
    }

    public function test_clear_compare_hides_panel(): void
    {
        $policy = $this->makePolicy(['risk_ceiling' => 'low']);
        $v1Id = $policy->current_version_id;
        $policy = app(UpdateAgentPolicyAction::class)->execute(policy: $policy, rules: ['risk_ceiling' => 'critical']);

        $component = Livewire::test(PolicyDetailPage::class, ['policy' => $policy])
            ->call('compare', $v1Id)
            ->assertSee('policy-version-compare')
            ->call('clearCompare')
            ->assertSet('compareVersionId', null)
            ->assertDontSee('policy-version-compare');

        $this->assertNull($component->viewData('diff'));
        $this->assertNull($component->viewData('compareVersion'));
    }
}
