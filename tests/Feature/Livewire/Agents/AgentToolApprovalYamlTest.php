<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Models\Tool;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class AgentToolApprovalYamlTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Tool $payTool;

    private Tool $readTool;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Approval Yaml Team',
            'slug' => 'approval-yaml-'.bin2hex(random_bytes(3)),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user->fresh());

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'Payments Bot', 'slug' => 'payments-bot']);
        $this->payTool = Tool::factory()->create(['team_id' => $this->team->id, 'slug' => 'send-payment']);
        $this->readTool = Tool::factory()->create(['team_id' => $this->team->id, 'slug' => 'read-file']);
        $this->agent->tools()->attach($this->payTool->id, [
            'priority' => 0,
            'approval_mode' => 'auto',
            'approval_conditions' => [['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'action' => 'require_approval']],
        ]);
        $this->agent->tools()->attach($this->readTool->id, ['priority' => 1]);
    }

    private function pivot(Tool $tool): object
    {
        $row = DB::table('agent_tool')
            ->where('agent_id', $this->agent->id)
            ->where('tool_id', $tool->id)
            ->first();
        $this->assertNotNull($row);

        return $row;
    }

    private function storedConditions(Tool $tool): mixed
    {
        $raw = $this->pivot($tool)->approval_conditions;

        return $raw === null ? null : json_decode((string) $raw, true);
    }

    public function test_download_returns_yaml_with_slugs_and_conditions(): void
    {
        $component = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->call('downloadToolApprovalsYaml')
            ->assertFileDownloaded('payments-bot.tool-approvals.yaml');

        $yaml = base64_decode($component->effects['download']['content']);
        $doc = Yaml::parse($yaml);

        $this->assertSame('AgentToolApprovals', $doc['kind']);
        $this->assertSame(['read-file', 'send-payment'], array_column($doc['tools'], 'tool'));
        $this->assertSame(
            [['arg' => 'amount', 'op' => 'gt', 'value' => 1000, 'action' => 'require_approval']],
            $doc['tools'][1]['conditions'],
        );
    }

    public function test_import_updates_pivot_rows_of_attached_tools(): void
    {
        $yaml = "apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\ntools:\n"
            ."  - tool: send-payment\n    mode: auto\n    timeout_minutes: 30\n    timeout_action: deny\n    conditions: []\n"
            ."  - tool: read-file\n    mode: ask\n    timeout_minutes: 10\n    timeout_action: allow\n    conditions:\n"
            ."      - { arg: path, op: contains, value: secrets, action: block, reason: No secrets }\n";

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('toolApprovalYamlImport', $yaml)
            ->call('importToolApprovalsYaml')
            ->assertHasNoErrors()
            ->assertSet('toolApprovalYamlImport', '')
            ->assertDispatched('notify');

        $read = $this->pivot($this->readTool);
        $this->assertSame('ask', $read->approval_mode);
        $this->assertSame(10, (int) $read->approval_timeout_minutes);
        $this->assertSame('allow', $read->approval_timeout_action);
        $this->assertSame(
            [['arg' => 'path', 'op' => 'contains', 'value' => 'secrets', 'action' => 'block', 'reason' => 'No secrets']],
            $this->storedConditions($this->readTool),
        );
        $this->assertNull($this->storedConditions($this->payTool));
        $this->assertSame(1, (int) $this->pivot($this->readTool)->priority);
    }

    public function test_import_with_unknown_slug_changes_nothing_and_attaches_nothing(): void
    {
        $yaml = "apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\ntools:\n"
            ."  - tool: read-file\n    mode: deny\n"
            ."  - tool: not-attached\n    mode: ask\n";

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('toolApprovalYamlImport', $yaml)
            ->call('importToolApprovalsYaml')
            ->assertHasErrors('toolApprovalYamlImport');

        $this->assertNotSame('deny', $this->pivot($this->readTool)->approval_mode);
        $this->assertSame(2, DB::table('agent_tool')->where('agent_id', $this->agent->id)->count());
    }

    public function test_import_with_invalid_document_reports_error(): void
    {
        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('toolApprovalYamlImport', "apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\ntools:\n  - tool: read-file\n    mode: yolo\n")
            ->call('importToolApprovalsYaml')
            ->assertHasErrors('toolApprovalYamlImport');

        $this->assertNotNull($this->storedConditions($this->payTool));
    }

    public function test_agent_of_another_team_is_forbidden(): void
    {
        $other = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-'.bin2hex(random_bytes(3)),
            'owner_id' => $other->id,
            'settings' => [],
        ]);
        $other->update(['current_team_id' => $otherTeam->id]);
        $otherTeam->users()->attach($other, ['role' => 'owner']);

        $component = Livewire::test(AgentDetailPage::class, ['agent' => $this->agent]);
        $this->actingAs($other->fresh());

        $component->call('downloadToolApprovalsYaml')->assertForbidden();

        Livewire::test(AgentDetailPage::class, ['agent' => $this->agent])
            ->set('toolApprovalYamlImport', "apiVersion: fleetq.io/v1\nkind: AgentToolApprovals\ntools:\n  - tool: read-file\n    mode: deny\n")
            ->call('importToolApprovalsYaml')
            ->assertForbidden();

        $this->assertNotSame('deny', $this->pivot($this->readTool)->approval_mode);
    }
}
