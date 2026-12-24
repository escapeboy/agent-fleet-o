<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\CloneAgentAction;
use App\Domain\Agent\Actions\CreateAgentPolicyAction;
use App\Domain\Agent\Enums\AgentHookPosition;
use App\Domain\Agent\Enums\AgentHookType;
use App\Domain\Agent\Enums\AgentPolicyStatus;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Agent\Models\AgentPolicy;
use App\Domain\AgentChatProtocol\Enums\AgentChatVisibility;
use App\Domain\Knowledge\Models\KnowledgeBase;
use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Models\Skill;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Models\Toolset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class CloneAgentActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Clone Team',
            'slug' => 'clone-team-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
    }

    /** @param  array<string, mixed>  $attributes */
    private function agent(array $attributes = []): Agent
    {
        return Agent::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'name' => 'Support Bot',
            'slug' => 'support-bot',
        ], $attributes));
    }

    private function duplicate(Agent $source, ?string $name = null): Agent
    {
        return app(CloneAgentAction::class)->execute($source, $name, $this->user->id);
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $table, Agent $agent, string $key): array
    {
        return DB::table($table)->where('agent_id', $agent->id)->orderBy($key)->get()
            ->map(function (object $row): array {
                $data = (array) $row;
                unset($data['agent_id'], $data['created_at'], $data['updated_at']);

                return $data;
            })
            ->all();
    }

    public function test_copies_every_tool_pivot_column_and_skills_without_double_encoding(): void
    {
        $source = $this->agent();
        $tool = Tool::factory()->create(['team_id' => $this->team->id]);
        $skill = Skill::factory()->create(['team_id' => $this->team->id]);
        $source->tools()->attach($tool->id, [
            'priority' => 3,
            'overrides' => ['timeout' => 5],
            'approval_mode' => 'ask',
            'approval_timeout_minutes' => 45,
            'approval_timeout_action' => 'allow',
            'approval_conditions' => [['arg' => 'amount', 'op' => 'gt', 'value' => 100, 'action' => 'require_approval']],
        ]);
        DB::table('agent_tool')->where('agent_id', $source->id)->update(['permission_level' => 'read_only']);
        $source->skills()->attach($skill->id, ['priority' => 2, 'overrides' => ['tone' => 'calm']]);

        $clone = $this->duplicate($source);

        $this->assertSame($this->rows('agent_tool', $source, 'tool_id'), $this->rows('agent_tool', $clone, 'tool_id'));
        $this->assertSame($this->rows('agent_skill', $source, 'skill_id'), $this->rows('agent_skill', $clone, 'skill_id'));

        $row = $this->rows('agent_tool', $clone, 'tool_id')[0];
        $this->assertSame('read_only', $row['permission_level']);
        $this->assertSame(['timeout' => 5], json_decode($row['overrides'], true));
        $this->assertSame('amount', json_decode($row['approval_conditions'], true)[0]['arg']);
    }

    public function test_copies_toolsets_knowledge_bases_and_instance_hooks_only(): void
    {
        $source = $this->agent();
        $toolset = Toolset::create(['team_id' => $this->team->id, 'name' => 'Set', 'slug' => 'set', 'tool_ids' => []]);
        $source->toolsets()->attach($toolset->id, ['priority' => 4, 'auto_select' => true]);
        $base = KnowledgeBase::create(['team_id' => $this->team->id, 'name' => 'Docs']);
        $source->knowledgeBases()->attach($base->id);

        foreach (['Own hook' => $source->id, 'Team hook' => null] as $name => $agentId) {
            AgentHook::create([
                'team_id' => $this->team->id,
                'agent_id' => $agentId,
                'name' => $name,
                'position' => AgentHookPosition::PreExecute,
                'type' => AgentHookType::Guardrail,
                'config' => ['rules' => []],
                'priority' => 50,
                'enabled' => true,
            ]);
        }

        $clone = $this->duplicate($source);

        $this->assertSame($this->rows('agent_toolset', $source, 'toolset_id'), $this->rows('agent_toolset', $clone, 'toolset_id'));
        $this->assertSame($this->rows('agent_knowledge_base', $source, 'knowledge_base_id'), $this->rows('agent_knowledge_base', $clone, 'knowledge_base_id'));
        $hooks = AgentHook::where('agent_id', $clone->id)->get();
        $this->assertSame(['Own hook'], $hooks->pluck('name')->all());
        $this->assertSame(['rules' => []], $hooks->first()->config);
        $this->assertSame(3, AgentHook::count());
    }

    public function test_clone_is_disabled_with_unique_slug_and_fresh_runtime_state(): void
    {
        $source = $this->agent([
            'budget_cap_credits' => 500,
            'budget_spent_credits' => 120,
            'budget_period_started_at' => now(),
            'equivocation_count' => 3,
            'last_equivocated_at' => now(),
            'last_health_check' => now(),
            'risk_score' => 7.5,
            'risk_profile' => ['level' => 'high'],
            'risk_profile_updated_at' => now(),
            'chat_protocol_enabled' => true,
            'chat_protocol_visibility' => 'public',
            'chat_protocol_slug' => 'support-public',
            'chat_protocol_secret' => 'test-value',
            'mcp_endpoint_enabled' => true,
            'heartbeat_definition' => ['enabled' => true, 'cron' => '0 * * * *', 'prompt' => 'Check', 'next_run_at' => now()->toIso8601String()],
            'config' => ['is_chatbot_agent' => true, 'reasoning_effort' => 'low'],
        ]);
        $source->forceFill(['budget_warned_at' => now()])->save();
        $this->agent(['name' => 'Old copy', 'slug' => 'support-bot-copy'])->delete();

        $clone = $this->duplicate($source)->fresh();

        $this->assertSame('Support Bot (copy)', $clone->name);
        $this->assertSame('support-bot-copy-1', $clone->slug);
        $this->assertSame(AgentStatus::Disabled, $clone->status);
        $this->assertSame($this->team->id, $clone->team_id);
        $this->assertSame(500, $clone->budget_cap_credits);
        $this->assertSame(0, $clone->budget_spent_credits);
        $this->assertSame(0, $clone->equivocation_count);

        foreach (['budget_period_started_at', 'budget_warned_at', 'last_health_check', 'last_equivocated_at', 'risk_score', 'risk_profile', 'risk_profile_updated_at', 'chat_protocol_slug', 'chat_protocol_secret'] as $field) {
            $this->assertNull($clone->getAttribute($field), $field);
        }

        $this->assertFalse($clone->chat_protocol_enabled);
        $this->assertSame(AgentChatVisibility::Private, $clone->getAttribute('chat_protocol_visibility'));
        $this->assertFalse($clone->mcp_endpoint_enabled);
        $this->assertSame(
            ['cron' => '0 * * * *', 'prompt' => 'Check', 'enabled' => false],
            array_merge(['cron' => null, 'prompt' => null], (array) $clone->getAttribute('heartbeat_definition')),
        );
        $this->assertSame(['reasoning_effort' => 'low'], $clone->config);
        $this->assertSame(1, DB::table('agent_runtime_states')->where('agent_id', $clone->id)->where('team_id', $this->team->id)->count());
    }

    public function test_clone_keeps_the_run_cap_but_not_the_run_counter(): void
    {
        $source = $this->agent();
        $source->forceFill([
            'run_cap' => 5,
            'run_cap_window_hours' => 72,
            'run_window_count' => 5,
            'run_window_started_at' => now(),
            'run_cap_notified_at' => now(),
        ])->save();

        $clone = $this->duplicate($source)->fresh();

        $this->assertSame(5, $clone->run_cap);
        $this->assertSame(72, $clone->run_cap_window_hours);
        $this->assertSame(0, $clone->run_window_count);
        $this->assertNull($clone->run_window_started_at);
        $this->assertNull($clone->run_cap_notified_at);
    }

    public function test_long_names_are_shortened_to_fit(): void
    {
        $source = $this->agent(['name' => str_repeat('a', 255), 'slug' => 'long']);

        $clone = $this->duplicate($source, '  ');

        $this->assertSame(255, mb_strlen($clone->name));
        $this->assertStringEndsWith(' (copy)', $clone->name);
    }

    public function test_copies_the_active_agent_policy_as_the_clones_own(): void
    {
        $source = $this->agent();
        app(CreateAgentPolicyAction::class)->execute(
            teamId: $this->team->id,
            name: 'Strict',
            agentId: $source->id,
            rules: ['max_tool_calls' => 3],
            enabled: true,
        );

        $clone = $this->duplicate($source);

        $policy = AgentPolicy::where('agent_id', $clone->id)->where('status', AgentPolicyStatus::Active)->sole();
        $this->assertSame('Strict', $policy->name);
        $this->assertTrue($policy->enabled);
        $this->assertSame(3, $policy->currentVersion->rules['max_tool_calls']);
        $this->assertSame($this->user->id, $policy->currentVersion->created_by);
        $this->assertSame(1, AgentPolicy::where('agent_id', $source->id)->where('status', AgentPolicyStatus::Active)->count());
    }

    public function test_platform_agents_are_not_cloned(): void
    {
        $source = $this->agent();
        $source->team_id = null;

        $this->expectException(InvalidArgumentException::class);

        $this->duplicate($source);
    }
}
