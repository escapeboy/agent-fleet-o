<?php

namespace Tests\Feature\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Covers the public /compare SEO pages: routing, head tags, JSON-LD,
 * comparison table, CTAs, body length, sitemap and internal links.
 */
class ComparePagesTest extends TestCase
{
    // No RefreshDatabase — every page under test is a pure render.

    private const SLUGS = ['langgraph', 'crewai', 'n8n', 'dify', 'flowise', 'microsoft-agent-365', 'openhands', 'flightdeck', 'mission-control', 'crewform', 'opengeni', 'paperclip', 'ai-maestro', 'hivelock', 'ai-agent-control-planes'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function slugProvider(): array
    {
        return [
            'langgraph' => ['langgraph'],
            'crewai' => ['crewai'],
            'n8n' => ['n8n'],
            'dify' => ['dify'],
            'flowise' => ['flowise'],
            'microsoft-agent-365' => ['microsoft-agent-365'],
            'openhands' => ['openhands'],
            'flightdeck' => ['flightdeck'],
            'mission-control' => ['mission-control'],
            'crewform' => ['crewform'],
            'opengeni' => ['opengeni'],
            'paperclip' => ['paperclip'],
            'ai-maestro' => ['ai-maestro'],
            'hivelock' => ['hivelock'],
            'ai-agent-control-planes' => ['ai-agent-control-planes'],
        ];
    }

    public function test_control_planes_page_has_one_column_per_tool(): void
    {
        $html = $this->get('/compare/ai-agent-control-planes')->assertOk()->getContent();

        preg_match_all('#<th scope="col"[^>]*>(.*?)</th>#s', $html, $headers);
        $names = array_map(static fn (string $h): string => trim(strip_tags($h)), $headers[1]);
        $this->assertSame(['Feature', 'FleetQ', 'Paperclip', 'Boomi', 'Speakeasy'], $names);

        $tools = ['Paperclip', 'Boomi', 'Speakeasy'];
        $this->assertSame($tools, config('comparisons.ai-agent-control-planes.tools'));

        $table = config('comparisons.ai-agent-control-planes.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame(array_fill_keys($tools, 'See their docs'), $row['tools']);
        }

        preg_match_all('#<tr>\s*<th scope="row"[^>]*>.*?</th>(.*?)</tr>#s', $html, $rows);
        $this->assertCount(8, $rows[1]);
        foreach ($rows[1] as $cells) {
            preg_match_all('#<td[^>]*>(.*?)</td>#s', $cells, $tds);
            $this->assertCount(4, $tds[1]);
            foreach (array_slice($tds[1], 1) as $cell) {
                $this->assertSame('See their docs', trim($cell));
            }
        }
    }

    public function test_control_planes_page_states_no_competitor_prices(): void
    {
        $html = $this->get('/compare/ai-agent-control-planes')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);

        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
    }

    public function test_single_tool_pages_keep_two_column_table(): void
    {
        $html = $this->get('/compare/langgraph')->assertOk()->getContent();

        $this->assertSame(3, substr_count($html, '<th scope="col"'));
        $this->assertStringContainsString('When LangGraph is the better fit', $html);
    }

    public function test_microsoft_agent_365_page_states_no_competitor_prices(): void
    {
        $html = $this->get('/compare/microsoft-agent-365')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);

        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-]user\b/iu', $text);
    }

    public function test_microsoft_agent_365_page_keeps_two_column_table_and_names_chat_approvals(): void
    {
        $html = $this->get('/compare/microsoft-agent-365')->assertOk()->getContent();

        $this->assertSame(3, substr_count($html, '<th scope="col"'));
        $this->assertStringContainsString('When Microsoft Agent 365 is the better fit', $html);

        $table = config('comparisons.microsoft-agent-365.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }

        $this->assertStringContainsString('Slack', $html);
        $this->assertStringContainsString('Telegram', $html);
        $this->assertStringContainsString('Approve', $html);
        $this->assertStringNotContainsStringIgnoringCase('one-click', $html);
    }

    public function test_openhands_page_renders_h1_table_and_states_no_prices(): void
    {
        $h1 = config('comparisons.openhands.h1');
        $this->assertIsString($h1);

        $response = $this->get('/compare/openhands');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertIsString($html);

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>\s*'.preg_quote(e($h1), '#').'\s*</h1>#',
            $html,
        );
        $response->assertSee('When OpenHands is the better fit');
        $this->assertSame(3, substr_count($html, '<th scope="col"'));

        $table = config('comparisons.openhands.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
    }

    public function test_mission_control_page_keeps_two_column_table_and_states_no_competitor_facts(): void
    {
        $html = $this->get('/compare/mission-control')->assertOk()->getContent();
        $this->assertIsString($html);

        $this->assertSame(3, substr_count($html, '<th scope="col"'));
        $this->assertStringContainsString('When Mission Control is the better fit', $html);

        $table = config('comparisons.mission-control.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('builderz-labs', $text);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(alpha|beta|stars?)\b/iu', $text);
        $this->assertStringNotContainsStringIgnoringCase('one-click', $text);
    }

    public function test_flightdeck_page_renders_h1_table_and_states_no_prices(): void
    {
        $h1 = config('comparisons.flightdeck.h1');
        $this->assertIsString($h1);

        $response = $this->get('/compare/flightdeck');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertIsString($html);

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>\s*'.preg_quote(e($h1), '#').'\s*</h1>#',
            $html,
        );
        $response->assertSee('When Flightdeck is the better fit');
        $this->assertSame(3, substr_count($html, '<th scope="col"'));

        $table = config('comparisons.flightdeck.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
        $this->assertStringContainsString('JSONL', $text);
        $this->assertStringNotContainsStringIgnoringCase('never time out', $text);
    }

    public function test_crewform_page_states_no_competitor_prices_and_keeps_two_column_table(): void
    {
        $html = $this->get('/compare/crewform')->assertOk()->getContent();
        $this->assertIsString($html);

        $this->assertSame(3, substr_count($html, '<th scope="col"'));
        $this->assertStringContainsString('When CrewForm is the better fit', $html);

        $table = config('comparisons.crewform.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
        $this->assertStringContainsString('Claude Code', $text);
        $this->assertStringContainsString('approval window', $text);
        $this->assertStringNotContainsStringIgnoringCase('never time out', $text);
        $this->assertStringNotContainsStringIgnoringCase('never expire', $text);
    }

    public function test_opengeni_page_renders_h1_table_and_states_no_competitor_facts(): void
    {
        $h1 = config('comparisons.opengeni.h1');
        $this->assertIsString($h1);

        $response = $this->get('/compare/opengeni');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertIsString($html);

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>\s*'.preg_quote(e($h1), '#').'\s*</h1>#',
            $html,
        );
        $response->assertSee('When Opengeni is the better fit');
        $this->assertSame(3, substr_count($html, '<th scope="col"'));

        $table = config('comparisons.opengeni.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }
        $this->assertNull(config('comparisons.opengeni.notice'));

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(alpha|beta|stars?|azure|apache)\b/iu', $text);
        $this->assertStringContainsString('hash', $text);
        $this->assertStringContainsString('JSONL', $text);
        $this->assertStringContainsString('dontAsk', $text);
        $this->assertStringContainsString('approval window', $text);
        $this->assertStringNotContainsStringIgnoringCase('tamper-proof', $text);
        $this->assertStringNotContainsStringIgnoringCase('kill switch', $text);
        $this->assertStringNotContainsStringIgnoringCase('one-click', $text);
        $this->assertStringNotContainsStringIgnoringCase('never expire', $text);
    }

    public function test_paperclip_page_renders_h1_table_and_states_no_competitor_facts(): void
    {
        $h1 = config('comparisons.paperclip.h1');
        $this->assertIsString($h1);

        $response = $this->get('/compare/paperclip');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertIsString($html);

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>\s*'.preg_quote(e($h1), '#').'\s*</h1>#',
            $html,
        );
        $response->assertSee('When Paperclip is the better fit');
        $this->assertSame(3, substr_count($html, '<th scope="col"'));

        $table = config('comparisons.paperclip.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }
        $this->assertNull(config('comparisons.paperclip.notice'));

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(alpha|beta|stars?|v\d{4}|github stars)\b/iu', $text);
        $this->assertStringNotContainsStringIgnoringCase('no published price', $text);
        $this->assertStringNotContainsStringIgnoringCase('Paperclip Cloud', $text);
        $this->assertStringContainsString('hash', $text);
        $this->assertStringContainsString('JSONL', $text);
        $this->assertStringContainsString('dontAsk', $text);
        $this->assertStringContainsString('approval window', $text);
        $this->assertStringNotContainsStringIgnoringCase('tamper-proof', $text);
        $this->assertStringNotContainsStringIgnoringCase('kill switch', $text);
        $this->assertStringNotContainsStringIgnoringCase('one-click', $text);
        $this->assertStringNotContainsStringIgnoringCase('never expire', $text);
    }

    public function test_ai_maestro_page_renders_h1_table_and_states_no_competitor_facts(): void
    {
        $h1 = config('comparisons.ai-maestro.h1');
        $this->assertIsString($h1);

        $response = $this->get('/compare/ai-maestro');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertIsString($html);

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>\s*'.preg_quote(e($h1), '#').'\s*</h1>#',
            $html,
        );
        $response->assertSee('When AI Maestro is the better fit');
        $this->assertSame(3, substr_count($html, '<th scope="col"'));

        $table = config('comparisons.ai-maestro.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }
        $this->assertNull(config('comparisons.ai-maestro.notice'));
        $this->assertNull(config('comparisons.ai-maestro.together'));
        $this->assertCount(3, config('comparisons.ai-maestro.faqs'));

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(alpha|beta|stars?|v\d+(\.\d+)*|github stars)\b/iu', $text);
        $this->assertStringNotContainsStringIgnoringCase('no published price', $text);
        $this->assertStringNotContainsStringIgnoringCase('AI Maestro Cloud', $text);
        $this->assertStringContainsString('AI Maestro docs', $text);
        $this->assertStringContainsString('hash', $text);
        $this->assertStringContainsString('JSONL', $text);
        $this->assertStringContainsString('dontAsk', $text);
        $this->assertStringContainsString('approval window', $text);
        $this->assertStringContainsString('WhatsApp', $text);
        $this->assertStringContainsString('tool_allowlist', $text);
        $this->assertStringContainsString('directly on its own host', $text);
        $this->assertStringContainsString('follow the Claude Code settings on the bridge machine', $text);
        $this->assertStringNotContainsStringIgnoringCase('relay bridge', $text);
        $this->assertDoesNotMatchRegularExpression('/(local and bridge|bridge path)[^.]*dontAsk/iu', $text);
        $this->assertStringNotContainsStringIgnoringCase('tamper-proof', $text);
        $this->assertStringNotContainsStringIgnoringCase('kill switch', $text);
        $this->assertStringNotContainsStringIgnoringCase('one-click', $text);
        $this->assertStringNotContainsStringIgnoringCase('never expire', $text);
    }

    public function test_hivelock_page_renders_h1_table_and_states_no_competitor_facts(): void
    {
        $h1 = config('comparisons.hivelock.h1');
        $this->assertIsString($h1);

        $response = $this->get('/compare/hivelock');
        $response->assertOk();
        $html = $response->getContent();
        $this->assertIsString($html);

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>\s*'.preg_quote(e($h1), '#').'\s*</h1>#',
            $html,
        );
        $response->assertSee('When Hivelock is the better fit');
        $this->assertSame(3, substr_count($html, '<th scope="col"'));

        $table = config('comparisons.hivelock.table');
        $this->assertIsArray($table);
        $this->assertCount(8, $table);
        foreach ($table as $row) {
            $this->assertSame('See their docs', $row['tool']);
        }
        $this->assertNull(config('comparisons.hivelock.notice'));
        $this->assertNull(config('comparisons.hivelock.together'));
        $this->assertCount(3, config('comparisons.hivelock.faqs'));

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/u', $text);
        $this->assertDoesNotMatchRegularExpression('/\bper[\s-](user|seat|month)\b/iu', $text);
        $this->assertStringNotContainsStringIgnoringCase('Hivelock Cloud', $text);
        $this->assertStringContainsString('Hivelock docs', $text);
        $this->assertStringContainsString('max_steps', $text);
        $this->assertStringContainsString('tool_allowlist', $text);
        $this->assertStringContainsString('hash', $text);
        $this->assertStringContainsString('JSONL', $text);
        $this->assertStringContainsString('dontAsk', $text);
        $this->assertStringContainsString('WhatsApp', $text);
        $this->assertStringContainsString('directly on its own host', $text);
        $this->assertStringNotContainsStringIgnoringCase('tamper-proof', $text);
        $this->assertStringNotContainsStringIgnoringCase('kill switch', $text);
    }

    public function test_flowise_page_links_to_flowise_migration_steps(): void
    {
        $response = $this->get('/compare/flowise');
        $response->assertOk();

        $response->assertSee('href="'.route('docs.show', 'workflows').'#migrating-from-flowise"', false);
        $response->assertSee('Migrating from Flowise');
    }

    public function test_workflows_docs_has_migrating_from_flowise_anchor(): void
    {
        $this->get(route('docs.show', 'workflows'))
            ->assertOk()
            ->assertSee('id="migrating-from-flowise"', false);
    }

    public function test_compare_page_renders_notice_only_when_configured(): void
    {
        config(['comparisons.flowise.notice' => 'Test notice text']);

        $html = $this->get('/compare/flowise')->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '#<div[^>]*data-compare-notice[^>]*>\s*Test notice text\s*</div>#',
            $html,
        );

        $this->get('/compare/langgraph')
            ->assertOk()
            ->assertDontSee('data-compare-notice', false);
    }

    public function test_langgraph_page_has_no_migration_section(): void
    {
        $this->get('/compare/langgraph')
            ->assertOk()
            ->assertDontSee('#migrating-from-flowise', false);
    }

    public function test_compare_index_returns_200_and_links_all_pages(): void
    {
        $response = $this->get('/compare');

        $response->assertOk();
        foreach (self::SLUGS as $slug) {
            $response->assertSee('href="'.url('/compare/'.$slug).'"', false);
        }
        $response->assertSee('Dify');
    }

    public function test_dify_page_renders_h1_and_names_where_dify_fits(): void
    {
        $h1 = config('comparisons.dify.h1');
        $this->assertIsString($h1);

        $response = $this->get('/compare/dify');
        $response->assertOk();

        $this->assertMatchesRegularExpression(
            '#<h1[^>]*>\s*'.preg_quote(e($h1), '#').'\s*</h1>#',
            $response->getContent(),
        );
        $response->assertSee('When Dify is the better fit');
    }

    #[DataProvider('slugProvider')]
    public function test_each_compare_page_renders_seo_head(string $slug): void
    {
        $response = $this->get('/compare/'.$slug);
        $response->assertOk();
        $html = $response->getContent();

        $expectedTitle = config("comparisons.{$slug}.meta_title");
        $this->assertIsString($expectedTitle);
        $this->assertLessThan(60, mb_strlen($expectedTitle));
        $this->assertMatchesRegularExpression('#<title>(.*?)</title>#s', $html);
        preg_match('#<title>(.*?)</title>#s', $html, $m);
        $this->assertSame($expectedTitle, html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5));

        preg_match('#<meta name="description" content="([^"]*)"#', $html, $d);
        $this->assertNotEmpty($d[1] ?? '');
        $this->assertLessThan(155, mb_strlen(html_entity_decode($d[1], ENT_QUOTES | ENT_HTML5)));

        $url = url('/compare/'.$slug);
        $this->assertStringContainsString('<link rel="canonical" href="'.$url.'">', $html);
        $this->assertStringContainsString('<meta property="og:url" content="'.$url.'">', $html);
        $this->assertStringContainsString('<meta name="robots" content="index, follow">', $html);
    }

    public function test_unknown_compare_slug_returns_404(): void
    {
        $this->get('/compare/zapier')->assertNotFound();
    }

    #[DataProvider('slugProvider')]
    public function test_compare_page_has_valid_faqpage_json_ld(string $slug): void
    {
        $html = $this->get('/compare/'.$slug)->assertOk()->getContent();

        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
        $this->assertNotEmpty($matches[1]);

        $types = [];
        $faq = null;
        foreach ($matches[1] as $raw) {
            $decoded = json_decode($raw, true);
            $this->assertIsArray($decoded, 'JSON-LD must decode');
            $types[] = $decoded['@type'] ?? null;
            if (($decoded['@type'] ?? null) === 'FAQPage') {
                $faq = $decoded;
            }
        }

        $this->assertNotNull($faq, 'FAQPage JSON-LD missing');
        $this->assertCount(3, $faq['mainEntity']);
        foreach ($faq['mainEntity'] as $q) {
            $this->assertSame('Question', $q['@type']);
            $this->assertNotEmpty($q['name']);
            $this->assertNotEmpty($q['acceptedAnswer']['text']);
        }
        $this->assertContains('BreadcrumbList', $types);
    }

    #[DataProvider('slugProvider')]
    public function test_compare_page_has_comparison_table_rows_and_checked_on_note(string $slug): void
    {
        $response = $this->get('/compare/'.$slug)->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('<table', $html);
        foreach ([
            'Focus', 'Self-hosting', 'Human approvals', 'Budget limits',
            'Audit trail', 'MCP server', 'Bring-your-own LLM keys', 'Pricing model',
        ] as $label) {
            $this->assertMatchesRegularExpression('#<th scope="row"[^>]*>\s*'.preg_quote($label, '#').'\s*</th>#', $html);
        }
        $this->assertStringContainsString('AGPL-3.0', $html);
        $response->assertSee('Checked on '.config('comparisons.checked_on'));
        $this->assertCount(8, config("comparisons.{$slug}.table"));
    }

    #[DataProvider('slugProvider')]
    public function test_compare_page_has_cta_and_docs_links(string $slug): void
    {
        $html = $this->get('/compare/'.$slug)->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-analytics-event="cta_click"'));
        $this->assertStringContainsString('data-analytics-label="self_host_github"', $html);
        $this->assertStringContainsString('data-analytics-label="try_cloud"', $html);
        $this->assertStringContainsString('https://github.com/escapeboy/agent-fleet-o', $html);
        $this->assertStringContainsString('href="'.route('docs.show', 'mcp-server').'"', $html);
        $this->assertStringContainsString('href="'.route('docs.show', 'agents').'"', $html);
    }

    #[DataProvider('slugProvider')]
    public function test_compare_page_body_is_700_to_1100_words(string $slug): void
    {
        $html = $this->get('/compare/'.$slug)->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<main[^>]*>(.*)</main>#s', $html, $m));
        $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5);
        $words = str_word_count($text);

        $this->assertGreaterThanOrEqual(700, $words, "{$slug} body has {$words} words");
        $this->assertLessThanOrEqual(1100, $words, "{$slug} body has {$words} words");
    }

    public function test_sitemap_lists_compare_pages(): void
    {
        $body = $this->get('/sitemap.xml')->assertOk()->getContent();

        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, 'sitemap.xml must be well-formed XML');

        $this->assertStringContainsString('<loc>'.url('/compare').'</loc>', $body);
        foreach (self::SLUGS as $slug) {
            $this->assertStringContainsString('<loc>'.url('/compare/'.$slug).'</loc>', $body);
        }
    }

    public function test_footer_and_use_cases_link_to_compare(): void
    {
        $this->blade('<x-landing.footer />')->assertSee(route('compare.index'), false);

        $this->get('/use-cases')->assertOk()->assertSee(route('compare.index'), false);
    }
}
