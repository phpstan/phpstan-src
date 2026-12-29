<?php declare(strict_types = 1);

namespace PHPStan\Rules\Variables;

use PHPStan\Rules\NonStringableDynamicAccessCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<DefinedVariableRule>
 */
class DefinedVariableRuleTest extends RuleTestCase
{

	private bool $cliArgumentsVariablesRegistered;

	private bool $checkMaybeUndefinedVariables;

	private bool $checkNonStringableDynamicAccess = false;

	protected function getRule(): Rule
	{
		return new DefinedVariableRule(
			new NonStringableDynamicAccessCheck(
				new RuleLevelHelper(
					self::createReflectionProvider(),
					checkNullables: true,
					checkThisOnly: false,
					checkUnionTypes: true,
					checkExplicitMixed: false,
					checkImplicitMixed: false,
					checkBenevolentUnionTypes: false,
					discoveringSymbolsTip: true,
				),
				$this->checkNonStringableDynamicAccess,
			),
			$this->cliArgumentsVariablesRegistered,
			$this->checkMaybeUndefinedVariables,
		);
	}

	public static function dataLoopInitialAssignments(): array
	{
		return [
			[
				true,
				false,
				[],
			],
			[
				true,
				true,
				[],
			],
		];
	}

	/**
	 * @param list<array{0: string, 1: int, 2?: string}> $expectedErrors
	 */
	#[DataProvider('dataLoopInitialAssignments')]
	public function testLoopInitialAssignments(
		bool $polluteScopeWithLoopInitialAssignments,
		bool $checkMaybeUndefinedVariables,
		array $expectedErrors,
	): void
	{
		$this->cliArgumentsVariablesRegistered = false;
		$this->checkMaybeUndefinedVariables = $checkMaybeUndefinedVariables;
		$this->analyse([__DIR__ . '/data/loop-initial-assignments.php'], $expectedErrors);
	}

	public function testBug3601(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-3601.php'], []);
	}

	public function testBug1016(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-1016.php'], []);
	}

	public function testBug1016b(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-1016b.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug8142(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-8142.php'], []);
	}

	public function testBug8212(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-8212.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug9474(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-9474.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testEnum(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/defined-variables-enum.php'], []);
	}

	public function testBug5326(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-5326.php'], []);
	}

	public function testBug7718(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-7718.php'], []);
	}

	public function testBug5266(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-5266.php'], []);
	}

	public function testIsStringNarrowsCertainty(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/isstring-certainty.php'], [
			[
				'Variable $a might not be defined.',
				11,
			],
			[
				'Undefined variable: $a',
				19,
			],
		]);
	}

	public function testBug12364(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-12364.php'], [
			[
				'Variable $z might not be defined.',
				20,
			],
			[
				'Variable $z might not be defined.',
				23,
			],
		]);
	}

	public function testDiscussion10252(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/discussion-10252.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug10418(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-10418.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testPassByReferenceIntoNotNullable(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/pass-by-reference-into-not-nullable.php'], [
			[
				'Undefined variable: $three',
				32,
			],
		]);
	}

	public function testBug10228(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-10228.php'], []);
	}

	public function testBug9426(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-9426.php'], []);
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testPropertyHooks(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/property-hooks.php'], [
			[
				'Undefined variable: $val',
				16,
			],
			[
				'Undefined variable: $value',
				28,
			],
			[
				'Undefined variable: $val',
				43,
			],
			[
				'Undefined variable: $value',
				51,
			],
		]);
	}

	public function testDynamicAccess(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/dynamic-access.php'], [
			[
				'Undefined variable: $bar',
				15,
			],
			[
				'Undefined variable: $bar',
				18,
			],
			[
				'Undefined variable: $buz',
				18,
			],
			[
				'Undefined variable: $bar',
				38,
			],
			[
				'Undefined variable: $foo',
				41,
			],
			[
				'Undefined variable: $buz',
				44,
			],
			[
				'Undefined variable: $foo',
				45,
			],
			[
				'Undefined variable: $bar',
				46,
			],
			[
				'Undefined variable: $buz',
				49,
			],
			[
				'Variable $foo might not be defined.',
				50,
			],
			[
				'Variable $bar might not be defined.',
				51,
			],
		]);
	}

	public function testBug8719(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-8719.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug13353(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-13353.php'], []);
	}

	public function testBug13694(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-13694.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug5191(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-5191.php'], [
			[
				'Variable $pow might not be defined.',
				23,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug10909(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-10909.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug13981(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-13981.php'], [
			[
				'Undefined variable: $baseDir',
				34,
			],
			[
				'Variable $baseDir might not be defined.',
				46,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug7705(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-7705.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug12944(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-12944.php'], []);
	}

	#[DataProvider('dataBug11545')]
	public function testBug11545(bool $polluteScopeWithLoopInitialAssignments): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$errors = [];
		if (!$polluteScopeWithLoopInitialAssignments) {
			$errors[] = [
				'Variable $result might not be defined.',
				24,
			];
		}

		$this->analyse([__DIR__ . '/data/bug-11545.php'], $errors);
	}

	/** @return iterable<array{bool}> */
	public static function dataBug11545(): iterable
	{
		yield [true];
	}

	public function testBug13920(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;

		$this->analyse([__DIR__ . '/data/bug-13920.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug6833(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/../../Analyser/nsrt/bug-6833.php'], [
			[
				'Variable $file might not be defined.',
				69,
			],
			[
				'Variable $file might not be defined.',
				70,
			],
			[
				'Variable $file might not be defined.',
				96,
			],
			[
				'Variable $file might not be defined.',
				97,
			],
			[
				'Variable $file might not be defined.',
				134,
			],
			[
				'Variable $file might not be defined.',
				159,
			],
			[
				'Variable $file might not be defined.',
				160,
			],
			[
				'Variable $file might not be defined.',
				172,
			],
			[
				'Variable $file might not be defined.',
				173,
			],
			[
				'Variable $file might not be defined.',
				205,
			],
			[
				'Variable $file might not be defined.',
				206,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug9392(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-9392.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testNullsafeShortCircuitArgs(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/nullsafe-short-circuit-args.php'], [
			[
				'Variable $a might not be defined.',
				37,
			],
			[
				'Variable $b might not be defined.',
				43,
			],
			[
				'Variable $c might not be defined.',
				49,
			],
			[
				'Variable $d might not be defined.',
				55,
			],
			[
				'Variable $e might not be defined.',
				61,
			],
		]);
	}

	public function testBug14418(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-14418.php'], []);
	}

	public function testBug15727(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-15727.php'], []);
	}

	public function testVariableVariableName(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->checkNonStringableDynamicAccess = true;
		$this->analyse([__DIR__ . '/data/variable-variable-name.php'], [
			[
				'Variable variable name must be a string, but $this(VariableVariableName\Greeter) was given.',
				12,
			],
			[
				'Variable variable name must be a string, but array was given.',
				25,
			],
			[
				'Variable variable name must be a string, but object was given.',
				26,
			],
			[
				'Variable variable name must be a string, but $this(VariableVariableName\Greeter) was given.',
				27,
			],
		]);
	}

	public function testDeadCatch(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/dead-catch-defined-variable.php'], [
			[
				'Undefined variable: $undefined',
				22,
			],
		]);
	}

	public function testBug15725(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-15725.php'], [
			[
				'Variable $level might not be defined.',
				5,
			],
			[
				'Variable $other might not be defined.',
				10,
			],
			[
				'Variable $other might not be defined.',
				11,
			],
		]);
	}

	public function testBug1348(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/bug-1348.php'], [
			[
				'Undefined variable: $this',
				29,
			],
			[
				'Undefined variable: $this',
				40,
			],
			[
				'Undefined variable: $this',
				42,
			],
		]);
	}

	public function testConditionalGuardOverlappingOtherBranch(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/conditional-guard-overlapping-other-branch.php'], [
			[
				'Variable $x might not be defined.',
				21,
			],
			[
				'Variable $x might not be defined.',
				33,
			],
			[
				'Variable $x might not be defined.',
				46,
			],
			[
				'Variable $x might not be defined.',
				59,
			],
			[
				'Variable $x might not be defined.',
				74,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testNullsafeReceiverEffects(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/nullsafe-receiver-effects.php'], [
			[
				'Undefined variable: $a',
				40,
			],
			[
				'Variable $a might not be defined.',
				47,
			],
			[
				'Variable $name might not be defined.',
				53,
			],
			[
				'Undefined variable: $name',
				60,
			],
		]);
	}

	public function testAllowedUndefinedAfterOffset(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/variable-allowed-undefined-after-offset.php'], [
			[
				'Variable $array might not be defined.',
				13,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testOverlappingTypeIsNotProof(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/overlapping-type-is-not-proof.php'], [
			[
				'Variable $x might not be defined.',
				15,
			],
			[
				'Variable $x might not be defined.',
				26,
			],
			[
				'Variable $x might not be defined.',
				36,
			],
			[
				'Variable $x might not be defined.',
				47,
			],
			[
				'Variable $x might not be defined.',
				64,
			],
			[
				'Variable $x might not be defined.',
				84,
			],
			[
				'Variable $x might not be defined.',
				104,
			],
			[
				'Variable $x might not be defined.',
				121,
			],
			[
				'Variable $x might not be defined.',
				135,
			],
			[
				'Variable $x might not be defined.',
				152,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testRepeatedCondition(): void
	{
		$this->cliArgumentsVariablesRegistered = true;
		$this->checkMaybeUndefinedVariables = true;
		$this->analyse([__DIR__ . '/data/repeated-condition.php'], [
			[
				'Undefined variable: $x',
				23,
			],
			[
				'Variable $x might not be defined.',
				114,
			],
			[
				'Variable $x might not be defined.',
				125,
			],
			[
				'Variable $x might not be defined.',
				137,
			],
			[
				'Variable $x might not be defined.',
				147,
			],
		]);
	}

}
