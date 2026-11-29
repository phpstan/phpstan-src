<?php declare(strict_types = 1);

namespace RecursiveTypesArguments;

/** @param __recursive<array<string, string|__recursion>> $nested */
function nested(array $nested): void
{
}

/** @param __recursive<array{value: int, children: list<__recursion>}> $tree */
function tree(array $tree): void
{
}

/** @param __recursive<array<string, true|__recursion>> $selection */
function selection(array $selection): void
{
}

/**
 * @param __recursive<array<string, string|__recursion>> $nested
 * @param __recursive<array<string, true|__recursion>> $selection
 * @param __recursive<array<string, non-empty-string|__recursion>> $narrower
 * @param array<string, string|array<string, string>> $twoLevels
 * @param array<string, string|array<string, int>> $twoLevelsWithInt
 */
function calls(array $nested, array $selection, array $narrower, array $twoLevels, array $twoLevelsWithInt): void
{
	nested(['a' => 'b', 'c' => ['d' => 'e', 'f' => ['g' => 'h']]]);
	nested([]);
	nested(['a' => 1]);
	nested(['a' => ['b' => ['c' => 1]]]);
	nested($nested);
	nested($narrower);
	nested($selection);
	nested($twoLevels);
	nested($twoLevelsWithInt);

	tree(['value' => 1, 'children' => [['value' => 2, 'children' => []]]]);
	tree(['value' => 1, 'children' => [['value' => 2, 'children' => [['value' => 'x', 'children' => []]]]]]);

	selection(['a' => true, 'b' => ['c' => true, 'd' => ['e' => true]]]);
	selection(['a' => true, 'b' => ['c' => false]]);
	selection($selection);
	selection($nested);
}
