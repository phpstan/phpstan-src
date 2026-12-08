<?php declare(strict_types = 1);

namespace Bug15983;

/**
 * @phpstan-import-type Value from ValueTypes
 * @phpstan-type Item array{context: array{category: mixed, entries: list<array{value: Value}>}, ref: array{kind: 'a', type: 'ref'}, tags: mixed}
 */
final class ItemTypes {}

/**
 * @phpstan-type Entry array{ref: array{kind: 'a', type: 'ref'}, type: 'entry', value: Value}
 * @phpstan-type MapValue array{map: array<string, Entry>, type: 'map'}
 * @phpstan-type ListValue array{list: list<Entry>, type: 'list'}
 * @phpstan-type Value array{scalar: array{id: string, kind: 'b', type: 'ref'}, type: 'scalar'}|MapValue|ListValue
 */
final class ValueTypes {}

/**
 * @phpstan-import-type Value from ValueTypes
 * @phpstan-import-type Item from ItemTypes
 * @phpstan-type Group array{children: list<Group|Node|Item>, label: string, type: 'group'}
 * @phpstan-type Node array{children: list<Group|Node|Item>, condition: array{value: Value}, label: string, type: 'node'}
 */
final class TreeTypes {}
