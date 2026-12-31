<?php

namespace Tests\Unit\Domain\Project;

use App\Domain\Outbound\Enums\OutboundActionStatus;
use App\Domain\Outbound\Exceptions\BlacklistedException;
use App\Domain\Outbound\Exceptions\ContentQualityException;
use App\Domain\Outbound\Exceptions\RateLimitExceededException;
use App\Domain\Outbound\Models\OutboundAction;
use App\Domain\Project\Enums\ProjectRunDeliveryFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProjectRunDeliveryFailureTest extends TestCase
{
    #[DataProvider('throwables')]
    public function test_maps_a_throwable(\Throwable $exception, ProjectRunDeliveryFailure $expected): void
    {
        $this->assertSame($expected, ProjectRunDeliveryFailure::fromThrowable($exception));
    }

    /** @return array<string, array{\Throwable, ProjectRunDeliveryFailure}> */
    public static function throwables(): array
    {
        return [
            'blacklist' => [new BlacklistedException('x'), ProjectRunDeliveryFailure::Blocked],
            'rate limit' => [new RateLimitExceededException('x'), ProjectRunDeliveryFailure::RateLimited],
            'quality gate' => [new ContentQualityException('x'), ProjectRunDeliveryFailure::QualityGate],
            'unsupported channel' => [new \ValueError('x'), ProjectRunDeliveryFailure::NotConfigured],
            'other' => [new \RuntimeException('x'), ProjectRunDeliveryFailure::Unexpected],
        ];
    }

    /** @param  array<string, mixed>|null  $response */
    #[DataProvider('responses')]
    public function test_maps_a_failed_action(?array $response, ProjectRunDeliveryFailure $expected): void
    {
        $action = new OutboundAction(['status' => OutboundActionStatus::Failed, 'response' => $response]);

        $this->assertSame($expected, ProjectRunDeliveryFailure::fromAction($action));
    }

    /** @return array<string, array{array<string, mixed>|null, ProjectRunDeliveryFailure}> */
    public static function responses(): array
    {
        $cases = [
            'slack 401' => [['error' => 'x', 'status' => 401], ProjectRunDeliveryFailure::Unauthorized],
            'slack 403' => [['error' => 'x', 'status' => 403], ProjectRunDeliveryFailure::Unauthorized],
            'slack 404' => [['error' => 'x', 'status' => 404], ProjectRunDeliveryFailure::TargetNotFound],
            'slack 410' => [['error' => 'x', 'status' => 410], ProjectRunDeliveryFailure::TargetNotFound],
            'telegram 429' => [['ok' => false, 'error_code' => 429], ProjectRunDeliveryFailure::RateLimited],
            'telegram 400' => [['ok' => false, 'error_code' => 400], ProjectRunDeliveryFailure::Rejected],
            'status 503' => [['status' => 503], ProjectRunDeliveryFailure::ServiceError],
            'resend 403' => [['error' => 'Resend API error (403): x'], ProjectRunDeliveryFailure::Unauthorized],
            'resend 422' => [['error' => 'Resend API error (422): x'], ProjectRunDeliveryFailure::Rejected],
            'array error' => [['error' => ['code' => 404, 'message' => 'not configured']], ProjectRunDeliveryFailure::Unexpected],
            'unknown error' => [['error' => 'Something odd'], ProjectRunDeliveryFailure::Unexpected],
            'no response' => [null, ProjectRunDeliveryFailure::Unexpected],
        ];

        $messages = [
            'Slack webhook URL not configured' => ProjectRunDeliveryFailure::NotConfigured,
            'No SMTP connector configured for this team.' => ProjectRunDeliveryFailure::NotConfigured,
            'No Resend API key configured for this team.' => ProjectRunDeliveryFailure::NotConfigured,
            'No valid email address in target or connector default_recipient.' => ProjectRunDeliveryFailure::InvalidTarget,
            'No URL in webhook target.' => ProjectRunDeliveryFailure::InvalidTarget,
            'No chat_id in target' => ProjectRunDeliveryFailure::InvalidTarget,
            "URL scheme 'ftp' is not allowed. Only http/https are permitted." => ProjectRunDeliveryFailure::InvalidTarget,
            'Cannot parse host from URL: [url]' => ProjectRunDeliveryFailure::InvalidTarget,
            "Host 'x' could not be resolved or has no A records." => ProjectRunDeliveryFailure::InvalidTarget,
            "Host 'x' resolves to a private or internal address and is not allowed." => ProjectRunDeliveryFailure::InvalidTarget,
            "Host '::1' is a loopback address and is not allowed." => ProjectRunDeliveryFailure::InvalidTarget,
            "Host 'x' is a private or link-local IPv6 address and is not allowed." => ProjectRunDeliveryFailure::InvalidTarget,
            'Webhook URL contains shell chain operators and was rejected.' => ProjectRunDeliveryFailure::InvalidTarget,
            'Failed to authenticate on SMTP server' => ProjectRunDeliveryFailure::Unauthorized,
            'cURL error 6: Could not resolve host' => ProjectRunDeliveryFailure::Unreachable,
            'Connection could not be established with host' => ProjectRunDeliveryFailure::Unreachable,
        ];

        foreach ($messages as $message => $expected) {
            $cases[$message] = [['error' => $message], $expected];
        }

        return $cases;
    }

    public function test_skipped_action_is_not_configured(): void
    {
        $action = new OutboundAction(['status' => OutboundActionStatus::Skipped]);

        $this->assertSame(ProjectRunDeliveryFailure::NotConfigured, ProjectRunDeliveryFailure::fromAction($action));
    }
}
