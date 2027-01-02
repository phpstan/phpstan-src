<?php // lint >= 8.0

/*
 * instructions: 27.41M
 * cycles: 42.48M
 * memory: 327.7KiB
 */
declare(strict_types=1);

namespace ConditionalExpressionInfiniteLoop;
class test
{
	public function test2(bool $isFoo, bool $isBar): void
	{
		$a = match (true) {
			$isFoo && $isBar => $foo = 1,
			$isFoo || $isBar => $foo = 2,
			default => $foo = null,
		};
	}
}
