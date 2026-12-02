<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * Fixes of too-wide return types for the PHP version set by the configuration file of each subclass.
 *
 * @extends RuleTestCase<CompositeRule>
 */
abstract class TooWideReturnTypeFixTestCase extends RuleTestCase
{

	/** @var 'open'|'closed' */
	private string $projectType = 'open';

	private bool $checkProtectedAndPublicMethods = false;

	abstract protected static function getPhpVersionSuffix(): string;

	protected function getRule(): Rule
	{
		$check = self::getContainer()->getByType(TooWideTypeCheck::class);
		$overridableMemberHelper = new OverridableMemberHelper($this->projectType);

		// @phpstan-ignore argument.type
		return new CompositeRule([
			new TooWideFunctionReturnTypehintRule($check),
			new TooWideMethodReturnTypehintRule($this->checkProtectedAndPublicMethods, $check, $overridableMemberHelper),
			new TooWideTypeInOverridableMemberRule(self::getContainer()->getByType(TooWideReturnTypeFixer::class)),
		]);
	}

	public function testFunctions(): void
	{
		$this->fix(__DIR__ . '/data/fix-too-wide-return-type/functions.php', $this->getFixedFile('functions'));
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testFunctionsWithNativeUnionTypes(): void
	{
		$this->fix(__DIR__ . '/data/fix-too-wide-return-type/functions-native-union.php', $this->getFixedFile('functions-native-union'));
	}

	public function testMethodsInOpenProject(): void
	{
		$this->fix(__DIR__ . '/data/fix-too-wide-return-type/methods.php', $this->getFixedFile('methods-open-project'));
	}

	public function testMethodsInOpenProjectCheckingProtectedAndPublic(): void
	{
		$this->checkProtectedAndPublicMethods = true;
		$this->fix(__DIR__ . '/data/fix-too-wide-return-type/methods.php', $this->getFixedFile('methods-open-project-checked'));
	}

	public function testMethodsInClosedProject(): void
	{
		$this->projectType = 'closed';
		$this->fix(__DIR__ . '/data/fix-too-wide-return-type/methods.php', $this->getFixedFile('methods-closed-project'));
	}

	private function getFixedFile(string $name): string
	{
		return __DIR__ . '/data/fix-too-wide-return-type/' . $name . '-' . static::getPhpVersionSuffix() . '.php.fixed';
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/data/fix-too-wide-return-type-' . static::getPhpVersionSuffix() . '.neon',
		];
	}

}
