<?php

namespace App\Domain\Skill\Services;

use App\Infrastructure\AI\Guardrails\ScannerRegistry;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Warn-only scan of the text an imported skill brings with it: instruction
 * override and prompt-leak phrases, plus hidden and bidirectional-control
 * characters. Pattern-based, so no findings does not prove a skill is safe.
 */
class SkillImportScanner
{
    private const EXCERPT_LENGTH = 120;

    private const BIDI_ID = 'bidi_controls';

    private const BIDI_PATTERN = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    private const RULE_ID = 'jailbreak-ignore-previous';

    /**
     * Characters that render as nothing: format characters, variation selectors,
     * fillers and the tag block. They must never appear raw in an excerpt.
     */
    private const HIDDEN_PATTERN = '/[\p{Cf}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0000}-\x{E0FFF}]/u';

    public function __construct(private readonly ScannerRegistry $scanners) {}

    /**
     * At most one finding per check and field.
     *
     * @param  array<string, string>  $fields  field name => text
     * @return list<array{field: string, scanner: string, severity: string, excerpt: string}>
     */
    public function scan(array $fields): array
    {
        $findings = [];

        foreach ($fields as $field => $text) {
            $scrubbed = mb_scrub($text);
            // A hidden character inside a word, or a non-ASCII space (which \s in the
            // phrase patterns does not match), must not defeat a phrase match.
            $plain = preg_replace([self::HIDDEN_PATTERN, '/\p{Z}/u'], ['', ' '], $scrubbed) ?? $scrubbed;

            $checks = [
                'invisible_chars' => fn (): ?array => $this->registryCheck('invisible_chars', $text, ['allow_text_marks' => true]),
                self::BIDI_ID => fn (): ?array => $this->bidiCheck($scrubbed),
                'prompt_injection' => fn (): ?array => $this->registryCheck('prompt_injection', $plain),
                self::RULE_ID => fn (): ?array => $this->ruleCheck($plain),
            ];

            foreach ($checks as $id => $check) {
                try {
                    $hit = $check();
                } catch (Throwable $e) {
                    Log::warning('SkillImportScanner: scanner failed', [
                        'scanner' => $id,
                        'exception' => $e::class,
                    ]);

                    continue;
                }

                if ($hit !== null) {
                    $findings[] = [
                        'field' => $field,
                        'scanner' => $id,
                        'severity' => $hit[0],
                        'excerpt' => $this->excerpt($hit[1]),
                    ];
                }
            }
        }

        return $findings;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: string, 1: string}|null severity and raw snippet
     */
    private function registryCheck(string $key, string $text, array $options = []): ?array
    {
        foreach ($this->scanners->only([$key], [$key => $options]) as $scanner) {
            $hit = $scanner->scan($text, 'input');

            if ($hit !== null) {
                return [$hit->severity, $hit->snippet];
            }
        }

        return null;
    }

    /**
     * The tolerant invisible-character scan ignores bidi overrides and isolates.
     *
     * @return array{0: string, 1: string}|null
     */
    private function bidiCheck(string $text): ?array
    {
        if (preg_match(self::BIDI_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return ['high', mb_strcut($text, max(0, $matches[0][1] - 20), self::EXCERPT_LENGTH)];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function ruleCheck(string $text): ?array
    {
        $rule = collect((array) config('ai_safety.rules', []))->firstWhere('id', self::RULE_ID);

        if ($rule === null || preg_match((string) $rule['pattern'], $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return [(string) ($rule['severity'] ?? 'medium'), mb_strcut($text, max(0, $matches[0][1] - 20), self::EXCERPT_LENGTH)];
    }

    private function excerpt(string $snippet): string
    {
        $snippet = mb_scrub($snippet);
        $visible = preg_replace_callback(
            self::HIDDEN_PATTERN,
            static fn (array $m): string => sprintf('[U+%04X]', mb_ord($m[0])),
            $snippet,
        ) ?? '';

        return mb_substr(preg_replace('/\s+/u', ' ', $visible) ?? '', 0, self::EXCERPT_LENGTH);
    }
}
