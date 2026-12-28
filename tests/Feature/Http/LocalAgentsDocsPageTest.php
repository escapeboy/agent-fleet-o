<?php

namespace Tests\Feature\Http;

use App\Domain\Agent\DTOs\CommandRule;
use App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Http\Controllers\DocsController;
use App\Infrastructure\AI\Gateways\ClaudeCodeSettingsBuilder;
use App\Infrastructure\AI\Services\ClaudeCodeUsageMeter;
use Tests\TestCase;

/**
 * Covers the public /docs/local-agents reference page.
 */
class LocalAgentsDocsPageTest extends TestCase
{
    // No RefreshDatabase — every page under test is a pure render.

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_local_agents_docs_page_renders_key_sections(): void
    {
        $response = $this->get('/docs/local-agents');

        $response->assertOk();
        $response->assertSee('How Claude Code is controlled');
        $response->assertSee('--permission-mode dontAsk', false);
        $response->assertSee('Bash(sudo:*)', false);
        // Bridge runs get no --settings list and no approvals, so the page must say so.
        $response->assertSee('Runs that go through the bridge do not receive this list');
        $response->assertDontSee('on the local machine or through the bridge');
        $response->assertSee('Approvals for refused tool calls');
        $response->assertSee('claude_code_permission');
        $response->assertSee('Shell command rules');
        $response->assertSee('Codex');
        $response->assertSee('codex exec --json --full-auto', false);
        $response->assertSee('Troubleshooting');
        $response->assertSee('Claude Code rejected the selected model');
        // The error a model problem actually raises (LocalAgentModelUnavailableException).
        $response->assertSee('says it does not exist or this account has no access to it');
        $response->assertSee('At most '.CreatePermissionDenialProposalsAction::MAX_PROPOSALS_PER_RUN.' requests');
        $response->assertSee(ClaudeCodeSettingsBuilder::GRANTS_CONFIG_KEY);
        // allow_shell has no form switch, so the page must say how to set it.
        $response->assertSee('"allow_shell": false', false);
    }

    public function test_troubleshooting_lists_every_configured_claude_code_model(): void
    {
        $models = config('llm_providers.claude-code.models');
        $this->assertIsArray($models);
        $this->assertNotEmpty($models);

        $response = $this->get('/docs/local-agents');
        $response->assertOk();

        foreach ($models as $key => $model) {
            $response->assertSee((string) $key, false);
            $response->assertSee($model['label']);
        }
    }

    public function test_command_rules_section_shows_defaults_and_where_they_are_enforced(): void
    {
        $response = $this->get('/docs/local-agents');
        $response->assertOk();

        foreach (CommandRule::defaults() as $rule) {
            $response->assertSee($rule->toLine());
        }

        $response->assertDontSee('not yet enforced');
        $response->assertSee('enforced only for Claude Code started directly on the FleetQ host, including the hosted VPS runner');
        $response->assertSee('Bridge and Codex runs are not covered');
        $response->assertSee('not a sandbox');
        $response->assertSee('git -C dir push', false);
        $response->assertSee('from the next run');
    }

    public function test_usage_and_limits_section_renders(): void
    {
        $response = $this->get('/docs/local-agents');

        $response->assertOk();
        $response->assertSee('Usage and limits');
        $response->assertSee('local_agent_usage_get');
        $response->assertSee('5-hour');
        $response->assertSee('Weekly');
        $response->assertSee('zero credits');
        // 'zero credits' is already in the intro, so also check the section's own token sentence.
        $response->assertSee('real input, output and cache token counts');
        $response->assertSee('hit its usage limit');
        $response->assertSee('up to '.ExecuteCrewTaskJob::MAX_LIMIT_WAITS.' times per attempt');
        $response->assertSee('Agent and skill steps in workflows and playbooks also wait for the reset');
        // The usage tool exists only on the full MCP server and is super-admin only on the cloud.
        $response->assertSee('/mcp/full', false);
        $response->assertSee('open to super-admins only');
        $response->assertSee('for up to '.intdiv(ClaudeCodeUsageMeter::TTL_SECONDS, 86400).' days');
    }

    public function test_session_resume_section_renders(): void
    {
        $response = $this->get('/docs/local-agents');

        $response->assertOk();
        $response->assertSee('Session resume for crew tasks');
        $response->assertSee('only when the system prompt, working directory and model are unchanged');
        $response->assertSee('starts one fresh session');
    }

    public function test_vps_runner_is_described_as_permission_controlled(): void
    {
        $response = $this->get('/docs/local-agents');

        $response->assertOk();
        $response->assertSee('The hosted VPS runner, available to super-admins only, receives the same list');
        $response->assertDontSee('is not covered by this list');
        // The permission list is not a sandbox, so the page must not call the runner safe.
        $response->assertDontSee('run Claude Code safely on a VPS');
    }

    public function test_page_is_registered_and_linked(): void
    {
        $this->assertContains('local-agents', DocsController::PAGES);

        $href = 'href="'.route('docs.show', 'local-agents').'"';

        $this->get('/docs/agents')->assertOk()->assertSee($href, false);
        $this->get('/docs/mcp-server')->assertOk()->assertSee($href, false);

        $html = $this->get('/docs/local-agents')->assertOk()->getContent();
        $this->assertIsString($html);
        $this->assertMatchesRegularExpression(
            '#<a href="'.preg_quote(route('docs.show', 'local-agents'), '#').'"\s+class="[^"]*bg-primary-50[^"]*"#',
            $html,
        );
    }

    public function test_sitemap_includes_local_agents_docs(): void
    {
        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $response->assertSee(url('/docs/local-agents'), false);
    }
}
