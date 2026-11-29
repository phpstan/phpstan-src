<?php

namespace Bug14124;

use function PHPStan\Testing\assertType;

/**
 * @param array<string, list<string>> $convert
 * @param-out array<string, list<string>> $convert
 */
function example3a(array &$convert): void
{
	foreach ($convert as &$inner) {
		foreach ($inner as &$val) {
			$val = strtoupper($val);
		}
	}
	assertType('array<string, list<string>>', $convert);
}

/**
 * @param array<string, list<string>> $convert
 * @param-out array<string, list<string>> $convert
 */
function example3b(array &$convert): void
{
	foreach ($convert as $outerKey => $inner) {
		foreach ($inner as $key => $val) {
			$convert[$outerKey][$key] = strtoupper($val);
		}
	}
	assertType('array<string, list<string>>', $convert);
}

/**
 * @param array<string, list<string>> $convert
 * @param-out array<string, array<int, string>> $convert
 */
function example3c(array &$convert): void
{
	foreach ($convert as $outerKey => $inner) {
		foreach ($inner as $val) {
			$convert[$outerKey][rand(0, 100)] = strtoupper($val);
		}
	}
	assertType('array<string, array<int<0, max>, string>>', $convert);
}

/**
 * @param array<string, list<string>> $matrix
 */
function randomKeyAfterIsset(array $matrix, string $row): void
{
	if (!isset($matrix[$row])) {
		return;
	}

	$matrix[$row][rand(0, 100)] = 'x';
	assertType('non-empty-array<int<0, max>, string>', $matrix[$row]);
}

/**
 * @param array<string, list<string>> $rows
 */
function keyReassignedInOneBranch(array $rows): void
{
	foreach ($rows as $k => $row) {
		foreach ($row as $c => $v) {
			if (rand(0, 1) === 1) {
				$c = rand(0, 100);
			}
			$rows[$k][$c] = $v;
		}
	}
	assertType('array<string, array<int<0, max>, string>>', $rows);
}

/**
 * @param array<string, string> $requirements
 */
function literalKeyAfterForeachKeyWrites(array $requirements): void
{
	$schema = [];
	$schema['parameters'] = [];
	foreach ($requirements as $name => $requirement) {
		$schema['parameters'][$name] = ['in' => 'path', 'schema' => $requirement];
	}
	$schema['parameters']['Accept-Language'] = ['examples' => [1]];
	assertType("non-empty-array<string, array{examples: array{1}}|array{in: 'path', schema: string}>&hasOffsetValue('Accept-Language', array{examples: array{1}})", $schema['parameters']);
}
