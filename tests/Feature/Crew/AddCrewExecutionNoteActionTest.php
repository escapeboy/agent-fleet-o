<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Crew\Actions\AddCrewExecutionNoteAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewChatMessage;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddCrewExecutionNoteActionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Olive Operator']);
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
    }

    #[DataProvider('openStatuses')]
    public function test_note_is_stored_for_open_runs(CrewExecutionStatus $status): void
    {
        $execution = $this->makeRun($status);

        $message = app(AddCrewExecutionNoteAction::class)->execute($execution, "  Use metric units.\n", $this->user);

        $stored = CrewChatMessage::query()->findOrFail($message->id);
        $this->assertSame($execution->id, $stored->crew_execution_id);
        $this->assertSame('Use metric units.', $stored->content);
        $this->assertSame(CrewChatMessage::ROLE_OPERATOR, $stored->role);
        $this->assertSame('Olive Operator', $stored->agent_name);
        $this->assertNull($stored->agent_id);
        $this->assertSame(0, $stored->round);
        $this->assertSame('operator_note', $stored->metadata['type']);
        $this->assertSame($this->user->id, $stored->metadata['user_id']);
    }

    public static function openStatuses(): array
    {
        return [
            'planning' => [CrewExecutionStatus::Planning],
            'executing' => [CrewExecutionStatus::Executing],
            'paused' => [CrewExecutionStatus::Paused],
        ];
    }

    public function test_each_note_leaves_an_audit_entry_without_the_text(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);

        $message = app(AddCrewExecutionNoteAction::class)->execute($execution, 'Secretive wording', $this->user);

        $entry = AuditEntry::withoutGlobalScopes()->where('event', 'crew.execution_note_added')->sole();
        $this->assertSame($this->team->id, $entry->getAttribute('team_id'));
        $this->assertSame($this->user->id, $entry->user_id);
        $this->assertSame($execution->id, $entry->subject_id);
        $this->assertSame(CrewExecution::class, $entry->subject_type);
        $this->assertEquals(['message_id' => $message->id, 'length' => 17], $entry->properties);
    }

    public function test_note_without_author_is_signed_operator(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);

        $message = app(AddCrewExecutionNoteAction::class)->execute($execution, 'Hello', null);

        $this->assertSame('Operator', $message->agent_name);
    }

    #[DataProvider('finishedStatuses')]
    public function test_finished_run_is_refused_from_the_current_database_status(CrewExecutionStatus $status): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);
        CrewExecution::withoutGlobalScopes()->whereKey($execution->id)->update(['status' => $status->value]);

        $this->assertRefused($execution, 'Too late', InvalidCrewExecutionStateException::class);
    }

    public static function finishedStatuses(): array
    {
        return [
            'completed' => [CrewExecutionStatus::Completed],
            'failed' => [CrewExecutionStatus::Failed],
            'terminated' => [CrewExecutionStatus::Terminated],
        ];
    }

    public function test_chat_room_run_is_refused(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing, CrewProcessType::ChatRoom);

        $this->assertRefused($execution, 'Hello', InvalidArgumentException::class);
    }

    public function test_empty_and_too_long_text_is_refused(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);

        $this->assertRefused($execution, "  \n ", InvalidArgumentException::class);
        $this->assertRefused($execution, str_repeat('é', 2001), InvalidArgumentException::class);

        app(AddCrewExecutionNoteAction::class)->execute($execution, str_repeat('é', 2000), $this->user);
        $this->assertSame(1, $execution->operatorNotes()->count());
    }

    public function test_note_limit_per_run(): void
    {
        $execution = $this->makeRun(CrewExecutionStatus::Executing);
        $action = app(AddCrewExecutionNoteAction::class);

        for ($i = 1; $i <= 10; $i++) {
            $action->execute($execution, "Note {$i}", $this->user);
        }

        try {
            $action->execute($execution, 'Note 11', $this->user);
            $this->fail('The eleventh note was accepted.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(10, $execution->operatorNotes()->count());
    }

    /**
     * @param  class-string<\Throwable>  $exception
     */
    private function assertRefused(CrewExecution $execution, string $note, string $exception): void
    {
        try {
            app(AddCrewExecutionNoteAction::class)->execute($execution, $note, $this->user);
            $this->fail('The note was accepted.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);
        }

        $this->assertSame(0, CrewChatMessage::query()->count());
        $this->assertSame(0, AuditEntry::withoutGlobalScopes()->where('event', 'crew.execution_note_added')->count());
    }

    private function makeRun(
        CrewExecutionStatus $status,
        CrewProcessType $type = CrewProcessType::Sequential,
    ): CrewExecution {
        $agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Operator notes',
            'status' => $status,
            'config_snapshot' => ['process_type' => $type->value],
        ]);
    }
}
