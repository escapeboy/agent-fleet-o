<?php

namespace App\Domain\Project\Enums;

use App\Domain\Outbound\Enums\OutboundActionStatus;
use App\Domain\Outbound\Exceptions\BlacklistedException;
use App\Domain\Outbound\Exceptions\ContentQualityException;
use App\Domain\Outbound\Exceptions\RateLimitExceededException;
use App\Domain\Outbound\Models\OutboundAction;

/**
 * Fixed, secret-free reason why a project run's results were not delivered.
 * Only the case is ever stored; runtime error text is never kept.
 */
enum ProjectRunDeliveryFailure: string
{
    case Blocked = 'blocked';
    case RateLimited = 'rate_limited';
    case QualityGate = 'quality_gate';
    case NotConfigured = 'not_configured';
    case InvalidTarget = 'invalid_target';
    case Unauthorized = 'unauthorized';
    case TargetNotFound = 'target_not_found';
    case Rejected = 'rejected';
    case ServiceError = 'service_error';
    case Unreachable = 'unreachable';
    case Unexpected = 'unexpected';

    public function label(): string
    {
        return match ($this) {
            self::Blocked => 'Blocked by a blacklist rule or a plugin. Check the blacklist and plugin settings.',
            self::RateLimited => 'A rate limit was reached. Wait, or check the channel and target limits.',
            self::QualityGate => 'The content quality gate blocked the message. Check the quality gate settings.',
            self::NotConfigured => 'The channel is not set up. Check the connector settings.',
            self::InvalidTarget => 'The target is missing or not allowed. Check the delivery target.',
            self::Unauthorized => 'The channel refused the credentials. Check the connector credentials.',
            self::TargetNotFound => 'The target was not found. Check the delivery target.',
            self::Rejected => 'The channel rejected the message. Check the delivery target and settings.',
            self::ServiceError => 'The channel service had an error. Check the status of the service.',
            self::Unreachable => 'The channel could not be reached. Check the server address and network.',
            self::Unexpected => 'Delivery failed unexpectedly. Check the connector settings and logs.',
        };
    }

    public static function fromThrowable(\Throwable $exception): self
    {
        return match (true) {
            $exception instanceof BlacklistedException => self::Blocked,
            $exception instanceof RateLimitExceededException => self::RateLimited,
            $exception instanceof ContentQualityException => self::QualityGate,
            // Unsupported channel.
            $exception instanceof \ValueError => self::NotConfigured,
            default => self::Unexpected,
        };
    }

    public static function fromAction(OutboundAction $action): self
    {
        if ($action->getAttribute('status') === OutboundActionStatus::Skipped) {
            return self::NotConfigured;
        }

        $response = $action->getAttribute('response') ?? [];
        $error = $response['error'] ?? null;
        $status = self::httpStatus($response);

        if ($status !== null) {
            return match (true) {
                $status === 401, $status === 403 => self::Unauthorized,
                $status === 404, $status === 410 => self::TargetNotFound,
                $status === 429 => self::RateLimited,
                $status >= 500 && $status < 600 => self::ServiceError,
                $status >= 400 && $status < 500 => self::Rejected,
                default => self::Unexpected,
            };
        }

        return is_string($error) ? self::fromMessage($error) : self::Unexpected;
    }

    /** @param  array<array-key, mixed>  $response */
    private static function httpStatus(array $response): ?int
    {
        foreach (['status', 'error_code'] as $key) {
            if (is_int($response[$key] ?? null)) {
                return $response[$key];
            }
        }

        $error = $response['error'] ?? null;
        if (is_string($error) && preg_match('/^Resend API error \((\d{3})\)/', $error, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    private static function fromMessage(string $message): self
    {
        $known = [
            self::NotConfigured->value => [
                'not configured',
                'No SMTP connector configured',
                'No Resend API key configured',
            ],
            self::InvalidTarget->value => [
                'No valid email address',
                'No URL in webhook target',
                'No chat_id in target',
                // SsrfGuard
                'is not allowed. Only http/https',
                'Cannot parse host from URL',
                'could not be resolved or has no A records',
                'resolves to a private or internal address',
                'is a loopback address',
                'is a private or link-local IPv6 address',
                'shell chain operators',
            ],
            self::Unauthorized->value => ['Failed to authenticate'],
            self::Unreachable->value => ['cURL error', 'Connection could not be established'],
        ];

        foreach ($known as $reason => $fragments) {
            foreach ($fragments as $fragment) {
                if (str_contains($message, $fragment)) {
                    return self::from($reason);
                }
            }
        }

        return self::Unexpected;
    }
}
