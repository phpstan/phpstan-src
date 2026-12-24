<?php

namespace ConditionalReturnTypeStub;

use function PHPStan\Testing\assertType;

class Foo
{

	public function doFoo($x)
	{

	}

}

class Bar extends Foo
{

	public function doFoo($x)
	{

	}

}

function (Foo $f): void {
	assertType('int', $f->doFoo(1));
	assertType('string', $f->doFoo("foo"));
};


function (Bar $b): void {
	assertType('int', $b->doFoo(1));
	assertType('string', $b->doFoo("foo"));
};

class Box
{

	public function toggle(bool $x): void
	{

	}

}

/**
 * @param Box<mixed> $boxTrue
 * @param Box<mixed> $boxFalse
 */
function (Box $boxTrue, Box $boxFalse): void {
	$boxTrue->toggle(true);
	assertType('ConditionalReturnTypeStub\Box<int>', $boxTrue);

	$boxFalse->toggle(false);
	assertType('ConditionalReturnTypeStub\Box<string>', $boxFalse);
};
