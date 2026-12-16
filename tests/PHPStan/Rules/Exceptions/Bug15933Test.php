<?php declare(strict_types = 1);

namespace PHPStan\Rules\Exceptions;

use PHPStan\Rules\Comparison\ConstantConditionInTraitHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<CatchWithUnthrownExceptionRule>
 */
class Bug15933Test extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new CatchWithUnthrownExceptionRule(new DefaultExceptionTypeResolver(
			self::createReflectionProvider(),
			[],
			[],
			[],
			[],
		), self::getContainer()->getByType(ConstantConditionInTraitHelper::class), true);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/bug-15933.php'], []);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testOtherThrowingMethods(): void
	{
		$this->analyse([__DIR__ . '/data/ext-ds-v2-throws.php'], [
			[
				'Dead catch - OutOfBoundsException is never thrown in the try block.',
				93,
			],
			[
				'Dead catch - OutOfBoundsException is never thrown in the try block.',
				98,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/data/ability-to-disable-implicit-throws.neon',
		];
	}

	public static function getComposerAutoloaderProjectPaths(): array
	{
		return [__DIR__ . '/../../Analyser/data/ext-ds-v2-platform'];
	}

}
