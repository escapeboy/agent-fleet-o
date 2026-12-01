<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Methods\MultiRoundTripCallTool;
use App\Mcp\Protocol\ProtocolContext;
use App\Mcp\Protocol\ProtocolVersions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Schema\Implementation;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use PDOException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class FullServerToolErrorClassificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FullServerFixtureThrowingTool::$exception = null;
    }

    protected function tearDown(): void
    {
        FullServerFixtureThrowingTool::$exception = null;
        app()->forgetInstance(ProtocolContext::BINDING);

        parent::tearDown();
    }

    private function context(): ServerContext
    {
        return new ServerContext(
            supportedProtocolVersions: ProtocolVersions::SUPPORTED,
            serverCapabilities: [],
            implementation: new Implementation(name: 'test', version: '1.0'),
            instructions: '',
            maxPaginationLength: 100,
            defaultPaginationLength: 50,
            tools: [
                FullServerFixtureThrowingTool::class,
                FullServerFixtureTextTool::class,
            ],
            resources: [],
            prompts: [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function callTool(string $name): array
    {
        $request = new JsonRpcRequest(
            id: 1,
            method: 'tools/call',
            params: ['name' => $name, 'arguments' => []],
        );

        app()->instance('mcp.request', $request->toRequest());

        try {
            $response = app(MultiRoundTripCallTool::class)->handle($request, $this->context());
        } finally {
            app()->forgetInstance('mcp.request');
        }

        return $response->toArray()['result'] ?? [];
    }

    private function uuidQueryException(string $binding): QueryException
    {
        $detail = 'invalid input syntax for type uuid: "'.$binding.'"';
        $pdo = new PDOException('SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  '.$detail);
        $pdo->errorInfo = ['22P02', 7, $detail];

        return new QueryException('pgsql', 'select * from agents where id = ?', [$binding], $pdo);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function decodeError(array $result): array
    {
        $this->assertTrue($result['isError'] ?? null);

        $text = $result['content'][0]['text'] ?? null;
        $this->assertIsString($text);

        $decoded = json_decode($text, true);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['error'] ?? null);

        return $decoded['error'];
    }

    public function test_non_compact_tool_throwing_invalid_uuid_query_exception_returns_invalid_argument_and_is_not_reported(): void
    {
        Exceptions::fake();

        FullServerFixtureThrowingTool::$exception = $this->uuidQueryException('not-a-uuid');

        $error = $this->decodeError($this->callTool('full_server_fixture_throwing'));

        $this->assertSame('INVALID_ARGUMENT', $error['code']);
        $this->assertFalse($error['retryable']);
        $this->assertIsString($error['message']);
        $this->assertStringContainsString('UUID', $error['message']);
        $this->assertStringNotContainsString('select', $error['message']);
        $this->assertStringNotContainsString('not-a-uuid', $error['message']);

        Exceptions::assertNotReported(QueryException::class);
    }

    public function test_empty_uuid_binding_is_also_classified_as_invalid_argument(): void
    {
        Exceptions::fake();

        FullServerFixtureThrowingTool::$exception = $this->uuidQueryException('');

        $error = $this->decodeError($this->callTool('full_server_fixture_throwing'));

        $this->assertSame('INVALID_ARGUMENT', $error['code']);
        $this->assertIsString($error['message']);
        $this->assertStringContainsString('UUID', $error['message']);

        Exceptions::assertNotReported(QueryException::class);
    }

    public function test_non_client_exception_is_not_converted_to_invalid_argument(): void
    {
        Exceptions::fake();

        FullServerFixtureThrowingTool::$exception = new RuntimeException('boom');

        $result = $this->callTool('full_server_fixture_throwing');

        // Upstream handling is kept: the exception message becomes the error text.
        $this->assertTrue($result['isError'] ?? null);
        $this->assertSame('boom', $result['content'][0]['text'] ?? null);
    }

    public function test_other_query_exception_is_reported_and_does_not_leak_sql(): void
    {
        Exceptions::fake();

        $detail = 'duplicate key value violates unique constraint "agents_pkey"';
        $pdo = new PDOException('SQLSTATE[23505]: Unique violation: 7 ERROR:  '.$detail);
        $pdo->errorInfo = ['23505', 7, $detail];

        FullServerFixtureThrowingTool::$exception = new QueryException(
            'pgsql',
            'insert into agents (id, secret) values (?, ?)',
            ['abc', 'top-secret-binding'],
            $pdo,
        );

        $error = $this->decodeError($this->callTool('full_server_fixture_throwing'));

        $this->assertSame('INTERNAL', $error['code']);
        $this->assertStringNotContainsString('insert', $error['message']);
        $this->assertStringNotContainsString('top-secret-binding', $error['message']);

        Exceptions::assertReported(QueryException::class);
    }

    public function test_successful_tool_result_is_unchanged(): void
    {
        $result = $this->callTool('full_server_fixture_text');

        $this->assertFalse($result['isError'] ?? null);
        $this->assertSame('ok', $result['content'][0]['text'] ?? null);
    }
}

class FullServerFixtureThrowingTool extends Tool
{
    public static ?Throwable $exception = null;

    protected string $name = 'full_server_fixture_throwing';

    protected string $description = 'Throwing fixture.';

    public function handle(Request $request): Response
    {
        throw self::$exception ?? new RuntimeException('no exception configured');
    }
}

class FullServerFixtureTextTool extends Tool
{
    protected string $name = 'full_server_fixture_text';

    protected string $description = 'Text fixture.';

    public function handle(Request $request): Response
    {
        return Response::text('ok');
    }
}
