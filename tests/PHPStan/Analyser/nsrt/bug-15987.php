<?php

declare (strict_types= 1 );

namespace Bug15987;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type Group array{children: list<Group|Node|Leaf>, type: 'group'}
 * @phpstan-type Node array{children: list<Group|Node|Leaf>, condition: mixed}
 * @phpstan-type Leaf array{context: array{items: mixed, ...<string, mixed>}}
 */
final class TreeAliases
{

	/**
	 * @param Group $group
	 * @param Node $node
	 * @param Leaf $leaf
	 */
	public function doFoo(array $group, array $node, array $leaf): void
	{
		assertType('array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}', $group);
		assertType('array{children: list<array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}|Node>, condition: mixed}|array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}', $group['children'][0]);
		assertType('array{children: list<array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}|Node>, condition: mixed}', $node);
		assertType('array{children: list<array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}|Node>, condition: mixed}|array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}', $node['children'][0]);
		assertType('array{context: array{items: mixed, ...<string, mixed>}}', $leaf);
	}

}

/**
 * @phpstan-import-type Group from TreeAliases
 * @phpstan-import-type Node from TreeAliases
 * @phpstan-type Tree list<Group|Node>
 */
final class TreeType
{

	/**
	 * @param Group $group
	 * @param Node $node
	 * @param Tree $tree
	 */
	public function doFoo(array $group, array $node, array $tree): void
	{
		assertType('array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}', $group);
		assertType('array{children: list<array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}|Node>, condition: mixed}', $node);
		assertType('list<array{children: list<array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}|Node>, condition: mixed}|array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}>', $tree);
		assertType('array{children: list<array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}|Node>, condition: mixed}|array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}', $tree[0]);
		assertType('array{children: list<array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}|Node>, condition: mixed}|array{children: list<array{children: list<array{context: array{items: mixed, ...<string, mixed>}}|Group|Node>, condition: mixed}|array{context: array{items: mixed, ...<string, mixed>}}|Group>, type: \'group\'}|array{context: array{items: mixed, ...<string, mixed>}}', $tree[0]['children'][0]);
	}

}
