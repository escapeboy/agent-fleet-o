<?php

namespace Tests\Unit\Domain\Agent;

use App\Domain\Agent\Support\AgentToolApprovalRuleValidator as RuleValidator;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class AgentToolApprovalRuleValidatorTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    private function passes(array $overrides): bool
    {
        $rule = array_merge(['arg' => 'amount', 'op' => 'eq', 'value' => 1], $overrides);

        return Validator::make(['rule' => $rule], RuleValidator::rules('rule'))->passes();
    }

    public function test_accepts_every_listed_op_transform_and_action(): void
    {
        foreach (['gt', 'gte', 'lt', 'lte', 'eq', 'neq', 'contains', 'matches', 'domain_not_in'] as $op) {
            $this->assertTrue($this->passes(['op' => $op]), $op);
        }
        foreach (['length', 'lower', 'upper', 'abs', 'int', 'float'] as $transform) {
            $this->assertTrue($this->passes(['transform' => $transform]), $transform);
        }
        foreach (['block', 'require_approval', 'require_justification', 'log_only'] as $action) {
            $this->assertTrue($this->passes(['action' => $action]), $action);
        }
        $this->assertSame(20, RuleValidator::MAX_RULES);
    }

    public function test_rejects_unknown_values(): void
    {
        $this->assertFalse($this->passes(['op' => 'between']));
        $this->assertFalse($this->passes(['transform' => 'reverse']));
        $this->assertFalse($this->passes(['action' => 'allow']));
        $this->assertFalse($this->passes(['arg' => '']));
        $this->assertFalse($this->passes(['reason' => str_repeat('a', 301)]));
    }

    public function test_detects_an_invalid_regex(): void
    {
        $this->assertTrue(RuleValidator::hasInvalidRegex(['op' => 'matches', 'value' => '/(/']));
        $this->assertTrue(RuleValidator::hasInvalidRegex(['op' => 'matches', 'value' => 5]));
        $this->assertFalse(RuleValidator::hasInvalidRegex(['op' => 'matches', 'value' => '/a+/']));
        $this->assertFalse(RuleValidator::hasInvalidRegex(['op' => 'eq', 'value' => '/(/']));
    }

    public function test_normalize_fills_the_action_drops_nulls_and_keeps_a_null_value(): void
    {
        $this->assertSame(
            [['arg' => 'a', 'op' => 'eq', 'value' => null, 'action' => 'require_approval']],
            RuleValidator::normalize([['arg' => 'a', 'op' => 'eq', 'value' => null, 'transform' => null, 'reason' => null]]),
        );
    }
}
