<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The team gates must deny the Viewer role. No Gate::define override here:
 * the real definitions are what is under test.
 */
class ViewerRoleGateTest extends TestCase
{
    use RefreshDatabase;

    private const ABILITIES = ['edit-content', 'manage-team', 'delete-team'];

    public function test_viewer_is_denied_the_team_gates(): void
    {
        $user = $this->makeMember('viewer');

        foreach (self::ABILITIES as $ability) {
            $this->assertFalse(Gate::forUser($user)->allows($ability), $ability);
        }
    }

    #[DataProvider('writingRoles')]
    public function test_other_roles_keep_their_access(string $role): void
    {
        $user = $this->makeMember($role);

        foreach (self::ABILITIES as $ability) {
            $this->assertTrue(Gate::forUser($user)->allows($ability), $ability);
        }
    }

    public static function writingRoles(): array
    {
        return [['owner'], ['admin'], ['member']];
    }

    public function test_user_without_membership_row_keeps_access(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->update(['current_team_id' => $team->id]);

        foreach (self::ABILITIES as $ability) {
            $this->assertTrue(Gate::forUser($user)->allows($ability), $ability);
        }
    }

    public function test_user_without_current_team_keeps_access(): void
    {
        $user = User::factory()->create(['current_team_id' => null]);

        foreach (self::ABILITIES as $ability) {
            $this->assertTrue(Gate::forUser($user)->allows($ability), $ability);
        }
    }

    private function makeMember(string $role): User
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => $role]);

        return $user;
    }
}
