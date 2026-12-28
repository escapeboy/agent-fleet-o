<?php

namespace Tests\Feature\Livewire\Experiments;

use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Livewire\Experiments\ExperimentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class ExperimentShareSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Experiment $experiment;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
        Gate::before(fn () => true);

        $this->experiment = Experiment::factory()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
        ]);
        $this->experiment->generateShareToken();
    }

    public function test_show_deliverables_is_off_by_default_and_is_saved(): void
    {
        Livewire::test(ExperimentDetailPage::class, ['experiment' => $this->experiment])
            ->call('openShareModal')
            ->assertSee('Show deliverables')
            ->assertSet('shareShowDeliverables', false)
            ->set('shareShowDeliverables', true)
            ->call('updateShareConfig');

        $this->assertTrue($this->experiment->refresh()->share_config['show_deliverables']);

        Livewire::test(ExperimentDetailPage::class, ['experiment' => $this->experiment])
            ->call('openShareModal')
            ->assertSet('shareShowDeliverables', true);
    }

    public function test_a_new_link_after_revoke_starts_with_deliverables_off(): void
    {
        Livewire::test(ExperimentDetailPage::class, ['experiment' => $this->experiment])
            ->call('openShareModal')
            ->set('shareShowDeliverables', true)
            ->call('updateShareConfig')
            ->call('revokeShare')
            ->call('openShareModal')
            ->call('generateShareToken')
            ->assertSet('shareShowDeliverables', false);

        $this->assertFalse($this->experiment->refresh()->share_config['show_deliverables']);
    }
}
