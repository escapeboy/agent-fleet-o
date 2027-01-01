<?php

namespace App\Domain\Agent\Support;

use App\Domain\Credential\Services\SecretRedactor;

/**
 * Turns two agent config snapshots into display rows, with secrets redacted.
 */
class AgentConfigDiffPresenter
{
    private const VALUE_LIMIT = 5000;

    /**
     * Covers the names SecretRedactor treats as secret in .env and JSON text.
     * "token" but not "tokens", so limits such as max_tokens stay visible.
     */
    private const SECRET_KEY = '/passw(?:or)?d|passphrase|secret|token(?!s)|api[_-]?key|private[_-]?key|access[_-]?key|[_-]key$|credential|authorization|(?:^|[_-])(?:auth|pwd)(?:$|[_-])/i';

    /**
     * Rows for the values that differ. Keys absent from $before are skipped: a
     * rollback does not touch them.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>|null  $keys  Limit the rows to these keys.
     * @return list<array{label: string, before: string, after: string, beforeTruncated: bool, afterTruncated: bool, secretChanged: bool}>
     */
    public function diff(array $before, array $after, ?array $keys = null): array
    {
        $rows = [];

        foreach ($keys ?? array_keys($before) as $key) {
            if (! array_key_exists($key, $before)) {
                continue;
            }

            $old = $before[$key];
            $new = $after[$key] ?? null;

            if ($key !== 'config') {
                $rows[] = $this->row($key, $key, $old, $new);

                continue;
            }

            $old = is_array($old) ? $old : [];
            $new = is_array($new) ? $new : [];
            $configKeys = array_keys($old + $new);
            sort($configKeys, SORT_STRING);

            foreach ($configKeys as $configKey) {
                $rows[] = $this->row("config: {$configKey}", (string) $configKey, $old[$configKey] ?? null, $new[$configKey] ?? null);
            }
        }

        return array_values(array_filter($rows));
    }

    /**
     * Fingerprint of the given values, independent of associative key order.
     *
     * @param  array<string, mixed>  $values
     */
    public function hash(array $values): string
    {
        return hash('sha256', serialize($this->normalize($values)));
    }

    /**
     * @return array{label: string, before: string, after: string, beforeTruncated: bool, afterTruncated: bool, secretChanged: bool}|null
     */
    private function row(string $label, string $key, mixed $before, mixed $after): ?array
    {
        $before = $this->normalize($before);
        $after = $this->normalize($after);

        // Compared before redaction, so a changed secret still counts.
        if ($before === $after) {
            return null;
        }

        [$beforeText, $beforeRedacted] = $this->present($key, $before);
        [$afterText, $afterRedacted] = $this->present($key, $after);

        return [
            'label' => $label,
            'before' => mb_substr($beforeText, 0, self::VALUE_LIMIT),
            'after' => mb_substr($afterText, 0, self::VALUE_LIMIT),
            'beforeTruncated' => mb_strlen($beforeText) > self::VALUE_LIMIT,
            'afterTruncated' => mb_strlen($afterText) > self::VALUE_LIMIT,
            'secretChanged' => $beforeText === $afterText && ($beforeRedacted || $afterRedacted),
        ];
    }

    /** jsonb keeps neither object key order nor the ".0" of a whole float. */
    private function normalize(mixed $value): mixed
    {
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (int) $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        $value = array_map($this->normalize(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * @return array{0: string, 1: bool} Display text and whether something was redacted.
     */
    private function present(string $key, mixed $value): array
    {
        try {
            $clean = $this->redact($key, $value);
        } catch (\Throwable $e) {
            report($e);

            return [SecretRedactor::FAILED, false];
        }

        $text = match (true) {
            $clean === null, $clean === '' => 'Not set',
            // Not the same as unset: an empty egress_allowlist denies all hosts, an unset one allows all.
            $clean === [] => 'Empty list',
            is_bool($clean) => $clean ? 'Yes' : 'No',
            is_array($clean) => (string) json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            default => (string) $clean,
        };

        return [$text, $clean !== $value];
    }

    private function redact(string $key, mixed $value): mixed
    {
        if ($value !== null && $value !== '' && $value !== [] && preg_match(self::SECRET_KEY, $key)) {
            return SecretRedactor::PLACEHOLDER;
        }

        if (! is_array($value)) {
            return app(SecretRedactor::class)->redact($value);
        }

        foreach ($value as $childKey => $child) {
            $value[$childKey] = $this->redact((string) $childKey, $child);
        }

        return $value;
    }
}
