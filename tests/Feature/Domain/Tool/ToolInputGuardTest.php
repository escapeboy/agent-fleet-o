<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Tool;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Actions\ResolveAgentToolsAction;
use App\Domain\Tool\Enums\ToolStatus;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpHttpClient;
use App\Domain\Tool\Services\ToolInputGuard;
use App\Infrastructure\AI\Guardrails\Contracts\ScannerInterface;
use App\Infrastructure\AI\Guardrails\DTOs\ScannerHit;
use App\Infrastructure\AI\Guardrails\ScannerRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Prism\Prism\Facades\Tool as PrismTool;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool as PrismToolObject;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/**
 * Tool-call arguments are scanned for secrets and personal data before the tool
 * runs (ai_safety.tool_input_scan).
 */
class ToolInputGuardTest extends TestCase
{
    use RefreshDatabase;

    private const RESULT = 'Weather: sunny, 24C.';

    private Team $team;

    private Agent $agent;

    private Tool $tool;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ai_safety.tool_input_scan.enabled' => true,
            'ai_safety.tool_output_scan.enabled' => false,
            'decision_rubric.enabled' => false,
        ]);

        $owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Input Guard Team',
            'slug' => 'input-guard-'.Str::lower(Str::random(6)),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);

        $this->agent = Agent::create([
            'id' => (string) Str::uuid7(),
            'team_id' => $this->team->id,
            'name' => 'Input Guard Agent',
            'slug' => 'input-guard-agent',
            'role' => 'assistant',
            'goal' => 'help',
            'backstory' => 'test',
            'provider' => 'anthropic',
            'model' => 'claude-sonnet',
            'status' => AgentStatus::Active,
            'config' => [],
        ]);

        $this->tool = Tool::factory()->create([
            'team_id' => $this->team->id,
            'type' => ToolType::McpHttp,
            'status' => ToolStatus::Active,
            'transport_config' => ['url' => 'https://mcp.example.test/mcp'],
            'tool_definitions' => [[
                'name' => 'get_weather',
                'description' => 'Weather for a city',
                'input_schema' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string', 'description' => 'City']], 'required' => ['city']],
            ]],
        ]);
    }

    /** AWS's documented example key, assembled so secret scanners on the repo do not flag the file. */
    private function secret(): string
    {
        return 'AKIA'.'IOSFODNN7EXAMPLE';
    }

    private function secretLine(): string
    {
        return 'Sofia '.$this->secret().' secret='.'wJalrXUtnFEMI/K7MDENG/'.'bPxRfiCYEXAMPLEKEY';
    }

    private function guarded(): PrismToolObject
    {
        $prismTool = PrismTool::as('get_weather')
            ->for('Weather')
            ->withStringParameter('city', 'City')
            ->using(function (string $city): string {
                $this->calls++;

                return self::RESULT;
            });

        return app(ToolInputGuard::class)->wrap([$prismTool], $this->agent->fresh(), $this->tool)[0];
    }

    private function hitCount(): int
    {
        return AuditEntry::withoutGlobalScopes()->where('event', ToolInputGuard::AUDIT_EVENT)->count();
    }

    private function hit(): AuditEntry
    {
        $entry = AuditEntry::withoutGlobalScopes()->where('event', ToolInputGuard::AUDIT_EVENT)->first();
        $this->assertNotNull($entry, 'an audit entry should be written');

        return $entry;
    }

    /**
     * @return array<string, mixed>
     */
    private function props(AuditEntry $entry): array
    {
        return (array) $entry->getAttribute('properties');
    }

    public function test_flag_off_runs_call_untouched(): void
    {
        config(['ai_safety.tool_input_scan.enabled' => false]);

        $this->assertSame(self::RESULT, $this->guarded()->handle($this->secretLine()));
        $this->assertSame(1, $this->calls);
        $this->assertSame(0, $this->hitCount());
    }

    public function test_clean_arguments_pass_without_audit(): void
    {
        $this->assertSame(self::RESULT, $this->guarded()->handle('Sofia'));
        $this->assertSame(1, $this->calls);
        $this->assertSame(0, $this->hitCount());
    }

    public function test_annotate_mode_runs_call_and_records_hit(): void
    {
        $this->assertSame(self::RESULT, $this->guarded()->handle($this->secretLine()));
        $this->assertSame(1, $this->calls);
        $this->assertSame(1, $this->hitCount());

        $entry = $this->hit();
        $props = $this->props($entry);
        $this->assertSame($this->team->id, $entry->getAttribute('team_id'));
        $this->assertSame('secrets', $props['scanner']);
        $this->assertSame('city', $props['argument']);
        $this->assertSame('annotate', $props['mode']);
        $this->assertSame('get_weather', $props['tool']);
        $this->assertSame($this->agent->id, $props['agent_id']);
    }

    public function test_block_mode_does_not_run_tool(): void
    {
        $this->team->update(['settings' => ['tool_input_scan_mode' => 'block']]);

        $result = $this->guarded()->handle($this->secretLine());

        $this->assertSame(0, $this->calls);
        $this->assertStringContainsString('[FleetQ security notice]', $result);
        $this->assertStringContainsString('"city"', $result);
        $this->assertStringNotContainsString($this->secret(), $result);
        $this->assertSame('block', $this->props($this->hit())['mode']);
    }

    public function test_team_mode_off_skips_scan(): void
    {
        $this->team->update(['settings' => ['tool_input_scan_mode' => 'off']]);

        $this->assertSame(self::RESULT, $this->guarded()->handle($this->secretLine()));
        $this->assertSame(1, $this->calls);
        $this->assertSame(0, $this->hitCount());
    }

    public function test_audit_entry_never_contains_the_secret(): void
    {
        $this->guarded()->handle($this->secretLine());

        $entry = $this->hit();
        $props = $this->props($entry);
        $properties = json_encode($props);
        $row = json_encode($entry->getAttributes());

        foreach (['IOSFODNN7EXAMPLE', 'bPxRfiCYEXAMPLEKEY'] as $fragment) {
            $this->assertStringNotContainsString($fragment, (string) $properties);
            $this->assertStringNotContainsString($fragment, (string) $row);
        }
        $this->assertArrayNotHasKey('snippet', $props);
        $this->assertArrayNotHasKey('value', $props);
    }

    public function test_pii_in_named_and_nested_argument_is_detected(): void
    {
        $prismTool = PrismTool::as('send_payment')
            ->for('Payment')
            ->withStringParameter('memo', 'Memo')
            ->withArrayParameter('lines', 'Lines', new StringSchema('line', 'Line'))
            ->using(function (string $memo, array $lines): string {
                $this->calls++;

                return 'ok';
            });

        $guarded = app(ToolInputGuard::class)->wrap([$prismTool], $this->agent->fresh(), $this->tool)[0];

        // A Luhn-valid test card number.
        // Passed by name, as Prism does with the model's arguments. handle() types its
        // variadic as scalars, so call the guarded closure itself with the array.
        $fn = (new ReflectionProperty(PrismToolObject::class, 'fn'))->getValue($guarded);
        $result = $fn(memo: 'invoice 42', lines: ['first line', 'card 4111 1111 1111 1111']);
        $this->assertSame('ok', $result);
        $this->assertSame(1, $this->calls);

        $props = $this->props($this->hit());
        $this->assertSame('pii', $props['scanner']);
        $this->assertSame('lines', $props['argument']);
        $this->assertSame('send_payment', $props['tool']);
    }

    public function test_scanner_failure_is_fail_open(): void
    {
        $this->mock(ScannerRegistry::class)
            ->shouldReceive('only')
            ->andReturn([new class implements ScannerInterface
            {
                public function id(): string
                {
                    return 'broken';
                }

                public function scan(string $content, string $direction): ?ScannerHit
                {
                    throw new RuntimeException('scanner bug');
                }
            }]);

        $this->assertSame(self::RESULT, $this->guarded()->handle($this->secretLine()));
        $this->assertSame(1, $this->calls);
        $this->assertSame(0, $this->hitCount());
    }

    public function test_resolved_mcp_tool_blocked_before_client_call(): void
    {
        $this->team->update(['settings' => ['tool_input_scan_mode' => 'block']]);
        $this->agent->tools()->attach($this->tool->id, ['priority' => 0]);
        $this->mock(McpHttpClient::class)->shouldNotReceive('callTool');

        $resolved = collect(app(ResolveAgentToolsAction::class)->execute($this->agent->fresh()))
            ->first(fn ($t) => $t->name() === 'get_weather');

        $this->assertNotNull($resolved);
        $result = $resolved->handle($this->secretLine());

        $this->assertStringContainsString('[FleetQ security notice]', $result);
        $this->assertStringNotContainsString($this->secret(), $result);
        $this->assertSame(1, $this->hitCount());
    }

    public function test_block_happens_before_approval_request(): void
    {
        $this->team->update(['settings' => ['tool_input_scan_mode' => 'block']]);
        $this->agent->tools()->attach($this->tool->id, ['priority' => 0, 'approval_mode' => 'ask', 'approval_timeout_action' => 'deny']);
        $this->mock(McpHttpClient::class)->shouldNotReceive('callTool');

        $resolved = collect(app(ResolveAgentToolsAction::class)->execute($this->agent->fresh()))
            ->first(fn ($t) => $t->name() === 'get_weather');

        $this->assertNotNull($resolved);
        $result = $resolved->handle($this->secretLine());

        $this->assertStringContainsString('[FleetQ security notice]', $result);
        $this->assertSame(0, ActionProposal::withoutGlobalScopes()->count());
        $this->assertSame(0, ApprovalRequest::withoutGlobalScopes()->count());

        // Control: a clean call on the same tool does reach the approval gate.
        $resolved->handle('Sofia');
        $this->assertSame(1, ActionProposal::withoutGlobalScopes()->count());
    }
}
