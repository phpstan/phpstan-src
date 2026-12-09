<?php declare(strict_types = 1);

namespace Bug15987;

/**
 * @phpstan-type Group array{children: list<Group|Node|Leaf>, type: 'group'}
 * @phpstan-type Node array{children: list<Group|Node|Leaf>, condition: mixed}
 * @phpstan-type Leaf array{context: array{items: mixed, ...<string, mixed>}}
 */
final class TreeAliases {}

/**
 * @phpstan-import-type Group from TreeAliases
 * @phpstan-import-type Node from TreeAliases
 * @phpstan-type Tree list<Group|Node>
 */
final class TreeType {}
