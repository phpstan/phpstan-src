<?php declare(strict_types = 1);

namespace Bug15787;

class Foo
{
	public static int $existing = 1;

	private static int $secret = 2;

	public int $instance = 3;
}

class Bar
{
	public static int $existing = 4;
}

function constantString(): void
{
	$class = Foo::class;
	echo $class::$missing;  // not reported
	echo $class::$secret;   // not reported
	echo $class::$instance; // not reported
	echo Foo::$missing;     // reported
}

/** @param class-string<Foo> $class */
function classString(string $class): void
{
	echo $class::$missing;  // not reported
}

function constantStringUnion(bool $flag): void
{
	$class = $flag ? Foo::class : Bar::class;
	echo $class::$missing;  // not reported
}

/** @param class-string<Foo> $class */
function writes(string $class): void
{
	$class::$missing ??= 1; // not reported
	$class::$secret = 5;    // not reported
}
