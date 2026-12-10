<?php declare(strict_types = 1);

namespace Bug11353Variants;

class A
{

	public static function create(): void
	{
	}

	private static function secret(): void
	{
	}

	public function instanceMethod(): void
	{
	}

}

class C
{

}

function constantString(): void
{
	$class = C::class;
	$class::create();
}

function constantStringUnion(bool $flag): void
{
	$class = $flag ? A::class : C::class;
	$class::create();
}

/** @param class-string<A>|class-string<C> $class */
function classStringUnion(string $class): void
{
	$class::create();
}

function constantStringVisibility(): void
{
	$class = A::class;
	$class::secret();
	$class::instanceMethod();
	$class::create();
}

/** @param class-string $class */
function unknownClass(string $class, string $string): void
{
	$class::create();
	$string::create();
}
