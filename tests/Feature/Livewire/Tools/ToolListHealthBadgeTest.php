<?php

namespace Tests\Feature\Livewire\Tools;

use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Livewire\Tools\ToolListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ToolListHealthBadgeTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create();
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'member']);
        $this->actingAs($user);
    }

    /**
     * @return array<string, array{string|null, string}>
     */
    public static function statuses(): array
    {
        return [
            'healthy' => ['healthy', 'Healthy'],
            'unreachable' => ['unreachable', 'Unreachable'],
            'error' => ['error', 'Check failed'],
            'never checked' => [null, 'Not checked'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_list_shows_the_health_badge_without_the_reason(?string $status, string $label): void
    {
        Tool::factory()->create([
            'team_id' => $this->team->id,
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => 'https://mcp.example.com/mcp'],
            'health_status' => $status,
            'health_error' => 'private failure reason',
        ]);

        Livewire::test(ToolListPage::class)
            ->assertSee($label)
            ->assertDontSee('private failure reason');
    }

    public function test_built_in_tool_without_a_status_has_no_badge(): void
    {
        Tool::factory()->builtIn()->create(['team_id' => $this->team->id]);

        Livewire::test(ToolListPage::class)
            ->assertDontSee('Not checked');
    }
}
