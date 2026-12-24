<?php

namespace Tests\Feature\Architecture;

use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every public Livewire method that mutates data must gate itself, whatever its
 * name. LivewireAuthorizeCoverageTest only looks at write-prefixed names, so
 * actions such as install(), merge() or submit() slip past it.
 *
 * A write counts when it is in the method itself or in a non-public method of the
 * same component that it calls. The gate must be in the public method's own body,
 * or in the non-public method that does the write.
 * The feature.* and access-admin gates do not count: they check the deployment,
 * not the team role, so on a self-hosted install they let a viewer through.
 *
 * Not detected: writes inside another class's method other than execute() (for
 * example a service or a custom model method), writes with a call that MUTATION
 * does not list, and writes in the methods that isLifecycle() skips.
 */
class LivewireMutationGateGuardTest extends TestCase
{
    private const MUTATION = '/->execute\(|(->|::)(save|saveQuietly|update|delete|forceDelete|create|updateOrCreate|firstOrCreate|increment|decrement|attach|detach|sync|syncWithoutDetaching|updateExistingPivot|insert|upsert|touch|forceFill|restore)\(|\b[A-Z]\w*::(set|dispatch(Sync|If|Unless|AfterResponse)?)\(/';

    private const GATE = '/(Gate::(authorize|allows|check|denies)|->authorize|->authorizeForUser)\((?!\s*[\'"](feature\.|access-admin))|abort_(if|unless)\s*\([^;]*(is_super_admin|hasTeamRole|isTeamOwner|teamRole|TeamRole)|if\s*\(\s*!\s*auth\(\)->user\(\)\??->is_super_admin\s*\)/';

    public function test_mutating_livewire_methods_are_gated_or_listed(): void
    {
        $lists = $this->lists();
        $listed = $lists['exempt'] + $lists['pending'];
        $missing = array_values(array_diff($this->ungatedMethods(), array_keys($listed)));

        $this->assertSame(
            [],
            $missing,
            "Add Gate::authorize('edit-content') (or manage-team) as the first statement of:\n  - "
            .implode("\n  - ", $missing),
        );
    }

    public function test_lists_have_no_stale_or_duplicate_entries(): void
    {
        $lists = $this->lists();
        $listed = array_keys($lists['exempt'] + $lists['pending']);

        $this->assertSame(
            [],
            array_values(array_diff($listed, $this->ungatedMethods())),
            'These entries are gated, removed or no longer mutate: delete them from the list.',
        );
        $this->assertSame([], array_keys(array_intersect_key($lists['exempt'], $lists['pending'])));

        foreach ($lists['exempt'] as $method => $reason) {
            $this->assertNotSame('', trim($reason), "{$method} needs a reason.");
        }
    }

    /**
     * @return array{exempt: array<string, string>, pending: array<string, string>}
     */
    private function lists(): array
    {
        return require __DIR__.'/livewire-mutation-gate-allowlist.php';
    }

    /**
     * @return list<string> "Fully\Qualified\Class::method"
     */
    private function ungatedMethods(): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Livewire')));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen(app_path()) + 1, -4);
            $class = 'App\\'.str_replace('/', '\\', $relative);
            if (! class_exists($class) && ! trait_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getFileName() !== $file->getRealPath() || $this->isLifecycle($method->getName())) {
                    continue;
                }

                if (! preg_match(self::GATE, $this->source($method)) && $this->mutates($reflection, $method)) {
                    $found[] = $class.'::'.$method->getName();
                }
            }
        }

        sort($found);

        return $found;
    }

    /**
     * True when the method, or an ungated non-public method of the class it calls, writes.
     *
     * @param  ReflectionClass<object>  $class
     * @param  array<string, true>  $seen
     */
    private function mutates(ReflectionClass $class, ReflectionMethod $method, array $seen = []): bool
    {
        $body = $this->source($method);
        if (preg_match(self::MUTATION, $body)) {
            return true;
        }

        $seen[$method->getName()] = true;
        preg_match_all('/(?:\$this->|self::|static::)(\w+)\(/', $body, $calls);

        foreach (array_unique($calls[1]) as $name) {
            if (isset($seen[$name]) || ! $class->hasMethod($name)) {
                continue;
            }

            $helper = $class->getMethod($name);
            if (! $helper->isPublic()
                && str_starts_with((string) $helper->getFileName(), app_path())
                && ! preg_match(self::GATE, $this->source($helper))
                && $this->mutates($class, $helper, $seen)) {
                return true;
            }
        }

        return false;
    }

    /** The updated* hooks are not skipped: a client can trigger them by setting a property. */
    private function isLifecycle(string $name): bool
    {
        return in_array($name, ['render', 'mount', 'boot', 'hydrate', 'rules'], true)
            || str_starts_with($name, 'get');
    }

    /** The method's source with comments removed, so a commented-out gate does not count. */
    private function source(ReflectionMethod $method): string
    {
        $lines = array_slice(
            file($method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        );
        $code = '';

        foreach (token_get_all('<?php '.implode('', $lines)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
