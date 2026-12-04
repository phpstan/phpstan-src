<?php declare(strict_types = 1);

namespace RecursiveTypeAliases;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type Selection array<string, true|Selection>
 * @phpstan-type Json null|bool|int|float|string|array<Json>
 * @phpstan-type Node array{value: int, children: list<Node>}
 * @phpstan-type Even array{next: Odd|null}
 * @phpstan-type Odd array{next: Even}
 * @phpstan-type Tree array<string, Tree>
 */
class Foo
{

	/**
	 * @param Selection $selection
	 * @param Json $json
	 * @param Node $node
	 * @param Even $even
	 */
	public function doFoo(array $selection, $json, array $node, array $even): void
	{
		assertType('array<string, Selection|true>', $selection);
		assertType('array<string, Selection|true>|true', $selection['a']);
		if (is_array($selection['a'])) {
			assertType('array<string, Selection|true>|true', $selection['a']['b']);
		}

		assertType('array<Json>|bool|float|int|string|null', $json);
		if (is_array($json)) {
			assertType('array<Json>|bool|float|int|string|null', $json[0]);
		}

		assertType('int', $node['value']);
		assertType('int', $node['children'][0]['children'][0]['value']);

		// Even and Odd refer to each other
		assertType('array{next: array{next: Even}|null}', $even);
		// Odd|null, with Odd unfolded
		assertType('array{next: array{next: array{next: Even}|null}}|null', $even['next']);
		if ($even['next'] !== null) {
			// Even again
			assertType('array{next: array{next: Even}|null}', $even['next']['next']);
			assertType('array{next: array{next: array{next: Even}|null}}|null', $even['next']['next']['next']);
		}
	}

	/** @param Tree $tree */
	public function doUnset(array $tree): void
	{
		unset($tree['a']);
		assertType('array<string, array<string, Tree>>', $tree);
		unset($tree);
	}

	/**
	 * @param Tree $tree
	 * @param Node $node
	 * @param Selection $selection
	 */
	public function doMbConvertEncoding(array $tree, array $node, array $selection): void
	{
		assertType('array<string, Tree>', mb_convert_encoding($tree, 'UTF-8'));
		assertType('array{value: int, children: list<Node>}', mb_convert_encoding($node, 'UTF-8'));
		assertType('array<string, Selection|true>', mb_convert_encoding($selection, 'UTF-8'));
	}

	/** @param Tree $tree */
	public function doArrayValues(array $tree): void
	{
		assertType('list<array<string, Tree>>', array_values($tree));
	}

}

/**
 * @phpstan-import-type Selection from Foo
 */
class Bar
{

	/** @param Selection $selection */
	public function doBar(array $selection): void
	{
		assertType('array<string, Selection|true>|true', $selection['a']);
	}

}
