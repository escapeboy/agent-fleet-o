<?php

namespace Tests\Feature\Domain\Signal;

use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Models\Signal;
use App\Domain\Signal\Models\SignalConnectorSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GitLabWebhookConnectorTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private SignalConnectorSetting $setting;

    private string $secret = 'gitlab-secret-abcdef1234567890abcdef1234567890abcdef1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithRedis::class]);

        Queue::fake();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'GitLab Team',
            'slug' => 'gitlab-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        $this->setting = SignalConnectorSetting::create([
            'team_id' => $this->team->id,
            'driver' => 'gitlab',
            'webhook_secret' => $this->secret,
            'is_active' => true,
            'metadata' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendHook(array $payload, string $event, ?string $token = null): TestResponse
    {
        $headers = ['X-Gitlab-Event' => $event];
        if ($token !== null) {
            $headers['X-Gitlab-Token'] = $token;
        }

        return $this->postJson("/api/signals/gitlab/{$this->team->id}", $payload, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    private function issuePayload(string $action = 'open'): array
    {
        return [
            'object_kind' => 'issue',
            'event_type' => 'issue',
            'user' => ['username' => 'alice'],
            'project' => ['id' => 42, 'path_with_namespace' => 'acme/app'],
            'object_attributes' => [
                'id' => 9001,
                'iid' => 7,
                'title' => 'Login page crashes',
                'description' => 'Steps to reproduce...',
                'url' => 'https://gitlab.example.test/acme/app/-/issues/7',
                'state' => 'opened',
                'action' => $action,
            ],
            'labels' => [['title' => 'bug'], ['title' => 'urgent']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pipelinePayload(string $status): array
    {
        return [
            'object_kind' => 'pipeline',
            'user' => ['username' => 'bob'],
            'project' => ['id' => 42, 'path_with_namespace' => 'acme/app'],
            'object_attributes' => [
                'id' => 555,
                'ref' => 'main',
                'sha' => 'abc123def456',
                'status' => $status,
                'url' => 'https://gitlab.example.test/acme/app/-/pipelines/555',
            ],
        ];
    }

    private function latestSignal(): Signal
    {
        $signal = Signal::withoutGlobalScopes()->where('team_id', $this->team->id)->latest('received_at')->first();
        $this->assertNotNull($signal);

        return $signal;
    }

    public function test_valid_token_ingests_issue_signal(): void
    {
        $response = $this->sendHook($this->issuePayload(), 'Issue Hook', $this->secret);

        $response->assertStatus(201);
        $response->assertJsonFragment(['ingested' => 1]);

        $signal = $this->latestSignal();
        $this->assertSame('gitlab', $signal->source_type);
        $this->assertSame($this->team->id, $signal->team_id);
        $this->assertSame('acme/app#7', $signal->source_identifier);
        $this->assertSame('issue.open.42.9001', $signal->source_native_id);
        $this->assertSame('issue', $signal->payload['event']);
        $this->assertSame('open', $signal->payload['action']);
        $this->assertSame('Login page crashes', $signal->payload['title']);
        $this->assertSame('alice', $signal->payload['author']);
        $tags = (array) $signal->tags;
        $this->assertContains('gitlab', $tags);
        $this->assertContains('issue', $tags);
        $this->assertContains('bug', $tags);
    }

    public function test_invalid_token_returns_401(): void
    {
        $response = $this->sendHook($this->issuePayload(), 'Issue Hook', 'wrong-token');

        $response->assertStatus(401);
        $response->assertJsonFragment(['error' => 'Invalid signature']);
        $this->assertSame(0, Signal::withoutGlobalScopes()->count());
    }

    public function test_missing_token_returns_401(): void
    {
        $response = $this->sendHook($this->issuePayload(), 'Issue Hook');

        $response->assertStatus(401);
        $response->assertJsonFragment(['error' => 'Invalid signature']);
        $this->assertSame(0, Signal::withoutGlobalScopes()->count());
    }

    public function test_previous_secret_accepted_during_grace_period(): void
    {
        $oldSecret = 'old-gitlab-secret-abcdef1234567890abcdef1234567890abcdef';

        $this->setting->update([
            'webhook_secret' => 'new-gitlab-secret-abcdef1234567890abcdef1234567890abcdef',
            'previous_webhook_secret' => $oldSecret,
            'secret_rotated_at' => now()->subMinutes(30),
        ]);

        $this->sendHook($this->issuePayload(), 'Issue Hook', $oldSecret)->assertStatus(201);
    }

    public function test_merge_request_merge_is_mapped(): void
    {
        $payload = [
            'object_kind' => 'merge_request',
            'user' => ['username' => 'carol'],
            'project' => ['id' => 42, 'path_with_namespace' => 'acme/app'],
            'object_attributes' => [
                'id' => 3100,
                'iid' => 12,
                'title' => 'Fix login crash',
                'description' => 'Closes #7',
                'url' => 'https://gitlab.example.test/acme/app/-/merge_requests/12',
                'state' => 'merged',
                'action' => 'merge',
                'source_branch' => 'fix/login',
                'target_branch' => 'main',
            ],
        ];

        $this->sendHook($payload, 'Merge Request Hook', $this->secret)->assertStatus(201);

        $signal = $this->latestSignal();
        $this->assertSame('acme/app!12', $signal->source_identifier);
        $this->assertSame('merge_request', $signal->payload['event']);
        $this->assertSame('merged', $signal->payload['action']);
        $this->assertSame(12, $signal->payload['iid']);
        $this->assertSame('fix/login', $signal->payload['source_branch']);
        $this->assertSame('main', $signal->payload['target_branch']);
        $this->assertSame('https://gitlab.example.test/acme/app/-/merge_requests/12', $signal->payload['url']);
        $this->assertContains('merge_request', (array) $signal->tags);
    }

    public function test_note_is_mapped(): void
    {
        $payload = [
            'object_kind' => 'note',
            'user' => ['username' => 'dave'],
            'project' => ['id' => 42, 'path_with_namespace' => 'acme/app'],
            'object_attributes' => [
                'id' => 777,
                'note' => 'Still happening on staging.',
                'noteable_type' => 'Issue',
                'url' => 'https://gitlab.example.test/acme/app/-/issues/7#note_777',
            ],
            'issue' => ['iid' => 7, 'title' => 'Login page crashes'],
        ];

        $this->sendHook($payload, 'Note Hook', $this->secret)->assertStatus(201);

        $signal = $this->latestSignal();
        $this->assertSame('note.777', $signal->source_native_id);
        $this->assertSame('note', $signal->payload['event']);
        $this->assertSame('Issue', $signal->payload['noteable_type']);
        $this->assertSame('Still happening on staging.', $signal->payload['content']);
        $this->assertSame(7, $signal->payload['parent_iid']);
        $this->assertSame('Login page crashes', $signal->payload['parent_title']);
    }

    public function test_note_on_merge_request_uses_merge_request_identifier(): void
    {
        $payload = [
            'object_kind' => 'note',
            'user' => ['username' => 'erin'],
            'project' => ['id' => 42, 'path_with_namespace' => 'acme/app'],
            'object_attributes' => [
                'id' => 778,
                'note' => 'LGTM',
                'noteable_type' => 'MergeRequest',
            ],
            'merge_request' => ['iid' => 12, 'title' => 'Fix login crash'],
        ];

        $this->sendHook($payload, 'Note Hook', $this->secret)->assertStatus(201);

        $signal = $this->latestSignal();
        $this->assertSame('acme/app!12', $signal->source_identifier);
        $this->assertSame(12, $signal->payload['parent_iid']);
    }

    public function test_event_header_is_used_when_object_kind_is_missing(): void
    {
        $payload = $this->issuePayload();
        unset($payload['object_kind']);

        $this->sendHook($payload, 'Confidential Issue Hook', $this->secret)->assertStatus(201);

        $this->assertSame('issue', $this->latestSignal()->payload['event']);
    }

    public function test_unknown_event_without_object_kind_is_ignored(): void
    {
        $payload = $this->issuePayload();
        unset($payload['object_kind']);

        $this->sendHook($payload, 'Push Hook', $this->secret)
            ->assertStatus(200)
            ->assertJsonFragment(['ingested' => 0]);
    }

    public function test_failed_pipeline_is_mapped_and_successful_pipeline_ignored(): void
    {
        $this->sendHook($this->pipelinePayload('failed'), 'Pipeline Hook', $this->secret)->assertStatus(201);

        $signal = $this->latestSignal();
        $this->assertSame('acme/app/pipeline/555', $signal->source_identifier);
        $this->assertSame('pipeline', $signal->payload['event']);
        $this->assertSame('failed', $signal->payload['status']);
        $this->assertSame('main', $signal->payload['ref']);
        $this->assertSame('abc123def456', $signal->payload['sha']);
        $this->assertSame(555, $signal->payload['pipeline_id']);

        $this->sendHook($this->pipelinePayload('success'), 'Pipeline Hook', $this->secret)
            ->assertStatus(200)
            ->assertJsonFragment(['ingested' => 0]);

        $this->assertSame(1, Signal::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
    }

    public function test_issue_update_is_ignored_by_default(): void
    {
        $this->sendHook($this->issuePayload('update'), 'Issue Hook', $this->secret)
            ->assertStatus(200)
            ->assertJsonFragment(['ingested' => 0]);

        $this->assertSame(0, Signal::withoutGlobalScopes()->count());
    }

    public function test_duplicate_delivery_is_deduplicated(): void
    {
        $this->sendHook($this->issuePayload(), 'Issue Hook', $this->secret)->assertStatus(201);
        $this->sendHook($this->issuePayload(), 'Issue Hook', $this->secret);

        $this->assertSame(1, Signal::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
    }
}
