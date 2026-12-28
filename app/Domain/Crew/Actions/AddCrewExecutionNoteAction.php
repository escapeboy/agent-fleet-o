<?php

namespace App\Domain\Crew\Actions;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\CrewChatMessage;
use App\Domain\Crew\Models\CrewExecution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AddCrewExecutionNoteAction
{
    public const MAX_LENGTH = 2000;

    public const MAX_NOTES = 10;

    private const OPEN_STATUSES = [
        CrewExecutionStatus::Planning,
        CrewExecutionStatus::Executing,
        CrewExecutionStatus::Paused,
    ];

    /**
     * Add an operator note to an open crew run. Task attempts that start afterwards
     * receive it; running and finished tasks are not changed.
     *
     * @throws InvalidCrewExecutionStateException
     * @throws InvalidArgumentException
     */
    public function execute(CrewExecution $execution, string $note, ?User $author): CrewChatMessage
    {
        $note = trim($note);

        if ($note === '') {
            throw new InvalidArgumentException('The note is empty.');
        }

        if (mb_strlen($note) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('The note is longer than '.self::MAX_LENGTH.' characters.');
        }

        return DB::transaction(function () use ($execution, $note, $author): CrewChatMessage {
            $current = CrewExecution::withoutGlobalScopes()
                ->whereKey($execution->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($current->getAttribute('status'), self::OPEN_STATUSES, true)) {
                throw new InvalidCrewExecutionStateException(
                    'Notes can only be added to a planning, executing or paused run.',
                );
            }

            if (self::isChatRoom($current)) {
                throw new InvalidArgumentException('Chat room runs do not take notes.');
            }

            if ($current->operatorNotes()->count() >= self::MAX_NOTES) {
                throw new InvalidArgumentException('This run already has '.self::MAX_NOTES.' notes.');
            }

            $message = CrewChatMessage::create([
                'crew_execution_id' => $current->id,
                'agent_id' => null,
                'agent_name' => $author->name ?? 'Operator',
                'role' => CrewChatMessage::ROLE_OPERATOR,
                'content' => $note,
                'round' => 0,
                'metadata' => ['type' => 'operator_note', 'user_id' => $author?->id],
            ]);

            $ocsf = OcsfMapper::classify('crew.execution_note_added');
            AuditEntry::create([
                'team_id' => $current->team_id,
                'user_id' => $author?->id,
                'event' => 'crew.execution_note_added',
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => CrewExecution::class,
                'subject_id' => $current->id,
                'properties' => [
                    'message_id' => $message->id,
                    'length' => mb_strlen($note),
                ],
                'created_at' => now(),
            ]);

            return $message;
        });
    }

    /** Whether the run is in a state and of a process type that takes notes. */
    public static function canAddNote(CrewExecution $execution): bool
    {
        return in_array($execution->getAttribute('status'), self::OPEN_STATUSES, true)
            && ! self::isChatRoom($execution);
    }

    private static function isChatRoom(CrewExecution $execution): bool
    {
        $snapshot = $execution->getAttribute('config_snapshot');

        return is_array($snapshot)
            && ($snapshot['process_type'] ?? null) === CrewProcessType::ChatRoom->value;
    }
}
