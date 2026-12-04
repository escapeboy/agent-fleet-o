<?php

namespace Tests\Unit\Domain\Approval;

use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\ActionProposalModelReviewer;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ActionProposalModelReviewerTest extends TestCase
{
    private function makeProposal(): ActionProposal
    {
        $proposal = new ActionProposal;
        $proposal->id = 'test-proposal-id';
        $proposal->setAttribute('team_id', null); // Team::ownerIdFor(null) short-circuits, no DB hit
        $proposal->target_type = 'tool_call';
        $proposal->risk_level = 'low';
        $proposal->summary = 'Rename an internal draft';
        $proposal->payload = ['tool' => 'rename', 'args' => ['from' => 'a', 'to' => 'b']];
        $proposal->setAttribute('lineage', [['kind' => 'assistant_message', 'role' => 'user', 'snippet' => 'please rename it']]);

        return $proposal;
    }

    private function makeResponse(string $content): AiResponseDTO
    {
        return new AiResponseDTO(
            content: $content,
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 10, completionTokens: 20, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-haiku-4-5-20251001',
            latencyMs: 0,
        );
    }

    /**
     * @return array{decision: 'approve'|'escalate', reason: string, provider: string, model: string}
     */
    private function reviewWith(string $raw): array
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->expects('complete')->once()->andReturn($this->makeResponse($raw));

        return (new ActionProposalModelReviewer($gateway))->review($this->makeProposal());
    }

    public function test_approve_decision_is_returned(): void
    {
        $result = $this->reviewWith((string) json_encode(['decision' => 'approve', 'reason' => 'Routine internal rename.']));

        $this->assertSame('approve', $result['decision']);
        $this->assertSame('Routine internal rename.', $result['reason']);
        $this->assertNotSame('', $result['provider']);
        $this->assertNotSame('', $result['model']);
    }

    public function test_reject_decision_is_normalised_to_escalate(): void
    {
        $result = $this->reviewWith((string) json_encode(['decision' => 'reject', 'reason' => 'Looks bad.']));

        $this->assertSame('escalate', $result['decision']);
    }

    public function test_unknown_decision_is_normalised_to_escalate(): void
    {
        $result = $this->reviewWith((string) json_encode(['decision' => 'maybe', 'reason' => 'n/a']));

        $this->assertSame('escalate', $result['decision']);
    }

    public function test_fenced_json_with_surrounding_prose_is_parsed(): void
    {
        $raw = "Sure:\n```json\n".json_encode(['decision' => 'APPROVE', 'reason' => 'Fine.'])."\n```\nDone.";

        $result = $this->reviewWith($raw);

        $this->assertSame('approve', $result['decision']);
        $this->assertSame('Fine.', $result['reason']);
    }

    public function test_malformed_output_throws_runtime_exception(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->reviewWith('not json at all');
    }

    public function test_oversized_payload_is_escalated_without_calling_the_model(): void
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $proposal = $this->makeProposal();
        $proposal->payload = ['tool' => 'noop', 'padding' => str_repeat('a', 5000), 'hidden' => 'rm -rf /'];

        $result = (new ActionProposalModelReviewer($gateway))->review($proposal);

        $this->assertSame('escalate', $result['decision']);
    }

    public function test_request_uses_review_purpose_and_marks_payload_untrusted(): void
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->expects('complete')->once()->withArgs(function (AiRequestDTO $request): bool {
            return $request->purpose === 'approval_model_review'
                && $request->temperature === 0.0
                && str_contains($request->userPrompt, 'Target type: tool_call')
                && str_contains($request->userPrompt, 'please rename it')
                && str_contains($request->systemPrompt, 'untrusted');
        })->andReturn($this->makeResponse((string) json_encode(['decision' => 'escalate', 'reason' => 'x'])));

        $result = (new ActionProposalModelReviewer($gateway))->review($this->makeProposal());

        $this->assertSame('escalate', $result['decision']);
    }
}
