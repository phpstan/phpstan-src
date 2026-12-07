<?php declare(strict_types = 1);

namespace PHPStan\Rules\Exceptions;

use PHPStan\Rules\Comparison\ConstantConditionInTraitHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * Same data as Bug15933Test, with the default implicitThrows: true.
 *
 * @extends RuleTestCase<CatchWithUnthrownExceptionRule>
 */
class Bug15933WithImplicitThrowsTest extends RuleTestCase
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

	public static function getComposerAutoloaderProjectPaths(): array
	{
		return [__DIR__ . '/../../Analyser/data/ext-ds-v2-platform'];
	}

}
