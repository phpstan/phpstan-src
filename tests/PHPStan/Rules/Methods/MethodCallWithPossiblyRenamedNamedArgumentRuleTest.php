<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\Php\PhpClassReflectionExtension;
use PHPStan\Rules\FunctionCallParametersCheck;
use PHPStan\Rules\NonStringableDynamicAccessCheck;
use PHPStan\Rules\NullsafeCheck;
use PHPStan\Rules\ParameterClosureTypeHelper;
use PHPStan\Rules\PhpDoc\OverridingAssertsCheck;
use PHPStan\Rules\PhpDoc\UnresolvableTypeHelper;
use PHPStan\Rules\Properties\PropertyReflectionFinder;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<CompositeRule>
 */
#[RequiresPhp('>= 8.0.0')]
class MethodCallWithPossiblyRenamedNamedArgumentRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		$ruleLevelHelper = new RuleLevelHelper($reflectionProvider, checkNullables: true, checkThisOnly: false, checkUnionTypes: true, checkExplicitMixed: true, checkImplicitMixed: false, checkBenevolentUnionTypes: false, discoveringSymbolsTip: true);
		$phpVersion = self::getContainer()->getByType(PhpVersion::class);
		$phpClassReflectionExtension = self::getContainer()->getByType(PhpClassReflectionExtension::class);

		// @phpstan-ignore argument.type
		return new CompositeRule([
			new CallMethodsRule(
				new MethodCallCheck($reflectionProvider, $ruleLevelHelper, true, true, true),
				new FunctionCallParametersCheck($ruleLevelHelper, new NullsafeCheck(), new UnresolvableTypeHelper(), new PropertyReflectionFinder(checkUnionReceiverMembers: true, checkStaticAccessThroughStrings: true), $reflectionProvider, self::getContainer()->getByType(ParameterClosureTypeHelper::class), true, true, true, true),
				new NonStringableDynamicAccessCheck($ruleLevelHelper, true),
				true,
			),
			new OverridingMethodRule(
				$phpVersion,
				new MethodSignatureRule(new ParentMethodHelper($phpClassReflectionExtension), true, true, true, new OverridingAssertsCheck(), false),
				false,
				new MethodParameterComparisonHelper($phpVersion),
				new MethodVisibilityComparisonHelper(),
				new MethodPrototypeFinder($phpVersion, $phpClassReflectionExtension),
				new OverridingMethodCheck(),
				false,
				true,
			),
			new MethodCallWithPossiblyRenamedNamedArgumentRule($reflectionProvider),
		]);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/named-argument-renamed-parameter.php'], [
			[
				'Call to NamedArgumentRenamedParameter\Foo::doFoo() uses named argument for parameter $a, but NamedArgumentRenamedParameter\Bar renames it to $b.',
				25,
			],
		]);
	}

	public function testBug7434(): void
	{
		$this->analyse([__DIR__ . '/data/bug-7434.php'], [
			[
				'Call to Bug7434\Contract::method() uses named argument for parameter $val, but Bug7434\ImplementationWithDifferentName renames it to $wrong.',
				28,
			],
		]);
	}

	public function testBug15803(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15803.php'], [
			[
				'Call to Bug15803\\AbstractView::add() uses named argument for parameter $object, but Bug15803\\Menu renames it to $seed.',
				40,
			],
		]);
	}

}
