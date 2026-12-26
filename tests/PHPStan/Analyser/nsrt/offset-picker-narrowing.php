<?php declare(strict_types = 1);

namespace OffsetPickerNarrowing;

use function PHPStan\Testing\assertType;

class SolrData {}

class RedisData {}

/** @param 'solr'|'redis' $type */
function keyNarrowedByValue(string $type): void
{
	$types = [
		'solr' => ['label' => 'SOLR', 'class' => SolrData::class],
		'redis' => ['label' => 'Redis', 'class' => RedisData::class],
	];

	if ($types[$type]['label'] === 'Redis') {
		assertType("'redis'", $type);
	} else {
		assertType("'solr'", $type);
	}

	$data = new $types[$type]['class']();
	assertType('OffsetPickerNarrowing\RedisData|OffsetPickerNarrowing\SolrData', $data);
	if ($type === 'solr') {
		assertType('OffsetPickerNarrowing\SolrData', $data);
	}
	if ($types[$type]['label'] === 'Redis') {
		assertType('OffsetPickerNarrowing\RedisData', $data);
	}

	$type = 'solr';
	assertType('OffsetPickerNarrowing\RedisData|OffsetPickerNarrowing\SolrData', $data);
}

function valuesOfPickedArray(): void
{
	$data = [
		['kind' => 'int', 'elements' => [1, 2, 3]],
		['kind' => 'string', 'elements' => ['hello', 'world']],
	];

	foreach ($data as $entry) {
		$first = $entry['elements'][0];
		assertType("1|'hello'", $first);
		foreach ($entry['elements'] as $element) {
			assertType("1|2|3|'hello'|'world'", $element);
			if ($entry['kind'] === 'int') {
				assertType('1|2|3', $element);
				assertType('1', $first);
			}
		}
	}
}

/**
 * @param array{solr: array{label: 'SOLR'}, redis?: array{label: 'Redis'}, memcached: array{label: 'Redis'|'Memcached'}} $types
 * @param 'solr'|'redis'|'memcached' $type
 */
function optionalOrMaybeMatchingOffsets(array $types, string $type): void
{
	if ($types[$type]['label'] === 'Redis') {
		assertType("'memcached'|'redis'", $type);
	}
}

/**
 * @param array{a: never, b: 1, c: 'x'} $types
 * @param 'a'|'b'|'c' $type
 */
function neverValueIsSubtypeOfNarrowedValue(array $types, string $type): void
{
	if (is_int($types[$type])) {
		assertType("'a'|'b'", $type);
	}
}

/**
 * @param array{a: int, b: string}|false $types
 * @param 'a'|'b' $type
 */
function keyNarrowedByValueOfMaybeArray($types, string $type): void
{
	// an offset of false is null
	if (is_int($types[$type])) {
		assertType("'a'", $type);
	}
}

function maybeDefinedArrayPickedByKey(bool $defined, string $type): void
{
	if ($defined) {
		$types = [
			'solr' => ['class' => SolrData::class],
			'redis' => ['class' => RedisData::class],
		];
	}
	$type = $type === 'solr' ? 'solr' : 'redis';

	$class = $types[$type]['class'];
	if ($type === 'solr') {
		assertType("'OffsetPickerNarrowing\\\\SolrData'", $class);
	}
}

/** @param array<int, string> $values */
function offsetOfCallInLoop(array $values): void
{
	foreach ([1, 3] as $key) {
		$value = array_values($values)[$key] ?? null;
		assertType('string|null', $value);
	}
}
