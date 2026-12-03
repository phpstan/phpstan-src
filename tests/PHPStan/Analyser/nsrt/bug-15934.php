<?php declare(strict_types = 1);

namespace Bug15934;

use function PHPStan\Testing\assertType;

function takesBool(bool $b): void {}

function takesString(string $s): void {}

/** @param mixed $value */
function foo($value): void
{
	if ($value) {
		echo 'truthy';
	}
	assertType('mixed', $value);
	takesBool($value);
}

/**
 * @param mixed $a
 * @param mixed $b
 * @param mixed $c
 * @param mixed $d
 * @param mixed $e
 * @param array<string> $map
 * @param list<mixed> $rows
 */
function kinds($a, $b, $c, $d, $e, array $map, array $rows): void
{
	if (is_array($a)) {
		echo 'array';
	}
	takesString($a);
	if ($b instanceof \stdClass) {
		echo 'object';
	}
	takesString($b);
	echo $c ?? 'default';
	takesString($c);
	foreach ($d as $item) {
		var_dump($item);
	}
	takesString($d);
	if (array_key_exists($e, $map)) {
		echo 'exists';
	}
	takesString($e);
	$previous = null;
	foreach ($rows as $name) {
		if ($name !== $previous) {
			$previous = $name;
		}
		takesString($name);
	}
	assertType('mixed', $a);
	assertType('mixed', $b);
	assertType('mixed', $c);
	assertType('mixed', $d);
	assertType('mixed', $e);
}

class Foo
{

	/** @var mixed */
	public $p;

}

/** @param array<string, mixed> $row */
function offset(array $row, Foo $f): void
{
	if ($row['primary']) {
		echo 'primary';
	}
	assertType('mixed', $row['primary']);
	takesBool($row['primary']);

	if (is_int($f->p)) {
		echo 'int';
	}
	assertType('mixed', $f->p);
	takesString($f->p);
}

/** @param mixed $m */
function assignedStillWitnessed($m, bool $c): void
{
	if (is_string($m)) {
		echo 'string';
	}
	if ($c) {
		$m = 1;
	}
	assertType('mixed+1', $m);
	takesString($m);
}

/** @param mixed $m */
function narrowingKeepsWitness($m, bool $c): void
{
	$x = $c ? $m : 1;
	if (is_array($x)) {
		echo 'array';
	}
	assertType('mixed+1', $x);
	takesString($x);
}

/** @param array<string, mixed> $a */
function coalesceNull(array $a): void
{
	$v = $a['k'] ?? null;
	if ($v) {
		echo 'truthy';
	}
	assertType('mixed+null', $v);
	takesString($v);
}
