<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Domain\Budget\Exceptions\InsufficientBudgetException;
use App\Domain\Outbound\Exceptions\BlacklistedException;
use App\Domain\Outbound\Exceptions\RateLimitExceededException as OutboundRateLimitException;
use App\Domain\Signal\Exceptions\InvalidSignalTransitionException;
use App\Infrastructure\AI\Exceptions\BridgeTimeoutException;
use App\Infrastructure\AI\Exceptions\PaidProviderBlockedException;
use App\Infrastructure\AI\Exceptions\RateLimitExceededException as AiRateLimitException;
use App\Infrastructure\Git\Exceptions\GitAuthException;
use App\Infrastructure\Git\Exceptions\GitFileNotFoundException;
use App\Mcp\ErrorClassifier;
use App\Mcp\ErrorCode;
use App\Mcp\Exceptions\DeadlineExceededException;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class ErrorClassifierTest extends TestCase
{
    private ErrorClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new ErrorClassifier;
    }

    public function test_classifies_deadline_exceeded(): void
    {
        $result = $this->classifier->classify(DeadlineExceededException::afterMs(100, 50));

        $this->assertSame('DEADLINE_EXCEEDED', $result['code']);
        $this->assertFalse($result['retryable']);
    }

    public function test_classifies_paid_provider_blocked_as_failed_precondition(): void
    {
        $exception = new PaidProviderBlockedException(['anthropic']);

        $result = $this->classifier->classify($exception);

        $this->assertSame('FAILED_PRECONDITION', $result['code']);
        $this->assertFalse($result['retryable']);
        $this->assertSame($exception->getMessage(), $result['message']);
    }

    public function test_classifies_bridge_timeout_as_deadline(): void
    {
        $result = $this->classifier->classify(new BridgeTimeoutException('req-abc', 30));

        $this->assertSame('DEADLINE_EXCEEDED', $result['code']);
    }

    public function test_classifies_authorization_exception_as_permission_denied(): void
    {
        $result = $this->classifier->classify(new AuthorizationException('no'));

        $this->assertSame('PERMISSION_DENIED', $result['code']);
        $this->assertFalse($result['retryable']);
    }

    public function test_classifies_access_denied_http(): void
    {
        $result = $this->classifier->classify(new AccessDeniedHttpException);

        $this->assertSame('PERMISSION_DENIED', $result['code']);
    }

    public function test_classifies_git_auth_as_permission_denied(): void
    {
        $result = $this->classifier->classify(new GitAuthException('bad token'));

        $this->assertSame('PERMISSION_DENIED', $result['code']);
    }

    public function test_classifies_throttle_as_resource_exhausted_with_retry_after(): void
    {
        $exception = new ThrottleRequestsException('Too many', null, ['Retry-After' => '42']);
        $result = $this->classifier->classify($exception);

        $this->assertSame('RESOURCE_EXHAUSTED', $result['code']);
        $this->assertTrue($result['retryable']);
        $this->assertSame(42000, $result['retry_after_ms']);
    }

    public function test_classifies_ai_rate_limit(): void
    {
        $result = $this->classifier->classify(new AiRateLimitException('limit'));

        $this->assertSame('RESOURCE_EXHAUSTED', $result['code']);
    }

    public function test_classifies_outbound_rate_limit(): void
    {
        $result = $this->classifier->classify(new OutboundRateLimitException('limit'));

        $this->assertSame('RESOURCE_EXHAUSTED', $result['code']);
    }

    public function test_classifies_insufficient_budget(): void
    {
        $result = $this->classifier->classify(new InsufficientBudgetException('out'));

        $this->assertSame('RESOURCE_EXHAUSTED', $result['code']);
    }

    public function test_classifies_model_not_found(): void
    {
        $result = $this->classifier->classify(new ModelNotFoundException);

        $this->assertSame('NOT_FOUND', $result['code']);
    }

    public function test_classifies_not_found_http(): void
    {
        $result = $this->classifier->classify(new NotFoundHttpException);

        $this->assertSame('NOT_FOUND', $result['code']);
    }

    public function test_classifies_git_file_not_found(): void
    {
        $result = $this->classifier->classify(new GitFileNotFoundException('missing'));

        $this->assertSame('NOT_FOUND', $result['code']);
    }

    public function test_classifies_validation_exception_with_details(): void
    {
        $validator = validator(['name' => ''], ['name' => 'required']);
        $exception = new ValidationException($validator);

        $result = $this->classifier->classify($exception);

        $this->assertSame('INVALID_ARGUMENT', $result['code']);
        $this->assertArrayHasKey('details', $result);
        $this->assertArrayHasKey('name', $result['details']);
    }

    public function test_classifies_plain_invalid_argument_exception(): void
    {
        // SSRF guards and other validators throw plain \InvalidArgumentException.
        // Must classify as INVALID_ARGUMENT, not fall back to retryable INTERNAL,
        // otherwise agents retry with malicious URLs. Fix from Phase 2 security review.
        $result = $this->classifier->classify(new \InvalidArgumentException('URL resolves to a private address.'));

        $this->assertSame('INVALID_ARGUMENT', $result['code']);
        $this->assertFalse($result['retryable']);
    }

    public function test_classifies_blacklisted_as_failed_precondition(): void
    {
        $result = $this->classifier->classify(new BlacklistedException('blocked'));

        $this->assertSame('FAILED_PRECONDITION', $result['code']);
    }

    public function test_classifies_invalid_signal_transition(): void
    {
        $result = $this->classifier->classify(new InvalidSignalTransitionException('bad transition'));

        $this->assertSame('FAILED_PRECONDITION', $result['code']);
    }

    public function test_classifies_connection_exception_as_unavailable(): void
    {
        $result = $this->classifier->classify(new ConnectionException('down'));

        $this->assertSame('UNAVAILABLE', $result['code']);
        $this->assertTrue($result['retryable']);
    }

    public function test_connection_exception_message_is_scrubbed(): void
    {
        $result = $this->classifier->classify(new ConnectionException(
            'Could not resolve host: internal-service.prod.svc.cluster.local:5432',
        ));

        $this->assertSame('UNAVAILABLE', $result['code']);
        $this->assertSame('Upstream service unavailable.', $result['message']);
        $this->assertStringNotContainsString('internal-service', $result['message']);
        $this->assertStringNotContainsString('5432', $result['message']);
    }

    public function test_model_not_found_message_is_scrubbed(): void
    {
        $exception = new ModelNotFoundException;
        $exception->setModel(User::class, ['abc-123']);

        $result = $this->classifier->classify($exception);

        $this->assertSame('NOT_FOUND', $result['code']);
        $this->assertSame('The requested resource was not found.', $result['message']);
        $this->assertStringNotContainsString('User', $result['message']);
        $this->assertStringNotContainsString('abc-123', $result['message']);
    }

    public function test_classifies_unknown_exception_as_internal(): void
    {
        $result = $this->classifier->classify(new RuntimeException('oops'));

        $this->assertSame('INTERNAL', $result['code']);
        $this->assertTrue($result['retryable']);
        $this->assertSame('An internal error occurred. Check server logs for details.', $result['message']);
    }

    public function test_class_name_hint_catches_plan_limit_exceeded(): void
    {
        $exception = new class('plan limit') extends RuntimeException
        {
            public function getName(): string
            {
                return 'PlanLimitExceededException';
            }
        };

        // Anonymous classes have basename pattern class@anonymous\0... so we simulate a
        // real cloud exception shape by extending a named class instead.
        $namedException = new PlanLimitExceededFakeException('plan');

        $result = $this->classifier->classify($namedException);

        $this->assertSame('RESOURCE_EXHAUSTED', $result['code']);
    }

    public function test_class_name_hint_catches_timeout_exception(): void
    {
        $exception = new TimeoutFakeException('too slow');

        $result = $this->classifier->classify($exception);

        $this->assertSame('DEADLINE_EXCEEDED', $result['code']);
    }

    public function test_message_is_truncated_to_500_chars(): void
    {
        $longMessage = str_repeat('a', 1000);
        // ValidationException message is surfaced (non-scrubbed code path)
        $validator = validator(['x' => $longMessage], ['x' => 'max:10']);
        $result = $this->classifier->classify(new ValidationException($validator));

        $this->assertLessThanOrEqual(500, mb_strlen($result['message']));
    }

    public function test_dynamic_registration_takes_precedence(): void
    {
        $this->classifier->register(RuntimeException::class, ErrorCode::FailedPrecondition);

        $result = $this->classifier->classify(new RuntimeException('oops'));

        $this->assertSame('FAILED_PRECONDITION', $result['code']);
    }

    public function test_internal_errors_have_safe_generic_message(): void
    {
        $result = $this->classifier->classify(new RuntimeException('secret internal detail'));

        $this->assertSame('An internal error occurred. Check server logs for details.', $result['message']);
        $this->assertStringNotContainsString('secret internal detail', $result['message']);
    }

    public function test_classifies_invalid_uuid_query_exception_as_invalid_argument(): void
    {
        $result = $this->classifier->classify($this->queryException('22P02', 'Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: "x"'));

        $this->assertSame('INVALID_ARGUMENT', $result['code']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('An id argument is empty or not a valid UUID. Pass the UUID returned by the matching list tool.', $result['message']);
        $this->assertStringNotContainsString('select', $result['message']);
        $this->assertStringNotContainsString('agents', $result['message']);
    }

    public function test_non_uuid_invalid_text_representation_does_not_blame_uuid(): void
    {
        $result = $this->classifier->classify($this->queryException('22P02', 'Invalid text representation: 7 ERROR:  invalid input syntax for type integer: "abc"'));

        $this->assertSame('INVALID_ARGUMENT', $result['code']);
        $this->assertSame('An argument value has an invalid format for its field.', $result['message']);
    }

    public function test_sqlstate_in_bindings_is_not_trusted(): void
    {
        $e = new QueryException('pgsql', 'select * from agents where name = ?', ['SQLSTATE[22P02]'], new RuntimeException('connection lost'));

        $this->assertFalse($this->classifier->isClientInputError($e));
        $this->assertSame('INTERNAL', $this->classifier->classify($e)['code']);
    }

    public function test_other_query_exceptions_stay_internal(): void
    {
        $unique = $this->classifier->classify($this->queryException('23505', 'Unique violation: 7 ERROR:  duplicate key value'));
        $this->assertSame('INTERNAL', $unique['code']);
        $this->assertSame('An internal error occurred. Check server logs for details.', $unique['message']);

        $bare = $this->classifier->classify(new QueryException('pgsql', 'select 1', [], new PDOException('connection lost')));
        $this->assertSame('INTERNAL', $bare['code']);
        $this->assertSame('An internal error occurred. Check server logs for details.', $bare['message']);
    }

    public function test_is_client_input_error(): void
    {
        $this->assertTrue($this->classifier->isClientInputError($this->queryException('22P02', 'Invalid text representation')));
        $this->assertFalse($this->classifier->isClientInputError(new RuntimeException('SQLSTATE[22P02]')));
        $this->assertFalse($this->classifier->isClientInputError($this->queryException('23505', 'Unique violation')));
    }

    public function test_is_malformed_uuid_error(): void
    {
        $this->assertTrue($this->classifier->isMalformedUuidError(
            $this->queryException('22P02', 'Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: "none"'),
        ));
        $this->assertFalse($this->classifier->isMalformedUuidError(
            $this->queryException('22P02', 'Invalid text representation: 7 ERROR:  invalid input syntax for type integer: "abc"'),
        ));
        $this->assertFalse($this->classifier->isMalformedUuidError(
            $this->queryException('23505', 'Unique violation: 7 ERROR:  invalid input syntax for type uuid: "none"'),
        ));
        $this->assertFalse($this->classifier->isMalformedUuidError(new RuntimeException('invalid input syntax for type uuid')));
    }

    private function queryException(string $sqlState, string $detail): QueryException
    {
        $pdo = new PDOException("SQLSTATE[{$sqlState}]: {$detail}");
        $pdo->errorInfo = [$sqlState, 7, $detail];

        return new QueryException('pgsql', 'select * from agents where id = ?', ['x'], $pdo);
    }
}

class PlanLimitExceededFakeException extends RuntimeException {}
class TimeoutFakeException extends RuntimeException {}
