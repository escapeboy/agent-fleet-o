<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgentListSortableHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create(['name' => 'Olga Owner']);
        $team = Team::create([
            'name' => 'Sort Team',
            'slug' => 'sort-team-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $team->users()->attach($user->id, ['role' => 'owner']);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
    }

    public function test_list_headers_are_buttons_with_aria_sort(): void
    {
        $html = Livewire::test(AgentListPage::class)->html();

        $this->assertMatchesRegularExpression('/<th\b[^>]*aria-sort="descending"[^>]*>\s*<button type="button"[^>]*sortBy\(\'created_at\'\)/', $html);
        $this->assertMatchesRegularExpression('/<button type="button"[^>]*sortBy\(\'name\'\)/', $html);
        $this->assertMatchesRegularExpression('/<button type="button"[^>]*sortBy\(\'status\'\)/', $html);
        $this->assertSame(1, substr_count($html, 'aria-sort='));
    }

    public function test_aria_sort_follows_sort_by(): void
    {
        $html = Livewire::test(AgentListPage::class)
            ->call('sortBy', 'name')
            ->html();

        $this->assertMatchesRegularExpression('/<th\b[^>]*aria-sort="ascending"[^>]*>\s*<button type="button"[^>]*sortBy\(\'name\'\)/', $html);
        $this->assertDoesNotMatchRegularExpression('/aria-sort="[a-z]+"[^>]*>\s*<button type="button"[^>]*sortBy\(\'created_at\'\)/', $html);
        $this->assertSame(1, substr_count($html, 'aria-sort='));
    }
}
