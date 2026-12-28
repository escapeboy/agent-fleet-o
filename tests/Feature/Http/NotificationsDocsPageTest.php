<?php

namespace Tests\Feature\Http;

use Tests\TestCase;

/**
 * Covers the public /docs/notifications reference page.
 */
class NotificationsDocsPageTest extends TestCase
{
    public function test_page_shows_working_mcp_examples(): void
    {
        $this->withoutVite();

        $response = $this->get('/docs/notifications');

        $response->assertOk();
        $response->assertSee('preferences=\'{"budget.exceeded":["in_app","push"]}\'', false);
        $response->assertSee('action=list_unread');
        $response->assertDontSee('type=budget_alert');
    }
}
