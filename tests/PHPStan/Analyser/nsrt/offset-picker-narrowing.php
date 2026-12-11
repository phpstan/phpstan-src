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
