<?php

namespace Tests\Feature\Livewire\Approvals;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Shared\Models\Team;
use App\Livewire\Approvals\HumanTaskForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ClarificationCardTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
    }

    public function test_card_shows_the_question_and_its_options(): void
    {
        Livewire::test(HumanTaskForm::class, ['task' => $this->card()])
            ->assertSee('Which markets should the report cover?')
            ->assertSee('North, West')
            ->assertSee('South')
            ->assertSee('Your own answer or details (optional)')
            ->assertSee('Send answers');
    }

    public function test_option_value_with_a_comma_is_accepted(): void
    {
        $task = $this->card();

        Livewire::test(HumanTaskForm::class, ['task' => $task])
            ->set('formData.one', 'n,w')
            ->set('formData.many', ['n,w', 's'])
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(ApprovalStatus::Approved, $task->fresh()?->status);
    }

    public function test_unknown_values_are_rejected(): void
    {
        Livewire::test(HumanTaskForm::class, ['task' => $this->card()])
            ->set('formData.one', 'n')
            ->set('formData.many', ['w'])
            ->call('submit')
            ->assertHasErrors(['formData.one', 'formData.many.0']);
    }

    public function test_answered_card_with_multiple_choices_renders(): void
    {
        $task = $this->card();
        $task->update([
            'status' => ApprovalStatus::Approved,
            'form_response' => ['one' => 's', 'many' => ['n,w', 's']],
        ]);

        Livewire::test(HumanTaskForm::class, ['task' => $task])
            ->assertSee('n,w, s');
    }

    private function card(): ApprovalRequest
    {
        $options = [['value' => 'n,w', 'label' => 'North, West'], ['value' => 's', 'label' => 'South']];

        return ApprovalRequest::create([
            'team_id' => $this->team->id,
            'status' => ApprovalStatus::Pending,
            'context' => ['type' => 'clarification', 'question' => 'Which markets should the report cover?'],
            'form_schema' => ['fields' => [
                ['name' => 'one', 'label' => 'Main market', 'type' => 'radio_cards', 'options' => $options],
                ['name' => 'many', 'label' => 'All markets', 'type' => 'multi_select', 'options' => $options],
            ]],
        ]);
    }
}
