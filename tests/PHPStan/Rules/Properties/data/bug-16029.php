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
