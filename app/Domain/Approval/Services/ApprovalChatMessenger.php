<?php

namespace App\Domain\Approval\Services;

use App\Domain\Outbound\Models\OutboundConnectorConfig;
use Illuminate\Http\Client\RequestException;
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

    private const INBOX_LABEL = 'Open approvals inbox';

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

        $slack = $this->config($teamId, 'slack');
        if ($slack) {
            $this->sendSlack($item, $slack, $title, $summary, $inboxUrl, $links);
        }

        $telegram = $this->config($teamId, 'telegram');
        if ($telegram) {
            $this->sendTelegram($item, $telegram, $title, $summary, $inboxUrl, $links);
        }

        $discord = $this->config($teamId, 'discord');
        if ($discord) {
            $this->sendDiscord($item, $discord, $title, $summary, $inboxUrl, $links);
        }

        $teams = $this->config($teamId, 'teams');
        if ($teams) {
            $this->sendTeams($item, $teams, $title, $summary, $inboxUrl, $links);
        }

        $googleChat = $this->config($teamId, 'google_chat');
        if ($googleChat) {
            $this->sendGoogleChat($item, $itemId, $googleChat, $title, $summary, $inboxUrl, $links);
        }

        $whatsapp = $this->config($teamId, 'whatsapp');
        if ($whatsapp) {
            $this->sendWhatsApp($item, $whatsapp, $title, $summary, $inboxUrl, $links);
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
     * @param  array<string, string>  $item
     * @param  array<string, mixed>  $credentials
     * @param  array<string, string>  $links  decision label => signed URL; empty for inbox only
     */
    private function sendSlack(array $item, array $credentials, string $title, ?string $summary, string $inboxUrl, array $links): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        $text = '*Approval needed:* '.$this->escapeMrkdwn($title);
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

        $this->postWebhook($item, 'slack', $webhookUrl, [
            'text' => 'Approval needed: '.$title,
            'blocks' => [
                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $text]],
                ['type' => 'actions', 'elements' => $elements],
            ],
        ]);
    }

    /**
     * @param  array<string, string>  $item
     * @param  array<string, mixed>  $credentials
     * @param  array<string, string>  $links
     */
    private function sendTelegram(array $item, array $credentials, string $title, ?string $summary, string $inboxUrl, array $links): void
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
        $text .= "\n".'<a href="'.e($inboxUrl).'">'.self::INBOX_LABEL.'</a>';

        $buttons = [];
        foreach ($links === [] ? [self::INBOX_LABEL => $inboxUrl] : $links as $label => $url) {
            $buttons[] = ['text' => $label, 'url' => $url];
        }

        $this->postWebhook($item, 'telegram', "https://api.telegram.org/bot{$botToken}/sendMessage", [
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
     * @param  array<string, mixed>  $credentials
     * @param  array<string, string>  $links
     */
    private function sendDiscord(array $item, array $credentials, string $title, ?string $summary, string $inboxUrl, array $links): void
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

        $markdownLinks = [];
        foreach ([...$links, self::INBOX_LABEL => $inboxUrl] as $label => $url) {
            $markdownLinks[] = "[{$label}]({$url})";
        }
        $description .= "\n\n".implode(' · ', $markdownLinks);

        $this->postWebhook($item, 'discord', $webhookUrl, [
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
     * @param  array<string, string>  $item
     * @param  array<string, mixed>  $credentials
     * @param  array<string, string>  $links
     */
    private function sendTeams(array $item, array $credentials, string $title, ?string $summary, string $inboxUrl, array $links): void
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

        $actions = [];
        foreach ([...$links, self::INBOX_LABEL => $inboxUrl] as $label => $url) {
            $actions[] = ['type' => 'Action.OpenUrl', 'title' => $label, 'url' => $url];
        }

        $this->postWebhook($item, 'teams', $webhookUrl, [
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
     * @param  array<string, mixed>  $credentials
     * @param  array<string, string>  $links
     */
    private function sendGoogleChat(array $item, string $itemId, array $credentials, string $title, ?string $summary, string $inboxUrl, array $links): void
    {
        $webhookUrl = $credentials['webhook_url'] ?? null;
        if (! is_string($webhookUrl) || $webhookUrl === '') {
            return;
        }

        $paragraph = e($title);
        if ($summary !== null) {
            $paragraph .= '<br>'.e($summary);
        }

        $fallback = 'Approval needed: '.str_replace(['<', '>'], ['‹', '›'], $title);
        foreach ($links === [] ? [self::INBOX_LABEL => $inboxUrl] : $links as $label => $url) {
            $fallback .= "\n{$label}: {$url}";
        }

        $buttons = [];
        foreach ([...$links, self::INBOX_LABEL => $inboxUrl] as $label => $url) {
            $buttons[] = ['text' => $label, 'onClick' => ['openLink' => ['url' => $url]]];
        }

        $this->postWebhook($item, 'google_chat', $webhookUrl, [
            'text' => $fallback,
            'cardsV2' => [[
                'cardId' => 'approval-'.$itemId,
                'card' => [
                    'header' => ['title' => 'Approval needed'],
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
     * @param  array<string, mixed>  $credentials
     * @param  array<string, string>  $links
     */
    private function sendWhatsApp(array $item, array $credentials, string $title, ?string $summary, string $inboxUrl, array $links): void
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
                        'parameters' => [
                            $text($parameterTitle),
                            $text($links['Approve'] ?? $inboxUrl),
                            $text($links['Reject'] ?? $inboxUrl),
                        ],
                    ]],
                ],
            ];
        } else {
            $body = 'Approval needed: '.Str::limit($title, 300)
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

        $this->postWebhook($item, 'whatsapp', "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages", $payload, $accessToken);
    }

    /**
     * Posts to a webhook; failures are logged without the URL, payload,
     * headers or exception message (webhook URLs and the Telegram bot URL
     * embed their secret token, and WhatsApp sends a bearer token).
     *
     * @param  array<string, string>  $item  log context identifying the item
     * @param  array<string, mixed>  $payload
     */
    private function postWebhook(array $item, string $channel, string $url, array $payload, ?string $bearerToken = null): void
    {
        try {
            $request = Http::timeout(self::REQUEST_TIMEOUT_SECONDS);
            if ($bearerToken !== null) {
                $request = $request->withToken($bearerToken);
            }
            $request->post($url, $payload)->throw();
        } catch (Throwable $e) {
            Log::warning('Approval chat link delivery failed', [
                ...$item,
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
