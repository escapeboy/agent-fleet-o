<?php

namespace Tests\Feature\Search;

use App\Domain\Search\Exceptions\WebSearchRequestFailedException;
use App\Domain\Search\Exceptions\WebSearchUnavailableException;
use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Connectors\SearxngConnector;
use App\Mcp\Tools\Search\WebSearchTool;
use App\Mcp\Tools\Signal\SearxngSearchTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearxngSearchFailureTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://10.0.0.5:8080';

    private const TRANSPORT_ERROR = 'cURL error 7: Failed to connect to 10.0.0.5 port 8080';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'web_search.driver' => 'searxng',
            'services.searxng.url' => self::URL,
            'web_search.providers.searxng.url' => self::URL,
        ]);
    }

    private function fakeInstance(string $case): void
    {
        Http::fake(match ($case) {
            'down' => fn () => throw new ConnectionException(self::TRANSPORT_ERROR),
            '500' => fn () => Http::response('error', 500),
            '429' => fn () => Http::response('slow down', 429),
            '403' => fn () => Http::response('forbidden', 403),
            'html' => fn () => Http::response('<html><body>Login</body></html>', 200),
            'no-results-key' => fn () => Http::response(['status' => 'ok'], 200),
            'results-not-array' => fn () => Http::response(['results' => 'none'], 200),
            default => fn () => Http::response(['results' => []], 200),
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function search(): array
    {
        return app(SearxngConnector::class)->search(self::URL, 'fleet agents');
    }

    private function searchFailure(string $case): WebSearchUnavailableException
    {
        $this->fakeInstance($case);

        try {
            $this->search();
        } catch (WebSearchUnavailableException $e) {
            return $e;
        }

        $this->fail("search() did not throw for case [{$case}].");
    }

    #[DataProvider('temporaryFailures')]
    public function test_search_throws_request_failed_on_temporary_failure(string $case): void
    {
        $e = $this->searchFailure($case);

        $this->assertInstanceOf(WebSearchRequestFailedException::class, $e);
        $this->assertStringNotContainsString('10.0.0.5', $e->getMessage());
        $this->assertStringNotContainsString('8080', $e->getMessage());
        $this->assertStringNotContainsString('cURL', $e->getMessage());
    }

    public static function temporaryFailures(): array
    {
        return [['down'], ['500'], ['429']];
    }

    #[DataProvider('unusableResponses')]
    public function test_search_throws_unavailable_on_unusable_response(string $case): void
    {
        $e = $this->searchFailure($case);

        $this->assertNotInstanceOf(WebSearchRequestFailedException::class, $e);
        $this->assertStringNotContainsString('10.0.0.5', $e->getMessage());

        if ($case === '403') {
            $this->assertStringContainsString('403', $e->getMessage());
        }
    }

    public static function unusableResponses(): array
    {
        return [['403'], ['html'], ['no-results-key'], ['results-not-array']];
    }

    public function test_search_returns_empty_array_for_valid_empty_result(): void
    {
        $this->fakeInstance('empty');

        $this->assertSame([], $this->search());
    }

    public function test_search_maps_rows_and_skips_malformed_ones(): void
    {
        Http::fake(['*' => Http::response(['results' => [
            'broken',
            ['title' => 'T', 'url' => 'https://example.org', 'content' => 'C', 'score' => 2, 'engine' => 'x'],
        ]])]);

        $this->assertSame(
            [['title' => 'T', 'url' => 'https://example.org', 'content' => 'C', 'score' => 2.0, 'engine' => 'x']],
            $this->search(),
        );
    }

    #[DataProvider('toolFailures')]
    public function test_web_search_tool_reports_failure(string $case, string $code, bool $retryable): void
    {
        $this->fakeInstance($case);

        $this->assertToolError((new WebSearchTool)->handle(new Request(['query' => 'hello'])), $code, $retryable);
    }

    #[DataProvider('toolFailures')]
    public function test_searxng_search_tool_reports_failure(string $case, string $code, bool $retryable): void
    {
        $this->fakeInstance($case);

        $this->assertToolError((new SearxngSearchTool)->handle(new Request(['query' => 'hello'])), $code, $retryable);
    }

    public static function toolFailures(): array
    {
        return [
            'down' => ['down', 'UNAVAILABLE', true],
            '500' => ['500', 'UNAVAILABLE', true],
            '403' => ['403', 'FAILED_PRECONDITION', false],
            'non-JSON' => ['html', 'FAILED_PRECONDITION', false],
        ];
    }

    private function assertToolError(Response $response, string $code, bool $retryable): void
    {
        $content = (string) $response->content();

        $this->assertTrue($response->isError(), $content);
        $error = json_decode($content, true)['error'];
        $this->assertSame($code, $error['code']);
        $this->assertSame($retryable, $error['retryable']);
        $this->assertStringNotContainsString('10.0.0.5', $content);
    }

    public function test_web_search_tool_keeps_empty_result_as_success(): void
    {
        $this->fakeInstance('empty');

        $response = (new WebSearchTool)->handle(new Request(['query' => 'hello']));
        $data = json_decode((string) $response->content(), true);

        $this->assertFalse($response->isError());
        $this->assertSame([], $data['results']);
        $this->assertSame(0, $data['count']);
    }

    public function test_searxng_search_tool_keeps_empty_result_as_success(): void
    {
        $this->fakeInstance('empty');

        $response = (new SearxngSearchTool)->handle(new Request(['query' => 'hello']));
        $data = json_decode((string) $response->content(), true);

        $this->assertFalse($response->isError());
        $this->assertSame('No results found.', $data['message']);
    }

    #[DataProvider('pollFailures')]
    public function test_poll_still_returns_empty_on_failure(string $case): void
    {
        $this->fakeInstance($case);

        $signals = app(SearxngConnector::class)->poll([
            '_team_id' => Team::factory()->create()->id,
            'url' => self::URL,
            'query' => 'fleet agents',
        ]);

        $this->assertSame([], $signals);
    }

    public static function pollFailures(): array
    {
        return [['down'], ['500']];
    }
}
