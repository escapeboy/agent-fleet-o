<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Domain\Budget\Services\CostCalculator;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\Exceptions\ProviderKeyRejectedException;
use App\Infrastructure\AI\Gateways\PrismAiGateway;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PrismAiGatewayKeyPoolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Notification::fake();

        $owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Key Pool Team',
            'slug' => 'key-pool-team',
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($owner, ['role' => 'owner']);

        config(['services.platform_api_keys.openai' => 'platform-test-key']);
    }

    private function credential(array $credentials): TeamProviderCredential
    {
        return TeamProviderCredential::create([
            'team_id' => $this->team->id,
            'provider' => 'openai',
            'name' => 'OpenAI',
            'credentials' => $credentials,
            'is_active' => true,
        ]);
    }

    private function request(): AiRequestDTO
    {
        return new AiRequestDTO(
            provider: 'openai',
            model: 'gpt-4o-mini',
            systemPrompt: 'sys',
            userPrompt: 'user',
            maxTokens: 256,
            teamId: $this->team->id,
        );
    }

    /** Fake: only $goodKey is accepted; other keys get $failStatus. */
    private function fakeOnlyAccepting(string $goodKey, int $failStatus): void
    {
        $this->fakeByKey([$goodKey => 200], $failStatus);
    }

    /**
     * Fake: status per key (matched on the Authorization header), $default otherwise.
     *
     * @param  array<string, int>  $statusByKey
     */
    private function fakeByKey(array $statusByKey, int $default, bool $stream = false): void
    {
        Http::fake(function (Request $req) use ($statusByKey, $default, $stream) {
            $status = $default;
            foreach ($statusByKey as $key => $keyStatus) {
                if (str_ends_with($req->header('Authorization')[0] ?? '', ' '.$key)) {
                    $status = $keyStatus;
                }
            }

            if ($status === 200 && $stream) {
                return Http::response($this->sse(), 200, ['Content-Type' => 'text/event-stream']);
            }

            if ($status === 200) {
                return Http::response([
                    'id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-4o-mini', 'status' => 'completed',
                    'output' => [[
                        'type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant',
                        'content' => [['type' => 'output_text', 'text' => 'hello', 'annotations' => []]],
                    ]],
                    'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
                ], 200);
            }

            return Http::response(['error' => ['message' => 'nope', 'type' => 'x']], $status);
        });
    }

    private function sse(): string
    {
        $events = [
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'gpt-4o-mini', 'status' => 'in_progress']],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'hello'],
            ['type' => 'response.output_text.done', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'text' => 'hello'],
            ['type' => 'response.completed', 'response' => [
                'id' => 'resp_1', 'model' => 'gpt-4o-mini', 'status' => 'completed',
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
            ]],
        ];

        $sse = '';
        foreach ($events as $data) {
            $sse .= "event: {$data['type']}\ndata: ".json_encode($data)."\n\n";
        }

        return $sse."data: [DONE]\n\n";
    }

    private function completeAndCatch(): \Throwable
    {
        try {
            $this->gateway()->complete($this->request());
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('Expected the gateway call to throw.');
    }

    public function test_429_on_promoted_key_does_not_mark_credential_rejected(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-backup']]);
        $this->fakeByKey(['sk-primary' => 401, 'sk-backup' => 429], 500);

        $e = $this->completeAndCatch();

        $this->assertNotInstanceOf(ProviderKeyRejectedException::class, $e);
        $credential->refresh();
        $this->assertSame('sk-backup', $credential->credentialData()['api_key']);
        $this->assertNull($credential->rejected_at);
        Notification::assertNothingSent();
    }

    public function test_401_on_backup_after_429_removes_backup_and_keeps_main_key_usable(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-backup']]);
        $this->fakeByKey(['sk-primary' => 429, 'sk-backup' => 401], 500);

        $e = $this->completeAndCatch();

        $this->assertNotInstanceOf(ProviderKeyRejectedException::class, $e);
        $credential->refresh();
        $this->assertSame(['sk-primary'], $credential->apiKeyPool());
        $this->assertNull($credential->rejected_at);
        Notification::assertNothingSent();
    }

    public function test_401_on_backup_moves_on_to_next_backup(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-bad', 'sk-good']]);
        $this->fakeByKey(['sk-primary' => 429, 'sk-bad' => 401, 'sk-good' => 200], 500);

        $response = $this->gateway()->complete($this->request());

        $this->assertSame('hello', $response->content);
        $this->assertSame(['sk-primary', 'sk-good'], $credential->fresh()->apiKeyPool());
    }

    public function test_401_after_another_worker_rotated_keeps_its_backups(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-b1', 'sk-b2']]);
        $credentialId = $credential->id;

        // While this call sends sk-primary, another worker already promoted sk-b1.
        Http::fake(function (Request $req) use ($credentialId) {
            if (str_ends_with($req->header('Authorization')[0] ?? '', ' sk-primary')) {
                $row = TeamProviderCredential::findOrFail($credentialId);
                if ($row->apiKeyPool()[0] === 'sk-primary') {
                    $row->setAttribute('credentials', ['api_key' => 'sk-b1', 'backup_api_keys' => ['sk-b2']]);
                    $row->save();
                }

                return Http::response(['error' => ['message' => 'nope', 'type' => 'x']], 401);
            }

            return Http::response([
                'id' => 'resp_1', 'object' => 'response', 'model' => 'gpt-4o-mini', 'status' => 'completed',
                'output' => [[
                    'type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => 'hello', 'annotations' => []]],
                ]],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2],
            ], 200);
        });

        $response = $this->gateway()->complete($this->request());

        $this->assertSame('hello', $response->content);
        $this->assertSame(['sk-b1', 'sk-b2'], $credential->fresh()->apiKeyPool());
        $this->assertNull($credential->fresh()->rejected_at);
    }

    public function test_stream_401_promotes_backup_and_retries(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-backup']]);
        $this->fakeByKey(['sk-backup' => 200], 401, stream: true);

        $response = $this->gateway()->stream($this->request());

        $this->assertSame('hello', $response->content);
        $this->assertSame(['sk-backup'], $credential->fresh()->apiKeyPool());
    }

    private function gateway(): PrismAiGateway
    {
        return new PrismAiGateway(new CostCalculator);
    }

    public function test_401_promotes_backup_to_main_key_and_retries(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-backup']]);
        $this->fakeOnlyAccepting('sk-backup', 401);

        $response = $this->gateway()->complete($this->request());

        $this->assertSame('hello', $response->content);
        $credential->refresh();
        $this->assertSame('sk-backup', $credential->credentialData()['api_key']);
        $this->assertSame([], $credential->credentialData()['backup_api_keys'] ?? []);
        $this->assertNull($credential->rejected_at);
    }

    public function test_429_retries_with_backup_without_saving(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-backup']]);
        $this->fakeOnlyAccepting('sk-backup', 429);

        $response = $this->gateway()->complete($this->request());

        $this->assertSame('hello', $response->content);
        $credential->refresh();
        $this->assertSame('sk-primary', $credential->credentialData()['api_key']);
        $this->assertSame(['sk-backup'], $credential->credentialData()['backup_api_keys']);
    }

    public function test_401_without_backup_still_marks_key_rejected(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary']);
        $this->fakeOnlyAccepting('sk-none', 401);

        try {
            $this->gateway()->complete($this->request());
            $this->fail('Expected exception');
        } catch (ProviderKeyRejectedException) {
            // expected
        }

        $this->assertNotNull($credential->fresh()->rejected_at);
    }

    public function test_429_on_all_keys_rethrows_without_changes(): void
    {
        $credential = $this->credential(['api_key' => 'sk-primary', 'backup_api_keys' => ['sk-backup']]);
        $this->fakeOnlyAccepting('sk-none', 429);

        try {
            $this->gateway()->complete($this->request());
            $this->fail('Expected exception');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(ProviderKeyRejectedException::class, $e);
        }

        $credential->refresh();
        $this->assertSame('sk-primary', $credential->credentialData()['api_key']);
        $this->assertNull($credential->rejected_at);
    }
}
