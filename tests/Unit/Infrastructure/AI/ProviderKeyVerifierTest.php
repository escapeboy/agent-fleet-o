<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Infrastructure\AI\Services\ProviderKeyVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProviderKeyVerifierTest extends TestCase
{
    private const KEY = 'test-key-1234567890';

    private function verifier(): ProviderKeyVerifier
    {
        return app(ProviderKeyVerifier::class);
    }

    public function test_401_is_invalid(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'bad'], 401)]);

        $result = $this->verifier()->verify('openai', self::KEY);

        $this->assertSame('invalid', $result['status']);
        $this->assertStringContainsString('OpenAI', $result['message']);
        $this->assertStringNotContainsString(self::KEY, $result['message']);
    }

    public function test_403_is_invalid(): void
    {
        Http::fake(['api.groq.com/*' => Http::response([], 403)]);

        $this->assertSame('invalid', $this->verifier()->verify('groq', self::KEY)['status']);
    }

    public function test_200_is_valid(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['data' => []], 200)]);

        $this->assertSame('valid', $this->verifier()->verify('anthropic', self::KEY)['status']);
    }

    public function test_connection_exception_is_unreachable(): void
    {
        Http::fake(['openrouter.ai/*' => fn () => throw new ConnectionException('timeout')]);

        $this->assertSame('unreachable', $this->verifier()->verify('openrouter', self::KEY)['status']);
    }

    public function test_503_is_unreachable(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 503)]);

        $this->assertSame('unreachable', $this->verifier()->verify('openai', self::KEY)['status']);
    }

    public function test_google_400_api_key_invalid_is_invalid(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]],
        ], 400)]);

        $this->assertSame('invalid', $this->verifier()->verify('google', self::KEY)['status']);
    }

    public function test_unknown_provider_is_unreachable_without_request(): void
    {
        Http::fake();

        $this->assertSame('unreachable', $this->verifier()->verify('nope', self::KEY)['status']);
        Http::assertNothingSent();
    }

    public function test_requests_use_expected_urls_and_auth_headers(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        foreach (['openai', 'groq', 'anthropic', 'google', 'openrouter'] as $provider) {
            $this->verifier()->verify($provider, self::KEY);
        }

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/models'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.groq.com/openai/v1/models'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.anthropic.com/v1/models'
            && $r->hasHeader('x-api-key', self::KEY)
            && $r->hasHeader('anthropic-version', '2023-06-01'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models'
            && $r->hasHeader('x-goog-api-key', self::KEY));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://openrouter.ai/api/v1/key'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), self::KEY));
    }
}
