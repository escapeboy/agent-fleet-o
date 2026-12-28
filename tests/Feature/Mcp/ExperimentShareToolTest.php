<?php

namespace Tests\Feature\Mcp;

use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Experiment\ExperimentShareTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class ExperimentShareToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = Team::factory()->create();
        app()->instance('mcp.team_id', $this->team->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(array $arguments): array
    {
        return $this->decode((new ExperimentShareTool)->handle(new Request($arguments)));
    }

    public function test_update_stores_show_deliverables_and_keeps_other_keys(): void
    {
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);
        $experiment->update(['share_config' => ['show_costs' => true]]);

        foreach ([true, false] as $value) {
            $this->callTool(['experiment_id' => $experiment->id, 'action' => 'update', 'show_deliverables' => $value]);

            $config = $experiment->refresh()->share_config;
            $this->assertSame($value, $config['show_deliverables']);
            $this->assertTrue($config['show_costs']);
        }
    }

    public function test_generate_resets_show_deliverables(): void
    {
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);
        $experiment->update(['share_config' => ['show_deliverables' => true]]);

        $payload = $this->callTool(['experiment_id' => $experiment->id, 'action' => 'generate']);

        $this->assertFalse($payload['share_config']['show_deliverables']);
    }

    public function test_experiment_of_another_team_is_not_found(): void
    {
        $other = Experiment::factory()->create();

        $payload = $this->callTool(['experiment_id' => $other->id, 'action' => 'update', 'show_deliverables' => true]);

        $this->assertSame('NOT_FOUND', $payload['error']['code']);
        $this->assertArrayNotHasKey('show_deliverables', $other->refresh()->share_config ?? []);
    }
}
