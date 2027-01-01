<?php

namespace Tests\Unit\Domain\Agent;

use App\Domain\Agent\Support\AgentConfigDiffPresenter;
use App\Domain\Credential\Services\SecretRedactor;
use Tests\TestCase;

class AgentConfigDiffPresenterTest extends TestCase
{
    public function test_associative_key_order_is_ignored_and_list_order_is_respected(): void
    {
        $this->assertSame([], $this->rows(
            ['personality' => ['tone' => 'calm', 'nested' => ['a' => 1, 'b' => 2]], 'evaluation_sample_rate' => 1],
            ['personality' => ['nested' => ['b' => 2, 'a' => 1], 'tone' => 'calm'], 'evaluation_sample_rate' => 1.0],
        ));

        $this->assertSame(['capabilities'], array_column(
            $this->rows(['capabilities' => ['a', 'b']], ['capabilities' => ['b', 'a']]),
            'label',
        ));
    }

    public function test_keys_missing_from_the_before_snapshot_are_skipped(): void
    {
        $rows = $this->rows(['goal' => 'Old'], ['goal' => 'New', 'run_cap' => 5]);

        $this->assertSame(['goal'], array_column($rows, 'label'));
        $this->assertSame('Old', $rows[0]['before']);
        $this->assertSame('New', $rows[0]['after']);
    }

    public function test_the_key_list_limits_the_rows(): void
    {
        $rows = (new AgentConfigDiffPresenter)->diff(
            ['goal' => 'Old', 'role' => 'A'],
            ['goal' => 'New', 'role' => 'B'],
            ['role'],
        );

        $this->assertSame(['role'], array_column($rows, 'label'));
    }

    public function test_config_is_split_into_first_level_keys_and_values_are_formatted(): void
    {
        $rows = $this->rows(
            ['config' => ['execution_tier' => 'standard', 'use_memory' => true, 'same' => 'x']],
            ['config' => ['same' => 'x', 'execution_tier' => 'flash', 'use_memory' => false, 'chain' => ['a']]],
        );
        $byLabel = array_column($rows, null, 'label');

        $this->assertSame(['config: chain', 'config: execution_tier', 'config: use_memory'], array_keys($byLabel));
        $this->assertSame('Not set', $byLabel['config: chain']['before']);
        $this->assertSame("[\n    \"a\"\n]", $byLabel['config: chain']['after']);
        $this->assertSame('Yes', $byLabel['config: use_memory']['before']);
        $this->assertSame('No', $byLabel['config: use_memory']['after']);
    }

    public function test_secrets_are_redacted_by_key_name_and_by_pattern(): void
    {
        $rows = $this->rows(
            ['config' => ['api_key' => 'plain-old-value', 'headers' => ['Authorization' => 'first-value']], 'goal' => 'Use password=hunter2hunter2 now'],
            ['config' => ['api_key' => 'plain-new-value', 'headers' => ['Authorization' => 'second-value']], 'goal' => 'Nothing'],
        );
        $json = (string) json_encode($rows);

        foreach (['plain-old-value', 'plain-new-value', 'first-value', 'second-value', 'hunter2hunter2'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }

        $byLabel = array_column($rows, null, 'label');
        $this->assertSame(SecretRedactor::PLACEHOLDER, $byLabel['config: api_key']['before']);
        $this->assertTrue($byLabel['config: api_key']['secretChanged']);
        $this->assertTrue($byLabel['config: headers']['secretChanged']);
        $this->assertFalse($byLabel['goal']['secretChanged']);
    }

    public function test_an_empty_list_is_shown_differently_from_an_unset_value(): void
    {
        $rows = $this->rows(['config' => []], ['config' => ['egress_allowlist' => []]]);

        $this->assertSame('Not set', $rows[0]['before']);
        $this->assertSame('Empty list', $rows[0]['after']);
    }

    public function test_every_secret_key_name_known_to_the_redactor_is_hidden(): void
    {
        foreach (['passwd', 'db_pwd', 'passphrase', 'signing_key', 'X-Auth-Key', 'auth', 'basic_auth'] as $key) {
            $rows = $this->rows(['config' => [$key => 'plain-old-value']], ['config' => [$key => 'plain-new-value']]);

            $this->assertSame(SecretRedactor::PLACEHOLDER, $rows[0]['before'], $key);
            $this->assertSame(SecretRedactor::PLACEHOLDER, $rows[0]['after'], $key);
            $this->assertTrue($rows[0]['secretChanged'], $key);
        }

        $rows = $this->rows(['config' => ['author' => 'Ann']], ['config' => ['author' => 'Bob']]);
        $this->assertSame('Ann', $rows[0]['before']);
    }

    public function test_max_tokens_is_not_redacted(): void
    {
        $rows = $this->rows(['config' => ['max_tokens' => 100]], ['config' => ['max_tokens' => 200]]);

        $this->assertSame('100', $rows[0]['before']);
        $this->assertSame('200', $rows[0]['after']);
    }

    public function test_two_different_values_without_secrets_are_not_marked_as_secret_changes(): void
    {
        $rows = $this->rows(['backstory' => null], ['backstory' => '']);

        $this->assertSame('Not set', $rows[0]['before']);
        $this->assertFalse($rows[0]['secretChanged']);
    }

    public function test_long_values_are_truncated_at_5000_characters(): void
    {
        $rows = $this->rows(['goal' => str_repeat('a', 5001)], ['goal' => 'b']);

        $this->assertSame(5000, mb_strlen($rows[0]['before']));
        $this->assertTrue($rows[0]['beforeTruncated']);
        $this->assertFalse($rows[0]['afterTruncated']);
    }

    public function test_a_failing_redactor_hides_the_value(): void
    {
        $this->app->bind(SecretRedactor::class, fn () => throw new \RuntimeException('redactor down'));

        $rows = $this->rows(['goal' => 'Old'], ['goal' => 'New']);

        $this->assertSame(SecretRedactor::FAILED, $rows[0]['before']);
        $this->assertSame(SecretRedactor::FAILED, $rows[0]['after']);
        $this->assertFalse($rows[0]['secretChanged']);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{label: string, before: string, after: string, beforeTruncated: bool, afterTruncated: bool, secretChanged: bool}>
     */
    private function rows(array $before, array $after): array
    {
        return (new AgentConfigDiffPresenter)->diff($before, $after);
    }
}
