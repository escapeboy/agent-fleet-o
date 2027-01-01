<?php

namespace App\Livewire\Teams;

use App\Domain\Approval\Services\ApprovalChatMessenger;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * Which of the current team's chat connectors receive approval alerts, how the
 * last message on each went, and a test message button.
 */
class ApprovalChatChannels extends Component
{
    private const TESTS_PER_MINUTE = 5;

    /** @var array{channel: string, ok: bool, message: string}|null */
    public ?array $testResult = null;

    public function sendTest(string $channel): void
    {
        $team = auth()->user()->currentTeam;
        $this->authorize('manage-team', $team);
        abort_unless(auth()->user()->teamRole($team)?->canEdit() === true, 403);
        abort_unless(isset(ApprovalChatMessenger::CHANNELS[$channel]), 404);

        $key = 'approval-chat-test:'.$team->id;
        if (RateLimiter::tooManyAttempts($key, self::TESTS_PER_MINUTE)) {
            $this->testResult = [
                'channel' => $channel,
                'ok' => false,
                'message' => 'Too many test messages. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ];

            return;
        }
        RateLimiter::hit($key, 60);

        $result = app(ApprovalChatMessenger::class)->sendTest($team->id, $channel, route('approvals.index'));

        $this->testResult = [
            'channel' => $channel,
            'ok' => $result['ok'],
            'message' => match (true) {
                ! $result['sent'] => 'Nothing was sent: this channel is not ready.',
                $result['ok'] => 'Test message sent.',
                default => 'Test message failed: '.$result['error'],
            },
        ];
    }

    public function render()
    {
        $team = auth()->user()->currentTeam;

        return view('livewire.teams.approval-chat-channels', [
            'channels' => $team ? app(ApprovalChatMessenger::class)->channelStatuses($team->id) : [],
            'canSend' => $team && auth()->user()->teamRole($team)?->canEdit() === true,
        ]);
    }
}
