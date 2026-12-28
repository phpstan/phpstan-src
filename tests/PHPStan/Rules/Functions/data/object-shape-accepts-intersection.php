<?php declare(strict_types = 1);

namespace ObjectShapeAcceptsIntersection;

class Open
{

}

class HasB
{

	public int $b = 1;

}

/** @param object{foo: mixed} $o */
function takesShape(object $o): void
{
}

/** @param Open&object{foo: mixed} $o */
function takesOpenShape(Open $o): void
{
}

/** @param object{foo: mixed, bar: mixed} $o */
function takesTwo(object $o): void
{
}

/** @param object{a: int, b: int} $o */
function takesAB(object $o): void
{
}

/** @param object{a: int, b: string} $o */
function takesABString(object $o): void
{
}

function doFoo(Open $o): void
{
	if (property_exists($o, 'foo')) {
		takesShape($o);
		takesOpenShape($o);
		takesTwo($o);

		if (property_exists($o, 'bar')) {
			takesTwo($o);
		}
	}

	takesShape($o);
}

/** @param HasB&object{a: int} $o */
function doBar(HasB $o): void
{
	takesAB($o);
	takesABString($o);
}
