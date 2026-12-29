<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentRuntimeState;
use App\Domain\Crew\Actions\CreateCrewAction;
use App\Domain\Crew\Actions\CreateCrewFromTemplateAction;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Exceptions\CrewTemplateLimitException;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CreateCrewFromTemplateActionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        // The limit gate is optional; results must not depend on the edition running the tests.
        unset($this->app['plan.structural_gate']);

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

        // Creating an agent queues an unrelated job.
        Bus::fake();
    }

    /** @return array<string, array{string}> */
    public static function slugs(): array
    {
        return [
            'research report' => ['research-report'],
            'content with review' => ['content-with-review'],
            'code review' => ['code-review'],
        ];
    }

    #[DataProvider('slugs')]
    public function test_creates_a_ready_crew(string $slug): void
    {
        $template = collect(config('crew-templates'))->firstWhere('slug', $slug);
        $resolved = app(ProviderResolver::class)->resolve(team: $this->team);

        $crew = $this->create($slug)->fresh();
        $this->assertNotNull($crew);

        $agents = Agent::withoutGlobalScopes()->get();
        $this->assertCount(2 + count($template['workers']), $agents);

        foreach ($agents as $agent) {
            $this->assertSame($this->team->id, $agent->team_id);
            $this->assertSame(AgentStatus::Active, $agent->status);
            $this->assertSame($resolved['provider'], $agent->provider);
            $this->assertSame($resolved['model'], $agent->model);
        }

        $this->assertSame($this->team->id, $crew->team_id);
        $this->assertSame($this->user->id, $crew->user_id);
        $this->assertSame($template['name'], $crew->name);
        $this->assertSame(CrewStatus::Active, $crew->status);
        $this->assertEquals(CrewProcessType::from($template['process_type']), $crew->process_type);
        $this->assertSame((float) $template['quality_threshold'], $crew->quality_threshold);
        $this->assertSame($template['max_task_iterations'], $crew->max_task_iterations);
        $this->assertNotSame($crew->coordinator_agent_id, $crew->qa_agent_id);
        $this->assertSame($template['coordinator']['name'], $agents->firstWhere('id', $crew->coordinator_agent_id)?->name);
        $this->assertSame($template['qa']['name'], $agents->firstWhere('id', $crew->qa_agent_id)?->name);

        $workerNames = CrewMember::where('crew_id', $crew->id)->orderBy('sort_order')->get()
            ->map(fn (CrewMember $member) => $agents->firstWhere('id', $member->agent_id)?->name)
            ->all();
        $this->assertSame(array_column($template['workers'], 'name'), $workerNames);
    }

    public function test_using_a_template_twice_gives_distinct_agent_slugs(): void
    {
        $this->create('research-report');
        $this->create('research-report');

        $slugs = Agent::withoutGlobalScopes()->pluck('slug');
        $this->assertCount(8, $slugs);
        $this->assertCount(8, $slugs->unique());
        $this->assertSame(2, Crew::withoutGlobalScopes()->count());
    }

    public function test_unknown_slug_writes_nothing(): void
    {
        try {
            $this->create('no-such-template');
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            $this->assertNothingWritten();
        }
    }

    public function test_limit_gate_receives_team_metric_and_count(): void
    {
        $calls = [];
        $this->app->bind('plan.structural_gate', function () use (&$calls) {
            return function (string $teamId, string $metric, int $adding) use (&$calls): ?string {
                $calls[] = [$teamId, $metric, $adding];

                return null;
            };
        });

        $this->create('code-review');

        $this->assertSame([[$this->team->id, 'agents', 4], [$this->team->id, 'crews', 1]], $calls);
        $this->assertSame(1, Crew::withoutGlobalScopes()->count());
    }

    /** @return array<string, array{string}> */
    public static function metrics(): array
    {
        return ['agents' => ['agents'], 'crews' => ['crews']];
    }

    #[DataProvider('metrics')]
    public function test_limit_refusal_writes_nothing(string $refused): void
    {
        $this->app->bind('plan.structural_gate', fn () => fn (string $teamId, string $metric, int $adding): ?string => $metric === $refused
            ? "Limit of {$metric} reached."
            : null);

        try {
            $this->create('research-report');
            $this->fail('Expected CrewTemplateLimitException.');
        } catch (CrewTemplateLimitException $e) {
            $this->assertSame("Limit of {$refused} reached.", $e->getMessage());
            $this->assertNothingWritten();
        }
    }

    public function test_agents_are_rolled_back_when_the_crew_cannot_be_created(): void
    {
        $this->mock(CreateCrewAction::class)
            ->shouldReceive('execute')
            ->once()
            ->andThrow(new RuntimeException('boom'));

        try {
            $this->create('research-report');
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
            $this->assertNothingWritten();
        }
    }

    private function create(string $slug): Crew
    {
        return app(CreateCrewFromTemplateAction::class)->execute($slug, $this->team, $this->user->id);
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame(0, Agent::withoutGlobalScopes()->count());
        $this->assertSame(0, AgentRuntimeState::withoutGlobalScopes()->count());
        $this->assertSame(0, Crew::withoutGlobalScopes()->count());
    }
}
