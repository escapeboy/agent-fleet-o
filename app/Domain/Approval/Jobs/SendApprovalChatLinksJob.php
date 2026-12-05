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
 * Microsoft Teams / Google Chat channel, or to a WhatsApp number, with
 * Approve / Reject buttons or links that open signed confirmation links.
 *
 * Only the team's own active OutboundConnectorConfig rows are used — never the
 * global .env fallback, which would leak one tenant's approvals elsewhere.
 * A failing channel is logged and skipped; it never blocks the approval.
 */
class SendApprovalChatLinksJob implements ShouldQueue
{
    use Queueable;

    /** Per-request HTTP timeout; every channel is posted one after another. */
    public const REQUEST_TIMEOUT_SECONDS = 12;

    /** Slack, Telegram, Discord, Microsoft Teams, Google Chat, WhatsApp. */
    public const CHANNEL_COUNT = 6;

    /**
     * No retries: a retry would re-post to every channel that already got the
     * message. Failures per channel are already caught and logged.
     */
    public int $tries = 1;

    /**
     * Must exceed CHANNEL_COUNT × REQUEST_TIMEOUT_SECONDS (72s) so slow webhooks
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

        $whatsapp = $this->config($teamId, 'whatsapp');
        if ($whatsapp) {
            $this->sendWhatsApp($approval, $whatsapp, $title, $summary, $approveUrl, $rejectUrl);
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

        $this->postWebhook($approval, 'slack', $webhookUrl, $payload);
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

        $this->postWebhook($approval, 'telegram', "https://api.telegram.org/bot{$botToken}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => [
                'inline_keyboard' => [[
                    ['text' => 'Approve', 'url' => $approveUrl],
                    ['text' => 'Reject', 'url' => $rejectUrl],
                ]],
            ],
        ]);
    }

    /**
     * Discord rejects content over 2000 and embed descriptions over 4096
     * characters, so the raw text is capped before escaping (escaping at most
     * doubles its length). Plain (non-application) webhooks cannot send button
     * components, so the links are markdown links.
     *
     * @param  array<string, mixed>  $credentials
     */
    private function sendDiscord(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        $escapedTitle = $this->escapeDiscordMarkdown(Str::limit($title, 300));
        $description = $escapedTitle;
        if ($summary !== null) {
            $description .= "\n".$this->escapeDiscordMarkdown(Str::limit($summary, 1200));
        }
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
     * Title and summary use RichTextBlock/TextRun, which (unlike TextBlock)
     * never renders markdown, so untrusted text cannot inject links.
     *
     * @param  array<string, mixed>  $credentials
     */
    private function sendTeams(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        $plainText = fn (string $text): array => [
            'type' => 'RichTextBlock',
            'inlines' => [['type' => 'TextRun', 'text' => $text]],
        ];

        $body = [
            ['type' => 'TextBlock', 'text' => 'Approval needed', 'weight' => 'Bolder', 'size' => 'Medium'],
            $plainText($title),
        ];
        if ($summary !== null) {
            $body[] = $plainText($summary);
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
     * The plain `text` fallback parses `<users/all>` mentions and `<url|label>`
     * links, so angle brackets in the title are neutralised there.
     *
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
            'text' => 'Approval needed: '.str_replace(['<', '>'], ['‹', '›'], $title)."\nApprove: {$approveUrl}\nReject: {$rejectUrl}",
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
     * Sends to the WhatsApp Cloud API. Free text only reaches a number that
     * messaged the business in the last 24 hours, so an optional pre-approved
     * template (body {{1}} title, {{2}} approve link, {{3}} reject link) can be
     * used instead. The phone number ID must be digits so it cannot alter the
     * Graph API path; the access token is sent as a bearer header.
     *
     * @param  array<string, mixed>  $credentials
     */
    private function sendWhatsApp(ApprovalRequest $approval, array $credentials, string $title, ?string $summary, string $approveUrl, string $rejectUrl): void
    {
        $phoneNumberId = $credentials['phone_number_id'] ?? null;
        if (is_int($phoneNumberId)) {
            $phoneNumberId = (string) $phoneNumberId;
        }
        $accessToken = $credentials['access_token'] ?? null;
        // Credentials saved through the API or MCP tool may hold the number as an int or with a leading "+".
        $to = $credentials['approvals_to'] ?? null;
        if (is_int($to)) {
            $to = (string) $to;
        }
        if (is_string($to)) {
            $to = ltrim(trim($to), '+');
        }

        if (! is_string($phoneNumberId) || $phoneNumberId === '' || ! ctype_digit($phoneNumberId)
            || ! is_string($accessToken) || $accessToken === ''
            || ! is_string($to) || preg_match('/^[1-9]\d{5,14}$/', $to) !== 1) {
            return;
        }

        $template = $credentials['approvals_template'] ?? null;

        if (is_string($template) && $template !== '') {
            $language = $credentials['approvals_template_language'] ?? null;
            $language = is_string($language) && $language !== '' ? $language : 'en_US';
            // Template parameters may not be empty or contain newlines / runs of spaces.
            $parameterTitle = Str::limit(trim((string) preg_replace('/\s+/', ' ', $title)), 300);
            if ($parameterTitle === '') {
                $parameterTitle = 'Approval request';
            }
            $text = fn (string $value): array => ['type' => 'text', 'text' => $value];

            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'template',
                'template' => [
                    'name' => $template,
                    'language' => ['code' => $language],
                    'components' => [[
                        'type' => 'body',
                        'parameters' => [$text($parameterTitle), $text($approveUrl), $text($rejectUrl)],
                    ]],
                ],
            ];
        } else {
            $body = 'Approval needed: '.Str::limit($title, 300)
                .($summary !== null ? "\n".Str::limit($summary, 1500) : '')
                ."\n\nApprove: {$approveUrl}\nReject: {$rejectUrl}\nInbox: ".route('approvals.index');

            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'text',
                'text' => ['preview_url' => false, 'body' => $body],
            ];
        }

        $this->postWebhook($approval, 'whatsapp', "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages", $payload, $accessToken);
    }

    /**
     * Posts to a webhook; failures are logged without the URL, payload,
     * headers or exception message (webhook URLs and the Telegram bot URL
     * embed their secret token, and WhatsApp sends a bearer token).
     *
     * @param  array<string, mixed>  $payload
     */
    private function postWebhook(ApprovalRequest $approval, string $channel, string $url, array $payload, ?string $bearerToken = null): void
    {
        try {
            $request = Http::timeout(self::REQUEST_TIMEOUT_SECONDS);
            if ($bearerToken !== null) {
                $request = $request->withToken($bearerToken);
            }
            $request->post($url, $payload)->throw();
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
