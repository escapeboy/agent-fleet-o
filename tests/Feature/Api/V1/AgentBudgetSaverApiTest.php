<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Agent\Models\Agent;

class AgentBudgetSaverApiTest extends ApiTestCase
{
    private function makeAgent(): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'budget_cap_credits' => 100,
        ]);
    }

    private function reload(Agent $agent): Agent
    {
        return Agent::withoutGlobalScopes()->findOrFail($agent->id);
    }

    public function test_patch_saves_valid_saver_fields(): void
    {
        $agent = $this->makeAgent();
        $this->actingAsApiUser();

        $this->patchJson("/api/v1/agents/{$agent->id}", [
            'budget_saver_provider' => 'anthropic',
            'budget_saver_model' => 'claude-haiku-4-5',
            'budget_saver_threshold_pct' => 75,
        ])->assertOk();

        $fresh = $this->reload($agent);
        $this->assertSame('anthropic', $fresh->budget_saver_provider);
        $this->assertSame('claude-haiku-4-5', $fresh->budget_saver_model);
        $this->assertSame(75, $fresh->budget_saver_threshold_pct);
    }

    public function test_patch_rejects_threshold_out_of_range(): void
    {
        $agent = $this->makeAgent();
        $this->actingAsApiUser();

        $this->patchJson("/api/v1/agents/{$agent->id}", ['budget_saver_threshold_pct' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('budget_saver_threshold_pct');
        $this->patchJson("/api/v1/agents/{$agent->id}", ['budget_saver_threshold_pct' => 101])
            ->assertStatus(422)
            ->assertJsonValidationErrors('budget_saver_threshold_pct');

        $this->assertNull($this->reload($agent)->budget_saver_threshold_pct);
    }

    public function test_patch_rejects_model_without_provider(): void
    {
        $agent = $this->makeAgent();
        $this->actingAsApiUser();

        $this->patchJson("/api/v1/agents/{$agent->id}", ['budget_saver_model' => 'claude-haiku-4-5'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('budget_saver_provider');

        $this->assertNull($this->reload($agent)->budget_saver_model);
    }
}
