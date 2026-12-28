<?php // lint >= 8.1

declare(strict_types = 1);

enum Issue11217: int
{
	case A = 1;
	case B = 2;
}

/**
 * @property Issue11217 $foo
 */
class Issue11217Test
{
	public Issue11217 $foo;
}

$test = new Issue11217Test();
$res = Issue11217::A > $test->foo;
$res = Issue11217::A < $test->foo;

function compareMixed(mixed $value): void
{
	$res = $value < Issue11217::A;
}

function compareBoolean(bool $value): void
{
	$res = Issue11217::A < $value;
	$res = $value > Issue11217::A;
}

/** @property Issue11217::A $foo */
class Issue11217NarrowedProperty
{
	public Issue11217 $foo;
}

function compareNarrowedProperty(Issue11217NarrowedProperty $test): void
{
	$res = Issue11217::A > $test->foo;
	$res = Issue11217::A < $test->foo;
}
