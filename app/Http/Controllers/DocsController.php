<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class DocsController extends Controller
{
    /** Public documentation slugs — also the source of truth for the sitemap. */
    public const PAGES = [
        'introduction',
        'getting-started',
        'experiments',
        'agents',
        'agent-sessions',
        'local-agents',
        'skills',
        'tools',
        'toolsets',
        'credentials',
        'crews',
        'workflows',
        'projects',
        'approvals',
        'agent-policy',
        'evaluation',
        'test-suites',
        'signals',
        'triggers',
        'outbound',
        'broadcasts',
        'notifications',
        'marketplace',
        'assistant',
        'chatbots',
        'voice-agents',
        'email',
        'websites',
        'memory',
        'knowledge-graph',
        'integrations',
        'evolution',
        'metrics',
        'compute',
        'api-reference',
        'mcp-server',
        'webhooks',
        'git-repos',
        'plugins',
        'security',
        'private-network',
        'budget',
        'audit-log',
        'changelog',
    ];

    public function show(string $page = 'introduction'): Response
    {
        abort_unless(in_array($page, self::PAGES, true), 404);

        $view = 'docs.'.$page;

        abort_unless(view()->exists($view), 404);

        return response()->view($view);
    }
}
