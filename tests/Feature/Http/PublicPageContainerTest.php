<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Public pages share the menu's container (x-page-container), so their content lines up with the logo.
 */
class PublicPageContainerTest extends TestCase
{
    // RefreshDatabase because the marketplace and leaderboard pages query listings.
    use RefreshDatabase;

    /** Views that must not define their own outer container. */
    private const VIEWS = [
        'compare/index',
        'compare/show',
        'components/landing/cta',
        'components/landing/footer',
        'components/landing/nav',
        'components/layouts/docs',
        'legal/cookies',
        'legal/privacy',
        'legal/terms',
        'marketplace/category',
        'marketplace/index',
        'marketplace/show',
        'mcp-tools/index',
        'skills/quality-leaderboard',
        'templates/index',
        'templates/show',
        'use-cases/human-approval-and-budgets',
        'use-cases/index',
        'use-cases/show',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_docs_page_uses_the_container_with_a_left_aligned_reading_column(): void
    {
        $html = (string) $this->get('/docs/introduction')->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<div\s[^>]*data-page-container[^>]*x-data="\{ mobileNav: false \}".*?<aside.*?<main class="min-w-0 flex-1[^"]*">\s*<div class="max-w-3xl">/s',
            $html,
        );
        $this->assertStringNotContainsString('mx-auto max-w-3xl', $html);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pages(): array
    {
        $paths = [
            '/privacy',
            '/terms',
            '/cookies',
            '/compare',
            '/compare/langgraph',
            '/use-cases',
            '/use-cases/{use_case}',
            '/use-cases/human-approval-and-budgets-for-ai-agents',
            '/templates',
            '/templates/{template}',
            '/mcp-tools',
            '/marketplace',
            '/skills/quality',
        ];

        return array_combine($paths, array_map(static fn (string $path): array => [$path], $paths));
    }

    #[DataProvider('pages')]
    public function test_page_content_is_inside_the_container(string $path): void
    {
        $path = strtr($path, [
            '{use_case}' => (string) array_key_first(config('use_cases')),
            '{template}' => (string) collect(config('agent-templates'))->value('slug'),
        ]);

        $html = (string) $this->get($path)->assertOk()->getContent();

        // The menu and footer use the container too, so look at the page's own content only.
        $content = (string) preg_replace(
            ['/<nav[^>]*aria-label="Main navigation".*?<\/nav>/s', '/<footer.*?<\/footer>/s'],
            '',
            $html,
        );

        $this->assertStringContainsString('data-page-container', $content);
    }

    public function test_no_view_keeps_its_own_outer_container(): void
    {
        foreach (self::VIEWS as $view) {
            $source = (string) file_get_contents(resource_path("views/{$view}.blade.php"));

            preg_match_all('/(?<![:\w-])class="([^"]*)"/', $source, $matches);

            foreach ($matches[1] as $classes) {
                $tokens = preg_split('/\s+/', trim($classes)) ?: [];

                $isOuterContainer = in_array('mx-auto', $tokens, true)
                    && preg_grep('/^(?:[a-z0-9]+:)*max-w-[34567]xl$/', $tokens) !== []
                    && preg_grep('/^(?:[a-z0-9]+:)*px-/', $tokens) !== [];

                $this->assertFalse($isOuterContainer, "{$view} has its own container: {$classes}");
            }
        }
    }
}
