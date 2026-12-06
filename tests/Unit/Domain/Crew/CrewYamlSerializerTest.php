<?php

namespace Tests\Unit\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewMemberRole;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Support\CrewYamlSerializer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class CrewYamlSerializerTest extends TestCase
{
    private function agent(string $id, string $name, ?string $slug): Agent
    {
        $agent = new Agent;
        $agent->forceFill(['id' => $id, 'name' => $name, 'slug' => $slug]);

        return $agent;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function member(?Agent $agent, array $attributes): CrewMember
    {
        $member = new CrewMember;
        $member->forceFill($attributes + ['agent_id' => $agent?->id]);
        $member->setRelation('agent', $agent);

        return $member;
    }

    private function crew(bool $solo = false): Crew
    {
        $coordinator = $this->agent('a-1', 'Lead', 'lead');
        $qa = $this->agent('a-2', 'Checker', 'checker');
        $worker = $this->agent('a-3', 'No Slug Worker', '');
        $judge = $this->agent('a-4', 'Judge', 'judge');

        $crew = new Crew;
        $crew->forceFill([
            'id' => 'c-1',
            'team_id' => 't-1',
            'user_id' => 'u-1',
            'slug' => 'research-crew-abc123',
            'name' => 'Research crew',
            'description' => 'Finds things',
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $solo ? $coordinator->id : $qa->id,
            'process_type' => CrewProcessType::Sequential,
            'max_task_iterations' => 5,
            'quality_threshold' => 0.85,
            'settings' => ['convergence_mode' => 'strict'],
            'status' => 'active',
        ]);
        $crew->setRelation('coordinator', $coordinator);
        $crew->setRelation('qaAgent', $solo ? $coordinator : $qa);
        $crew->setRelation('members', new Collection([
            $this->member($worker, [
                'role' => CrewMemberRole::Worker,
                'sort_order' => 0,
                'config' => [
                    'tool_allowlist' => ['web_search', 'read_file'],
                    'max_steps' => 7,
                    'max_credits' => 300,
                    'model_override' => ['provider' => 'anthropic', 'model' => 'claude-haiku-4-5'],
                ],
            ]),
            $this->member($judge, ['role' => CrewMemberRole::Judge, 'sort_order' => 1, 'config' => []]),
            $this->member(null, ['role' => CrewMemberRole::Worker, 'sort_order' => 2, 'member_kind' => 'external', 'external_agent_id' => 'x-1']),
        ]));

        return $crew;
    }

    private function assertRejected(string $yaml, string $needle): void
    {
        try {
            (new CrewYamlSerializer)->parse($yaml);
            $this->fail('Expected a ValidationException for: '.$needle);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertArrayHasKey('yamlImport', $errors);
            $this->assertStringContainsString($needle, implode(' ', $errors['yamlImport']));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validDoc(): array
    {
        return Yaml::parse((new CrewYamlSerializer)->serialize($this->crew())['yaml']);
    }

    /**
     * @param  array<string, mixed>  $doc
     */
    private function dump(array $doc): string
    {
        return Yaml::dump($doc, 10, 2);
    }

    public function test_serialize_writes_versioned_document_with_agent_refs(): void
    {
        $result = (new CrewYamlSerializer)->serialize($this->crew());

        $this->assertSame(1, $result['skipped_external_members']);

        $doc = Yaml::parse($result['yaml']);
        $this->assertSame('fleetq.io/v1', $doc['apiVersion']);
        $this->assertSame('Crew', $doc['kind']);
        $this->assertSame(['name' => 'Research crew', 'description' => 'Finds things'], $doc['metadata']);
        $this->assertSame(['apiVersion', 'kind', 'metadata', 'spec'], array_keys($doc));

        $spec = $doc['spec'];
        $this->assertSame('sequential', $spec['process_type']);
        $this->assertSame(5, $spec['max_task_iterations']);
        $this->assertSame(0.85, $spec['quality_threshold']);
        $this->assertSame(['convergence_mode' => 'strict'], $spec['settings']);
        $this->assertSame(['agent' => 'lead'], $spec['coordinator']);
        $this->assertSame(['agent' => 'checker'], $spec['qa']);
        $this->assertCount(2, $spec['members']);
        $this->assertSame([
            'agent' => 'No Slug Worker',
            'role' => 'worker',
            'sort_order' => 0,
            'tool_allowlist' => ['web_search', 'read_file'],
            'max_steps' => 7,
            'max_credits' => 300,
            'model_override' => ['provider' => 'anthropic', 'model' => 'claude-haiku-4-5'],
        ], $spec['members'][0]);
        $this->assertSame('judge', $spec['members'][1]['agent']);
        $this->assertNull($spec['members'][1]['model_override']);
        $this->assertSame([], $spec['members'][1]['tool_allowlist']);

        foreach (['c-1', 't-1', 'u-1', 'research-crew-abc123', 'a-1', 'active'] as $leak) {
            $this->assertStringNotContainsString($leak, $result['yaml']);
        }
    }

    public function test_serialize_writes_null_qa_in_solo_mode(): void
    {
        $doc = Yaml::parse((new CrewYamlSerializer)->serialize($this->crew(solo: true))['yaml']);

        $this->assertNull($doc['spec']['qa']);
    }

    public function test_parse_round_trips_serialized_document(): void
    {
        $serializer = new CrewYamlSerializer;
        $parsed = $serializer->parse($serializer->serialize($this->crew())['yaml']);

        $this->assertSame('Research crew', $parsed['name']);
        $this->assertSame('Finds things', $parsed['description']);
        $this->assertSame(CrewProcessType::Sequential, $parsed['process_type']);
        $this->assertSame(5, $parsed['max_task_iterations']);
        $this->assertSame(0.85, $parsed['quality_threshold']);
        $this->assertSame('lead', $parsed['coordinator']);
        $this->assertSame('checker', $parsed['qa']);
        $this->assertSame(CrewMemberRole::Worker, $parsed['members'][0]['role']);
        $this->assertSame(['provider' => 'anthropic', 'model' => 'claude-haiku-4-5'], $parsed['members'][0]['model_override']);
        $this->assertSame(CrewMemberRole::Judge, $parsed['members'][1]['role']);
    }

    public function test_parse_rejects_bad_yaml_and_wrong_shapes(): void
    {
        $this->assertRejected("spec: [unclosed\n", 'Invalid YAML');
        $this->assertRejected("- a\n- b\n", 'must be a mapping');
        $this->assertRejected(str_repeat('a', CrewYamlSerializer::MAX_BYTES + 1), 'too large');

        $doc = $this->validDoc();
        $doc['apiVersion'] = 'fleetq.io/v2';
        $this->assertRejected($this->dump($doc), 'apiVersion');

        $doc = $this->validDoc();
        $doc['kind'] = 'Workflow';
        $this->assertRejected($this->dump($doc), 'kind');
    }

    public function test_parse_rejects_unknown_keys_at_every_level(): void
    {
        $cases = [
            'extra' => fn (array &$d) => $d['extra'] = 1,
            'metadata.team_id' => fn (array &$d) => $d['metadata']['team_id'] = 't',
            'spec.status' => fn (array &$d) => $d['spec']['status'] = 'active',
            'spec.coordinator.id' => fn (array &$d) => $d['spec']['coordinator']['id'] = 'x',
            'spec.qa.id' => fn (array &$d) => $d['spec']['qa']['id'] = 'x',
            'spec.members.0.agent_id' => fn (array &$d) => $d['spec']['members'][0]['agent_id'] = 'x',
            'spec.members.0.model_override.temperature' => fn (array &$d) => $d['spec']['members'][0]['model_override']['temperature'] = 1,
        ];

        foreach ($cases as $needle => $mutate) {
            $doc = $this->validDoc();
            $mutate($doc);
            $this->assertRejected($this->dump($doc), 'Unknown key '.$needle);
        }
    }

    public function test_parse_rejects_invalid_values(): void
    {
        $cases = [
            'spec.process_type' => fn (array &$d) => $d['spec']['process_type'] = 'round_robin',
            'spec.members.0.role' => fn (array &$d) => $d['spec']['members'][0]['role'] = 'boss',
            'spec.max_task_iterations' => fn (array &$d) => $d['spec']['max_task_iterations'] = 2.5,
            'spec.max_task_iterations ' => fn (array &$d) => $d['spec']['max_task_iterations'] = 0,
            'spec.max_task_iterations  ' => fn (array &$d) => $d['spec']['max_task_iterations'] = 21,
            'spec.quality_threshold' => fn (array &$d) => $d['spec']['quality_threshold'] = 1.5,
            'spec.settings' => fn (array &$d) => $d['spec']['settings'] = 'nope',
            'spec.members.0.tool_allowlist' => fn (array &$d) => $d['spec']['members'][0]['tool_allowlist'] = 'web_search',
            'spec.members.0.tool_allowlist.0' => fn (array &$d) => $d['spec']['members'][0]['tool_allowlist'] = [str_repeat('t', 201)],
            'spec.members.0.max_steps' => fn (array &$d) => $d['spec']['members'][0]['max_steps'] = 0,
            'spec.members.0.max_credits' => fn (array &$d) => $d['spec']['members'][0]['max_credits'] = 'lots',
            'spec.members.0.model_override.model' => fn (array &$d) => $d['spec']['members'][0]['model_override'] = ['provider' => 'openai'],
            'spec.members.0.model_override.provider' => fn (array &$d) => $d['spec']['members'][0]['model_override'] = ['provider' => str_repeat('p', 65), 'model' => 'm'],
            'spec.coordinator' => fn (array &$d) => $d['spec']['coordinator'] = null,
            'spec.members.0.model_override must be null or a mapping' => fn (array &$d) => $d['spec']['members'][0]['model_override'] = [],
        ];

        foreach ($cases as $needle => $mutate) {
            $doc = $this->validDoc();
            $mutate($doc);
            $this->assertRejected($this->dump($doc), trim($needle));
        }
    }

    public function test_parse_rejects_more_than_fifty_members(): void
    {
        $doc = $this->validDoc();
        $member = $doc['spec']['members'][0];
        $doc['spec']['members'] = array_fill(0, 51, $member);

        $this->assertRejected($this->dump($doc), 'spec.members');
    }
}
