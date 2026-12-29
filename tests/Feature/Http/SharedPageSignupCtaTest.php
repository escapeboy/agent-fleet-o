<?php

namespace Tests\Feature\Http;

use App\Domain\Experiment\Models\Experiment;
use App\Domain\Release\Models\Release;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Tests\TestCase;

/**
 * Covers the sign-up button on the public shared experiment and shared
 * release pages.
 */
class SharedPageSignupCtaTest extends TestCase
{
    use RefreshDatabase;

    private const BUTTON = 'Create your own, start free';

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_guest_sees_signup_cta_on_shared_experiment(): void
    {
        $this->assertSignupCta($this->experimentUrl(), 'shared_experiment');
    }

    public function test_guest_sees_signup_cta_on_shared_release(): void
    {
        $this->assertSignupCta($this->releaseUrl(), 'shared_release');
    }

    public function test_release_powered_by_links_to_home(): void
    {
        $url = $this->releaseUrl();
        $pattern = '#Powered by\s*<a href="'.preg_quote(e(route('home')), '#').'"[^>]*>\s*'
            .preg_quote(e(config('app.name')), '#').'\s*</a>#';

        $guest = $this->get($url)->assertOk();
        $this->assertMatchesRegularExpression($pattern, (string) $guest->getContent());

        $signedIn = $this->actingAs($this->user)->get($url)->assertOk();
        $this->assertMatchesRegularExpression($pattern, (string) $signedIn->getContent());
    }

    public function test_signed_in_viewer_does_not_see_signup_cta(): void
    {
        $this->actingAs($this->user);

        foreach ([$this->experimentUrl(), $this->releaseUrl()] as $url) {
            $response = $this->get($url);

            $response->assertOk();
            $response->assertDontSee(self::BUTTON);
            $response->assertDontSee('data-cta-location', false);
        }
    }

    public function test_pages_render_without_register_route(): void
    {
        $urls = [$this->experimentUrl(), $this->releaseUrl()];

        $this->removeRoute('register');

        foreach ($urls as $url) {
            $response = $this->get($url);

            $response->assertOk();
            $response->assertDontSee(self::BUTTON);
            $response->assertDontSee('data-cta-location', false);
        }
    }

    private function assertSignupCta(string $url, string $source): void
    {
        $href = e(route('register', [
            'utm_source' => $source,
            'utm_medium' => 'share',
            'utm_campaign' => 'public_share',
        ]));

        $response = $this->get($url);

        $response->assertOk();
        $response->assertSee(self::BUTTON);
        $response->assertSee('data-cta-location="'.$source.'"', false);
        $response->assertSee('href="'.$href.'"', false);
        $response->assertSee('data-analytics-event="cta_click"', false);
        $response->assertSee('data-analytics-label="'.$source.'"', false);
    }

    private function experimentUrl(): string
    {
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
        ]);

        return route('experiments.share', $experiment->generateShareToken());
    }

    private function releaseUrl(): string
    {
        $release = Release::factory()
            ->for($this->team)
            ->published()
            ->create(['user_id' => $this->user->id]);

        return route('releases.share', $release->share_token);
    }

    private function removeRoute(string $name): void
    {
        /** @var Router $router */
        $router = app('router');
        /** @var UrlGenerator $url */
        $url = app('url');

        $collection = new RouteCollection;
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if ($route->getName() !== $name) {
                $collection->add($route);
            }
        }

        $router->setRoutes($collection);
        $url->setRoutes($collection);

        $this->assertFalse($router->has($name));
    }
}
