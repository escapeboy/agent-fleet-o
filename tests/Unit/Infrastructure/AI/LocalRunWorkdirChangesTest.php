<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Infrastructure\AI\Gateways\GitWorkdirSnapshot;
use App\Infrastructure\AI\Services\LocalRunWorkdirChanges;
use PHPUnit\Framework\TestCase;

class LocalRunWorkdirChangesTest extends TestCase
{
    public function test_record_merges_two_diffs_and_pull_returns_and_clears(): void
    {
        $holder = new LocalRunWorkdirChanges;

        $holder->record('a1', [
            'changed_files' => [['path' => 'a.txt', 'source' => 'commit'], ['path' => 'b.txt', 'source' => 'worktree']],
            'new_commits' => ['sha1'],
        ]);
        $holder->record('a1', [
            'changed_files' => [['path' => 'a.txt', 'source' => 'worktree'], ['path' => 'c.txt', 'source' => 'worktree']],
            'new_commits' => ['sha1', 'sha2'],
            'new_commits_truncated' => true,
        ]);
        $holder->record('a1', []);

        $merged = $holder->pull('a1');

        $this->assertSame([
            ['path' => 'a.txt', 'source' => 'commit'],
            ['path' => 'b.txt', 'source' => 'worktree'],
            ['path' => 'c.txt', 'source' => 'worktree'],
        ], $merged['changed_files']);
        $this->assertSame(['sha1', 'sha2'], $merged['new_commits']);
        $this->assertTrue($merged['new_commits_truncated']);
        $this->assertArrayNotHasKey('changed_files_truncated', $merged);
        $this->assertNull($holder->pull('a1'));
        $this->assertNull($holder->pull('other'));
    }

    public function test_merge_combines_stored_sets_and_handles_null(): void
    {
        $first = [
            'changed_files' => [['path' => 'a.txt', 'source' => 'worktree'], ['path' => 'b.txt', 'source' => 'worktree']],
            'new_commits' => ['sha1'],
            'changed_files_truncated' => true,
        ];
        $second = [
            'changed_files' => [['path' => 'c.txt', 'source' => 'worktree'], ['path' => 'a.txt', 'source' => 'commit']],
            'new_commits' => ['sha2'],
        ];

        $merged = LocalRunWorkdirChanges::merge($first, $second);

        $this->assertNotNull($merged);
        $this->assertSame([
            ['path' => 'a.txt', 'source' => 'commit'],
            ['path' => 'b.txt', 'source' => 'worktree'],
            ['path' => 'c.txt', 'source' => 'worktree'],
        ], $merged['changed_files']);
        $this->assertSame(['sha1', 'sha2'], $merged['new_commits']);
        $this->assertTrue($merged['changed_files_truncated']);
        $this->assertArrayNotHasKey('new_commits_truncated', $merged);
        $this->assertSame($first, LocalRunWorkdirChanges::merge($first, null));
        $this->assertSame($second, LocalRunWorkdirChanges::merge(null, $second));
        $this->assertNull(LocalRunWorkdirChanges::merge(null, null));
        $this->assertNull(LocalRunWorkdirChanges::merge([], []));
    }

    public function test_merge_keeps_the_caps(): void
    {
        $files = [];
        for ($i = 0; $i < GitWorkdirSnapshot::MAX_FILES; $i++) {
            $files[] = ['path' => "f{$i}", 'source' => 'worktree'];
        }
        $commits = array_map(fn (int $i): string => "c{$i}", range(1, GitWorkdirSnapshot::MAX_COMMITS));

        $merged = LocalRunWorkdirChanges::merge(
            ['changed_files' => $files, 'new_commits' => $commits],
            ['changed_files' => [['path' => 'extra', 'source' => 'worktree']], 'new_commits' => ['extra']],
        );

        $this->assertNotNull($merged);
        $this->assertCount(GitWorkdirSnapshot::MAX_FILES, $merged['changed_files']);
        $this->assertCount(GitWorkdirSnapshot::MAX_COMMITS, $merged['new_commits']);
        $this->assertTrue($merged['changed_files_truncated']);
        $this->assertTrue($merged['new_commits_truncated']);
    }

    public function test_lists_are_capped_and_flagged(): void
    {
        $holder = new LocalRunWorkdirChanges;

        $files = [];
        for ($i = 0; $i < GitWorkdirSnapshot::MAX_FILES; $i++) {
            $files[] = ['path' => "f{$i}", 'source' => 'worktree'];
        }
        $commits = [];
        for ($i = 0; $i < GitWorkdirSnapshot::MAX_COMMITS; $i++) {
            $commits[] = "c{$i}";
        }
        $holder->record('a', ['changed_files' => $files, 'new_commits' => $commits]);
        $holder->record('a', [
            'changed_files' => [['path' => 'extra', 'source' => 'worktree']],
            'new_commits' => ['extra'],
        ]);

        $merged = $holder->pull('a');

        $this->assertCount(GitWorkdirSnapshot::MAX_FILES, $merged['changed_files']);
        $this->assertCount(GitWorkdirSnapshot::MAX_COMMITS, $merged['new_commits']);
        $this->assertTrue($merged['changed_files_truncated']);
        $this->assertTrue($merged['new_commits_truncated']);
    }
}
