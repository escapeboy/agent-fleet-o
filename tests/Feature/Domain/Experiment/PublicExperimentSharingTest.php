<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\Experiment\Enums\StageStatus;
use App\Domain\Experiment\Enums\StageType;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\ExperimentStage;
use App\Domain\Shared\Models\Team;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicExperimentSharingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        // Disable Vite manifest in tests (views use @vite directive)
        $this->withoutVite();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Test Team',
            'slug' => 'test-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
    }

    private function makeExperiment(array $attributes = []): Experiment
    {
        return Experiment::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
        ], $attributes));
    }

    public function test_share_token_generation_creates_unique_token(): void
    {
        $experiment1 = $this->makeExperiment();
        $experiment2 = $this->makeExperiment();

        $token1 = $experiment1->generateShareToken();
        $token2 = $experiment2->generateShareToken();

        $this->assertNotEmpty($token1);
        $this->assertNotEmpty($token2);
        $this->assertNotEquals($token1, $token2);

        $experiment1->refresh();
        $this->assertEquals($token1, $experiment1->share_token);
        $this->assertTrue($experiment1->share_enabled);
    }

    public function test_public_experiment_page_returns_200_for_valid_token(): void
    {
        $experiment = $this->makeExperiment(['title' => 'My Public Experiment']);
        $experiment->generateShareToken();

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertStatus(200);
        $response->assertSee('My Public Experiment');
    }

    public function test_public_experiment_page_returns_404_for_invalid_token(): void
    {
        $response = $this->get('/share/invalid-nonexistent-token');

        $response->assertStatus(404);
    }

    public function test_public_experiment_page_returns_404_when_sharing_disabled(): void
    {
        $experiment = $this->makeExperiment();
        $experiment->generateShareToken();
        $experiment->update(['share_enabled' => false]);

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertStatus(404);
    }

    public function test_public_experiment_page_returns_404_when_share_expired(): void
    {
        $experiment = $this->makeExperiment();
        $experiment->generateShareToken();
        $experiment->update([
            'share_config' => array_merge($experiment->share_config ?? [], [
                'expires_at' => now()->subHour()->toIso8601String(),
            ]),
        ]);

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertStatus(404);
    }

    public function test_sensitive_fields_are_hidden_in_public_view(): void
    {
        $experiment = $this->makeExperiment([
            'constraints' => ['max_cost' => 100],
            'success_criteria' => ['metric' => 'conversion'],
        ]);
        $experiment->generateShareToken();

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertStatus(200);
        // Internal JSONB config fields should not be rendered in the view
        // (setHidden is applied in the controller)
        $response->assertDontSee('orchestration_config');
        // JSON key for internal fields must not appear in raw form
        $response->assertDontSee('"success_criteria"');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function sharedExperiment(array $config = []): Experiment
    {
        $experiment = $this->makeExperiment();
        $experiment->generateShareToken();
        $experiment->update(['share_config' => array_merge($experiment->share_config ?? [], $config)]);

        return $experiment;
    }

    /**
     * @param  list<string>  $versions
     * @param  array<string, mixed>  $metadata
     */
    private function makeArtifact(Experiment $experiment, string $type, string $name, array $versions, array $metadata = []): void
    {
        $artifact = Artifact::create([
            'team_id' => $experiment->team_id,
            'experiment_id' => $experiment->id,
            'type' => $type,
            'name' => $name,
            'current_version' => count($versions),
            'metadata' => $metadata,
        ]);

        foreach ($versions as $index => $content) {
            ArtifactVersion::create([
                'team_id' => $experiment->team_id,
                'artifact_id' => $artifact->id,
                'version' => $index + 1,
                'content' => $content,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function makeStage(Experiment $experiment, StageType $type, array $output): void
    {
        ExperimentStage::factory()->create([
            'team_id' => $experiment->team_id,
            'experiment_id' => $experiment->id,
            'stage' => $type,
            'status' => StageStatus::Completed,
            'output_snapshot' => $output,
        ]);
    }

    public function test_share_page_is_noindex(): void
    {
        $experiment = $this->sharedExperiment();

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertOk();
        $response->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_deliverables_and_stage_results_appear_when_opted_in(): void
    {
        $experiment = $this->sharedExperiment(['show_deliverables' => true]);
        $this->makeArtifact($experiment, 'report', 'Market Report', ['outdated draft text', '# Final heading']);
        $this->makeArtifact($experiment, 'landing_page', 'Landing Page', ['<h1>Hello "there"</h1>']);
        $this->makeArtifact($experiment, 'config', 'Settings File', ['{"mode":"<fast>"}']);
        $this->makeArtifact($experiment, 'image', 'Logo Image', ['data:image/png;base64,iVBORw0KGgo=']);
        $this->makeArtifact($experiment, 'image', 'Remote Image', ['https://example.com/tracker.png']);
        $this->makeArtifact($experiment, 'landing_page', 'Huge Page', [str_repeat('a', 200 * 1024 + 1)]);
        $this->makeStage($experiment, StageType::Planning, ['plan_summary' => 'The plan in brief', 'error' => 'internal failure text']);
        $this->makeStage($experiment, StageType::Evaluating, [
            'reasoning' => 'Evaluation reasoning text',
            'key_findings' => ['First finding'],
            'recommendations' => ['First recommendation'],
            '_debug' => 'underscore value',
        ]);
        $this->makeStage($experiment, StageType::Scoring, ['reasoning' => 'internal triage text']);

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertOk()
            ->assertSee('Deliverables')
            ->assertSee('Market Report')
            ->assertSee('<h1>Final heading</h1>', false)
            ->assertDontSee('outdated draft text')
            ->assertSee('sandbox=""', false)
            ->assertSee('srcdoc="&lt;h1&gt;Hello &quot;there&quot;&lt;/h1&gt;"', false)
            ->assertSee('{"mode":"<fast>"}')
            ->assertSee('src="data:image/png;base64,iVBORw0KGgo="', false)
            ->assertSee('Remote Image')
            ->assertDontSee('tracker.png')
            ->assertSee('too large to preview')
            ->assertSee('The plan in brief')
            ->assertSee('Evaluation reasoning text')
            ->assertSee('First finding')
            ->assertSee('First recommendation')
            ->assertDontSee('internal failure text')
            ->assertDontSee('underscore value')
            ->assertDontSee('internal triage text');
    }

    public function test_website_deliverable_shows_only_the_public_url(): void
    {
        $experiment = $this->sharedExperiment(['show_deliverables' => true]);
        $this->makeArtifact($experiment, 'website', 'Built Site', ['Admin: https://example.com/admin/site'], [
            'website_id' => 'site-1',
            'public_url' => 'https://example.com/public-site',
            'admin_url' => 'https://example.com/admin/site',
        ]);
        $this->makeArtifact($experiment, 'website', 'Odd Site', ['hidden body'], [
            'website_id' => 'site-2',
            'public_url' => 'javascript:alert(1)',
        ]);

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertOk()
            ->assertSee('href="https://example.com/public-site"', false)
            ->assertSee('Odd Site')
            ->assertDontSee('/admin/site')
            ->assertDontSee('javascript:alert')
            ->assertDontSee('hidden body');
    }

    public function test_nothing_new_is_shown_without_the_option(): void
    {
        $experiment = $this->sharedExperiment();
        $config = $experiment->share_config;
        unset($config['show_deliverables']);
        $experiment->update(['share_config' => $config]);
        $this->makeArtifact($experiment, 'report', 'Private Report', ['private body']);
        $this->makeStage($experiment, StageType::Planning, ['plan_summary' => 'Private plan', 'summary' => 'Visible summary']);

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertOk()
            ->assertSee('Visible summary')
            ->assertDontSee('Private Report')
            ->assertDontSee('private body')
            ->assertDontSee('Private plan');
    }

    public function test_internal_artifact_types_never_appear(): void
    {
        $experiment = $this->sharedExperiment(['show_deliverables' => true]);
        $this->makeArtifact($experiment, 'context_handoff', 'Handoff Item', ['handoff body']);
        $this->makeArtifact($experiment, 'Prompt_Snapshot', 'Prompt Item', ['prompt body']);
        $this->makeArtifact($experiment, 'screenshot', 'Screen Item', ['data:image/png;base64,AAAA']);
        $this->makeArtifact($experiment, 'report', 'Allowed Item', ['allowed body']);

        $response = $this->get('/share/'.$experiment->share_token);

        $response->assertOk()
            ->assertSee('Allowed Item')
            ->assertDontSee('Handoff Item')
            ->assertDontSee('Prompt Item')
            ->assertDontSee('Screen Item');
    }

    public function test_signed_in_viewer_of_another_team_sees_the_same_page(): void
    {
        $experiment = $this->sharedExperiment(['show_deliverables' => true]);
        $this->makeArtifact($experiment, 'report', 'Shared Report', ['shared body']);
        $this->makeStage($experiment, StageType::Planning, ['plan_summary' => 'Shared plan']);

        $viewer = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $viewer->id]);
        $viewer->update(['current_team_id' => $otherTeam->id]);

        $response = $this->actingAs($viewer)->get('/share/'.$experiment->share_token);

        $response->assertOk()
            ->assertSee('shared body')
            ->assertSee('Shared plan');
    }
}
