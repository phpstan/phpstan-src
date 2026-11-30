<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Rules\Functions\MissingFunctionParameterTypehintRule;
use PHPStan\Rules\Functions\MissingFunctionReturnTypehintRule;
use PHPStan\Rules\Methods\MissingImplementedMethodReturnTypehintRule;
use PHPStan\Rules\Methods\MissingMethodReturnTypehintRule;
use PHPStan\Rules\TooWideTypehints\OverridableMemberHelper;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use function sort;
use function sprintf;
use function str_replace;

/**
 * Fixes of missing return types for the PHP version set by the configuration file of each subclass.
 *
 * @extends RuleTestCase<CompositeRule>
 */
abstract class MissingReturnTypeFixTestCase extends RuleTestCase
{

	/** @var 'open'|'closed' */
	private string $projectType = 'open';

	private bool $reportMissingParameterTypes = false;

	abstract protected static function getPhpVersionSuffix(): string;

	protected function getRule(): Rule
	{
		$missingTypehintCheck = self::getContainer()->getByType(MissingTypehintCheck::class);
		$fixer = self::getContainer()->getByType(MissingReturnTypeFixer::class);
		$overridableMemberHelper = new OverridableMemberHelper($this->projectType);

		$rules = [
			new MissingFunctionReturnTypehintRule($missingTypehintCheck, $fixer),
			new MissingMethodReturnTypehintRule($missingTypehintCheck, $fixer, $overridableMemberHelper),
			new MissingImplementedMethodReturnTypehintRule($missingTypehintCheck, $fixer, $overridableMemberHelper),
			new MissingReturnTypeFixRule(
				$fixer,
				$overridableMemberHelper,
				self::getContainer()->getByType(TypeStringResolver::class),
				self::createReflectionProvider(),
				self::getContainer()->getService('defaultAnalysisParser'),
			),
		];
		if ($this->reportMissingParameterTypes) {
			// errors on the function line for the ignore tags in the PHPDoc to match
			$rules[] = new MissingFunctionParameterTypehintRule($missingTypehintCheck);
		}

		// @phpstan-ignore argument.type
		return new CompositeRule($rules);
	}

	public function testFunctions(): void
	{
		$this->fix(__DIR__ . '/data/fix-missing-return-type/functions.php', $this->getFixedFile('functions'));
	}

	public function testFunctionsWithIgnores(): void
	{
		$this->reportMissingParameterTypes = true;
		$this->fix(__DIR__ . '/data/fix-missing-return-type/functions-with-ignores.php', $this->getFixedFile('functions-with-ignores'));
	}

	public function testMethodsInOpenProject(): void
	{
		$this->fix(__DIR__ . '/data/fix-missing-return-type/methods.php', $this->getFixedFile('methods-open-project'));
	}

	public function testMethodsInClosedProject(): void
	{
		$this->projectType = 'closed';
		$this->fix(__DIR__ . '/data/fix-missing-return-type/methods.php', $this->getFixedFile('methods-closed-project'));
	}

	public function testTraitsInOpenProject(): void
	{
		$this->fix(__DIR__ . '/data/fix-missing-return-type/traits.php', $this->getFixedFile('traits-open-project'));
	}

	public function testTraitsInClosedProject(): void
	{
		$this->projectType = 'closed';
		$this->fix(__DIR__ . '/data/fix-missing-return-type/traits.php', $this->getFixedFile('traits-closed-project'));
	}

	public function testTraitErrorsInEachClassUsingTheTrait(): void
	{
		$this->projectType = 'closed';
		$file = __DIR__ . '/data/fix-missing-return-type/traits.php';
		$errors = [];
		foreach ($this->gatherAnalyserErrors([$file]) as $error) {
			$errors[] = sprintf('%s:%s: %s', str_replace($this->getFileHelper()->normalizePath($file), 'traits.php', $error->getFile()), $error->getLine() ?? '', $error->getMessage());
		}
		sort($errors);

		$this->assertSame([
			'traits.php (in context of class FixMissingReturnTypeTrait\FluentOne):90: Method FixMissingReturnTypeTrait\FluentOne::fluent() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\FluentOne):95: Method FixMissingReturnTypeTrait\FluentOne::newSelf() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\FluentTwo):90: Method FixMissingReturnTypeTrait\FluentTwo::fluent() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\FluentTwo):95: Method FixMissingReturnTypeTrait\FluentTwo::newSelf() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\HasCat):62: Method FixMissingReturnTypeTrait\HasCat::createAnimal() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\HasDog):62: Method FixMissingReturnTypeTrait\HasDog::createAnimal() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\IntValue):29: Method FixMissingReturnTypeTrait\IntValue::getValue() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\IntValue):34: Method FixMissingReturnTypeTrait\IntValue::getValuePublic() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\StringValue):29: Method FixMissingReturnTypeTrait\StringValue::getValue() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\StringValue):34: Method FixMissingReturnTypeTrait\StringValue::getValuePublic() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\TypedProperty):119: Method FixMissingReturnTypeTrait\TypedProperty::get() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UntypedProperty):119: Method FixMissingReturnTypeTrait\UntypedProperty::get() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UsesAliased):205: Method FixMissingReturnTypeTrait\UsesAliased::aliased() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UsesNothing):147: Method FixMissingReturnTypeTrait\UsesNothing::doNothing() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UsesNothing):151: Method FixMissingReturnTypeTrait\UsesNothing::list() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UsesOverridable):168: Method FixMissingReturnTypeTrait\UsesOverridable::overridden() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UsesOverridable):173: Method FixMissingReturnTypeTrait\UsesOverridable::notOverridden() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UsesOverridable):178: Method FixMissingReturnTypeTrait\UsesOverridable::privateInOverridableClass() has no return type specified.',
			'traits.php (in context of class FixMissingReturnTypeTrait\UsesPrivateMethodInOneClass):12: Method FixMissingReturnTypeTrait\UsesPrivateMethodInOneClass::privateMethod() has no return type specified.',
			'traits.php:195: Method FixMissingReturnTypeTrait\OverridesTraitMethod::overridden() has no return type specified.',
		], $errors);
	}

	private function getFixedFile(string $name): string
	{
		return __DIR__ . '/data/fix-missing-return-type/' . $name . '-' . static::getPhpVersionSuffix() . '.php.fixed';
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/data/fix-missing-return-type-' . static::getPhpVersionSuffix() . '.neon',
		];
	}

}
