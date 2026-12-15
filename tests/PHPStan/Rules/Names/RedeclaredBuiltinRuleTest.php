<?php declare(strict_types = 1);

namespace PHPStan\Rules\Names;

use PHPStan\Reflection\SignatureMap\UnconditionalBuiltinProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<RedeclaredBuiltinRule>
 */
class RedeclaredBuiltinRuleTest extends RuleTestCase
{

	private bool $checkWholePhpVersionRange;

	protected function getRule(): Rule
	{
		return new RedeclaredBuiltinRule(
			self::getContainer()->getByType(UnconditionalBuiltinProvider::class),
			$this->checkWholePhpVersionRange,
		);
	}

	public function testRule(): void
	{
		$this->checkWholePhpVersionRange = false;
		$this->analyse([__DIR__ . '/../../../notAutoloaded/redeclared-builtins/redeclared-builtins.php'], [
			[
				'Cannot declare function str_ends_with() because PHP already declares it.',
				44,
			],
			[
				'Cannot declare class Attribute because PHP already declares it.',
				49,
			],
			[
				'Cannot declare enum RoundingMode because PHP already declares it.',
				56,
			],
			[
				'Cannot declare function array_any() because PHP already declares it.',
				61,
			],
			[
				'Cannot declare function fdiv() because PHP already declares it.',
				170,
			],
		]);
	}

	public function testRuleWithWholePhpVersionRange(): void
	{
		$this->checkWholePhpVersionRange = true;
		$this->analyse([__DIR__ . '/../../../notAutoloaded/redeclared-builtins/redeclared-builtins.php'], [
			[
				'Cannot declare function str_contains() because PHP 8.0 and later declare it.',
				8,
			],
			[
				'Cannot declare class Error because PHP 8.0 and later declare it.',
				14,
			],
			[
				'Cannot declare interface Stringable because PHP 8.0 and later declare it.',
				18,
			],
			[
				'Cannot declare function str_ends_with() because PHP already declares it.',
				44,
			],
			[
				'Cannot declare class Attribute because PHP already declares it.',
				49,
			],
			[
				'Cannot declare enum RoundingMode because PHP already declares it.',
				56,
			],
			[
				'Cannot declare function array_any() because PHP already declares it.',
				61,
			],
			[
				'Cannot declare function array_last() because PHP 8.5 and later declare it.',
				67,
			],
			[
				'Cannot declare function fdiv() because PHP already declares it.',
				170,
			],
		]);
	}

	public function testFullyQualifiedExistenceChecks(): void
	{
		$this->checkWholePhpVersionRange = true;
		$this->analyse([__DIR__ . '/../../../notAutoloaded/redeclared-builtins/fully-qualified-existence-checks.php'], [
			[
				'Cannot declare interface Stringable because PHP 8.0 and later declare it.',
				17,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/redeclared-builtins.neon',
		];
	}

}
