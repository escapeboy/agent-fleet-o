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
