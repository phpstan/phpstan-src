<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<FunctionConditionalReturnTypeRule>
 */
class FunctionConditionalReturnTypeRuleTest extends RuleTestCase
{

	private bool $checkConditionalParameterTypes = false;

	protected function getRule(): Rule
	{
		return new FunctionConditionalReturnTypeRule(new ConditionalReturnTypeRuleHelper($this->checkConditionalParameterTypes));
	}

	public function testConditionalParameterType(): void
	{
		$this->analyse([__DIR__ . '/data/conditional-parameter-type.php'], [
			[
				'Conditional return type references unknown parameter $j.',
				8,
			],
			[
				'Conditional return type uses subject type int which is not part of PHPDoc @template tags.',
				15,
			],
			[
				'Condition "int is int" in conditional return type is always true.',
				22,
			],
			[
				'Condition "int is int" in conditional return type is always true.',
				62,
			],
			[
				'Condition "int is int" in conditional return type is always true.',
				62,
			],
		]);
	}

	public function testConditionalParameterTypeChecked(): void
	{
		$this->checkConditionalParameterTypes = true;
		$this->analyse([__DIR__ . '/data/conditional-parameter-type.php'], [
			[
				'Conditional type in PHPDoc tag @param for parameter $a references unknown parameter $j.',
				8,
			],
			[
				'Conditional type in PHPDoc tag @param for parameter $a uses subject type int which is not part of PHPDoc @template tags.',
				15,
			],
			[
				'Condition "int is int" in conditional type in PHPDoc tag @param for parameter $a is always true.',
				22,
			],
			[
				'Condition "int is int" in conditional return type is always true.',
				62,
			],
			[
				'Condition "int is int" in conditional type in PHPDoc tag @param for parameter $a is always true.',
				62,
			],
		]);
	}

	public function testRule(): void
	{
		require_once __DIR__ . '/data/function-conditional-return-type.php';
		$this->analyse([__DIR__ . '/data/function-conditional-return-type.php'], [
			[
				'Conditional return type uses subject type stdClass which is not part of PHPDoc @template tags.',
				37,
			],
			[
				'Conditional return type references unknown parameter $j.',
				45,
			],
			[
				'Condition "int is int" in conditional return type is always true.',
				53,
			],
			[
				'Condition "T of int is int" in conditional return type is always true.',
				63,
			],
			[
				'Condition "T of int is int" in conditional return type is always true.',
				73,
			],
			[
				'Condition "int is not int" in conditional return type is always false.',
				81,
			],
			[
				'Condition "int is string" in conditional return type is always false.',
				89,
			],
			[
				'Condition "T of int is string" in conditional return type is always false.',
				99,
			],
			[
				'Condition "T of int is string" in conditional return type is always false.',
				109,
			],
			[
				'Condition "int is not string" in conditional return type is always true.',
				117,
			],
		]);
	}

	public function testBug8609(): void
	{
		$this->analyse([__DIR__ . '/data/bug-8609-function.php'], []);
	}

	public function testCallableTypePredicate(): void
	{
		$this->analyse([__DIR__ . '/data/callable-type-predicate-rule.php'], [
			[
				'Conditional return type references unknown parameter $valeu.',
				16,
			],
			[
				'Condition "int is int" in conditional return type is always true.',
				24,
			],
			[
				'Conditional return type references unknown parameter $value.',
				32,
			],
		]);
	}

}
