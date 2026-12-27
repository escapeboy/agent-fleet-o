<?php

namespace Tests\Feature\Livewire\Skills;

use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Models\Skill;
use App\Livewire\Skills\SkillDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SkillDetailImportWarningTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = 'Review this text before giving the skill to an agent';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Warn Team',
            'slug' => 'warn-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
    }

    public function test_flagged_skill_shows_escaped_warning_in_view_and_edit_mode(): void
    {
        $skill = Skill::factory()->for($this->team)->create([
            'safety_flags' => ['import_scan' => ['findings' => [[
                'field' => 'body',
                'scanner' => 'prompt_injection',
                'severity' => 'high',
                'excerpt' => '<script>alert(1)</script>',
            ]]]],
        ]);

        Livewire::test(SkillDetailPage::class, ['skill' => $skill])
            ->assertSee(self::WARNING)
            ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->assertDontSeeHtml('<script>alert(1)</script>')
            ->call('startEdit')
            ->assertSee(self::WARNING);
    }

    public function test_skill_without_findings_shows_no_warning(): void
    {
        $skill = Skill::factory()->for($this->team)->create(['safety_flags' => []]);

        Livewire::test(SkillDetailPage::class, ['skill' => $skill])
            ->assertDontSee(self::WARNING);
    }
}
