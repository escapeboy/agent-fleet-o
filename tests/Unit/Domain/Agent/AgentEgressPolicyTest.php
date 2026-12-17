<?php

namespace Tests\Unit\Domain\Agent;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Services\AgentEgressPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class AgentEgressPolicyTest extends TestCase
{
    public function test_normalize_trims_lowercases_and_dedupes(): void
    {
        $this->assertSame(
            ['api.example.com', '*.corp.io'],
            AgentEgressPolicy::normalize([' API.Example.com ', '*.corp.io', 'api.example.com']),
        );
    }

    public function test_normalize_rejects_bad_entries(): void
    {
        foreach (['https://api.example.com', 'api.example.com/path', '*', '', 'bad host'] as $bad) {
            try {
                AgentEgressPolicy::normalize(['ok.example.com', $bad]);
                $this->fail("Expected rejection of '{$bad}'");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('index 1', $e->getMessage());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        AgentEgressPolicy::normalize([42]);
    }

    public function test_allows_host_matching(): void
    {
        $list = ['api.example.com', '*.corp.io'];

        $this->assertTrue(AgentEgressPolicy::allowsHost($list, 'API.example.com'));
        $this->assertFalse(AgentEgressPolicy::allowsHost($list, 'sub.api.example.com'));
        $this->assertTrue(AgentEgressPolicy::allowsHost($list, 'a.corp.io'));
        $this->assertTrue(AgentEgressPolicy::allowsHost($list, 'a.b.corp.io'));
        $this->assertFalse(AgentEgressPolicy::allowsHost($list, 'corp.io'));
        $this->assertFalse(AgentEgressPolicy::allowsHost($list, 'evilcorp.io'));
        $this->assertFalse(AgentEgressPolicy::allowsHost([], 'api.example.com'));
    }

    public function test_allows_url_needs_a_host(): void
    {
        $this->assertTrue(AgentEgressPolicy::allowsUrl(['api.example.com'], 'https://api.example.com/x?y=1'));
        $this->assertFalse(AgentEgressPolicy::allowsUrl(['api.example.com'], 'https://other.example.com/'));
        $this->assertFalse(AgentEgressPolicy::allowsUrl(['api.example.com'], 'not a url'));
    }

    public function test_for_agent(): void
    {
        $this->assertNull(AgentEgressPolicy::forAgent(null));

        $agent = new Agent;
        $agent->config = ['reasoning_effort' => 'high'];
        $this->assertNull(AgentEgressPolicy::forAgent($agent));

        $agent->config = ['egress_allowlist' => []];
        $this->assertSame([], AgentEgressPolicy::forAgent($agent));

        $agent->config = ['egress_allowlist' => ['a.example.com', 5, null]];
        $this->assertSame(['a.example.com'], AgentEgressPolicy::forAgent($agent));
    }

    public function test_denial_message(): void
    {
        $this->assertSame(
            "Error: blocked by egress policy — host 'x.example.com' is not in this agent's allowed domains.",
            AgentEgressPolicy::denialMessage('x.example.com'),
        );
    }
}
