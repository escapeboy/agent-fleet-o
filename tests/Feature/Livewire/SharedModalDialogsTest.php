<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Domain\AgentSession\Models\AgentSession;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Integration\Actions\ConnectIntegrationAction;
use App\Domain\Shared\Models\ContactIdentity;
use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Models\Signal;
use App\Domain\Tool\Enums\ToolTemplateCategory;
use App\Domain\Tool\Models\ToolTemplate;
use App\Domain\Tool\Services\McpRegistryClient;
use App\Livewire\AgentChat\ExternalAgentListPage;
use App\Livewire\AgentSessions\AgentSessionDetailPage;
use App\Livewire\Email\EmailTemplateListPage;
use App\Livewire\Email\EmailThemeListPage;
use App\Livewire\Experiments\ExecutionLogPanel;
use App\Livewire\Integrations\IntegrationListPage;
use App\Livewire\KnowledgeGraph\KnowledgeGraphBrowserPage;
use App\Livewire\Memory\KnowledgeSourcesPage;
use App\Livewire\Signals\BugReportDetailPage;
use App\Livewire\Signals\ContactDetailPage;
use App\Livewire\Signals\SignalBrowserPage;
use App\Livewire\Tools\McpMarketplacePage;
use App\Livewire\Tools\ToolTemplateCatalogPage;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SharedModalDialogsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    public function test_register_external_agent_dialog(): void
    {
        $page = Livewire::test(ExternalAgentListPage::class)->set('showRegisterModal', true);

        $this->assertDialog($page, 'register-agent-modal', 'Register a remote agent', "\$wire.set('showRegisterModal', false)");
        $page->assertSeeHtml('wire:submit="register"');
    }

    public function test_cancel_session_dialog(): void
    {
        $page = $this->sessionPage()->set('showCancelConfirm', true);

        $this->assertDialog($page, 'session-cancel-modal', 'Cancel session?', "\$wire.set('showCancelConfirm', false)");
    }

    public function test_fork_session_dialog(): void
    {
        $page = $this->sessionPage()->set('showForkModal', true);

        $this->assertDialog($page, 'session-fork-modal', 'Fork this session', "\$wire.set('showForkModal', false)");
    }

    public function test_new_email_template_dialog(): void
    {
        $page = Livewire::test(EmailTemplateListPage::class)->set('showCreateModal', true);

        $this->assertDialog($page, 'email-template-create-modal', 'New Email Template', "\$wire.set('showCreateModal', false)");
        $page->assertSeeHtml('autofocus');
    }

    public function test_new_email_theme_dialog(): void
    {
        $page = Livewire::test(EmailThemeListPage::class)->set('showCreateModal', true);

        $this->assertDialog($page, 'email-theme-create-modal', 'Create Email Theme', "\$wire.set('showCreateModal', false)");
    }

    public function test_reject_approval_dialog_and_named_reason_field(): void
    {
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
        ]);

        $page = Livewire::test(ExecutionLogPanel::class, ['experimentId' => $experiment->id])
            ->set('rejectingApprovalId', 'approval-1');

        $this->assertDialog($page, 'reject-approval-modal', 'Reject Approval', "\$wire.set('rejectingApprovalId', '')");
        $this->assertMatchesRegularExpression('/<textarea[^>]*aria-label="Reason for rejection"/', $page->html());
    }

    public function test_connect_integration_dialog_is_wide_and_scrolls(): void
    {
        $label = config('integrations.drivers.slack.label');
        $page = Livewire::test(IntegrationListPage::class)->call('openConnectForm', 'slack');

        $this->assertDialog($page, 'integration-connect-modal', 'Connect '.$label, '$wire.closeConnectForm()');
        $this->assertDialogWidth($page, 'max-w-xl');
        $this->assertStringContainsString('overflow-y-auto', $this->dialog($page)->getAttribute('class'));
    }

    public function test_knowledge_graph_view_dialog(): void
    {
        $page = Livewire::test(KnowledgeGraphBrowserPage::class)->set('viewingFact', [
            'id' => 'fact-1',
            'source_name' => 'Alice',
            'source_type' => 'person',
            'relation_type' => 'works_at',
            'edge_type' => 'fact',
            'target_name' => 'Example',
            'target_type' => 'company',
            'fact' => 'Alice works at Example',
            'valid_at' => null,
            'invalid_at' => null,
            'expired_at' => null,
            'attributes' => [],
            'created_at' => null,
            'updated_at' => null,
        ]);

        $this->assertDialog($page, 'kg-view-modal', 'Fact Details', '$wire.closeView()');
        $this->assertDialogWidth($page, 'max-w-lg');
    }

    public function test_knowledge_graph_edit_dialog(): void
    {
        $page = Livewire::test(KnowledgeGraphBrowserPage::class)->set('editingFactId', 'fact-1');

        $this->assertDialog($page, 'kg-edit-modal', 'Edit Fact', '$wire.cancelEdit()');
        $this->assertDialogWidth($page, 'max-w-lg');
    }

    public function test_new_knowledge_base_dialog(): void
    {
        $page = Livewire::test(KnowledgeSourcesPage::class)->set('showCreateModal', true);

        $this->assertDialog($page, 'knowledge-base-create-modal', 'New Knowledge Base', "\$wire.set('showCreateModal', false)");
        $this->assertDialogWidth($page, 'max-w-lg');
    }

    public function test_add_document_dialog(): void
    {
        $page = Livewire::test(KnowledgeSourcesPage::class)->set('ingestKbId', 'kb-1');

        $this->assertDialog($page, 'knowledge-ingest-modal', 'Add Document', "\$wire.set('ingestKbId', null)");
        $this->assertDialogWidth($page, 'max-w-lg');
    }

    public function test_edit_bug_report_dialog_is_wide(): void
    {
        $page = $this->bugReportPage()->call('openEditModal');

        $this->assertDialog($page, 'bug-report-edit-modal', 'Edit Report', "\$wire.set('showEditModal', false)");
        $this->assertDialogWidth($page, 'max-w-xl');
    }

    public function test_assign_bug_report_dialog(): void
    {
        $page = $this->bugReportPage()->set('showAssignModal', true);

        $this->assertDialog($page, 'bug-report-assign-modal', 'Assign Bug Report', "\$wire.set('showAssignModal', false)");
    }

    public function test_merge_contact_dialog(): void
    {
        $contact = ContactIdentity::create(['team_id' => $this->team->id, 'display_name' => 'Target']);
        $page = Livewire::test(ContactDetailPage::class, ['contact' => $contact])->call('toggleMergeModal');

        $this->assertDialog($page, 'contact-merge-modal', 'Merge Contact', "\$wire.set('showMergeModal', false)");
    }

    public function test_assign_signal_dialog(): void
    {
        $page = Livewire::test(SignalBrowserPage::class)->set('showAssignModal', true);

        $this->assertDialog($page, 'signal-assign-modal', 'Assign Signal', "\$wire.set('showAssignModal', false)");
    }

    public function test_install_mcp_server_dialog(): void
    {
        $page = $this->mcpPage()->call('openInstall', 'acme/server');

        $this->assertDialog($page, 'mcp-install-modal', 'Install Acme', '$wire.closeInstall()');
        $this->assertDialogWidth($page, 'max-w-lg');
    }

    public function test_deploy_tool_template_dialog(): void
    {
        $page = $this->deployPage();

        $this->assertDialog($page, 'tool-deploy-modal', 'Deploy Test OCR', '$wire.closeDeployModal()');
        $this->assertDialogWidth($page, 'max-w-lg');
    }

    public function test_integration_connect_error_is_shown_once_inside_the_dialog(): void
    {
        $this->mock(ConnectIntegrationAction::class)
            ->shouldReceive('execute')->andThrow(new RuntimeException('boom-connect'));

        $page = Livewire::test(IntegrationListPage::class)
            ->call('openConnectForm', 'slack')
            ->call('connect');

        $this->assertErrorInDialog($page, 'Connection failed: boom-connect');

        session()->flash('error', 'Ping failed: closed');
        $this->assertErrorOnPage(Livewire::test(IntegrationListPage::class), 'Ping failed: closed');
    }

    public function test_mcp_install_error_is_shown_once_inside_the_dialog(): void
    {
        $page = $this->mcpPage()
            ->call('openInstall', 'acme/server')
            ->set('installCommand', 'rm -rf')
            ->call('install');

        $this->assertErrorInDialog($page, 'Command must be one of');

        session()->flash('error', 'Could not load server details.');
        $this->assertErrorOnPage($this->mcpPage(), 'Could not load server details.');
    }

    public function test_mcp_error_stays_on_the_page_when_permissions_hide_the_dialog(): void
    {
        $this->team->users()->updateExistingPivot($this->user->id, ['role' => 'viewer']);
        session()->flash('error', 'Could not load server details.');

        $page = $this->mcpPage()->set('showInstallModal', true)->set('selectedServer', ['name' => 'Acme']);
        session()->flash('error', 'Could not load server details.');
        $page->call('$refresh');

        $this->assertErrorOnPage($page, 'Could not load server details.');
    }

    public function test_tool_deploy_error_is_shown_once_inside_the_dialog(): void
    {
        $page = $this->deployPage()->call('deploy');

        $this->assertErrorInDialog($page, 'credentials configured');

        session()->flash('error', 'Template not found.');
        $this->assertErrorOnPage(Livewire::test(ToolTemplateCatalogPage::class), 'Template not found.');
    }

    public function test_knowledge_graph_edit_error_is_shown_once_inside_the_dialog(): void
    {
        $page = Livewire::test(KnowledgeGraphBrowserPage::class)
            ->set('editingFactId', 'fact-1')
            ->set('error', 'boom-update');

        $this->assertErrorInDialog($page, 'boom-update');

        $this->assertErrorOnPage($page->set('editingFactId', null), 'boom-update');
    }

    #[DataProvider('views')]
    public function test_view_uses_the_shared_modal(string $view): void
    {
        $source = (string) file_get_contents(resource_path("views/livewire/{$view}.blade.php"));

        $this->assertStringContainsString('<x-modal', $source);
        $this->assertStringNotContainsString('fixed inset-0', $source);
    }

    public static function views(): array
    {
        $views = [
            'agent-chat/external-agent-list-page',
            'agent-sessions/agent-session-detail-page',
            'email/email-template-list-page',
            'email/email-theme-list-page',
            'experiments/execution-log-panel',
            'integrations/integration-list-page',
            'knowledge-graph/knowledge-graph-browser-page',
            'memory/knowledge-sources-page',
            'signals/bug-report-detail',
            'signals/contact-detail-page',
            'signals/signal-browser-page',
            'tools/mcp-marketplace-page',
            'tools/tool-template-catalog-page',
        ];

        return array_combine($views, array_map(fn (string $view) => [$view], $views));
    }

    private function sessionPage(): Testable
    {
        $session = AgentSession::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'status' => 'active',
            'started_at' => now(),
            'last_heartbeat_at' => now(),
        ]);

        return Livewire::test(AgentSessionDetailPage::class, ['agentSession' => $session->id]);
    }

    private function bugReportPage(): Testable
    {
        $signal = Signal::factory()->create([
            'team_id' => $this->team->id,
            'experiment_id' => null,
            'source_type' => 'bug_report',
            'project_key' => 'acme',
            'payload' => ['title' => 'Title', 'description' => 'Description'],
        ]);

        return Livewire::test(BugReportDetailPage::class, ['signal' => $signal]);
    }

    private function mcpPage(): Testable
    {
        $server = [
            'id' => 'acme/server', 'name' => 'Acme', 'description' => 'Test server', 'icon_url' => null,
            'verified' => true, 'use_count' => 0, 'remote' => false, 'homepage' => null,
            'deployment_url' => null, 'tools' => [],
        ];
        $client = $this->mock(McpRegistryClient::class);
        $client->shouldReceive('search')->andReturn(['servers' => [$server], 'pagination' => null, 'error' => null]);
        $client->shouldReceive('getServer')->andReturn($server);

        return Livewire::test(McpMarketplacePage::class);
    }

    private function deployPage(): Testable
    {
        $template = ToolTemplate::create([
            'slug' => 'test-ocr',
            'name' => 'Test OCR',
            'category' => ToolTemplateCategory::Ocr,
            'description' => 'Test OCR template',
            'icon' => '📄',
            'provider' => 'runpod',
            'docker_image' => 'vllm/vllm-openai:latest',
            'model_id' => 'test/model',
            'default_input_schema' => ['type' => 'object'],
            'default_output_schema' => ['type' => 'object'],
            'deploy_config' => ['gpu_type' => 'NVIDIA RTX 4090', 'min_workers' => 0],
            'tool_definitions' => [['name' => 'ocr_extract', 'description' => 'Extract text']],
            'estimated_gpu' => 'NVIDIA RTX 4090',
            'estimated_cost_per_hour' => 440,
            'is_active' => true,
            'sort_order' => 10,
        ]);

        return Livewire::test(ToolTemplateCatalogPage::class)->call('openDeployModal', $template->id);
    }

    private function assertDialog(Testable $page, string $id, string $title, string $close): void
    {
        $page->assertSeeHtml('role="dialog"')
            ->assertSeeHtml('aria-modal="true"')
            ->assertSeeHtml('aria-labelledby="'.$id.'-title"')
            ->assertSeeHtml('aria-label="Close"')
            ->assertSeeHtml('x-trap')
            ->assertSeeHtml('x-on:keydown.escape.window="'.e($close).'"');

        $this->assertMatchesRegularExpression(
            '/<h2[^>]*id="'.$id.'-title"[^>]*>\s*'.preg_quote(e($title), '/').'\s*<\/h2>/',
            $page->html(),
        );
    }

    private function assertDialogWidth(Testable $page, string $class): void
    {
        $this->assertCount(1, $this->nodes($page, '//*[@role="dialog"]/div[contains(@class, "'.$class.'")]'));
    }

    private function dialog(Testable $page): DOMElement
    {
        $node = $this->nodes($page, '//*[@role="dialog"]')[0] ?? null;
        $this->assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    private function assertErrorInDialog(Testable $page, string $text): void
    {
        $this->assertSame(1, substr_count($page->html(true), $text));
        $this->assertCount(1, $this->nodes($page, '//*[@role="dialog"]//*[@role="alert"][contains(., "'.$text.'")]'));
    }

    private function assertErrorOnPage(Testable $page, string $text): void
    {
        $this->assertSame(1, substr_count($page->html(true), $text));
        $this->assertCount(0, $this->nodes($page, '//*[@role="dialog"]'));
    }

    /**
     * @return list<DOMNode>
     */
    private function nodes(Testable $page, string $query): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8">'.$page->html(true));
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $nodes = (new DOMXPath($document))->query($query);
        $this->assertNotFalse($nodes);

        return array_values(iterator_to_array($nodes));
    }
}
