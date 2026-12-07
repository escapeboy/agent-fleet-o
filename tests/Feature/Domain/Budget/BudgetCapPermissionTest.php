<?php

namespace Tests\Feature\Domain\Budget;

use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetCapPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $teamOwner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teamOwner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Budget Permission Team',
            'slug' => 'budget-permission-'.uniqid(),
            'owner_id' => $this->teamOwner->id,
            'settings' => [],
        ]);
    }

    public function test_owner_and_admin_pivots_and_owner_id_can_change(): void
    {
        $this->assertTrue(BudgetCapPermission::canChange($this->memberWithRole('owner'), $this->team->id));
        $this->assertTrue(BudgetCapPermission::canChange($this->memberWithRole('admin'), $this->team->id));
        // The team's owner_id user has no team_user row in this test.
        $this->assertTrue(BudgetCapPermission::canChange($this->teamOwner, $this->team->id));
    }

    public function test_member_viewer_outsider_and_null_cannot_change(): void
    {
        $this->assertFalse(BudgetCapPermission::canChange($this->memberWithRole('member'), $this->team->id));
        $this->assertFalse(BudgetCapPermission::canChange($this->memberWithRole('viewer'), $this->team->id));
        $this->assertFalse(BudgetCapPermission::canChange(User::factory()->create(), $this->team->id));
        $this->assertFalse(BudgetCapPermission::canChange(null, $this->team->id));

        $otherOwner = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-budget-permission-'.uniqid(),
            'owner_id' => $otherOwner->id,
            'settings' => [],
        ]);
        $otherTeam->users()->attach($otherOwner->id, ['role' => 'owner']);
        $this->assertFalse(BudgetCapPermission::canChange($otherOwner, $this->team->id));
    }

    private function memberWithRole(string $role): User
    {
        $user = User::factory()->create();
        $this->team->users()->attach($user->id, ['role' => $role]);

        return $user;
    }
}
