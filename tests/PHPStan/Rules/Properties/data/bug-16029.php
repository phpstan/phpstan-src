<?php // lint >= 8.0

namespace UnionStatic;

class A { public static int $count = 0; }
class B { public static string $count = ''; }

function keep(A|B $ab): void
{
	$ab::$count = $ab::$count;
}

function set(A|B $ab): void
{
	$ab::$count = 5;
}

class C
{
	/** @var list<int> */
	public static array $items = [];
}

class D
{
	/** @var list<string> */
	public static array $items = [];
}

function dimWrite(C|D $cd): void
{
	$cd::$items[] = 1;
}

function correlated(bool $flag): void
{
	if ($flag) {
		$ab = new A();
		$value = 1;
	} else {
		$ab = new B();
		$value = 'a';
	}

	$ab::$count = $value;
	$ab::$count = 'a';
}

/** @param class-string<B> $class */
function classString(string $class): void
{
	$class::$count = 5;
	$class::$count = 'a';
}

/**
 * @param class-string<A>|class-string<B> $class
 * @param 'UnionStatic\A'|'UnionStatic\B' $name
 */
function classStringUnion(string $class, string $name): void
{
	$class::$count = $class::$count;
	$class::$count = 5;
	$name::$count = $name::$count;
	$name::$count = 5;
}

/**
 * @param class-string<C> $c
 * @param class-string<C>|class-string<D> $cd
 */
function classStringDimWrite(string $c, string $cd): void
{
	$c::$items[] = 1;
	$cd::$items[] = 1;
}

function classStringCorrelated(bool $flag, string $anyString): void
{
	if ($flag) {
		$class = A::class;
		$value = 1;
	} else {
		$class = B::class;
		$value = 'a';
	}

	$class::$count = $value;
	$class::$count = 'a';
	$anyString::$count = 5;
}

/** @param A|class-string<B> $objectOrClass */
function objectOrClassString($objectOrClass): void
{
	$objectOrClass::$count = $objectOrClass::$count;
}

/** @param A|class-string<B> $objectOrClass */
function setObjectOrClassString($objectOrClass): void
{
	$objectOrClass::$count = 5;
}
