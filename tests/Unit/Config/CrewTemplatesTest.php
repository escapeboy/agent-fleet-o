<?php

namespace Tests\Unit\Config;

use App\Domain\Crew\Enums\CrewProcessType;
use Tests\TestCase;

class CrewTemplatesTest extends TestCase
{
    public function test_config_holds_exactly_the_three_templates(): void
    {
        $slugs = array_column(config('crew-templates'), 'slug');

        $this->assertSame(['research-report', 'content-with-review', 'code-review'], $slugs);
        $this->assertSame($slugs, array_values(array_unique($slugs)));
    }

    public function test_each_template_is_complete(): void
    {
        foreach (config('crew-templates') as $template) {
            foreach (['name', 'description', 'icon', 'example_goal'] as $field) {
                $this->assertNotEmpty($template[$field] ?? null, "{$template['slug']} misses '{$field}'");
            }

            $this->assertNotNull(CrewProcessType::tryFrom($template['process_type']));
            $this->assertGreaterThanOrEqual(0, $template['quality_threshold']);
            $this->assertLessThanOrEqual(1, $template['quality_threshold']);
            $this->assertGreaterThanOrEqual(1, $template['max_task_iterations']);
            $this->assertCount(2, $template['workers']);

            $agents = [$template['coordinator'], $template['qa'], ...$template['workers']];

            foreach ($agents as $agent) {
                foreach (['name', 'role', 'goal', 'backstory', 'capabilities'] as $field) {
                    $this->assertNotEmpty($agent[$field] ?? null, "{$template['slug']} agent misses '{$field}'");
                }

                $this->assertArrayNotHasKey('provider', $agent);
                $this->assertArrayNotHasKey('model', $agent);
            }

            $names = array_column($agents, 'name');
            $this->assertSame($names, array_values(array_unique($names)));
        }
    }

    public function test_process_types(): void
    {
        $types = array_column(config('crew-templates'), 'process_type', 'slug');

        $this->assertSame([
            'research-report' => 'sequential',
            'content-with-review' => 'sequential',
            'code-review' => 'parallel',
        ], $types);
    }
}
