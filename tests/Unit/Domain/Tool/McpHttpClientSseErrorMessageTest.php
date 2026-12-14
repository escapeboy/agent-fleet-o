<?php

namespace Tests\Unit\Domain\Tool;

use App\Domain\Tool\Services\McpHttpClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McpHttpClientSseErrorMessageTest extends TestCase
{
    private function fakeStatuses(int $post, int $get, string $getBody = ''): void
    {
        Http::fake(function (Request $request) use ($post, $get, $getBody) {
            return $request->method() === 'GET'
                ? Http::response($getBody, $get)
                : Http::response('nope', $post);
        });
    }

    private function messageOf(callable $call): string
    {
        try {
            $call();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('Expected an exception');
    }

    public function test_sse_connect_404_names_redacted_url_and_explains_appended_sse(): void
    {
        $this->fakeStatuses(404, 404);

        $message = $this->messageOf(fn () => (new McpHttpClient)->callTool('http://h/mcp?api_key=SECRET123', 'x'));

        $this->assertStringContainsString('SSE connect failed: HTTP 404', $message);
        $this->assertStringContainsString('http://h/mcp/sse', $message);
        $this->assertStringContainsString("'/sse' was appended", $message);
        $this->assertStringContainsString('base URL', $message);
        $this->assertStringNotContainsString('SECRET123', $message);
    }

    public function test_sse_connect_401_hints_at_credentials(): void
    {
        $this->fakeStatuses(404, 401);

        $message = $this->messageOf(fn () => (new McpHttpClient)->listTools('http://h/mcp?api_key=SECRET123'));

        $this->assertStringContainsString('SSE connect failed: HTTP 401', $message);
        $this->assertStringContainsString('http://h/mcp/sse', $message);
        $this->assertStringContainsString('API key or Authorization header', $message);
        $this->assertStringNotContainsString('SECRET123', $message);
    }

    public function test_missing_endpoint_event_names_url_and_suggests_streamable_http(): void
    {
        $this->fakeStatuses(404, 200, "hello\n");

        $message = $this->messageOf(fn () => (new McpHttpClient)->callTool('http://h/mcp?k=SECRET123', 'x'));

        $this->assertStringContainsString('no endpoint event received', $message);
        $this->assertStringContainsString('http://h/mcp/sse', $message);
        $this->assertStringContainsString('Streamable HTTP', $message);
        $this->assertStringNotContainsString('SECRET123', $message);
    }

    public function test_session_post_failure_redacts_session_url(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'GET') {
                return Http::response("event: endpoint\ndata: /messages?session=SESS42\n\n");
            }
            if ($path === '/messages') {
                return Http::response('boom', 500);
            }

            return Http::response('nope', 404);
        });

        $call = $this->messageOf(fn () => (new McpHttpClient)->callTool('http://h/mcp', 'x'));
        $list = $this->messageOf(fn () => (new McpHttpClient)->listTools('http://h/mcp'));

        $this->assertStringContainsString('SSE tool call failed: HTTP 500', $call);
        $this->assertStringContainsString('SSE tools/list failed: HTTP 500', $list);
        foreach ([$call, $list] as $message) {
            $this->assertStringContainsString('http://h/messages', $message);
            $this->assertStringNotContainsString('SESS42', $message);
        }
    }

    public function test_userinfo_in_url_is_redacted(): void
    {
        $this->fakeStatuses(404, 404);

        $message = $this->messageOf(fn () => (new McpHttpClient)->callTool('http://user:pw@h/mcp?token=SECRET123', 'x'));

        $this->assertStringContainsString('http://h/mcp/sse', $message);
        $this->assertStringNotContainsString('pw@', $message);
        $this->assertStringNotContainsString('SECRET123', $message);
    }

    public function test_token_like_session_path_segment_is_masked(): void
    {
        Http::fake(function (Request $request) {
            if ($request->method() === 'GET') {
                return Http::response("event: endpoint\ndata: /messages/3f2a9c1e7b4d4e0a9f1c\n\n");
            }
            if (str_starts_with((string) parse_url($request->url(), PHP_URL_PATH), '/messages/')) {
                return Http::response('boom', 500);
            }

            return Http::response('nope', 404);
        });

        $message = $this->messageOf(fn () => (new McpHttpClient)->callTool('http://h/mcp/sk1ab2cd3ef4gh5ij6kl', 'x'));

        $this->assertStringContainsString('http://h/messages/***', $message);
        $this->assertStringNotContainsString('3f2a9c1e7b4d4e0a9f1c', $message);
        $this->assertStringNotContainsString('sk1ab2cd3ef4gh5ij6kl', $message);
    }

    public function test_token_like_path_segment_in_server_url_is_masked_on_connect(): void
    {
        $this->fakeStatuses(404, 404);

        $connect = $this->messageOf(fn () => (new McpHttpClient)->listTools('http://h/mcp/sk1ab2cd3ef4gh5ij6kl'));

        $this->assertStringContainsString('http://h/mcp/***/sse', $connect);
        $this->assertStringNotContainsString('sk1ab2cd3ef4gh5ij6kl', $connect);
    }
}
