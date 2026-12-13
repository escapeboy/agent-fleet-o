<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Tests\TestCase;

/**
 * Wrong bearer tokens on the MCP HTTP endpoint are limited per IP.
 */
class McpFailedTokenThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->app->make('cache');
        foreach (array_keys(config('cache.stores')) as $storeName) {
            try {
                $manager->store($storeName)->flush();
            } catch (\Throwable) {
                // Some stores may not be wired up in tests.
            }
        }

        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithRedis::class]);

        // The passport guard needs a key pair to reject a token; keep it in config, not on disk.
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);
    }

    public function test_wrong_tokens_on_mcp_are_locked_out_after_the_limit(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->app['auth']->forgetGuards();
            $this->withToken('wrong-mcp-token-'.$i)->postJson('/mcp', self::LIST)->assertStatus(401);
        }

        $this->app['auth']->forgetGuards();
        $response = $this->withToken('wrong-mcp-token-final')->postJson('/mcp', self::LIST);

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
    }
}
