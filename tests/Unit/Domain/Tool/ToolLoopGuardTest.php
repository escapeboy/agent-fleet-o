<?php

namespace Tests\Unit\Domain\Tool;

use App\Domain\Tool\Exceptions\ResultAsAnswerException;
use App\Domain\Tool\Services\ToolErrorGuard;
use App\Domain\Tool\Services\ToolLoopGuard;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Tool;
use RuntimeException;
use Tests\TestCase;

class ToolLoopGuardTest extends TestCase
{
    /** Number of times an original tool callback ran. */
    private int $runs = 0;

    private function tool(string $name, \Closure $result): Tool
    {
        return (new Tool)
            ->as($name)
            ->for('test tool')
            ->withStringParameter('a', 'a', required: false)
            ->withStringParameter('b', 'b', required: false)
            ->using(function (string $a = '', string $b = '') use ($result) {
                $this->runs++;

                return $result($a, $b);
            });
    }

    /** @return array<string, Tool> */
    private function wrap(ToolLoopGuard $guard, Tool ...$tools): array
    {
        $keyed = [];
        foreach ($tools as $tool) {
            $keyed[$tool->name()] = $tool;
        }

        return $guard->wrap(ToolErrorGuard::apply($keyed));
    }

    public function test_same_call_with_same_result_trips_at_the_threshold(): void
    {
        $guard = new ToolLoopGuard(3, 5);
        $tools = $this->wrap($guard, $this->tool('search', fn () => 'same'));

        $results = [$tools['search']->handle(a: 'x'), $tools['search']->handle(a: 'x')];
        $this->assertSame(['same', 'same'], $results);
        $before = $guard->tripped();
        $this->assertNull($before);

        $notice = $tools['search']->handle(a: 'x');

        $tripped = $guard->tripped();
        $this->assertNotNull($tripped);
        $this->assertSame('repeated_call', $tripped['kind']);
        $this->assertSame('search', $tripped['tool']);
        $this->assertSame(3, $tripped['repeats']);
        $this->assertStringContainsString('search', $tripped['reason']);
        $this->assertStringContainsString('3', $tripped['reason']);
        $this->assertStringContainsString($tripped['reason'], (string) $notice);
    }

    public function test_tripped_guard_runs_no_more_tools(): void
    {
        $guard = new ToolLoopGuard(2, 5);
        $tools = $this->wrap($guard, $this->tool('search', fn () => 'same'), $this->tool('other', fn () => 'other'));

        $tools['search']->handle(a: 'x');
        $tools['search']->handle(a: 'x');
        $notice = $tools['other']->handle(a: 'y');

        $this->assertSame(2, $this->runs);
        $this->assertStringContainsString('Call no more tools', (string) $notice);
        $this->assertSame('search', $guard->tripped()['tool'] ?? null);
    }

    public function test_argument_order_does_not_matter(): void
    {
        $guard = new ToolLoopGuard(2, 5);
        $tools = $this->wrap($guard, $this->tool('search', fn () => 'same'));

        $tools['search']->handle(a: '1', b: '2');
        $tools['search']->handle(b: '2', a: '1');

        $this->assertNotNull($guard->tripped());
    }

    public function test_changed_result_resets_the_count(): void
    {
        $results = ['one', 'one', 'two', 'two'];
        $guard = new ToolLoopGuard(3, 5);
        $tools = $this->wrap($guard, $this->tool('poll', function () use (&$results) {
            return array_shift($results);
        }));

        for ($i = 0; $i < 4; $i++) {
            $tools['poll']->handle(a: 'x');
        }

        $this->assertNull($guard->tripped());
    }

    public function test_different_arguments_with_different_results_never_trip(): void
    {
        $guard = new ToolLoopGuard(2, 2);
        $tools = $this->wrap($guard, $this->tool('search', fn (string $a) => "result {$a}"));

        for ($i = 0; $i < 10; $i++) {
            $tools['search']->handle(a: (string) $i);
        }

        $this->assertNull($guard->tripped());
    }

    public function test_alternating_loop_trips(): void
    {
        $guard = new ToolLoopGuard(3, 5);
        $tools = $this->wrap($guard, $this->tool('search', fn (string $a) => "result {$a}"));

        foreach (['a', 'b', 'a', 'b', 'a'] as $argument) {
            $tools['search']->handle(a: $argument);
        }

        $this->assertSame('repeated_call', $guard->tripped()['kind'] ?? null);
    }

    public function test_repeated_thrown_error_trips_regardless_of_arguments(): void
    {
        $guard = new ToolLoopGuard(10, 3);
        $tools = $this->wrap($guard, $this->tool('fetch', fn () => throw new RuntimeException('connection refused')));

        $first = $tools['fetch']->handle(a: '1');
        $tools['fetch']->handle(a: '2');

        // The tool's own failed handler still formats errors that do not trip.
        $this->assertStringContainsString('Tool fetch failed (RuntimeException)', (string) json_encode($first));
        $before = $guard->tripped();
        $this->assertNull($before);

        $notice = $tools['fetch']->handle(a: '3');

        $this->assertStringContainsString('Call no more tools', (string) $notice);
        $tripped = $guard->tripped();
        $this->assertNotNull($tripped);
        $this->assertSame('repeated_error', $tripped['kind']);
        $this->assertSame(3, $tripped['repeats']);
        $this->assertStringContainsString('connection refused', $tripped['reason']);
    }

    public function test_repeated_error_string_trips(): void
    {
        $guard = new ToolLoopGuard(10, 2);
        $tools = $this->wrap($guard, $this->tool('read', fn () => 'Error: File not found'));

        $tools['read']->handle(a: '1');
        $tools['read']->handle(a: '2');

        $this->assertSame('repeated_error', $guard->tripped()['kind'] ?? null);
    }

    public function test_success_resets_the_error_count(): void
    {
        $results = ['Error: busy', 'Error: busy', 'ok', 'Error: busy', 'Error: busy'];
        $guard = new ToolLoopGuard(10, 3);
        $tools = $this->wrap($guard, $this->tool('read', function () use (&$results) {
            return array_shift($results);
        }));

        for ($i = 0; $i < 5; $i++) {
            $tools['read']->handle(a: (string) $i);
        }

        $this->assertNull($guard->tripped());
    }

    public function test_different_error_text_resets_the_error_count(): void
    {
        $guard = new ToolLoopGuard(10, 2);
        $tools = $this->wrap($guard, $this->tool('read', fn (string $a) => "Error: {$a}"));

        foreach (['x', 'y', 'x', 'y'] as $argument) {
            $tools['read']->handle(a: $argument);
        }

        $this->assertNull($guard->tripped());
    }

    public function test_result_as_answer_is_rethrown_and_not_counted(): void
    {
        $guard = new ToolLoopGuard(1, 1);
        $tool = $this->tool('answer', fn () => throw new ResultAsAnswerException('done', 'answer'))
            ->withoutErrorHandling();
        $tools = $guard->wrap(['answer' => $tool]);

        try {
            $tools['answer']->handle(a: 'x');
            $this->fail('ResultAsAnswerException was not rethrown');
        } catch (ResultAsAnswerException) {
            $this->assertNull($guard->tripped());
        }
    }

    public function test_zero_disables_both_rules(): void
    {
        $guard = new ToolLoopGuard(0, 0);
        $tools = $this->wrap($guard, $this->tool('read', fn () => 'Error: same'));

        for ($i = 0; $i < 10; $i++) {
            $tools['read']->handle(a: 'x');
        }

        $this->assertNull($guard->tripped());
        $this->assertSame(10, $this->runs);
    }

    public function test_wrap_keeps_keys_and_leaves_inputs_unchanged(): void
    {
        $guard = new ToolLoopGuard(1, 5);
        $tool = $this->tool('search', fn () => 'same');
        $wrapped = $guard->wrap(['first' => $tool, 'other' => 'not a tool']);

        $this->assertSame(['first', 'other'], array_keys($wrapped));
        $this->assertSame('not a tool', $wrapped['other']);
        $this->assertNotSame($tool, $wrapped['first']);
        $this->assertSame('same', $tool->handle(a: 'x'));
        $this->assertNull($guard->tripped());
    }

    public function test_trip_logs_one_warning_without_argument_values(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => ! str_contains($message.json_encode($context), 'private-argument'));
        $guard = new ToolLoopGuard(2, 5);
        $tools = $this->wrap($guard, $this->tool('search', fn () => 'same'));

        for ($i = 0; $i < 4; $i++) {
            $tools['search']->handle(a: 'private-argument');
        }
    }
}
