<?php

namespace App\Domain\Approval\Services;

use App\Domain\Outbound\Models\OutboundConnectorConfig;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Posts an item waiting for approval to the team's own Slack / Telegram /
 * Discord / Microsoft Teams / Google Chat channel, or to a WhatsApp number,
 * with Approve / Reject buttons or links, or with an inbox link only when no
 * decision URLs are given.
 *
 * Only the team's own active OutboundConnectorConfig rows are used — never the
 * global .env fallback, which would leak one tenant's approvals elsewhere.
 * A failing channel is logged and skipped; it never blocks the approval.
 */
class ApprovalChatMessenger
{
    /** Per-request HTTP timeout; every channel is posted one after another. */
    public const REQUEST_TIMEOUT_SECONDS = 12;

    /** Channel => label, in send order. */
    public const CHANNELS = [
        'slack' => 'Slack',
        'telegram' => 'Telegram',
        'discord' => 'Discord',
        'teams' => 'Microsoft Teams',
        'google_chat' => 'Google Chat',
        'whatsapp' => 'WhatsApp',
    ];

    private const INBOX_LABEL = 'Open approvals inbox';

    private const HEADING = 'Approval needed';

    /**
     * @param  string  $logKey  log context key for $itemId (approval_id or action_proposal_id)
     */
    public function send(
        string $teamId,
        string $itemId,
        string $logKey,
        string $title,
        ?string $summary,
        string $inboxUrl,
        ?string $approveUrl,
        ?string $rejectUrl,
    ): void {
        $item = [$logKey => $itemId];
        $links = $approveUrl !== null && $rejectUrl !== null
            ? ['Approve' => $approveUrl, 'Reject' => $rejectUrl]
            : [];

        foreach (array_keys(self::CHANNELS) as $channel) {
            $config = $this->config($teamId, $channel);
            if ($config) {
                $this->dispatchToChannel($item, $itemId, $config, $title, $summary, $inboxUrl, $links);
            }
        }
    }

    /**
     * Sends a message with an inbox link only, saying it is a test.
     *
     * @return array{sent: bool, ok: bool, error: string|null}
     */
    public function sendTest(string $teamId, string $channel, string $inboxUrl): array
    {
        $notSent = ['sent' => false, 'ok' => false, 'error' => null];

        $config = isset(self::CHANNELS[$channel]) ? $this->config($teamId, $channel) : null;
        if (! $config || ! $this->hasRequiredFields($config)) {
            return $notSent;
        }

        $error = $this->dispatchToChannel(
            ['team_id' => $teamId],
            'test',
            $config,
            'This is a test. No action is needed.',
            null,
            $inboxUrl,
            [],
            'Test message',
        );

        return ['sent' => true, 'ok' => $error === null, 'error' => $error];
    }

    /**
     * The team's active chat connectors and the result of the last message on
     * each. Never includes credentials.
     *
     * @return list<array{channel: string, label: string, ready: bool, last_status: string|null, last_error: string|null, last_at: Carbon|null}>
     */
    public function channelStatuses(string $teamId): array
    {
        $statuses = [];
        foreach (self::CHANNELS as $channel => $label) {
            $config = $this->config($teamId, $channel, ignoreUnreadable: true);
            if (! $config) {
                continue;
            }
            $statuses[] = [
                'channel' => $channel,
                'label' => $label,
                'ready' => $this->hasRequiredFields($config),
                'last_status' => $config->approval_chat_last_status,
                'last_error' => $config->approval_chat_last_error,
                'last_at' => $config->approval_chat_last_at,
            ];
        }

        return $statuses;
    }

    private function config(string $teamId, string $channel, bool $ignoreUnreadable = false): ?OutboundConnectorConfig
    {
        $config = OutboundConnectorConfig::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('channel', $channel)
            ->where('is_active', true)
            ->first();

        if (! $config) {
            return null;
        }

        try {
            return is_array($config->credentials) ? $config : null;
        } catch (Throwable $e) {
            if ($ignoreUnreadable) {
                return $config;
            }

            throw $e;
        }
    }

    /**
     * Whether the connector has the fields its channel needs to send.
     */
    private function hasRequiredFields(OutboundConnectorConfig $config): bool
    {
        try {
            $credentials = $config->getAttribute('credentials') ?? [];
        } catch (Throwable) {
            return false;
        }

        $filled = fn (string $field): bool => is_string($credentials[$field] ?? null) && $credentials[$field] !== '';

        return match ($config->channel) {
            'slack', 'discord', 'teams', 'google_chat' => $filled('webhook_url'),
            'telegram' => $filled('bot_token') && ($credentials['chat_id'] ?? '') !== '',
            'whatsapp' => $filled('access_token')
                && ctype_digit($this->phoneNumberId($credentials))
                && preg_match('/^[1-9]\d{5,14}$/', $this->whatsAppRecipient($credentials)) === 1,
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function phoneNumberId(array $credentials): string
    {
        $phoneNumberId = $credentials['phone_number_id'] ?? null;

        return is_string($phoneNumberId) || is_int($phoneNumberId) ? (string) $phoneNumberId : '';
    }

    /**
     * Credentials saved through the API or MCP tool may hold the number as an int or with a leading "+".
     *
     * @param  array<string, mixed>  $credentials
     */
    private function whatsAppRecipient(array $credentials): string
    {
        $to = $credentials['approvals_to'] ?? null;

        return is_string($to) || is_int($to) ? ltrim(trim((string) $to), '+') : '';
    }

    /**
     * Posts to the connector's channel if it has the required fields.
     *
     * @param  array<string, string>  $item
     * @param  array<string, string>  $links
     * @return string|null safe error text of a failed post
     */
    private function dispatchToChannel(
        array $item,
        string $itemId,
        OutboundConnectorConfig $config,
        string $title,
        ?string $summary,
        string $inboxUrl,
        array $links,
        string $heading = self::HEADING,
    ): ?string {
        if (! $this->hasRequiredFields($config)) {
            return null;
        }

        return match ($config->channel) {
            'slack' => $this->sendSlack($item, $config, $title, $summary, $inboxUrl, $links, $heading),
            'telegram' => $this->sendTelegram($item, $config, $title, $summary, $inboxUrl, $links, $heading),
            'discord' => $this->sendDiscord($item, $config, $title, $summary, $inboxUrl, $links, $heading),
            'teams' => $this->sendTeams($item, $config, $title, $summary, $inboxUrl, $links, $heading),
            'google_chat' => $this->sendGoogleChat($item, $itemId, $config, $title, $summary, $inboxUrl, $links, $heading),
            'whatsapp' => $this->sendWhatsApp($item, $config, $title, $summary, $inboxUrl, $links, $heading),
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $item
     * @param  array<string, string>  $links  decision label => signed URL; empty for inbox only
     */
    private function sendSlack(array $item, OutboundConnectorConfig $config, string $title, ?string $summary, string $inboxUrl, array $links, string $heading): ?string
    {
        $webhookUrl = (string) ($config->credentials['webhook_url'] ?? '');

        $text = '*'.$heading.':* '.$this->escapeMrkdwn($title);
        if ($summary !== null) {
            $text .= "\n".$this->escapeMrkdwn($summary);
        }
        $text .= "\n<".$inboxUrl.'|'.self::INBOX_LABEL.'>';

        $button = fn (string $label, string $url, ?string $style = null): array => array_filter([
            'type' => 'button',
            'text' => ['type' => 'plain_text', 'text' => $label],
            'style' => $style,
            'url' => $url,
        ]);

        $elements = $links === []
            ? [$button(self::INBOX_LABEL, $inboxUrl)]
            : [$button('Approve', $links['Approve'], 'primary'), $button('Reject', $links['Reject'], 'danger')];

        return $this->postWebhook($item, $config, $webhookUrl, [
            'text' => $heading.': '.$title,
            'blocks' => [
                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $text]],
                ['type' => 'actions', 'elements' => $elements],
            ],
        ]);
    }

    /**
     * @param  array<string, string>  $item
     * @param  array<string, string>  $links
     */
    private function sendTelegram(array $item, OutboundConnectorConfig $config, string $title, ?string $summary, string $inboxUrl, array $links, string $heading): ?string
    {
        $botToken = (string) ($config->credentials['bot_token'] ?? '');
        $chatId = $config->credentials['chat_id'] ?? null;

        $text = '<b>'.$heading.':</b> '.e($title);
        if ($summary !== null) {
            $text .= "\n".e($summary);
        }
        $text .= "\n".'<a href="'.e($inboxUrl).'">'.self::INBOX_LABEL.'</a>';

        $buttons = [];
        foreach ($links === [] ? [self::INBOX_LABEL => $inboxUrl] : $links as $label => $url) {
            $buttons[] = ['text' => $label, 'url' => $url];
        }

        return $this->postWebhook($item, $config, "https://api.telegram.org/bot{$botToken}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => ['inline_keyboard' => [$buttons]],
        ]);
    }

    /**
     * Discord rejects content over 2000 and embed descriptions over 4096
     * characters, so the raw text is capped before escaping (escaping at most
     * doubles its length). Plain (non-application) webhooks cannot send button
     * components, so the links are markdown links.
     *
     * @param  array<string, string>  $item
     * @param  array<string, string>  $links
     */
    private function sendDiscord(array $item, OutboundConnectorConfig $config, string $title, ?string $summary, string $inboxUrl, array $links, string $heading): ?string
    {
        $webhookUrl = (string) ($config->credentials['webhook_url'] ?? '');

        $escapedTitle = $this->escapeDiscordMarkdown(Str::limit($title, 300));
        $description = $escapedTitle;
        if ($summary !== null) {
            $description .= "\n".$this->escapeDiscordMarkdown(Str::limit($summary, 1200));
        }

        $markdownLinks = [];
        foreach ([...$links, self::INBOX_LABEL => $inboxUrl] as $label => $url) {
            $markdownLinks[] = "[{$label}]({$url})";
        }
        $description .= "\n\n".implode(' · ', $markdownLinks);

        return $this->postWebhook($item, $config, $webhookUrl, [
            'content' => $heading.': '.$escapedTitle,
            'allowed_mentions' => ['parse' => []],
            'embeds' => [[
                'title' => $heading,
                'description' => $description,
            ]],
        ]);
    }

    /**
     * Title and summary use RichTextBlock/TextRun, which (unlike TextBlock)
     * never renders markdown, so untrusted text cannot inject links.
     *
     * @param  array<string, string>  $item
     * @param  array<string, string>  $links
     */
    private function sendTeams(array $item, OutboundConnectorConfig $config, string $title, ?string $summary, string $inboxUrl, array $links, string $heading): ?string
    {
        $webhookUrl = (string) ($config->credentials['webhook_url'] ?? '');

        $plainText = fn (string $text): array => [
            'type' => 'RichTextBlock',
            'inlines' => [['type' => 'TextRun', 'text' => $text]],
        ];

        $body = [
            ['type' => 'TextBlock', 'text' => $heading, 'weight' => 'Bolder', 'size' => 'Medium'],
            $plainText($title),
        ];
        if ($summary !== null) {
            $body[] = $plainText($summary);
        }

        $actions = [];
        foreach ([...$links, self::INBOX_LABEL => $inboxUrl] as $label => $url) {
            $actions[] = ['type' => 'Action.OpenUrl', 'title' => $label, 'url' => $url];
        }

        return $this->postWebhook($item, $config, $webhookUrl, [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => $body,
                    'actions' => $actions,
                ],
            ]],
        ]);
    }

    /**
     * The plain `text` fallback parses `<users/all>` mentions and `<url|label>`
     * links, so angle brackets in the title are neutralised there.
     *
     * @param  array<string, string>  $item
     * @param  array<string, string>  $links
     */
    private function sendGoogleChat(array $item, string $itemId, OutboundConnectorConfig $config, string $title, ?string $summary, string $inboxUrl, array $links, string $heading): ?string
    {
        $webhookUrl = (string) ($config->credentials['webhook_url'] ?? '');

        $paragraph = e($title);
        if ($summary !== null) {
            $paragraph .= '<br>'.e($summary);
        }

        $fallback = $heading.': '.str_replace(['<', '>'], ['‹', '›'], $title);
        foreach ($links === [] ? [self::INBOX_LABEL => $inboxUrl] : $links as $label => $url) {
            $fallback .= "\n{$label}: {$url}";
        }

        $buttons = [];
        foreach ([...$links, self::INBOX_LABEL => $inboxUrl] as $label => $url) {
            $buttons[] = ['text' => $label, 'onClick' => ['openLink' => ['url' => $url]]];
        }

        return $this->postWebhook($item, $config, $webhookUrl, [
            'text' => $fallback,
            'cardsV2' => [[
                'cardId' => 'approval-'.$itemId,
                'card' => [
                    'header' => ['title' => $heading],
                    'sections' => [[
                        'widgets' => [
                            ['textParagraph' => ['text' => $paragraph]],
                            ['buttonList' => ['buttons' => $buttons]],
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
     * used instead; its parameters are fixed, so without decision links both
     * link parameters carry the inbox URL. The phone number ID must be digits
     * so it cannot alter the Graph API path; the access token is sent as a
     * bearer header.
     *
     * @param  array<string, string>  $item
     * @param  array<string, string>  $links
     */
    private function sendWhatsApp(array $item, OutboundConnectorConfig $config, string $title, ?string $summary, string $inboxUrl, array $links, string $heading): ?string
    {
        $credentials = $config->credentials ?? [];
        $phoneNumberId = $this->phoneNumberId($credentials);
        $accessToken = (string) ($credentials['access_token'] ?? '');
        $to = $this->whatsAppRecipient($credentials);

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
                        'parameters' => [
                            $text($parameterTitle),
                            $text($links['Approve'] ?? $inboxUrl),
                            $text($links['Reject'] ?? $inboxUrl),
                        ],
                    ]],
                ],
            ];
        } else {
            $body = $heading.': '.Str::limit($title, 300)
                .($summary !== null ? "\n".Str::limit($summary, 1500) : '')
                ."\n\n"
                .($links === []
                    ? self::INBOX_LABEL.": {$inboxUrl}"
                    : "Approve: {$links['Approve']}\nReject: {$links['Reject']}\nInbox: {$inboxUrl}");

            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'text',
                'text' => ['preview_url' => false, 'body' => $body],
            ];
        }

        return $this->postWebhook($item, $config, "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages", $payload, $accessToken);
    }

    /**
     * Posts to a webhook; failures are logged without the URL, payload,
     * headers or exception message (webhook URLs and the Telegram bot URL
     * embed their secret token, and WhatsApp sends a bearer token).
     *
     * @param  array<string, string>  $item  log context identifying the item
     * @param  array<string, mixed>  $payload
     * @return string|null null on success, otherwise the safe error text
     */
    private function postWebhook(array $item, OutboundConnectorConfig $config, string $url, array $payload, ?string $bearerToken = null): ?string
    {
        $error = null;

        try {
            $request = Http::timeout(self::REQUEST_TIMEOUT_SECONDS);
            if ($bearerToken !== null) {
                $request = $request->withToken($bearerToken);
            }
            $request->post($url, $payload)->throw();
        } catch (Throwable $e) {
            $error = $e instanceof RequestException
                ? 'HTTP '.$e->response->status()
                : class_basename($e);
            Log::warning('Approval chat link delivery failed', [
                ...$item,
                'channel' => $config->channel,
                'error' => $error,
            ]);
        }

        $this->recordResult($item, $config, $error);

        return $error;
    }

    /**
     * A query-builder update: credentials are not re-encrypted, updated_at does
     * not move and no model events fire. A failure here never blocks sending.
     *
     * @param  array<string, string>  $item
     */
    private function recordResult(array $item, OutboundConnectorConfig $config, ?string $error): void
    {
        try {
            OutboundConnectorConfig::withoutGlobalScopes()
                ->whereKey($config->id)
                ->where('team_id', $config->team_id)
                ->toBase()
                ->update([
                    'approval_chat_last_status' => $error === null ? 'succeeded' : 'failed',
                    'approval_chat_last_error' => $error,
                    'approval_chat_last_at' => now(),
                ]);
        } catch (Throwable $e) {
            Log::warning('Approval chat delivery result not recorded', [
                ...$item,
                'channel' => $config->channel,
                'error' => class_basename($e),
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
