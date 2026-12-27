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

/** @return array{a: int, b: string} */
function pickedFrom(): array
{
	return ['a' => 1, 'b' => 'x'];
}

class PickedFromUntrackedArray
{

	private const VALUES = ['a' => 1, 'b' => 'x'];

	private const NESTED = ['a' => ['value' => 1], 'b' => ['value' => 'x']];

	/** @var array{a: int, b: string} */
	private array $values = ['a' => 1, 'b' => 'x'];

	/** @param 'a'|'b' $key */
	public function functionCall(string $key): void
	{
		$value = pickedFrom()[$key];
		assertType('int|string', $value);
		if ($key === 'a') {
			assertType('int', $value);
		} else {
			assertType('string', $value);
		}
	}

	/** @param 'a'|'b' $key */
	public function functionCallComparedBefore(string $key): void
	{
		if (pickedFrom()['b'] === 'y') {
			return;
		}

		$value = pickedFrom()[$key];
		if ($key === 'a') {
			assertType('int', $value);
		}
	}

	/** @param 'a'|'b' $key */
	public function constant(string $key): void
	{
		$value = self::VALUES[$key];
		$nested = self::NESTED[$key]['value'];
		if ($key === 'a') {
			assertType('1', $value);
			assertType('1', $nested);
		} else {
			assertType("'x'", $value);
			assertType("'x'", $nested);
		}
	}

	/** @param 'a'|'b' $key */
	public function property(string $key): void
	{
		$value = $this->values[$key];
		if ($key === 'a') {
			assertType('int', $value);
		}
	}

	/** @param 'a'|'b' $key */
	public function maybeMissing(string $key): void
	{
		$value = ['a' => 1][$key] ?? 'none';
		if ($key === 'a') {
			assertType('1', $value);
		} else {
			assertType("'none'", $value);
		}
	}

	/** @param 'a'|'b' $key */
	public function iterated(string $key): void
	{
		foreach (['a' => [1], 'b' => ['x']][$key] as $value) {
			assertType("1|'x'", $value);
			if ($key === 'a') {
				assertType('1', $value);
			}
		}
	}

	/** @param 'a'|'b' $key */
	public function keyWrittenLater(string $key): void
	{
		$value = self::VALUES[$key];
		$key = 'a';
		assertType("1|'x'", $value);
	}

	/** @param 'a'|'b' $key */
	public function keyOfArrowFunction(string $key): void
	{
		$values = array_map(static fn (string $key) => self::VALUES[$key], ['b', 'a']);
		if ($key === 'a') {
			assertType("array{'x', 1}", $values);
		}
	}

}
