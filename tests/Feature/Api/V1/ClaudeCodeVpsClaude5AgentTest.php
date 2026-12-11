<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Agent\Models\Agent;

/**
 * Claude Code VPS agents accept the Claude 5 model ids over the REST API.
 */
class ClaudeCodeVpsClaude5AgentTest extends ApiTestCase
{
    public function test_can_create_list_and_update_claude_code_vps_agent_with_claude_5_model(): void
    {
        $this->actingAsApiUser();

        $response = $this->postJson('/api/v1/agents', [
            'name' => 'VPS Claude 5 Agent',
            'provider' => 'claude-code-vps',
            'model' => 'claude-haiku-5-5',
            'role' => 'Analyst',
            'goal' => 'Analyze data',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.provider', 'claude-code-vps')
            ->assertJsonPath('data.model', 'claude-haiku-5-5');

        $id = $response->json('data.id');
        $this->assertIsString($id);

        $this->getJson('/api/v1/agents?filter[provider]=claude-code-vps')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.model', 'claude-haiku-5-5');

        $this->putJson("/api/v1/agents/{$id}", [
            'model' => 'claude-opus-5-5',
        ])->assertOk()
            ->assertJsonPath('data.model', 'claude-opus-5-5');

        $agent = Agent::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('claude-opus-5-5', $agent->model);
    }
}
