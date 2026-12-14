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
 * Without bleeding edge, which compares invariant type arguments by mutual subtyping
 * and so hides an ancestor whose type arguments are not resolved.
 *
 * @extends RuleTestCase<CallToFunctionParametersRule>
 */
class Bug15971Test extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$reflectionProvider = self::createReflectionProvider();
		return new CallToFunctionParametersRule(
			$reflectionProvider,
			new FunctionCallParametersCheck(
				new RuleLevelHelper(
					$reflectionProvider,
					checkNullables: true,
					checkThisOnly: false,
					checkUnionTypes: true,
					checkExplicitMixed: false,
					checkImplicitMixed: false,
					checkBenevolentUnionTypes: false,
					discoveringSymbolsTip: true,
				),
				new NullsafeCheck(),
				new UnresolvableTypeHelper(),
				new PropertyReflectionFinder(checkUnionReceiverMembers: true, checkStaticAccessThroughStrings: true),
				$reflectionProvider,
				self::getContainer()->getByType(ParameterClosureTypeHelper::class),
				checkArgumentTypes: true,
				checkArgumentsPassedByReference: true,
				checkExtraArguments: true,
				checkMissingTypehints: true,
			),
		);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15971(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15971.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15971Extends(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15971-extends.php'], [
			[
				'Parameter #1 $box of function Bug15971Extends\\takeStringBox expects Bug15971Extends\\Box<string>, Bug15971Extends\\BoxWrapper<Bug15971Extends\\IntBox> given.',
				46,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [];
	}

}
