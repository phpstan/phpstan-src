<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\NullsafeCheck;
use PHPStan\Rules\ParameterClosureTypeHelper;
use PHPStan\Rules\PhpDoc\UnresolvableTypeHelper;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * Without bleeding edge, these rules report what they reported in 2.4.0.
 *
 * @extends RuleTestCase<CallCallablesRule>
 */
class CallCallablesRuleBleedingEdgeOffTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$ruleLevelHelper = new RuleLevelHelper(
			$reflectionProvider,
			checkNullables: true,
			checkThisOnly: false,
			checkUnionTypes: true,
			checkExplicitMixed: false,
			checkImplicitMixed: false,
			checkBenevolentUnionTypes: false,
			discoveringSymbolsTip: true,
		);
		return new CallCallablesRule(
			new FunctionCallParametersCheck(
				$ruleLevelHelper,
				new NullsafeCheck(),
				new UnresolvableTypeHelper(),
				new PropertyReflectionFinder(checkUnionReceiverMembers: false, checkStaticAccessThroughStrings: false),
				$reflectionProvider,
				self::getContainer()->getByType(ParameterClosureTypeHelper::class),
				checkArgumentTypes: true,
				checkArgumentsPassedByReference: true,
				checkExtraArguments: true,
				checkMissingTypehints: true,
			),
			$ruleLevelHelper,
			$reflectionProvider,
			reportMaybes: true,
			checkUnionReceiverMembers: false,
		);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testUnionReceiverFirstClassCallable(): void
	{
		$this->analyse([__DIR__ . '/data/union-receiver-first-class-callable.php'], []);
	}

	public function testBug12448(): void
	{
		$this->analyse([__DIR__ . '/data/bug-12448.php'], [
			[
				'Parameter #1 $ai|bi of callable (Closure(Bug12448\\AI): void)|(Closure(Bug12448\\BI): void) expects Bug12448\\AI|Bug12448\\BI, Bug12448\\CI@anonymous/tests/PHPStan/Rules/Functions/data/bug-12448.php:28 given.',
				28,
			],
		]);
	}

	public function testUnionOfCallablesParameter(): void
	{
		$this->analyse([__DIR__ . '/data/union-of-callables-parameter.php'], [
			[
				'Parameter #1 of callable callable(UnionOfCallablesParameter\\A): void expects UnionOfCallablesParameter\\A, UnionOfCallablesParameter\\B given.',
				22,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
