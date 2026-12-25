<?php

namespace Tests\Unit\Infrastructure\Sentry;

use App\Infrastructure\AI\Exceptions\LocalAgentErrorResultException;
use App\Infrastructure\AI\Exceptions\LocalAgentModelUnavailableException;
use App\Infrastructure\AI\Exceptions\LocalAgentRateLimitException;
use App\Infrastructure\AI\Exceptions\PaidProviderBlockedException;
use App\Infrastructure\AI\Exceptions\ProviderKeyRejectedException;
use App\Infrastructure\Sentry\BeforeSendFilter;
use Illuminate\Database\QueryException;
use PDOException;
use Predis\Connection\ConnectionException;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Response\ServerException;
use RuntimeException;
use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

class BeforeSendFilterTest extends TestCase
{
    private function eventFor(\Throwable $exception): array
    {
        $event = Event::createEvent();
        $hint = EventHint::fromArray([
            'exception' => $exception,
        ]);

        return [$event, $hint];
    }

    public function test_drops_redis_loading_server_exception(): void
    {
        [$event, $hint] = $this->eventFor(new ServerException('LOADING Redis is loading the dataset in memory'));

        $result = BeforeSendFilter::filter($event, $hint);

        $this->assertNull($result);
    }

    public function test_keeps_other_predis_server_exceptions(): void
    {
        [$event, $hint] = $this->eventFor(new ServerException('WRONGTYPE Operation against a key holding the wrong kind of value'));

        $result = BeforeSendFilter::filter($event, $hint);

        $this->assertSame($event, $result);
    }

    public function test_keeps_redis_stream_init_exception(): void
    {
        // Regression guard: StreamInitException (connect-time failure) is a
        // different branch and must not be affected by the LOADING check.
        [$event, $hint] = $this->eventFor(new StreamInitException('Connection refused'));

        $result = BeforeSendFilter::filter($event, $hint);

        $this->assertNull($result);
    }

    public function test_drops_redis_stream_already_at_end_connection_exception(): void
    {
        $conn = $this->createStub(NodeConnectionInterface::class);
        [$event, $hint] = $this->eventFor(new ConnectionException($conn, 'Stream is already at the end [tcp://agent-fleet-redis:6379]'));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_other_predis_connection_exceptions(): void
    {
        $conn = $this->createStub(NodeConnectionInterface::class);
        [$event, $hint] = $this->eventFor(new ConnectionException($conn, 'Error while reading line from the server. [tcp://agent-fleet-redis:6379]'));

        $this->assertSame($event, BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_unrelated_exceptions(): void
    {
        [$event, $hint] = $this->eventFor(new RuntimeException('Something unrelated broke'));

        $result = BeforeSendFilter::filter($event, $hint);

        $this->assertSame($event, $result);
    }

    public function test_drops_local_agent_model_unavailable_exception(): void
    {
        [$event, $hint] = $this->eventFor(new LocalAgentModelUnavailableException(
            'Coder',
            'error',
            "There's an issue with the selected model (x). It may not exist or you may not have access to it.",
            'x',
        ));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_drops_local_agent_rate_limit_exception(): void
    {
        [$event, $hint] = $this->eventFor(new LocalAgentRateLimitException(
            'Coder',
            'error',
            'Claude AI usage limit reached|1767225600',
            null,
            'five_hour',
        ));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_drops_base_local_agent_error_with_selected_model_text(): void
    {
        [$event, $hint] = $this->eventFor(new LocalAgentErrorResultException(
            'Coder',
            'error',
            "There's an issue with the selected model (x). It may not exist or you may not have access to it.",
        ));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_drops_base_local_agent_error_with_usage_limit_text(): void
    {
        [$event, $hint] = $this->eventFor(new LocalAgentErrorResultException(
            'Coder',
            'error',
            'Claude AI usage limit reached|1767225600',
        ));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_unrelated_local_agent_error_result(): void
    {
        [$event, $hint] = $this->eventFor(new LocalAgentErrorResultException(
            'Coder',
            'error_max_turns',
            'Reached maximum number of turns',
        ));

        $this->assertSame($event, BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_local_agent_error_when_only_agent_name_matches_pattern(): void
    {
        [$event, $hint] = $this->eventFor(new LocalAgentErrorResultException(
            'Hit Your Limit Bot',
            'error_max_turns',
            'Reached maximum number of turns',
        ));

        $this->assertSame($event, BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_plain_runtime_exception_with_selected_model_text(): void
    {
        [$event, $hint] = $this->eventFor(new RuntimeException('issue with the selected model'));

        $this->assertSame($event, BeforeSendFilter::filter($event, $hint));
    }

    public function test_drops_malformed_uuid_query_exception_on_http_request(): void
    {
        [$event, $hint] = $this->eventFor($this->invalidTextQueryException('uuid', 'none'));
        $event->setRequest(['url' => 'https://example.test/agents/none', 'method' => 'GET']);

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_malformed_uuid_query_exception_without_request_context(): void
    {
        [$event, $hint] = $this->eventFor($this->invalidTextQueryException('uuid', 'none'));

        $this->assertSame($event, BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_other_invalid_text_query_exception_on_http_request(): void
    {
        [$event, $hint] = $this->eventFor($this->invalidTextQueryException('integer', 'abc'));
        $event->setRequest(['url' => 'https://example.test/agents/abc', 'method' => 'GET']);

        $this->assertSame($event, BeforeSendFilter::filter($event, $hint));
    }

    private function invalidTextQueryException(string $type, string $value): QueryException
    {
        $detail = "ERROR:  invalid input syntax for type {$type}: \"{$value}\"";
        $pdo = new PDOException("SQLSTATE[22P02]: Invalid text representation: 7 {$detail}");
        $pdo->errorInfo = ['22P02', 7, $detail];

        return new QueryException('pgsql', 'select * from agents where id = ?', [$value], $pdo);
    }

    public function test_returns_event_when_hint_has_no_exception(): void
    {
        $event = Event::createEvent();

        $this->assertSame($event, BeforeSendFilter::filter($event, null));
    }

    public function test_drops_provider_key_rejected_exception(): void
    {
        [$event, $hint] = $this->eventFor(new ProviderKeyRejectedException('openai', new RuntimeException('Incorrect API key provided')));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_drops_paid_provider_blocked_exception(): void
    {
        [$event, $hint] = $this->eventFor(new PaidProviderBlockedException(['anthropic']));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_drops_permanent_smtp_recipient_rejection(): void
    {
        [$event, $hint] = $this->eventFor(new UnexpectedResponseException('Expected response code "250" but got code "550", with message "550 5.1.1 User unknown".', 550));

        $this->assertNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_temporary_smtp_failure(): void
    {
        [$event, $hint] = $this->eventFor(new UnexpectedResponseException('Expected response code "250" but got code "451", with message "451 4.3.0 Try again later".', 451));

        $this->assertNotNull(BeforeSendFilter::filter($event, $hint));
    }

    public function test_keeps_unrelated_runtime_exception_with_401_message(): void
    {
        [$event, $hint] = $this->eventFor(new RuntimeException('Upstream answered status code 401'));

        $this->assertNotNull(BeforeSendFilter::filter($event, $hint));
    }
}
