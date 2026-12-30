<?php declare(strict_types = 1);

namespace PHPStan\Rules\Functions;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<ReturnTypeRule>
 */
class ReturnTypeRuleConfigPhpTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(ReturnTypeRule::class);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug16018(): void
	{
		// these calls throw a ValueError on PHP 8 but return false on PHP 7.4,
		// so a range over both keeps the return type of the signature
		$this->analyse([__DIR__ . '/data/bug-16018-php-version-range.php'], [
			[
				'Function Bug16018PhpVersionRange\\codePointOfEmptyString() should return int but returns int|false.',
				7,
			],
			[
				'Function Bug16018PhpVersionRange\\characterInBase64() should return string but returns string|false.',
				12,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/../data/php-version-range.neon',
		];
	}

}
