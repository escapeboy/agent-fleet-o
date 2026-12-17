<?php

namespace App\Domain\Agent\Services;

use App\Domain\Agent\Models\Agent;
use InvalidArgumentException;

/**
 * Opt-in per-agent egress allowlist, stored in agents.config.egress_allowlist.
 *
 * Missing key = no restriction. Present list = only those hosts are reachable
 * ([] denies everything). Entries are hostnames or "*.domain" wildcards.
 */
final class AgentEgressPolicy
{
    public const CONFIG_KEY = 'egress_allowlist';

    public const MAX_ENTRIES = 100;

    private const HOST_PATTERN = '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/';

    /**
     * @param  array<int|string, mixed>  $entries
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public static function normalize(array $entries): array
    {
        $result = [];

        foreach (array_values($entries) as $index => $entry) {
            if (! is_string($entry)) {
                throw new InvalidArgumentException("entry {$index} must be a string");
            }

            $value = strtolower(trim($entry));
            $host = str_starts_with($value, '*.') ? substr($value, 2) : $value;

            if ($host === '' || preg_match(self::HOST_PATTERN, $host) !== 1) {
                throw new InvalidArgumentException("invalid entry '{$entry}' at index {$index}: use a hostname or '*.domain'");
            }

            if (! in_array($value, $result, true)) {
                $result[] = $value;
            }
        }

        return $result;
    }

    /**
     * @return list<string>|null null = no egress policy for this agent
     */
    public static function forAgent(?Agent $agent): ?array
    {
        if ($agent === null) {
            return null;
        }

        $config = $agent->config;
        if (! is_array($config) || ! array_key_exists(self::CONFIG_KEY, $config) || ! is_array($config[self::CONFIG_KEY])) {
            return null;
        }

        $list = [];
        foreach ($config[self::CONFIG_KEY] as $entry) {
            if (is_string($entry)) {
                $list[] = $entry;
            }
        }

        return $list;
    }

    /**
     * @param  list<string>  $allowlist
     */
    public static function allowsHost(array $allowlist, string $host): bool
    {
        $host = strtolower($host);

        foreach ($allowlist as $entry) {
            $entry = strtolower($entry);

            if (str_starts_with($entry, '*.')) {
                if (str_ends_with($host, substr($entry, 1))) {
                    return true;
                }
            } elseif ($entry === $host) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $allowlist
     */
    public static function allowsUrl(array $allowlist, string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return false;
        }

        return self::allowsHost($allowlist, $host);
    }

    public static function denialMessage(string $host): string
    {
        return "Error: blocked by egress policy — host '{$host}' is not in this agent's allowed domains.";
    }
}
