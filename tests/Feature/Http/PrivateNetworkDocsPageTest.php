<?php

namespace Tests\Feature\Http;

use App\Http\Controllers\DocsController;
use Tests\TestCase;

/**
 * Covers the public /docs/private-network page (reaching FleetQ over a tailnet).
 */
class PrivateNetworkDocsPageTest extends TestCase
{
    // No RefreshDatabase — every page under test is a pure render.

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_private_network_docs_page_renders_key_sections(): void
    {
        $response = $this->get('/docs/private-network');

        $response->assertOk();
        $response->assertSee('tailscale serve', false);
        $response->assertSee('APP_URL');
        $response->assertSee('docker-compose.override.yml');
        $response->assertSee('127.0.0.1:8080:80', false);
        $response->assertSee('172.16.0.0/12', false);
        $response->assertSee('100.64.0.0/10', false);
        $response->assertSee(url('/mcp/full'), false);
        $response->assertSee('tailscale funnel 8765', false);
        $response->assertSee('--secret', false);
        $response->assertSee('Tailscale Funnel');
    }

    public function test_page_is_registered_and_linked(): void
    {
        $this->assertContains('private-network', DocsController::PAGES);

        $href = 'href="'.route('docs.show', 'private-network').'"';

        $this->get('/docs/mcp-server')->assertOk()->assertSee($href, false);
        $this->get('/docs/local-agents')->assertOk()->assertSee($href, false);

        $html = $this->get('/docs/private-network')->assertOk()->getContent();
        $this->assertIsString($html);
        $this->assertMatchesRegularExpression(
            '#<a href="'.preg_quote(route('docs.show', 'private-network'), '#').'"\s+class="[^"]*bg-primary-50[^"]*"#',
            $html,
        );
    }

    public function test_sitemap_includes_private_network_docs(): void
    {
        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $response->assertSee(url('/docs/private-network'), false);
    }
}
