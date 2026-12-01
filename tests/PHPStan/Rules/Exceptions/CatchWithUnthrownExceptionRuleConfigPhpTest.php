<?php declare(strict_types = 1);

namespace PHPStan\Rules\Exceptions;

use PHPStan\Rules\Comparison\ConstantConditionInTraitHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use const PHP_VERSION_ID;

/**
 * @extends RuleTestCase<CatchWithUnthrownExceptionRule>
 */
class CatchWithUnthrownExceptionRuleConfigPhpTest extends RuleTestCase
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

	public function testThrowTypesInPhpVersionRange(): void
	{
		$errors = [
			[
				'Dead catch - ValueError is never thrown in the try block.',
				19,
			],
			[
				'Dead catch - Filter\\FilterFailedException is never thrown in the try block.',
				58,
			],
		];

		if (PHP_VERSION_ID < 80500) {
			// FILTER_THROW_ON_FAILURE is only known when the runtime or the minimum configured PHP version is 8.5+.
			$errors[] = [
				'Dead catch - Filter\\FilterFailedException is never thrown in the try block.',
				67,
			];
		}

		$this->analyse([__DIR__ . '/data/throw-type-php-versions.php'], $errors);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/data/throw-type-php-version.neon',
		];
	}

}
