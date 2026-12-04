<?php // lint < 8.0

declare(strict_types = 1);

namespace RecursiveTypeAliasesMbConvertEncodingPhp7;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type Selection array<string, true|Selection>
 * @phpstan-type Node array{value: int, children: list<Node>}
 * @phpstan-type Tree array<string, Tree>
 */
class Foo
{

	/**
	 * @param Tree $tree
	 * @param Node $node
	 * @param Selection $selection
	 */
	public function doMbConvertEncoding(array $tree, array $node, array $selection): void
	{
		assertType('array<string, Tree>|false', mb_convert_encoding($tree, 'UTF-8'));
		assertType('array{value: int, children: list<Node>}|false', mb_convert_encoding($node, 'UTF-8'));
		assertType('array<string, Selection|true>|false', mb_convert_encoding($selection, 'UTF-8'));
	}

}
