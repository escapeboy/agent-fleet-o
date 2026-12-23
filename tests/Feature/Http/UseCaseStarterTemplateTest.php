<?php

namespace Tests\Feature\Http;

use Tests\TestCase;

/**
 * Sign-up links on the use-case pages carry the matching agent template.
 */
class UseCaseStarterTemplateTest extends TestCase
{
    // No RefreshDatabase — every page under test is a pure render.

    private const MAPPED = [
        'content-marketing' => 'content-creator',
        'customer-support' => 'support-triage-agent',
        'website-support-chatbot' => 'support-reply-drafter',
        'sales-automation' => 'lead-qualifier',
        'data-research' => 'research-analyst',
        'software-development' => 'full-stack-developer',
        'finance-reporting' => 'invoice-reviewer',
    ];

    private const UNMAPPED = ['compliance-monitoring', 'hr-recruiting'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_config_maps_use_cases_to_existing_templates(): void
    {
        $mapped = array_filter(array_map(
            fn (array $uc): ?string => $uc['agent_template'] ?? null,
            config('use_cases'),
        ));

        $this->assertEqualsCanonicalizing(self::MAPPED, $mapped);

        foreach ($mapped as $template) {
            $this->assertNotNull($this->template($template), "Unknown agent template: {$template}");
        }
    }

    public function test_mapped_pages_carry_the_template_to_sign_up(): void
    {
        foreach (self::MAPPED as $slug => $template) {
            $html = $this->html($slug);
            $href = 'href="'.route('register', ['template' => $template]).'"';
            $label = 'data-analytics-label="use_case_'.str_replace('-', '_', $slug).'"';

            // Hero button and closing call to action.
            $links = $this->linksWith($html, $href);
            $this->assertCount(2, $links, $slug);

            foreach ($links as $link) {
                $this->assertStringContainsString('data-analytics-event="cta_click"', $link, $slug);
                $this->assertStringContainsString($label, $link, $slug);
            }

            $this->assertStringContainsString('href="'.route('templates.show', $template).'"', $html, $slug);
            $this->assertStringContainsString('Starter agent for this use case:', $html, $slug);
            $this->assertStringContainsString($this->template($template)['name'], $html, $slug);
        }
    }

    public function test_unmapped_pages_keep_the_plain_register_link(): void
    {
        foreach (self::UNMAPPED as $slug) {
            $html = $this->html($slug);
            $label = 'data-analytics-label="use_case_'.str_replace('-', '_', $slug).'"';

            $this->assertStringNotContainsString('register?template=', $html, $slug);
            $this->assertStringNotContainsString('Starter agent for this use case:', $html, $slug);
            $this->assertCount(2, $this->linksWith($html, $label), $slug);

            foreach ($this->linksWith($html, $label) as $link) {
                $this->assertStringContainsString('href="'.route('register').'"', $link, $slug);
            }
        }
    }

    public function test_unknown_template_slug_falls_back_to_plain_register_link(): void
    {
        config(['use_cases.content-marketing.agent_template' => 'does-not-exist']);

        $html = $this->html('content-marketing');

        $this->assertStringNotContainsString('register?template=', $html);
        $this->assertStringNotContainsString('Starter agent for this use case:', $html);
    }

    private function html(string $slug): string
    {
        return (string) $this->get('/use-cases/'.$slug)->assertOk()->getContent();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function template(string $slug): ?array
    {
        return collect(config('agent-templates'))->firstWhere('slug', $slug);
    }

    /**
     * @return list<string> opening anchor tags containing the needle
     */
    private function linksWith(string $html, string $needle): array
    {
        preg_match_all('#<a\s[^>]*>#', $html, $matches);

        return array_values(array_filter($matches[0], fn (string $tag): bool => str_contains($tag, $needle)));
    }
}
