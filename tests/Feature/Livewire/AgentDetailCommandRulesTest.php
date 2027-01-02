<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Gateways\ClaudeCodeSettingsBuilder;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailCommandRulesTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'T',
            'slug' => 't-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => ['reasoning_effort' => 'high'],
        ]);
    }

    public function test_start_edit_fills_the_seed_defaults(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->assertSet('editCommandRules', "ask: git push\nask: rm -rf\nblock: sudo");
    }

    public function test_form_hint_states_where_rules_are_enforced(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->assertSee('Enforced only for Claude Code started directly on the FleetQ host')
            ->assertSee('not for bridge or Codex runs')
            ->assertDontSee('not yet applied');
    }

    public function test_start_edit_shows_stored_rules(): void
    {
        $this->agent->update(['config' => ['command_rules' => [['prefix' => 'npm publish', 'action' => 'block']]]]);

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent->fresh()])
            ->call('startEdit')
            ->assertSet('editCommandRules', 'block: npm publish');
    }

    public function test_save_stores_the_rules(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editCommandRules', "block: npm publish\n\n  ask:   git push  \n")
            ->call('save')
            ->assertHasNoErrors();

        $config = $this->agent->fresh()->config;
        $this->assertSame([
            ['prefix' => 'npm publish', 'action' => 'block'],
            ['prefix' => 'git push', 'action' => 'ask'],
        ], $config['command_rules']);
        $this->assertSame('high', $config['reasoning_effort']);
    }

    public function test_saving_the_defaults_leaves_the_key_out(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertArrayNotHasKey('command_rules', $this->agent->fresh()->config);
    }

    public function test_empty_textarea_stores_no_rules(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editCommandRules', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([], $this->agent->fresh()->config['command_rules']);
    }

    public function test_invalid_line_shows_an_error_and_writes_nothing(): void
    {
        $originalName = $this->agent->name;

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('startEdit')
            ->set('editName', 'Renamed agent')
            ->set('editCommandRules', "ask: git push\nmaybe: ls")
            ->call('save')
            ->assertHasErrors(['editCommandRules']);

        $fresh = $this->agent->fresh();
        $this->assertSame($originalName, $fresh->name);
        $this->assertSame(['reasoning_effort' => 'high'], $fresh->config);
    }

    public function test_command_is_tested_against_the_unsaved_rules(): void
    {
        $this->editor()
            ->set('editCommandRules', 'block: npm publish')
            ->set('commandToTest', 'npm publish')
            ->call('testCommand')
            ->assertHasNoErrors()
            ->assertSet('commandTestResult.action', 'block')
            ->assertSet('commandTestResult.matched', [['rule' => 'block: npm publish', 'granted' => false]])
            ->assertSee('Matching rules')
            ->assertSee('block: npm publish');

        $this->assertSame(['reasoning_effort' => 'high'], $this->agent->fresh()->config);
    }

    public function test_compound_command_shows_every_matching_rule(): void
    {
        $this->editor()
            ->set('commandToTest', 'ls && git push && sudo reboot')
            ->call('testCommand')
            ->assertSet('commandTestResult.action', 'block')
            ->assertSet('commandTestResult.label', 'Block')
            ->assertSee('ask: git push')
            ->assertSee('block: sudo')
            ->assertDontSee('No rule matched')
            ->set('commandToTest', 'ls')
            ->call('testCommand')
            ->assertSet('commandTestResult.action', 'allow')
            ->assertSee('No rule matched');
    }

    public function test_hidden_parts_are_reported(): void
    {
        $this->editor()
            ->set('commandToTest', 'sh -c "git push"')
            ->call('testCommand')
            ->assertSet('commandTestResult.action', 'ask')
            ->assertSet('commandTestResult.unverifiable', true)
            ->assertSee('could not be verified')
            ->set('commandToTest', 'echo $(ls) && sudo reboot')
            ->call('testCommand')
            ->assertSet('commandTestResult.action', 'block')
            ->assertSet('commandTestResult.unverifiable', true)
            ->assertSee('could not be verified');
    }

    public function test_without_rules_a_hidden_command_is_allowed_as_in_a_run(): void
    {
        foreach (['', " \n\n"] as $emptyRules) {
            foreach (['sh -c "git push"', 'echo $(date)', "echo 'x"] as $command) {
                $this->editor()
                    ->set('editCommandRules', $emptyRules)
                    ->set('commandToTest', $command)
                    ->call('testCommand')
                    ->assertHasNoErrors()
                    ->assertSet('commandTestResult.action', 'allow')
                    ->assertSet('commandTestResult.label', 'Allow')
                    ->assertSee('There are no shell command rules, so none are enforced')
                    ->assertDontSee('could not be verified')
                    ->assertDontSee('In a run this command is refused');
            }
        }
    }

    public function test_an_existing_approval_lifts_an_ask_rule(): void
    {
        $this->agent->update(['config' => [
            ClaudeCodeSettingsBuilder::GRANTS_CONFIG_KEY => ['allow' => ['Bash(git push:*)']],
        ]]);

        $this->editor()
            ->set('commandToTest', 'git push')
            ->call('testCommand')
            ->assertSet('commandTestResult.action', 'allow')
            ->assertSee('ask: git push')
            ->assertSee('lifted by an existing approval');
    }

    public function test_an_approval_is_only_promised_when_one_can_be_given(): void
    {
        $promise = 'In a run this command is refused now, and an approval applies';
        $noApproval = 'no approval can lift it';

        $this->editor()
            ->set('editCommandRules', "ask: git push\nask: sudo")
            ->set('commandToTest', 'git push')
            ->call('testCommand')
            ->assertSet('commandTestResult.approvable', true)
            ->assertSee($promise)
            ->assertDontSee($noApproval)
            ->set('commandToTest', 'git push && sudo reboot')
            ->call('testCommand')
            ->assertSet('commandTestResult.action', 'ask')
            ->assertSet('commandTestResult.approvable', false)
            ->assertSee($noApproval)
            ->assertDontSee($promise);

        $this->agent->update(['config' => ['allow_shell' => false]]);

        $this->editor()
            ->set('commandToTest', 'git push')
            ->call('testCommand')
            ->assertSet('commandTestResult.action', 'ask')
            ->assertSee($noApproval)
            ->assertDontSee($promise);
    }

    public function test_testing_a_command_keeps_the_errors_of_a_failed_save(): void
    {
        $this->editor()
            ->set('editName', '')
            ->call('save')
            ->assertHasErrors(['editName'])
            ->call('testCommand')
            ->assertHasErrors(['editName', 'commandToTest'])
            ->set('commandToTest', 'ls')
            ->call('testCommand')
            ->assertHasErrors(['editName'])
            ->assertHasNoErrors(['commandToTest'])
            ->assertSet('commandTestResult.action', 'allow');
    }

    public function test_invalid_rule_line_gives_an_error_and_no_result(): void
    {
        $this->editor()
            ->set('commandToTest', 'ls')
            ->call('testCommand')
            ->assertNotSet('commandTestResult', null)
            ->set('editCommandRules', "ask: git push\nmaybe: ls")
            ->call('testCommand')
            ->assertHasErrors(['editCommandRules'])
            ->assertSee('Line 2:')
            ->assertSet('commandTestResult', null);
    }

    public function test_empty_or_too_long_command_gives_an_error(): void
    {
        $this->editor()
            ->call('testCommand')
            ->assertHasErrors(['commandToTest' => 'required'])
            ->set('commandToTest', str_repeat('a', 2001))
            ->call('testCommand')
            ->assertHasErrors(['commandToTest' => 'max'])
            ->assertSet('commandTestResult', null);
    }

    public function test_the_result_is_cleared_when_it_goes_stale(): void
    {
        $page = $this->editor()->set('commandToTest', 'ls');

        $page->call('testCommand')
            ->set('editCommandRules', 'block: ls')
            ->assertSet('commandTestResult', null);

        $page->call('testCommand')
            ->set('commandToTest', 'ls -la')
            ->assertSet('commandTestResult', null);

        $page->call('testCommand')
            ->call('cancelEdit')
            ->assertSet('commandTestResult', null)
            ->assertSet('commandToTest', '');

        $page->call('startEdit')
            ->set('commandToTest', 'ls')
            ->call('testCommand')
            ->call('startEdit')
            ->assertSet('commandTestResult', null)
            ->assertSet('commandToTest', '');
    }

    private function editor(): Testable
    {
        return Livewire::test(AgentDetailPage::class, ['agent' => $this->agent->fresh()])->call('startEdit');
    }
}
