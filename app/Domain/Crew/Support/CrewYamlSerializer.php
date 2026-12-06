<?php

namespace App\Domain\Crew\Support;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewMemberRole;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use BackedEnum;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Crew-as-code: turns a crew and its internal members into a portable YAML
 * document and strictly parses such a document back into a normalized array.
 *
 * Agents are referenced by slug (falling back to the name when the slug is
 * empty). Ids, team, user, status and the crew slug are never part of the
 * document — they are not portable between teams. External members are
 * skipped and only counted.
 */
final class CrewYamlSerializer
{
    public const API_VERSION = 'fleetq.io/v1';

    public const KIND = 'Crew';

    public const MAX_BYTES = 65536;

    public const MAX_MEMBERS = 50;

    private const TOP_LEVEL_KEYS = ['apiVersion', 'kind', 'metadata', 'spec'];

    private const METADATA_KEYS = ['name', 'description'];

    private const SPEC_KEYS = ['process_type', 'max_task_iterations', 'quality_threshold', 'settings', 'coordinator', 'qa', 'members'];

    private const AGENT_REF_KEYS = ['agent'];

    private const MEMBER_KEYS = ['agent', 'role', 'sort_order', 'tool_allowlist', 'max_steps', 'max_credits', 'model_override'];

    private const MODEL_OVERRIDE_KEYS = ['provider', 'model'];

    /**
     * @return array{yaml: string, skipped_external_members: int}
     */
    public function serialize(Crew $crew): array
    {
        $members = [];
        $skipped = 0;

        /** @var iterable<CrewMember> $crewMembers */
        $crewMembers = $crew->members;
        foreach ($crewMembers as $member) {
            if ($member->isExternal()) {
                $skipped++;

                continue;
            }

            $config = $member->getAttribute('config');
            $allowlist = is_array($config) ? ($config['tool_allowlist'] ?? []) : [];

            /** @var Agent|null $agent */
            $agent = $member->agent;

            $members[] = [
                'agent' => $this->agentRef($agent),
                'role' => $this->enumValue($member->getAttribute('role')),
                'sort_order' => (int) $member->sort_order,
                'tool_allowlist' => array_values(array_map('strval', (array) $allowlist)),
                'max_steps' => $member->max_steps,
                'max_credits' => $member->max_credits,
                'model_override' => $member->model_override,
            ];
        }

        $qaAgentId = $crew->getAttribute('qa_agent_id');
        $soloMode = $qaAgentId === null || $qaAgentId === $crew->getAttribute('coordinator_agent_id');
        $settings = $crew->getAttribute('settings');

        /** @var Agent|null $coordinator */
        $coordinator = $crew->coordinator;
        /** @var Agent|null $qa */
        $qa = $crew->qaAgent;

        $doc = [
            'apiVersion' => self::API_VERSION,
            'kind' => self::KIND,
            'metadata' => [
                'name' => $crew->name,
                'description' => $crew->description,
            ],
            'spec' => [
                'process_type' => $this->enumValue($crew->getAttribute('process_type')),
                'max_task_iterations' => (int) $crew->max_task_iterations,
                'quality_threshold' => (float) $crew->quality_threshold,
                'settings' => is_array($settings) ? $settings : [],
                'coordinator' => ['agent' => $this->agentRef($coordinator)],
                'qa' => $soloMode ? null : ['agent' => $this->agentRef($qa)],
                'members' => $members,
            ],
        ];

        return [
            'yaml' => Yaml::dump($doc, 10, 2, Yaml::DUMP_NULL_AS_TILDE | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE),
            'skipped_external_members' => $skipped,
        ];
    }

    /**
     * @return array{
     *     name: ?string,
     *     description: ?string,
     *     process_type: CrewProcessType,
     *     max_task_iterations: int,
     *     quality_threshold: float,
     *     settings: array<string, mixed>,
     *     coordinator: string,
     *     qa: ?string,
     *     members: list<array{agent: string, role: CrewMemberRole, sort_order: int, tool_allowlist: list<string>, max_steps: ?int, max_credits: ?int, model_override: array{provider: string, model: string}|null}>
     * }
     *
     * @throws ValidationException
     */
    public function parse(string $yaml): array
    {
        if (strlen($yaml) > self::MAX_BYTES) {
            $this->fail('The YAML document is too large (max 64 KB).');
        }

        try {
            $doc = Yaml::parse($yaml);
        } catch (ParseException $e) {
            $this->fail('Invalid YAML: '.$e->getMessage());
        }

        if (! $this->isMapping($doc) || $doc === []) {
            $this->fail('The YAML document must be a mapping with apiVersion, kind, metadata and spec.');
        }

        $this->rejectUnknownKeys($doc, self::TOP_LEVEL_KEYS, '');

        if (($doc['apiVersion'] ?? null) !== self::API_VERSION) {
            $this->fail('apiVersion must be "'.self::API_VERSION.'".');
        }
        if (($doc['kind'] ?? null) !== self::KIND) {
            $this->fail('kind must be "'.self::KIND.'".');
        }

        [$name, $description] = $this->parseMetadata($doc['metadata'] ?? null);

        $spec = $doc['spec'] ?? null;
        if (! $this->isMapping($spec)) {
            $this->fail('spec must be a mapping.');
        }
        $this->rejectUnknownKeys($spec, self::SPEC_KEYS, 'spec.');

        $coordinator = $this->parseAgentRef($spec['coordinator'] ?? null, 'spec.coordinator', false);
        $qa = $this->parseAgentRef($spec['qa'] ?? null, 'spec.qa', true);

        $settings = $spec['settings'] ?? null;
        if ($settings !== null && ! $this->isMapping($settings)) {
            $this->fail('spec.settings must be a mapping.');
        }

        $rawMembers = $spec['members'] ?? [];
        if (! is_array($rawMembers) || ! array_is_list($rawMembers)) {
            $this->fail('spec.members must be a list.');
        }
        if (count($rawMembers) > self::MAX_MEMBERS) {
            $this->fail('spec.members may not contain more than '.self::MAX_MEMBERS.' members.');
        }
        foreach ($rawMembers as $i => $member) {
            if (! $this->isMapping($member)) {
                $this->fail("spec.members.{$i} must be a mapping.");
            }
            $this->rejectUnknownKeys($member, self::MEMBER_KEYS, "spec.members.{$i}.");
            $override = $member['model_override'] ?? null;
            if ($override !== null) {
                if (! $this->isMapping($override) || $override === []) {
                    $this->fail("spec.members.{$i}.model_override must be null or a mapping with provider and model.");
                }
                $this->rejectUnknownKeys($override, self::MODEL_OVERRIDE_KEYS, "spec.members.{$i}.model_override.");
            }
        }

        $roles = implode(',', array_map(fn (CrewMemberRole $r) => $r->value, CrewMemberRole::cases()));
        $processTypes = implode(',', array_map(fn (CrewProcessType $p) => $p->value, CrewProcessType::cases()));

        $validator = Validator::make([
            'process_type' => $spec['process_type'] ?? null,
            'max_task_iterations' => $spec['max_task_iterations'] ?? null,
            'quality_threshold' => $spec['quality_threshold'] ?? null,
            'members' => $rawMembers,
        ], [
            'process_type' => ['required', 'string', 'in:'.$processTypes],
            'max_task_iterations' => ['required', 'integer:strict', 'min:1', 'max:20'],
            'quality_threshold' => ['required', 'numeric', 'min:0', 'max:1'],
            'members' => ['present', 'array', 'list', 'max:'.self::MAX_MEMBERS],
            'members.*.agent' => ['required', 'string', 'max:255'],
            'members.*.role' => ['required', 'string', 'in:'.$roles],
            'members.*.sort_order' => ['nullable', 'integer:strict', 'min:0'],
            'members.*.tool_allowlist' => ['nullable', 'array', 'list'],
            'members.*.tool_allowlist.*' => ['string', 'max:200'],
            'members.*.max_steps' => ['nullable', 'integer:strict', 'min:1'],
            'members.*.max_credits' => ['nullable', 'integer:strict', 'min:1'],
            'members.*.model_override.provider' => ['required_with:members.*.model_override', 'string', 'max:64'],
            'members.*.model_override.model' => ['required_with:members.*.model_override', 'string', 'max:128'],
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $key = (string) ($errors->keys()[0] ?? 'spec');
            $this->fail('Invalid value for spec.'.$key.': '.$errors->first($key));
        }

        $members = [];
        foreach ($rawMembers as $i => $member) {
            $override = $member['model_override'] ?? null;
            $members[] = [
                'agent' => trim((string) $member['agent']),
                'role' => CrewMemberRole::from((string) $member['role']),
                'sort_order' => isset($member['sort_order']) ? (int) $member['sort_order'] : $i,
                'tool_allowlist' => array_values(array_map('strval', (array) ($member['tool_allowlist'] ?? []))),
                'max_steps' => isset($member['max_steps']) ? (int) $member['max_steps'] : null,
                'max_credits' => isset($member['max_credits']) ? (int) $member['max_credits'] : null,
                'model_override' => is_array($override)
                    ? ['provider' => (string) $override['provider'], 'model' => (string) $override['model']]
                    : null,
            ];
        }

        usort($members, fn (array $a, array $b) => $a['sort_order'] <=> $b['sort_order']);

        /** @var array<string, mixed> $settings */
        $settings = $settings ?? [];

        return [
            'name' => $name,
            'description' => $description,
            'process_type' => CrewProcessType::from((string) $spec['process_type']),
            'max_task_iterations' => (int) $spec['max_task_iterations'],
            'quality_threshold' => (float) $spec['quality_threshold'],
            'settings' => $settings,
            'coordinator' => (string) $coordinator,
            'qa' => $qa,
            'members' => $members,
        ];
    }

    private function enumValue(mixed $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    private function agentRef(?Agent $agent): string
    {
        if ($agent === null) {
            return '';
        }

        $slug = (string) ($agent->slug ?? '');

        return $slug !== '' ? $slug : (string) $agent->name;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function parseMetadata(mixed $metadata): array
    {
        if ($metadata === null) {
            return [null, null];
        }
        if (! $this->isMapping($metadata)) {
            $this->fail('metadata must be a mapping.');
        }
        $this->rejectUnknownKeys($metadata, self::METADATA_KEYS, 'metadata.');

        $rawName = $metadata['name'] ?? null;
        if ($rawName !== null && (! is_string($rawName) || mb_strlen($rawName) > 255)) {
            $this->fail('metadata.name must be a string of at most 255 characters.');
        }

        $rawDescription = $metadata['description'] ?? null;
        if ($rawDescription !== null && (! is_string($rawDescription) || mb_strlen($rawDescription) > 5000)) {
            $this->fail('metadata.description must be a string of at most 5000 characters.');
        }

        return [
            is_string($rawName) && trim($rawName) !== '' ? trim($rawName) : null,
            is_string($rawDescription) && trim($rawDescription) !== '' ? $rawDescription : null,
        ];
    }

    private function parseAgentRef(mixed $value, string $path, bool $nullable): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (! $this->isMapping($value)) {
            $this->fail($path.' must be a mapping with an agent key.');
        }
        $this->rejectUnknownKeys($value, self::AGENT_REF_KEYS, $path.'.');

        $agent = $value['agent'] ?? null;
        if (! is_string($agent) || trim($agent) === '' || mb_strlen($agent) > 255) {
            $this->fail($path.'.agent must be a non-empty string of at most 255 characters.');
        }

        return trim($agent);
    }

    /**
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private function isMapping(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $allowed
     */
    private function rejectUnknownKeys(array $data, array $allowed, string $prefix): void
    {
        $unknown = array_diff(array_map('strval', array_keys($data)), $allowed);
        if ($unknown !== []) {
            $this->fail('Unknown key '.$prefix.implode(', '.$prefix, $unknown).'. Allowed: '.implode(', ', $allowed).'.');
        }
    }

    /**
     * @throws ValidationException
     */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['yamlImport' => $message]);
    }
}
