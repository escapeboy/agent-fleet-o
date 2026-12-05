<?php

namespace App\Domain\Approval\Jobs;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Approval\Services\ApprovalLinkSigner;
use App\Domain\Outbound\Models\OutboundConnectorConfig;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Posts a new approval to the team's own Slack / Telegram / Discord /
 * Microsoft Teams / Google Chat channel with
 * Approve / Reject buttons that open signed confirmation links.
 *
 * Only the team's own active OutboundConnectorConfig rows are used — never the
 * global .env fallback, which would leak one tenant's approvals elsewhere.
 * A failing channel is logged and skipped; it never blocks the approval.
 */
class SendApprovalChatLinksJob implements ShouldQueue
{
    use Queueable;

    /** Per-request HTTP timeout; every channel is posted one after another. */
    public const REQUEST_TIMEOUT_SECONDS = 15;

    /** Slack, Telegram, Discord, Microsoft Teams, Google Chat. */
    public const CHANNEL_COUNT = 5;

    /**
     * No retries: a retry would re-post to every channel that already got the
     * message. Failures per channel are already caught and logged.
     */
    public int $tries = 1;

    /**
     * Must exceed CHANNEL_COUNT × REQUEST_TIMEOUT_SECONDS (75s) so slow webhooks
     * cannot get the job killed, and stay below the database queue's retry_after (90s).
     */
    public int $timeout = 85;

    public function __construct(
        public readonly string $approvalRequestId,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $approval = ApprovalRequest::withoutGlobalScopes()->find($this->approvalRequestId);

        if (! $approval || $approval->getAttribute('status') !== ApprovalStatus::Pending) {
            return;
        }

        $teamId = $approval->getAttribute('team_id');
        if (! is_string($teamId) || $teamId === '') {
            return;
        }

        $signer = app(ApprovalLinkSigner::class);
        $approveUrl = $signer->url($approval, 'approve');
        $rejectUrl = $signer->url($approval, 'reject');

        $context = $approval->getAttribute('context');
        $context = is_array($context) ? $context : [];
        $title = (string) ($context['experiment_title'] ?? 'Approval request');
        $summary = $context['ai_summary']['summary'] ?? null;
        $summary = is_string($summary) && $summary !== '' ? $summary : null;

        $slack = $this->config($teamId, 'slack');
        if ($slack) {
            $this->sendSlack($approval, $slack, $title, $summary, $approveUrl, $rejectUrl);
        }

        $telegram = $this->config($teamId, 'telegram');
        if ($telegram) {
            $this->sendTelegram($approval, $telegram, $title, $summary, $approveUrl, $rejectUrl);
        }

        $discord = $this->config($teamId, 'discord');
        if ($discord) {
            $this->sendDiscord($approval, $discord, $title, $summary, $approveUrl, $rejectUrl);
        }

        $teams = $this->config($teamId, 'teams');
        if ($teams) {
            $this->sendTeams($approval, $teams, $title, $summary, $approveUrl, $rejectUrl);
        }

        $googleChat = $this->config($teamId, 'google_chat');
        if ($googleChat) {
            $this->sendGoogleChat($approval, $googleChat, $title, $summary, $approveUrl, $rejectUrl);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function config(string $teamId, string $channel): ?array
    {
        $config = OutboundConnectorConfig::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('channel', $channel)
            ->where('is_active', true)
            ->first();

        $credentials = $config?->credentials;

        return is_array($credentials) ? $credentials : null;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function sendSlack(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        $text = '*Approval needed:* '.$this->escapeMrkdwn($title);
        if ($summary !== null) {
            $text .= "\n".$this->escapeMrkdwn($summary);
        }
        $text .= "\n<".route('approvals.index').'|Open approvals inbox>';

        $payload = [
            'text' => 'Approval needed: '.$title,
            'blocks' => [
                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $text]],
                [
                    'type' => 'actions',
                    'elements' => [
                        [
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => 'Approve'],
                            'style' => 'primary',
                            'url' => $approveUrl,
                        ],
                        [
                            'type' => 'button',
                            'text' => ['type' => 'plain_text', 'text' => 'Reject'],
                            'style' => 'danger',
                            'url' => $rejectUrl,
                        ],
                    ],
                ],
            ],
        ];

        try {
            Http::timeout(self::REQUEST_TIMEOUT_SECONDS)->post($webhookUrl, $payload)->throw();
        } catch (Throwable $e) {
            Log::warning('Approval chat link delivery failed', [
                'approval_id' => $approval->id,
                'channel' => 'slack',
                'error' => $e instanceof RequestException
                    ? 'HTTP '.$e->response->status()
                    : class_basename($e),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function sendTelegram(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $botToken = $credentials['bot_token'] ?? null;
        $chatId = $credentials['chat_id'] ?? null;
        if (! is_string($botToken) || $botToken === '' || $chatId === null || $chatId === '') {
            return;
        }

        $text = '<b>Approval needed:</b> '.e($title);
        if ($summary !== null) {
            $text .= "\n".e($summary);
        }
        $text .= "\n".'<a href="'.e(route('approvals.index')).'">Open approvals inbox</a>';

        try {
            Http::timeout(self::REQUEST_TIMEOUT_SECONDS)->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'reply_markup' => [
                    'inline_keyboard' => [[
                        ['text' => 'Approve', 'url' => $approveUrl],
                        ['text' => 'Reject', 'url' => $rejectUrl],
                    ]],
                ],
            ])->throw();
        } catch (Throwable $e) {
            // Exception messages may contain the bot token in the URL — log only the status.
            Log::warning('Approval chat link delivery failed', [
                'approval_id' => $approval->id,
                'channel' => 'telegram',
                'error' => $e instanceof RequestException
                    ? 'HTTP '.$e->response->status()
                    : class_basename($e),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function sendDiscord(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        // Discord rejects content over 2000 and embed descriptions over 4096 characters.
        // Cap the raw text before escaping (escaping at most doubles its length).
        $escapedTitle = $this->escapeDiscordMarkdown(Str::limit($title, 300));
        $description = $escapedTitle;
        if ($summary !== null) {
            $description .= "\n".$this->escapeDiscordMarkdown(Str::limit($summary, 1200));
        }
        // Plain (non-application) webhooks cannot send button components, so use markdown links.
        $description .= "\n\n[Approve]({$approveUrl}) · [Reject]({$rejectUrl}) · [Open approvals inbox](".route('approvals.index').')';

        $this->postWebhook($approval, 'discord', $webhookUrl, [
            'content' => 'Approval needed: '.$escapedTitle,
            'allowed_mentions' => ['parse' => []],
            'embeds' => [[
                'title' => 'Approval needed',
                'description' => $description,
            ]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function sendTeams(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        $body = [
            ['type' => 'TextBlock', 'text' => 'Approval needed', 'weight' => 'Bolder', 'size' => 'Medium'],
            ['type' => 'TextBlock', 'text' => $title, 'wrap' => true],
        ];
        if ($summary !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $summary, 'wrap' => true];
        }

        $this->postWebhook($approval, 'teams', $webhookUrl, [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => $body,
                    'actions' => [
                        ['type' => 'Action.OpenUrl', 'title' => 'Approve', 'url' => $approveUrl],
                        ['type' => 'Action.OpenUrl', 'title' => 'Reject', 'url' => $rejectUrl],
                        ['type' => 'Action.OpenUrl', 'title' => 'Open approvals inbox', 'url' => route('approvals.index')],
                    ],
                ],
            ]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function sendGoogleChat(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        $paragraph = e($title);
        if ($summary !== null) {
            $paragraph .= '<br>'.e($summary);
        }

        $button = fn (string $text, string $url): array => [
            'text' => $text,
            'onClick' => ['openLink' => ['url' => $url]],
        ];

        $this->postWebhook($approval, 'google_chat', $webhookUrl, [
            'text' => "Approval needed: {$title}\nApprove: {$approveUrl}\nReject: {$rejectUrl}",
            'cardsV2' => [[
                'cardId' => 'approval-'.$approval->id,
                'card' => [
                    'header' => ['title' => 'Approval needed'],
                    'sections' => [[
                        'widgets' => [
                            ['textParagraph' => ['text' => $paragraph]],
                            ['buttonList' => ['buttons' => [
                                $button('Approve', $approveUrl),
                                $button('Reject', $rejectUrl),
                                $button('Open approvals inbox', route('approvals.index')),
                            ]]],
                        ],
                    ]],
                ],
            ]],
        ]);
    }

    /**
     * Posts to a webhook; failures are logged without the URL, payload or
     * exception message (webhook URLs embed their secret token).
     *
     * @param  array<string, mixed>  $payload
     */
    private function postWebhook(ApprovalRequest $approval, string $channel, string $url, array $payload): void
    {
        try {
            Http::timeout(self::REQUEST_TIMEOUT_SECONDS)->post($url, $payload)->throw();
        } catch (Throwable $e) {
            Log::warning('Approval chat link delivery failed', [
                'approval_id' => $approval->id,
                'channel' => $channel,
                'error' => $e instanceof RequestException
                    ? 'HTTP '.$e->response->status()
                    : class_basename($e),
            ]);
        }
    }

    private function escapeDiscordMarkdown(string $value): string
    {
        return (string) preg_replace('/([\\\\*_~`|>\[\]()#])/', '\\\\$1', $value);
    }

    private function escapeMrkdwn(string $value): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value);
    }
}
