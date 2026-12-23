<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\NonStringableDynamicAccessCheck;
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
 * @extends RuleTestCase<CallMethodsRule>
 */
class CallMethodsRuleBleedingEdgeOffTest extends RuleTestCase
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
		return new CallMethodsRule(
			new MethodCallCheck(
				$reflectionProvider,
				$ruleLevelHelper,
				checkFunctionNameCase: true,
				reportMagicMethods: true,
				checkUnionReceiverMembers: false,
			),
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
			new NonStringableDynamicAccessCheck($ruleLevelHelper, true),
			checkUnionReceiverMembers: false,
		);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testUnionReceiverMembers(): void
	{
		$this->analyse([__DIR__ . '/data/union-receiver-members-off.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug9664(): void
	{
		$this->analyse([__DIR__ . '/data/bug-9664.php'], [
			[
				'Parameter #1 $foo of method Bug9664\\Entity1::setFoo() expects string, null given.',
				24,
			],
		]);
	}

	public function testUnionReceiverGenericParameter(): void
	{
		$this->analyse([__DIR__ . '/data/union-receiver-generic-parameter.php'], []);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testIntersectionMemberSignatures(): void
	{
		$this->analyse([__DIR__ . '/data/intersection-member-signatures.php'], [
			[
				'Method IntersectionMemberSignatures\\CreateHook<IntersectionMemberSignatures\\Entity>::process() invoked with 1 parameter, 2 required.',
				50,
			],
			[
				'Method IntersectionMemberSignatures\\CreateHook<IntersectionMemberSignatures\\Entity>::process() invoked with 0 parameters, 2 required.',
				52,
			],
			[
				'Method IntersectionMemberSignatures\\CreateHook<IntersectionMemberSignatures\\Entity>::process() invoked with 1 parameter, 2 required.',
				53,
			],
			[
				'Parameter #1 $entity of method IntersectionMemberSignatures\\CreateHook<IntersectionMemberSignatures\\Entity>::process() expects IntersectionMemberSignatures\\Entity, IntersectionMemberSignatures\\CreateParams given.',
				53,
			],
			[
				'Parameter #1 $value of method IntersectionMemberSignatures\\TakesInt::take() expects int, string given.',
				69,
			],
			[
				'Parameter #1 $value of method IntersectionMemberSignatures\\TakesInt::take() expects int, float given.',
				70,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14661(): void
	{
		$this->analyse([__DIR__ . '/data/bug-14661.php'], [
			[
				'Unknown parameter $target in call to method Bug14661\\A::mixedOrder().',
				35,
			],
		]);
	}

	public function testUnionMemberVisibility(): void
	{
		$this->analyse([__DIR__ . '/data/union-member-visibility.php'], [
			[
				'Call to private method m() of class UnionMemberVisibilityMethods\\A.',
				61,
			],
		]);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15795(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15795.php'], []);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
