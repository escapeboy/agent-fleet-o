<?php

namespace Tests\Feature\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Wide list tables must sit directly inside an overflow-x-auto div, otherwise
 * on a phone the card clips the columns and row actions on the right.
 */
class ListTableScrollWrapperTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function listViews(): array
    {
        $views = [
            'agent-chat/external-agent-list-page',
            'agent-sessions/agent-session-list-page',
            'audiences/audience-list-page',
            'audit-console/list',
            'broadcast/broadcast-list-page',
            'email/email-template-list-page',
            'git-repositories/git-repository-list-page',
            'knowledge-graph/kg-communities-page',
            'outbound/blacklist-page',
            'policies/policy-list-page',
            'signals/bug-report-list',
            'testing/test-suites-page',
        ];

        return array_combine($views, array_map(fn (string $view): array => [$view], $views));
    }

    #[DataProvider('listViews')]
    public function test_every_table_scrolls_sideways(string $view): void
    {
        $path = dirname(__DIR__, 3)."/resources/views/livewire/{$view}.blade.php";

        $this->assertFileExists($path);

        $source = (string) file_get_contents($path);
        $tables = preg_match_all('/<table\b/', $source);
        $wrapped = preg_match_all('/<div\b[^>]*\bclass="[^"]*\boverflow-x-auto\b[^"]*"[^>]*>\s*<table\b/', $source);

        $message = "{$view}: wrap the table in <div class=\"overflow-x-auto\">.";

        $this->assertGreaterThan(0, $tables, "{$view}: no <table> found.");
        $this->assertSame($tables, $wrapped, $message);
    }
}
