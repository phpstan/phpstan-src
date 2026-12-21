<?php declare(strict_types = 1);

namespace PHPStan\Build;

use PHPStan\File\FileHelper;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\RequiresPhp;

/**
 * @extends RuleTestCase<InitializingIfToNullCoalescingAssignmentRule>
 */
final class InitializingIfToNullCoalescingAssignmentRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new InitializingIfToNullCoalescingAssignmentRule(self::getContainer()->getByType(FileHelper::class), self::getContainer()->getByType(ExprPrinter::class), false);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/null-coalescing-assignment.php'], [
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				13,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				22,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				55,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				85,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				96,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				115,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				128,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				140,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				189,
			],
			[
				'This initializing if statement can be replaced with null coalescing assignment operator (??=).',
				202,
			],
		]);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testFix(): void
	{
		$this->fix(__DIR__ . '/data/null-coalescing-assignment.php', __DIR__ . '/data/null-coalescing-assignment.php.fixed');
	}

}
